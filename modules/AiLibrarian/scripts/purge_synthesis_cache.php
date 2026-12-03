<?php
/**
 * Purge totale du cache syntheses + attempts. A lancer apres un changement de
 * prompt / de hierarchie de sources pour forcer la regeneration from scratch.
 *
 * Usage :
 *   docker exec bibliotheque-numerique-eae-omeka-1 php /var/www/html/modules/AiLibrarian/scripts/purge_synthesis_cache.php
 */
chdir('/var/www/html');
require '/var/www/html/bootstrap.php';
$config = require '/var/www/html/application/config/application.config.php';
$app = \Omeka\Mvc\Application::init($config);
$c = $app->getServiceManager()->get('Omeka\Connection');

$nSyn = (int) $c->fetchOne("SELECT COUNT(*) FROM ai_librarian_synthesis WHERE status != 'obsolete'");
$nAtt = (int) $c->fetchOne("SELECT COUNT(*) FROM ai_librarian_question_attempts");

$c->executeStatement("UPDATE ai_librarian_synthesis SET status = 'obsolete', invalidated_at = NOW(), invalidation_reason = 'purge manuelle V2.1' WHERE status != 'obsolete'");
$c->executeStatement("DELETE FROM ai_librarian_question_attempts");

echo "[OK] Syntheses marquees obsoletes : {$nSyn}\n";
echo "[OK] Question attempts purgees : {$nAtt}\n";
echo "[INFO] La prochaine question declenchera un pipeline complet.\n";
