<?php
/**
 * Test rapide de KnowledgeStore::searchValidated().
 *
 * Verifie que la recherche trouve bien les affirmations validees pour
 * quelques queries typiques du mouvement. Utile pour diagnostiquer si
 * V1.6 injecte bien le socle doctrinal.
 *
 * Usage :
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/test_knowledge_search.php
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/test_knowledge_search.php "Biden 7eme royaume"
 */
chdir('/var/www/html');
require '/var/www/html/bootstrap.php';

$config = require '/var/www/html/application/config/application.config.php';
$app = \Omeka\Mvc\Application::init($config);
$services = $app->getServiceManager();
$conn = $services->get('Omeka\Connection');

$store = new \AiLibrarian\Service\KnowledgeStore($conn);

// Sanity : compte les affirmations validees
$nbValidated = (int) $conn->fetchOne(
    "SELECT COUNT(*) FROM ai_librarian_knowledge WHERE status = 'validated' AND is_current = 1"
);
$nbTotal = (int) $conn->fetchOne("SELECT COUNT(*) FROM ai_librarian_knowledge");
echo "== Sanity ==\n";
echo "  Affirmations totales   : {$nbTotal}\n";
echo "  Validated + is_current : {$nbValidated}\n\n";

$queries = $argc > 1
    ? [$argv[1]]
    : ['Biden 7eme royaume', 'Loi du Dimanche', 'personnes parfaites Ciel', 'Trump prophetie', 'Ellen White'];

foreach ($queries as $q) {
    echo "== Query : \"{$q}\" ==\n";
    $rows = $store->searchValidated($q, 8);
    echo "  Resultats : " . count($rows) . "\n";
    foreach ($rows as $i => $r) {
        $conv = $r['convergence_count'] ?? 1;
        echo sprintf("  [%d] (conv=%d, %s) %s\n",
            $i + 1, $conv, $r['category'],
            mb_substr($r['statement'], 0, 100));
    }
    echo "\n";
}
