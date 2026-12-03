<?php
/**
 * Cleanup des doublons Firebase ↔ Google Drive identifiés par
 * find_duplicates.php et validés manuellement.
 *
 * Comportement :
 *   1. Charge la liste hardcodée des IDs à supprimer (validée par Diego
 *      le 2026-08-26 : 10 GDrive + 3 Firebase).
 *   2. Pour chaque ID à supprimer, affiche le titre + stats de contenu.
 *   3. Purge les chunks MySQL (ai_librarian_chunk WHERE item_id) et les
 *      embeddings pgvector (embeddings WHERE item_id) avant de supprimer
 *      l'item via l'API Omeka (sinon on laisse des orphelins).
 *   4. Log dans /var/www/html/logs/cleanup_duplicates.log.
 *
 * Usage :
 *   Dry-run :  docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/cleanup_duplicates.php
 *   Apply :    docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/cleanup_duplicates.php --apply
 */
chdir('/var/www/html');
require '/var/www/html/bootstrap.php';

$apply = in_array('--apply', $argv, true);

// Liste validée par Diego le 2026-08-26 après revue du rapport find_duplicates.php
// (7 items Thèmes/Contextes ne sont PAS ici : ils sont préservés)
$toDelete = [
    // GDrive à supprimer (Firebase plus riche : contenu en dcterms:description)
    1983 => ['reason' => 'Cri Minuit Actes 27 : Firebase #1206 plus complet (99 vs 46 chunks)'],
    1984 => ['reason' => 'Cri Minuit Fatima : Firebase #1207 plus complet (82 vs 28)'],
    1985 => ['reason' => 'Cri Minuit Eglise Contrefaite : Firebase #1208 (70 vs 17)'],
    1987 => ['reason' => 'Cri Minuit Pyrrhus Poutine : Firebase #1730 nettement plus complet (188 vs 9)'],
    1988 => ['reason' => 'Cri Minuit Pyrrhus Guerres : Firebase #1209 (97 vs 43)'],
    1989 => ['reason' => 'Cri Minuit Guerre Info : Firebase #1210 (99 vs 46)'],
    1990 => ['reason' => 'Cri Minuit Cycle 10ans : PDF scan sans texte (1 chunk vide), Firebase #1211 (67 chunks)'],
    1995 => ['reason' => 'Pyrrhus Macedoine : Firebase #1216 (135 vs 81)'],
    1996 => ['reason' => 'Rois Dirigeants Presidents : Firebase #1217 (82 vs 28)'],

    // Firebase à supprimer (GDrive plus riche : contenu en bibo:content)
    1191 => ['reason' => 'Triple Nature Lhomme : GDrive #1980 (269) + #1981 (1064) apportent le contenu Prashant complet'],
    1213 => ['reason' => 'notes tl fatima 01 : GDrive #1992 (258 chunks, 100k bibo) plus fidèle au PDF source'],
    1214 => ['reason' => 'notes tl fatima 02 : GDrive #1993 (94 chunks) plus fidèle au PDF source'],
];

echo "Mode : " . ($apply ? "APPLY" : "DRY RUN") . "\n";
echo "Items à supprimer : " . count($toDelete) . "\n\n";

$config = require '/var/www/html/application/config/application.config.php';
$app = \Omeka\Mvc\Application::init($config);
$services = $app->getServiceManager();
$api = $services->get('Omeka\ApiManager');
$connection = $services->get('Omeka\Connection');

// Auth admin
$em = $services->get('Omeka\EntityManager');
$admin = $em->getRepository(\Omeka\Entity\User::class)->findOneBy(['role' => 'global_admin']);
$services->get('Omeka\AuthenticationService')->getStorage()->write($admin);

// Connexion pgvector pour purger les embeddings
$pgvector = null;
$pgHost = getenv('VECTORS_HOST');
if ($pgHost) {
    try {
        $pgvector = new \PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s',
                $pgHost, getenv('VECTORS_PORT') ?: '5432',
                getenv('VECTORS_DATABASE') ?: 'vectors'),
            getenv('VECTORS_USER') ?: 'vectors',
            getenv('VECTORS_PASSWORD') ?: '',
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
        );
    } catch (\PDOException $e) {
        fwrite(STDERR, "pgvector indisponible : {$e->getMessage()}\n");
    }
}

$logPath = '/var/www/html/logs/cleanup_duplicates.log';
$log = @fopen($logPath, 'a');
$logLine = function (string $msg) use ($log) {
    $line = date('Y-m-d H:i:s') . ' ' . $msg . "\n";
    echo $line;
    if ($log) fwrite($log, $line);
};

$logLine("Début cleanup — mode=" . ($apply ? "APPLY" : "DRY RUN"));

$done = 0; $errors = 0;
foreach ($toDelete as $id => $meta) {
    try {
        $item = $api->read('items', $id)->getContent();
        $title = $item->displayTitle();
        $chunksCount = (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM ai_librarian_chunk WHERE item_id=?', [$id]);
        $vecCount = 0;
        if ($pgvector) {
            $s = $pgvector->prepare('SELECT COUNT(*) FROM embeddings WHERE item_id=:id');
            $s->execute(['id' => $id]);
            $vecCount = (int) $s->fetchColumn();
        }
    } catch (\Throwable $e) {
        $logLine("  ✗ #{$id} lecture impossible : {$e->getMessage()}");
        $errors++;
        continue;
    }

    $logLine("  → #{$id} « {$title} »  ({$chunksCount} chunks, {$vecCount} pgvector)");
    $logLine("        motif : {$meta['reason']}");

    if (!$apply) {
        $done++;
        continue;
    }

    try {
        // 1. Purge chunks MySQL
        $connection->executeStatement(
            'DELETE FROM ai_librarian_chunk WHERE item_id = :id', ['id' => $id]);
        // 2. Purge embeddings pgvector
        if ($pgvector) {
            $del = $pgvector->prepare('DELETE FROM embeddings WHERE item_id = :id');
            $del->execute(['id' => $id]);
        }
        // 3. Supprime l'item via API Omeka (cascade sur medias, values, item_site…)
        $api->delete('items', $id);
        $logLine("        ✓ supprimé");
        $done++;
    } catch (\Throwable $e) {
        $logLine("        ✗ échec suppression : {$e->getMessage()}");
        $errors++;
    }
}

$logLine("Terminé — {$done} " . ($apply ? "supprimés" : "à supprimer") . ", {$errors} erreurs");
if ($log) fclose($log);
