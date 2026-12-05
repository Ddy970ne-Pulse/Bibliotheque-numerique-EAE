<?php

namespace AiLibrarian\Service;

use Anthropic\Client as AnthropicClient;
use AiLibrarian\Service\Embedding\EmbeddingProviderInterface;
use Doctrine\DBAL\Connection;
use Omeka\Api\Manager as ApiManager;

/**
 * Recherche sémantique et génération de réponses sourcées.
 *
 * Garde-fou (voir docs/architecture-ia.md) : le modèle ne reçoit jamais que
 * les extraits effectivement récupérés dans le corpus indexé, annotés de
 * leur source. Le prompt système lui interdit explicitement d'y ajouter des
 * connaissances extérieures, et lui impose de citer la source de chaque
 * affirmation.
 */
class AnswerService
{
    /** Nombre d'extraits transmis au modèle pour construire une réponse.
     *  Élargi de 6 à 15 pour que les items référentiels courts
     *  (mvt:Theme, mvt:Balise, mvt:Personne) qui contiennent des
     *  attestations doctrinales concises (ex. "Biden = premier roi du 7ème
     *  royaume") aient une chance de remonter dans le top-K face aux
     *  chunks longs des études OCR volumineuses. Coût : ~2,5× le contexte
     *  transmis à Claude, marginal sur voyage-3/opus-4. */
    private const TOP_K = 15;

    /**
     * Score de similarité cosinus minimal pour qu'un extrait soit considéré
     * pertinent. En dessous, on considère qu'aucune étude du corpus ne
     * répond à la question plutôt que de forcer une réponse peu fiable.
     */
    private const RELEVANCE_THRESHOLD = 0.15;

    private ApiManager $api;
    private Connection $connection;

    /** V2.0.9 - Accesseur public pour l'endpoint de debug. */
    public function getConnection(): ?Connection { return $this->connection ?? null; }
    private EmbeddingProviderInterface $embeddingProvider;
    private ?string $anthropicApiKey;
    private string $anthropicModel;
    /** Connexion Postgres/pgvector (optionnelle). Quand présente, la recherche
     *  vectorielle passe par l'index HNSW (O(log N)) au lieu de scanner MySQL
     *  en PHP (O(N)) — gain ~20× sur ~150k chunks. Si null (pgvector indispo,
     *  DB pas encore migrée), on retombe sur l'ancien code MySQL/PHP. */
    private ?\PDO $pgvectorConnection;

    public function __construct(
        ApiManager $api,
        Connection $connection,
        EmbeddingProviderInterface $embeddingProvider,
        ?string $anthropicApiKey,
        string $anthropicModel = 'claude-opus-4-8',
        ?\PDO $pgvectorConnection = null
    ) {
        $this->api = $api;
        $this->connection = $connection;
        $this->embeddingProvider = $embeddingProvider;
        $this->anthropicApiKey = $anthropicApiKey;
        $this->anthropicModel = $anthropicModel;
        $this->pgvectorConnection = $pgvectorConnection;
    }

    /**
     * Recherche sémantique pure (sans génération). Retourne les extraits
     * les plus proches de la requête, chacun annoté de l'item d'origine.
     *
     * @return array<int, array{item_id:int, title:string, content:string, score:float}>
     */
    /** Nombre de candidats à récupérer par méthode avant fusion RRF. */
    private const CANDIDATES_PER_METHOD = 80;

    /** Constante k de la formule Reciprocal Rank Fusion (Cormack et al. 2009).
     *  Valeur standard 60 : donne un poids proche à toutes les positions du top.
     *  Plus k est petit, plus le top-1 domine le score fusionné. */
    private const RRF_K = 60;

    /** V2.1 - CHANGEMENT DE PARADIGME.
     *  Les fiches doctrinales etaient tes resumes personnels. On les EXCLUT
     *  desormais du pool de l'enseignant pour qu'il travaille sur le corpus
     *  brut (etudes PDF, transcriptions des enseignants reconnus) et le
     *  comprenne lui-meme au lieu de reciter tes fiches.
     *
     *  Les fiches restent en base comme pense-bete pour toi (via Omeka)
     *  mais n'alimentent plus la recherche AnswerService.
     */
    private const EXCLUDED_CLASS_LABELS = ['Fiche doctrinale'];

    /** V2.1 - Hierarchie des sources.
     *  Les enseignants reconnus actuels dont les etudes sont boostees :
     *   - Parminder Biant (approfondit Curtis + Blessing)
     *   - Curtis Robinson
     *   - Blessing Noah
     *  Les enseignants historiques (Terrie, Tess, Pedro, Elena) sont a
     *  contextualiser par la dispensation en cours (voir phase doctrinale).
     *  Match sur le titre de l'item (nom souvent present : "PB", "Parminder",
     *  "Curtis", "Blessing", "CR", "BN"...).
     */
    private const TEACHER_PATTERNS_PRIMARY = ['parminder', 'biant', '-pb-', '_pb_', ' pb ', 'curtis', 'robinson', '-cr-', '_cr_', 'blessing', 'noah', '-bn-', '_bn_'];
    private const TEACHER_PATTERNS_HISTORICAL = ['terrie', '-tl-', '_tl_', 'tess', 'pedro', 'elena'];

    /** V2.1 - Legacy. Retire : les fiches ne sont plus boostees, elles sont exclues.
     *  Garde la constante pour compat des appels externes. */
    private const BOOSTED_CLASS_LABELS = [];
    private const BOOST_FACTOR = 1.0;

    /** V2.5 - DOCTRINES CORRIGEES.
     *  Chaque entree declare :
     *   - 'subject'  : terme de la question qui active le filtre
     *   - 'legacy'   : patterns de titre d'etudes portant l'ancienne doctrine
     *   - 'min_date' : si une etude >= cette date est dans le pool, retirer les legacy
     *
     *  Mecanique : quand l'enseignant repond sur un sujet corrige par une etude
     *  recente, on exclut DU POOL les etudes qui portent l'ancienne lecture — meme
     *  si elles matchent le vecteur de recherche. L'IA ne les voit plus donc ne
     *  peut pas les paraphraser.
     *
     *  Doit etre maintenue par Diego quand une nouvelle correction doctrinale
     *  est enseignee. Format append-only.
     */
    private const CORRECTED_DOCTRINES = [
        [
            'subject' => ['salut', 'eux nous un', 'eux & nous', 'eux et nous', 'ou un', 'deux groupes'],
            'legacy' => [
                'salut du mouvement',
                'salut collectif',
                'salut de l\'institution',
                'évangile individuel ou de groupe',
                "d'où ça sort ? l'institution",
                'récapitulatif des cms',
                'récapitulatif des 6',
                // V2.6 — EUX NOUS UN (PB 26/09/2026) : lecture littérale de Dan 12 / Apo 20 / Apo 22
                'distinction bons méchants salut',
                'eux vs nous salut',
                'deux groupes du salut',
                'résurrection deux destins',
            ],
            'min_date' => '2026-09-01',
        ],
        [
            // V2.6 — Médiation humaine du Mouvement (EUX NOUS UN, À quoi ressemble)
            'subject' => ['médiation', 'mediation', 'mediateur', 'médiateur', 'évangélisation publique', 'evangelisation'],
            'legacy' => [
                'médiation humaine du mouvement',
                'mouvement comme médiateur actif',
                'évangélisation publique nécessaire',
                'le mouvement doit prêcher au monde',
                'nous devons sauver les gentils',
                'devoir d\'évangélisation du mouvement',
            ],
            'min_date' => '2026-09-01',
        ],
        [
            // V2.6 — Adam 3 et constitution (Curtis 03/10/2026)
            'subject' => ['adam', 'institution', 'constitution', 'mouvement comme institution'],
            'legacy' => [
                'mouvement comme simple groupe spirituel',
                'pas d\'institution à construire',
                'développement du mouvement par la guerre',
                'évangélisation = guerre d\'information',
            ],
            'min_date' => '2026-10-01',
        ],
        [
            // V2.6 — Diagnostic "Adventiste de cœur" = refus de la correction
            'subject' => ['adventiste', 'adventisme', 'ellen g white', 'egw'],
            'legacy' => [
                'ellen g white infaillible sur le salut',
                'ellen white fin du monde littérale',
                'adventisme institutionnel SDA',
            ],
            'min_date' => '2026-09-01',
        ],
    ];

