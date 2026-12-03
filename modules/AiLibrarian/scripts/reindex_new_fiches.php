<?php
/**
 * Réindexe les 14 nouvelles fiches doctrinales (items 1944 à 1957) créées
 * par import_validated_fiches.php. Contrairement à reindex_one.php, ce
 * script instancie le CorpusIndexer avec la connexion pgvector pour
 * bénéficier de la sync automatique (patch task #36).
 *
 * Usage :
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/reindex_new_fiches.php
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/reindex_new_fiches.php 1944 1945 1946
 */
chdir('/var/www/html');
require 'bootstrap.php';
require '/var/www/html/modules/AiLibrarian/vendor/autoload.php';

$app = \Laminas\Mvc\Application::init(require 'application/config/application.config.php');
$container = $app->getServiceManager();

$api = $container->get('Omeka\ApiManager');
$connection = $container->get('Omeka\Connection');
$settings = $container->get('Omeka\Settings');

// IDs des items à réindexer : args CLI ou par défaut 1944-1957
$argIds = array_slice($argv, 1);
$itemIds = !empty($argIds)
    ? array_map('intval', $argIds)
    : range(1944, 1957);

echo "Items à réindexer : " . implode(', ', $itemIds) . PHP_EOL;

// Provider embeddings
$voyageKey = $settings->get('ailibrarian_voyage_api_key')
    ?: (getenv('VOYAGE_API_KEY') ?: null);
if (!empty($voyageKey)) {
    $provider = new \AiLibrarian\Service\Embedding\VoyageEmbeddingProvider($voyageKey);
    echo "Provider : voyage-3" . PHP_EOL;
} else {
    $provider = new \AiLibrarian\Service\Embedding\LocalHashEmbeddingProvider();
    echo "Provider : local-hash (fallback)" . PHP_EOL;
}

// Connexion pgvector (même bloc que module.config.php)
$pgvector = null;
$pgHost = getenv('VECTORS_HOST');
if ($pgHost) {
    try {
        $pgvector = new \PDO(
            sprintf(
                'pgsql:host=%s;port=%s;dbname=%s',
                $pgHost,
                getenv('VECTORS_PORT') ?: '5432',
                getenv('VECTORS_DATABASE') ?: 'vectors'
            ),
            getenv('VECTORS_USER') ?: 'vectors',
            getenv('VECTORS_PASSWORD') ?: '',
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
        );
        echo "pgvector : connecté ({$pgHost})" . PHP_EOL;
    } catch (\PDOException $e) {
        echo "pgvector : indisponible ({$e->getMessage()})" . PHP_EOL;
    }
}

$indexer = new \AiLibrarian\Service\CorpusIndexer($api, $connection, $provider, $pgvector);

$totalStart = time();
$ok = 0; $ko = 0;
foreach ($itemIds as $itemId) {
    $start = time();
    try {
        $indexer->reindexItemById($itemId);
        $dur = time() - $start;
        $chunks = (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM ai_librarian_chunk WHERE item_id = ?',
            [$itemId]
        );
        $vecs = 0;
        if ($pgvector) {
            $stmt = $pgvector->prepare('SELECT COUNT(*) FROM embeddings WHERE item_id = :id');
            $stmt->execute(['id' => $itemId]);
            $vecs = (int) $stmt->fetchColumn();
        }
        echo sprintf(
            "  ✓ #%d  %2ds  %d chunks  %d vecteurs pgvector%s",
            $itemId, $dur, $chunks, $vecs, PHP_EOL
        );
        $ok++;
    } catch (\Throwable $e) {
        echo sprintf("  ✗ #%d : %s%s", $itemId, $e->getMessage(), PHP_EOL);
        $ko++;
    }
}

$totalDur = time() - $totalStart;
echo PHP_EOL;
echo "Terminé en {$totalDur}s : {$ok} OK, {$ko} KO." . PHP_EOL;
