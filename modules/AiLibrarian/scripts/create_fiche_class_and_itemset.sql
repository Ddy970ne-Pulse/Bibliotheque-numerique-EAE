-- ============================================================================
-- Prérequis pour l'import Bulk des fiches doctrinales.
--   1. Créer la classe RDF mvt:Fiche (si absente).
--   2. Créer l'item set « Fiches doctrinales » (si absent).
--
-- Exécution :
--   Get-Content modules/AiLibrarian/scripts/create_fiche_class_and_itemset.sql -Raw |
--     docker compose exec -T db mysql -uomeka -pomeka_local_pwd_2026 omeka
-- ============================================================================

START TRANSACTION;

-- 1. Vocabulaire mvt
SET @vocab_id := (SELECT id FROM vocabulary WHERE prefix = 'mvt' LIMIT 1);

-- 2. Classe mvt:Fiche
INSERT INTO resource_class (owner_id, vocabulary_id, local_name, label, comment)
SELECT NULL, @vocab_id, 'Fiche',
       'Fiche doctrinale',
       'Synthèse doctrinale imprimable rédigée à partir de plusieurs études du corpus, respectant la règle des trois sources convergentes et la primauté des enseignements les plus récents.'
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM resource_class
    WHERE vocabulary_id = @vocab_id AND local_name = 'Fiche'
);

SET @fiche_class_id := (
    SELECT id FROM resource_class
    WHERE vocabulary_id = @vocab_id AND local_name = 'Fiche' LIMIT 1
);

SELECT CONCAT('OK : classe mvt:Fiche, id=', @fiche_class_id) AS check_class;

-- 3. Item set « Fiches doctrinales »
--    Un item set est une resource (type item_set) avec ses propres valeurs.
SET @dcterms_title_id := (
    SELECT p.id FROM property p JOIN vocabulary v ON v.id = p.vocabulary_id
    WHERE v.prefix = 'dcterms' AND p.local_name = 'title' LIMIT 1
);

-- Vérifier absence
SET @existing_iset := (
    SELECT r.id FROM resource r
    JOIN item_set iset ON iset.id = r.id
    JOIN value v ON v.resource_id = r.id AND v.property_id = @dcterms_title_id
    WHERE v.value = 'Fiches doctrinales' LIMIT 1
);

-- Créer si absent : d'abord la resource, puis l'item_set, puis la valeur title
INSERT INTO resource (owner_id, resource_class_id, resource_template_id, is_public, created, resource_type)
SELECT NULL, NULL, NULL, 1, NOW(), 'Omeka\\Entity\\ItemSet'
FROM DUAL WHERE @existing_iset IS NULL;

SET @new_iset_id := IF(@existing_iset IS NULL, LAST_INSERT_ID(), @existing_iset);

INSERT INTO item_set (id, is_open)
SELECT @new_iset_id, 1
FROM DUAL WHERE @existing_iset IS NULL;

INSERT INTO value (resource_id, property_id, type, value, is_public)
SELECT @new_iset_id, @dcterms_title_id, 'literal', 'Fiches doctrinales', 1
FROM DUAL WHERE @existing_iset IS NULL;

INSERT INTO value (resource_id, property_id, type, value, is_public)
SELECT @new_iset_id,
       (SELECT p.id FROM property p JOIN vocabulary v ON v.id = p.vocabulary_id
        WHERE v.prefix='dcterms' AND p.local_name='description' LIMIT 1),
       'literal',
       'Collection des fiches doctrinales imprimables produites à partir du corpus. Chaque fiche synthétise une position doctrinale avec au minimum trois sources convergentes du corpus.',
       1
FROM DUAL WHERE @existing_iset IS NULL;

SELECT CONCAT('OK : item set Fiches doctrinales, id=', @new_iset_id) AS check_iset;

-- 4. Vérifications finales
SELECT '=== VÉRIFICATION ===' AS section;

SELECT id, local_name, label
FROM resource_class
WHERE vocabulary_id = @vocab_id AND local_name = 'Fiche';

SELECT r.id, iset.is_open, v.value AS title
FROM resource r
JOIN item_set iset ON iset.id = r.id
JOIN value v ON v.resource_id = r.id AND v.property_id = @dcterms_title_id
WHERE v.value = 'Fiches doctrinales';

COMMIT;

SELECT 'Terminé. Tu peux maintenant importer les 3 fiches via Bulk Import.' AS next_step;
