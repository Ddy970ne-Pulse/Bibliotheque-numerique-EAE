<?php
/**
 * Diagnostic V1.4 — Inspecte le contenu indexe des items pour comprendre
 * pourquoi certains items produisent une extraction pauvre.
 *
 * Sortie : distribution de nombre de chunks par item, taille totale, classe.
 *
 * Usage :
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/inspect_items_content.php
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/inspect_items_content.php --ids=916,917,1937
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/inspect_items_content.php --poor
 *     -> montre uniquement les items <= 2 chunks OU <= 2000 caracteres
 */
chdir('/var/www/html');
require '/var/www/html/bootstrap.php';

$idsExplicit = [];
$onlyPoor = false;
foreach ($argv as $a) {
    if (strpos($a, '--ids=') === 0) $idsExplicit = array_map('intval', explode(',', substr($a, 6)));
    elseif ($a === '--poor') $onlyPoor = true;
}

$config = require '/var/www/html/application/config/application.config.php';
$app = \Omeka\Mvc\Application::init($config);
$services = $app->getServiceManager();
$conn = $services->get('Omeka\Connection');

// Recupere tous les items avec leurs stats de chunks (echappement backslash SQL correct)
$sql = "SELECT
    r.id,
    COALESCE(rc.local_name, '(sans classe)') AS classe,
    r.title AS titre_raw,
    (SELECT COUNT(*) FROM ai_librarian_chunk c WHERE c.item_id = r.id) AS nb_chunks,
    (SELECT COALESCE(SUM(CHAR_LENGTH(c.content)), 0) FROM ai_librarian_chunk c WHERE c.item_id = r.id) AS taille_totale
    FROM resource r
    LEFT JOIN resource_class rc ON rc.id = r.resource_class_id
    WHERE r.resource_type = ?
    ORDER BY r.id ASC";

$rows = $conn->fetchAllAssociative($sql, ['Omeka\\Entity\\Item']);

if (!empty($idsExplicit)) {
    $rows = array_values(array_filter($rows, fn($r) => in_array((int) $r['id'], $idsExplicit, true)));
}
if ($onlyPoor) {
    $rows = array_values(array_filter($rows, fn($r) => (int) $r['nb_chunks'] <= 2 || (int) $r['taille_totale'] <= 2000));
}

echo "== Diagnostic contenu items ==\n";
printf("%-6s | %-25s | %-4s | %-8s | %s\n", "ID", "Classe", "Chks", "Chars", "Titre");
echo str_repeat("-", 100) . "\n";

$stats = ['total' => 0, 'zero_chunks' => 0, 'peu_chunks' => 0, 'gros' => 0];
$byClass = [];

foreach ($rows as $r) {
    $id = (int) $r['id'];
    $nb = (int) $r['nb_chunks'];
    $sz = (int) $r['taille_totale'];
    $classe = $r['classe'];
    $titre = mb_substr($r['titre_raw'] ?: '(sans titre)', 0, 50);

    printf("#%-5d | %-25s | %-4d | %-8d | %s\n", $id, $classe, $nb, $sz, $titre);

    $stats['total']++;
    if ($nb === 0) $stats['zero_chunks']++;
    elseif ($nb <= 2) $stats['peu_chunks']++;
    if ($sz >= 20000) $stats['gros']++;

    $byClass[$classe] ??= ['nb' => 0, 'sum_chunks' => 0, 'sum_chars' => 0];
    $byClass[$classe]['nb']++;
    $byClass[$classe]['sum_chunks'] += $nb;
    $byClass[$classe]['sum_chars'] += $sz;
}

echo "\n== Stats globales ==\n";
echo "Items inspectes    : {$stats['total']}\n";
echo "Sans chunks        : {$stats['zero_chunks']}\n";
echo "1-2 chunks         : {$stats['peu_chunks']}\n";
echo "Riches (>= 20k car): {$stats['gros']}\n";

echo "\n== Moyenne par classe ==\n";
printf("%-25s | %-6s | %-10s | %-10s\n", "Classe", "Items", "Chks/item", "Chars/item");
foreach ($byClass as $classe => $s) {
    printf("%-25s | %-6d | %-10.1f | %-10d\n",
        $classe, $s['nb'],
        $s['sum_chunks'] / max(1, $s['nb']),
        $s['sum_chars'] / max(1, $s['nb']));
}
