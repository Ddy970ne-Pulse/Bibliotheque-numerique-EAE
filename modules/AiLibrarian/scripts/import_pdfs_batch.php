<?php
/**
 * Import batch de PDF (Livrables 2026 + Articles + Notes) vers Omeka S.
 *
 * Pipeline pour chaque PDF :
 *   1. Nom du fichier -> dcterms:identifier (stratégie de dédup strict)
 *   2. Match strict : cherche un item avec ce même dcterms:identifier
 *      OU un item dont le title contient le nom (fallback pour anciens
 *      imports Firebase qui n'ont pas d'identifier).
 *   3. Si match : SKIP en dry-run, ajoute dcterms:hasFormat = <basename>
 *      en mode --apply (marqueur "PDF disponible côté disque").
 *      L'upload effectif du PDF comme media doit se faire via l'admin
 *      Omeka UI (le module File Sideload gère mieux le flux ingester).
 *   4. Si pas de match : CREATE item avec
 *        - dcterms:title = titre humain dérivé du nom
 *        - dcterms:identifier = basename sans ext
 *        - dcterms:date = date extraite du nom (regex YYYY-MM)
 *        - dcterms:description = 300 premiers caractères du texte
 *        - bibo:content = texte complet extrait par pdftotext, wrappé en HTML
 *        - resource_class = mvt:Etude (livrables/notes) ou mvt:ArticleOuvrage
 *        - is_public, o:site => site EAE
 *
 * Usage :
 *   Dry-run :   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/import_pdfs_batch.php
 *   Apply :     docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/import_pdfs_batch.php --apply
 *   Cibler :    ... --only=livrables    (livrables|articles|notes|all)
 */
chdir('/var/www/html');
require '/var/www/html/bootstrap.php';

$apply = in_array('--apply', $argv, true);
$only = 'all';
foreach ($argv as $a) {
    if (strpos($a, '--only=') === 0) $only = substr($a, 7);
}

$config = require '/var/www/html/application/config/application.config.php';
$app = \Omeka\Mvc\Application::init($config);
$services = $app->getServiceManager();
$api = $services->get('Omeka\ApiManager');

// Auth admin (ACL requiert un user pour create)
$em = $services->get('Omeka\EntityManager');
$admin = $em->getRepository(\Omeka\Entity\User::class)->findOneBy(['role' => 'global_admin'])
      ?: $em->getRepository(\Omeka\Entity\User::class)->findOneBy([]);
$services->get('Omeka\AuthenticationService')->getStorage()->write($admin);
echo "Auth : {$admin->getEmail()} ({$admin->getRole()})\n";
echo "Mode : " . ($apply ? "APPLY" : "DRY RUN") . "  |  Only : {$only}\n\n";

// Résolution IDs
$sites = $api->search('sites', ['slug' => 'eae', 'limit' => 1])->getContent();
if (empty($sites)) { fwrite(STDERR, "site eae introuvable.\n"); exit(1); }
$siteId = $sites[0]->id();

function classId($api, string $term): int {
    $r = $api->search('resource_classes', ['term' => $term, 'limit' => 1])->getContent();
    if (empty($r)) throw new \RuntimeException("Classe {$term} introuvable");
    return $r[0]->id();
}
$classEtude = classId($api, 'mvt:Etude');
$classArticle = classId($api, 'mvt:ArticleOuvrage');

$props = [];
foreach (['dcterms:title', 'dcterms:identifier', 'dcterms:date',
          'dcterms:description', 'dcterms:hasFormat', 'bibo:content'] as $t) {
    $r = $api->search('properties', ['term' => $t, 'limit' => 1])->getContent();
    if (empty($r)) throw new \RuntimeException("Propriété {$t} introuvable");
    $props[$t] = $r[0]->id();
}

// ---- Utilitaires -----------------------------------------------------------

/**
 * "2020-07-notes-cm-tm-us-jl-daniel-11-40-45-publication"
 *   -> ["Notes", "CM", "TM", "US", "JL", "Daniel 11 40 45", "Publication"]
 *   -> "2020-07 — Notes CM TM US JL Daniel 11 40 45 Publication"
 */
