<?php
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

$pBibo = $conn->fetchOne("SELECT id FROM property WHERE vocabulary_id=(SELECT id FROM vocabulary WHERE prefix='bibo') AND local_name='content'");
$pDesc = $conn->fetchOne("SELECT id FROM property WHERE vocabulary_id=(SELECT id FROM vocabulary WHERE prefix='dcterms') AND local_name='description'");

$pdfDir = '/gdrive/Etudes/Transcriptions_EAE';

$items = $api->search('items', [
    'resource_class' => 'mvt:Etude',
    'limit' => 500,
])->getContent();

echo "Mode : " . ($apply ? "APPLY" : "DRY RUN") . "  |  " . count($items) . " items mvt:Etude\n";
echo "Coupe le cartouche initial avant le premier '-----' ou 'Table des matieres'\n\n";

$ok = 0; $skipNoPdf = 0; $noCartouche = 0;

foreach ($items as $item) {
    $identifier = null;
    foreach ($item->value('dcterms:identifier', ['all' => true]) as $v) {
        $identifier = (string)$v; break;
    }
    if (!$identifier) continue;
    $pdfPath = "$pdfDir/$identifier.pdf";
    if (!file_exists($pdfPath)) { $skipNoPdf++; continue; }

    $out = [];
    exec("pdftotext -enc UTF-8 -raw " . escapeshellarg($pdfPath) . " - 2>/dev/null", $out);
    $text = implode("\n", $out);
    if (class_exists('\Normalizer')) {
        $text = \Normalizer::normalize($text, \Normalizer::FORM_C) ?: $text;
    }

    $originalLen = mb_strlen($text);
    $cutAt = -1;
    $cutMarker = null;
    foreach (["\n-----", "Table des matières", "TABLE DES MATIÈRES", "Table des matieres"] as $marker) {
        $pos = mb_strpos($text, $marker);
        if ($pos !== false && $pos > 100 && $pos < 3500) {
            if ($cutAt === -1 || $pos < $cutAt) {
                $cutAt = $pos;
                $cutMarker = $marker;
            }
        }
    }
    if ($cutAt > 0) {
        $text = mb_substr($text, $cutAt);
        $text = ltrim($text, "\n- ");
        $gain = $originalLen - mb_strlen($text);
        echo ($apply ? '+ ' : '~ ') . '#' . $item->id() . ' coupe ' . $gain . ' car (marqueur: ' . trim($cutMarker) . ")\n";
    } else {
        $noCartouche++;
        continue;
    }

    if (mb_strlen(trim($text)) < 100) continue;

    $html = "<pre>" . htmlspecialchars($text) . "</pre>";
    $desc = mb_substr(preg_replace('/\s+/u', ' ', $text), 0, 300);

    if ($apply) {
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
        $conn->executeStatement("DELETE FROM ai_librarian_chunk WHERE item_id = ?", [$item->id()]);
    }
    $ok++;
}

echo "\nResume : $ok traites, $skipNoPdf non-PDF, $noCartouche sans marqueur cartouche\n";
if ($apply) echo "\nProchain : docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/reindex.php\n";
