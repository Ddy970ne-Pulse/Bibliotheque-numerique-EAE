<?php
/**
 * V2.0.6 — Installation de la table "Phase Doctrinale".
 *
 * Permet a Diego de maintenir le contexte doctrinal actuel du mouvement
 * (methodes actives, methodes obsoletes, nouvelles cles) et de le fournir
 * aux agents du college pour qu'ils ne penalisent pas une methode retiree
 * et qu'ils tiennent compte des bascules recentes (ex: Loi du Dimanche
 * du 18/07/2024 qui a invalide le modele repetitif).
 *
 * Usage :
 *   docker compose exec omeka php /var/www/html/modules/AiLibrarian/scripts/install_doctrinal_phase.php
 */
chdir('/var/www/html');
require '/var/www/html/bootstrap.php';

$config = require '/var/www/html/application/config/application.config.php';
$app = \Omeka\Mvc\Application::init($config);
$conn = $app->getServiceManager()->get('Omeka\Connection');

echo "== Install table ai_librarian_doctrinal_phase ==\n\n";

$sql = <<<SQL
CREATE TABLE IF NOT EXISTS ai_librarian_doctrinal_phase (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    phase_name VARCHAR(100) NOT NULL COMMENT 'ex: Post-LD',
    starts_at DATE NULL COMMENT 'date de bascule (ex: 2024-07-18 pour LD)',
    ends_at DATE NULL COMMENT 'NULL = phase courante',
    is_active TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = phase actuellement en vigueur (une seule a la fois)',
    content MEDIUMTEXT NOT NULL COMMENT 'texte libre : methodes actives, obsoletes, nouvelles cles. Lu par le college.',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
COMMENT='V2.0.6 Phase doctrinale actuelle du mouvement, lue par le college d agents'
SQL;

$conn->executeStatement($sql);
echo "[OK] Table ai_librarian_doctrinal_phase creee\n";

// Si aucune phase active, inserer un seed par defaut (Post-LD)
$existing = (int) $conn->fetchOne("SELECT COUNT(*) FROM ai_librarian_doctrinal_phase WHERE is_active = 1");
if ($existing === 0) {
    $defaultContent = <<<PHASE
Phase doctrinale actuelle du mouvement : POST-LOI DU DIMANCHE (depuis 18/07/2024)

=== METHODES ACTIVES ===
- Chazon (vision panoramique) : lecture d'une ligne prophetique entiere
- Mareh (vision progressive) : etapes et transitions a l'interieur d'une ligne
- Ligne-sur-ligne : parallelisme entre lignes historiques, pondere par la dispensation
- Dispensation : chaque ligne prophetique a sa propre FTG, son propre temps
- Allusion prophetique : lecture directe apocalyptique des evenements contemporains
- Les 14 regles de Miller restent le socle hermeneutique de reference

=== METHODES OBSOLETES DEPUIS LA LD (18/07/2024) ===
- Modele repetitif : n'est plus d'actualite. La temporalite prophetique a bascule, la ligne de l'Humanite s'approche de sa FTG (3 janvier 2026), le modele de repetition historique n'est plus la cle de lecture dominante.

=== CORRECTIONS DOCTRINALES RECENTES ===
- Loi du Dimanche : union Culture/Etat (non plus Eglise/Etat comme compris avant 2022)
- 7eme royaume : commence avec Biden en 2021 (phase initiale bonne) ; Trump n1 (2016-2020) etait le dernier du 6eme ; Trump n2 (depuis 20/01/2025) incarne la Femme mauvaise
- FTG Humanite datee au 3 janvier 2026
- Correction officielle attestee dans la Fiche 15 v2.0 (bibliotheque 2026)

=== NOUVELLES CLES INTERPRETATIVES ===
- Culture/Etat comme nouvelle lecture de la LD (vs ancienne Eglise/Etat)
- MAGA comme instrument doctrinal du rejet officiel de l'OIL
- Projet 2025 comme formalisation programmatique du rejet
- Fin du Temps de Grace propre a la Ligne de l'Humanite (contexte dispensationnel)

=== REGLE POUR LES AGENTS DU COLLEGE ===
- Ne JAMAIS penaliser l'absence d'une methode obsolete (ex: modele repetitif)
- INTEGRER les nouvelles cles interpretatives dans les propositions d'enrichissement
- RESPECTER les corrections doctrinales recentes (prioriser les enseignements 2024-2026)
PHASE;

    $conn->executeStatement(
        "INSERT INTO ai_librarian_doctrinal_phase
            (phase_name, starts_at, ends_at, is_active, content, created_at, updated_at)
         VALUES ('Post-LD', '2024-07-18', NULL, 1, ?, NOW(), NOW())",
        [$defaultContent]
    );
    echo "[OK] Phase par defaut 'Post-LD' inseree (active)\n";
} else {
    echo "Phase active deja presente, pas de seed.\n";
}

echo "\n== Verification ==\n";
$rows = $conn->fetchAllAssociative(
    "SELECT id, phase_name, starts_at, is_active, LENGTH(content) AS content_len
     FROM ai_librarian_doctrinal_phase ORDER BY id"
);
foreach ($rows as $r) {
    printf("  #%d  %-20s  depuis %s  active=%d  content=%d chars\n",
        $r['id'], $r['phase_name'], $r['starts_at'] ?? 'N/A', $r['is_active'], $r['content_len']);
}

echo "\nOK. Pour editer la phase actuelle :\n";
echo "  docker compose exec omeka php -r '...' OU dashboard admin V2.0.7\n";