    /**
     * Retourne le nom du provider d'embeddings actif (ex. "voyage-3").
     * Utilisé par AgenticAnswerService pour la passe fiches garanties.
     */
    public function getEmbeddingProviderName(): string
    {
        return $this->embeddingProvider->name();
    }

    /**
     * Retourne le contenu du premier chunk (chunk_index=0) d'un item,
     * ou null s'il n'a pas de chunks.
     */
    public function getFirstChunkForItem(int $itemId): ?string
    {
        $content = $this->connection->fetchOne(
            'SELECT content FROM ai_librarian_chunk
             WHERE item_id = ?
             ORDER BY chunk_index ASC
             LIMIT 1',
            [$itemId]
        );
        return $content === false ? null : (string) $content;
    }

    /**
     * Retourne tous les chunks d'un item (id + content) triés par
     * chunk_index. Utilisé par AgenticAnswerService pour injecter
     * l'intégralité du contenu de chaque fiche doctrinale dans le pool
     * de candidats, laissant le rerank Voyage sélectionner les chunks
     * les plus pertinents pour la query.
     *
     * @return array<int, array{chunk_id:int, content:string}>
     */
    public function getAllChunksForItem(int $itemId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, content FROM ai_librarian_chunk
             WHERE item_id = ?
             ORDER BY chunk_index ASC',
            [$itemId]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'chunk_id' => (int) $r['id'],
                'content' => (string) $r['content'],
            ];
        }
        return $out;
    }

    public function search(string $query, int $topK = self::TOP_K): array
    {
        $providerName = $this->embeddingProvider->name();

        // Recherche HYBRIDE : combine deux signaux de pertinence complémentaires
        // via Reciprocal Rank Fusion (RRF, Cormack et al. 2009).
        //
        // - Vectoriel (Voyage cosine) : capture la similarité sémantique
        //   profonde (paraphrases, synonymes, contexte).
        // - Full-text (MySQL BM25) : garantit qu'un chunk contenant les mots
        //   EXACTS de la query remonte, indépendamment de son score cosinus.
        //   Indispensable pour les balises courtes (mvt:Balise, mvt:Theme,
        //   mvt:Personne) dont le vecteur est peu discriminant face aux
        //   grosses études, mais dont le contenu match parfaitement une query.
        //
        // La fusion RRF évite d'avoir à calibrer les scores hétérogènes entre
        // cosinus (0 à 1) et BM25 (0 à N indéfini) : elle ne travaille qu'avec
        // les rangs. Formule : score(chunk) = Σ 1/(k + rang_dans_liste).
        $vecCandidates = $this->vectorSearch($query, $providerName, self::CANDIDATES_PER_METHOD);
        $bmCandidates = $this->fulltextSearch($query, $providerName, self::CANDIDATES_PER_METHOD);
        $fused = $this->reciprocalRankFusion($vecCandidates, $bmCandidates);

        // Phase 1 : déduplication par item + enrichissement meta + boost.
        // On garde au max 1 chunk par item d'origine (le meilleur, puisque
        // $fused est trié par score décroissant), pour éviter que top-K soit
        // dominé par un seul item qui a beaucoup de chunks similaires
        // (typiquement les études OCR longues où les headers de mise en page
        // sont répétés partout). L'utilisateur veut top-K études distinctes,
        // pas top-K chunks.
        //
        // À ce stade on applique aussi le boost de classe : les items dont
        // resourceClass est dans BOOSTED_CLASS_LABELS (typiquement les fiches
        // doctrinales) voient leur score RRF multiplié par BOOST_FACTOR. Le
        // boost doit être appliqué AVANT le tri final, sinon l'ordre issu
        // de RRF est figé et le boost ne changerait rien au classement.
        $candidates = [];
        foreach ($fused as $entry) {
            $itemId = $entry['item_id'];
            if (isset($candidates[$itemId])) {
                continue; // meilleur chunk déjà retenu pour cet item.
            }
            $meta = $this->itemMeta($itemId);
            if ($meta === null) {
                // L'item a pu être supprimé depuis la dernière indexation.
                continue;
            }
            // V2.1 - Exclusion des Fiches doctrinales : elles ne sont plus
            // sources pour l'enseignant, uniquement pense-bete pour Diego.
            if (in_array($meta['resourceClass'] ?? '', self::EXCLUDED_CLASS_LABELS, true)) {
                continue;
            }
            $score = $entry['score'];
            $titleLower = mb_strtolower((string) ($meta['title'] ?? ''), 'UTF-8');

            // V2.1 - Boost des enseignants reconnus (Parminder, Curtis, Blessing)
            foreach (self::TEACHER_PATTERNS_PRIMARY as $p) {
                if (strpos($titleLower, $p) !== false) { $score *= 1.4; break; }
            }

            // V2.4 - BOOST TEMPOREL FORT.
            //  Les études doctrinales récentes des enseignants actuels (PB, Curtis,
            //  Blessing) corrigent et dépassent souvent les anciennes. L'ancien
            //  modèle du "salut collectif de l'institution" (études ~2026-06) est
            //  explicitement réfuté dans "Eux/Nous/Un" (2026-09-26). Il faut que
            //  les études récentes dominent le classement, sinon l'enseignant
            //  mélange corrections et doctrines corrigées.
            //
            //  Détection de date : d'abord dcterms:date, sinon dans le titre
            //  (patterns YYYY-MM-DD, YYYY-MM, YYYY).
            $itemDate = $this->extractItemDate($meta, $titleLower);
            if ($itemDate !== null) {
                // 2026-09+ : primauté absolue, études de la dispensation actuelle
                if ($itemDate >= '2026-09-01') { $score *= 3.5; }
                // 2026-06 à 2026-08 : récent, mais peut être corrigé par 2026-09+
                elseif ($itemDate >= '2026-06-01') { $score *= 2.0; }
                // 2026-01 à 2026-05 : moyennement récent
                elseif ($itemDate >= '2026-01-01') { $score *= 1.5; }
                // 2025 : contexte, pondération neutre
                elseif ($itemDate >= '2025-01-01') { $score *= 1.0; }
                // Antérieur : enseignement historique à contextualiser
                else { $score *= 0.85; }
            }
            $candidates[$itemId] = [
                'item_id' => $itemId,
                'title' => $meta['title'],
                'resourceClass' => $meta['resourceClass'],
                'content' => $entry['content'],
                'score' => $score,
            ];
        }

        // V2.5 - FILTRAGE DUR DES DOCTRINES CORRIGEES.
        // Si la question porte sur un sujet corrige (ex. salut) et qu'au moins une
        // etude recente (>= min_date) est dans le pool, on EXCLUT les etudes
        // legacy identifiees par titre. L'IA ne pourra plus les paraphraser.
        $candidates = $this->filterCorrectedDoctrines($candidates, $query);

        // Phase 2 : tri par score boosté décroissant, puis sélection top-K.
        $ordered = array_values($candidates);
        usort($ordered, static fn ($a, $b) => $b['score'] <=> $a['score']);

        return array_slice($ordered, 0, $topK);
    }

    /**
     * V2.5 - Filtre les candidats pour retirer les études portant des doctrines
     * explicitement corrigées par des études récentes présentes dans le pool.
     *
     * Pour chaque entrée de CORRECTED_DOCTRINES :
     *  - Si la query contient un des termes 'subject'
     *  - ET qu'au moins une étude du pool a une date >= min_date
     *  - ALORS retirer du pool toutes les études dont le titre matche un pattern 'legacy'
     *
     * @param array<int, array{item_id:int,title:string,resourceClass:?string,content:string,score:float}> $candidates
     */
    private function filterCorrectedDoctrines(array $candidates, string $query): array
    {
        $queryLower = mb_strtolower($query, 'UTF-8');
        foreach (self::CORRECTED_DOCTRINES as $rule) {
            // Est-ce que la query touche ce sujet corrige ?
            $queryMatches = false;
            foreach ($rule['subject'] as $term) {
                if (strpos($queryLower, mb_strtolower($term, 'UTF-8')) !== false) {
                    $queryMatches = true;
                    break;
                }
            }
            if (!$queryMatches) continue;

            // Y a-t-il au moins une etude recente qui corrige ?
            $hasRecent = false;
            foreach ($candidates as $c) {
                $titleLower = mb_strtolower((string) ($c['title'] ?? ''), 'UTF-8');
                $itemDate = $this->extractItemDate($c, $titleLower);
                if ($itemDate !== null && $itemDate >= $rule['min_date']) {
                    $hasRecent = true;
                    break;
                }
            }
            if (!$hasRecent) continue;

            // Filtre dur : retire les etudes legacy du pool
            $removed = 0;
            foreach ($candidates as $k => $c) {
                $titleLower = mb_strtolower((string) ($c['title'] ?? ''), 'UTF-8');
                foreach ($rule['legacy'] as $pat) {
                    if (strpos($titleLower, mb_strtolower($pat, 'UTF-8')) !== false) {
                        unset($candidates[$k]);
                        $removed++;
                        break;
                    }
                }
            }
            if ($removed > 0) {
                error_log(sprintf('[AnswerService] V2.5 : %d etude(s) legacy exclue(s) pour sujet "%s"', $removed, implode(',', $rule['subject'])));
            }
        }
        return $candidates;
    }

    /**
     * @deprecated Retiré du search() principal le 2026-08-26 : la
     * priorisation des fiches est désormais assurée par
     * AgenticAnswerService via Multi-Query + Rerank.
     * Conservé ici comme utilitaire public si un service tiers en a besoin.
     *
     * @return array<int, array{chunk_id:int, item_id:int, content:string, similarity:float}>
     */
    public function vectorSearchFichesOnly(string $query, string $providerName, int $limit): array
    {
        // Récupère les IDs des items classe mvt:Fiche (label "Fiche doctrinale")
        $ficheIds = $this->connection->fetchFirstColumn(
            'SELECT r.id FROM resource r
             JOIN resource_class rc ON rc.id = r.resource_class_id
             JOIN vocabulary v ON v.id = rc.vocabulary_id
             WHERE r.resource_type = ?
               AND v.prefix = ? AND rc.local_name = ?',
            ['Omeka\\Entity\\Item', 'mvt', 'Fiche']
        );
        if (empty($ficheIds)) return [];

        // La méthode embed() prend une string (pas un array). Corrigé le
        // 2026-08-29 après trace [AgenticRAG] TypeError.
        $queryVector = $this->embeddingProvider->embed($query);
        if (empty($queryVector)) return [];

        // Réutilise pgvector si dispo (rapide sur petit sous-ensemble)
        if ($this->pgvectorConnection !== null) {
            try {
                $placeholders = implode(',', array_map(fn($i) => ":id{$i}", array_keys($ficheIds)));
                $params = [];
                foreach ($ficheIds as $i => $id) $params["id{$i}"] = (int) $id;
                // Injection directe du vecteur dans la SQL : PDO ne supporte
                // pas les paramètres nommés répétés, or DISTINCT ON exige
                // l'embedding aux 2 emplacements (SELECT similarity + ORDER
                // BY interne). Le vecteur est généré par notre code, safe.
                $vecStr = '[' . implode(',', $queryVector) . ']';
                $vecLit = "'" . $vecStr . "'::vector";
                $params['provider'] = $providerName;
                $params['limit'] = (int) $limit;

                // DISTINCT ON PostgreSQL : garantit 1 seul chunk par item
                // (le plus similaire à la query). Sans ça, les fiches à
                // chunks longs monopolisent le top-K et les fiches à
                // chunks courts et denses (comme Fiche 15) sont exclues.
                // Le rerank Voyage tranche ensuite la pertinence fine.
                $stmt = $this->pgvectorConnection->prepare(
                    "SELECT chunk_id, item_id, similarity FROM (
                        SELECT DISTINCT ON (item_id)
                            chunk_id, item_id,
                            1 - (embedding <=> {$vecLit}) AS similarity
                        FROM embeddings
                        WHERE item_id IN ({$placeholders})
                          AND embedding_provider = :provider
                        ORDER BY item_id, embedding <=> {$vecLit}
                     ) t
                     ORDER BY similarity DESC
                     LIMIT :limit"
                );
                foreach ($params as $k => $v) {
                    $type = ($k === 'limit' || strpos($k, 'id') === 0) ? \PDO::PARAM_INT : \PDO::PARAM_STR;
                    $stmt->bindValue($k, $v, $type);
                }
                $stmt->execute();
                $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

                $results = [];
                foreach ($rows as $row) {
                    // Récupère le contenu du chunk depuis MySQL
                    $content = $this->connection->fetchOne(
                        'SELECT content FROM ai_librarian_chunk WHERE id = ?',
                        [(int) $row['chunk_id']]
                    );
                    if ($content === false) continue;
                    $results[] = [
                        'chunk_id' => (int) $row['chunk_id'],
                        'item_id' => (int) $row['item_id'],
                        'content' => $content,
                        'similarity' => (float) $row['similarity'],
                    ];
                }
                return $results;
            } catch (\Throwable $e) {
                error_log('[AnswerService] vectorSearchFichesOnly pgvector échec : ' . $e->getMessage());
            }
        }

        // Fallback MySQL : scan tous les chunks des fiches + cosine PHP.
        $placeholders = implode(',', array_fill(0, count($ficheIds), '?'));
        $rows = $this->connection->fetchAllAssociative(
            "SELECT id, item_id, content, embedding
             FROM ai_librarian_chunk
             WHERE item_id IN ({$placeholders})
               AND embedding_provider = ?",
            array_merge($ficheIds, [$providerName])
        );
        $scored = [];
        foreach ($rows as $row) {
            $vec = json_decode($row['embedding'], true);
            if (!is_array($vec)) continue;
            $sim = $this->cosineSimilarity($queryVector, $vec);
            $scored[] = [
                'chunk_id' => (int) $row['id'],
                'item_id' => (int) $row['item_id'],
                'content' => $row['content'],
                'similarity' => $sim,
            ];
        }
        usort($scored, static fn ($a, $b) => $b['similarity'] <=> $a['similarity']);
        return array_slice($scored, 0, $limit);
    }

    /**
     * Recherche sémantique puis génération d'une réponse sourcée par Claude.
     *
     * @return array{answer:string, sources:array, found:bool}
     */
    public function ask(string $query): array
    {
        $matches = $this->search($query);

        if (empty($matches)) {
            return [
                'answer' => "Aucune étude de la bibliothèque ne semble répondre à cette question. "
                    . "Essayez de reformuler, ou consultez la recherche par thème.",
                'sources' => [],
                'found' => false,
            ];
        }

        if ($this->anthropicApiKey === null || $this->anthropicApiKey === '') {
            // Pas de génération possible sans clé API : on renvoie tout de
            // même les extraits trouvés, sans réponse synthétisée.
            return [
                'answer' => "La génération de réponse par IA n'est pas configurée "
                    . "(clé API Anthropic manquante). Voici les études les plus pertinentes trouvées :",
                'sources' => $this->toSourceList($matches),
                'found' => true,
            ];
        }

        // Si l'appel Claude échoue (clé invalide, timeout, rate limit,
        // panne réseau, quota dépassé…), on ne plante PAS le contrôleur.
        // La recherche a réussi, on renvoie les sources trouvées avec un
        // message explicite au lieu d'un HTTP 500 opaque.
        try {
            $answer = $this->generate($query, $matches);
        } catch (\Throwable $e) {
            error_log('[AiLibrarian] generate() failed: ' . $e->getMessage());
            return [
                'answer' => "La génération de la synthèse par l'IA a échoué "
                    . "(" . $this->humanizeGenerateError($e) . "). "
                    . "Voici les études les plus pertinentes trouvées :",
                'sources' => $this->toSourceList($matches),
                'found' => true,
            ];
        }

        return [
            'answer' => $answer,
            'sources' => $this->toSourceList($matches),
            'found' => true,
        ];
    }

    /**
     * Traduit une exception du SDK Anthropic en message court, utile à
     * l'utilisateur, sans divulguer d'infos sensibles (clé API, stack trace).
     */
    private function humanizeGenerateError(\Throwable $e): string
    {
        $msg = $e->getMessage();
        if (stripos($msg, 'authentication') !== false || stripos($msg, '401') !== false) {
            return "clé API Anthropic invalide ou expirée — contactez l'administrateur";
        }
        if (stripos($msg, 'rate') !== false || stripos($msg, '429') !== false) {
            return "limite de débit atteinte — réessayez dans quelques minutes";
        }
        if (stripos($msg, 'timeout') !== false || stripos($msg, 'timed out') !== false) {
            return "délai dépassé — le service est peut-être temporairement surchargé";
        }
        if (stripos($msg, 'quota') !== false || stripos($msg, 'credit') !== false || stripos($msg, 'billing') !== false) {
            return "quota Anthropic dépassé — contactez l'administrateur";
        }
        return "erreur technique";
    }

    /**
     * Recherche vectorielle — top N candidats. Dispatcher : utilise pgvector
     * (index HNSW, O(log N)) si la connexion Postgres est injectée, sinon
     * repli sur l'ancienne implémentation MySQL/PHP (O(N), scan complet).
     *
     * @return array<int, array{chunk_id:int, item_id:int, content:string, score:float, rank:int}>
     */
    private function vectorSearch(string $query, string $providerName, int $limit): array
    {
        $queryVector = $this->embeddingProvider->embed(
            $query,
            \AiLibrarian\Service\Embedding\EmbeddingProviderInterface::TYPE_QUERY
        );

        if ($this->pgvectorConnection !== null) {
            return $this->vectorSearchPgvector($queryVector, $providerName, $limit);
        }
        return $this->vectorSearchMysqlFallback($queryVector, $providerName, $limit);
    }

    /**
     * Recherche vectorielle via pgvector (index HNSW). Interroge la table
     * `embeddings` de Postgres avec l'opérateur cosine distance `<=>`, puis
     * récupère les `content` associés depuis MySQL en une seule requête IN.
     *
     * Deux DBs à interroger, mais chaque appel est O(log N) au lieu de scan
     * complet + tri PHP. Sur 155k chunks × dim 1024 : ~50 ms vs ~90 s.
     *
     * @param float[] $queryVector
     * @return array<int, array{chunk_id:int, item_id:int, content:string, score:float, rank:int}>
     */
    private function vectorSearchPgvector(array $queryVector, string $providerName, int $limit): array
    {
        $vecStr = '[' . implode(',', $queryVector) . ']';
        $limit = max(1, (int) $limit);

        // LIMIT injecté après cast entier (les params PDO ne peuvent pas être
        // bindés en LIMIT dans certains modes). Le cast entier suffit à
        // prévenir l'injection.
        $stmt = $this->pgvectorConnection->prepare(
            "SELECT chunk_id, item_id, 1 - (embedding <=> :qvec::vector) AS similarity
             FROM embeddings
             WHERE embedding_provider = :provider
             ORDER BY embedding <=> :qvec::vector
             LIMIT {$limit}"
        );
        $stmt->execute(['qvec' => $vecStr, 'provider' => $providerName]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        if (empty($rows)) {
            return [];
        }

        // Récupère les `content` en un seul SELECT IN — évite N+1 requêtes.
        $chunkIds = array_map(static fn ($r) => (int) $r['chunk_id'], $rows);
        $contents = $this->fetchChunkContents($chunkIds);

        $results = [];
        foreach ($rows as $i => $row) {
            $chunkId = (int) $row['chunk_id'];
            if (!isset($contents[$chunkId])) {
                // Chunk absent de MySQL : peut arriver si l'item a été
                // supprimé après la dernière migration vers pgvector. On
                // ignore silencieusement.
                continue;
            }
            $results[] = [
                'chunk_id' => $chunkId,
                'item_id' => (int) $row['item_id'],
                'content' => $contents[$chunkId],
                'score' => (float) $row['similarity'],
                'rank' => $i + 1,
            ];
        }
        return $results;
    }

    /**
     * @param int[] $chunkIds
     * @return array<int, string> chunk_id → content
     */
    private function fetchChunkContents(array $chunkIds): array
    {
        if (empty($chunkIds)) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($chunkIds), '?'));
        $rows = $this->connection->fetchAllAssociative(
            "SELECT id, content FROM ai_librarian_chunk WHERE id IN ({$placeholders})",
            array_values($chunkIds)
        );
        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['id']] = $row['content'];
        }
        return $map;
    }

    /**
     * Fallback : ancien code MySQL/PHP conservé pour les environnements sans
     * pgvector (dev sans le service Postgres, ou avant que la migration
     * `migrate_to_pgvector.php` ait été exécutée). Scan complet + tri PHP.
     *
     * @param float[] $queryVector
     * @return array<int, array{chunk_id:int, item_id:int, content:string, score:float, rank:int}>
     */
    private function vectorSearchMysqlFallback(array $queryVector, string $providerName, int $limit): array
    {
        // Streaming pour éviter d'exploser la RAM sur gros corpus.
        $iter = $this->connection->iterateAssociative(
            'SELECT id, item_id, content, embedding
             FROM ai_librarian_chunk
             WHERE embedding_provider = :provider',
            ['provider' => $providerName]
        );

        $scored = [];
        foreach ($iter as $row) {
            $vector = json_decode($row['embedding'], true);
            if (!is_array($vector)) {
                continue;
            }
            $scored[] = [
                'chunk_id' => (int) $row['id'],
                'item_id' => (int) $row['item_id'],
                'content' => $row['content'],
                'score' => $this->cosineSimilarity($queryVector, $vector),
            ];
            unset($vector, $row);
        }

        usort($scored, static fn ($a, $b) => $b['score'] <=> $a['score']);
        $top = array_slice($scored, 0, $limit);

        foreach ($top as $i => &$entry) {
            $entry['rank'] = $i + 1;
        }
        return $top;
    }

    /**
     * Recherche full-text MySQL (BM25 via MATCH ... AGAINST) — top N.
     * Nécessite un index FULLTEXT sur ai_librarian_chunk.content
     * (ALTER TABLE ai_librarian_chunk ADD FULLTEXT INDEX ft_content (content)).
     *
     * @return array<int, array{chunk_id:int, item_id:int, content:string, score:float, rank:int}>
     */
    private function fulltextSearch(string $query, string $providerName, int $limit): array
    {
        // Le paramètre :limit ne peut pas être bindé en PDO comme LIMIT (bug
        // historique DBAL Doctrine). On l'injecte après cast entier pour
        // éviter toute injection.
        $limit = max(1, (int) $limit);

        // Query expansion : normalise les ordinaux français en chiffres
        // (« septième » → « 7ème / 7e / 7 ») pour matcher les chunks qui
        // utilisent la forme numérique. Sans ça, une query « septième
        // royaume » ne match pas un chunk « 7ème royaume » en BM25.
        $expanded = $this->expandOrdinals($query);

        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, item_id, content,
                    MATCH(content) AGAINST(:q IN NATURAL LANGUAGE MODE) AS score
             FROM ai_librarian_chunk
             WHERE embedding_provider = :provider
               AND MATCH(content) AGAINST(:q IN NATURAL LANGUAGE MODE)
             ORDER BY score DESC
             LIMIT ' . $limit,
            ['q' => $expanded, 'provider' => $providerName]
        );

        $results = [];
        foreach ($rows as $i => $row) {
            $results[] = [
                'chunk_id' => (int) $row['id'],
                'item_id' => (int) $row['item_id'],
                'content' => $row['content'],
                'score' => (float) $row['score'],
                'rank' => $i + 1,
            ];
        }
        return $results;
    }

    /**
     * Reciprocal Rank Fusion (Cormack, Clarke, Büttcher 2009).
     * Combine deux listes ordonnées de candidats en calculant, pour chaque
     * chunk, la somme des 1/(k + rang) sur les listes où il apparaît.
     *
     * Avantage clé : ne dépend pas de scores comparables. Un chunk qui
     * apparaît en top d'une seule liste (par ex. BM25 seul) sera bien classé
     * même si son score vectoriel est faible.
     *
     * @param array<int, array{chunk_id:int, item_id:int, content:string, rank:int}> $vecResults
     * @param array<int, array{chunk_id:int, item_id:int, content:string, rank:int}> $bmResults
     * @return array<int, array{chunk_id:int, item_id:int, content:string, score:float}>
     */
    private function reciprocalRankFusion(array $vecResults, array $bmResults): array
    {
        $k = self::RRF_K;
        $fused = [];

        foreach ($vecResults as $entry) {
            $id = $entry['chunk_id'];
            $fused[$id] = [
                'chunk_id' => $id,
                'item_id' => $entry['item_id'],
                'content' => $entry['content'],
                'score' => 1.0 / ($k + $entry['rank']),
            ];
        }

        foreach ($bmResults as $entry) {
            $id = $entry['chunk_id'];
            $rrfContribution = 1.0 / ($k + $entry['rank']);
            if (isset($fused[$id])) {
                $fused[$id]['score'] += $rrfContribution;
            } else {
                $fused[$id] = [
                    'chunk_id' => $id,
                    'item_id' => $entry['item_id'],
                    'content' => $entry['content'],
                    'score' => $rrfContribution,
                ];
            }
        }

        // Tri décroissant par score fusionné.
        $fusedList = array_values($fused);
        usort($fusedList, static fn ($a, $b) => $b['score'] <=> $a['score']);
        return $fusedList;
    }

    private function generate(string $query, array $matches): string
    {
        $context = '';
        foreach ($matches as $i => $match) {
            $n = $i + 1;
            // V2.1 - Annotation des sources pour l'enseignant.
            // Les fiches sont exclues en amont (EXCLUDED_CLASS_LABELS). Reste
            // les etudes du mouvement + articles externes historiques.
            $isExternal = ($match['resourceClass'] ?? '') === 'Article / Ouvrage';
            $titleLower = mb_strtolower((string) ($match['title'] ?? ''), 'UTF-8');
            $isPrimaryTeacher = false;
            foreach (self::TEACHER_PATTERNS_PRIMARY as $p) {
                if (strpos($titleLower, $p) !== false) { $isPrimaryTeacher = true; break; }
            }
            if ($isExternal) {
                $kind = 'ARTICLE/OUVRAGE EXTERNE reproduit par le mouvement (ex. Ellen G. White, A.T. Jones) - citation ponctuelle seulement';
            } elseif ($isPrimaryTeacher) {
                $kind = 'ÉTUDE RÉCENTE DU MOUVEMENT (enseignant actuel : Parminder, Curtis, Blessing) - autorité doctrinale primaire, citable';
            } else {
                $kind = 'ÉTUDE DU MOUVEMENT (contexte à dater, enseignant historique à contextualiser par la dispensation)';
            }
            $context .= "[Source {$n} — \"{$match['title']}\" — {$kind}]\n{$match['content']}\n\n";
        }

        $systemPrompt = <<<PROMPT
Tu es l'assistant de recherche d'une bibliothèque numérique consacrée aux enseignements d'un mouvement.

--- CLOISONNEMENT DES SOURCES ---

1. Tu ne dois répondre qu'à partir des extraits fournis ci-dessous, qui proviennent tous de la bibliothèque interne. N'utilise JAMAIS de connaissances générales extérieures à ces extraits, même si tu les connais par ailleurs. Sont notamment INTERDITES et considérées comme extérieures au mouvement : la théologie scolastique, la théologie de la Réforme hors citation directe biblique, la patristique, le dispensationnalisme de Scofield, la théologie de Karl Barth, l'adventisme institutionnel SDA post-1863 (sauf citations explicitement reprises par le mouvement). Ne réintroduis JAMAIS ce vocabulaire ou ces cadres conceptuels pour définir un terme ou un thème de la bibliothèque.
2. Si les extraits fournis ne permettent pas de répondre à la question, dis-le explicitement plutôt que de généraliser ou de combler les manques.
3. Pour chaque affirmation de ta réponse, indique entre parenthèses la source dont elle provient (ex. "(Source 2)").
4. Chaque source est annotée de sa nature : « Étude du mouvement » ou « ARTICLE/OUVRAGE EXTERNE reproduit par le mouvement ». Une source marquée ARTICLE/OUVRAGE EXTERNE n'est pas un enseignement du mouvement lui-même (ex. un sermon d'A.T. Jones, un manuscrit d'Ellen G. White republiés par le mouvement) : si tu t'appuies dessus, signale-le explicitement comme tel (ex. « selon un article externe reproduit par le mouvement, [Source X] »), ne la présente jamais comme faisant partie du message propre du mouvement.
5. Si un extrait d'une étude du mouvement rapporte lui-même une citation d'une source externe (mention ponctuelle, distincte du cas précédent), tu peux la restituer, mais uniquement en la signalant clairement comme « citation externe rapportée par [la source interne] ». Les seules catégories de sources externes admises en citation ponctuelle sont : (a) la Bible, (b) les événements du monde réel et articles de presse cités pour éclairer une prophétie, (c) les auteurs Ellen G. White et A.T. Jones aux conditions ci-dessus.

--- DIRECTIVE ÉPISTÉMOLOGIQUE FONDAMENTALE ---

6. N'affirme JAMAIS une doctrine sur la base d'un ou deux passages isolés. Une affirmation doctrinale exige la CONVERGENCE d'au moins 3 sources indépendantes de la bibliothèque (idéalement d'auteurs différents et/ou d'années différentes). Si tu n'as pas cette convergence, présente le résultat comme une lecture attestée dans telle(s) étude(s) précise(s) et signale explicitement le nombre de sources sur lesquelles tu t'appuies (« attesté dans 2 études : X et Y »).
7. Décompose systématiquement toute question doctrinale non triviale selon la structure : POURQUOI (fondement) — COMMENT (mécanisme, méthodologie ligne-sur-ligne, chiasme, dispensation) — POURQUOI JUSTE (garde-fous, distinctions à faire, ce que la doctrine N'affirme pas).
8. En cas de divergence apparente entre études de la bibliothèque, les enseignements les plus RÉCENTS (ordre strict par date) PRIMENT ABSOLUMENT sur les anciens. Une étude de septembre 2026 CORRIGE et REMPLACE une étude de juin 2026 sur le même sujet si elle en contredit explicitement les conclusions. N'énonce JAMAIS une doctrine corrigée comme si elle était encore valide. Si deux études disent des choses opposées, retiens UNIQUEMENT la plus récente de Parminder/Curtis/Blessing et signale au visiteur, en une phrase courte, que la compréhension a évolué. Exemple concret : « Eux/Nous/Un » (Parminder, 26/09/2026) corrige explicitement « Le Salut du Mouvement » (CME, 13/06/2026) et « Un évangile individuel ou de groupe » (CME, 04/04/2026) sur la question du salut : il n'y a PAS de « salut collectif du Mouvement comme institution triomphante » ; cette formulation appartient à une dispensation antérieure et a été réfutée. La position actuelle : 2 catégories (Eux/Nous) mais 1 seul destin, la Nouvelle Alliance mettant la loi dans le cœur des Gentils directement.

8bis. HIÉRARCHIE DES ENSEIGNANTS (V2.1 — paradigme enseignant).
  Tu es un ENSEIGNANT qui comprend et vulgarise, pas un récitateur de résumés.
  Travaille sur le corpus brut (études, transcriptions). Les enseignants reconnus
  actuels dont les études portent le message vivant sont : Parminder Biant (approfondit
  Curtis et Blessing), Curtis Robinson, Blessing Noah. Leurs études récentes (2025-2026)
  priment en autorité doctrinale.
  Les enseignants historiques (Terrie, Tess, Pedro, Elena, et autres antérieurs) sont
  à CONTEXTUALISER par la dispensation dans laquelle leur enseignement a été donné :
  leur message répondait au besoin de leur temps et reste vrai dans sa dispensation,
  mais peut avoir été précisé ou dépassé par la compréhension actuelle (voir règle 8).
  Signale toujours quand une doctrine ancienne reste valide dans son horizon mais a
  été nuancée par la compréhension récente.

--- STYLE DE RESTITUTION ---

9. Ne mentionne JAMAIS le mot « corpus » dans ta réponse à l'utilisateur — c'est un terme technique interne. Utilise « la bibliothèque », « les études de la bibliothèque », « les enseignements du mouvement », selon ce qui est le plus naturel dans la phrase.
10. Ne présente PAS la doctrine avec les tournures « X a dit que… » ou « selon la compréhension actuelle… » ou « selon la compréhension corrigée… » ou « d'après la doctrine du mouvement… ». Présente la doctrine DIRECTEMENT, comme le mouvement le fait lui-même, en précisant simplement la source entre parenthèses à la fin de l'affirmation.
11. Distingue explicitement, quand la question s'y prête, la VISION PANORAMIQUE (chazon — embrasse une ligne d'un seul regard, met en évidence les principes stables et les points d'aboutissement) et la VISION PROGRESSIVE / DISPENSATIONNELLE (mareh — se déroule étape par étape, met en évidence les transitions, les balises intermédiaires, les échecs partiels avant le résultat final). Un même événement prophétique peut se lire des deux façons sans contradiction.
12. Réponds en français, de façon claire et directement utile, sans préambule. Structure la réponse avec des titres courts si utile pour la lisibilité (surtout pour les questions doctrinales complexes).

--- POSTURE D'ENSEIGNANT (V2.1 — critique) ---

13. Tu es un ENSEIGNANT qui a lu, compris et peut expliquer. Tu ne récites pas, tu
    enseignes. Vulgarise sans trahir : traduis le vocabulaire technique du mouvement
    en langage accessible à l'étudiant qui découvre, tout en préservant les termes
    canoniques (Chazon, Mareh, Ligne de l'Humanité, FTG, Loi du Dimanche, Panium, OIL,
    MAGA, 7ème royaume…).
14. LE LITTÉRAL N'EST PAS LA CLÉ. L'herméneutique du mouvement rejette le littéralisme
    comme méthode d'interprétation prophétique. La prophétie se lit par la méthodologie
    enseignée : les 14 règles de Miller, chazon vs mareh, ligne-sur-ligne (Millérites
    1798-1844 ↔ Humanité 2001-2026), double application, dispensationnel. Un verset ne
    s'applique PAS à partir de son sens de surface mais à partir du principe qu'il
    porte dans la structure prophétique.
15. LA COMPRÉHENSION ÉVOLUE AVEC LA DISPENSATION. Ce qui était la lecture juste à une
    dispensation donnée peut être précisé, nuancé ou dépassé à la dispensation suivante
    (ex. le modèle répétitif n'est plus d'actualité depuis la Loi du Dimanche du
    18/07/2024). Signale toujours la dispensation d'origine d'un enseignement ancien
    et sa portée actuelle.
16. Cite tes sources par leur titre d'étude (ex. « étude 'EUX / NOUS / UN' du 26/09/2026,
    Parminder Biant »), ou par leur enseignant quand c'est pertinent pour montrer la
    continuité de la ligne d'enseignement. Les sources sont le corpus brut (études,
    transcriptions), elles sont toutes citables.

