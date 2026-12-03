<?php
/**
 * Debug : vérifier ce que l'API Omeka S retourne pour les fiches.
 * Usage :
 *   docker compose exec omeka php /var/www/html/scripts/debug_fiches_query.php
 */
require '/var/www/html/bootstrap.php';

$config = require '/var/www/html/application/config/application.config.php';
$appConfig = \Omeka\Mvc\Application::init($config)->getServiceManager();
$api = $appConfig->get('Omeka\ApiManager');

echo "== Classes mvt: ==\n";
$classes = $api->search('resource_classes', ['term' => 'mvt:Fiche', 'limit' => 5])->getContent();
foreach ($classes as $c) {
    echo sprintf("  id=%d  term=%s  label=%s\n", $c->id(), $c->term(), $c->label());
}
if (empty($classes)) {
    echo "  ! Aucune classe mvt:Fiche trouvée.\n";
    exit(1);
}
$classId = $classes[0]->id();

echo "\n== Sites ==\n";
$sites = $api->search('sites', ['limit' => 10])->getContent();
foreach ($sites as $s) {
    echo sprintf("  id=%d  slug=%s  title=%s\n", $s->id(), $s->slug(), $s->title());
}
if (empty($sites)) { echo "  ! Aucun site.\n"; exit(1); }
$siteId = $sites[0]->id();

echo "\n== Recherche items classe Fiche (sans filtre site) ==\n";
$r = $api->search('items', ['resource_class_id' => $classId, 'limit' => 10])->getContent();
echo "  total = " . count($r) . "\n";
foreach ($r as $i) {
    echo sprintf("    #%d  %s\n", $i->id(), $i->displayTitle());
}

echo "\n== Recherche items classe Fiche + filtre site (site_id={$siteId}) ==\n";
$r2 = $api->search('items', [
    'site_id' => $siteId,
    'resource_class_id' => $classId,
    'sort_by' => 'created',
    'sort_order' => 'desc',
    'limit' => 10,
])->getContent();
echo "  total = " . count($r2) . "\n";
foreach ($r2 as $i) {
    echo sprintf("    #%d  %s\n", $i->id(), $i->displayTitle());
}

echo "\n== Item pool du site ==\n";
$site = $api->read('sites', $siteId)->getContent();
$pool = $site->itemPool();
echo "  pool = " . json_encode($pool) . "\n";
