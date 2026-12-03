<?php

namespace AiLibrarian\Controller\Admin;

use Doctrine\DBAL\Connection;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\JsonModel;
use Laminas\View\Model\ViewModel;

/**
 * Dashboard V1.5 du Living Doctrine Agent.
 *
 * Route : /admin/ai-librarian/knowledge
 *
 * Fournit :
 *  - Vue tabulaire (3 onglets : concepts, affirmations, relations)
 *  - Filtres par statut, categorie, recherche full-text
 *  - Actions : valider / rejeter / editer / supprimer, unitaire ou en masse
 *  - Encart special "Corrections en attente" pour lier manuellement les
 *    corrections orphelines (pas de corrects_id).
 *
 * Toutes les actions POST retournent du JSON (Ajax).
 */
class KnowledgeController extends AbstractActionController
{
    private Connection $connection;

    private const ENTITIES = ['concept', 'knowledge', 'relation'];
    private const STATUSES = ['draft', 'pending', 'validated', 'rejected'];

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    /** Dashboard principal (vue HTML). */
    public function indexAction()
    {
        $stats = $this->computeStats();
        $categories = $this->connection->fetchAllAssociative(
            "SELECT category, COUNT(*) AS nb
             FROM ai_librarian_knowledge
             GROUP BY category ORDER BY nb DESC"
        );

        $orphanCorrections = (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM ai_librarian_knowledge
             WHERE category = 'correction' AND corrects_id IS NULL"
        );

        return new ViewModel([
            'stats' => $stats,
            'categories' => $categories,
            'orphanCorrections' => $orphanCorrections,
        ]);
    }