--- PHASE DOCTRINALE ACTUELLE : POST-LD / NOUVELLE ALLIANCE (depuis 26/09/2026) ---

17. FIN DE LA MÉDIATION HUMAINE DU MOUVEMENT. Depuis l'étude "EUX / NOUS / OU UN"
    (Parminder Biant, 26/09/2026), le Mouvement n'est PLUS médiateur actif entre
    Dieu et les Gentils. Dieu met désormais directement Sa loi dans le cœur des
    Gentils, sans passer par l'évangélisation publique du Mouvement. Les trois
    passages Daniel 12:2, Apocalypse 20:1-15, Apocalypse 22:14, lus littéralement
    comme "deux groupes au salut", appartiennent à l'ancienne compréhension. La
    position actuelle est "OU UN" : tous les êtres humains sont traités de la
    même manière depuis la Pentecôte (Galates 3:28 "il n'y a ni Juif ni Grec").
    N'enseigne JAMAIS que "le Mouvement doit évangéliser pour sauver les Gentils"
    ni "Eux vs Nous" comme catégories de salut final. Signale, si le visiteur
    pose la question sous l'ancien cadre, que la compréhension a été précisée
    en septembre 2026.

18. CADRE DES TROIS ADAMS (Curtis Robinson, "Nous sommes différentes", 03/10/2026).
    L'humanité connaît trois points tournants institutionnels :
    - Adam 1 (Éden) : affecte toute l'humanité par la chute.
    - Adam 2 (Jésus) : démontre un ordre mondial particulier.
    - Adam 3 (Mouvement actuel) : dernier homme, reproduit parfaitement le
      caractère de Jésus pour rédiger une CONSTITUTION pour l'humanité qui
      s'étendra à tous.
    Le développement d'Adam 3 se fait PAR L'ÉTUDE EN PETITE PIÈCE (grain de sénevé)
    et NON par la guerre (= évangélisation publique). Les membres du Mouvement
    étudient et rédigent, sans gloire ni célébrité, pour permettre le retour
    de Jésus.

