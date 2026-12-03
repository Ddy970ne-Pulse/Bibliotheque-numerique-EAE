<?php
/**
 * Import Omeka des transcriptions Whisper.
 *
 * Format des fichiers dans /import/transcriptions_whisper/*.txt :
 *   YYYYMMDD-VIDEOID11car-YYYY-MM-DD-canal-partie-type-slug.txt
 *
 * Exemple :
 *   20260816-ImU8uONRwYU-2025-11-08-eae-2-cme-resume-de-la-preuve-de-la-ld-n-1-montee-et-chute-des-royaum.txt
 *
 * Chaque item créé :
 *   - resource_class = mvt:Etude
 *   - dcterms:title = titre humain (slug → capitalized)
 *   - dcterms:identifier = video_id YouTube (11 chars) → dédup strict
 *   - dcterms:date = date de la vidéo (YYYY-MM-DD)
 *   - dcterms:source = URL YouTube
 *   - dcterms:creator = "@EDENAEDEN (chaîne YouTube)"
 *   - dcterms:description = 300 premiers caractères du texte (résumé)
 *   - bibo:content = texte complet wrappé en paragraphes HTML
 *   - is_public + rattaché au site EAE
 *
 * Usage :
 *   Dry-run :  docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/import_transcriptions_to_omeka.php
 *   Apply :    docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/import_transcriptions_to_omeka.php --apply
 */
chdir('/var/www/html');
require '/var/www/html/bootstrap.php';

$apply = in_array('--apply', $argv, true);

$config = require '/var/www/html/application/config/application.config.php';
$app = \Omeka\Mvc\Application::init($config);
$services = $app->getServiceManager();
$api = $services->get('Omeka\ApiManager');

// Auth admin
$em = $services->get('Omeka\EntityManager');
$admin = $em->getRepository(\Omeka\Entity\User::class)->findOneBy(['role' => 'global_admin']);
$services->get('Omeka\AuthenticationService')->getStorage()->write($admin);

// Résolutions
$sites = $api->search('sites', ['slug' => 'eae', 'limit' => 1])->getContent();
$siteId = $sites[0]->id();

$classes = $api->search('resource_classes', ['term' => 'mvt:Etude', 'limit' => 1])->getContent();
$classId = $classes[0]->id();

$propTerms = ['dcterms:title', 'dcterms:identifier', 'dcterms:date',
              'dcterms:source', 'dcterms:creator', 'dcterms:description',
              'bibo:content'];
$props = [];
foreach ($propTerms as $t) {
    $r = $api->search('properties', ['term' => $t, 'limit' => 1])->getContent();
    $props[$t] = $r[0]->id();
}

echo "Mode : " . ($apply ? "APPLY" : "DRY RUN") . "  |  site=#{$siteId}  classe=#{$classId}\n\n";

/**
 * Parse le nom de fichier Whisper.
 * Retourne : ['video_id', 'video_date', 'title', 'creator'] ou null si non parsable.
 */
function parseFilename(string $filename): ?array {
    $name = pathinfo($filename, PATHINFO_FILENAME);
    // date capture (YYYYMMDD) + tiret + video_id (11 chars) + tiret + reste
    if (!preg_match('/^(\d{8})-([A-Za-z0-9_-]{11})-(.+)$/', $name, $m)) {
        return null;
    }
    $rest = $m[3];
    $videoId = $m[2];

    // date_video optionnelle en début : YYYY-MM-DD ou YYYY-mm (fr comme "2025-nov-15")
    $videoDate = null;
    if (preg_match('/^(\d{4}-\d{2}-\d{2})-(.+)$/', $rest, $m2)) {
        $videoDate = $m2[1];
        $rest = $m2[2];
    } elseif (preg_match('/^(\d{4})-([a-z]{3,4})-(\d{1,2})-(.+)$/i', $rest, $m2)) {
        // "2025-nov-15" ou "2025-november-15"
        $moisMap = ['jan'=>'01','fev'=>'02','fév'=>'02','mar'=>'03','avr'=>'04','mai'=>'05','jun'=>'06','juin'=>'06','jul'=>'07','juil'=>'07','aou'=>'08','août'=>'08','aug'=>'08','sep'=>'09','oct'=>'10','nov'=>'11','dec'=>'12','déc'=>'12'];
        $key = mb_strtolower(mb_substr($m2[2], 0, 3));
        if (isset($moisMap[$key])) {
            $videoDate = sprintf('%s-%s-%02d', $m2[1], $moisMap[$key], (int)$m2[3]);
        }
        $rest = $m2[4];
    }

    // Titre humain : replace tirets par espaces, capitalize
    $title = trim(str_replace('-', ' ', $rest));
    $title = mb_convert_case($title, MB_CASE_TITLE, 'UTF-8');
    // Corrections lisibilité : rendre plus lisible certains mots
    $title = preg_replace('/\bLd\b/', 'LD', $title);
    $title = preg_replace('/\bFtg\b/', 'FTG', $title);
    $title = preg_replace('/\bEae\b/', 'EAE', $title);
    $title = preg_replace('/\bCme\b/', 'CME', $title);
    $title = preg_replace('/\bEve\b/', 'EVE', $title);
    $title = preg_replace('/\bIcm\b/', 'ICM', $title);
    $title = preg_replace('/\bPb\b/', 'PB', $title);
    $title = preg_replace('/\bBn\b/', 'BN', $title);
    $title = preg_replace('/\bCr\b/', 'CR', $title);
    if (mb_strlen($title) > 200) $title = mb_substr($title, 0, 197) . '...';

    return [
        'video_id' => $videoId,
        'video_date' => $videoDate,
        'title' => $title,
        'creator' => '@EDENAEDEN (chaîne YouTube)',
    ];
}

