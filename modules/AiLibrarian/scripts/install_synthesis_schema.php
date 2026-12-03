<?php
/**
 * V2.0.1 — Installation du schema "Memoire de Syntheses".
 *
 * Deux tables :
 *  - ai_librarian_synthesis : cache des syntheses doctrinales produites par
 *    le pipeline agentic. Hashees semantiquement (intent + entites).
 *  - ai_librarian_synthesis_audit : trace des verdicts du college d'agents
 *    critiques (composeur, critique, harmonisateur, biblique, methodologique).
 *
 * Usage :
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/install_synthesis_schema.php
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/install_synthesis_schema.php --drop
 */
chdir('/var/www/html');
require '/var/www/html/bootstrap.php';

$drop = in_array('--drop', $argv, true);

$config = require '/var/www/html/application/config/application.config.php';
$app = \Omeka\Mvc\Application::init($config);
$services = $app->getServiceManager();
$conn = $services->get('Omeka\Connection');

echo "== Install schema V2.0 Synthesis ==\n";
echo "Mode : " . ($drop ? "DROP + CREATE" : "CREATE IF NOT EXISTS") . "\n\n";

if ($drop) {
    echo "Suppression des tables existantes...\n";
    $conn->executeStatement("DROP TABLE IF EXISTS ai_librarian_synthesis_audit");
    $conn->executeStatement("DROP TABLE IF EXISTS ai_librarian_synthesis");
    echo "  tables supprimees.\n\n";
}

// === TABLE 1 : ai_librarian_synthesis ===
$sql1 = <<<SQL
CREATE TABLE IF NOT EXISTS ai_librarian_synthesis (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    question_hash VARCHAR(32) NOT NULL COMMENT 'md5 du canonical (intent + entites triees)',
    question_canonical TEXT NOT NULL COMMENT 'intent + entites normalisees',
    question_variants JSON NOT NULL COMMENT 'toutes les formulations qui ont matche ce hash',
    synthesis_json JSON NOT NULL COMMENT 'les 4 blocs : definition, notions_cles, ancrage_biblique, methodologie',
    synthesis_markdown MEDIUMTEXT NULL COMMENT 'version editable pour dashboard admin',
    sources_item_ids JSON NOT NULL COMMENT 'items du corpus utilises',
    sources_affirmation_ids JSON NOT NULL COMMENT 'affirmations validees utilisees',
    college_verdicts JSON NULL COMMENT '{composeur,critique,harmonisateur,biblique,methodologique} : verdict + confidence',
    college_concerns JSON NULL COMMENT 'concerns agreges des critiques',
    status ENUM('draft','pending','validated','obsolete','rejected') NOT NULL DEFAULT 'draft',
    invalidated_at DATETIME NULL,
    invalidation_reason TEXT NULL,
    attempt_count INT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'combien de fois la question a ete posee',
    usage_count INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'combien de fois la synthese a ete servie',
    last_served_at DATETIME NULL,
    validated_by VARCHAR(64) NULL COMMENT 'college ou diego',
    validated_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_hash (question_hash),
    INDEX idx_status (status),
    INDEX idx_last_served (last_served_at),
    INDEX idx_attempt (attempt_count)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
COMMENT='V2.0 Memoire de Syntheses - cache doctrinal auto-apprenant'
SQL;

$conn->executeStatement($sql1);
echo "[OK] Table ai_librarian_synthesis creee\n";

// === TABLE 2 : ai_librarian_synthesis_audit ===
$sql2 = <<<SQL
CREATE TABLE IF NOT EXISTS ai_librarian_synthesis_audit (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    synthesis_id INT UNSIGNED NOT NULL,
    agent_name ENUM('composeur','critique','harmonisateur','biblique','methodologique') NOT NULL,
    verdict ENUM('approve','reject','abstain') NOT NULL,
    confidence FLOAT NOT NULL COMMENT '0.0 a 1.0',
    concerns JSON NULL COMMENT 'liste des points souleves par l agent',
    details MEDIUMTEXT NULL COMMENT 'raisonnement complet de l agent (pour audit)',
    model_used VARCHAR(64) NULL COMMENT 'modele LLM utilise (haiku, opus, groq-oss-120b, etc.)',
    duration_ms INT UNSIGNED NULL COMMENT 'temps de calcul en millisecondes',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_synthesis (synthesis_id),
    INDEX idx_agent (agent_name),
    INDEX idx_verdict (verdict),
    CONSTRAINT fk_synthesis_audit FOREIGN KEY (synthesis_id)
        REFERENCES ai_librarian_synthesis(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
COMMENT='V2.0 Trace du college d agents critiques pour chaque synthese'
SQL;

$conn->executeStatement($sql2);
echo "[OK] Table ai_librarian_synthesis_audit creee\n";

// === TABLE 3 : ai_librarian_question_attempts ===
// Compte les tentatives sous-seuil (avant que la 3eme occurrence declenche
// la creation de la synthese). On stocke juste le hash + compteur pour
// detecter les questions recurrentes qui meritent une synthese dediee.
$sql3 = <<<SQL
CREATE TABLE IF NOT EXISTS ai_librarian_question_attempts (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    question_hash VARCHAR(32) NOT NULL,
    question_text TEXT NOT NULL,
    first_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    count INT UNSIGNED NOT NULL DEFAULT 1,
    promoted_synthesis_id INT UNSIGNED NULL COMMENT 'si !=null, promue en synthese dediee',
    PRIMARY KEY (id),
    UNIQUE KEY uniq_hash (question_hash),
    INDEX idx_count (count),
    INDEX idx_last_seen (last_seen_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
COMMENT='V2.0 Compteur de tentatives sous-seuil (seuil 1C = 3 occurrences)'
SQL;

$conn->executeStatement($sql3);
echo "[OK] Table ai_librarian_question_attempts creee\n\n";

// Sanity : afficher les tables V2.0
echo "== Verification ==\n";
$check = $conn->fetchAllAssociative(
    "SELECT TABLE_NAME, TABLE_COMMENT
     FROM information_schema.TABLES
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME IN ('ai_librarian_synthesis','ai_librarian_synthesis_audit','ai_librarian_question_attempts')
     ORDER BY TABLE_NAME"
);
foreach ($check as $row) {
    $n = $row['TABLE_NAME'];
    $count = (int) $conn->fetchOne("SELECT COUNT(*) FROM {$n}");
    echo sprintf("  %-45s : %d lignes  %s\n", $n, $count, $row['TABLE_COMMENT']);
}

echo "\nOK. V2.0.1 schema installe.\n";
echo "Prochaine etape : V2.0.2 service SynthesisStore (hash semantique + cache).\n";