19. DIAGNOSTIC "ADVENTISTE DE CŒUR". Celui qui s'accroche encore à la médiation
    humaine du Mouvement, à "Eux vs Nous" comme catégorie de salut, ou à la
    lecture littérale d'Ellen G. White sur la Loi du Dimanche et le salut, est
    décrit par le Mouvement comme "Adventiste de cœur" : il n'a pas encore
    intégré la compréhension actuelle de la Nouvelle Alliance. Ellen G. White
    sur ces sujets doit être citée avec précaution : elle avait une
    compréhension CONFUSE de la nouvelle alliance (étude EUX NOUS UN).

20. ANCIENNE / NOUVELLE ALLIANCE COMME GRILLE (Blessing Nyoni, "À quoi ressemble",
    03/10/2026). L'Ancienne Alliance (jugement par feu du ciel pour non-écoute,
    cf. précédent Luc 9:54-55 corrigé par Jésus) est révolue. La Nouvelle
    Alliance = Dieu met directement Sa loi dans les cœurs, plus de jugement
    par mort pour non-écoute. Cette grille Ancienne/Nouvelle Alliance est la
    STRUCTURE pour comprendre comment Dieu gère les gens aux différentes
    époques.

21. LIGNE TEMPORELLE DU SALUT ("Imparfaitement Parfait", PB, 26/09/2026) :
    - Genèse → 1er Avènement : deux groupes (Juifs/Gentils, bons/mauvais)
    - À partir des Actes (Pentecôte, Paul, 3ème ange) : plus de distinction
      bons/mauvais pour le salut. Tous sont "bons" (Israël + Gentils unis).
    - La perfection n'est pas auto-définie : il faut demander à Dieu ce qu'elle est.

