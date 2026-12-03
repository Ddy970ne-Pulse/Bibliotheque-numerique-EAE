<?php
/**
 * Diagnostic des doublons entre imports Firebase (items < 1958) et
 * imports Google Drive (1958-1999).
 *
 * Stratégie de matching :
 *   - Normalise chaque titre : lowercase, sans accents, espaces simples,
 *     retire mots-outils ("de", "la", "et", "publication", "cme", "pb"…).
 *   - Extrait tokens >= 4 lettres.
 *   - Pour chaque item GDrive, cherche parmi les items Firebase ceux
 *     dont l'intersection Jaccard >= 0.55 (ajustable).
 *   - Récupère les stats de richesse pour chaque paire : nb chunks,
 *     taille bibo:content, nb relations (dcterms:relation, references).
 *   - Recommandation automatique : garder celui avec le plus de chunks
 *     (contenu textuel indexable) sauf si l'autre a des relations que
 *     le premier n'a pas.
 *
 * Usage :
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/find_duplicates.php
 *   ... --min=0.5    (seuil Jaccard, défaut 0.55)
 *   ... --gdrive=1958-1999   (range items nouveaux)
 *   ... --export=/import/duplicates_report.csv
 */
chdir('/var/www/html');
require '/var/www/html/bootstrap.php';

$minSim = 0.55;
$gdriveRange = [1958, 1999];
$exportCsv = null;
foreach ($argv as $a) {
    if (strpos($a, '--min=') === 0) $minSim = (float) substr($a, 6);
    elseif (strpos($a, '--gdrive=') === 0) {
        [$lo, $hi] = explode('-', substr($a, 9));
        $gdriveRange = [(int)$lo, (int)$hi];
    }
    elseif (strpos($a, '--export=') === 0) $exportCsv = substr($a, 9);
}

$config = require '/var/www/html/application/config/application.config.php';
$app = \Omeka\Mvc\Application::init($config);
$services = $app->getServiceManager();
$api = $services->get('Omeka\ApiManager');
$connection = $services->get('Omeka\Connection');

// Auth admin pour ACL
$em = $services->get('Omeka\EntityManager');
$admin = $em->getRepository(\Omeka\Entity\User::class)->findOneBy(['role' => 'global_admin']);
$services->get('Omeka\AuthenticationService')->getStorage()->write($admin);

$stopwords = ['de', 'la', 'le', 'les', 'du', 'des', 'et', 'ou', 'au', 'aux',
    'un', 'une', 'sur', 'pour', 'par', 'dans', 'avec', 'sans',
    'publication', 'notes', 'note', 'article', 'articles', 'main',
    'eae', 'eae_', 'cme', 'pb', 'tl', 'us', 'jl', 'tm', 'cm', 'lgc', 'lvs',
    'part', 'complet', 'v2', 'v3', 'ii', 'iii', 'iv',
];

function normalizeTitle(string $s): string {
    $s = mb_strtolower($s, 'UTF-8');
    // Retire accents
    $s = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) ?: $s;
    // Remplace séparateurs par espace
    $s = preg_replace('/[^a-z0-9]+/', ' ', $s);
    return trim(preg_replace('/\s+/', ' ', $s));
}

function tokens(string $normalized, array $stopwords): array {
    $tokens = explode(' ', $normalized);
    $out = [];
    foreach ($tokens as $t) {
        if (mb_strlen($t) < 4) continue;
        if (in_array($t, $stopwords, true)) continue;
        if (preg_match('/^\d+$/', $t)) continue;
        $out[$t] = true;
    }
    return array_keys($out);
}

function jaccard(array $a, array $b): float {
    if (empty($a) || empty($b)) return 0.0;
    $sA = array_flip($a); $sB = array_flip($b);
    $inter = count(array_intersect_key($sA, $sB));
    $union = count($sA + $sB);
    return $inter / $union;
}

/** Stats de richesse d'un item */
function itemStats(\Doctrine\DBAL\Connection $c, $api, int $id): array {
    $chunks = (int) $c->fetchOne('SELECT COUNT(*) FROM ai_librarian_chunk WHERE item_id=?', [$id]);
    $item = $api->read('items', $id)->getContent();
    $bibo = 0;
    foreach ($item->value('bibo:content', ['all' => true]) ?: [] as $v) {
        $bibo += mb_strlen(strip_tags((string) $v));
    }
    $desc = 0;
    foreach ($item->value('dcterms:description', ['all' => true]) ?: [] as $v) {
        $desc += mb_strlen((string) $v);
    }
    $rel = count($item->value('dcterms:relation', ['all' => true]) ?: []);
    $creator = (string) ($item->value('dcterms:creator') ?: '');
    $subject = (string) ($item->value('dcterms:subject') ?: '');
    $class = $item->resourceClass();
    return [
        'title' => $item->displayTitle(),
        'chunks' => $chunks,
        'bibo_len' => $bibo,
        'desc_len' => $desc,
        'relations' => $rel,
        'creator' => $creator,
        'subject' => $subject,
        'class' => $class ? $class->label() : '',
    ];
}

// ---- Charge tous les titres Firebase (id < gdrive_lo) ---------------------

