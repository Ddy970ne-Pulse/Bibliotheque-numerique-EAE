<?php
/**
 * V2.3 — Import Omeka des transcriptions EDITORIALES (Markdown FR).
 *
 * Lit /import/transcriptions_editoriales/*.md (ou *.pdf) produits par
 * `whisper_to_editorial.py`. Pour chaque fichier :
 *   - Parse le nom pour extraire video_id YouTube
 *   - Si un item existe deja avec ce video_id (ancienne import depuis .txt
 *     Whisper brut) → UPDATE son bibo:content avec le MD rendu HTML
 *   - Sinon → CREATE avec le MD rendu HTML
 *
 * Chaque item :
 *   - resource_class = mvt:Etude
 *   - dcterms:title   = titre humain depuis le H1 du MD (ou slug du nom)
 *   - dcterms:identifier = video_id YouTube (11 chars)
 *   - dcterms:date = date de la video
 *   - dcterms:source = URL YouTube
 *   - dcterms:creator = "@EDENAEDEN (chaine YouTube)"
 *   - dcterms:description = premieres lignes du MD (apres frontmatter)
 *   - bibo:content = HTML rendu depuis le MD
 *   - dcterms:format = "transcription éditoriale (MD → HTML)"
 *
 * Usage :
 *   Dry :    docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/import_transcriptions_editoriales_to_omeka.php
 *   Apply :  docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/import_transcriptions_editoriales_to_omeka.php --apply
 *   Force update meme si item deja a jour :
 *            php ... --apply --force-update
 */
chdir('/var/www/html');
require '/var/www/html/bootstrap.php';

$apply = in_array('--apply', $argv, true);
$forceUpdate = in_array('--force-update', $argv, true);

$config = require '/var/www/html/application/config/application.config.php';
$app = \Omeka\Mvc\Application::init($config);
$services = $app->getServiceManager();
$api = $services->get('Omeka\ApiManager');

$em = $services->get('Omeka\EntityManager');
$admin = $em->getRepository(\Omeka\Entity\User::class)->findOneBy(['role' => 'global_admin']);
$services->get('Omeka\AuthenticationService')->getStorage()->write($admin);

$siteSlug = 'eae';
foreach ($argv as $arg) {
    if (strpos($arg, '--site=') === 0) { $siteSlug = substr($arg, 7); }
}
$sites = $api->search('sites', ['slug' => $siteSlug, 'limit' => 1])->getContent();
if (empty($sites)) {
    $sites = $api->search('sites', ['limit' => 1])->getContent();
    if (empty($sites)) { fwrite(STDERR, "Aucun site Omeka.\n"); exit(1); }
    fwrite(STDERR, "Note : slug=$siteSlug introuvable, utilisation de " . $sites[0]->slug() . "\n");
}
$siteId = $sites[0]->id();

$classes = $api->search('resource_classes', ['term' => 'mvt:Etude', 'limit' => 1])->getContent();
$classId = $classes[0]->id();

$propTerms = ['dcterms:title', 'dcterms:identifier', 'dcterms:date',
              'dcterms:source', 'dcterms:creator', 'dcterms:description',
              'dcterms:format', 'bibo:content'];
$props = [];
foreach ($propTerms as $t) {
    $r = $api->search('properties', ['term' => $t, 'limit' => 1])->getContent();
    $props[$t] = $r[0]->id();
}

echo "Mode : " . ($apply ? ($forceUpdate ? "APPLY+FORCE-UPDATE" : "APPLY") : "DRY RUN") . "  |  site=#{$siteId}  classe=#{$classId}\n\n";

