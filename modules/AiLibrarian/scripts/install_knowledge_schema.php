<?php
/**
 * Installe le schema "memoire structuree" (Living Doctrine Agent V1).
 *
 * Cree 3 tables MySQL dans la meme base que ai_librarian_chunk :
 *
 *   ai_librarian_concept  : noeuds du graphe de connaissances
 *                           (personnes, evenements, concepts, dates)
 *   ai_librarian_knowledge: affirmations doctrinales extraites du corpus
 *                           avec sources (chunks + items) et statut
 *   ai_librarian_relation : aretes du graphe (subject-predicate-object)
 *
 * Chaque enregistrement porte un statut de validation :
 *   - draft     : extrait par l'agent, pas encore evalue
 *   - pending   : evalue par l'agent critique, en attente validation Diego
 *   - validated : valide (auto ou manuel)
 *   - rejected  : rejete (auto ou manuel)
 *
 * Usage :
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/install_knowledge_schema.php
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/install_knowledge_schema.php --drop
 *
 * Idempotent : cree seulement ce qui manque, sauf avec --drop qui supprime tout.
 */
chdir('/var/www/html');
require '/var/www/html/bootstrap.php';

$drop = in_array('--drop', $argv, true);

$config = require '/var/www/html/application/config/application.config.php';
$app = \Omeka\Mvc\Application::init($config);
$services = $app->getServiceManager();
$conn = $services->get('Omeka\Connection');

if ($drop) {
    echo "!! DROP mode : suppression des tables existantes.\n";
    foreach (['ai_librarian_relation', 'ai_librarian_knowledge', 'ai_librarian_concept'] as $t) {
        $conn->executeStatement("DROP TABLE IF EXISTS {$t}");
        echo "  - {$t} supprimee\n";
    }
    echo "\n";
}

