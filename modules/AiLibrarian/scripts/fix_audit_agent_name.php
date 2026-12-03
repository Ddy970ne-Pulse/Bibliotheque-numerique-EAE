<?php
/**
 * V2.0.6 fix : passer agent_name d'ENUM a VARCHAR(50) pour accepter les
 * noms des nouveaux agents consolidateurs (sources_bibliques, socle_doctrinal,
 * methodologie, redacteur) ainsi que les anciens pour compat.
 */
chdir('/var/www/html');
require '/var/www/html/bootstrap.php';
$config = require '/var/www/html/application/config/application.config.php';
$app = \Omeka\Mvc\Application::init($config);
$conn = $app->getServiceManager()->get('Omeka\Connection');

echo "Avant : " . $conn->fetchOne("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ai_librarian_synthesis_audit' AND COLUMN_NAME = 'agent_name'") . "\n";

$conn->executeStatement("ALTER TABLE ai_librarian_synthesis_audit MODIFY COLUMN agent_name VARCHAR(50) NOT NULL");

echo "Apres : " . $conn->fetchOne("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ai_librarian_synthesis_audit' AND COLUMN_NAME = 'agent_name'") . "\n";
echo "OK.\n";
