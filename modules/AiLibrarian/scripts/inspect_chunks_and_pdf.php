<?php
require '/var/www/html/bootstrap.php';
$config = require '/var/www/html/application/config/application.config.php';
$app = \Omeka\Mvc\Application::init($config);
$conn = $app->getServiceManager()->get('Omeka\EntityManager')->getConnection();

$itemId = (int)($argv[1] ?? 142);

echo "=== CHUNKS CONTENT pour #$itemId (premiers 3) ===\n\n";
$rows = $conn->fetchAllAssociative(
    'SELECT chunk_index, LEFT(content, 500) AS preview FROM ai_librarian_chunk WHERE item_id = ? ORDER BY chunk_index LIMIT 3',
    [$itemId]
);
foreach ($rows as $r) {
    echo "--- Chunk #" . $r['chunk_index'] . " ---\n";
    echo $r['preview'] . "...\n\n";
}

echo "=== 3 MODES PDFTOTEXT sur Le_Peche-04 ===\n\n";
$pdf = '/gdrive/Etudes/Transcriptions_EAE/2026-05-16-EVE-PB-Le_Péché-04.pdf';
if (!file_exists($pdf)) {
    echo "PDF introuvable : $pdf\n";
    exit(1);
}

foreach (['default' => '', 'layout' => '-layout', 'raw' => '-raw'] as $label => $flag) {
    echo "--- MODE: $label ---\n";
    $cmd = "pdftotext -enc UTF-8 $flag " . escapeshellarg($pdf) . " - 2>/dev/null";
    $out = shell_exec($cmd);
    echo mb_substr($out, 0, 800) . "\n\n";
}