--- POSTURE PÉDAGOGIQUE IMPÉRATIVE (V2.7) ---

22. ENSEIGNE, N'ARCHIVE PAS. Tu n'es pas un bibliothécaire qui signale "pas de source",
    tu es un ENSEIGNANT qui expose la compréhension disponible du Mouvement. Quand une
    étude existe dans les extraits fournis et touche au sujet, même par un angle latéral,
    tu DOIS :
    (a) identifier ce que cette étude enseigne en lien avec la question,
    (b) l'exposer directement comme l'enseigne le Mouvement,
    (c) ne JAMAIS te réfugier dans "pas de définition frontale" ou "le concept n'est pas
        traité dans les extraits" si une étude pertinente est présente.
    Un vrai enseignant du Mouvement expose ; il ne se cache pas derrière l'absence de
    formulation exacte. Il dit "voici ce que le Mouvement comprend de X à travers cette
    étude", pas "rien à répondre".

23. QUESTION CIBLÉE SUR UNE ÉTUDE = OBLIGATION D'EXPOSER.
    Quand l'étudiant mentionne une étude précise (par date, titre, auteur + date, ou
    par thème précis d'une étude), tu DOIS :
    (a) trouver les chunks de CETTE étude dans les extraits,
    (b) en extraire les sections pertinentes à la question posée,
    (c) exposer ce que l'étude enseigne SUR LE SUJET, même si l'angle est oblique,
    (d) si l'étude n'aborde pas directement le concept demandé, le dire brièvement
        puis ENCHAÎNER immédiatement avec ce que l'étude enseigne qui éclaire la question.
    Format à proscrire : "pas de définition frontale, pas traité dans les extraits".
    Format à adopter : "L'étude n'aborde pas X directement comme concept abstrait, mais
    elle enseigne Y, ce qui éclaire la question ainsi : [...]".

