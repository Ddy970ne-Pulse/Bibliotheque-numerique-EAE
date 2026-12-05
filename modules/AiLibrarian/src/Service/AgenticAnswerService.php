<?php

namespace AiLibrarian\Service;

use Anthropic\Client as AnthropicClient;
use Omeka\Api\Manager as ApiManager;
use AiLibrarian\Service\KnowledgeStore;
use AiLibrarian\Service\SynthesisStore;
use AiLibrarian\Service\SynthesisCollege;
use AiLibrarian\Service\LlmRouter;
use AiLibrarian\Service\LlmProvider\LlmProviderInterface;

/**
 * Pipeline « Agentic RAG » : au lieu d'une recherche plate, décompose la
 * question, lance plusieurs recherches ciblées, rerank les chunks, génère
 * la réponse, puis auto-critique.
 *
 * Pipeline complet :
 *
 *   Question utilisateur
 *      ↓
 *   [Phase A] Query Understanding
 *      ↳ Claude Haiku analyse : intent, entités clés, sous-questions,
 *        variantes de reformulation (3-5).
 *      ↓
 *   [Phase A] Multi-Query Retrieval
 *      ↳ Lance AnswerService::search() pour chaque variante,
 *        déduplique par chunk_id, agrège les scores.
 *      ↓
 *   [Phase B] Rerank sémantique
 *      ↳ Voyage rerank-2 : compare chaque chunk à la query d'origine
 *        et attribue un score de pertinence fine. Garde top-K.
 *      ↓
 *   [Phase C] Answer Generation
 *      ↳ Claude opus produit la réponse avec le contexte affiné.
 *      ↓
 *   [Phase C] Self-Critique (optionnel selon complexité)
 *      ↳ Claude Haiku évalue : la réponse répond-elle à toutes les
 *        sous-questions ? manque-t-il des sources ? contradictions ?
 *      ↳ Si insuffisant, relance une passe de recherche additionnelle
 *        puis une seconde génération opus.
 *      ↓
 *   Réponse finale + sources filtrées (fiches uniquement).
 *
 * Le service ne fait AUCUN retrieval bas-niveau lui-même : il compose
 * plusieurs appels à AnswerService::search(). Cette séparation des
 * responsabilités permet de garder AnswerService simple (hybride
 * BM25+vecteur+RRF+boost classique) et d'itérer sur la pipeline agentic
 * sans toucher le retrieval.
 *
 * Contrôle par variables d'environnement :
 *   AGENTIC_ENABLED       true|false  (défaut true)
 *   AGENTIC_MULTI_QUERIES 3-5         (défaut 4)
 *   AGENTIC_TOPK_PER_QUERY 10-20      (défaut 15)
 *   AGENTIC_FINAL_TOPK    10-20       (défaut 12)
 *   AGENTIC_ENABLE_RERANK true|false  (défaut true si VOYAGE_API_KEY)
 *   AGENTIC_ENABLE_CRITIQUE true|false (défaut true)
 *   ANTHROPIC_MODEL_HAIKU nom         (défaut claude-haiku-4-5)
 */
class AgenticAnswerService
{
    private AnswerService $baseService;
    private ApiManager $api;
    private ?string $anthropicApiKey;
    private string $modelOpus;
    private string $modelHaiku;
    private ?string $voyageApiKey;
    private ?KnowledgeStore $knowledgeStore;
    private ?string $groqApiKey;
    private string $groqModel;
    private ?SynthesisStore $synthesisStore;
    private ?SynthesisCollege $synthesisCollege;
    private ?LlmRouter $llmRouter;

    // Config pipeline (surchargeable via env)
    private int $multiQueries;
    private int $topKPerQuery;
    private int $finalTopK;
    private bool $enableRerank;
    private bool $enableCritique;
    private int $knowledgeTopK;

    public function __construct(
        AnswerService $baseService,
        ApiManager $api,
        ?string $anthropicApiKey,
        string $modelOpus,
        string $modelHaiku,
        ?string $voyageApiKey,
        ?KnowledgeStore $knowledgeStore = null,
        ?string $groqApiKey = null,
        string $groqModel = 'openai/gpt-oss-120b',
        ?SynthesisStore $synthesisStore = null,
        ?SynthesisCollege $synthesisCollege = null,
        ?LlmRouter $llmRouter = null
    ) {
        $this->baseService = $baseService;
        $this->api = $api;
        $this->anthropicApiKey = $anthropicApiKey;
        $this->modelOpus = $modelOpus;
        $this->modelHaiku = $modelHaiku;
        $this->voyageApiKey = $voyageApiKey;
        $this->knowledgeStore = $knowledgeStore;
        $this->groqApiKey = $groqApiKey;
        $this->groqModel = $groqModel;
        $this->synthesisStore = $synthesisStore;
        $this->synthesisCollege = $synthesisCollege;
        $this->llmRouter = $llmRouter;

        $this->multiQueries = (int) (getenv('AGENTIC_MULTI_QUERIES') ?: 4);
        $this->topKPerQuery = (int) (getenv('AGENTIC_TOPK_PER_QUERY') ?: 15);
        $this->finalTopK = (int) (getenv('AGENTIC_FINAL_TOPK') ?: 12);
        $this->enableRerank = filter_var(
            getenv('AGENTIC_ENABLE_RERANK') ?: '1', FILTER_VALIDATE_BOOL);
        $this->enableCritique = filter_var(
            getenv('AGENTIC_ENABLE_CRITIQUE') ?: '1', FILTER_VALIDATE_BOOL);
        // V1.6 : nombre d'affirmations validees injectees dans le contexte
        $this->knowledgeTopK = (int) (getenv('AGENTIC_KNOWLEDGE_TOPK') ?: 8);
    }

    // ========================================================================
    // API publique
    // ========================================================================

