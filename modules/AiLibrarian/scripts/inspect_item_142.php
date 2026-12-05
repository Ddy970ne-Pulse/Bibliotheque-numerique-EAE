<?php
require '/var/www/html/bootstrap.php';
$config = require '/var/www/html/application/config/application.config.php';
$app = \Omeka\Mvc\Application::init($config);
$sm = $app->getServiceManager();

$itemId = (int)($argv[1] ?? 142);

$api = $sm->get('Omeka\ApiManager');
try {
    $item = $api->read('items', $itemId)->getContent();
} catch (\Exception $e) {
    fwrite(STDERR, "Item #$itemId introuvable : " . $e->getMessage() . "\n");
    exit(1);
}

echo "=== ITEM #$itemId ===\n";
echo 'TITLE : ' . $item->displayTitle() . "\n";
echo 'CLASS : ' . ($item->resourceClass() ? $item->resourceClass()->term() : '(none)') . "\n\n";
echo "-- Proprietes --\n";
foreach ($item->values() as $term => $vals) {
    foreach ($vals['values'] as $v) {
        $s = (string)$v;
        echo '  ' . $term . ' = ' . mb_substr($s, 0, 150) . (mb_strlen($s) > 150 ? '...' : '') . "\n";
    }
}

echo "\n=== TABLES AI ===\n";
$em = $sm->get('Omeka\EntityManager');
$conn = $em->getConnection();
$tables = $conn->fetchAllAssociative("SHOW TABLES LIKE 'ai_librarian%'");
foreach ($tables as $t) {
    echo '  ' . implode(' / ', array_values($t)) . "\n";
}

echo "\n=== CHUNKS pour #$itemId ===\n";
try {
    $row = $conn->fetchAssociative(
        'SELECT COUNT(*) AS n, AVG(LENGTH(chunk_text)) AS avg_len FROM ai_librarian_chunk WHERE item_id = ?',
        [$itemId]
    );
    echo 'Chunks : ' . $row['n'] . ' (long. moy. ' . round($row['avg_len'] ?? 0) . " car)\n";
    $sample = $conn->fetchAllAssociative(
        'SELECT chunk_index, LEFT(chunk_text, 300) AS preview FROM ai_librarian_chunk WHERE item_id = ? ORDER BY chunk_index LIMIT 3',
        [$itemId]
    );
    foreach ($sample as $c) {
        echo "\n  Chunk #" . $c['chunk_index'] . " :\n  " . $c['preview'] . "...\n";
    }
} catch (\Exception $e) {
    echo "Erreur : " . $e->getMessage() . "\n";
}
