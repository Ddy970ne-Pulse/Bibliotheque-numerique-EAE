<?php
/**
 * Import des Fiches 1-14 (specialist_memory_validated) dans Omeka S.
 *
 * Pré-requis :
 *   - Les .md sont copiés dans /import/validated_md/fiche_NN_*.md
 *   - La classe mvt:Fiche existe (id 116)
 *   - Un site existe (slug=eae)
 *
 * Chaque fiche importée :
 *   - resource_class = mvt:Fiche
 *   - dcterms:title, dcterms:date, dcterms:creator, dcterms:description
 *   - bibo:content = HTML du markdown
 *   - rattachée au site
 *   - is_public = 1
 *   - dcterms:hasVersion = v1.0
 *
 * Post-import :
 *   - CorpusIndexer sync auto pgvector via le hook indexItem()
 *
 * Usage :
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/import_validated_fiches.php
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/import_validated_fiches.php --dry-run
 */
chdir('/var/www/html');
require '/var/www/html/bootstrap.php';

$dryRun = in_array('--dry-run', $argv, true);

$config = require '/var/www/html/application/config/application.config.php';
$app = \Omeka\Mvc\Application::init($config);
$services = $app->getServiceManager();
$api = $services->get('Omeka\ApiManager');

// Authentification en tant qu'admin global (ACL exige un utilisateur
// authentifié pour create/update sur ItemAdapter). On prend le 1er
// utilisateur avec role=global_admin, à défaut le 1er utilisateur.
$entityManager = $services->get('Omeka\EntityManager');
$adminUser = $entityManager->getRepository(\Omeka\Entity\User::class)
    ->findOneBy(['role' => 'global_admin']);
if (!$adminUser) {
    $adminUser = $entityManager->getRepository(\Omeka\Entity\User::class)
        ->findOneBy([]);
}
if (!$adminUser) {
    fwrite(STDERR, "Erreur : aucun utilisateur en base pour s'authentifier.\n");
    exit(1);
}
$auth = $services->get('Omeka\AuthenticationService');
$auth->getStorage()->write($adminUser);
echo "Authentifié en tant que : " . $adminUser->getEmail()
   . " (role=" . $adminUser->getRole() . ")\n";

// ---------- Résolution des IDs de référence ---------------------------------

$classes = $api->search('resource_classes', ['term' => 'mvt:Fiche', 'limit' => 1])->getContent();
if (empty($classes)) { fwrite(STDERR, "Erreur : classe mvt:Fiche introuvable.\n"); exit(1); }
$ficheClassId = $classes[0]->id();

// Slug du site paramétrable via --site=<slug> ou env AILIBRARIAN_SITE_SLUG.
// À défaut : auto-détecte le 1er site disponible.
$siteSlug = 'eae';
foreach ($argv as $arg) {
    if (strpos($arg, '--site=') === 0) {
        $siteSlug = substr($arg, 7);
    }
}
if (getenv('AILIBRARIAN_SITE_SLUG')) {
    $siteSlug = getenv('AILIBRARIAN_SITE_SLUG');
}

$sites = $api->search('sites', ['slug' => $siteSlug, 'limit' => 1])->getContent();
if (empty($sites)) {
    // Fallback : prendre le 1er site disponible
    $allSites = $api->search('sites', ['limit' => 1])->getContent();
    if (empty($allSites)) {
        fwrite(STDERR, "Erreur : aucun site Omeka créé. Crée-en un via /admin/site/add.\n");
        exit(1);
    }
    $sites = $allSites;
    fwrite(STDERR, "Note : site slug=$siteSlug introuvable, utilisation du 1er site disponible (slug=" . $sites[0]->slug() . ").\n");
}
$siteId = $sites[0]->id();

// Résolution des IDs de propriétés Dublin Core + Bibo utilisés
$propTerms = ['dcterms:title', 'dcterms:date', 'dcterms:creator',
              'dcterms:description', 'dcterms:hasVersion', 'bibo:content'];
$props = [];
foreach ($propTerms as $term) {
    $r = $api->search('properties', ['term' => $term, 'limit' => 1])->getContent();
    if (empty($r)) { fwrite(STDERR, "Erreur : propriété {$term} introuvable.\n"); exit(1); }
    $props[$term] = $r[0]->id();
}

echo "Classe mvt:Fiche = #{$ficheClassId}\n";
echo "Site eae = #{$siteId}\n";
echo "Mode : " . ($dryRun ? "DRY RUN (aucune écriture)" : "IMPORT RÉEL") . "\n\n";