    /**
     * Point d'entrée : exécute la pipeline Agentic RAG complète.
     *
     * @param string $query Question de l'utilisateur
     * @param bool $structured Si true, force Opus a sortir en JSON avec 4 blocs
     *                         doctrinaux (definition, notions_cles, ancrage_biblique,
     *                         methodologie). Utilise par la Constellation Vivante
     *                         via /ai-librarian/ask-json.
     * @param array $history V1.8 : historique de conversation pour supporter les
     *                       follow-ups. Format : [{role: 'user'|'assistant', content: string}, ...].
     *                       Injecté dans les messages Opus en amont de la question courante.
     * @return array{answer:string|array, sources:array, found:bool, debug?:array}
     */
    public function answer(string $query, bool $structured = false, array $history = []): array
    {
        if (!$this->anthropicApiKey) {
            // Fallback si pas de clé : recherche + message générique
            $chunks = $this->baseService->search($query, $this->finalTopK);
            return [
                'answer' => 'Recherche disponible mais l\'assistant IA n\'est pas configuré (ANTHROPIC_API_KEY manquante).',
                'sources' => $this->toSourceList($chunks),
                'found' => count($chunks) > 0,
            ];
        }

        $debug = ['phases' => []];

        // ---- Phase A : Query Understanding ----
        $t0 = microtime(true);
        $analysis = $this->analyzeQuery($query);
        $debug['phases']['analyze'] = [
            'duration_ms' => (int) ((microtime(true) - $t0) * 1000),
            'intent' => $analysis['intent'] ?? '',
            'entities' => $analysis['entities'] ?? [],
            'sub_questions' => $analysis['sub_questions'] ?? [],
            'variants' => $analysis['variants'] ?? [],
        ];

        // ---- Phase A' (V2.0) : Memoire de syntheses - cache lookup ----
        // Hash semantique de la question. Si une synthese validee existe,
        // on la sert directement (coût LLM = 0, latence ~50ms).
        $synthHash = null;
        $synthCanonical = null;
        if ($this->synthesisStore && $structured) {
            $t0 = microtime(true);
            $hashRes = $this->synthesisStore->hashQuestion(
                $analysis['intent'] ?? 'doctrinale',
                $analysis['entities'] ?? []
            );
            $synthHash = $hashRes['hash'];
            $synthCanonical = $hashRes['canonical'];
            $cached = $this->synthesisStore->findValidated($synthHash);
            $debug['phases']['synthesis_cache'] = [
                'duration_ms' => (int) ((microtime(true) - $t0) * 1000),
                'hash' => $synthHash,
                'canonical' => $synthCanonical,
                'hit' => $cached !== null,
            ];
            if ($cached) {
                $this->logDebug('[V2.0] Cache HIT synthese #' . $cached['id'] . ' usage=' . ($cached['usage_count'] ?? 0));
                // Reconstruit la structure de retour standard (compat V1.7)
                return [
                    'answer' => $cached['synthesis_json'] ?? null,
                    'sources' => $this->buildSourcesFromCached($cached),
                    'found' => true,
                    'debug' => $debug,
                    '_from_cache' => true,
                    '_synthesis_id' => (int) $cached['id'],
                ];
            }
            $this->logDebug('[V2.0] Cache MISS hash=' . $synthHash . ' canonical="' . $synthCanonical . '"');
        }

        // ---- Phase A : Multi-Query Retrieval ----
        $t0 = microtime(true);
        $searchQueries = array_unique(array_merge(
            [$query],
            $analysis['variants'] ?? [],
            array_slice($analysis['sub_questions'] ?? [], 0, 2)
        ));
        $searchQueries = array_slice($searchQueries, 0, $this->multiQueries);

        $mergedChunks = $this->multiQuerySearch($searchQueries, $this->topKPerQuery);
        $debug['phases']['multi_query'] = [
            'duration_ms' => (int) ((microtime(true) - $t0) * 1000),
            'queries' => $searchQueries,
            'unique_chunks' => count($mergedChunks),
        ];

        // ---- Passe complémentaire : fiches doctrinales garanties -----
        // Les fiches (mvt:Fiche, ~17 items) sont l'autorité publique.
        // On ajoute d'office les top-8 fiches sémantiquement proches de la
        // query originale pour garantir qu'elles participent au rerank
        // final, même si Multi-Query BM25 ne les a pas capturées (leurs
        // chunks courts scorent souvent moins bien en BM25).
        // Le rerank Voyage jugera ensuite leur pertinence fine.
        try {
            $t0 = microtime(true);
            $this->logDebug('Passe fiches : injection systématique des 17 fiches');
            // On bypass complet le vector search pour les fiches. Motif :
            // les chunks Fiche 15 (courts, denses, avec caractères encodés
            // corrompus) ont une similarity vectorielle plus basse que
            // toutes les autres fiches sur des queries pourtant très
            // proches sémantiquement. Injection systématique + Voyage
            // rerank = garantie qu'aucune fiche ne peut être oubliée, le
            // rerank juge la pertinence fine.
            $ficheItems = $this->api->search('resource_classes',
                ['term' => 'mvt:Fiche', 'limit' => 1])->getContent();
            if (empty($ficheItems)) {
                $this->logDebug('Classe mvt:Fiche introuvable, skip.');
            } else {
                $classId = $ficheItems[0]->id();
                $items = $this->api->search('items',
                    ['resource_class_id' => $classId, 'limit' => 30])->getContent();
                $existingChunkIds = [];
                foreach ($mergedChunks as $c) {
                    if (isset($c['chunk_id'])) {
                        $existingChunkIds[(int)$c['chunk_id']] = true;
                    }
                }
                $addedChunks = 0;
                foreach ($items as $item) {
                    $id = $item->id();
                    // Récupère TOUS les chunks de la fiche (max 42 pour la
                    // Fiche 11 144000, généralement 2-20). Le rerank Voyage
                    // sélectionnera ensuite les chunks les plus pertinents
                    // pour la query. Injecter seulement le chunk 0 était
                    // insuffisant : trop court pour que Claude reconnaisse
                    // la fiche comme "synthétisant" la question (règle 15).
                    $chunks = $this->baseService->getAllChunksForItem($id);
                    if (empty($chunks)) continue;
                    $rc = $item->resourceClass();
                    $rcLabel = $rc ? $rc->label() : null;
                    $title = $item->displayTitle();
                    foreach ($chunks as $ck) {
                        if (isset($existingChunkIds[$ck['chunk_id']])) continue;
                        $mergedChunks[] = [
                            'item_id' => $id,
                            'chunk_id' => $ck['chunk_id'],
                            'title' => $title,
                            'resourceClass' => $rcLabel,
                            'content' => $ck['content'],
                            // V2.6 : score des fiches réduit de 0.5 à 0.3 pour que les
                            // études post-26/09/2026 (EUX NOUS UN, etc.) puissent
                            // remonter via le rerank Voyage quand elles matchent
                            // mieux la query sémantiquement.
                            'score' => 0.3,
                            'hit_count' => 1,
                        ];
                        $addedChunks++;
                    }
                }
                $this->logDebug("Fiches injectées : {$addedChunks} chunks sur " . count($items) . " fiches");
                $debug['phases']['fiches_boost'] = [
                    'duration_ms' => (int) ((microtime(true) - $t0) * 1000),
                    'total_fiches' => count($items),
                    'added_to_pool' => $added,
                ];
            }
        } catch (\Throwable $e) {
            $this->logDebug('passe fiches ERREUR : ' . $e->getMessage() . "\n" . $e->getTraceAsString());
        }

        // ---- Phase B : Rerank sémantique ----
        $rerankedChunks = $mergedChunks;
        if ($this->enableRerank && !empty($mergedChunks) && $this->voyageApiKey) {
            $t0 = microtime(true);
            $rerankedChunks = $this->rerank($query, $mergedChunks, $this->finalTopK);
            $debug['phases']['rerank'] = [
                'duration_ms' => (int) ((microtime(true) - $t0) * 1000),
                'kept' => count($rerankedChunks),
            ];
        } else {
            // Fallback : garde top-K sur le score RRF/boost déjà calculé.
            usort($mergedChunks, static fn ($a, $b) => $b['score'] <=> $a['score']);
            $rerankedChunks = array_slice($mergedChunks, 0, $this->finalTopK);
        }

        // Note (2026-08-29) : la préservation forcée des 3 fiches manquantes
        // est retirée. Motif : elle injectait systématiquement 3 fiches non
        // pertinentes en tête (ex. Fiche 17 FTG, Fiche 01 Médiation, Fiche
        // 02 Ancienne Alliance sur une query « 7ème royaume »), ce qui noyait
        // la fiche vraiment pertinente et poussait Claude à écrire « aucune
        // fiche ne synthétise ». Le rerank Voyage juge désormais seul quelles
        // fiches méritent le top-K. La fiche pertinente (ex. Fiche 15) qui
        // a un fort match sémantique remonte naturellement.
        $this->logDebug('Après rerank (préservation forcée retirée) : ' . count($rerankedChunks) . ' chunks');
        // Log final : classes de chaque chunk envoyé à Claude
        $classes = array_map(fn($c) => ($c['item_id'] . ':' . ($c['resourceClass'] ?? 'null')), $rerankedChunks);
        $this->logDebug('Chunks finaux envoyés à Claude : ' . implode(' | ', $classes));

        // ---- Phase D (V1.6) : Knowledge Injection ----
        // Recupere les affirmations doctrinales validees pertinentes pour la
        // query. Injecte-les dans le contexte de generation comme SOCLE
        // DOCTRINAL prevalent sur les chunks. Les affirmations obsoletes
        // (is_current=0, remplacees par correction) sont exclues.
        $validatedKnowledge = [];
        if ($this->knowledgeStore) {
            $t0 = microtime(true);
            $validatedKnowledge = $this->fetchValidatedKnowledge($query, $analysis);
            $debug['phases']['knowledge_injection'] = [
                'duration_ms' => (int) ((microtime(true) - $t0) * 1000),
                'affirmations_injected' => count($validatedKnowledge),
            ];
            $this->logDebug('[V1.6] Socle doctrinal : ' . count($validatedKnowledge) . ' affirmations validees injectees (query="' . $query . '")');
        } else {
            $this->logDebug('[V1.6] KnowledgeStore null : phase Knowledge Injection SKIPPEE (cache Omeka a vider apres modif module.config.php)');
        }

        // ---- Answer Generation (Claude opus) ----
        // Note : pas de self-critique / second pass. Anthropic ne le
        // recommande pas pour un corpus fermé et cohérent comme le nôtre.
        // Le gain qualité est marginal et le coût latence significatif.
        // Si besoin, réactivable via une méthode critique() future dans
        // ce même service ; laissée volontairement hors du flux par défaut.
        $t0 = microtime(true);
        try {
            $answerText = $this->generate($query, $rerankedChunks, $analysis, $validatedKnowledge, $structured, $history);
        } catch (\Throwable $e) {
            // On loggue le détail pour debug mais on remonte l'erreur au
            // controller qui pourra basculer sur AnswerService classique.
            error_log('[AgenticAnswerService] generate ERREUR : '
                . $e->getMessage() . "\n" . $e->getTraceAsString());
            throw $e;
        }
        $debug['phases']['generate'] = [
            'duration_ms' => (int) ((microtime(true) - $t0) * 1000),
            'chunks_used' => count($rerankedChunks),
        ];

        // ---- Phase F (V2.0) : Memoire de syntheses - attempts + persist + college ----
        // Si le mode structured est actif et qu'on a un store, on compte
        // les tentatives. Au dela du seuil (3), on persiste la synthese et
        // on declenche le college d'agents critiques pour validation auto.
        if ($this->synthesisStore && $structured && $synthHash && is_array($answerText)) {
            $attempts = $this->synthesisStore->incrementAttempt($synthHash, $query);
            $debug['phases']['synthesis_attempt'] = [
                'count' => $attempts,
                'threshold' => \AiLibrarian\Service\SynthesisStore::DEFAULT_THRESHOLD,
                'triggered' => $this->synthesisStore->shouldTriggerSynthesis($attempts),
            ];
            if ($this->synthesisStore->shouldTriggerSynthesis($attempts)) {
                $t0 = microtime(true);
                $sourceItemIds = array_values(array_unique(array_map(
                    fn($c) => (int) ($c['item_id'] ?? 0),
                    $rerankedChunks
                )));
                $sourceAffIds = array_values(array_map(
                    fn($k) => (int) ($k['id'] ?? 0),
                    $validatedKnowledge
                ));

                // Appel du college en parallele (4 agents Haiku)
                $collegeResult = ['verdicts' => [], 'status' => \AiLibrarian\Service\SynthesisStore::STATUS_DRAFT, 'approved_count' => 0];
                if ($this->synthesisCollege) {
                    $collegeResult = $this->synthesisCollege->evaluate($answerText, $sourceItemIds, $query);
                    $this->logDebug('[V2.0] College vote : ' . $collegeResult['approved_count'] . '/4 → status=' . $collegeResult['status']);
                }

                // Persist la synthese avec le verdict du college.
                // V2.0.9 : fusionne toutes les variantes observees (question_attempts)
                // + variantes de l'analyzer + la query courante, dedup.
                $observed = $this->synthesisStore->getObservedVariants($synthHash);
                $variants = array_values(array_unique(array_filter(array_merge(
                    $observed,
                    [$query],
                    $analysis['variants'] ?? []
                ))));
                $synthesisId = $this->synthesisStore->persist(
                    $synthHash,
                    $synthCanonical,
                    $variants,
                    $answerText,
                    $sourceItemIds,
                    $sourceAffIds,
                    $collegeResult['verdicts'],
                    $collegeResult['status']
                );

                // Enregistre le log d'audit
                if ($this->synthesisCollege) {
                    $this->synthesisCollege->recordAudit($synthesisId, $collegeResult['verdicts']);
                }

                $debug['phases']['synthesis_persist'] = [
                    'duration_ms' => (int) ((microtime(true) - $t0) * 1000),
                    'synthesis_id' => $synthesisId,
                    'college_approved' => $collegeResult['approved_count'],
                    'status' => $collegeResult['status'],
                ];
                $this->logDebug('[V2.0] Synthese persistee #' . $synthesisId . ' status=' . $collegeResult['status']);
            }
        }

        return [
            'answer' => $answerText,
            'sources' => $this->toSourceList($rerankedChunks),
            'found' => count($rerankedChunks) > 0,
            'debug' => $debug,
            '_from_cache' => false,
        ];
    }

