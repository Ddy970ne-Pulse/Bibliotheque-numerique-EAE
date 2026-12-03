<?php

namespace AiLibrarian\Service;

use Doctrine\DBAL\Connection;

/**
 * V3 - Journal doctrinal avec rollback.
 *
 * Chaque action sensible (persist synthese, updateStatus, markObsolete,
 * invalidation cascade, phase doctrinale update/create, delete) est tracee
 * dans ai_librarian_journal avec son before_state et un rollback_payload JSON.
 *
 * Rollback :
 *   $journal->rollback($entryId, $actor)
 *     - lit l'entree
 *     - rejoue le before_state sur l'entite concernee
 *     - marque l'entree comme rolled_back
 *
 * Non journalise : lectures, calculs d'embedding, extraction. On trace
 * uniquement ce qui modifie l'etat visible par l'utilisateur ou le pipeline.
 */
class SynthesisJournal
{
    public const ACTION_SYNTHESIS_PERSIST = 'synthesis.persist';
    public const ACTION_SYNTHESIS_STATUS = 'synthesis.status';
    public const ACTION_SYNTHESIS_OBSOLETE = 'synthesis.obsolete';
    public const ACTION_SYNTHESIS_DELETE = 'synthesis.delete';
    public const ACTION_SYNTHESIS_CASCADE = 'synthesis.cascade_invalidate';
    public const ACTION_PHASE_UPDATE = 'phase.update';
    public const ACTION_PHASE_CREATE = 'phase.create';
    public const ACTION_PHASE_ACTIVATE = 'phase.activate';