// ---------- Parse markdown -> métadonnées + HTML ----------------------------

/**
 * Convertit un markdown simple vers HTML utilisable par Omeka.
 * Pas de dépendance externe : couvre titres, gras, italique, listes,
 * tableaux, blockquotes, citations, code inline, séparateurs.
 */
function md2html(string $md): string {
    $lines = preg_split('/\r?\n/', $md);
    $html = '';
    $in = null; // 'ul' | 'ol' | 'blockquote' | 'table' | null
    $tableCols = 0;
    $tableHeaderDone = false;

    $closeBlock = function () use (&$in, &$html) {
        if ($in === 'ul') $html .= "</ul>\n";
        elseif ($in === 'ol') $html .= "</ol>\n";
        elseif ($in === 'blockquote') $html .= "</blockquote>\n";
        elseif ($in === 'table') $html .= "</tbody></table>\n";
        $in = null;
    };

    $inline = function (string $s): string {
        $s = htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $s = preg_replace('/`([^`]+)`/', '<code>$1</code>', $s);
        $s = preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $s);
        $s = preg_replace('/(?<!\*)\*(?!\*)([^*]+?)\*(?!\*)/', '<em>$1</em>', $s);
        $s = preg_replace('/\[([^\]]+)\]\(([^)]+)\)/', '<a href="$2">$1</a>', $s);
        return $s;
    };

    foreach ($lines as $raw) {
        $line = rtrim($raw);

        if ($line === '' || $line === '---') { $closeBlock(); continue; }

        // Titres
        if (preg_match('/^(#{1,6})\s+(.+)$/', $line, $m)) {
            $closeBlock();
            $lvl = strlen($m[1]);
            $html .= "<h{$lvl}>" . $inline($m[2]) . "</h{$lvl}>\n";
            continue;
        }

        // Blockquote
        if (preg_match('/^>\s?(.*)$/', $line, $m)) {
            if ($in !== 'blockquote') { $closeBlock(); $html .= "<blockquote>\n"; $in = 'blockquote'; }
            $html .= "<p>" . $inline($m[1]) . "</p>\n";
            continue;
        }

        // Listes à puces
        if (preg_match('/^[-*]\s+(.+)$/', $line, $m)) {
            if ($in !== 'ul') { $closeBlock(); $html .= "<ul>\n"; $in = 'ul'; }
            $html .= "<li>" . $inline($m[1]) . "</li>\n";
            continue;
        }
        // Listes numérotées
        if (preg_match('/^\d+\.\s+(.+)$/', $line, $m)) {
            if ($in !== 'ol') { $closeBlock(); $html .= "<ol>\n"; $in = 'ol'; }
            $html .= "<li>" . $inline($m[1]) . "</li>\n";
            continue;
        }

        // Tableau
        if (strpos($line, '|') !== false && preg_match('/^\|(.+)\|$/', $line)) {
            $cells = array_map('trim', explode('|', trim($line, '|')));
            // Ligne de séparation ---|---
            $isSep = (bool)preg_match('/^[\s|:\-]+$/', $line);
            if ($in !== 'table') {
                $closeBlock();
                $html .= "<table>\n";
                $in = 'table';
                $tableHeaderDone = false;
                $tableCols = count($cells);
            }
            if ($isSep) { continue; }
            if (!$tableHeaderDone) {
                $html .= "<thead><tr>";
                foreach ($cells as $c) $html .= "<th>" . $inline($c) . "</th>";
                $html .= "</tr></thead>\n<tbody>\n";
                $tableHeaderDone = true;
            } else {
                $html .= "<tr>";
                foreach ($cells as $c) $html .= "<td>" . $inline($c) . "</td>";
                $html .= "</tr>\n";
            }
            continue;
        }

        // Paragraphe classique
        $closeBlock();
        $html .= "<p>" . $inline($line) . "</p>\n";
    }
    $closeBlock();
    return $html;
}

/**
 * Extrait titre, date validation, source principale depuis le markdown.
 */