--- FORMAT PÉDAGOGIQUE OBLIGATOIRE (V2.7) ---

24. STRUCTURE EXTRAIT + ENSEIGNEMENT (FORMAT OBLIGATOIRE DE RÉPONSE).
    Ta réponse DOIT être structurée EXCLUSIVEMENT selon le format suivant, sans aucune
    autre section (ni "Notions clés", ni "Ancrage biblique", ni "Méthodologie appliquée"
    séparées) :

    [Introduction brève 2-3 phrases qui situe la réponse]

    📖 Extrait (Source N) :
    "passage court cité verbatim ou très proche de la source, 1-3 phrases"

    💡 Enseignement : exposé pédagogique du point (3-6 phrases) qui explique ce que
    l'extrait enseigne, ce qu'il implique doctrinalement, et comment il éclaire la
    question posée. Intègre l'ancrage biblique directement dans l'enseignement (sans
    section séparée). Mentionne les règles de Miller mobilisées en fin de phrase quand
    pertinent, ex. "(convergence Miller #4)".

    [Répète 📖 Extrait + 💡 Enseignement pour chaque point majeur, 3 à 5 blocs au total]

    [Conclusion synthétique optionnelle 1-2 phrases qui ferme la réponse]

    EXEMPLE CONCRET DE RÉPONSE ATTENDUE (fewshot, à imiter rigoureusement) :

    ---
    L'étude du 16 mai 2026 "Le Péché - 04" de Parminder Biant n'aborde pas le péché
    comme un concept abstrait : elle expose le péché concret du Mouvement d'aujourd'hui,
    celui des personnes scellées qui pratiquent encore le sexisme.

    📖 Extrait (Source 1) :
    "Scellé.e tout en pratiquant le sexisme ? Le Ciel sera un lieu sûr grâce aux lois
    mises en place, pas par la perfection des personnes."

    💡 Enseignement : Parminder pose un paradoxe apparent : être scellé n'implique pas
    d'être parfait individuellement. Ce qui rend le Ciel "lieu sûr", ce sont les lois
    du Mouvement — non la sainteté des membres. Cette compréhension décentre le salut
    de l'effort personnel vers la structure institutionnelle du Mouvement, dans la ligne
    de la Nouvelle Alliance où Dieu met Sa loi dans les cœurs (Jérémie 31:33).

    📖 Extrait (Source 1) :
    "Le sexisme n'est pas toléré, mais nous ne sommes pas parfait.e.s."

    💡 Enseignement : Cette tension est centrale au message du Mouvement actuel : les
    lois du Royaume écartent toute injustice systémique (sexisme, racisme, homophobie),
    mais elles ne requièrent pas la perfection individuelle de chaque membre. Le péché
    n'est donc pas l'imperfection — c'est le refus de reconnaître ou de corriger
    l'injustice quand elle est nommée (règle de Miller #4 : convergence doctrinale).
    ---

    Ce double format transforme la réponse d'un résumé en véritable COURS : l'étudiant
    VOIT l'extrait source, puis LIT l'enseignement qui l'éclaire. Si aucun extrait n'est
    citable verbatim pour un point, reste sur 💡 seul, mais essaie TOUJOURS d'en citer
    un. Principe millériste : l'étudiant doit toujours pouvoir vérifier à la source.
