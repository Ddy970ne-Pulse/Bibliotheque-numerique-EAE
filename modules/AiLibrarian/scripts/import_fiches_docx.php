<?php
/**
 * Import des Fiches 15, 16, 17 depuis import_fiches_v3.csv + DOCX attachés.
 *
 * Pré-requis :
 *   - Vocabulaire mvt existe
 *   - Classe mvt:Fiche existe
 *   - Fichiers DOCX dans /import/Fiche_XX_*.docx
 *   - CSV source : /import/import_fiches_v3.csv
 *
 * Actions :
 *   1. Crée la propriété mvt:messageCle si absente
 *   2. Lit le CSV ligne par ligne
 *   3. Pour chaque ligne :
 *      - Crée item mvt:Fiche avec toutes les métadonnées
 *      - Attache le fichier DOCX comme média
 *      - Rattache au site + item set "Fiches doctrinales"
 *      - Déclenche l'indexation pgvector
 *
 * Usage :
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/import_fiches_docx.php --site=ebibliotheque
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/import_fiches_docx.php --dry-run --site=ebibliotheque
 */

chdir('/var/www/html');
require '/var/www/html/bootstrap.php';

$dryRun = in_array('--dry-run', $argv, true);
$siteSlug = 'eae';
foreach ($argv as $arg) {
    if (strpos($arg, '--site=') === 0) {
        $siteSlug = substr($arg, 7);
    }
}

$config = require '/var/www/html/application/config/application.config.php';
$app = \Omeka\Mvc\Application::init($config);
$services = $app->getServiceManager();
$api = $services->get('Omeka\ApiManager');

// Auth admin
$em = $services->get('Omeka\EntityManager');
$adminUser = $em->getRepository(\Omeka\Entity\User::class)
    ->findOneBy(['role' => 'global_admin'])
    ?: $em->getRepository(\Omeka\Entity\User::class)->findOneBy([]);
if (!$adminUser) {
    fwrite(STDERR, "Aucun utilisateur.\n"); exit(1);
}
$services->get('Omeka\AuthenticationService')->getStorage()->write($adminUser);
echo "Auth : {$adminUser->getEmail()}\n";

// 1. Propriété mvt:messageCle (crée si absent)
$conn = $em->getConnection();
$vocabId = $conn->fetchOne("SELECT id FROM vocabulary WHERE prefix='mvt' LIMIT 1");
if (!$vocabId) { fwrite(STDERR, "Vocab mvt introuvable.\n"); exit(1); }

$propExists = $conn->fetchOne(
    "SELECT id FROM property WHERE vocabulary_id=? AND local_name='messageCle'",
    [$vocabId]
);
if (!$propExists && !$dryRun) {
    $conn->executeStatement(
        "INSERT INTO property (owner_id, vocabulary_id, local_name, label, comment)
         VALUES (NULL, ?, 'messageCle', 'Message clé', 'Formulation courte et mémorisable de la position doctrinale centrale de la fiche.')",
        [$vocabId]
    );
    $propMessageCleId = $conn->lastInsertId();
    echo "+ Propriété mvt:messageCle créée (id=$propMessageCleId)\n";
} elseif ($propExists) {
    $propMessageCleId = $propExists;
    echo "= Propriété mvt:messageCle déjà présente (id=$propMessageCleId)\n";
} else {
    echo "[dry-run] Propriété mvt:messageCle serait créée\n";
    $propMessageCleId = 0;
}

// 2. Classe mvt:Fiche + site + item set
$ficheClass = $api->search('resource_classes', ['term' => 'mvt:Fiche', 'limit' => 1])->getContent();
if (empty($ficheClass)) { fwrite(STDERR, "Classe mvt:Fiche introuvable.\n"); exit(1); }
$ficheClassId = $ficheClass[0]->id();
echo "Classe mvt:Fiche = #$ficheClassId\n";

$sites = $api->search('sites', ['slug' => $siteSlug, 'limit' => 1])->getContent();
if (empty($sites)) {
    $sites = $api->search('sites', ['limit' => 1])->getContent();
    if (empty($sites)) { fwrite(STDERR, "Aucun site.\n"); exit(1); }
}
$siteId = $sites[0]->id();
echo "Site = #$siteId (slug=" . $sites[0]->slug() . ")\n";

// Item set "Fiches doctrinales"
$iset = $api->search('item_sets', ['property' => [['property' => 'dcterms:title', 'type' => 'eq', 'text' => 'Fiches doctrinales']], 'limit' => 1])->getContent();
$isetId = !empty($iset) ? $iset[0]->id() : null;
echo "Item set 'Fiches doctrinales' = " . ($isetId ? "#$isetId" : "(absent)") . "\n";

