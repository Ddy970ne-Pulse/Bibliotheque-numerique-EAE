<?php
/**
 * Batch V1.4 — Extraction des connaissances depuis tous les items du corpus.
 *
 * Iterate sur les items Omeka, appelle KnowledgeExtractor sur chacun,
 * persiste via KnowledgeStore avec dedup et incrementation de convergence.
 *
 * Idempotent : les items deja analyses (present dans
 * ai_librarian_extraction_log) sont sautes par defaut.
 *
 * Usage :
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/batch_extract_knowledge.php
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/batch_extract_knowledge.php --limit=50
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/batch_extract_knowledge.php --resource-class=Fiche
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/batch_extract_knowledge.php --force  (re-analyse tout)
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/batch_extract_knowledge.php --ids=1937,1939,1941
 *
 * Cout estime pour 1000 items :
 *   - Haiku : ~$0.005 par item d'entree + sortie = ~$5 total
 *   - Duree : 20-30s par item x 1000 = ~5-8 heures (parallelisable a la main)
 */
chdir('/var/www/html');
require '/var/www/html/bootstrap.php';
require '/var/www/html/modules/AiLibrarian/vendor/autoload.php';

// --- Parse args ---
$limit = null;
$resourceClass = null;
$force = false;
$idsExplicit = [];
$includeTaxonomy = false;
foreach ($argv as $a) {
    if (strpos($a, '--limit=') === 0) $limit = (int) substr($a, 8);
    elseif (strpos($a, '--resource-class=') === 0) $resourceClass = substr($a, 17);
    elseif ($a === '--force') $force = true;
    elseif ($a === '--include-taxonomy') $includeTaxonomy = true;
    elseif (strpos($a, '--ids=') === 0) $idsExplicit = array_map('intval', explode(',', substr($a, 6)));
}

// Classes de meta-concepts (grille d'analyse) exclues par defaut car sans contenu doctrinal
$TAXO_CLASSES = ['Auteur', 'Theme', 'LignePropetique', 'BaliseTemporelle', 'Evenement', 'Contexte'];

$config = require '/var/www/html/application/config/application.config.php';
$app = \Omeka\Mvc\Application::init($config);
$services = $app->getServiceManager();
$api = $services->get('Omeka\ApiManager');
$conn = $services->get('Omeka\Connection');

$settings = $services->get('Omeka\Settings');
$apiKey = $settings->get('ailibrarian_anthropic_api_key')
    ?: (getenv('ANTHROPIC_API_KEY') ?: null);
$modelHaiku = getenv('ANTHROPIC_MODEL_HAIKU') ?: 'claude-haiku-4-5-20251001';

if (!$apiKey) {
    fwrite(STDERR, "! ANTHROPIC_API_KEY manquante.\n");
    exit(1);
}

$extractor = new \AiLibrarian\Service\KnowledgeExtractor($api, $conn, $apiKey, $modelHaiku);
$store = new \AiLibrarian\Service\KnowledgeStore($conn);

// --- Determine la liste des items a traiter ---
$targetIds = [];
if (!empty($idsExplicit)) {
    $targetIds = $idsExplicit;
    echo "== Batch sur IDs explicites : " . implode(',', $targetIds) . " ==\n";
} else {
    // Filtre optionnel par classe
    $resourceClassId = null;
    if ($resourceClass !== null) {
        // Cherche par local_name via SQL directement (plus fiable que l'API)
        $rcRow = $conn->fetchAssociative(
            "SELECT id FROM resource_class WHERE local_name = ? OR label = ? LIMIT 1",
            [$resourceClass, $resourceClass]
        );
        if (!$rcRow) {
            fwrite(STDERR, "! Classe '{$resourceClass}' introuvable. Classes utilisees :\n");
            $used = $conn->fetchAllAssociative(
                "SELECT rc.local_name, rc.label, COUNT(r.id) AS nb
                 FROM resource_class rc
                 JOIN resource r ON r.resource_class_id = rc.id
                 WHERE r.resource_type = 'Omeka\\\\Entity\\\\Item'
                 GROUP BY rc.id ORDER BY nb DESC"
            );
            foreach ($used as $u) fwrite(STDERR, "  - {$u['local_name']} ({$u['label']}) : {$u['nb']} items\n");
            exit(1);
        }
        $resourceClassId = (int) $rcRow['id'];
    }

    // Recupere les IDs via SQL directement pour eviter le probleme limit=0 de l'API
    $sql = "SELECT r.id
            FROM resource r
            LEFT JOIN resource_class rc ON rc.id = r.resource_class_id
            WHERE r.resource_type = ?";
    $args = ['Omeka\\Entity\\Item'];

    if ($resourceClassId !== null) {
        $sql .= " AND r.resource_class_id = ?";
        $args[] = $resourceClassId;
    } elseif (!$includeTaxonomy) {
        // Exclusion des classes taxonomiques (sauf si --include-taxonomy)
        $ph = implode(',', array_fill(0, count($TAXO_CLASSES), '?'));
        $sql .= " AND (rc.local_name IS NULL OR rc.local_name NOT IN ($ph))";
        foreach ($TAXO_CLASSES as $tc) $args[] = $tc;
    }

    $sql .= " ORDER BY r.id ASC";
    if ($limit !== null && $limit > 0) {
        $sql .= " LIMIT " . (int) $limit;
    }

    $mode = $resourceClass ? "classe={$resourceClass}" : ($includeTaxonomy ? "tous les items" : "hors taxonomie");
    echo "== Batch SQL : {$mode}" . ($limit ? ", limit={$limit}" : "") . " ==\n";
    $rows = $conn->fetchAllAssociative($sql, $args);
    foreach ($rows as $row) {
        $targetIds[] = (int) $row['id'];
    }
}