// ---------------------------------------------------------------------------
// TABLE 1 : ai_librarian_concept
// Noeuds du graphe : personnes, evenements, concepts, dates prophetiques.
// Ex. : "Biden", "7eme royaume", "Loi du Dimanche", "18 juillet 2024",
// "Trump n1", "Roi du Nord", "OIL 1989".
// ---------------------------------------------------------------------------
$sql = <<<SQL
CREATE TABLE IF NOT EXISTS ai_librarian_concept (
    id INT AUTO_INCREMENT PRIMARY KEY,

    -- Identite du concept
    name         VARCHAR(255) NOT NULL,
    normalized   VARCHAR(255) NOT NULL COMMENT 'name en lowercase + strip accents, pour dedup',
    type         VARCHAR(50)  NOT NULL COMMENT 'personne|evenement|concept|date|lieu|texte_biblique',
    aliases      JSON NULL COMMENT 'autres noms du meme concept (JSON array de strings)',
    description  TEXT NULL COMMENT 'definition courte (max 500 char)',

    -- Provenance
    first_source_item_id  INT NULL COMMENT 'item Omeka ou le concept a ete extrait la 1ere fois',
    mention_count         INT NOT NULL DEFAULT 1 COMMENT 'nombre de fois cite dans le corpus',

    -- Validation
    status       ENUM('draft','pending','validated','rejected') NOT NULL DEFAULT 'draft',
    created_at   DATETIME NOT NULL,
    updated_at   DATETIME NOT NULL,
    validated_at DATETIME NULL,
    validated_by INT NULL COMMENT 'user_id Omeka',
    notes        TEXT NULL,

    UNIQUE KEY uq_concept_normalized_type (normalized, type),
    KEY idx_concept_status (status),
    KEY idx_concept_type (type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Living Doctrine Agent V1 : noeuds du graphe de connaissances'
SQL;
$conn->executeStatement($sql);
echo "  + ai_librarian_concept   cree/deja present\n";

// ---------------------------------------------------------------------------
// TABLE 2 : ai_librarian_knowledge
// Affirmations doctrinales extraites : phrases pouvant etre citees comme
// autorite. Chaque affirmation lie 1 ou plusieurs concepts, cite ses
// sources (item + chunk), et suit son cycle de validation.
//
// Exemples :
//   - "Biden est le premier president du 7eme royaume propheticque."
//   - "Le 7eme royaume commence bon puis devient mauvais."
//   - "Trump n1 est le dernier president du 6eme royaume."
// ---------------------------------------------------------------------------
$sql = <<<SQL
CREATE TABLE IF NOT EXISTS ai_librarian_knowledge (
    id INT AUTO_INCREMENT PRIMARY KEY,

    -- Contenu de l'affirmation
    statement    TEXT NOT NULL COMMENT 'texte de l affirmation doctrinale, en francais canonique',
    statement_hash VARCHAR(64) NOT NULL COMMENT 'md5(normalized statement) pour dedup',
    category     VARCHAR(50) NOT NULL DEFAULT 'doctrinal'
                 COMMENT 'doctrinal|prophetique|historique|methodologique|correction',
    concepts     JSON NULL COMMENT 'JSON array d ids de ai_librarian_concept references',

    -- Sources et convergence
    sources           JSON NOT NULL COMMENT 'JSON array de {item_id, chunk_id, extract}',
    convergence_count INT NOT NULL DEFAULT 1 COMMENT 'nb de sources indep confirmant cette affirmation',
    date_recent       DATE NULL COMMENT 'date de la source la plus recente (pour regle 8)',

    -- Correction / evolution
    corrects_id       INT NULL COMMENT 'ai_librarian_knowledge.id qu ce nouveau statement corrige',
    superseded_by_id  INT NULL COMMENT 'reciproque : id de la correction qui remplace celle-ci',
    is_current        TINYINT(1) NOT NULL DEFAULT 1
                      COMMENT '0 = affirmation obsolete (corrigee par une autre)',

    -- Validation
    status       ENUM('draft','pending','validated','rejected') NOT NULL DEFAULT 'draft',
    created_at   DATETIME NOT NULL,
    updated_at   DATETIME NOT NULL,
    validated_at DATETIME NULL,
    validated_by INT NULL,
    review_notes TEXT NULL COMMENT 'notes de Diego lors de la validation/rejet',

    UNIQUE KEY uq_statement_hash (statement_hash),
    KEY idx_status_current (status, is_current),
    KEY idx_convergence (convergence_count),
    KEY idx_corrects (corrects_id),
    KEY idx_category (category),
    KEY idx_date_recent (date_recent)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Living Doctrine Agent V1 : affirmations doctrinales validees'
SQL;
$conn->executeStatement($sql);
echo "  + ai_librarian_knowledge cree/deja present\n";

// ---------------------------------------------------------------------------
// TABLE 3 : ai_librarian_relation
// Aretes du graphe : (subject) --predicate--> (object)
//
// Exemples :
//   Biden           --est_le--> Premier_president_du_7eme_royaume
//   Trump_n1        --est_le--> Dernier_president_du_6eme_royaume
//   7eme_royaume    --identifie_a--> Roi_du_Nord
//   Loi_du_Dimanche --a_lieu--> 18_juillet_2024
//   Fiche_15        --corrige--> Ancienne_comprehension_Trump_n2
// ---------------------------------------------------------------------------
$sql = <<<SQL
CREATE TABLE IF NOT EXISTS ai_librarian_relation (
    id INT AUTO_INCREMENT PRIMARY KEY,

    subject_concept_id INT NOT NULL,
    predicate          VARCHAR(100) NOT NULL COMMENT 'est_le|corrige|precede|succede|a_lieu|identifie_a|...',
    object_concept_id  INT NULL COMMENT 'null si l objet est une valeur libre (date, texte)',
    object_literal     TEXT NULL COMMENT 'valeur textuelle si pas de concept objet',

    -- Provenance
    sources        JSON NOT NULL COMMENT 'JSON array de {item_id, chunk_id}',
    knowledge_id   INT NULL COMMENT 'ai_librarian_knowledge dont cette relation est derivee',

    -- Validation
    status       ENUM('draft','pending','validated','rejected') NOT NULL DEFAULT 'draft',
    created_at   DATETIME NOT NULL,
    updated_at   DATETIME NOT NULL,
    validated_at DATETIME NULL,
    validated_by INT NULL,

    KEY idx_subject (subject_concept_id),
    KEY idx_object (object_concept_id),
    KEY idx_predicate (predicate),
    KEY idx_status (status),
    CONSTRAINT fk_rel_subject FOREIGN KEY (subject_concept_id)
        REFERENCES ai_librarian_concept(id) ON DELETE CASCADE,
    CONSTRAINT fk_rel_object FOREIGN KEY (object_concept_id)
        REFERENCES ai_librarian_concept(id) ON DELETE SET NULL,
    CONSTRAINT fk_rel_knowledge FOREIGN KEY (knowledge_id)
        REFERENCES ai_librarian_knowledge(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Living Doctrine Agent V1 : aretes du graphe (relations entre concepts)'
SQL;
$conn->executeStatement($sql);
echo "  + ai_librarian_relation  cree/deja present\n";

// ---------------------------------------------------------------------------
// TABLE 4 (utilitaire) : ai_librarian_extraction_log
// Track quels items ont deja ete analyses par KnowledgeExtractor pour
// eviter les doublons et savoir ce qui reste a extraire.
// ---------------------------------------------------------------------------
$sql = <<<SQL
CREATE TABLE IF NOT EXISTS ai_librarian_extraction_log (
    item_id       INT PRIMARY KEY,
    extracted_at  DATETIME NOT NULL,
    model_used    VARCHAR(100) NOT NULL COMMENT 'claude-haiku-4-5-20251001 par ex',
    concepts_count    INT NOT NULL DEFAULT 0,
    knowledge_count   INT NOT NULL DEFAULT 0,
    relations_count   INT NOT NULL DEFAULT 0,
    errors        TEXT NULL,
    KEY idx_extracted_at (extracted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Living Doctrine Agent V1 : items deja analyses par KnowledgeExtractor'
SQL;
$conn->executeStatement($sql);
echo "  + ai_librarian_extraction_log cree/deja present\n";

// ---------------------------------------------------------------------------
// Verifications finales
// ---------------------------------------------------------------------------
echo "\n== Verification ==\n";
$tables = ['ai_librarian_concept', 'ai_librarian_knowledge',
           'ai_librarian_relation', 'ai_librarian_extraction_log'];
foreach ($tables as $t) {
    $count = (int) $conn->fetchOne("SELECT COUNT(*) FROM {$t}");
    echo "  {$t} : {$count} lignes\n";
}

echo "\nSchema installe. Prochaines etapes :\n";
echo "  1. KnowledgeExtractor.php    (V1.2 - service qui analyse un item avec Haiku)\n";
echo "  2. KnowledgeStore.php        (V1.3 - CRUD + recherche + dedup)\n";
echo "  3. batch_extract_knowledge.php (V1.4 - lance l'extraction sur tous les items)\n";
echo "  4. Dashboard admin           (V1.5)\n";
echo "  5. Integration Agentic       (V1.6)\n";