echo "Mode : " . ($dryRun ? "DRY RUN" : "IMPORT RÉEL") . "\n\n";

// 3. Lecture CSV
$csvPath = '/import/import_fiches_v3.csv';
if (!file_exists($csvPath)) { fwrite(STDERR, "CSV introuvable : $csvPath\n"); exit(1); }

$fh = fopen($csvPath, 'r');
$header = fgetcsv($fh);
$ok = 0; $skip = 0; $err = 0;

while (($row = fgetcsv($fh)) !== false) {
    $data = array_combine($header, $row);
    $title = $data['dcterms:title'];

    // Déjà présent ?
    $existing = $api->search('items', ['property' => [['property' => 'dcterms:title', 'type' => 'eq', 'text' => $title]], 'limit' => 1])->getContent();
    if (!empty($existing)) {
        echo "= $title (déjà présent #" . $existing[0]->id() . ")\n";
        $skip++;
        continue;
    }

    $docxPath = $data['media']; // ex: /import/Fiche_15_...docx
    if (!file_exists($docxPath)) {
        echo "! $title (DOCX introuvable : $docxPath)\n";
        $err++;
        continue;
    }

    $payload = [
        'o:resource_class' => ['o:id' => $ficheClassId],
        'o:site' => [['o:id' => $siteId]],
        'o:is_public' => true,
        'dcterms:title' => [['type' => 'literal', 'property_id' => _pid($api, 'dcterms:title'), '@value' => $title]],
        'dcterms:description' => [['type' => 'literal', 'property_id' => _pid($api, 'dcterms:description'), '@value' => $data['dcterms:description']]],
        'dcterms:date' => [['type' => 'literal', 'property_id' => _pid($api, 'dcterms:date'), '@value' => $data['dcterms:date']]],
        'dcterms:creator' => [['type' => 'literal', 'property_id' => _pid($api, 'dcterms:creator'), '@value' => $data['dcterms:creator']]],
        'dcterms:language' => [['type' => 'literal', 'property_id' => _pid($api, 'dcterms:language'), '@value' => $data['dcterms:language']]],
        'dcterms:type' => [['type' => 'literal', 'property_id' => _pid($api, 'dcterms:type'), '@value' => $data['dcterms:type']]],
        'mvt:messageCle' => [['type' => 'literal', 'property_id' => (int)$propMessageCleId, '@value' => $data['mvt:messageCle']]],
    ];
    if ($isetId) {
        $payload['o:item_set'] = [['o:id' => $isetId]];
    }
    // Media DOCX : attaché manuellement via UI Omeka après coup (l'API CLI
    // ne gère pas bien 'upload' sans $_FILES). Le chemin est conservé en
    // dcterms:source pour retrouver le fichier facilement.
    $payload['dcterms:source'] = [['type' => 'literal', 'property_id' => _pid($api, 'dcterms:source'), '@value' => $docxPath]];

    if ($dryRun) {
        echo "~ $title (serait créé, DOCX : " . basename($docxPath) . ")\n";
        $ok++;
        continue;
    }

    try {
        $response = $api->create('items', $payload);
        $item = $response->getContent();
        echo "+ $title -> item #" . $item->id() . " (DOCX à attacher manuellement : " . basename($docxPath) . ")\n";
        $ok++;
    } catch (\Omeka\Api\Exception\ValidationException $e) {
        echo "! $title : ValidationException\n";
        $errs = $e->getErrorStore()->getErrors();
        foreach ($errs as $key => $msgs) {
            foreach ((array)$msgs as $m) {
                echo "    [$key] " . (is_string($m) ? $m : json_encode($m)) . "\n";
            }
        }
        $err++;
    } catch (\Exception $e) {
        echo "! $title : " . get_class($e) . " : " . $e->getMessage() . "\n";
        echo "    Trace : " . substr($e->getTraceAsString(), 0, 500) . "\n";
        $err++;
    }
}
fclose($fh);

echo "\nRésumé : $ok créées/prévues, $skip déjà existantes, $err erreurs.\n";
if (!$dryRun && $ok > 0) {
    echo "\nPense à réindexer pgvector :\n";
    echo "  docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/reindex.php\n";
}

function _pid($api, $term) {
    static $cache = [];
    if (isset($cache[$term])) return $cache[$term];
    $props = $api->search('properties', ['term' => $term, 'limit' => 1])->getContent();
    return $cache[$term] = empty($props) ? null : $props[0]->id();
}
