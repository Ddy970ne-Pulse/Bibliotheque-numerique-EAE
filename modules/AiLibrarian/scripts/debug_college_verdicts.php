<?php
/**
 * Debug : affiche le detail complet des verdicts du college pour la derniere
 * synthese traitee. Permet de voir ce que les agents ont retourne quand ils
 * votent abstain unanime.
 *
 * Usage :
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/debug_college_verdicts.php
 */
chdir('/var/www/html');
require '/var/www/html/bootstrap.php';

$config = require '/var/www/html/application/config/application.config.php';
$app = \Omeka\Mvc\Application::init($config);
$services = $app->getServiceManager();
$conn = $services->get('Omeka\Connection');

$rows = $conn->fetchAllAssociative(
    "SELECT synthesis_id, agent_name, verdict, confidence, duration_ms, model_used,
            details, concerns, created_at
     FROM ai_librarian_synthesis_audit
     ORDER BY id DESC
     LIMIT 20"
);

if (empty($rows)) {
    echo "Aucun verdict en base.\n";
    exit(0);
}

foreach ($rows as $r) {
    echo "============================================================\n";
    echo "synthese #" . $r['synthesis_id'] . " - agent " . $r['agent_name'];
    echo " - verdict " . $r['verdict'] . " (conf " . $r['confidence'] . ")\n";
    echo "modele : " . $r['model_used'] . " en " . $r['duration_ms'] . "ms\n";
    echo "date   : " . $r['created_at'] . "\n";
    echo "------------------------------------------------------------\n";
    echo "DETAILS :\n";
    echo ($r['details'] ?: '(vide)') . "\n";
    echo "------------------------------------------------------------\n";
    echo "CONCERNS :\n";
    echo ($r['concerns'] ?: '[]') . "\n";
    echo "\n";
}

// Afficher aussi la synthese elle-meme
echo "\n============================================================\n";
echo "SYNTHESES EN BASE\n";
echo "============================================================\n";
$syntheses = $conn->fetchAllAssociative(
    "SELECT id, status, attempt_count, usage_count,
            question_canonical, question_variants,
            LEFT(synthesis_json, 1500) AS synthesis_preview,
            college_verdicts, college_concerns
     FROM ai_librarian_synthesis ORDER BY id DESC LIMIT 5"
);
foreach ($syntheses as $s) {
    echo "\nSynthese #" . $s['id'] . " - status=" . $s['status'];
    echo " - attempts=" . $s['attempt_count'] . " - usage=" . $s['usage_count'] . "\n";
    echo "canonical : " . $s['question_canonical'] . "\n";
    echo "variants : " . $s['question_variants'] . "\n";
    echo "synthesis_preview : " . $s['synthesis_preview'] . "\n";
    echo "college_verdicts : " . $s['college_verdicts'] . "\n";
}
