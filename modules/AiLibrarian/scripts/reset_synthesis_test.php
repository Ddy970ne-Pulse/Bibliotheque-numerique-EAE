<?php
/**
 * Reset propre pour re-tester V2.0 from scratch.
 * Supprime toutes les syntheses + audits + attempts.
 */
chdir('/var/www/html');
require '/var/www/html/bootstrap.php';

$config = require '/var/www/html/application/config/application.config.php';
$app = \Omeka\Mvc\Application::init($config);
$conn = $app->getServiceManager()->get('Omeka\Connection');

$n1 = $conn->executeStatement("DELETE FROM ai_librarian_synthesis_audit");
$n2 = $conn->executeStatement("DELETE FROM ai_librarian_synthesis");
$n3 = $conn->executeStatement("DELETE FROM ai_librarian_question_attempts");

echo "Reset OK:\n";
echo "  audits supprimes    : {$n1}\n";
echo "  syntheses supprimees: {$n2}\n";
echo "  attempts supprimees : {$n3}\n";
