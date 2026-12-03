<?php
/**
 * Dedup en place des sources JSON dans ai_librarian_knowledge et
 * ai_librarian_relation.
 *
 * Fix retroactif : avant le patch de KnowledgeStore, certaines affirmations
 * avaient des sources en 3 exemplaires (3 chunks d'un meme item = 3 entrees
 * {item_id: X}). Ce script nettoie les enregistrements existants.
 *
 * Le convergence_count des affirmations est aussi recalcule = nombre de
 * sources uniques (par item_id) apres dedup.
 *
 * Usage :
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/dedup_sources_inplace.php --dry-run
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/dedup_sources_inplace.php --confirm
 */
chdir('/var/www/html');
require '/var/www/html/bootstrap.php';

$dryRun = in_array('--dry-run', $argv, true);
$confirm = in_array('--confirm', $argv, true);
if (!$dryRun && !$confirm) {
    echo "Usage : --dry-run (montrer) OU --confirm (executer)\n";
    exit(1);
}

$config = require '/var/www/html/application/config/application.config.php';
$app = \Omeka\Mvc\Application::init($config);
$services = $app->getServiceManager();
$conn = $services->get('Omeka\Connection');

echo "== Dedup sources in-place ==\n";
echo "Mode : " . ($dryRun ? "DRY-RUN" : "CONFIRM") . "\n\n";

function dedupSources(array $sources): array {
    $seen = [];
    $out = [];
    foreach ($sources as $s) {
        $itemId = (int) ($s['item_id'] ?? 0);
        if ($itemId === 0) { $out[] = $s; continue; }
        if (isset($seen[$itemId])) continue;
        $seen[$itemId] = true;
        $out[] = $s;
    }
    return $out;
}

// === KNOWLEDGE ===
$rows = $conn->fetchAllAssociative(
    "SELECT id, sources, convergence_count FROM ai_librarian_knowledge"
);
$kToFix = [];
foreach ($rows as $r) {
    $sources = json_decode($r['sources'] ?? '[]', true) ?: [];
    if (empty($sources)) continue;
    $dedup = dedupSources($sources);
    if (count($dedup) !== count($sources)) {
        $newConv = max(1, count($dedup));
        $kToFix[] = [
            'id' => (int) $r['id'],
            'sources_new' => $dedup,
            'conv_old' => (int) $r['convergence_count'],
            'conv_new' => $newConv,
            'nb_old' => count($sources),
            'nb_new' => count($dedup),
        ];
    }
}

echo "Knowledge a corriger : " . count($kToFix) . "\n";
$sample = array_slice($kToFix, 0, 5);
foreach ($sample as $s) {
    echo "  #{$s['id']} : {$s['nb_old']} sources -> {$s['nb_new']} | conv {$s['conv_old']} -> {$s['conv_new']}\n";
}

// === RELATIONS ===
$rowsR = $conn->fetchAllAssociative(
    "SELECT id, sources FROM ai_librarian_relation"
);
$rToFix = [];
foreach ($rowsR as $r) {
    $sources = json_decode($r['sources'] ?? '[]', true) ?: [];
    if (empty($sources)) continue;
    $dedup = dedupSources($sources);
    if (count($dedup) !== count($sources)) {
        $rToFix[] = [
            'id' => (int) $r['id'],
            'sources_new' => $dedup,
            'nb_old' => count($sources),
            'nb_new' => count($dedup),
        ];
    }
}

echo "Relations a corriger  : " . count($rToFix) . "\n\n";

if ($dryRun) {
    echo "[DRY-RUN] Aucune modification. --confirm pour executer.\n";
    exit(0);
}

echo "== Execution ==\n";
$conn->beginTransaction();
try {
    $nK = 0;
    foreach ($kToFix as $k) {
        $conn->executeStatement(
            "UPDATE ai_librarian_knowledge
             SET sources = ?, convergence_count = ?, updated_at = NOW()
             WHERE id = ?",
            [
                json_encode($k['sources_new'], JSON_UNESCAPED_UNICODE),
                $k['conv_new'],
                $k['id'],
            ]
        );
        $nK++;
    }
    $nR = 0;
    foreach ($rToFix as $r) {
        $conn->executeStatement(
            "UPDATE ai_librarian_relation
             SET sources = ?, updated_at = NOW()
             WHERE id = ?",
            [
                json_encode($r['sources_new'], JSON_UNESCAPED_UNICODE),
                $r['id'],
            ]
        );
        $nR++;
    }
    $conn->commit();
    echo "  Knowledge dedup   : {$nK}\n";
    echo "  Relations dedup   : {$nR}\n";
    echo "\nOK.\n";
} catch (\Throwable $e) {
    $conn->rollBack();
    fwrite(STDERR, "! ERREUR : " . $e->getMessage() . "\n");
    exit(1);
}