function parseFilename(string $filename): ?array {
    $name = pathinfo($filename, PATHINFO_FILENAME);
    if (!preg_match('/^(\d{8})-([A-Za-z0-9_-]{11})-(.+)$/', $name, $m)) {
        return null;
    }
    $rest = $m[3];
    $videoId = $m[2];

    $videoDate = null;
    if (preg_match('/^(\d{4}-\d{2}-\d{2})-(.+)$/', $rest, $m2)) {
        $videoDate = $m2[1];
        $rest = $m2[2];
    } elseif (preg_match('/^(\d{4})-([a-z]{3,4})-(\d{1,2})-(.+)$/i', $rest, $m2)) {
        $moisMap = ['jan'=>'01','fev'=>'02','fév'=>'02','mar'=>'03','avr'=>'04','mai'=>'05','jun'=>'06','juin'=>'06','jul'=>'07','juil'=>'07','aou'=>'08','août'=>'08','aug'=>'08','sep'=>'09','oct'=>'10','nov'=>'11','dec'=>'12','déc'=>'12'];
        $key = mb_strtolower(mb_substr($m2[2], 0, 3));
        if (isset($moisMap[$key])) {
            $videoDate = sprintf('%s-%s-%02d', $m2[1], $moisMap[$key], (int)$m2[3]);
        }
        $rest = $m2[4];
    }

    $titleFallback = trim(str_replace('-', ' ', $rest));
    $titleFallback = mb_convert_case($titleFallback, MB_CASE_TITLE, 'UTF-8');
    return [
        'video_id' => $videoId,
        'video_date' => $videoDate,
        'title_fallback' => $titleFallback,
        'creator' => '@EDENAEDEN (chaîne YouTube)',
    ];
}

/**
 * Parser Markdown minimal mais robuste pour les transcriptions editoriales
 * du mouvement. Gere : # H1, ## H2, ### H3, blockquotes >, listes - / *,
 * paragraphes, gras **, italique *, notes [^N] et [^N]: definitions.
 */
function markdownToHtml(string $md): array {
    $md = str_replace(["\r\n", "\r"], "\n", $md);
    $lines = explode("\n", $md);
    $html = '';
    $footnotes = [];
    $title = null;
    $buf = [];  // buffer de paragraphe courant
    $listOpen = false;
    $quoteBuf = [];

    $flushBuf = function() use (&$buf, &$html) {
        if (empty($buf)) return;
        $html .= '<p>' . renderInline(implode(' ', $buf)) . "</p>\n";
        $buf = [];
    };
    $flushList = function() use (&$listOpen, &$html) {
        if ($listOpen) { $html .= "</ul>\n"; $listOpen = false; }
    };
    $flushQuote = function() use (&$quoteBuf, &$html) {
        if (empty($quoteBuf)) return;
        $html .= '<blockquote>' . renderInline(implode(' ', $quoteBuf)) . "</blockquote>\n";
        $quoteBuf = [];
    };

    foreach ($lines as $line) {
        $trim = trim($line);

        // Note de bas de page : [^N]: definition
        if (preg_match('/^\[\^([^\]]+)\]:\s*(.+)$/', $trim, $m)) {
            $footnotes[$m[1]] = $m[2];
            continue;
        }

        if ($trim === '') { $flushBuf(); $flushList(); $flushQuote(); continue; }

        // H1-H3
        if (preg_match('/^(#{1,3})\s+(.+)$/', $trim, $m)) {
            $flushBuf(); $flushList(); $flushQuote();
            $level = strlen($m[1]);
            $txt = renderInline($m[2]);
            if ($level === 1 && $title === null) $title = strip_tags($m[2]);
            $html .= "<h{$level}>{$txt}</h{$level}>\n";
            continue;
        }

        // Blockquote
        if (preg_match('/^>\s?(.*)$/', $trim, $m)) {
            $flushBuf(); $flushList();
            $quoteBuf[] = $m[1];
            continue;
        } else {
            $flushQuote();
        }

        // Liste
        if (preg_match('/^[-*]\s+(.+)$/', $trim, $m)) {
            $flushBuf(); $flushQuote();
            if (!$listOpen) { $html .= "<ul>\n"; $listOpen = true; }
            $html .= '<li>' . renderInline($m[1]) . "</li>\n";
            continue;
        } else {
            $flushList();
        }

        // Hr
        if (preg_match('/^-{3,}$/', $trim)) {
            $flushBuf(); $html .= "<hr/>\n";
            continue;
        }

        // Paragraphe
        $buf[] = $trim;
    }
    $flushBuf(); $flushList(); $flushQuote();

    // Section notes de bas de page
    if (!empty($footnotes)) {
        $html .= "<hr/>\n<h3>Notes</h3>\n<ol class=\"footnotes\">\n";
        foreach ($footnotes as $id => $def) {
            $html .= '<li id="fn-' . htmlspecialchars($id) . '">' . renderInline($def) . "</li>\n";
        }
        $html .= "</ol>\n";
    }

    return ['html' => $html, 'title' => $title];
}

