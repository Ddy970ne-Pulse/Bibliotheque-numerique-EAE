<?php

namespace AiLibrarian\Controller\Admin;

use AiLibrarian\Service\SynthesisJournal;
use AiLibrarian\Service\SynthesisStore;
use Doctrine\DBAL\Connection;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\JsonModel;
use Laminas\View\Model\ViewModel;

/**
 * V2.0.7 - Dashboard admin pour la memoire de syntheses + phase doctrinale.
 *
 * Route : /admin/ai-librarian/synthesis
 *
 * Fonctionnalites :
 *  - Vue liste des syntheses avec filtres (status)
 *  - Detail d'une synthese : v2 consolidee + propositions des 4 agents + audit
 *  - Edition de la phase doctrinale actuelle (methodes actives/obsoletes/nouvelles)
 *  - Actions : valider manuellement, invalider, supprimer, re-trigger pipeline
 */
class SynthesisController extends AbstractActionController
{
    private Connection $connection;
    private SynthesisStore $store;
    private ?SynthesisJournal $journal;

    public function __construct(Connection $connection, SynthesisStore $store, ?SynthesisJournal $journal = null)
    {
        $this->connection = $connection;
        $this->store = $store;
        $this->journal = $journal;
    }

    private function actor(): string
    {
        return 'diego';
    }

    public function indexAction()
    {
        $stats = $this->store->getStats();
        $phaseActive = $this->connection->fetchAssociative(
            "SELECT * FROM ai_librarian_doctrinal_phase WHERE is_active = 1 ORDER BY updated_at DESC LIMIT 1"
        );
        return new ViewModel([
            'stats' => $stats,
            'phase' => $phaseActive,
        ]);
    }

    /**
     * GET /admin/ai-librarian/synthesis/list?status=...
     */
    public function listAction()
    {
        $status = $this->params()->fromQuery('status', '');
        $rows = $this->store->listRecent(100, $status ?: null);
        return new JsonModel(['rows' => $rows]);
    }

    /**
     * GET /admin/ai-librarian/synthesis/detail?id=N
     */
    public function detailAction()
    {
        $id = (int) $this->params()->fromQuery('id', 0);
        if (!$id) return new JsonModel(['error' => 'id manquant']);

        $synth = $this->connection->fetchAssociative(
            "SELECT * FROM ai_librarian_synthesis WHERE id = ?", [$id]
        );
        if (!$synth) return new JsonModel(['error' => 'synthese introuvable']);

        foreach (['question_variants','synthesis_json','sources_item_ids','sources_affirmation_ids',
                  'college_verdicts','college_concerns'] as $k) {
            if (isset($synth[$k]) && is_string($synth[$k])) {
                $synth[$k] = json_decode($synth[$k], true);
            }
        }

        $audits = $this->connection->fetchAllAssociative(
            "SELECT agent_name, verdict, confidence, concerns, details, model_used, duration_ms, created_at
             FROM ai_librarian_synthesis_audit
             WHERE synthesis_id = ?
             ORDER BY id ASC", [$id]
        );
        foreach ($audits as &$a) {
            if (!empty($a['concerns']) && is_string($a['concerns'])) {
                $a['concerns'] = json_decode($a['concerns'], true);
            }
        }

        return new JsonModel(['synthesis' => $synth, 'audits' => $audits]);
    }

    /**
     * POST /admin/ai-librarian/synthesis/update-status
     * body : { id, status }
     */
    public function updateStatusAction()
    {
        $id = (int) $this->params()->fromPost('id', 0);
        $status = (string) $this->params()->fromPost('status', '');
        if (!$id || !in_array($status, ['draft','pending','validated','obsolete','rejected'], true)) {
            return new JsonModel(['error' => 'params invalides']);
        }
        $before = $this->connection->fetchAssociative(
            "SELECT status, invalidated_at, invalidation_reason FROM ai_librarian_synthesis WHERE id = ?",
            [$id]
        );
        $this->connection->executeStatement(
            "UPDATE ai_librarian_synthesis SET status = ?, validated_by = ?, validated_at = NOW(), updated_at = NOW() WHERE id = ?",
            [$status, $this->actor(), $id]
        );
        if ($this->journal) {
            $this->journal->log(
                SynthesisJournal::ACTION_SYNTHESIS_STATUS,
                'synthesis', $id, $before ?: null, ['status' => $status],
                sprintf('Statut synthese #%d -> %s', $id, $status),
                $this->actor()
            );
        }
        return new JsonModel(['updated' => 1, 'status' => $status]);
    }