echo "Items candidats : " . count($targetIds) . "\n";
echo "Modele Haiku    : {$modelHaiku}\n";
echo "Mode force      : " . ($force ? "OUI (re-analyse tout)" : "non (skip deja analyses)") . "\n\n";

// --- Loop ---
$processed = 0; $skipped = 0; $errors = 0;
$totalStats = [
    'concepts' => 0, 'knowledge' => 0, 'relations' => 0, 'corrections' => 0,
];
$startTime = time();

foreach ($targetIds as $i => $itemId) {
    $idx = $i + 1;
    $total = count($targetIds);

    if (!$force && $store->isItemAnalyzed($itemId)) {
        echo "  [{$idx}/{$total}] #{$itemId} deja analyse, skip\n";
        $skipped++;
        continue;
    }

    try {
        $t0 = microtime(true);
        $extraction = $extractor->extract($itemId);
        $stats = $store->persist($extraction);
        $dur = round(microtime(true) - $t0, 1);

        $c = ($stats['concepts_created'] + $stats['concepts_updated']);
        $k = ($stats['knowledge_created'] + $stats['knowledge_reinforced']);
        $r = ($stats['relations_created'] + $stats['relations_updated']);
        $corr = $stats['corrections'];

        printf("  [%d/%d] #%d  %ss  |  concepts:%d  affirm:%d  relations:%d%s\n",
            $idx, $total, $itemId, $dur, $c, $k, $r,
            $corr > 0 ? "  CORRECTIONS:{$corr}" : ""
        );

        $totalStats['concepts'] += $c;
        $totalStats['knowledge'] += $k;
        $totalStats['relations'] += $r;
        $totalStats['corrections'] += $corr;
        $processed++;

        // Estimation du temps restant
        if ($processed % 10 === 0) {
            $elapsed = time() - $startTime;
            $rate = $processed / max(1, $elapsed);   // items/s
            $remainingSec = ($total - $idx) / max(0.001, $rate);
            $etaFmt = $remainingSec >= 60
                ? sprintf('%.1f min', $remainingSec / 60)
                : sprintf('%.0f s', $remainingSec);
            printf("  --- %d traites en %ds (%.1f items/min), ETA %s ---\n",
                $processed, $elapsed, $rate * 60, $etaFmt);
        }
    } catch (\Throwable $e) {
        echo "  [{$idx}/{$total}] #{$itemId} ERREUR : " . $e->getMessage() . "\n";
        $errors++;
    }
}

$totalDur = time() - $startTime;
echo "\n== Termine en {$totalDur}s ==\n";
echo "  Traites   : {$processed}\n";
echo "  Skips     : {$skipped}\n";
echo "  Erreurs   : {$errors}\n";
echo "  Concepts  : {$totalStats['concepts']} (creees ou renforcees)\n";
echo "  Affirm.   : {$totalStats['knowledge']}\n";
echo "  Relations : {$totalStats['relations']}\n";
echo "  Corrects  : {$totalStats['corrections']}\n\n";

$finalStats = $store->getStats();
echo "== Stats base finale ==\n";
foreach (['concept', 'knowledge', 'relation'] as $e) {
    printf("  %-10s : total=%d  draft=%d  pending=%d  validated=%d  rejected=%d\n",
        $e, $finalStats[$e]['total'], $finalStats[$e]['draft'],
        $finalStats[$e]['pending'], $finalStats[$e]['validated'],
        $finalStats[$e]['rejected']);
}
echo "  Items analyses : {$finalStats['items_analyzed']}\n";
