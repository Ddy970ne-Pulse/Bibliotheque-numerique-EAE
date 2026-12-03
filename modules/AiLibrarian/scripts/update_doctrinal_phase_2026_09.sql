-- ==========================================================================
-- V2.6 — Mise à jour de la phase doctrinale active après les études
-- EUX NOUS UN (26/09/2026), Imparfaitement Parfait, À quoi ressemble,
-- Nous sommes différentes (3 Adams).
-- ==========================================================================

START TRANSACTION;

-- Désactiver toutes les phases actuelles
UPDATE ai_librarian_doctrinal_phase SET is_active = 0;

-- Nouvelle phase active
INSERT INTO ai_librarian_doctrinal_phase (phase_name, starts_at, is_active, content, created_at, updated_at)
VALUES (
  'Post-LD-NA',
  '2026-09-26',
  1,
  'PHASE ACTUELLE : Post-LD / Nouvelle Alliance (depuis le 26 septembre 2026).

CADRE DOCTRINAL DE RÉFÉRENCE (études fondatrices) :

1. EUX / NOUS / OU UN (Parminder Biant, 26/09/2026)
   - Les trois passages bibliques Daniel 12:2, Apocalypse 20:1-15, Apocalypse 22:14
     parlent apparemment de deux groupes (bons/mauvais, vie/mort).
   - Cette lecture littérale appartient à l''Ancienne Alliance.
   - Depuis la Pentecôte (Galates 3:28 "il n''y a ni Juif ni Grec"),
     Dieu traite TOUS les êtres humains de la même manière.
   - La médiation humaine du Mouvement est TERMINÉE : plus d''évangélisation
     publique, Dieu met directement Sa loi dans les cœurs des Gentils.
   - Ellen G. White avait une compréhension CONFUSE de la nouvelle alliance.
   - Le modèle "Eux vs Nous" comme catégories de salut final est CORRIGÉ.
   - Diagnostic : celui qui s''accroche à "Eux vs Nous" et à la médiation humaine
     est "Adventiste de cœur", pas encore pleinement dans le Mouvement.

2. IMPARFAITEMENT PARFAIT (Parminder Biant, 26/09/2026)
   - Ligne temporelle : Genèse → 1er Avènement : deux groupes.
   - À partir des Actes (Pentecôte, Paul, 3ème ange) : plus de distinction
     bons/mauvais pour le salut. Tous sont "bons" (Israël + Gentils).
   - La perfection n''est pas auto-définie : il faut demander à Dieu ce qu''elle est.

3. À QUOI RESSEMBLE L''ABSENCE DE MOÏSE (Blessing Nyoni, 03/10/2026)
   - Dans l''Ancien Testament : feu du ciel tuait ceux qui n''écoutaient pas.
   - Luc 9:54-55 : Jésus reprend les disciples qui veulent faire descendre le feu
     ("Vous ne savez pas de quel esprit vous êtes").
   - Aujourd''hui, fin du rôle de médiateur = Jésus ne tue plus pour non-écoute.
   - Grille Ancienne/Nouvelle Alliance = structure pour comprendre comment Dieu
     gère les gens aux différentes époques.

4. NOUS SOMMES DIFFÉRENTES — 3 ADAMS (Curtis Robinson, 03/10/2026)
   - Trois points tournants institutionnels de l''humanité :
     Adam 1 (Éden) : affecte toute l''humanité par la chute.
     Adam 2 (Jésus) : démontre un ordre mondial particulier.
     Adam 3 (Mouvement actuel) : dernier homme, reproduit le caractère de Jésus.
   - Développement d''Adam 3 : PAS par la guerre (évangélisation publique)
     mais par étude en petite pièce (grain de sénevé).
   - Objectif : rédiger une CONSTITUTION pour l''humanité qui s''étend à tous.
   - Pourquoi rester dans le Mouvement si tous sont sauvés : construire
     l''institution par sacrifice, sans gloire, pour permettre à Jésus de revenir.

RÈGLES DOCTRINALES CENTRALES DE CETTE PHASE :

- Ne JAMAIS employer "Eux vs Nous" comme cadre de salut final.
- Ne JAMAIS enseigner la médiation humaine du Mouvement comme active.
- Ne JAMAIS invoquer la lecture littérale de Dan 12:2 / Apo 20 / Apo 22:14
  pour parler du salut des Gentils.
- TOUJOURS référencer "Ou UN" (unité), médiation terminée, Adam 3,
  constitution pour l''humanité, loi dans les cœurs.
- Les enseignants de référence pour cette phase sont PB, Curtis, Blessing.
- Ellen G. White sur ces sujets : citée avec précaution, car confuse sur la
  nouvelle alliance.',
  NOW(),
  NOW()
);

-- Vérification
SELECT id, phase_name, is_active, starts_at, LENGTH(content) AS content_chars
FROM ai_librarian_doctrinal_phase
ORDER BY id DESC
LIMIT 5;

COMMIT;
