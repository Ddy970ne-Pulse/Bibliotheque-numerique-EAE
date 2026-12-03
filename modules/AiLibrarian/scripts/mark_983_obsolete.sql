-- =============================================================================
-- Marquer l'item 983 (« Biden = 1er roi du 7ème royaume ») comme OBSOLÈTE
-- Corrigé par item 1361 (Parminder 23/06/2026 : Trump n°1 = dernier président
-- du 6ème royaume, Trump n°2 = premier président du 7ème royaume).
--
-- Ce script :
--   1. Insère la propriété mvt:corrigéPar si elle n'existe pas encore.
--   2. Préfixe la description de #983 avec un avertissement OBSOLÈTE.
--   3. Ajoute une valeur de type ressource : mvt:corrigéPar -> #1361.
--   4. Affiche les vérifications à la fin.
--
-- Exécution :
--   docker compose exec db mysql -uomeka -pomeka_local_pwd_2026 omeka \
--     < modules/AiLibrarian/scripts/mark_983_obsolete.sql
--
-- Après exécution, réindexer #983 pour que le corpus RAG reflète le changement :
--   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/reindex_one.php 983
-- =============================================================================

-- Sécurité : transaction, on peut rollback si vérif finale KO.
START TRANSACTION;

-- -----------------------------------------------------------------------------
-- 1. Vocabulaire mvt (déjà installé). On récupère son id.
-- -----------------------------------------------------------------------------
SET @vocab_id := (SELECT id FROM vocabulary WHERE prefix = 'mvt' LIMIT 1);

-- Garde-fou : si le vocab n'existe pas, échoue proprement.
SELECT IF(@vocab_id IS NULL,
    'ERREUR : vocabulaire mvt introuvable. Import du .ttl à faire avant.',
    CONCAT('OK : vocabulaire mvt trouvé, id=', @vocab_id)
) AS check_vocab;

-- -----------------------------------------------------------------------------
-- 2. Propriété mvt:corrigéPar. Créer si absente.
-- -----------------------------------------------------------------------------
INSERT INTO property (owner_id, vocabulary_id, local_name, label, comment)
SELECT NULL, @vocab_id, 'corrigePar',
       'Corrigé par',
       'Indique qu''un item ancien est obsolète et remplacé par un item plus récent (primauté 2025-2026).'
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM property
    WHERE vocabulary_id = @vocab_id AND local_name = 'corrigePar'
);

SET @prop_corrige_id := (
    SELECT id FROM property
    WHERE vocabulary_id = @vocab_id AND local_name = 'corrigePar'
    LIMIT 1
);

SELECT CONCAT('OK : propriété mvt:corrigePar, id=', @prop_corrige_id) AS check_prop;

-- -----------------------------------------------------------------------------
-- 3. Récupérer id de la propriété dcterms:description (pour préfixer)
-- -----------------------------------------------------------------------------
SET @prop_desc_id := (
    SELECT p.id FROM property p
    JOIN vocabulary v ON v.id = p.vocabulary_id
    WHERE v.prefix = 'dcterms' AND p.local_name = 'description'
    LIMIT 1
);

-- -----------------------------------------------------------------------------
-- 4. Préfixer la description de #983 avec un avertissement OBSOLÈTE
--    (seulement si pas déjà préfixée, pour être idempotent).
-- -----------------------------------------------------------------------------
UPDATE value
SET value = CONCAT(
    '[OBSOLÈTE au 23/06/2026 — corrigé par item #1361 : Trump n°1 (2016-2020) est le dernier président du 6ème royaume, Trump n°2 (2024-) est le premier président du 7ème royaume. Voir aussi item #1367 (Blessing 21/06/2026) et Livrable 4 ICM France 2025. La formulation ci-dessous, datant de 2020-2021, est conservée pour historique.]\n\n',
    value
)
WHERE resource_id = 983
  AND property_id = @prop_desc_id
  AND type = 'literal'
  AND value NOT LIKE '[OBSOLÈTE%';

SELECT ROW_COUNT() AS rows_description_prefixed;

-- -----------------------------------------------------------------------------
-- 5. Insérer la relation mvt:corrigéPar -> #1361 (si absente)
-- -----------------------------------------------------------------------------
INSERT INTO value (resource_id, property_id, value_resource_id, type, is_public)
SELECT 983, @prop_corrige_id, 1361, 'resource', 1
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM value
    WHERE resource_id = 983
      AND property_id = @prop_corrige_id
      AND value_resource_id = 1361
);

SELECT ROW_COUNT() AS rows_relation_added;

-- -----------------------------------------------------------------------------
-- 6. Vérifications finales
-- -----------------------------------------------------------------------------
SELECT '=== VÉRIFICATION FINALE ===' AS section;

-- 6.a Description de #983 (doit commencer par [OBSOLÈTE)
SELECT SUBSTRING(value, 1, 200) AS description_apres
FROM value
WHERE resource_id = 983 AND property_id = @prop_desc_id AND type = 'literal';

-- 6.b Relation vers #1361
SELECT v.resource_id AS from_item,
       p.local_name  AS property,
       v.value_resource_id AS to_item
FROM value v
JOIN property p ON p.id = v.property_id
WHERE v.resource_id = 983 AND p.local_name = 'corrigePar';

-- -----------------------------------------------------------------------------
-- COMMIT si tout OK. Sinon ROLLBACK manuellement dans le shell mysql.
-- -----------------------------------------------------------------------------
COMMIT;

SELECT 'Terminé. Réindexer #983 : docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/reindex_one.php 983' AS next_step;