function renderInline(string $s): string {
    $s = htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    // Gras **x**
    $s = preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $s);
    // Italique *x* (apres gras pour ne pas interferer)
    $s = preg_replace('/(?<![\*\w])\*(?!\*)(.+?)(?<!\*)\*(?![\*\w])/', '<em>$1</em>', $s);
    // Notes de bas de page [^N]
    $s = preg_replace('/\[\^([^\]]+)\]/', '<sup><a href="#fn-$1">$1</a></sup>', $s);
    // Code inline `x`
    $s = preg_replace('/`([^`]+)`/', '<code>$1</code>', $s);
    return $s;
}

$dir = '/import/transcriptions_editoriales';
$mdFiles = glob($dir . '/*.md');
sort($mdFiles);
echo count($mdFiles) . " fichiers .md trouves dans {$dir}\n\n";

$created = 0; $updated = 0; $skipped = 0; $errors = 0;

foreach ($mdFiles as $file) {
    $basename = basename($file);
    $meta = parseFilename($basename);
    if (!$meta) {
        echo "  ! {$basename} : nom non parsable, ignore.\n";
        $errors++;
        continue;
    }

    $md = file_get_contents($file);
    $parsed = markdownToHtml($md);
    $html = $parsed['html'];
    $title = $parsed['title'] ?: $meta['title_fallback'];

    // Description = premier paragraphe apres le titre
    $desc = '';
    if (preg_match('/<p>(.+?)<\/p>/s', $html, $m)) {
        $desc = mb_substr(strip_tags($m[1]), 0, 400);
    } else {
        $desc = mb_substr(preg_replace('/\s+/', ' ', strip_tags($html)), 0, 400);
    }

    // Dedup par video_id
    $existing = $api->search('items', [
        'property' => [[
            'joiner' => 'and',
            'property' => $props['dcterms:identifier'],
            'type' => 'eq',
            'text' => $meta['video_id'],
        ]],
        'limit' => 1,
    ])->getContent();

    $existingItem = $existing[0] ?? null;

    if (!$apply) {
        $action = $existingItem ? "UPDATE #{$existingItem->id()}" : "CREATE";
        printf("  ~ %s : %s (html %d car)\n     titre : %s\n", $basename, $action, mb_strlen($html), $title);
        if ($existingItem) $updated++; else $created++;
        continue;
    }

    $payload = [
        'o:resource_class' => ['o:id' => $classId],
        'o:is_public' => true,
        'o:site' => [['o:id' => $siteId]],
        'dcterms:title' => [[
            'type' => 'literal', 'property_id' => $props['dcterms:title'],
            '@value' => $title,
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
        'dcterms:format' => [[
            'type' => 'literal', 'property_id' => $props['dcterms:format'],
            '@value' => 'transcription éditoriale (MD → HTML)',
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
        if ($existingItem) {
            // UPDATE : on patch l'item existant avec le nouveau HTML
            $api->update('items', $existingItem->id(), $payload, [], ['isPartial' => false]);
            printf("  M %s -> item #%d (updated)\n", $meta['video_id'], $existingItem->id());
            $updated++;
        } else {
            $item = $api->create('items', $payload)->getContent();
            printf("  + %s -> item #%d \"%s\"\n", $meta['video_id'], $item->id(), $title);
            $created++;
        }
    } catch (\Throwable $e) {
        printf("  ! %s -> %s\n", $basename, $e->getMessage());
        $errors++;
    }
}

echo "\nResume : {$created} crees, {$updated} mis a jour, {$skipped} skip, {$errors} erreurs\n";
if ($apply && ($created > 0 || $updated > 0)) {
    echo "\nProchain pas : reindexer les items modifies (chunks + pgvector + V2.1 contextuel).\n";
    echo "  docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/reindex.php\n";
}