    /**
     * POST /admin/ai-librarian/synthesis/delete
     * body : { id }
     */
    public function deleteAction()
    {
        $id = (int) $this->params()->fromPost('id', 0);
        if (!$id) return new JsonModel(['error' => 'id manquant']);
        $before = $this->connection->fetchAssociative("SELECT * FROM ai_librarian_synthesis WHERE id = ?", [$id]);
        $this->connection->executeStatement("DELETE FROM ai_librarian_synthesis WHERE id = ?", [$id]);
        if ($this->journal && $before) {
            $this->journal->log(
                SynthesisJournal::ACTION_SYNTHESIS_DELETE,
                'synthesis', $id, $before, null,
                sprintf('Suppression synthese #%d', $id),
                $this->actor(),
                false
            );
        }
        return new JsonModel(['deleted' => 1]);
    }

    /**
     * V3 - GET /admin/ai-librarian/synthesis/journal
     */
    public function journalAction()
    {
        if (!$this->journal) return new JsonModel(['rows' => [], 'notice' => 'journal non cable']);
        $entityType = $this->params()->fromQuery('entity_type') ?: null;
        $entityId = (int) $this->params()->fromQuery('entity_id', 0) ?: null;
        $rows = $this->journal->listRecent(150, $entityType, $entityId);
        return new JsonModel(['rows' => $rows]);
    }

    /**
     * V3 - POST /admin/ai-librarian/synthesis/rollback
     * body : { journal_id }
     */
    public function rollbackAction()
    {
        if (!$this->journal) return new JsonModel(['ok' => false, 'message' => 'journal non cable']);
        $jid = (int) $this->params()->fromPost('journal_id', 0);
        if (!$jid) return new JsonModel(['ok' => false, 'message' => 'journal_id manquant']);
        return new JsonModel($this->journal->rollback($jid, $this->actor()));
    }

    /**
     * GET /admin/ai-librarian/synthesis/phase
     */
    public function phaseAction()
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT * FROM ai_librarian_doctrinal_phase ORDER BY starts_at DESC"
        );
        return new JsonModel(['phases' => $rows]);
    }

    /**
     * POST /admin/ai-librarian/synthesis/update-phase
     * body : { id, content, phase_name?, is_active? }
     */
    public function updatePhaseAction()
    {
        $id = (int) $this->params()->fromPost('id', 0);
        $content = (string) $this->params()->fromPost('content', '');
        $phaseName = (string) $this->params()->fromPost('phase_name', '');
        $isActive = (int) $this->params()->fromPost('is_active', 0);

        if (!$id || $content === '') return new JsonModel(['error' => 'params invalides']);

        $before = $this->connection->fetchAssociative(
            "SELECT content, phase_name, is_active FROM ai_librarian_doctrinal_phase WHERE id = ?",
            [$id]
        );

        // Si on active cette phase, desactiver les autres
        if ($isActive === 1) {
            $this->connection->executeStatement(
                "UPDATE ai_librarian_doctrinal_phase SET is_active = 0 WHERE id != ?", [$id]
            );
        }

        $this->connection->executeStatement(
            "UPDATE ai_librarian_doctrinal_phase SET content = ?, phase_name = COALESCE(NULLIF(?, ''), phase_name), is_active = ?, updated_at = NOW() WHERE id = ?",
            [$content, $phaseName, $isActive, $id]
        );

        if ($this->journal) {
            $this->journal->log(
                SynthesisJournal::ACTION_PHASE_UPDATE,
                'doctrinal_phase', $id, $before ?: null,
                ['content' => $content, 'phase_name' => $phaseName, 'is_active' => $isActive],
                sprintf('Mise a jour phase doctrinale #%d', $id),
                $this->actor()
            );
        }

        return new JsonModel(['updated' => 1]);
    }

    /**
     * POST /admin/ai-librarian/synthesis/create-phase
     * body : { phase_name, starts_at, content, activate? }
     */
    public function createPhaseAction()
    {
        $phaseName = (string) $this->params()->fromPost('phase_name', '');
        $startsAt = $this->params()->fromPost('starts_at') ?: null;
        $content = (string) $this->params()->fromPost('content', '');
        $activate = (int) $this->params()->fromPost('activate', 0);

        if ($phaseName === '' || $content === '') return new JsonModel(['error' => 'params invalides']);

        if ($activate === 1) {
            $this->connection->executeStatement("UPDATE ai_librarian_doctrinal_phase SET is_active = 0");
        }

        $this->connection->executeStatement(
            "INSERT INTO ai_librarian_doctrinal_phase (phase_name, starts_at, is_active, content, created_at, updated_at)
             VALUES (?, ?, ?, ?, NOW(), NOW())",
            [$phaseName, $startsAt, $activate, $content]
        );
        return new JsonModel(['created' => (int) $this->connection->lastInsertId()]);
    }
}
