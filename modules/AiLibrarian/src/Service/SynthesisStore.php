<?php

namespace AiLibrarian\Service;

use Doctrine\DBAL\Connection;

/**
 * V2.0 - SynthesisStore : cache intelligent des syntheses doctrinales.
 *
 * Role : chaque question posee par un etudiant est hashee semantiquement
 * (intent + entites, pas les mots exacts), et le cache est interroge pour
 * voir si une synthese validee existe deja. Si oui : on la sert directement
 * (coût LLM = 0, latence ~50ms). Si non : on compte les tentatives, et au
 * dela du seuil (defaut 3), on declenche le pipeline complet + le college
 * d'agents critiques pour produire une synthese durable.
 *
 * Workflow (orchestre par AgenticAnswerService) :
 *
 *   1. hash = hashQuestion(intent, entites)
 *   2. $synth = findValidated($hash)  → si trouve, servir (incrementUsage)
 *   3. sinon : $attempts = incrementAttempt($hash, $question)
 *   4. si $attempts >= THRESHOLD (3) : pipeline complet + persist()
 *                                      + lancer le college en parallele
 *   5. sinon : pipeline complet SANS persist
 *
 * Invalidation :
 *   - markObsolete($synthesisId, $reason) : utilise par CorpusIndexer quand
 *     un item cite dans la synthese est modifie
 */
class SynthesisStore
{
    public const DEFAULT_THRESHOLD = 3;
    public const STATUS_DRAFT = 'draft';
    public const STATUS_PENDING = 'pending';
    public const STATUS_VALIDATED = 'validated';
    public const STATUS_OBSOLETE = 'obsolete';
    public const STATUS_REJECTED = 'rejected';

    private Connection $connection;
    private int $threshold;

    public function __construct(Connection $connection, int $threshold = self::DEFAULT_THRESHOLD)
    {
        $this->connection = $connection;
        $this->threshold = $threshold;
    }

    // ========================================================================
    // Hashing semantique
    // ========================================================================

    /**
     * Produit un hash stable a partir de l'analyse de la question.
     * Base sur l'intent + les entites triees, pas sur les mots exacts.
     *
     * Ainsi "qu'est-ce que la grace ?" et "parle-moi de la grace"
     * produisent le MÊME hash (intent=doctrinale, entities=[grace]).
     *
     * @param string $intent Intent extrait par analyzeQuery (doctrinale, prophetique, etc.)
     * @param array $entities Entites extraites (concepts, noms, dates)
     * @return array{hash:string, canonical:string}
     */
    public function hashQuestion(string $intent, array $entities): array
    {
        $intent = strtolower(trim($intent));
        // Normalise les entites : lower + accents retires + tri alpha
        $norm = array_map(fn($e) => $this->normalize((string) $e), $entities);
        $norm = array_values(array_unique(array_filter($norm)));
        sort($norm, SORT_STRING);

        $canonical = $intent . '::' . implode('|', $norm);
        return [
            'hash' => md5($canonical),
            'canonical' => $canonical,
        ];
    }