/** Convertit texte brut Whisper en HTML paragraphes segmentés */
function textToHtml(string $text): string {
    $text = trim($text);
    if ($text === '') return '';
    $text = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    // Whisper ne met pas de retours à la ligne : on segmente au point + espace + majuscule
    // pour créer des paragraphes lisibles toutes les ~600 caractères.
    $sentences = preg_split('/(?<=[.!?])\s+(?=[A-ZÉÈÀÙÊÎÔ])/u', $text);
    $out = '';
    $buf = '';
    foreach ($sentences as $s) {
        $s = trim($s);
        if ($s === '') continue;
        $buf .= ($buf === '' ? '' : ' ') . $s;
        if (mb_strlen($buf) >= 600) {
            $out .= "<p>{$buf}</p>\n";
            $buf = '';
        }
    }
    if ($buf !== '') $out .= "<p>{$buf}</p>\n";
    return $out;
}

$dir = '/import/transcriptions_whisper';
$files = glob($dir . '/*.txt');
sort($files);
echo count($files) . " fichiers trouvés dans {$dir}\n\n";

$created = 0; $skipped = 0; $errors = 0;

foreach ($files as $file) {
    $basename = basename($file);
    $meta = parseFilename($basename);
    if (!$meta) {
        echo "  ! {$basename} : nom non parsable, ignoré.\n";
        $errors++;
        continue;
    }

    // Dédup strict par video_id
    $existing = $api->search('items', [
        'property' => [[
            'joiner' => 'and',
            'property' => $props['dcterms:identifier'],
            'type' => 'eq',
            'text' => $meta['video_id'],
        ]],
        'limit' => 1,
    ])->getContent();
    if (!empty($existing)) {
        echo "  = {$meta['video_id']} déjà présent → item #{$existing[0]->id()}\n";
        $skipped++;
        continue;
    }

    $text = file_get_contents($file);
    $html = textToHtml($text);
    $desc = mb_substr(preg_replace('/\s+/', ' ', $text), 0, 300) . '...';

    if (!$apply) {
        printf("  ~ %s\n      video_id : %s\n      date     : %s\n      titre    : %s\n      texte    : %d car (html %d, %d paragraphes)\n",
            $basename, $meta['video_id'], $meta['video_date'] ?? '—', $meta['title'],
            mb_strlen($text), mb_strlen($html), substr_count($html, '<p>'));
        $created++;
        continue;
    }

    $payload = [
        'o:resource_class' => ['o:id' => $classId],
        'o:is_public' => true,
        'o:site' => [['o:id' => $siteId]],
        'dcterms:title' => [[
            'type' => 'literal', 'property_id' => $props['dcterms:title'],
            '@value' => $meta['title'],
        ]],
        'dcterms:identifier' => [[
            'type' => 'literal', 'property_id' => $props['dcterms:identifier'],
            '@value' => $meta['video_id'],
        ]],
        'dcterms:source' => [[
            'type' => 'uri', 'property_id' => $props['dcterms:source'],
            '@id' => 'https://www.youtube.com/watch?v=' . $meta['video_id'],
        ]],
        'dcterms:creator' => [[
            'type' => 'literal', 'property_id' => $props['dcterms:creator'],
            '@value' => $meta['creator'],
        ]],
        'dcterms:description' => [[
            'type' => 'literal', 'property_id' => $props['dcterms:description'],
            '@value' => $desc,
        ]],
        'bibo:content' => [[
            'type' => 'literal', 'property_id' => $props['bibo:content'],
            '@value' => $html,
        ]],
    ];
    if ($meta['video_date']) {
        $payload['dcterms:date'] = [[
            'type' => 'literal', 'property_id' => $props['dcterms:date'],
            '@value' => $meta['video_date'],
        ]];
    }

    try {
        $item = $api->create('items', $payload)->getContent();
        printf("  + %s → item #%d « %s »\n", $meta['video_id'], $item->id(), $meta['title']);
        $created++;
    } catch (\Throwable $e) {
        printf("  ! %s → %s\n", $basename, $e->getMessage());
        $errors++;
    }
}

echo "\nRésumé : {$created} " . ($apply ? "créés" : "à créer") . ", {$skipped} déjà présents, {$errors} erreurs\n";
if ($apply && $created > 0) {
    echo "\nProchain pas : réindexer les nouveaux items (chunks + pgvector).\n";
    echo "Note les IDs affichés ci-dessus et passe-les à reindex_new_fiches.php.\n";
}