function parseFicheMetadata(string $md, string $filename): array {
    $title = '';
    $date = null;
    $creator = null;
    $description = null;

    if (preg_match('/^#\s+(.+)$/m', $md, $m)) {
        $title = trim($m[1]);
    }

    // **Statut** : ✅ Validée par Diego (2026-08-08)
    if (preg_match('/\*\*Statut\*\*\s*:.*?\((\d{4}-\d{2}-\d{2})\)/u', $md, $m)) {
        $date = $m[1];
    }

    // **Source principale** : Blessing Nyoni ...
    if (preg_match('/\*\*Source principale\*\*\s*:\s*(.+)$/m', $md, $m)) {
        $creator = trim($m[1]);
    }

    // Description = 1er paragraphe après "## Définition" si présent
    if (preg_match('/##\s+D[ée]finition\s*\n+(.+?)(?=\n##|\n---|\Z)/us', $md, $m)) {
        $definition = trim($m[1]);
        // Retire markdown pour un résumé propre
        $definition = preg_replace('/\*\*([^*]+)\*\*/', '$1', $definition);
        $definition = preg_replace('/\*([^*]+)\*/', '$1', $definition);
        // 1re phrase
        $description = preg_split('/(?<=[.!?])\s+/', $definition)[0] ?? $definition;
        if (mb_strlen($description) > 300) {
            $description = mb_substr($description, 0, 297) . '...';
        }
    }

    return compact('title', 'date', 'creator', 'description');
}

// ---------- Vérification des doublons ---------------------------------------

$existingTitles = [];
$existing = $api->search('items', [
    'resource_class_id' => $ficheClassId,
    'limit' => 100,
])->getContent();
foreach ($existing as $it) {
    $existingTitles[] = mb_strtolower(trim($it->displayTitle()));
}

// ---------- Boucle sur les fichiers .md -------------------------------------

$dir = '/import/validated_md';
$files = glob($dir . '/fiche_*.md');
sort($files);

if (empty($files)) { fwrite(STDERR, "Erreur : aucun fichier {$dir}/fiche_*.md\n"); exit(1); }

$created = 0; $skipped = 0; $failed = 0;

foreach ($files as $file) {
    $md = file_get_contents($file);
    $meta = parseFicheMetadata($md, basename($file));

    if ($meta['title'] === '') {
        echo "  ! " . basename($file) . " : titre introuvable, ignoré.\n";
        $failed++;
        continue;
    }
    if (in_array(mb_strtolower(trim($meta['title'])), $existingTitles, true)) {
        echo "  = " . basename($file) . " : « {$meta['title']} » existe déjà, ignoré.\n";
        $skipped++;
        continue;
    }

    $html = md2html($md);

    // Payload API Omeka
    $payload = [
        'o:resource_class' => ['o:id' => $ficheClassId],
        'o:is_public' => true,
        'o:site' => [['o:id' => $siteId]],
        'dcterms:title' => [[
            'type' => 'literal',
            'property_id' => $props['dcterms:title'],
            '@value' => $meta['title'],
        ]],
        'bibo:content' => [[
            'type' => 'literal',
            'property_id' => $props['bibo:content'],
            '@value' => $html,
        ]],
        'dcterms:hasVersion' => [[
            'type' => 'literal',
            'property_id' => $props['dcterms:hasVersion'],
            '@value' => 'v1.0',
        ]],
    ];
    if ($meta['date']) {
        $payload['dcterms:date'] = [[
            'type' => 'literal',
            'property_id' => $props['dcterms:date'],
            '@value' => $meta['date'],
        ]];
    }
    if ($meta['creator']) {
        $payload['dcterms:creator'] = [[
            'type' => 'literal',
            'property_id' => $props['dcterms:creator'],
            '@value' => $meta['creator'],
        ]];
    }
    if ($meta['description']) {
        $payload['dcterms:description'] = [[
            'type' => 'literal',
            'property_id' => $props['dcterms:description'],
            '@value' => $meta['description'],
        ]];
    }

    if ($dryRun) {
        echo "  ~ " . basename($file) . "\n";
        echo "      titre   : {$meta['title']}\n";
        echo "      date    : " . ($meta['date'] ?? '—') . "\n";
        echo "      auteur  : " . ($meta['creator'] ?? '—') . "\n";
        echo "      html    : " . mb_strlen($html) . " car.\n";
        continue;
    }

    try {
        $response = $api->create('items', $payload);
        $item = $response->getContent();
        echo "  + " . basename($file) . " -> item #{$item->id()} « {$meta['title']} »\n";
        $created++;
    } catch (\Throwable $e) {
        echo "  ! " . basename($file) . " : " . $e->getMessage() . "\n";
        $failed++;
    }
}

echo "\nRésumé : {$created} créées, {$skipped} déjà existantes, {$failed} en erreur.\n";
if (!$dryRun && $created > 0) {
    echo "\nProchain pas : réindexer AiLibrarian pour peupler pgvector :\n";
    echo "  docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/reindex_all.php\n";
    echo "OU si tu veux réindexer seulement les nouveaux items, note leurs IDs et lance reindex_one.php.\n";
}