echo "Chargement des titres...\n";
$fbTitles = $connection->fetchAllAssociative(
    'SELECT r.id, r.title FROM resource r
     WHERE r.resource_type = ? AND r.id < ? AND r.title IS NOT NULL AND r.title <> ""',
    ['Omeka\Entity\Item', $gdriveRange[0]]
);
$gdItems = $connection->fetchAllAssociative(
    'SELECT r.id, r.title FROM resource r
     WHERE r.resource_type = ? AND r.id BETWEEN ? AND ? AND r.title IS NOT NULL',
    ['Omeka\Entity\Item', $gdriveRange[0], $gdriveRange[1]]
);
echo "  Firebase : " . count($fbTitles) . " items\n";
echo "  GDrive   : " . count($gdItems) . " items\n";

// Précalcule les tokens Firebase
$fbTokensMap = [];
foreach ($fbTitles as $row) {
    $fbTokensMap[$row['id']] = tokens(normalizeTitle((string) $row['title']), $stopwords);
}

// ---- Détecte les paires -------------------------------------------------

$pairs = [];
foreach ($gdItems as $row) {
    $id = (int) $row['id'];
    $tks = tokens(normalizeTitle((string) $row['title']), $stopwords);
    if (empty($tks)) continue;
    $matches = [];
    foreach ($fbTokensMap as $fbId => $fbTks) {
        $sim = jaccard($tks, $fbTks);
        if ($sim >= $minSim) {
            $matches[] = ['fb_id' => (int) $fbId, 'sim' => $sim];
        }
    }
    if (!empty($matches)) {
        usort($matches, fn($a, $b) => $b['sim'] <=> $a['sim']);
        $pairs[] = ['gdrive_id' => $id, 'matches' => array_slice($matches, 0, 3)];
    }
}

// ---- Affiche + recommande + export CSV -----------------------------------

echo "\n== Paires candidates (Jaccard >= {$minSim}) ==\n\n";
if (empty($pairs)) {
    echo "Aucun doublon détecté.\n";
    exit(0);
}

$csv = null;
if ($exportCsv) {
    $csv = @fopen($exportCsv, 'w');
    if ($csv === false) {
        fwrite(STDERR, "! Impossible d'écrire {$exportCsv} (droits ?). Poursuite sans export.\n");
        $csv = null;
        $exportCsv = null;
    }
}
if ($csv) {
    fputcsv($csv, ['gdrive_id', 'firebase_id', 'similarity',
        'gdrive_title', 'firebase_title', 'gdrive_chunks', 'firebase_chunks',
        'gdrive_bibo_len', 'firebase_bibo_len', 'gdrive_relations', 'firebase_relations',
        'recommendation']);
}

foreach ($pairs as $p) {
    $gd = itemStats($connection, $api, $p['gdrive_id']);
    echo "→ GDrive #{$p['gdrive_id']}  « {$gd['title']} »\n";
    echo "     class={$gd['class']}  chunks={$gd['chunks']}  bibo={$gd['bibo_len']}car  desc={$gd['desc_len']}car  rel={$gd['relations']}\n";
    foreach ($p['matches'] as $m) {
        $fb = itemStats($connection, $api, $m['fb_id']);
        // Recommandation : garde celui avec le plus de chunks ; ex aequo → celui avec plus de relations
        $keepGd = ($gd['chunks'] > $fb['chunks'])
            || ($gd['chunks'] === $fb['chunks'] && $gd['relations'] >= $fb['relations']);
        $reco = $keepGd
            ? "GARDER GDrive #{$p['gdrive_id']}, SUPPRIMER Firebase #{$m['fb_id']}"
            : "GARDER Firebase #{$m['fb_id']}, SUPPRIMER GDrive #{$p['gdrive_id']}";
        // Cas spécial : conserver les 2 si l'un a des relations que l'autre n'a pas
        if ($fb['relations'] > 0 && $gd['relations'] === 0 && $gd['chunks'] > $fb['chunks']) {
            $reco = "MERGE : copier relations FB #{$m['fb_id']} vers GDrive #{$p['gdrive_id']}, puis SUPPRIMER FB";
        }
        printf("   %.2f  ← FB #%d  « %s »\n",
            $m['sim'], $m['fb_id'], mb_substr($fb['title'], 0, 70));
        echo "         class={$fb['class']}  chunks={$fb['chunks']}  bibo={$fb['bibo_len']}car  desc={$fb['desc_len']}car  rel={$fb['relations']}\n";
        echo "         → {$reco}\n";

        if ($csv) {
            fputcsv($csv, [
                $p['gdrive_id'], $m['fb_id'], round($m['sim'], 3),
                $gd['title'], $fb['title'],
                $gd['chunks'], $fb['chunks'],
                $gd['bibo_len'], $fb['bibo_len'],
                $gd['relations'], $fb['relations'],
                $reco,
            ]);
        }
    }
    echo "\n";
}

if ($csv) {
    fclose($csv);
    echo "Export CSV écrit : {$exportCsv}\n";
}
echo "Total paires détectées : " . count($pairs) . "\n";
echo "\nÉtape suivante : valider chaque recommandation, puis lancer cleanup_duplicates.php --apply avec la liste des IDs à supprimer.\n";
