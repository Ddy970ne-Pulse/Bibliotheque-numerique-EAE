<?php

namespace AiLibrarian\Service;

use Doctrine\DBAL\Connection;

/**
 * KnowledgeStore — brique de persistance V1.3 du Living Doctrine Agent.
 *
 * Prend la sortie de KnowledgeExtractor et la persiste avec dedup intelligent :
 *
 *   - Concepts : dedup par (normalized name, type). Un concept apparu 20x
 *     dans le corpus reste un seul enregistrement, mais son mention_count
 *     s'incremente et ses aliases se fusionnent.
 *
 *   - Affirmations : dedup par hash(normalized statement). La convergence
 *     s'incremente quand la meme affirmation est extraite d'un item
 *     different. Les sources sont agregees.
 *
 *   - Relations : dedup par (subject_id, predicate, object). Meme logique.
 *
 *   - Corrections : creees comme des affirmations, avec le lien corrects_id
 *     vers l'affirmation qu'elles corrigent (si trouvee par matching de
 *     l'old_statement).
 *
 * Tout est cree en status="draft". La validation (auto par V2 ou manuelle
 * par Diego via V1.5) fait passer en "pending" puis "validated".
 */
class KnowledgeStore
{
    private Connection $connection;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    /**
     * Persiste une extraction complete. Retourne les compteurs.
     *
     * @param array $extraction Sortie de KnowledgeExtractor::extract()
     * @return array{
     *   concepts_created:int, concepts_updated:int,
     *   knowledge_created:int, knowledge_reinforced:int,
     *   relations_created:int, relations_updated:int,
     *   corrections:int
     * }
     */
    public function persist(array $extraction): array
    {
        $itemId = (int) ($extraction['meta']['item_id'] ?? 0);
        if ($itemId === 0) {
            throw new \InvalidArgumentException('meta.item_id manquant');
        }

        $stats = [
            'concepts_created' => 0, 'concepts_updated' => 0,
            'knowledge_created' => 0, 'knowledge_reinforced' => 0,
            'relations_created' => 0, 'relations_updated' => 0,
            'corrections' => 0,
        ];

        $this->connection->beginTransaction();
        try {
            // === Concepts ===
            $conceptIdByName = [];
            foreach ($extraction['concepts'] ?? [] as $c) {
                $result = $this->upsertConcept(
                    $c['name'] ?? '',
                    $c['type'] ?? 'concept',
                    $c['aliases'] ?? [],
                    $c['description'] ?? null,
                    $itemId
                );
                if ($result['id']) {
                    $conceptIdByName[$this->normalizeName($c['name'])] = $result['id'];
                    if ($result['created']) $stats['concepts_created']++;
                    else $stats['concepts_updated']++;
                }
            }

            // === Affirmations ===
            $knowledgeIdByStatement = [];
            foreach ($extraction['affirmations'] ?? [] as $a) {
                $statement = $a['statement'] ?? '';
                if ($statement === '') continue;
                $result = $this->upsertKnowledge(
                    $statement,
                    $a['category'] ?? 'doctrinal',
                    $a['concepts'] ?? [],
                    $a['sources'] ?? [],
                    $itemId,
                    $conceptIdByName
                );
                if ($result['id']) {
                    $knowledgeIdByStatement[$this->normalizeName($statement)] = $result['id'];
                    if ($result['created']) $stats['knowledge_created']++;
                    else $stats['knowledge_reinforced']++;
                }
            }

            // === Relations ===
            foreach ($extraction['relations'] ?? [] as $r) {
                $result = $this->upsertRelation(
                    $r['subject'] ?? '',
                    $r['predicate'] ?? '',
                    $r['object'] ?? '',
                    $itemId,
                    $conceptIdByName
                );
                if ($result['id']) {
                    if ($result['created']) $stats['relations_created']++;
                    else $stats['relations_updated']++;
                }
            }

            // === Corrections === (creees comme affirmations avec lien corrects_id)
            foreach ($extraction['corrects'] ?? [] as $c) {
                $newStatement = $c['new_statement'] ?? '';
                if ($newStatement === '') continue;
                $oldHash = $this->hashStatement($c['old_statement'] ?? '');
                $oldId = null;
                if ($oldHash) {
                    $oldId = $this->connection->fetchOne(
                        'SELECT id FROM ai_librarian_knowledge WHERE statement_hash = ?',
                        [$oldHash]
                    );
                    if ($oldId === false) $oldId = null;
                }

                // Cree la nouvelle affirmation avec category=correction
                $newRes = $this->upsertKnowledge(
                    $newStatement,
                    'correction',
                    [],
                    [['item_id' => $itemId, 'note' => $c['reason'] ?? '']],
                    $itemId,
                    $conceptIdByName
                );
                if ($newRes['id']) {
                    if ($oldId) {
                        $this->connection->executeStatement(
                            'UPDATE ai_librarian_knowledge SET corrects_id = ? WHERE id = ?',
                            [$oldId, $newRes['id']]
                        );
                        $this->connection->executeStatement(
                            'UPDATE ai_librarian_knowledge SET superseded_by_id = ?, is_current = 0 WHERE id = ?',
                            [$newRes['id'], $oldId]
                        );
                    }
                    $stats['corrections']++;
                }
            }

            // === Log de l'extraction ===
            $this->connection->executeStatement(
                'INSERT INTO ai_librarian_extraction_log
                    (item_id, extracted_at, model_used, concepts_count, knowledge_count, relations_count)
                 VALUES (?, NOW(), ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    extracted_at = VALUES(extracted_at),
                    model_used = VALUES(model_used),
                    concepts_count = VALUES(concepts_count),
                    knowledge_count = VALUES(knowledge_count),
                    relations_count = VALUES(relations_count),
                    errors = NULL',
                [
                    $itemId,
                    $extraction['meta']['model'] ?? '',
                    $stats['concepts_created'] + $stats['concepts_updated'],
                    $stats['knowledge_created'] + $stats['knowledge_reinforced'],
                    $stats['relations_created'] + $stats['relations_updated'],
                ]
            );

            $this->connection->commit();
        } catch (\Throwable $e) {
            $this->connection->rollBack();
            throw $e;
        }

        return $stats;
    }

    // ========================================================================
    // Upsert helpers
    // ========================================================================

    /**
     * Insere ou met a jour un concept. Retourne ['id' => int, 'created' => bool].
     */
    private function upsertConcept(
        string $name, string $type, array $aliases,
        ?string $description, int $sourceItemId
    ): array {
        $name = trim($name);
        if ($name === '') return ['id' => null, 'created' => false];
        $normalized = $this->normalizeName($name);

        $existing = $this->connection->fetchAssociative(
            'SELECT id, aliases, mention_count FROM ai_librarian_concept
             WHERE normalized = ? AND type = ?',
            [$normalized, $type]
        );

        if ($existing) {
            // Fusionne les aliases (union sans doublons)
            $current = json_decode($existing['aliases'] ?? '[]', true) ?: [];
            $merged = array_values(array_unique(array_merge($current, $aliases)));
            $this->connection->executeStatement(
                'UPDATE ai_librarian_concept
                 SET aliases = ?, mention_count = mention_count + 1, updated_at = NOW()
                 WHERE id = ?',
                [json_encode($merged, JSON_UNESCAPED_UNICODE), $existing['id']]
            );
            return ['id' => (int) $existing['id'], 'created' => false];
        }

        $this->connection->executeStatement(
            'INSERT INTO ai_librarian_concept
                (name, normalized, type, aliases, description,
                 first_source_item_id, mention_count, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, 1, "draft", NOW(), NOW())',
            [
                $name, $normalized, $type,
                json_encode($aliases, JSON_UNESCAPED_UNICODE),
                $description, $sourceItemId,
            ]
        );
        return ['id' => (int) $this->connection->lastInsertId(), 'created' => true];
    }

    /**
     * Insere ou renforce une affirmation. Convergence auto-incrementee sur
     * les affirmations existantes venant d'un item different.
     */
    private function upsertKnowledge(
        string $statement, string $category, array $conceptNames,
        array $sources, int $sourceItemId, array $conceptIdByName
    ): array {
        $statement = trim($statement);
        if ($statement === '') return ['id' => null, 'created' => false];
        $hash = $this->hashStatement($statement);

        $existing = $this->connection->fetchAssociative(
            'SELECT id, sources, convergence_count, concepts FROM ai_librarian_knowledge
             WHERE statement_hash = ?',
            [$hash]
        );

        // Enrichit les sources avec le sourceItemId si manquant
        if (empty($sources)) {
            $sources = [['item_id' => $sourceItemId]];
        }

        // Dedup par item_id : plusieurs chunks du meme item = 1 seule entree source.
        // On conserve la premiere occurrence (avec chunk_id + extract si dispo) et on
        // ignore les doublons. Fix bug ou attributeSources() creait 3 lignes pour
        // 3 chunks du meme item.
        $sources = $this->dedupSourcesByItem($sources);

        // Resolve les concepts nommes en IDs
        $conceptIds = [];
        foreach ($conceptNames as $n) {
            $key = $this->normalizeName($n);
            if (isset($conceptIdByName[$key])) $conceptIds[] = $conceptIdByName[$key];
        }
        $conceptIds = array_values(array_unique($conceptIds));

        if ($existing) {
            // Merge sources (union par item_id)
            $currentSources = json_decode($existing['sources'] ?? '[]', true) ?: [];
            $seenItemIds = array_map(fn($s) => (int) ($s['item_id'] ?? 0), $currentSources);
            $newSourceAdded = false;
            foreach ($sources as $src) {
                $itemId = (int) ($src['item_id'] ?? 0);
                if ($itemId && !in_array($itemId, $seenItemIds, true)) {
                    $currentSources[] = $src;
                    $seenItemIds[] = $itemId;
                    $newSourceAdded = true;
                }
            }
            $convergence = $existing['convergence_count'];
            if ($newSourceAdded) $convergence++;

            // Merge concepts
            $currentConcepts = json_decode($existing['concepts'] ?? '[]', true) ?: [];
            $mergedConcepts = array_values(array_unique(array_merge($currentConcepts, $conceptIds)));

            $this->connection->executeStatement(
                'UPDATE ai_librarian_knowledge
                 SET sources = ?, convergence_count = ?, concepts = ?, updated_at = NOW()
                 WHERE id = ?',
                [
                    json_encode($currentSources, JSON_UNESCAPED_UNICODE),
                    $convergence,
                    json_encode($mergedConcepts, JSON_UNESCAPED_UNICODE),
                    $existing['id'],
                ]
            );
            return ['id' => (int) $existing['id'], 'created' => false];
        }

        $this->connection->executeStatement(
            'INSERT INTO ai_librarian_knowledge
                (statement, statement_hash, category, concepts, sources,
                 convergence_count, is_current, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, 1, 1, "draft", NOW(), NOW())',
            [
                $statement, $hash, $category,
                json_encode($conceptIds, JSON_UNESCAPED_UNICODE),
                json_encode($sources, JSON_UNESCAPED_UNICODE),
            ]
        );
        return ['id' => (int) $this->connection->lastInsertId(), 'created' => true];
    }

    /**
     * Insere ou reinforce une relation (subject-predicate-object).
     */
    private function upsertRelation(
        string $subject, string $predicate, string $object,
        int $sourceItemId, array $conceptIdByName
    ): array {
        if ($subject === '' || $predicate === '') return ['id' => null, 'created' => false];

        $subjKey = $this->normalizeName($subject);
        $objKey = $this->normalizeName($object);
        $subjectId = $conceptIdByName[$subjKey] ?? null;
        $objectId = $conceptIdByName[$objKey] ?? null;

        // Si le subject n'est pas un concept enregistre, on cree un concept "flottant"
        if ($subjectId === null) {
            $r = $this->upsertConcept($subject, 'concept', [], null, $sourceItemId);
            $subjectId = $r['id'];
            if ($subjectId) $conceptIdByName[$subjKey] = $subjectId;
        }
        if ($subjectId === null) return ['id' => null, 'created' => false];

        // Cherche relation existante
        $existing = $this->connection->fetchAssociative(
            'SELECT id, sources FROM ai_librarian_relation
             WHERE subject_concept_id = ? AND predicate = ?
               AND (object_concept_id = ? OR (object_concept_id IS NULL AND object_literal = ?))',
            [$subjectId, $predicate, $objectId, $object]
        );

        $newSource = ['item_id' => $sourceItemId];
        if ($existing) {
            $sources = json_decode($existing['sources'] ?? '[]', true) ?: [];
            $seen = array_map(fn($s) => (int) ($s['item_id'] ?? 0), $sources);
            if (!in_array($sourceItemId, $seen, true)) {
                $sources[] = $newSource;
                $this->connection->executeStatement(
                    'UPDATE ai_librarian_relation SET sources = ?, updated_at = NOW() WHERE id = ?',
                    [json_encode($sources, JSON_UNESCAPED_UNICODE), $existing['id']]
                );
            }
            return ['id' => (int) $existing['id'], 'created' => false];
        }

        $this->connection->executeStatement(
            'INSERT INTO ai_librarian_relation
                (subject_concept_id, predicate, object_concept_id, object_literal,
                 sources, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, "draft", NOW(), NOW())',
            [
                $subjectId, $predicate, $objectId,
                $objectId ? null : $object,
                json_encode([$newSource], JSON_UNESCAPED_UNICODE),
            ]
        );
        return ['id' => (int) $this->connection->lastInsertId(), 'created' => true];
    }

    // ========================================================================
    // Recherche / API publique
    // ========================================================================

    /**
     * Retourne les affirmations validees actuelles qui matchent une query
     * texte (recherche sur le statement + concepts). Utilise par
     * AgenticAnswerService (V1.6) pour enrichir le contexte de generation.
     *
     * @return array<int, array{id:int, statement:string, category:string,
     *   convergence_count:int, sources:array, concepts:array}>
     */
    public function searchValidated(string $query, int $limit = 10): array
    {
        $terms = $this->extractSearchTerms($query);
        if (empty($terms)) return [];

        $conditions = [];
        $params = [];
        foreach ($terms as $t) {
            $conditions[] = 'k.statement LIKE ?';
            $params[] = "%{$t}%";
        }

        // Note : trie par convergence_count DESC puis par updated_at DESC.
        // La colonne date_recent envisagee dans le schema V1.1 n'a pas ete
        // creee (aucune source date de reference disponible dans les meta) ;
        // updated_at fait proxy tant qu'on ne persiste pas une date propre
        // dans meta.date. A revoir en V2 si l'extractor renvoie une date.
        $sql = 'SELECT k.id, k.statement, k.category, k.convergence_count,
                       k.sources, k.concepts, k.updated_at
                FROM ai_librarian_knowledge k
                WHERE k.status = "validated"
                  AND k.is_current = 1
                  AND (' . implode(' OR ', $conditions) . ')
                ORDER BY k.convergence_count DESC, k.updated_at DESC
                LIMIT ' . (int) $limit;

        $rows = $this->connection->fetchAllAssociative($sql, $params);
        foreach ($rows as &$r) {
            $r['sources'] = json_decode($r['sources'] ?? '[]', true) ?: [];
            $r['concepts'] = json_decode($r['concepts'] ?? '[]', true) ?: [];
        }
        return $rows;
    }

    /**
     * Compte les enregistrements par statut. Utile pour dashboard.
     */
    public function getStats(): array
    {
        $out = [];
        foreach (['concept', 'knowledge', 'relation'] as $entity) {
            $table = "ai_librarian_{$entity}";
            $out[$entity] = [
                'total' => (int) $this->connection->fetchOne("SELECT COUNT(*) FROM {$table}"),
                'draft' => (int) $this->connection->fetchOne("SELECT COUNT(*) FROM {$table} WHERE status='draft'"),
                'pending' => (int) $this->connection->fetchOne("SELECT COUNT(*) FROM {$table} WHERE status='pending'"),
                'validated' => (int) $this->connection->fetchOne("SELECT COUNT(*) FROM {$table} WHERE status='validated'"),
                'rejected' => (int) $this->connection->fetchOne("SELECT COUNT(*) FROM {$table} WHERE status='rejected'"),
            ];
        }
        $out['items_analyzed'] = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ai_librarian_extraction_log');
        return $out;
    }

    /**
     * Indique si un item a deja ete analyse par KnowledgeExtractor.
     */
    public function isItemAnalyzed(int $itemId): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT 1 FROM ai_librarian_extraction_log WHERE item_id = ?',
            [$itemId]
        );
    }

    /**
     * V2.0.6 - Retourne le texte de la phase doctrinale actuelle, pour
     * injection dans les prompts du college d'agents. Permet aux agents
     * de savoir quelles methodes sont ACTIVES, OBSOLETES ou NOUVELLES au
     * moment de la question. Evite de penaliser l'absence du "modele
     * repetitif" (obsolete depuis la LD) par exemple.
     */
    public function getActivePhaseContext(): string
    {
        // Si la table n'existe pas encore, on retourne vide (phase ignoree)
        try {
            $content = $this->connection->fetchOne(
                "SELECT content FROM ai_librarian_doctrinal_phase
                 WHERE is_active = 1
                 ORDER BY updated_at DESC
                 LIMIT 1"
            );
            return $content ? (string) $content : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    // ========================================================================
    // Utilitaires internes
    // ========================================================================

    private function normalizeName(string $s): string
    {
        $s = mb_strtolower(trim($s), 'UTF-8');
        $s = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) ?: $s;
        $s = preg_replace('/[^a-z0-9]+/', ' ', $s);
        return trim(preg_replace('/\s+/', ' ', $s));
    }

    private function hashStatement(string $s): string
    {
        return md5($this->normalizeName($s));
    }

    /**
     * Dedup les sources par item_id : plusieurs chunks du meme item = 1 seule
     * entree. On garde la premiere occurrence (avec chunk_id + extract si dispo).
     * Preserve les autres champs (chunk_id, extract, note) de la 1ere occurrence.
     */
    private function dedupSourcesByItem(array $sources): array
    {
        $seen = [];
        $out = [];
        foreach ($sources as $s) {
            $itemId = (int) ($s['item_id'] ?? 0);
            if ($itemId === 0) { $out[] = $s; continue; }
            if (isset($seen[$itemId])) continue;
            $seen[$itemId] = true;
            $out[] = $s;
        }
        return $out;
    }

    private function extractSearchTerms(string $query): array
    {
        $normalized = $this->normalizeName($query);
        $tokens = preg_split('/\s+/', $normalized);
        $stopwords = ['le', 'la', 'les', 'de', 'du', 'des', 'un', 'une',
            'et', 'ou', 'est', 'sont', 'qui', 'que', 'quoi', 'quel',
            'quelle', 'quels', 'quelles', 'ce', 'cette', 'pour', 'par'];
        $out = [];
        foreach ($tokens as $t) {
            if (mb_strlen($t) < 4) continue;
            if (in_array($t, $stopwords, true)) continue;
            $out[] = $t;
            if (count($out) >= 5) break;
        }
        return $out;
    }
}
