<?php
/**
 * Sync des embeddings d'un ou plusieurs items depuis MySQL (ai_librarian_chunk)
 * vers pgvector (embeddings). À lancer après reindex_one.php pour propager
 * les nouveaux embeddings dans l'index vectoriel utilisé par la recherche.
 *
 * Le CorpusIndexer::indexItem() ne synchronise pas pgvector — bug à patcher
 * à terme, workaround ici en attendant.
 *
 * Usage :
 *   docker compose exec omeka php modules/AiLibrarian/scripts/sync_items_to_pgvector.php 983 1937
 */

if ($argc < 2) {
    fwrite(STDERR, "Usage: php sync_items_to_pgvector.php <item_id> [<item_id>...]\n");
    exit(1);
}

$itemIds = array_map('intval', array_slice($argv, 1));

$mysql = new PDO(
    'mysql:host=' . (getenv('MYSQL_HOST') ?: 'db')
    . ';dbname=' . (getenv('MYSQL_DATABASE') ?: 'omeka')
    . ';charset=utf8mb4',
    getenv('MYSQL_USER') ?: 'omeka',
    getenv('MYSQL_PASSWORD') ?: 'omeka_local_pwd_2026',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$pg = new PDO(
    'pgsql:host=' . (getenv('VECTORS_HOST') ?: 'vectors')
    . ';port=' . (getenv('VECTORS_PORT') ?: '5432')
    . ';dbname=' . (getenv('VECTORS_DATABASE') ?: 'vectors'),
    getenv('VECTORS_USER') ?: 'vectors',
    getenv('VECTORS_PASSWORD') ?: 'vectors_local_pwd_2026',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$deleteStmt = $pg->prepare('DELETE FROM embeddings WHERE item_id = :id');
$insertStmt = $pg->prepare(
    'INSERT INTO embeddings (chunk_id, item_id, embedding, embedding_provider)
     VALUES (:chunk_id, :item_id, :embedding::vector, :provider)'
);
$selectStmt = $mysql->prepare(
    'SELECT id, item_id, embedding, embedding_provider
     FROM ai_librarian_chunk
     WHERE item_id = :id
     ORDER BY id'
);

$totalInserted = 0;

foreach ($itemIds as $itemId) {
    $pg->beginTransaction();
    try {
        $deleteStmt->execute(['id' => $itemId]);

        $selectStmt->execute(['id' => $itemId]);
        $rows = $selectStmt->fetchAll(PDO::FETCH_ASSOC);

        $inserted = 0;
        foreach ($rows as $row) {
            $vec = json_decode($row['embedding'], true);
            if (!is_array($vec)) {
                fwrite(STDERR, "  ! chunk {$row['id']}: embedding JSON invalide, ignoré\n");
                continue;
            }
            $vecStr = '[' . implode(',', $vec) . ']';
            $insertStmt->execute([
                'chunk_id' => (int) $row['id'],
                'item_id'  => (int) $row['item_id'],
                'embedding' => $vecStr,
                'provider' => $row['embedding_provider'],
            ]);
            $inserted++;
        }

        $pg->commit();
        $totalInserted += $inserted;
        echo "Item #{$itemId}: {$inserted} chunks synchronisés vers pgvector.\n";
    } catch (\Throwable $e) {
        $pg->rollBack();
        fwrite(STDERR, "Item #{$itemId}: ÉCHEC — " . $e->getMessage() . "\n");
    }
}

echo "\nTotal : {$totalInserted} embeddings insérés dans pgvector.\n";
