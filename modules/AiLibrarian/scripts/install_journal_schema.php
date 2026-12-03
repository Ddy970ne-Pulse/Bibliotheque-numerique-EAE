<?php
/**
 * V3 - Installation du schema journal + rollback.
 *
 * Table `ai_librarian_journal` : trace chaque action sensible (persist synthese,
 * updateStatus, markObsolete, invalidation cascade, phase doctrinale update,
 * delete). Chaque entree porte un `rollback_payload` JSON permettant de rejouer
 * l'etat precedent via SynthesisJournal::rollback($id).
 *
 * Usage :
 *   docker exec -it <omeka_php> php modules/AiLibrarian/scripts/install_journal_schema.php
 */
chdir('/var/www/html');
require '/var/www/html/bootstrap.php';
$config = require '/var/www/html/application/config/application.config.php';
$app = \Omeka\Mvc\Application::init($config);
$container = $app->getServiceManager();

/** @var \Doctrine\DBAL\Connection $connection */
$connection = $container->get('Omeka\Connection');

$sql = <<<SQL
CREATE TABLE IF NOT EXISTS ai_librarian_journal (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    actor VARCHAR(100) NOT NULL DEFAULT 'system',
    action VARCHAR(80) NOT NULL,
    entity_type VARCHAR(50) NOT NULL,
    entity_id BIGINT UNSIGNED NULL,
    summary VARCHAR(500) NULL,
    before_state LONGTEXT NULL,
    after_state LONGTEXT NULL,
    rollback_payload LONGTEXT NULL,
    rollback_available TINYINT(1) NOT NULL DEFAULT 1,
    rolled_back_at DATETIME NULL,
    rolled_back_by VARCHAR(100) NULL,
    PRIMARY KEY (id),
    INDEX idx_entity (entity_type, entity_id),
    INDEX idx_action (action),
    INDEX idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
SQL;

$connection->executeStatement($sql);
echo "[OK] Table ai_librarian_journal creee ou deja existante.\n";

$count = (int) $connection->fetchOne("SELECT COUNT(*) FROM ai_librarian_journal");
echo "[INFO] Lignes existantes : {$count}\n";
