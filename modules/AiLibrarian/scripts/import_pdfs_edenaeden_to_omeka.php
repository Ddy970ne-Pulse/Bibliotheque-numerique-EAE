<?php
/**
 * Import des PDFs edenaeden.org/etudes/transcriptions/ dans Omeka.
 *
 * Prérequis :
 *   - Avoir lancé scrape_edenaeden_transcriptions.py --apply côté Python
 *     (il remplit le CSV edenaeden_nouveautes_transcriptions.csv + télécharge
 *     les PDFs dans D:\\Google Drive\\Eden A Eden\\Etudes\\Transcriptions_EAE\\)
 *   - Le dossier Transcriptions_EAE/ est accessible depuis le container
 *     (bind-mount déjà présent via /gdrive_transcriptions_eae ou chemin monté)
 *
 * Actions pour chaque PDF :
 *   1. Dédup strict via dcterms:identifier = basename sans ext
 *   2. Si nouveau :
 *      - Extrait texte via pdftotext (installé dans l'image Omeka)
 *      - Crée item mvt:Etude avec :
 *          dcterms:title, dcterms:date, dcterms:creator (author),
 *          dcterms:source (URL PDF edenaeden.org),
 *          mvt:youtubeUrl (URL YouTube),
 *          dcterms:description (300 premiers car),
 *          bibo:content = texte complet HTML
 *      - Rattache au site + item set "Transcriptions édenaeden.org"
 *   3. Trigger indexItem() → embedding pgvector auto
 *
 * Usage :
 *   Dry :    docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/import_pdfs_edenaeden_to_omeka.php --site=ebibliotheque
 *   Apply :  docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/import_pdfs_edenaeden_to_omeka.php --site=ebibliotheque --apply
 *
 * Filtre optionnel par date minimum (format YYYY-MM-DD) :
 *   ... --since=2026-09-26
 */
chdir('/var/www/html');
require '/var/www/html/bootstrap.php';

$apply = in_array('--apply', $argv, true);
$siteSlug = 'eae';
$since = null;
foreach ($argv as $a) {
    if (strpos($a, '--site=') === 0) $siteSlug = substr($a, 7);
    if (strpos($a, '--since=') === 0) $since = substr($a, 8);
}

$config = require '/var/www/html/application/config/application.config.php';
$app = \Omeka\Mvc\Application::init($config);
$services = $app->getServiceManager();
$api = $services->get('Omeka\ApiManager');

$em = $services->get('Omeka\EntityManager');
$admin = $em->getRepository(\Omeka\Entity\User::class)->findOneBy(['role' => 'global_admin']);
$services->get('Omeka\AuthenticationService')->getStorage()->write($admin);
echo "Auth : {$admin->getEmail()}\n";

// Site
$sites = $api->search('sites', ['slug' => $siteSlug, 'limit' => 1])->getContent();
if (empty($sites)) {
    $sites = $api->search('sites', ['limit' => 1])->getContent();
    if (empty($sites)) { fwrite(STDERR, "Aucun site Omeka.\n"); exit(1); }
}
$siteId = $sites[0]->id();
echo "Site : #$siteId (slug={$sites[0]->slug()})\n";

// Classe mvt:Etude
$classes = $api->search('resource_classes', ['term' => 'mvt:Etude', 'limit' => 1])->getContent();
if (empty($classes)) { fwrite(STDERR, "Classe mvt:Etude introuvable.\n"); exit(1); }
$classId = $classes[0]->id();
echo "Classe : mvt:Etude #$classId\n";

// Propriétés
function pid($api, $term) {
    $r = $api->search('properties', ['term' => $term, 'limit' => 1])->getContent();
    return empty($r) ? null : $r[0]->id();
}
$props = [
    'dcterms:title'       => pid($api, 'dcterms:title'),
    'dcterms:identifier'  => pid($api, 'dcterms:identifier'),
    'dcterms:date'        => pid($api, 'dcterms:date'),
    'dcterms:creator'     => pid($api, 'dcterms:creator'),
    'dcterms:source'      => pid($api, 'dcterms:source'),
    'dcterms:description' => pid($api, 'dcterms:description'),
    'dcterms:language'    => pid($api, 'dcterms:language'),
    'dcterms:format'      => pid($api, 'dcterms:format'),
    'bibo:content'        => pid($api, 'bibo:content'),
];

// Propriété custom mvt:youtubeUrl (crée si absent)
$conn = $em->getConnection();
$vocabId = $conn->fetchOne("SELECT id FROM vocabulary WHERE prefix='mvt' LIMIT 1");
$ytPropId = $conn->fetchOne(
    "SELECT id FROM property WHERE vocabulary_id=? AND local_name='youtubeUrl'", [$vocabId]
);
if (!$ytPropId && $apply) {
    $conn->executeStatement(
        "INSERT INTO property (owner_id, vocabulary_id, local_name, label, comment)
         VALUES (NULL, ?, 'youtubeUrl', 'URL YouTube', 'Lien vers la vidéo YouTube de l''étude correspondante.')",
        [$vocabId]
    );
    $ytPropId = $conn->lastInsertId();
    echo "+ Propriété mvt:youtubeUrl créée (id=$ytPropId)\n";
}

// CSV source
$csvPath = '/gdrive/edenaeden_nouveautes_transcriptions.csv';
if (!file_exists($csvPath)) {
    // Fallback : chemin via fiches_import si monté
    $csvPath = '/import/edenaeden_nouveautes_transcriptions.csv';
}
if (!file_exists($csvPath)) {
    fwrite(STDERR, "CSV introuvable. Options :\n");
    fwrite(STDERR, "  - Copie edenaeden_nouveautes_transcriptions.csv dans fiches_import/\n");
    fwrite(STDERR, "  - OU ajoute un bind-mount vers D:\\Google Drive\\Eden A Eden\\ dans docker-compose.yml\n");
    exit(1);
}
echo "CSV : $csvPath\n";
echo "Mode : " . ($apply ? "APPLY" : "DRY RUN") . "  |  since : " . ($since ?: 'aucun') . "\n\n";