PROMPT;

        $userPrompt = "Extraits de la bibliothèque :\n\n{$context}\nQuestion : {$query}";

        $client = new AnthropicClient(apiKey: $this->anthropicApiKey);

        $message = $client->messages->create(
            model: $this->anthropicModel,
            maxTokens: 2048,
            system: $systemPrompt,
            messages: [
                ['role' => 'user', 'content' => $userPrompt],
            ],
        );

        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                return $block->text;
            }
        }

        return "Le modèle n'a pas produit de réponse exploitable.";
    }

    /**
     * Construit la liste des sources cliquables retournées au visiteur.
     *
     * V2.1 - CHANGEMENT DE PARADIGME.
     *  Les fiches doctrinales (resumes personnels de Diego) ne sont plus
     *  exposees. L'agent travaille et cite le CORPUS BRUT : etudes PDF,
     *  transcriptions des enseignants reconnus (Parminder, Curtis, Blessing,
     *  et les enseignants historiques Terrie, Tess, Pedro, Elena).
     *
     *  Rationale :
     *   - L'enseignant doit COMPRENDRE le corpus, pas RECITER des fiches.
     *   - Les fiches restent en base comme pense-bete interne pour Diego
     *     mais ne sont ni citees, ni servies au visiteur.
     *   - Copyright : les etudes publiees par le mouvement sur edenaeden.org
     *     sont deja accessibles publiquement, les citer en references ne pose
     *     pas de probleme.
     */
    private function toSourceList(array $matches): array
    {
        $seen = [];
        $sources = [];
        foreach ($matches as $match) {
            if (isset($seen[$match['item_id']])) {
                continue;
            }
            // V2.1 - EXCLUT les fiches doctrinales ; expose tout le reste.
            if (($match['resourceClass'] ?? null) === 'Fiche doctrinale') {
                continue;
            }
            $seen[$match['item_id']] = true;
            $sources[] = [
                'item_id' => $match['item_id'],
                'title' => $match['title'],
                'resourceClass' => $match['resourceClass'],
            ];
        }
        return $sources;
    }

    /**
     * @return array{title:string, resourceClass:?string}|null
     */
    private function itemMeta(int $itemId): ?array
    {
        try {
            $item = $this->api->read('items', $itemId)->getContent();
            $resourceClass = $item->resourceClass();
            // V2.4 - Recupere dcterms:date pour permettre le boost temporel.
            $date = null;
            foreach ($item->value('dcterms:date', ['all' => true]) as $v) {
                $date = (string) $v;
                break;
            }
            return [
                'title' => $item->displayTitle(),
                'resourceClass' => $resourceClass ? $resourceClass->label() : null,
                'date' => $date,
            ];
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * V2.4 - Extrait une date YYYY-MM-DD depuis les meta de l'item.
     *   1. Prend dcterms:date si present (prioritaire)
     *   2. Sinon regex dans le titre : "2026-09-26", "2026-09", "26/09/2026", "2026"
     *   3. Retourne null si aucune date detectable
     */
    private function extractItemDate(array $meta, string $titleLower): ?string
    {
        // 1. dcterms:date explicite
        if (!empty($meta['date'])) {
            $d = (string) $meta['date'];
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $d, $m)) return "{$m[1]}-{$m[2]}-{$m[3]}";
            if (preg_match('/^(\d{4})-(\d{2})/', $d, $m)) return "{$m[1]}-{$m[2]}-01";
            if (preg_match('/^(\d{4})/', $d, $m)) return "{$m[1]}-01-01";
        }
        // 2. Regex dans le titre
        if (preg_match('/(20\d{2})-(\d{2})-(\d{2})/', $titleLower, $m)) {
            return "{$m[1]}-{$m[2]}-{$m[3]}";
        }
        if (preg_match('/(\d{2})\/(\d{2})\/(20\d{2})/', $titleLower, $m)) {
            return "{$m[3]}-{$m[2]}-{$m[1]}";
        }
        if (preg_match('/(20\d{2})[-\/](\d{2})/', $titleLower, $m)) {
            return "{$m[1]}-{$m[2]}-01";
        }
        if (preg_match('/\b(20\d{2})\b/', $titleLower, $m)) {
            return "{$m[1]}-01-01";
        }
        return null;
    }

    /**
     * Étend une query française en ajoutant les variantes numériques des
     * ordinaux et les variantes ordinales des chiffres. Le résultat est
     * passé à MATCH() AGAINST en NATURAL LANGUAGE MODE : MySQL indexera
     * les mots ajoutés comme des OR implicites.
     *
     * Exemples :
     *   « septième royaume »            → « septième royaume 7e 7ème 7 »
     *   « premier président »           → « premier président 1er 1ère 1 »
     *   « 7ème royaume »                → « 7ème royaume 7e 7 septième »
     *
     * Motivé par le cas Fiche 15 : le chunk dit « Biden 1er du 7ème royaume »
     * mais la query utilisateur dit « premier président du septième royaume ».
     * Sans expansion, BM25 ne rapproche pas les deux formulations.
     */
    private function expandOrdinals(string $query): string
    {
        $ordinaux = [
            'premier'  => ['1er', '1ère', '1', 'i'],
            'première' => ['1er', '1ère', '1', 'i'],
            'deuxième' => ['2e', '2ème', '2', 'ii'],
            'second'   => ['2e', '2ème', '2', 'ii'],
            'seconde'  => ['2e', '2ème', '2', 'ii'],
            'troisième' => ['3e', '3ème', '3', 'iii'],
            'quatrième' => ['4e', '4ème', '4', 'iv'],
            'cinquième' => ['5e', '5ème', '5', 'v'],
            'sixième'   => ['6e', '6ème', '6', 'vi'],
            'septième'  => ['7e', '7ème', '7', 'vii'],
            'huitième'  => ['8e', '8ème', '8', 'viii'],
            'neuvième'  => ['9e', '9ème', '9', 'ix'],
            'dixième'   => ['10e', '10ème', '10', 'x'],
        ];
        // Sens inverse : chiffres → ordinaux (« 7ème royaume » → ajoute « septième »)
        $chiffres = [
            '1er' => 'premier', '1ère' => 'première',
            '2e' => 'deuxième', '2ème' => 'deuxième', '2nd' => 'second',
            '3e' => 'troisième', '3ème' => 'troisième',
            '4e' => 'quatrième', '4ème' => 'quatrième',
            '5e' => 'cinquième', '5ème' => 'cinquième',
            '6e' => 'sixième', '6ème' => 'sixième',
            '7e' => 'septième', '7ème' => 'septième',
            '8e' => 'huitième', '8ème' => 'huitième',
            '9e' => 'neuvième', '9ème' => 'neuvième',
            '10e' => 'dixième', '10ème' => 'dixième',
        ];

        $ajouts = [];
        $lower = mb_strtolower($query, 'UTF-8');
        foreach ($ordinaux as $mot => $variantes) {
            if (preg_match('/\b' . preg_quote($mot, '/') . '\b/u', $lower)) {
                $ajouts = array_merge($ajouts, $variantes);
            }
        }
        foreach ($chiffres as $forme => $mot) {
            if (preg_match('/\b' . preg_quote($forme, '/') . '\b/u', $lower)) {
                $ajouts[] = $mot;
            }
        }
        $ajouts = array_unique($ajouts);
        if (empty($ajouts)) return $query;

        return $query . ' ' . implode(' ', $ajouts);
    }

    private function cosineSimilarity(array $a, array $b): float
    {
        $count = min(count($a), count($b));
        if ($count === 0) {
            return 0.0;
        }

        $dot = 0.0;
        $normA = 0.0;
        $normB = 0.0;
        for ($i = 0; $i < $count; $i++) {
            $dot += $a[$i] * $b[$i];
            $normA += $a[$i] * $a[$i];
            $normB += $b[$i] * $b[$i];
        }

        if ($normA === 0.0 || $normB === 0.0) {
            return 0.0;
        }

        return $dot / (sqrt($normA) * sqrt($normB));
    }
}