function humanTitleFromBasename(string $basename): string {
    $name = pathinfo($basename, PATHINFO_FILENAME);
    // extrait date au début
    $date = '';
    if (preg_match('/^(\d{4}(?:-\d{2}){0,2})[-_](.+)$/', $name, $m)) {
        $date = $m[1];
        $name = $m[2];
    }
    $words = preg_split('/[-_]+/', $name);
    $words = array_map('ucfirst', $words);
    $title = implode(' ', $words);
    return $date ? "{$date} — {$title}" : $title;
}

function dateFromBasename(string $basename): ?string {
    if (preg_match('/^(\d{4})-(\d{2})(?:-(\d{2}))?/', $basename, $m)) {
        return isset($m[3]) ? "{$m[1]}-{$m[2]}-{$m[3]}" : "{$m[1]}-{$m[2]}";
    }
    return null;
}

/** Extrait le texte via pdftotext (poppler-utils installé côté Docker) */
function pdfToText(string $path): string {
    $tmp = tempnam(sys_get_temp_dir(), 'pdftxt_');
    $cmd = sprintf('pdftotext -layout -nopgbrk %s %s 2>/dev/null',
        escapeshellarg($path), escapeshellarg($tmp));
    exec($cmd, $out, $rc);
    if ($rc !== 0 || !file_exists($tmp)) {
        return '';
    }
    $txt = file_get_contents($tmp);
    unlink($tmp);
    return $txt ?: '';
}

/** Convertit le texte extrait en HTML lisible (paragraphes) */
function textToHtml(string $text): string {
    $text = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $blocks = preg_split('/\n{2,}/', trim($text));
    $out = '';
    foreach ($blocks as $b) {
        $b = trim($b);
        if ($b === '') continue;
        $b = str_replace("\n", "<br>\n", $b);
        $out .= "<p>{$b}</p>\n";
    }
    return $out;
}

/**
 * Retourne l'item existant qui match ce PDF, ou null.
 * Passe 1 : match strict par dcterms:identifier = basename sans ext.
 * Passe 2 : match par title contenant les mots-clés significatifs du basename
 *          (permet de rattraper les items Firebase qui n'ont pas d'identifier).
 */
function findExisting($api, int $idProp, int $titleProp, string $basename): ?object {
    $baseNoExt = pathinfo($basename, PATHINFO_FILENAME);

    // ---- Passe 1 : identifier exact ----------------------------------
    $r = $api->search('items', [
        'property' => [[
            'joiner' => 'and',
            'property' => $idProp,
            'type' => 'eq',
            'text' => $baseNoExt,
        ]],
        'limit' => 1,
    ])->getContent();
    if (!empty($r)) return $r[0];

    // ---- Passe 2 : titre contenant les mots-clés distinctifs ---------
    // On extrait les mots significatifs du basename (>= 5 lettres, pas
    // de date/numérotation) et on cherche un item dont le titre contient
    // tous ces mots. Ex. "EAE_Livrable1_Blessing_Complet" → cherche un
    // item avec title contenant "Livrable" ET "Blessing".
    $tokens = preg_split('/[-_.\s]+/', $baseNoExt);
    $keywords = [];
    foreach ($tokens as $t) {
        if (preg_match('/^\d/', $t)) continue;         // skip nombres/dates
        if (mb_strlen($t) < 5) continue;               // trop court
        if (in_array(mb_strtolower($t), ['article', 'notes', 'publication',
            'complet', 'main', 'developpement', 'thematique'], true)) continue;
        $keywords[] = $t;
        if (count($keywords) >= 2) break;              // 2 mots-clés max
    }
    if (empty($keywords)) return null;

    $props = [];
    foreach ($keywords as $kw) {
        $props[] = [
            'joiner' => 'and',
            'property' => $titleProp,
            'type' => 'in',    // sous-chaîne
            'text' => $kw,
        ];
    }
    $r = $api->search('items', ['property' => $props, 'limit' => 1])->getContent();
    return !empty($r) ? $r[0] : null;
}