    private function normalize(string $s): string
    {
        $s = mb_strtolower(trim($s), 'UTF-8');
        $s = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) ?: $s;
        $s = preg_replace('/[^a-z0-9]+/', ' ', $s);
        return trim(preg_replace('/\s+/', ' ', $s));
    }

    // ========================================================================
    // Lookup
    // ========================================================================

    /**
     * Cherche une synthese 'validated' pour ce hash. Si trouvee, incremente
     * usage_count et met a jour last_served_at.
     *
     * @return array|null La synthese complete ou null
     */
    public function findValidated(string $hash): ?array
    {
        $row = $this->connection->fetchAssociative(
            "SELECT * FROM ai_librarian_synthesis
             WHERE question_hash = ?
               AND status = 'validated'
               AND invalidated_at IS NULL
             LIMIT 1",
            [$hash]
        );
        if (!$row) return null;

        // Incrementation en side-effect
        $this->connection->executeStatement(
            "UPDATE ai_librarian_synthesis
             SET usage_count = usage_count + 1, last_served_at = NOW()
             WHERE id = ?",
            [$row['id']]
        );

        return $this->decodeRow($row);
    }

    /**
     * Cherche N'IMPORTE QUELLE synthese pour ce hash (y compris draft/pending)
     * Utile pour le dashboard admin et pour la logique "si draft existe, on
     * sert pas mais on sait qu'une synthese est en cours".
     */
    public function findAny(string $hash): ?array
    {
        $row = $this->connection->fetchAssociative(
            "SELECT * FROM ai_librarian_synthesis WHERE question_hash = ? LIMIT 1",
            [$hash]
        );
        return $row ? $this->decodeRow($row) : null;
    }

    // ========================================================================
    // Attempts counter (sous-seuil)
    // ========================================================================

    /**
     * Incremente le compteur de tentatives pour ce hash. Si une entree existe,
     * on la met a jour (count++, last_seen_at = NOW()). Sinon on la cree.
     *
     * @return int Le nouveau count
     */
    public function incrementAttempt(string $hash, string $questionText): int
    {
        $existing = $this->connection->fetchAssociative(
            "SELECT id, count, question_text FROM ai_librarian_question_attempts WHERE question_hash = ?",
            [$hash]
        );
        if ($existing) {
            // V2.0.9 : accumuler toutes les formulations distinctes dans la colonne
            // question_text (sous forme de JSON). Permet a persist() de recuperer
            // la liste complete des variantes au moment du franchissement du seuil.
            $variants = json_decode($existing['question_text'] ?? '[]', true);
            if (!is_array($variants)) {
                $variants = $existing['question_text'] !== null && $existing['question_text'] !== ''
                    ? [$existing['question_text']]
                    : [];
            }
            if (!in_array($questionText, $variants, true)) {
                $variants[] = mb_substr($questionText, 0, 300);
            }
            $this->connection->executeStatement(
                "UPDATE ai_librarian_question_attempts
                 SET count = count + 1, last_seen_at = NOW(), question_text = ?
                 WHERE id = ?",
                [json_encode($variants, JSON_UNESCAPED_UNICODE), $existing['id']]
            );
            return (int) $existing['count'] + 1;
        }

        $this->connection->executeStatement(
            "INSERT INTO ai_librarian_question_attempts
                (question_hash, question_text, first_seen_at, last_seen_at, count)
             VALUES (?, ?, NOW(), NOW(), 1)",
            [$hash, json_encode([mb_substr($questionText, 0, 300)], JSON_UNESCAPED_UNICODE)]
        );
        return 1;
    }

    /**
     * V2.0.9 - Recupere toutes les variantes observees pour ce hash depuis
     * la table question_attempts. Utilise par le pipeline au moment du persist.
     *
     * @return string[]
     */
    public function getObservedVariants(string $hash): array
    {
        $row = $this->connection->fetchAssociative(
            "SELECT question_text FROM ai_librarian_question_attempts WHERE question_hash = ?",
            [$hash]
        );
        if (!$row || empty($row['question_text'])) return [];
        $decoded = json_decode($row['question_text'], true);
        if (is_array($decoded)) return array_values(array_filter($decoded));
        return [(string) $row['question_text']];
    }

    public function shouldTriggerSynthesis(int $attemptCount): bool
    {
        return $attemptCount >= $this->threshold;
    }

    // ========================================================================
    // Persist (apres pipeline + college)
    // ========================================================================

    /**
     * Persiste une nouvelle synthese produite par le pipeline + college.
     *
     * @param string $hash
     * @param string $canonical
     * @param array $questionVariants Toutes les formulations qui matchent ce hash
     * @param array $synthesisJson Les 4 blocs structures
     * @param array $sourcesItemIds Items du corpus utilises
     * @param array $sourcesAffirmationIds Affirmations validees utilisees
     * @param array $collegeVerdicts {composeur:verdict, critique:verdict, ...}
     * @param string $initialStatus draft / pending / validated selon vote collège
     * @return int ID de la nouvelle synthese
     */
    public function persist(
        string $hash,
        string $canonical,
        array $questionVariants,
        array $synthesisJson,
        array $sourcesItemIds,
        array $sourcesAffirmationIds,
        array $collegeVerdicts,
        string $initialStatus = self::STATUS_DRAFT
    ): int {
        // Si une entree existe deja (meme hash), on met a jour plutot que
        // dupliquer. Cela peut arriver si deux etudiants posent la question
        // en parallele et declenchent deux pipelines (course condition).
        $existing = $this->connection->fetchAssociative(
            "SELECT id, question_variants FROM ai_librarian_synthesis WHERE question_hash = ?",
            [$hash]
        );
        $markdown = $this->jsonToMarkdown($synthesisJson);
        $concerns = $this->extractConcerns($collegeVerdicts);

        if ($existing) {
            $existingVariants = json_decode($existing['question_variants'] ?? '[]', true) ?: [];
            $mergedVariants = array_values(array_unique(array_merge($existingVariants, $questionVariants)));
            $this->connection->executeStatement(
                "UPDATE ai_librarian_synthesis
                 SET question_variants = ?,
                     synthesis_json = ?,
                     synthesis_markdown = ?,
                     sources_item_ids = ?,
                     sources_affirmation_ids = ?,
                     college_verdicts = ?,
                     college_concerns = ?,
                     status = ?,
                     updated_at = NOW()
                 WHERE id = ?",
                [
                    json_encode($mergedVariants, JSON_UNESCAPED_UNICODE),
                    json_encode($synthesisJson, JSON_UNESCAPED_UNICODE),
                    $markdown,
                    json_encode($sourcesItemIds),
                    json_encode($sourcesAffirmationIds),
                    json_encode($collegeVerdicts, JSON_UNESCAPED_UNICODE),
                    json_encode($concerns, JSON_UNESCAPED_UNICODE),
                    $initialStatus,
                    $existing['id'],
                ]
            );
            return (int) $existing['id'];
        }

        $this->connection->executeStatement(
            "INSERT INTO ai_librarian_synthesis
                (question_hash, question_canonical, question_variants,
                 synthesis_json, synthesis_markdown,
                 sources_item_ids, sources_affirmation_ids,
                 college_verdicts, college_concerns,
                 status, attempt_count, usage_count,
                 created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, NOW(), NOW())",
            [
                $hash,
                $canonical,
                json_encode($questionVariants, JSON_UNESCAPED_UNICODE),
                json_encode($synthesisJson, JSON_UNESCAPED_UNICODE),
                $markdown,
                json_encode($sourcesItemIds),
                json_encode($sourcesAffirmationIds),
                json_encode($collegeVerdicts, JSON_UNESCAPED_UNICODE),
                json_encode($concerns, JSON_UNESCAPED_UNICODE),
                $initialStatus,
                $this->threshold,  // attempt_count = seuil (on vient de l'atteindre)
            ]
        );
        $id = (int) $this->connection->lastInsertId();

        // Marque les tentatives sous-seuil comme promues
        $this->connection->executeStatement(
            "UPDATE ai_librarian_question_attempts
             SET promoted_synthesis_id = ?
             WHERE question_hash = ?",
            [$id, $hash]
        );

        return $id;
    }

    /**
     * Marque une synthese comme obsolete (ex : un item cite a ete modifie).
     */
    public function markObsolete(int $synthesisId, string $reason): void
    {
        $this->connection->executeStatement(
            "UPDATE ai_librarian_synthesis
             SET status = ?, invalidated_at = NOW(), invalidation_reason = ?, updated_at = NOW()
             WHERE id = ?",
            [self::STATUS_OBSOLETE, mb_substr($reason, 0, 500), $synthesisId]
        );
    }

    /**
     * Trouve toutes les syntheses qui citent un item donne (pour invalidation
     * en cascade quand CorpusIndexer::indexItem() touche cet item).
     *
     * @return int[] IDs des syntheses impactees
     */
    public function findSynthesesCitingItem(int $itemId): array
    {
        // JSON_CONTAINS pour chercher $itemId dans sources_item_ids
        $rows = $this->connection->fetchAllAssociative(
            "SELECT id FROM ai_librarian_synthesis
             WHERE JSON_CONTAINS(sources_item_ids, ?)
               AND status IN ('validated','pending','draft')",
            [(string) $itemId]
        );
        return array_map(fn($r) => (int) $r['id'], $rows);
    }

    // ========================================================================
    // Dashboard admin : stats + listes
    // ========================================================================

    public function getStats(): array
    {
        $out = [
            'total' => (int) $this->connection->fetchOne("SELECT COUNT(*) FROM ai_librarian_synthesis"),
            'draft' => (int) $this->connection->fetchOne("SELECT COUNT(*) FROM ai_librarian_synthesis WHERE status='draft'"),
            'pending' => (int) $this->connection->fetchOne("SELECT COUNT(*) FROM ai_librarian_synthesis WHERE status='pending'"),
            'validated' => (int) $this->connection->fetchOne("SELECT COUNT(*) FROM ai_librarian_synthesis WHERE status='validated'"),
            'obsolete' => (int) $this->connection->fetchOne("SELECT COUNT(*) FROM ai_librarian_synthesis WHERE status='obsolete'"),
            'rejected' => (int) $this->connection->fetchOne("SELECT COUNT(*) FROM ai_librarian_synthesis WHERE status='rejected'"),
            'total_usage' => (int) $this->connection->fetchOne("SELECT COALESCE(SUM(usage_count),0) FROM ai_librarian_synthesis"),
            'pending_attempts' => (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM ai_librarian_question_attempts
                 WHERE promoted_synthesis_id IS NULL AND count < ?",
                [$this->threshold]
            ),
        ];
        return $out;
    }

    public function listRecent(int $limit = 50, ?string $status = null): array
    {
        $sql = "SELECT id, question_canonical, question_variants, status,
                       usage_count, attempt_count, created_at, updated_at
                FROM ai_librarian_synthesis";
        $params = [];
        if ($status) {
            $sql .= " WHERE status = ?";
            $params[] = $status;
        }
        $sql .= " ORDER BY updated_at DESC LIMIT " . (int) $limit;
        $rows = $this->connection->fetchAllAssociative($sql, $params);
        foreach ($rows as &$r) {
            $r['question_variants'] = json_decode($r['question_variants'] ?? '[]', true) ?: [];
        }
        return $rows;
    }

    // ========================================================================
    // Utilitaires
    // ========================================================================

    /**
     * Decode les champs JSON d'une ligne pour la rendre immediatement
     * utilisable par le controleur / le pipeline.
     */
    private function decodeRow(array $row): array
    {
        foreach (['question_variants', 'synthesis_json', 'sources_item_ids',
                  'sources_affirmation_ids', 'college_verdicts', 'college_concerns'] as $k) {
            if (isset($row[$k]) && is_string($row[$k])) {
                $row[$k] = json_decode($row[$k], true) ?: null;
            }
        }
        return $row;
    }

    /**
     * Convertit un synthesis_json en Markdown editable pour le dashboard.
     * Reversible : parseMarkdown() reconstruit le JSON.
     */
    private function jsonToMarkdown(array $json): string
    {
        $md = '';
        if (!empty($json['definition'])) {
            $md .= "# Définition\n\n" . $json['definition'] . "\n\n";
        }
        if (!empty($json['notions_cles'])) {
            $md .= "# Notions clés\n\n";
            foreach ($json['notions_cles'] as $n) {
                $md .= "- " . $n . "\n";
            }
            $md .= "\n";
        }
        if (!empty($json['ancrage_biblique'])) {
            $md .= "# Ancrage biblique\n\n";
            foreach ($json['ancrage_biblique'] as $v) {
                if (is_array($v)) {
                    $md .= "- **" . ($v['reference'] ?? '') . "** — " . ($v['citation'] ?? '') . "\n";
                } else {
                    $md .= "- " . $v . "\n";
                }
            }
            $md .= "\n";
        }
        if (!empty($json['methodologie'])) {
            $md .= "# Méthodologie appliquée\n\n";
            foreach ($json['methodologie'] as $m) {
                $md .= "- " . $m . "\n";
            }
            $md .= "\n";
        }
        return $md;
    }

    private function extractConcerns(array $collegeVerdicts): array
    {
        $concerns = [];
        foreach ($collegeVerdicts as $agent => $verdict) {
            if (is_array($verdict) && !empty($verdict['concerns'])) {
                foreach ($verdict['concerns'] as $c) {
                    $concerns[] = ['agent' => $agent, 'concern' => $c];
                }
            }
        }
        return $concerns;
    }
}
