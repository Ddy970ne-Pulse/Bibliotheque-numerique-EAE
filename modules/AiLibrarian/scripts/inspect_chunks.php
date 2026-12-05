<?php
require '/var/www/html/bootstrap.php';
$config = require '/var/www/html/application/config/application.config.php';
$app = \Omeka\Mvc\Application::init($config);
$conn = $app->getServiceManager()->get('Omeka\EntityManager')->getConnection();

echo "=== STRUCTURE ai_librarian_chunk ===\n";
$cols = $conn->fetchAllAssociative('DESCRIBE ai_librarian_chunk');
foreach ($cols as $c) {
    echo '  ' . $c['Field'] . ' : ' . $c['Type'] . "\n";
}

echo "\n=== CHUNKS par item (top 10) ===\n";
$rows = $conn->fetchAllAssociative('SELECT item_id, COUNT(*) as n FROM ai_librarian_chunk GROUP BY item_id ORDER BY n DESC LIMIT 10');
foreach ($rows as $r) echo '  item #' . $r['item_id'] . ' : ' . $r['n'] . " chunks\n";

echo "\n=== CHUNKS #142 et #143 ===\n";
$rows = $conn->fetchAllAssociative('SELECT item_id, COUNT(*) as n FROM ai_librarian_chunk WHERE item_id IN (142, 143) GROUP BY item_id');
foreach ($rows as $r) echo '  item #' . $r['item_id'] . ' : ' . $r['n'] . " chunks\n";