    /**
     * GET /admin/ai-librarian/knowledge/list?entity=X&status=Y&category=Z&q=...&page=N
     *
     * Retourne un JSON paginé pour l'onglet actif.
     */
    public function listAction()
    {
        $entity = $this->paramEntity();
        $status = $this->params()->fromQuery('status', '');
        $category = $this->params()->fromQuery('category', '');
        $query = trim((string) $this->params()->fromQuery('q', ''));
        $page = max(1, (int) $this->params()->fromQuery('page', 1));
        $perPage = 50;
        $offset = ($page - 1) * $perPage;

        $table = "ai_librarian_{$entity}";
        $where = ['1=1'];
        $params = [];
        if ($status && in_array($status, self::STATUSES, true)) {
            $where[] = 'status = ?';
            $params[] = $status;
        }
        if ($category && $entity === 'knowledge') {
            $where[] = 'category = ?';
            $params[] = $category;
        }
        if ($query !== '') {
            $q = "%{$query}%";
            if ($entity === 'concept') {
                $where[] = '(name LIKE ? OR description LIKE ?)';
                $params[] = $q; $params[] = $q;
            } elseif ($entity === 'knowledge') {
                $where[] = 'statement LIKE ?';
                $params[] = $q;
            } else {
                $where[] = '(predicate LIKE ? OR object_literal LIKE ?)';
                $params[] = $q; $params[] = $q;
            }
        }

        $whereSql = implode(' AND ', $where);
        $total = (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM {$table} WHERE {$whereSql}", $params
        );

        $orderBy = match ($entity) {
            'knowledge' => 'convergence_count DESC, updated_at DESC',
            'concept'   => 'mention_count DESC, updated_at DESC',
            default     => 'updated_at DESC',
        };

        $rows = $this->connection->fetchAllAssociative(
            "SELECT * FROM {$table}
             WHERE {$whereSql}
             ORDER BY {$orderBy}
             LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        // Post-traitement : decode JSON
        foreach ($rows as &$r) {
            foreach (['aliases', 'sources', 'concepts'] as $jsonField) {
                if (isset($r[$jsonField]) && is_string($r[$jsonField])) {
                    $r[$jsonField] = json_decode($r[$jsonField], true) ?: [];
                }
            }
        }

        return new JsonModel([
            'entity' => $entity,
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
            'rows' => $rows,
        ]);
    }

    /**
     * POST /admin/ai-librarian/knowledge/update-status
     * Body : { entity, ids: [], status }
     */
    public function updateStatusAction()
    {
        $entity = $this->paramEntity();
        $ids = $this->paramIds();
        $status = $this->params()->fromPost('status', '');
        if (!in_array($status, self::STATUSES, true)) {
            return new JsonModel(['error' => 'Statut invalide']);
        }
        if (empty($ids)) return new JsonModel(['error' => 'Aucun ID']);

        $table = "ai_librarian_{$entity}";
        $in = implode(',', array_fill(0, count($ids), '?'));
        $n = $this->connection->executeStatement(
            "UPDATE {$table} SET status = ?, updated_at = NOW() WHERE id IN ({$in})",
            array_merge([$status], $ids)
        );
        return new JsonModel(['updated' => $n, 'status' => $status]);
    }

    /**
     * POST /admin/ai-librarian/knowledge/delete
     * Body : { entity, ids: [] }
     */
    public function deleteAction()
    {
        $entity = $this->paramEntity();
        $ids = $this->paramIds();
        if (empty($ids)) return new JsonModel(['error' => 'Aucun ID']);
        $table = "ai_librarian_{$entity}";
        $in = implode(',', array_fill(0, count($ids), '?'));
        $n = $this->connection->executeStatement(
            "DELETE FROM {$table} WHERE id IN ({$in})", $ids
        );
        return new JsonModel(['deleted' => $n]);
    }

    /**
     * POST /admin/ai-librarian/knowledge/edit
     * Body : { entity, id, field, value }
     *
     * Champs autorises :
     *  - concept    : name, type, description
     *  - knowledge  : statement, category
     *  - relation   : predicate, object_literal
     */
    public function editAction()
    {
        $entity = $this->paramEntity();
        $id = (int) $this->params()->fromPost('id', 0);
        $field = (string) $this->params()->fromPost('field', '');
        $value = $this->params()->fromPost('value', '');
        if (!$id || !$field) return new JsonModel(['error' => 'Parametres manquants']);

        $allowed = match ($entity) {
            'concept'   => ['name', 'type', 'description'],
            'knowledge' => ['statement', 'category'],
            'relation'  => ['predicate', 'object_literal'],
        };
        if (!in_array($field, $allowed, true)) {
            return new JsonModel(['error' => "Champ '{$field}' non modifiable pour '{$entity}'"]);
        }

        $table = "ai_librarian_{$entity}";
        $this->connection->executeStatement(
            "UPDATE {$table} SET {$field} = ?, updated_at = NOW() WHERE id = ?",
            [$value, $id]
        );
        return new JsonModel(['updated' => 1, 'field' => $field]);
    }

    /**
     * GET /admin/ai-librarian/knowledge/orphan-corrections
     * Retourne les corrections sans corrects_id (chaînage manuel a faire).
     */
    public function orphanCorrectionsAction()
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT id, statement, sources, status, created_at
             FROM ai_librarian_knowledge
             WHERE category = 'correction' AND corrects_id IS NULL
             ORDER BY created_at DESC"
        );
        foreach ($rows as &$r) {
            $r['sources'] = json_decode($r['sources'] ?? '[]', true) ?: [];
        }
        return new JsonModel(['rows' => $rows]);
    }

    /**
     * GET /admin/ai-librarian/knowledge/similar?id=X
     *
     * Retourne les affirmations proches d'une affirmation donnee (par
     * partage de mots-cles significatifs), pour montrer la convergence
     * doctrinale sans forcer le chainage manuel.
     */
    public function similarAction()
    {
        $id = (int) $this->params()->fromQuery('id', 0);
        if (!$id) return new JsonModel(['rows' => []]);

        $target = $this->connection->fetchAssociative(
            "SELECT statement FROM ai_librarian_knowledge WHERE id = ?", [$id]
        );
        if (!$target) return new JsonModel(['rows' => []]);

        $tokens = preg_split('/\s+/', mb_strtolower($target['statement']));
        $tokens = array_values(array_filter($tokens, fn($t) => mb_strlen($t) >= 5));
        $tokens = array_slice(array_unique($tokens), 0, 6);
        if (empty($tokens)) return new JsonModel(['rows' => []]);

        $conds = []; $params = [];
        foreach ($tokens as $t) {
            $conds[] = 'statement LIKE ?';
            $params[] = "%{$t}%";
        }
        $params[] = $id;

        $rows = $this->connection->fetchAllAssociative(
            "SELECT id, statement, category, status, convergence_count, is_current
             FROM ai_librarian_knowledge
             WHERE (" . implode(' OR ', $conds) . ")
               AND id != ?
             ORDER BY convergence_count DESC, updated_at DESC
             LIMIT 10", $params
        );
        return new JsonModel(['rows' => $rows, 'target' => $target['statement']]);
    }

    /**
     * GET /admin/ai-librarian/knowledge/find-candidates?q=...
     *
     * Cherche des affirmations candidates pour poser un corrects_id manuellement.
     * Recherche par LIKE + par concepts communs.
     */
    public function findCandidatesAction()
    {
        $query = trim((string) $this->params()->fromQuery('q', ''));
        if (mb_strlen($query) < 3) return new JsonModel(['rows' => []]);

        // Mots-cles significatifs
        $tokens = preg_split('/\s+/', mb_strtolower($query));
        $tokens = array_values(array_filter($tokens, fn($t) => mb_strlen($t) >= 4));
        $tokens = array_slice($tokens, 0, 5);

        if (empty($tokens)) return new JsonModel(['rows' => []]);

        $conds = []; $params = [];
        foreach ($tokens as $t) {
            $conds[] = 'statement LIKE ?';
            $params[] = "%{$t}%";
        }

        $rows = $this->connection->fetchAllAssociative(
            "SELECT id, statement, category, is_current, convergence_count
             FROM ai_librarian_knowledge
             WHERE category != 'correction'
               AND (" . implode(' OR ', $conds) . ")
             ORDER BY convergence_count DESC
             LIMIT 15", $params
        );

        return new JsonModel(['rows' => $rows]);
    }

    /**
     * POST /admin/ai-librarian/knowledge/link-correction
     * Body : { correction_id, old_id }
     */
    public function linkCorrectionAction()
    {
        $correctionId = (int) $this->params()->fromPost('correction_id', 0);
        $oldId = (int) $this->params()->fromPost('old_id', 0);
        if (!$correctionId || !$oldId) return new JsonModel(['error' => 'IDs manquants']);

        $this->connection->beginTransaction();
        try {
            $this->connection->executeStatement(
                "UPDATE ai_librarian_knowledge SET corrects_id = ?, updated_at = NOW() WHERE id = ?",
                [$oldId, $correctionId]
            );
            $this->connection->executeStatement(
                "UPDATE ai_librarian_knowledge
                 SET superseded_by_id = ?, is_current = 0, updated_at = NOW()
                 WHERE id = ?",
                [$correctionId, $oldId]
            );
            $this->connection->commit();
        } catch (\Throwable $e) {
            $this->connection->rollBack();
            return new JsonModel(['error' => $e->getMessage()]);
        }
        return new JsonModel(['linked' => true, 'correction_id' => $correctionId, 'old_id' => $oldId]);
    }

    // ========================================================================
    // Helpers
    // ========================================================================

    private function paramEntity(): string
    {
        $entity = $this->params()->fromQuery('entity')
            ?: $this->params()->fromPost('entity');
        $entity = strtolower((string) $entity);
        if (!in_array($entity, self::ENTITIES, true)) {
            throw new \InvalidArgumentException("Entite '{$entity}' inconnue");
        }
        return $entity;
    }

    private function paramIds(): array
    {
        $ids = $this->params()->fromPost('ids', []);
        if (is_string($ids)) $ids = explode(',', $ids);
        return array_values(array_filter(array_map('intval', (array) $ids)));
    }

    private function computeStats(): array
    {
        $out = [];
        foreach (self::ENTITIES as $e) {
            $table = "ai_librarian_{$e}";
            $out[$e] = [
                'total' => (int) $this->connection->fetchOne("SELECT COUNT(*) FROM {$table}"),
                'draft' => (int) $this->connection->fetchOne("SELECT COUNT(*) FROM {$table} WHERE status='draft'"),
                'pending' => (int) $this->connection->fetchOne("SELECT COUNT(*) FROM {$table} WHERE status='pending'"),
                'validated' => (int) $this->connection->fetchOne("SELECT COUNT(*) FROM {$table} WHERE status='validated'"),
                'rejected' => (int) $this->connection->fetchOne("SELECT COUNT(*) FROM {$table} WHERE status='rejected'"),
            ];
        }
        $out['items_analyzed'] = (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM ai_librarian_extraction_log"
        );
        return $out;
    }
}