// Dossier des PDFs (bind-mount à ajouter dans docker-compose.yml)
$pdfDir = '/gdrive/Etudes/Transcriptions_EAE';
if (!is_dir($pdfDir)) {
    $pdfDir = '/import/Transcriptions_EAE'; // fallback
}
echo "PDF dir : $pdfDir\n\n";

$fh = fopen($csvPath, 'r');
$header = fgetcsv($fh, 0, ';');
$ok = 0; $skip = 0; $err = 0; $filtered = 0;

while (($row = fgetcsv($fh, 0, ';')) !== false) {
    if (count($row) !== count($header)) continue;
    $data = array_combine($header, $row);
    $filename = $data['filename'];
    $baseId = pathinfo($filename, PATHINFO_FILENAME);

    // Filtre date
    if ($since && !empty($data['date'])) {
        // Format cellule : "24/10/2026" ou "2026-10-24"
        $d = $data['date'];
        if (preg_match('#(\d{2})/(\d{2})/(\d{4})#', $d, $m)) {
            $d = "{$m[3]}-{$m[2]}-{$m[1]}";
        }
        if (strcmp($d, $since) < 0) {
            $filtered++;
            continue;
        }
    }

    // Dédup
    $existing = $api->search('items', [
        'property' => [['property' => 'dcterms:identifier', 'type' => 'eq', 'text' => $baseId]],
        'limit' => 1,
    ])->getContent();
    if (!empty($existing)) {
        echo "= $baseId (déjà présent #" . $existing[0]->id() . ")\n";
        $skip++;
        continue;
    }

    $pdfPath = "$pdfDir/$filename";
    if (!file_exists($pdfPath)) {
        echo "! $baseId (PDF manquant : $pdfPath)\n";
        $err++;
        continue;
    }

    // Extraction texte en UTF-8 (sinon les accents sont corrompus)
    $text = '';
    if ($apply) {
        $out = [];
        exec("pdftotext -enc UTF-8 -nopgbrk " . escapeshellarg($pdfPath) . " - 2>/dev/null", $out);
        $text = implode("\n", $out);
        // Normaliser quand même : certains PDFs ont des caractères composés
        if (class_exists('\Normalizer')) {
            $text = \Normalizer::normalize($text, \Normalizer::FORM_C) ?: $text;
        }
    }
    $html = $text ? "<pre>" . htmlspecialchars($text) . "</pre>" : '';
    $desc = mb_substr(preg_replace('/\s+/u', ' ', $text), 0, 300);

    // Format date YYYY-MM-DD depuis la cellule
    $dateIso = $data['date'] ?? '';
    if (preg_match('#(\d{2})/(\d{2})/(\d{4})#', $dateIso, $m)) {
        $dateIso = "{$m[3]}-{$m[2]}-{$m[1]}";
    }

    $payload = [
        'o:resource_class' => ['o:id' => $classId],
        'o:site' => [['o:id' => $siteId]],
        'o:is_public' => true,
        'dcterms:title'       => [['type' => 'literal', 'property_id' => $props['dcterms:title'], '@value' => $data['title'] ?: $baseId]],
        'dcterms:identifier'  => [['type' => 'literal', 'property_id' => $props['dcterms:identifier'], '@value' => $baseId]],
        'dcterms:date'        => [['type' => 'literal', 'property_id' => $props['dcterms:date'], '@value' => $dateIso]],
        'dcterms:source'      => [['type' => 'uri', 'property_id' => $props['dcterms:source'], '@id' => $data['pdf_url']]],
        'dcterms:language'    => [['type' => 'literal', 'property_id' => $props['dcterms:language'], '@value' => 'fra']],
        'dcterms:format'      => [['type' => 'literal', 'property_id' => $props['dcterms:format'], '@value' => 'transcription officielle (PDF edenaeden.org)']],
    ];
    if (!empty($data['author'])) {
        $payload['dcterms:creator'] = [['type' => 'literal', 'property_id' => $props['dcterms:creator'], '@value' => $data['author']]];
    }
    if ($desc) {
        $payload['dcterms:description'] = [['type' => 'literal', 'property_id' => $props['dcterms:description'], '@value' => $desc]];
    }
    if ($html) {
        $payload['bibo:content'] = [['type' => 'literal', 'property_id' => $props['bibo:content'], '@value' => $html]];
    }
    if ($ytPropId && !empty($data['youtube_url'])) {
        $payload[] = ['type' => 'uri', 'property_id' => (int)$ytPropId, '@id' => $data['youtube_url']];
    }

    if (!$apply) {
        echo "~ $baseId ({$data['date']}) -> serait créé | " . mb_strlen($text) . " car texte\n";
        $ok++;
        continue;
    }

    try {
        $item = $api->create('items', $payload)->getContent();
        echo "+ $baseId -> item #" . $item->id() . " ({$data['date']} | " . mb_strlen($text) . " car)\n";
        $ok++;
    } catch (\Exception $e) {
        echo "! $baseId : " . $e->getMessage() . "\n";
        $err++;
    }
}
fclose($fh);

echo "\nRésumé : $ok créées/prévues, $skip déjà présentes, $filtered filtrées (< $since), $err erreurs\n";
if ($apply && $ok > 0) {
    echo "\nRéindexer pgvector :\n";
    echo "  docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/reindex.php\n";
}
