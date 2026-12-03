-- ============================================================================
-- Bootstrap du vocabulaire custom "mvt" (Mouvement Eden à Eden).
-- À lancer UNE SEULE FOIS avant create_fiche_class_and_itemset.sql,
-- sur une base Omeka fraîchement installée.
--
-- Exécution :
--   Get-Content modules/AiLibrarian/scripts/bootstrap_mvt_vocabulary.sql -Raw |
--     docker compose exec -T -e MYSQL_PWD="$mdp" db mysql -u root omeka
-- ============================================================================

START TRANSACTION;

-- Créer le vocabulaire mvt s'il n'existe pas
INSERT INTO vocabulary (owner_id, namespace_uri, prefix, label, comment)
SELECT NULL,
       'https://edenaeden.org/ns/mvt#',
       'mvt',
       'Mouvement Eden à Eden',
       'Vocabulaire custom pour les concepts doctrinaux du mouvement Eden à Eden : fiches synthétiques, corrections, phases dispensationnelles.'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM vocabulary WHERE prefix = 'mvt');

SET @vocab_id := (SELECT id FROM vocabulary WHERE prefix = 'mvt' LIMIT 1);
SELECT CONCAT('OK : vocabulaire mvt, id=', @vocab_id) AS check_vocab;

COMMIT;
