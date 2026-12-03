<?php
/**
 * Test manuel de KnowledgeExtractor sur un item Omeka.
 *
 * Usage :
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/test_knowledge_extract.php <item_id>
 *
 * Ex. :
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/test_knowledge_extract.php 1937
 *
 * N'ecrit RIEN en base. Affiche juste le JSON extrait par Haiku, pour que
 * tu voies ce que le Living Doctrine Agent va proposer avant de le persister.
 */
chdir('/var/www/html');
require '/var/www/html/bootstrap.php';
require '/var/www/html/modules/AiLibrarian/vendor/autoload.php';

if ($argc < 2) {
    fwrite(STDERR, "Usage : php test_knowledge_extract.php <item_id>\n");
    exit(1);
}
$itemId = (int) $argv[1];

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

// Lit l'item pour l'affichage
try {
    $item = $api->read('items', $itemId)->getContent();
} catch (\Throwable $e) {
    fwrite(STDERR, "! Item #{$itemId} introuvable : " . $e->getMessage() . "\n");
    exit(1);
}

echo "== Test extraction item #{$itemId} ==\n";
echo "Titre  : " . $item->displayTitle() . "\n";
$rc = $item->resourceClass();
echo "Classe : " . ($rc ? $rc->label() : 'aucune') . "\n";
echo "Modele : {$modelHaiku}\n\n";

$t0 = microtime(true);
try {
    $result = $extractor->extract($itemId);
} catch (\Throwable $e) {
    fwrite(STDERR, "! Erreur extraction : " . $e->getMessage() . "\n");
    exit(1);
}
$dur = round(microtime(true) - $t0, 1);

echo "Duree     : {$dur}s\n";
echo "Chunks    : {$result['meta']['chunks_used']}\n\n";

// === Concepts ===
echo "-- CONCEPTS extraits (" . count($result['concepts']) . ") --\n";
foreach ($result['concepts'] as $i => $c) {
    echo sprintf("  [%d] %s (%s)\n", $i + 1, $c['name'], $c['type']);
    if (!empty($c['aliases'])) {
        echo "      aliases : " . implode(', ', $c['aliases']) . "\n";
    }
    if (!empty($c['description'])) {
        echo "      -> " . mb_substr($c['description'], 0, 120) . "\n";
    }
}
echo "\n";

// === Affirmations ===
echo "-- AFFIRMATIONS DOCTRINALES (" . count($result['affirmations']) . ") --\n";
foreach ($result['affirmations'] as $i => $a) {
    echo sprintf("  [%d] (%s) %s\n", $i + 1, $a['category'], $a['statement']);
    if (!empty($a['concepts'])) {
        echo "      concepts : " . implode(', ', $a['concepts']) . "\n";
    }
    if (!empty($a['sources'])) {
        $nSources = count($a['sources']);
        echo "      sources : {$nSources} chunk(s) attribue(s)\n";
    }
}
echo "\n";

// === Relations ===
echo "-- RELATIONS DU GRAPHE (" . count($result['relations']) . ") --\n";
foreach ($result['relations'] as $i => $r) {
    echo sprintf("  [%d] %s --%s--> %s\n",
        $i + 1, $r['subject'], $r['predicate'], $r['object']);
}
echo "\n";

// === Corrections ===
if (!empty($result['corrects'])) {
    echo "-- CORRECTIONS DOCTRINALES (" . count($result['corrects']) . ") --\n";
    foreach ($result['corrects'] as $i => $c) {
        echo sprintf("  [%d] ANCIENNE : %s\n", $i + 1, $c['old_statement']);
        echo sprintf("      NOUVELLE : %s\n", $c['new_statement']);
        echo sprintf("      RAISON   : %s\n", $c['reason']);
    }
    echo "\n";
}

// === JSON complet en fin ===
echo "== JSON COMPLET ==\n";
echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
