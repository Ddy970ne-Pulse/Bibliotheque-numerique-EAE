<?php
/**
 * Nettoie les extractions faites par erreur depuis les items de taxonomie.
 *
 * Les classes Auteur, Theme, LignePropetique, BaliseTemporelle, Evenement,
 * Contexte sont des meta-concepts (grille d'analyse), pas du contenu
 * doctrinal. Extraire des connaissances depuis ces items produit du bruit.
 *
 * Regle de suppression safe (on ne supprime QUE si la source unique est taxo):
 *  - Concepts    : mention_count=1 AND first_source_item_id IN taxoIds
 *  - Knowledge   : TOUTES les sources (JSON) sont dans taxoIds
 *  - Relations   : TOUTES les sources (JSON) sont dans taxoIds
 *  - Logs        : item_id IN taxoIds (pour permettre re-batch)
 *
 * Les concepts renforces par d'autres items non-taxo sont preserves.
 *
 * Usage :
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/cleanup_taxonomy_extractions.php --dry-run
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/cleanup_taxonomy_extractions.php --confirm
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

$TAXO_CLASSES = ['Auteur', 'Theme', 'LignePropetique', 'BaliseTemporelle', 'Evenement', 'Contexte'];

echo "== Cleanup extractions taxonomiques ==\n";
echo "Mode : " . ($dryRun ? "DRY-RUN (aucune modification)" : "CONFIRM (execution reelle)") . "\n";
echo "Classes visees : " . implode(', ', $TAXO_CLASSES) . "\n\n";

// 1. IDs des items de taxonomie
$in = implode(',', array_fill(0, count($TAXO_CLASSES), '?'));
$sql = "SELECT r.id, rc.local_name AS classe
        FROM resource r
        JOIN resource_class rc ON rc.id = r.resource_class_id
        WHERE r.resource_type = ?
          AND rc.local_name IN ($in)
        ORDER BY r.id ASC";
$taxoItems = $conn->fetchAllAssociative($sql, array_merge(['Omeka\\Entity\\Item'], $TAXO_CLASSES));

$taxoIds = array_map('intval', array_column($taxoItems, 'id'));
echo "Items de taxonomie trouves : " . count($taxoIds) . "\n";
if (empty($taxoIds)) { echo "Rien a nettoyer.\n"; exit(0); }

$byClass = [];
foreach ($taxoItems as $it) $byClass[$it['classe']] = ($byClass[$it['classe']] ?? 0) + 1;
foreach ($byClass as $c => $n) echo "  {$c} : {$n}\n";
echo "\n";

$taxoIdSet = array_flip($taxoIds);
$idsIn = implode(',', $taxoIds);

// 2. Analyse concept : ceux dont first_source est taxo ET mention_count=1
$concepts = $conn->fetchAllAssociative(
    "SELECT id, name, mention_count FROM ai_librarian_concept
     WHERE first_source_item_id IN ({$idsIn})"
);
$conceptToDelete = [];
$conceptToKeep = [];
foreach ($concepts as $c) {
    if ((int) $c['mention_count'] === 1) $conceptToDelete[] = (int) $c['id'];
    else $conceptToKeep[] = $c;
}

// 3. Analyse knowledge : toutes les sources dans taxo
$allKnowledge = $conn->fetchAllAssociative("SELECT id, statement, sources FROM ai_librarian_knowledge");
$knowledgeToDelete = [];
foreach ($allKnowledge as $k) {
    $sources = json_decode($k['sources'] ?? '[]', true) ?: [];
    if (empty($sources)) continue;
    $allInTaxo = true;
    foreach ($sources as $s) {
        $iid = (int) ($s['item_id'] ?? 0);
        if (!$iid || !isset($taxoIdSet[$iid])) { $allInTaxo = false; break; }
    }
    if ($allInTaxo) $knowledgeToDelete[] = (int) $k['id'];
}

// 4. Analyse relations : toutes les sources dans taxo
$allRelations = $conn->fetchAllAssociative("SELECT id, sources FROM ai_librarian_relation");
$relationToDelete = [];
foreach ($allRelations as $r) {
    $sources = json_decode($r['sources'] ?? '[]', true) ?: [];
    if (empty($sources)) continue;
    $allInTaxo = true;
    foreach ($sources as $s) {
        $iid = (int) ($s['item_id'] ?? 0);
        if (!$iid || !isset($taxoIdSet[$iid])) { $allInTaxo = false; break; }
    }
    if ($allInTaxo) $relationToDelete[] = (int) $r['id'];
}

// 5. Logs
$logCount = (int) $conn->fetchOne("SELECT COUNT(*) FROM ai_librarian_extraction_log WHERE item_id IN ({$idsIn})");

echo "== A nettoyer ==\n";
echo "  Concepts supprimes (mention_count=1)  : " . count($conceptToDelete) . "\n";
echo "  Concepts preserves (multi-sources)    : " . count($conceptToKeep) . "\n";
echo "  Knowledge supprimes (100% taxo)       : " . count($knowledgeToDelete) . "\n";
echo "  Relations supprimees (100% taxo)      : " . count($relationToDelete) . "\n";
echo "  Extraction logs supprimes             : {$logCount}\n";

if ($dryRun) {
    echo "\n[DRY-RUN] Aucune modification. Relance avec --confirm pour executer.\n";
    exit(0);
}

echo "\n== Execution ==\n";
$conn->beginTransaction();
try {
    $totals = ['concept' => 0, 'knowledge' => 0, 'relation' => 0, 'log' => 0];

    if (!empty($conceptToDelete)) {
        $totals['concept'] = $conn->executeStatement(
            "DELETE FROM ai_librarian_concept WHERE id IN (" . implode(',', $conceptToDelete) . ")"
        );
    }
    if (!empty($knowledgeToDelete)) {
        $totals['knowledge'] = $conn->executeStatement(
            "DELETE FROM ai_librarian_knowledge WHERE id IN (" . implode(',', $knowledgeToDelete) . ")"
        );
    }
    if (!empty($relationToDelete)) {
        $totals['relation'] = $conn->executeStatement(
            "DELETE FROM ai_librarian_relation WHERE id IN (" . implode(',', $relationToDelete) . ")"
        );
    }
    $totals['log'] = $conn->executeStatement(
        "DELETE FROM ai_librarian_extraction_log WHERE item_id IN ({$idsIn})"
    );

    $conn->commit();
    echo "  Concepts supprimes  : {$totals['concept']}\n";
    echo "  Knowledge supprimes : {$totals['knowledge']}\n";
    echo "  Relations supprimees: {$totals['relation']}\n";
    echo "  Logs supprimes      : {$totals['log']}\n";
    echo "\nOK. Base nettoyee.\n";
} catch (\Throwable $e) {
    $conn->rollBack();
    fwrite(STDERR, "! ERREUR, rollback : " . $e->getMessage() . "\n");
    exit(1);
}

// Recap
echo "\n== Etat final ==\n";
foreach (['concept', 'knowledge', 'relation'] as $t) {
    $n = $conn->fetchOne("SELECT COUNT(*) FROM ai_librarian_{$t}");
    echo "  {$t}   : {$n}\n";
}
$logs = $conn->fetchOne("SELECT COUNT(*) FROM ai_librarian_extraction_log");
echo "  logs        : {$logs}\n";
