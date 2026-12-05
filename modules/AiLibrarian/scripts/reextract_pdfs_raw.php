<?php
/**
 * Re-extrait bibo:content et dcterms:description pour tous les items mvt:Etude
 * qui proviennent de PDF edenaeden, en mode pdftotext -raw.
 *
 * Usage : php reextract_pdfs_raw.php            (dry-run)
 *         php reextract_pdfs_raw.php --apply    (applique)
 */
chdir('/var/www/html');
require '/var/www/html/bootstrap.php';
$config = require '/var/www/html/application/config/application.config.php';
$app = \Omeka\Mvc\Application::init($config);
$services = $app->getServiceManager();
$api = $services->get('Omeka\ApiManager');
$em = $services->get('Omeka\EntityManager');
$conn = $em->getConnection();

$apply = in_array('--apply', $argv, true);

$admin = $em->getRepository(\Omeka\Entity\User::class)->findOneBy(['role' => 'global_admin']);
$services->get('Omeka\AuthenticationService')->getStorage()->write($admin);

// Props
$pBibo   = $conn->fetchOne("SELECT id FROM property WHERE vocabulary_id=(SELECT id FROM vocabulary WHERE prefix='bibo') AND local_name='content'");
$pDesc   = $conn->fetchOne("SELECT id FROM property WHERE vocabulary_id=(SELECT id FROM vocabulary WHERE prefix='dcterms') AND local_name='description'");

$items = $api->search('items', [
    'resource_class' => 'mvt:Etude',
    'limit' => 500,
])->getContent();

echo "Mode : " . ($apply ? "APPLY" : "DRY RUN") . "  |  Items trouves : " . count($items) . "\n\n";
$pdfDir = '/gdrive/Etudes/Transcriptions_EAE';
$ok = 0; $skip = 0; $err = 0;

foreach ($items as $item) {
    $identifier = null;
    foreach ($item->value('dcterms:identifier', ['all' => true]) as $v) {
        $identifier = (string)$v; break;
    }
    if (!$identifier) { $skip++; continue; }
    $pdfPath = "$pdfDir/$identifier.pdf";
    if (!file_exists($pdfPath)) {
        echo "! #" . $item->id() . " PDF manquant : $identifier.pdf\n";
        $err++; continue;
    }

    $out = [];
    exec("pdftotext -enc UTF-8 -raw " . escapeshellarg($pdfPath) . " - 2>/dev/null", $out);
    $text = implode("\n", $out);
    if (class_exists('\Normalizer')) {
        $text = \Normalizer::normalize($text, \Normalizer::FORM_C) ?: $text;
    }
    $html = "<pre>" . htmlspecialchars($text) . "</pre>";
    $desc = mb_substr(preg_replace('/\s+/u', ' ', $text), 0, 300);

    echo ($apply ? '+ ' : '~ ') . '#' . $item->id() . ' ' . $identifier . ' (' . mb_strlen($text) . " car)\n";

    if ($apply) {
        // UPDATE via SQL direct pour eviter tous les validators Omeka
        $conn->executeStatement(
            "DELETE FROM value WHERE resource_id = ? AND property_id IN (?, ?)",
            [$item->id(), $pBibo, $pDesc]
        );
        $conn->executeStatement(
            "INSERT INTO value (resource_id, property_id, type, value, is_public) VALUES (?, ?, 'literal', ?, 1)",
            [$item->id(), $pBibo, $html]
        );
        $conn->executeStatement(
            "INSERT INTO value (resource_id, property_id, type, value, is_public) VALUES (?, ?, 'literal', ?, 1)",
            [$item->id(), $pDesc, $desc]
        );
        // Purger les chunks pour que reindex.php les recree avec le texte propre
        $conn->executeStatement("DELETE FROM ai_librarian_chunk WHERE item_id = ?", [$item->id()]);
    }
    $ok++;
}

echo "\nResume : $ok traites, $skip sans identifier, $err PDF manquants\n";
if ($apply) {
    echo "\nProchain pas : docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/reindex.php\n";
}