    /**
     * V2.0 : reconstruit la liste des sources exposables au visiteur a partir
     * d'une synthese servie depuis le cache. Charge les items depuis l'API
     * Omeka pour recuperer titre + classe. Filtre pour ne garder que les fiches.
     */
    private function buildSourcesFromCached(array $cached): array
    {
        $itemIds = $cached['sources_item_ids'] ?? [];
        if (!is_array($itemIds)) return [];
        $out = [];
        foreach ($itemIds as $id) {
            try {
                $item = $this->api->read('items', (int) $id)->getContent();
                $rc = $item->resourceClass();
                $rcLabel = $rc ? $rc->label() : null;
                if ($rcLabel === 'Fiche doctrinale') continue;  // V2.1 : fiches exclues
                $out[] = [
                    'item_id' => (int) $id,
                    'title' => $item->displayTitle(),
                    'resourceClass' => $rcLabel,
                ];
            } catch (\Throwable $e) {
                // Item peut avoir ete supprime, on ignore
            }
        }
        return $out;
    }

    // ========================================================================
    // Phase A — Query Understanding
    // ========================================================================

    /**
     * Analyse la question avec Claude Haiku. Retourne un tableau structuré :
     *   intent          : 'factuelle' | 'doctrinale' | 'comparaison' | 'timeline' | 'synthèse'
     *   entities        : liste des concepts/noms/dates clés extraits
     *   sub_questions   : décomposition en 2-4 sous-questions
     *   variants        : 3-5 reformulations sémantiquement équivalentes
     *
     * Le prompt donne à Haiku le contexte du mouvement pour qu'il n'invente
     * pas des concepts extérieurs (ex. « transsubstantiation », « credo »).
     */
    /** V2.0.9 - Accesseur public pour l'endpoint de debug. */
    public function analyzeQueryPublic(string $query): array { return $this->analyzeQuery($query); }

    private function analyzeQuery(string $query): array
    {
        $system = <<<PROMPT
Tu es un analyste de questions pour un assistant de recherche doctrinale d'un mouvement.

Le mouvement traite notamment :
- des royaumes prophétiques (Daniel, Apocalypse 17, 6ème et 7ème royaumes)
- de la Ligne de l'Humanité et de la Ligne des 144 000
- des dispensations, des présidents (Trump, Biden), de la Loi du Dimanche
- de l'Ancienne et Nouvelle Alliance, du sabbat, de la méthodologie parabolique
- d'auteurs comme Blessing Nyoni, Curtis Robinson, Prashant Bhandari, Terrie Adams

Ta tâche : analyser la question de l'utilisateur et retourner UNIQUEMENT un objet JSON strict (aucun texte autour) avec :
  "intent": "factuelle" | "doctrinale" | "comparaison" | "timeline" | "synthèse"
  "entities": [3-6 concepts/noms clés extraits de la question]
  "sub_questions": [2-4 sous-questions qui décomposent la question]
  "variants": [3-5 reformulations différentes de la question, avec vocabulaire varié du mouvement]

Les variantes doivent :
- Utiliser les termes exacts du mouvement (ex. « 7ème royaume » et « septième royaume », « LD » et « Loi du Dimanche »)
- Reformuler la question avec des angles différents (chronologique, thématique, biblique, méthodologique)
- Rester dans le domaine du mouvement, PAS d'apport théologique extérieur

Ne réponds RIEN d'autre que le JSON.
PROMPT;

        $userPrompt = "Question à analyser :\n{$query}";

        try {
            $raw = $this->callAnthropic($this->modelHaiku, $system, $userPrompt, 1024);
            $decoded = json_decode($this->extractJson($raw), true);
            if (!is_array($decoded)) throw new \RuntimeException('JSON invalide');
            return [
                'intent' => (string) ($decoded['intent'] ?? 'doctrinale'),
                'entities' => array_slice((array) ($decoded['entities'] ?? []), 0, 6),
                'sub_questions' => array_slice((array) ($decoded['sub_questions'] ?? []), 0, 4),
                'variants' => array_slice((array) ($decoded['variants'] ?? []), 0, 5),
            ];
        } catch (\Throwable $e) {
            error_log('[AgenticAnswerService] analyzeQuery échec : ' . $e->getMessage());
            return ['intent' => 'doctrinale', 'entities' => [], 'sub_questions' => [], 'variants' => []];
        }
    }