    private Connection $connection;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    /**
     * Trace une action, retourne l'ID de l'entree journal.
     *
     * @param string $action    constante ACTION_*
     * @param string $entityType ex. 'synthesis', 'doctrinal_phase'
     * @param int|null $entityId
     * @param array|null $before etat avant (pour rollback)
     * @param array|null $after  etat apres
     * @param string $summary    phrase courte (max 500 car)
     * @param string $actor      'diego', 'system', 'pipeline', 'college'...
     * @param bool $rollbackAvailable
     */
    public function log(
        string $action,
        string $entityType,
        ?int $entityId,
        ?array $before,
        ?array $after,
        string $summary,
        string $actor = 'system',
        bool $rollbackAvailable = true
    ): int {
        try {
            $this->connection->executeStatement(
                "INSERT INTO ai_librarian_journal
                    (created_at, actor, action, entity_type, entity_id,
                     summary, before_state, after_state, rollback_payload, rollback_available)
                 VALUES (NOW(), ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [
                    $actor,
                    $action,
                    $entityType,
                    $entityId,
                    mb_substr($summary, 0, 500),
                    $before === null ? null : json_encode($before, JSON_UNESCAPED_UNICODE),
                    $after === null ? null : json_encode($after, JSON_UNESCAPED_UNICODE),
                    $before === null ? null : json_encode($before, JSON_UNESCAPED_UNICODE),
                    $rollbackAvailable && $before !== null ? 1 : 0,
                ]
            );
            return (int) $this->connection->lastInsertId();
        } catch (\Throwable $e) {
            // Table absente : non bloquant.
            error_log('[SynthesisJournal] log skipped : ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Rejoue le before_state d'une entree journal sur l'entite concernee.
     * Retourne [ok=>bool, message=>string].
     */
    public function rollback(int $journalId, string $actor): array
    {
        $entry = $this->connection->fetchAssociative(
            "SELECT * FROM ai_librarian_journal WHERE id = ?",
            [$journalId]
        );
        if (!$entry) return ['ok' => false, 'message' => 'entree journal introuvable'];
        if (!$entry['rollback_available']) return ['ok' => false, 'message' => 'rollback non disponible pour cette action'];
        if ($entry['rolled_back_at']) return ['ok' => false, 'message' => 'deja annulee le ' . $entry['rolled_back_at']];

        $payload = json_decode($entry['rollback_payload'] ?? 'null', true);
        if (!$payload) return ['ok' => false, 'message' => 'rollback_payload invalide'];

        try {
            switch ($entry['action']) {
                case self::ACTION_SYNTHESIS_STATUS:
                case self::ACTION_SYNTHESIS_OBSOLETE:
                    $this->rollbackSynthesisStatus((int) $entry['entity_id'], $payload);
                    break;
                case self::ACTION_SYNTHESIS_PERSIST:
                    $this->rollbackSynthesisPersist((int) $entry['entity_id'], $payload);
                    break;
                case self::ACTION_PHASE_UPDATE:
                case self::ACTION_PHASE_ACTIVATE:
                    $this->rollbackPhaseState((int) $entry['entity_id'], $payload);
                    break;
                case self::ACTION_SYNTHESIS_CASCADE:
                    $this->rollbackCascade($payload);
                    break;
                default:
                    return ['ok' => false, 'message' => "rollback non implemente pour action " . $entry['action']];
            }

            $this->connection->executeStatement(
                "UPDATE ai_librarian_journal
                 SET rolled_back_at = NOW(), rolled_back_by = ?, rollback_available = 0
                 WHERE id = ?",
                [$actor, $journalId]
            );

            // Trace le rollback lui-meme (sans rollback possible du rollback)
            $this->log(
                'rollback.' . $entry['action'],
                $entry['entity_type'],
                (int) $entry['entity_id'],
                null,
                $payload,
                sprintf('Rollback journal #%d par %s', $journalId, $actor),
                $actor,
                false
            );

            return ['ok' => true, 'message' => 'rollback effectue'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => 'rollback echec : ' . $e->getMessage()];
        }
    }

    private function rollbackSynthesisStatus(int $id, array $before): void
    {
        $this->connection->executeStatement(
            "UPDATE ai_librarian_synthesis
             SET status = ?, invalidated_at = ?, invalidation_reason = ?, updated_at = NOW()
             WHERE id = ?",
            [
                $before['status'] ?? 'draft',
                $before['invalidated_at'] ?? null,
                $before['invalidation_reason'] ?? null,
                $id,
            ]
        );
    }

    private function rollbackSynthesisPersist(int $id, array $before): void
    {
        // before == null signifie "il n'existait pas" → suppression
        if (empty($before) || !isset($before['id'])) {
            $this->connection->executeStatement("DELETE FROM ai_librarian_synthesis WHERE id = ?", [$id]);
            return;
        }
        // Sinon on repose l'etat precedent
        $this->connection->executeStatement(
            "UPDATE ai_librarian_synthesis
             SET synthesis_json = ?, synthesis_markdown = ?, status = ?,
                 sources_item_ids = ?, sources_affirmation_ids = ?,
                 college_verdicts = ?, college_concerns = ?, updated_at = NOW()
             WHERE id = ?",
            [
                is_array($before['synthesis_json'] ?? null) ? json_encode($before['synthesis_json'], JSON_UNESCAPED_UNICODE) : ($before['synthesis_json'] ?? null),
                $before['synthesis_markdown'] ?? null,
                $before['status'] ?? 'draft',
                is_array($before['sources_item_ids'] ?? null) ? json_encode($before['sources_item_ids']) : ($before['sources_item_ids'] ?? '[]'),
                is_array($before['sources_affirmation_ids'] ?? null) ? json_encode($before['sources_affirmation_ids']) : ($before['sources_affirmation_ids'] ?? '[]'),
                is_array($before['college_verdicts'] ?? null) ? json_encode($before['college_verdicts'], JSON_UNESCAPED_UNICODE) : ($before['college_verdicts'] ?? null),
                is_array($before['college_concerns'] ?? null) ? json_encode($before['college_concerns'], JSON_UNESCAPED_UNICODE) : ($before['college_concerns'] ?? null),
                $id,
            ]
        );
    }

    private function rollbackPhaseState(int $id, array $before): void
    {
        $this->connection->executeStatement(
            "UPDATE ai_librarian_doctrinal_phase
             SET content = ?, phase_name = ?, is_active = ?, updated_at = NOW()
             WHERE id = ?",
            [
                $before['content'] ?? '',
                $before['phase_name'] ?? '',
                (int) ($before['is_active'] ?? 0),
                $id,
            ]
        );
    }

    private function rollbackCascade(array $before): void
    {
        // before = ['ids' => [id1,id2,...], 'statuses' => [id1=>'validated',...]]
        $ids = $before['ids'] ?? [];
        $statuses = $before['statuses'] ?? [];
        foreach ($ids as $id) {
            $prev = $statuses[$id] ?? 'validated';
            $this->connection->executeStatement(
                "UPDATE ai_librarian_synthesis
                 SET status = ?, invalidated_at = NULL, invalidation_reason = NULL, updated_at = NOW()
                 WHERE id = ?",
                [$prev, $id]
            );
        }
    }

    /**
     * Liste recente pour le dashboard.
     */
    public function listRecent(int $limit = 100, ?string $entityType = null, ?int $entityId = null): array
    {
        $sql = "SELECT id, created_at, actor, action, entity_type, entity_id, summary,
                       rollback_available, rolled_back_at, rolled_back_by
                FROM ai_librarian_journal";
        $where = [];
        $params = [];
        if ($entityType) { $where[] = "entity_type = ?"; $params[] = $entityType; }
        if ($entityId)   { $where[] = "entity_id = ?";   $params[] = $entityId; }
        if ($where) $sql .= " WHERE " . implode(" AND ", $where);
        $sql .= " ORDER BY id DESC LIMIT " . (int) $limit;
        return $this->connection->fetchAllAssociative($sql, $params);
    }

    public function get(int $id): ?array
    {
        $row = $this->connection->fetchAssociative(
            "SELECT * FROM ai_librarian_journal WHERE id = ?", [$id]
        );
        if (!$row) return null;
        foreach (['before_state', 'after_state', 'rollback_payload'] as $k) {
            if (!empty($row[$k])) $row[$k] = json_decode($row[$k], true);
        }
        return $row;
    }
}
