<?php
/**
 * Affiche toutes les corrections doctrinales detectees par le KnowledgeExtractor.
 *
 * Une correction c'est une affirmation qui remplace une affirmation anterieure
 * (chainee via corrects_id + superseded_by_id + is_current=0 sur l'ancienne).
 *
 * Usage :
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/show_corrections.php
 */
chdir('/var/www/html');
require '/var/www/html/bootstrap.php';

$config = require '/var/www/html/application/config/application.config.php';
$app = \Omeka\Mvc\Application::init($config);
$services = $app->getServiceManager();
$conn = $services->get('Omeka\Connection');

// Detecte les colonnes disponibles pour eviter les erreurs (schema V1.1 peut varier)
$colsRow = $conn->fetchAllAssociative("SHOW COLUMNS FROM ai_librarian_knowledge");
$cols = array_column($colsRow, 'Field');
$hasCorrects = in_array('corrects_id', $cols, true);
$hasSources = in_array('sources', $cols, true);
$hasConv = in_array('convergence_count', $cols, true);
$hasIsCurrent = in_array('is_current', $cols, true);

if (!$hasCorrects) {
    fwrite(STDERR, "! Colonne corrects_id absente de ai_librarian_knowledge. Colonnes : " . implode(',', $cols) . "\n");
    exit(1);
}

$sql = "SELECT
    n.id AS new_id, n.statement AS new_statement, n.status AS new_status,
    " . ($hasConv ? "n.convergence_count AS new_conv," : "0 AS new_conv,") . "
    " . ($hasSources ? "n.sources AS new_sources," : "'' AS new_sources,") . "
    o.id AS old_id, o.statement AS old_statement, o.status AS old_status,
    " . ($hasIsCurrent ? "o.is_current AS old_current," : "1 AS old_current,") . "
    n.created_at
FROM ai_librarian_knowledge n
JOIN ai_librarian_knowledge o ON o.id = n.corrects_id
ORDER BY n.created_at DESC";

$rows = $conn->fetchAllAssociative($sql);

echo "== Corrections doctrinales detectees (" . count($rows) . ") ==\n\n";

if (empty($rows)) {
    echo "  Aucune correction pour le moment.\n";
    exit(0);
}

foreach ($rows as $i => $r) {
    $num = $i + 1;
    echo "-- CORRECTION #{$num} --\n";
    echo "  Detectee le : {$r['created_at']}\n";
    echo "\n";
    echo "  ANCIENNE (#{$r['old_id']}, status={$r['old_status']}, is_current={$r['old_current']}) :\n";
    echo "    " . wordwrap($r['old_statement'], 90, "\n    ", true) . "\n";
    echo "\n";
    echo "  NOUVELLE (#{$r['new_id']}, status={$r['new_status']}, convergence={$r['new_conv']}) :\n";
    echo "    " . wordwrap($r['new_statement'], 90, "\n    ", true) . "\n";
    echo "\n";

    // Sources : soit JSON dans une colonne, soit une table dediee
    $itemIds = [];
    if ($hasSources && !empty($r['new_sources'])) {
        $decoded = json_decode($r['new_sources'], true);
        if (is_array($decoded)) {
            foreach ($decoded as $s) {
                if (isset($s['item_id'])) $itemIds[] = $s['item_id'];
            }
            $itemIds = array_unique($itemIds);
        }
    }
    if (!empty($itemIds)) {
        echo "  Sources (items) : #" . implode(', #', $itemIds) . "\n";
    }
    echo str_repeat("-", 80) . "\n\n";
}

echo "\n== Recap ==\n";
echo "  Corrections detectees : " . count($rows) . "\n";
if ($hasIsCurrent) {
    $obsoletes = $conn->fetchOne("SELECT COUNT(*) FROM ai_librarian_knowledge WHERE is_current = 0");
    echo "  Affirmations obsoletes (is_current=0) : {$obsoletes}\n";
}