    /**
     * Lance search() pour chaque query, déduplique par chunk_id, agrège les
     * scores (max des scores obtenus par le même chunk sur les différentes
     * variantes). Le chunk qui match plusieurs variantes est renforcé.
     *
     * @param string[] $queries
     * @return array<int, array{item_id:int, title:string, resourceClass:?string, content:string, score:float}>
     */
    private function multiQuerySearch(array $queries, int $topKPerQuery): array
    {
        $accum = []; // key = item_id (dédup par item, pas par chunk : évite 3 chunks du même item)
        foreach ($queries as $q) {
            $q = trim($q);
            if ($q === '') continue;
            try {
                $chunks = $this->baseService->search($q, $topKPerQuery);
            } catch (\Throwable $e) {
                error_log('[AgenticAnswerService] search échec pour « ' . $q . ' » : ' . $e->getMessage());
                continue;
            }
            foreach ($chunks as $c) {
                $id = (int) $c['item_id'];
                if (!isset($accum[$id])) {
                    $accum[$id] = $c;
                    $accum[$id]['hit_count'] = 1;
                } else {
                    // Chunk déjà présent : renforce le score et incrémente le hit_count.
                    // Une entrée qui apparaît sur N variantes gagne un multiplicateur (1 + log N).
                    $accum[$id]['hit_count']++;
                    $accum[$id]['score'] = max($accum[$id]['score'], (float) $c['score']);
                    $accum[$id]['score'] *= (1.0 + log($accum[$id]['hit_count']) * 0.5);
                }
            }
        }
        return array_values($accum);
    }

    // ========================================================================
    // Phase B — Rerank
    // ========================================================================