// ---- Boucle ----------------------------------------------------------------

$roots = [
    'livrables'      => ['/import/pdfs_batch/livrables', $classEtude],
    'articles'       => ['/import/pdfs_batch/articles',  $classArticle],
    'notes'          => ['/import/pdfs_batch/notes',     $classEtude],
    // Ajoute (2026-09-11) : dossier des PDF telecharges automatiquement
    // depuis edenaeden.org par edenaeden_download_2026.py. Classe mvt:Etude
    // par defaut car ce sont majoritairement des transcriptions publiees.
    'edenaeden_2026' => ['/import/edenaeden_2026',       $classEtude],
];

$totalCreate = 0; $totalMark = 0; $totalErr = 0;

foreach ($roots as $bucket => [$dir, $classIdCible]) {
    if ($only !== 'all' && $only !== $bucket) continue;
    if (!is_dir($dir)) { echo "! {$dir} introuvable, skip.\n"; continue; }

    echo "\n== {$bucket} ({$dir}) ==\n";
    $files = glob($dir . '/*.pdf');
    sort($files);
    echo "  " . count($files) . " PDF trouvés\n";

    foreach ($files as $file) {
        $basename = basename($file);
        $baseNoExt = pathinfo($basename, PATHINFO_FILENAME);

        $existing = findExisting($api, $props['dcterms:identifier'], $props['dcterms:title'], $basename);

        if ($existing) {
            echo "  = {$basename}  →  item #{$existing->id()} (déjà présent, skip)\n";
            continue;
        }

        $title = humanTitleFromBasename($basename);
        $date = dateFromBasename($basename);
        $text = pdfToText($file);
        $html = $text !== '' ? textToHtml($text) : '';
        $desc = $text !== '' ? mb_substr(preg_replace('/\s+/', ' ', $text), 0, 300) . '...' : null;

        if ($apply) {
            $payload = [
                'o:resource_class' => ['o:id' => $classIdCible],
                'o:is_public' => true,
                'o:site' => [['o:id' => $siteId]],
                'dcterms:title' => [[
                    'type' => 'literal', 'property_id' => $props['dcterms:title'],
                    '@value' => $title,
                ]],
                'dcterms:identifier' => [[
                    'type' => 'literal', 'property_id' => $props['dcterms:identifier'],
                    '@value' => $baseNoExt,
                ]],
            ];
            if ($date) {
                $payload['dcterms:date'] = [[
                    'type' => 'literal', 'property_id' => $props['dcterms:date'],
                    '@value' => $date,
                ]];
            }
            if ($desc) {
                $payload['dcterms:description'] = [[
                    'type' => 'literal', 'property_id' => $props['dcterms:description'],
                    '@value' => $desc,
                ]];
            }
            if ($html) {
                $payload['bibo:content'] = [[
                    'type' => 'literal', 'property_id' => $props['bibo:content'],
                    '@value' => $html,
                ]];
            }
            try {
                $item = $api->create('items', $payload)->getContent();
                echo "  + {$basename}  →  item #{$item->id()}  (" . mb_strlen($html) . " car html)\n";
                $totalCreate++;
            } catch (\Throwable $e) {
                echo "  ! {$basename}  →  {$e->getMessage()}\n";
                $totalErr++;
            }
        } else {
            echo "  ~ {$basename}\n";
            echo "      titre  : {$title}\n";
            echo "      date   : " . ($date ?: '—') . "\n";
            echo "      texte  : " . mb_strlen($text) . " car (html " . mb_strlen($html) . ")\n";
            $totalCreate++;
        }
    }
}

echo "\nRésumé : {$totalCreate} " . ($apply ? "créés" : "à créer") . ", {$totalErr} erreurs.\n";
if ($apply && $totalCreate > 0) {
    echo "\nProchain pas : réindexer (nouveaux items IDs à passer à reindex_new_fiches.php ou reindex.php global).\n";
}