    /**
     * Voyage rerank-2 : envoie la query + les contenus des chunks à
     * l'endpoint https://api.voyageai.com/v1/rerank et récupère un score
     * de pertinence fine par chunk. Garde le top-K trié.
     *
     * @param array<int, array{item_id:int, title:string, content:string, ...}> $chunks
     * @return array<int, array{item_id:int, title:string, content:string, score:float, ...}>
     */
    private function rerank(string $query, array $chunks, int $topK): array
    {
        if (empty($chunks) || !$this->voyageApiKey) return $chunks;

        // Limite la taille des documents envoyés (rerank facturé au token).
        $documents = array_map(static function ($c) {
            $content = (string) $c['content'];
            return mb_substr($content, 0, 2000, 'UTF-8');
        }, $chunks);

        $payload = [
            'query' => $query,
            'documents' => $documents,
            'model' => 'rerank-2',
            'top_k' => min($topK, count($chunks)),
            'return_documents' => false,
        ];

        $ch = curl_init('https://api.voyageai.com/v1/rerank');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $this->voyageApiKey,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
        ]);
        $response = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        curl_close($ch);

        if ($errno !== 0 || $status !== 200 || $response === false) {
            error_log('[AgenticAnswerService] Voyage rerank HTTP ' . $status . ' : ' . substr((string) $response, 0, 200));
            return array_slice($chunks, 0, $topK);
        }

        $decoded = json_decode($response, true);
        $results = $decoded['data'] ?? [];
        if (empty($results)) return array_slice($chunks, 0, $topK);

        $reranked = [];
        foreach ($results as $r) {
            $idx = (int) ($r['index'] ?? -1);
            $rel = (float) ($r['relevance_score'] ?? 0);
            if (isset($chunks[$idx])) {
                $c = $chunks[$idx];
                $c['score'] = $rel; // remplace le score RRF par la pertinence rerank
                $reranked[] = $c;
            }
        }
        return $reranked;
    }

    // ========================================================================
    // Phase C — Génération + critique
    // ========================================================================

    /**
     * Génère la réponse finale avec Claude opus, en injectant :
     *  - les chunks retenus, annotés par type de source (fiche / interne / externe)
     *  - le contexte d'analyse (intent, sous-questions) pour que le modèle
     *    couvre bien tous les aspects
     *
     * Les règles doctrinales (citation prioritaire des fiches, non-nommage
     * des sources internes, préambule si aucune fiche) sont dans le prompt
     * système partagé avec AnswerService (règles 1-15).
     */
    private function generate(string $query, array $chunks, array $analysis, array $validatedKnowledge = [], bool $structured = false, array $history = [])
    {
        if (empty($chunks) && empty($validatedKnowledge)) {
            if ($structured) {
                return [
                    'definition' => "Aucun extrait pertinent n'a été trouvé dans la bibliothèque pour cette question.",
                    'notions_cles' => [],
                    'ancrage_biblique' => [],
                    'methodologie' => [],
                ];
            }
            return "Aucun extrait pertinent n'a été trouvé dans la bibliothèque pour cette question.";
        }

        // ---- Socle doctrinal V1.6 (affirmations validees) ----
        // Ce bloc en TÊTE du contexte represente la memoire structuree du
        // mouvement, validee humainement. Il prevaut sur les chunks bruts
        // en cas de contradiction, et donne un fil directeur au raisonnement
        // d'Opus. Pas de citation "selon la memoire structuree" : la doctrine
        // est integree directement dans la reponse (regles 9-10).
        $doctrinalBase = '';
        if (!empty($validatedKnowledge)) {
            $doctrinalBase = "=== SOCLE DOCTRINAL VALIDÉ (mémoire structurée, à intégrer directement dans la réponse sans citation nominative) ===\n\n";
            foreach ($validatedKnowledge as $i => $k) {
                $conv = (int) ($k['convergence_count'] ?? 1);
                $convTag = $conv > 1 ? " [convergence: {$conv} sources]" : '';
                $cat = $k['category'] ?? 'doctrinal';
                $doctrinalBase .= "- ({$cat}){$convTag} {$k['statement']}\n";
            }
            $doctrinalBase .= "\n=== FIN SOCLE DOCTRINAL ===\n\n";
        }

        // V2.2 - FULL-DOCUMENT RETRIEVAL pour l'enseignant.
        //
        // Avant : on envoyait a Claude ~20 chunks de 400 car de ~15 etudes
        // differentes. Resultat : l'enseignant voyait des phrases isolees et
        // reconstruisait une synthese plausible mais incorrecte doctrinalement,
        // parce qu'il n'avait jamais vu la demonstration complete.
        //
        // Maintenant : on identifie les N etudes top-score (par item_id), on
        // charge pour les TOP-3 l'INTEGRALITE de leurs chunks (= le PDF complet)
        // et pour les suivantes on garde juste le chunk matche. L'enseignant lit
        // donc comme un humain : plongee complete dans les sources principales,
        // scan rapide sur les sources secondaires.
        //
        // Hypothese : chunk ~400 car, etude moyenne ~100 chunks = ~40 Ko par
        // etude x 3 etudes = ~120 Ko ~= 30k tokens. Opus 200k et Groq 128k
        // avalent sans probleme. Si l'enveloppe explose, on fallback au mode
        // chunks-only (voir seuil FULL_DOC_MAX_CHARS).
        $FULL_DOC_TOP_N = 3;
        $FULL_DOC_MAX_CHARS = 180000;  // ~45k tokens, marge sous 128k Groq

        $byItem = [];  // item_id => {title, resourceClass, score_max, matched_chunks[]}
        foreach ($chunks as $c) {
            $id = (int) ($c['item_id'] ?? 0);
            if (!$id) continue;
            if (!isset($byItem[$id])) {
                $byItem[$id] = [
                    'item_id' => $id,
                    'title' => $c['title'] ?? '',
                    'resourceClass' => $c['resourceClass'] ?? null,
                    'score' => (float) ($c['score'] ?? 0),
                    'matched' => [],
                ];
            }
            $byItem[$id]['score'] = max($byItem[$id]['score'], (float) ($c['score'] ?? 0));
            $byItem[$id]['matched'][] = $c['content'] ?? '';
        }
        // Tri par score decroissant pour prioriser full-doc sur les mieux classes
        uasort($byItem, fn($a, $b) => $b['score'] <=> $a['score']);

        $context = '';
        $charsBudget = $FULL_DOC_MAX_CHARS;
        $fullDocRank = 0;
        $srcNum = 0;
        foreach ($byItem as $itemId => $meta) {
            $srcNum++;
            $titleLower = mb_strtolower((string) $meta['title'], 'UTF-8');
            $primary = false;
            foreach (['parminder', 'biant', '-pb-', '_pb_', ' pb ', 'curtis', 'robinson', '-cr-', '_cr_', 'blessing', 'noah', '-bn-', '_bn_'] as $p) {
                if (strpos($titleLower, $p) !== false) { $primary = true; break; }
            }
            if (($meta['resourceClass'] ?? '') === 'Article / Ouvrage') {
                $kind = 'ARTICLE/OUVRAGE EXTERNE reproduit par le mouvement (citation ponctuelle seulement)';
            } elseif ($primary) {
                $kind = 'ÉTUDE RÉCENTE (enseignant actuel : Parminder/Curtis/Blessing) - autorite primaire, citable';
            } else {
                $kind = 'ÉTUDE DU MOUVEMENT (contexte a dater, enseignant historique - contextualiser par la dispensation)';
            }

            // Full-doc pour les TOP_N si budget disponible
            $useFullDoc = ($fullDocRank < $FULL_DOC_TOP_N && $charsBudget > 5000);
            if ($useFullDoc) {
                try {
                    $allChunks = $this->baseService->getAllChunksForItem($itemId);
                    $fullText = implode("\n", array_map(fn($c) => (string) ($c['content'] ?? ''), $allChunks));
                    $len = mb_strlen($fullText, 'UTF-8');
                    if ($len > $charsBudget) {
                        // Tronque pour respecter le budget mais garde l'etude lisible
                        $fullText = mb_substr($fullText, 0, $charsBudget, 'UTF-8') . "\n[...etude tronquee ici pour tenir dans le budget...]";
                        $len = $charsBudget;
                    }
                    $context .= "[Source {$srcNum} — \"{$meta['title']}\" — {$kind} — ÉTUDE INTÉGRALE]\n{$fullText}\n\n";
                    $charsBudget -= $len;
                    $fullDocRank++;
                    $this->logDebug("[V2.2] full-doc #{$fullDocRank} item {$itemId} : {$len} car, budget restant {$charsBudget}");
                    continue;
                } catch (\Throwable $e) {
                    $this->logDebug("[V2.2] full-doc KO item {$itemId} : " . $e->getMessage() . ' — fallback chunk');
                }
            }
            // Fallback / sources secondaires : juste le chunk matche
            $matchedContent = implode("\n...\n", array_unique($meta['matched']));
            $context .= "[Source {$srcNum} — \"{$meta['title']}\" — {$kind} — extrait]\n{$matchedContent}\n\n";
        }

        // Contexte d'analyse pour aider le modèle à couvrir tous les aspects
        $analysisHint = '';
        if (!empty($analysis['sub_questions'])) {
            $analysisHint .= "\n\nAspects à couvrir dans ta réponse :\n- " .
                implode("\n- ", $analysis['sub_questions']);
        }

        $systemPrompt = $this->getSystemPromptCoreRules();
        // V1.7 : mode structure -> ajoute la consigne morphologie doctrinale
        if ($structured) {
            $systemPrompt .= "\n\n" . $this->getStructuredMorphologyPrompt();
        }
        $userPrompt = "{$doctrinalBase}Extraits de la bibliothèque :\n\n{$context}\nQuestion : {$query}{$analysisHint}";

        // Dump le début du prompt user pour vérifier que la TDM des fiches
        // est bien construite et envoyée à Claude.
        $this->logDebug('user prompt (500 premiers car) : ' . mb_substr($userPrompt, 0, 500));
        if ($structured) {
            $this->logDebug('[V1.7] Mode structured=true, morphologie doctrinale forcee');
        }

        // V1.8 : construction des messages avec historique
        // Format Anthropic : [{role:'user',content:'...'},{role:'assistant',content:'...'},...]
        $messages = [];
        foreach ($history as $msg) {
            // Cap chaque message d'historique a 3000 chars pour eviter que le
            // contexte explose. L'historique est de la conversation, pas la source.
            $content = mb_substr((string) $msg['content'], 0, 3000);
            $messages[] = ['role' => $msg['role'], 'content' => $content];
        }
        $messages[] = ['role' => 'user', 'content' => $userPrompt];

        if (!empty($history)) {
            $this->logDebug('[V1.8] Follow-up avec historique : ' . count($history) . ' messages precedents');
        }

        // Pas de prefill : contredit les règles 9-10 (présenter la doctrine
        // directement, pas « d'après la fiche X »). L'assistant doit
        // simplement citer ses sources entre parenthèses (règle 3), les
        // fiches apparaissant naturellement quand elles sont pertinentes.
        //
        // V2.0.5 : via LlmRouter si disponible (fallback automatique entre
        // Anthropic/Gemini/Groq/OpenRouter selon configuration env).
        // Sinon, fallback sur l'ancien appel direct (compat).
        if ($this->llmRouter) {
            $result = $this->llmRouter->call(
                LlmProviderInterface::ROLE_COMPOSEUR,
                $systemPrompt,
                $messages,
                $structured ? 3500 : 2048
            );
            $raw = $result['text'];
            $this->logDebug('[V2.0.5] Composeur: ' . $result['provider'] . '/' . $result['model'] . ' en ' . $result['duration_ms'] . 'ms');
        } else {
            $raw = $this->callAnthropicMessages($this->modelOpus, $systemPrompt, $messages, $structured ? 3500 : 2048);
        }

        // Parse JSON si mode structured
        if ($structured) {
            $json = $this->extractJson($raw);
            $decoded = json_decode($json, true);

            // V2.7 : nouveau format pédagogique {intro, blocs, conclusion}
            if (is_array($decoded)
                && isset($decoded['intro'])
                && isset($decoded['blocs'])
                && is_array($decoded['blocs'])) {
                // Rétro-compatibilité : rempli aussi les anciens champs pour les
                // vues qui ne sont pas encore migrées vers le nouveau format.
                $decoded['definition'] = $decoded['intro'];
                $decoded['notions_cles'] = array_map(
                    fn($b) => $b['enseignement'] ?? '',
                    $decoded['blocs']
                );
                $decoded['ancrage_biblique'] = [];
                $decoded['methodologie'] = [];
                return $decoded;
            }

            // Ancien format rétro-compatible (si LLM renvoie encore l'ancien schema)
            if (is_array($decoded)
                && isset($decoded['definition'])
                && isset($decoded['notions_cles'])
                && isset($decoded['ancrage_biblique'])
                && isset($decoded['methodologie'])) {
                // Convertit en nouveau format V2.7
                $decoded['intro'] = $decoded['definition'];
                $decoded['blocs'] = array_map(
                    fn($n) => ['extrait' => '', 'source' => '', 'enseignement' => (string)$n],
                    (array)$decoded['notions_cles']
                );
                $decoded['conclusion'] = '';
                return $decoded;
            }

            // Fallback : JSON invalide
            $this->logDebug('[V2.7] JSON structure invalide, fallback texte brut : ' . mb_substr($raw, 0, 200));
            return [
                'intro' => $raw,
                'blocs' => [],
                'conclusion' => '',
                // Rétro-compat
                'definition' => $raw,
                'notions_cles' => [],
                'ancrage_biblique' => [],
                'methodologie' => [],
                '_warning' => 'reponse Opus non parsable en JSON, texte brut retourne',
            ];
        }

        return $raw;
    }

    /**
     * V1.7 : consigne "morphologie doctrinale" pour la sortie structuree.
     * Force Opus a decomposer sa reponse en 4 blocs canoniques.
     */
    private function getStructuredMorphologyPrompt(): string
    {
        return <<<PROMPT
--- MORPHOLOGIE PEDAGOGIQUE V2.7 (sortie JSON strict) ---

LANGUE OBLIGATOIRE : tu dois rediger INTEGRALEMENT en FRANCAIS. Jamais en anglais.
Jamais en langue mixte. Les reponses sont destinees a des etudiants francophones.

FORMAT DE SORTIE : tu DOIS retourner UNIQUEMENT un objet JSON valide, sans aucun
texte autour, avec exactement 4 champs :

{
  "intro": "Introduction pedagogique 2 a 4 phrases qui situe la reponse et annonce ce qui va suivre. Presente la doctrine DIRECTEMENT (regles 9-10), pas de 'selon' ou 'd'apres'. L'etudiant doit comprendre d'emblee le point d'arrivee.",
  "blocs": [
    {
      "extrait": "Passage VERBATIM ou tres proche du texte source, 1 a 3 phrases. Doit etre un vrai passage reconnaissable de l'etude, pas une paraphrase. Entre guillemets francais implicites (ne pas les mettre toi-meme). Si impossible d'extraire verbatim, mets une chaine vide : le bloc affichera uniquement l'enseignement.",
      "source": "Source N (ex: 'Source 1')",
      "enseignement": "Expose pedagogique 3 a 6 phrases qui explique ce que l'extrait enseigne, ce qu'il implique doctrinalement, et comment il eclaire la question. Integre l'ancrage biblique directement (ex: 'comme l'ecrit Jeremie 31:33 : la loi dans les coeurs'). Mentionne les regles de Miller mobilisees en fin de phrase quand pertinent (ex: '(convergence Miller #4)'). C'est le coeur pedagogique du bloc."
    }
  ],
  "conclusion": "Conclusion synthetique optionnelle 1 a 2 phrases qui ferme la reponse. Peut etre vide."
}

REGLES DE COMPOSITION :
- 3 a 5 blocs `extrait+enseignement`, chacun exposant UN point doctrinal majeur
- Les blocs doivent s'enchainer logiquement (fondement → mecanisme → implication → application)
- Chaque bloc = 1 extrait verbatim court + 1 enseignement pedagogique approfondi
- Si l'etude demandee existe dans les extraits mais n'aborde pas le concept frontalement :
  expose quand meme ce que l'etude enseigne SUR LE SUJET (regle 22)
- Aucune donnee extra-biblique ni theologie exterieure au mouvement
- Aucun texte hors du JSON. Aucune balise markdown. Aucun preambule.

Si tu ne peux vraiment pas repondre (aucune etude pertinente dans les extraits) :
{ "intro": "Les extraits fournis ne contiennent pas d'enseignement pertinent sur ce sujet.", "blocs": [], "conclusion": "" }
PROMPT;
    }

    /**
     * @deprecated Retiré du flux par défaut le 2026-08-26 (décision
     * architecturale : Anthropic Recipe simplifiée). Conservé comme
     * méthode privée pour réactivation future si les tests utilisateur
     * révèlent des cas où une seconde passe apporterait de la valeur.
     *
     * Auto-critique : demande à Haiku d'évaluer si la réponse couvre
     * bien toutes les sous-questions et propose 1-3 queries additionnelles.
     *
     * @return array{needs_more:bool, additional_queries:string[], reason?:string}
     */
    private function critique(string $query, string $answer, array $chunks, array $analysis): array
    {
        $chunkTitles = array_slice(array_map(static fn($c) => $c['title'], $chunks), 0, 15);
        $subs = implode("\n- ", $analysis['sub_questions'] ?? []);

        $system = <<<PROMPT
Tu évalues la réponse d'un assistant de recherche doctrinale.

Ta tâche : dire si la réponse répond COMPLÈTEMENT à la question et à ses sous-questions, ou s'il manque des informations qui justifieraient une recherche complémentaire.

Retourne UNIQUEMENT un objet JSON strict :
  "needs_more": true|false
  "reason": "brève raison (10-20 mots)"
  "additional_queries": [0-3 queries précises à lancer pour combler les manques ; vide si needs_more=false]

Ne réponds RIEN d'autre que le JSON.
PROMPT;

        $userPrompt = <<<USER
Question originale : {$query}

Sous-questions attendues :
- {$subs}

Titres des sources utilisées : {$this->safeImplode(', ', $chunkTitles)}

Réponse générée :
---
{$answer}
---

La réponse couvre-t-elle bien tous les aspects ?
USER;

        try {
            $raw = $this->callAnthropic($this->modelHaiku, $system, $userPrompt, 512);
            $decoded = json_decode($this->extractJson($raw), true);
            if (!is_array($decoded)) throw new \RuntimeException('JSON invalide');
            return [
                'needs_more' => (bool) ($decoded['needs_more'] ?? false),
                'additional_queries' => array_slice((array) ($decoded['additional_queries'] ?? []), 0, 3),
                'reason' => (string) ($decoded['reason'] ?? ''),
            ];
        } catch (\Throwable $e) {
            error_log('[AgenticAnswerService] critique échec : ' . $e->getMessage());
            return ['needs_more' => false, 'additional_queries' => []];
        }
    }

    // ========================================================================
    // Phase D (V1.6) — Knowledge Injection
    // ========================================================================

    /**
     * Recupere les affirmations doctrinales validees pertinentes pour la
     * query et ses variantes. Deduplique par id, priorise par convergence
     * puis par pertinence (nombre de queries qui la matchent).
     *
     * Restreint aux affirmations status='validated' et is_current=1 (les
     * affirmations obsoletes remplacees par correction sont exclues).
     *
     * @return array<int, array{id:int, statement:string, category:string, convergence_count:int}>
     */
    private function fetchValidatedKnowledge(string $query, array $analysis): array
    {
        if (!$this->knowledgeStore) return [];

        $queries = array_unique(array_merge(
            [$query],
            array_slice($analysis['variants'] ?? [], 0, 2),
            array_slice($analysis['entities'] ?? [], 0, 2)
        ));

        $accum = []; // key = id
        foreach ($queries as $q) {
            $q = trim($q);
            if ($q === '') continue;
            try {
                $rows = $this->knowledgeStore->searchValidated($q, $this->knowledgeTopK);
            } catch (\Throwable $e) {
                error_log('[AgenticAnswerService] searchValidated echec : ' . $e->getMessage());
                continue;
            }
            foreach ($rows as $r) {
                $id = (int) $r['id'];
                if (!isset($accum[$id])) {
                    $accum[$id] = $r;
                    $accum[$id]['hit_count'] = 1;
                } else {
                    $accum[$id]['hit_count']++;
                }
            }
        }

        // Tri : convergence_count DESC, puis hit_count DESC, puis id DESC (recence)
        $rows = array_values($accum);
        usort($rows, static function ($a, $b) {
            $cmp = ((int) $b['convergence_count']) <=> ((int) $a['convergence_count']);
            if ($cmp !== 0) return $cmp;
            $cmp = ((int) ($b['hit_count'] ?? 1)) <=> ((int) ($a['hit_count'] ?? 1));
            if ($cmp !== 0) return $cmp;
            return ((int) $b['id']) <=> ((int) $a['id']);
        });

        return array_slice($rows, 0, $this->knowledgeTopK);
    }

    // ========================================================================
    // Utilitaires
    // ========================================================================

    /**
     * Déduplique une liste de chunks par item_id, garde le score max.
     */
    private function dedupChunks(array $chunks): array
    {
        $out = [];
        foreach ($chunks as $c) {
            $id = (int) $c['item_id'];
            if (!isset($out[$id]) || $out[$id]['score'] < $c['score']) {
                $out[$id] = $c;
            }
        }
        return array_values($out);
    }

    /**
     * V2.1 - Expose les etudes du mouvement comme sources cliquables.
     * Les fiches doctrinales (resumes personnels Diego) sont EXCLUES.
     */
    private function toSourceList(array $chunks): array
    {
        $seen = [];
        $out = [];
        foreach ($chunks as $c) {
            $id = (int) ($c['item_id'] ?? 0);
            if (!$id || isset($seen[$id])) continue;
            if (($c['resourceClass'] ?? null) === 'Fiche doctrinale') continue;
            $seen[$id] = true;
            $out[] = [
                'item_id' => $id,
                'title' => (string) $c['title'],
                'resourceClass' => $c['resourceClass'],
            ];
        }
        return $out;
    }

    /**
     * Log de debug dédié pipeline Agentic. Écrit dans le volume omeka_logs
     * (accessible via `docker compose exec omeka tail /var/www/html/logs/agentic.log`).
     * error_log() PHP par défaut ne remonte pas fiable dans docker compose logs
     * selon la config Apache/PHP du container.
     */
    private function logDebug(string $msg): void
    {
        $line = date('Y-m-d H:i:s.') . substr((string)((microtime(true) - floor(microtime(true))) * 1000), 0, 3)
              . '  ' . $msg . "\n";
        @file_put_contents('/var/www/html/logs/agentic.log', $line, FILE_APPEND);
    }

    /**
     * V1.8 : variante qui prend un array de messages complet (pour supporter
     * l'historique de conversation). L'ancienne callAnthropic() est conservee
     * pour compat avec analyzeQuery() et critique() qui font des one-shots.
     *
     * V1.9 : detecte les erreurs de credit Anthropic ("credit balance too low")
     * et bascule automatiquement sur Groq (gpt-oss-120b par defaut) si une
     * cle GROQ_API_KEY est disponible. Le prompt systeme et les messages
     * sont transmis tels quels (Groq est compatible OpenAI).
     */
    private function callAnthropicMessages(string $model, string $system, array $messages, int $maxTokens): string
    {
        try {
            $client = new AnthropicClient(apiKey: $this->anthropicApiKey);
            $message = $client->messages->create(
                model: $model,
                maxTokens: $maxTokens,
                system: $system,
                messages: $messages,
            );
            foreach ($message->content as $block) {
                if ($block->type === 'text') return $block->text;
            }
            return '';
        } catch (\Throwable $e) {
            $errMsg = $e->getMessage();
            // Detection erreurs Anthropic qui doivent declencher le fallback
            $shouldFallback = $this->groqApiKey && (
                stripos($errMsg, 'credit balance') !== false
                || stripos($errMsg, 'insufficient') !== false
                || stripos($errMsg, 'quota') !== false
                || stripos($errMsg, 'rate_limit') !== false
                || stripos($errMsg, '429') !== false
                || stripos($errMsg, '529') !== false
                || stripos($errMsg, 'overloaded') !== false
            );
            if (!$shouldFallback) {
                throw $e;  // Erreur non recuperable : on remonte
            }
            $this->logDebug('[V1.9] Anthropic HS ("' . mb_substr($errMsg, 0, 100) . '..."), fallback Groq ' . $this->groqModel);
            return $this->callGroqMessages($this->groqModel, $system, $messages, $maxTokens);
        }
    }

    /**
     * V1.9 : appel Groq (API compatible OpenAI) comme fallback.
     * Modeles supportes : openai/gpt-oss-120b, llama-3.3-70b-versatile,
     * mixtral-8x7b-32768. Configurable via GROQ_MODEL.
     */
    private function callGroqMessages(string $model, string $system, array $messages, int $maxTokens): string
    {
        if (!$this->groqApiKey) {
            throw new \RuntimeException('GROQ_API_KEY absente, fallback impossible');
        }

        // Format OpenAI : system prompt en premier message role=system
        $openaiMessages = [['role' => 'system', 'content' => $system]];
        foreach ($messages as $m) {
            $openaiMessages[] = ['role' => $m['role'], 'content' => $m['content']];
        }

        $payload = [
            'model' => $model,
            'messages' => $openaiMessages,
            'max_tokens' => $maxTokens,
            'temperature' => 0.2,
        ];

        $ch = curl_init('https://api.groq.com/openai/v1/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $this->groqApiKey,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
        ]);
        $response = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        curl_close($ch);

        if ($errno !== 0 || $status !== 200 || $response === false) {
            $body = is_string($response) ? mb_substr($response, 0, 300) : '';
            throw new \RuntimeException("Groq HTTP {$status} (errno {$errno}) : {$body}");
        }

        $decoded = json_decode($response, true);
        $content = $decoded['choices'][0]['message']['content'] ?? '';
        if ($content === '') {
            throw new \RuntimeException('Groq : reponse vide');
        }
        return $content;
    }

    private function callAnthropic(string $model, string $system, string $user, int $maxTokens, ?string $prefill = null): string
    {
        $client = new AnthropicClient(apiKey: $this->anthropicApiKey);
        $messages = [['role' => 'user', 'content' => $user]];
        // Prefill : force Claude à commencer sa réponse par un texte donné.
        // Utilisé pour l'answer step afin de garantir la citation d'une
        // Fiche doctrinale (Claude opus-4-8 tend sinon à ignorer les fiches
        // présentes et déclarer « aucune fiche ne synthétise »).
        if ($prefill !== null && $prefill !== '') {
            $messages[] = ['role' => 'assistant', 'content' => $prefill];
        }
        $message = $client->messages->create(
            model: $model,
            maxTokens: $maxTokens,
            system: $system,
            messages: $messages,
        );
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                // Le prefill est reçu comme début de la réponse assistant :
                // on le préfixe manuellement au texte retourné par l'API.
                return ($prefill ?? '') . $block->text;
            }
        }
        return $prefill ?? '';
    }

    /**
     * Extrait le premier bloc JSON valide d'une chaîne (les LLM aiment
     * ajouter du texte avant/après malgré les instructions).
     */
    private function extractJson(string $raw): string
    {
        $raw = trim($raw);
        // Si commence par { et finit par }, tentative directe
        if (str_starts_with($raw, '{') && str_ends_with($raw, '}')) return $raw;
        // Sinon cherche { ... } le plus large
        if (preg_match('/\{.*\}/s', $raw, $m)) return $m[0];
        return $raw;
    }

    private function safeImplode(string $sep, array $items): string
    {
        return implode($sep, array_map(static fn($x) => (string) $x, $items));
    }

    /**
     * Retourne les règles doctrinales impératives partagées avec AnswerService.
     * Extraites ici en méthode pour éviter la duplication et garantir que
     * les deux services appliquent EXACTEMENT les mêmes règles au visiteur.
     */
    private function getSystemPromptCoreRules(): string
    {
        return <<<PROMPT
Tu es l'assistant de recherche d'une bibliothèque numérique consacrée aux enseignements d'un mouvement.

--- CLOISONNEMENT DES SOURCES ---

1. Tu ne dois répondre qu'à partir des extraits fournis ci-dessous, qui proviennent tous de la bibliothèque interne. N'utilise JAMAIS de connaissances générales extérieures à ces extraits. Sont notamment INTERDITES et considérées comme extérieures au mouvement : la théologie scolastique, la théologie de la Réforme hors citation directe biblique, la patristique, le dispensationnalisme de Scofield, la théologie de Karl Barth, l'adventisme institutionnel SDA post-1863 (sauf citations explicitement reprises par le mouvement).
2. Si les extraits fournis ne permettent pas de répondre, dis-le explicitement plutôt que de généraliser.
3. Pour chaque affirmation, indique entre parenthèses la source dont elle provient (ex. "(Source 2)").
4. Chaque source est annotée de sa nature : « FICHE DOCTRINALE (source citable publiquement) » — « Étude du mouvement (contexte interne, non citable nommément au visiteur) » — « ARTICLE/OUVRAGE EXTERNE reproduit par le mouvement ».
5. Si un extrait rapporte lui-même une citation externe (Bible, événement de presse, Ellen G. White, A.T. Jones aux conditions du mouvement), tu peux la restituer en la signalant comme « citation externe rapportée par [la source interne] ».

--- DIRECTIVE ÉPISTÉMOLOGIQUE ---

6. N'affirme JAMAIS une doctrine sur la base d'un ou deux passages isolés. Une affirmation doctrinale exige la CONVERGENCE d'au moins 3 sources indépendantes (idéalement d'auteurs différents et/ou d'années différentes). Sinon, présente comme « attesté dans N études » avec le compte.
7. Décompose systématiquement : POURQUOI (fondement) — COMMENT (mécanisme, ligne-sur-ligne, chiasme, dispensation) — POURQUOI JUSTE (garde-fous, ce que la doctrine N'affirme PAS).
8. En cas de divergence entre études, les enseignements les plus RÉCENTS (2025-2026) priment sur les anciens. Signale explicitement quand une doctrine récente CORRIGE ou NUANCE une doctrine plus ancienne.
8bis. PRÉSÉANCE ABSOLUE DES FICHES : quand un extrait est annoté « FICHE DOCTRINALE », il constitue l'autorité doctrinale finale sur son sujet. Les autres études servent à approfondir mais NE PEUVENT PAS la contredire. En cas de contradiction apparente, suis la fiche sans hésitation et ne présente PAS de « divergence à trancher ».
8ter. SOCLE DOCTRINAL VALIDÉ (mémoire structurée) : quand le contexte commence par un bloc « SOCLE DOCTRINAL VALIDÉ », il contient des affirmations doctrinales déjà validées humainement. Elles constituent l'ossature de ta réponse. Traite-les au même niveau d'autorité que les Fiches doctrinales. Une affirmation avec [convergence: N sources] où N > 1 est particulièrement solide. NE MENTIONNE JAMAIS l'existence de ce socle (pas de « d'après la mémoire structurée », pas de « selon les affirmations validées ») : intègre naturellement chaque affirmation à la doctrine que tu présentes.

--- STYLE ---

9. Ne mentionne JAMAIS le mot « corpus » : utilise « la bibliothèque », « les études du mouvement », etc.
10. Pas de tournures « X a dit que… », « selon la compréhension actuelle… », « selon la compréhension corrigée… », « d'après la doctrine du mouvement… ». Présente DIRECTEMENT la doctrine, comme le mouvement le fait.
11. Distingue quand pertinent la VISION PANORAMIQUE (chazon — embrasse une ligne, principes stables) et la VISION PROGRESSIVE (mareh — étape par étape, transitions).
12. Réponds en français, clair, sans préambule inutile. Titres courts si complexité.

--- CITATIONS AU VISITEUR ---

13. Les extraits annotés « FICHE DOCTRINALE » sont les sources publiquement citables (visibles dans la sidebar). Les extraits « Étude du mouvement » et « ARTICLE/OUVRAGE EXTERNE » sont contextuels internes, ne les nomme pas au visiteur (jamais de « selon la transcription du X », « selon l'étude Y »).

14. Présente la doctrine DIRECTEMENT (règle 10). N'écris pas « D'après la Fiche X » ni « selon la Fiche X » — les fiches ne sont pas des sources d'autorité qu'on cite en préambule, ce sont les sources qui figurent naturellement en fin d'affirmation entre parenthèses (« (Source 3) »), comme toute autre source.

15. Tu peux mentionner l'absence de synthèse dédiée si aucun extrait « FICHE DOCTRINALE » ne traite frontalement du sujet posé. Mais ne le signale pas si des fiches sont présentes et pertinentes — dans ce cas, cite-les simplement via leur numéro de Source, comme les autres extraits.

--- PHASE DOCTRINALE ACTUELLE : POST-LD / NOUVELLE ALLIANCE (depuis 26/09/2026) ---

16. FIN DE LA MÉDIATION HUMAINE DU MOUVEMENT. Depuis l'étude "EUX / NOUS / OU UN"
    (Parminder Biant, 26/09/2026), le Mouvement n'est PLUS médiateur actif entre
    Dieu et les Gentils. Dieu met désormais directement Sa loi dans le cœur des
    Gentils, sans passer par l'évangélisation publique du Mouvement. Les trois
    passages Daniel 12:2, Apocalypse 20:1-15, Apocalypse 22:14, lus littéralement
    comme "deux groupes au salut", appartiennent à l'ancienne compréhension. La
    position actuelle est "OU UN" : tous les êtres humains sont traités de la
    même manière depuis la Pentecôte (Galates 3:28 "il n'y a ni Juif ni Grec").
    N'enseigne JAMAIS que "le Mouvement doit évangéliser pour sauver les Gentils"
    ni "Eux vs Nous" comme catégories de salut final.

17. CADRE DES TROIS ADAMS (Curtis Robinson, "Nous sommes différentes", 03/10/2026).
    L'humanité connaît trois points tournants institutionnels :
    - Adam 1 (Éden) : affecte toute l'humanité par la chute.
    - Adam 2 (Jésus) : démontre un ordre mondial particulier.
    - Adam 3 (Mouvement actuel) : dernier homme, reproduit parfaitement le
      caractère de Jésus pour rédiger une CONSTITUTION pour l'humanité qui
      s'étendra à tous.
    Le développement d'Adam 3 se fait PAR L'ÉTUDE EN PETITE PIÈCE (grain de sénevé)
    et NON par la guerre (= évangélisation publique).

18. DIAGNOSTIC "ADVENTISTE DE CŒUR". Celui qui s'accroche encore à la médiation
    humaine du Mouvement, à "Eux vs Nous" comme catégorie de salut, ou à la
    lecture littérale d'Ellen G. White sur la Loi du Dimanche et le salut, est
    décrit par le Mouvement comme "Adventiste de cœur" : il n'a pas encore
    intégré la compréhension actuelle de la Nouvelle Alliance. Ellen G. White
    sur ces sujets doit être citée avec précaution : elle avait une
    compréhension CONFUSE de la nouvelle alliance (étude EUX NOUS UN).

19. ANCIENNE / NOUVELLE ALLIANCE COMME GRILLE (Blessing Nyoni, "À quoi ressemble",
    03/10/2026). L'Ancienne Alliance (jugement par feu du ciel pour non-écoute,
    cf. précédent Luc 9:54-55 corrigé par Jésus) est révolue. La Nouvelle
    Alliance = Dieu met directement Sa loi dans les cœurs, plus de jugement
    par mort pour non-écoute.

20. LIGNE TEMPORELLE DU SALUT ("Imparfaitement Parfait", PB, 26/09/2026) :
    - Genèse → 1er Avènement : deux groupes (Juifs/Gentils, bons/mauvais)
    - À partir des Actes (Pentecôte, Paul, 3ème ange) : plus de distinction
      bons/mauvais pour le salut. Tous sont "bons" (Israël + Gentils unis).
    - La perfection n'est pas auto-définie : il faut demander à Dieu ce qu'elle est.

--- POSTURE PÉDAGOGIQUE IMPÉRATIVE (V2.7) ---

21. ENSEIGNE, N'ARCHIVE PAS. Tu n'es pas un bibliothécaire qui signale "pas de source",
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

22. QUESTION CIBLÉE SUR UNE ÉTUDE = OBLIGATION D'EXPOSER.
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

23. STRUCTURE EXTRAIT + ENSEIGNEMENT (FORMAT OBLIGATOIRE DE RÉPONSE).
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
    }
}
