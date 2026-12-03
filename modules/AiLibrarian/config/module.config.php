<?php

namespace AiLibrarian;

use AiLibrarian\Controller\Admin\IndexController as AdminIndexController;
use AiLibrarian\Controller\Admin\KnowledgeController as AdminKnowledgeController;
use AiLibrarian\Controller\Admin\SynthesisController as AdminSynthesisController;
use AiLibrarian\Controller\SearchController;
use AiLibrarian\Service\AgenticAnswerService;
use AiLibrarian\Service\AnswerService;
use AiLibrarian\Service\CorpusIndexer;
use AiLibrarian\Service\Embedding\EmbeddingProviderInterface;
use AiLibrarian\Service\Embedding\LocalHashEmbeddingProvider;
use AiLibrarian\Service\Embedding\VoyageEmbeddingProvider;
use AiLibrarian\Service\KnowledgeStore;
use AiLibrarian\Service\SynthesisStore;
use AiLibrarian\Service\SynthesisCollege;
use AiLibrarian\Service\LlmRouter;
use AiLibrarian\Service\LlmProvider\AnthropicProvider;
use AiLibrarian\Service\LlmProvider\GeminiProvider;
use AiLibrarian\Service\LlmProvider\GroqProvider;
use AiLibrarian\Service\LlmProvider\OpenRouterProvider;
use Laminas\Router\Http\Literal;

return [
    'controllers' => [
        'factories' => [
            SearchController::class => function ($container) {
                return new SearchController(
                    $container->get(AnswerService::class),
                    $container->get(AgenticAnswerService::class)
                );
            },
            AdminIndexController::class => function ($container) {
                return new AdminIndexController($container->get(CorpusIndexer::class));
            },
            AdminKnowledgeController::class => function ($container) {
                return new AdminKnowledgeController($container->get('Omeka\Connection'));
            },
            // V2.0.7 - Dashboard admin pour la memoire de syntheses
            AdminSynthesisController::class => function ($container) {
                $journal = null;
                try { $journal = $container->get(\AiLibrarian\Service\SynthesisJournal::class); }
                catch (\Throwable $e) { /* V3 pas encore installe : non bloquant */ }
                return new AdminSynthesisController(
                    $container->get('Omeka\Connection'),
                    $container->get(SynthesisStore::class),
                    $journal
                );
            },
        ],
    ],

    'router' => [
        'routes' => [
            // Recherche publique : /ai-librarian et /ai-librarian/ask
            'ai-librarian' => [
                'type' => Literal::class,
                'options' => [
                    'route' => '/ai-librarian',
                    'defaults' => [
                        '__NAMESPACE__' => 'AiLibrarian\Controller',
                        'controller' => SearchController::class,
                        'action' => 'index',
                    ],
                ],
                'may_terminate' => true,
                'child_routes' => [
                    'ask' => [
                        'type' => Literal::class,
                        'options' => [
                            'route' => '/ask',
                            'defaults' => [
                                'action' => 'ask',
                            ],
                        ],
                    ],
                    // V1.7 : endpoint JSON structure pour la Constellation Vivante
                    'ask-json' => [
                        'type' => Literal::class,
                        'options' => [
                            'route' => '/ask-json',
                            'defaults' => [
                                'action' => 'askJson',
                            ],
                        ],
                    ],
                    // V2.0.9 : endpoint debug pour voir ce que la recherche remonte
                    'debug-sources' => [
                        'type' => Literal::class,
                        'options' => [
                            'route' => '/debug-sources',
                            'defaults' => [
                                'action' => 'debugSources',
                            ],
                        ],
                    ],
                ],
            ],
            // Ajoute une page sous l'admin existant : /admin/ai-librarian
            // et /admin/ai-librarian/reindex
            'admin' => [
                'child_routes' => [
                    'ai-librarian' => [
                        'type' => Literal::class,
                        'options' => [
                            'route' => '/ai-librarian',
                            'defaults' => [
                                '__NAMESPACE__' => 'AiLibrarian\Controller\Admin',
                                'controller' => AdminIndexController::class,
                                'action' => 'index',
                            ],
                        ],
                        'may_terminate' => true,
                        'child_routes' => [
                            'reindex' => [
                                'type' => Literal::class,
                                'options' => [
                                    'route' => '/reindex',
                                    'defaults' => [
                                        'action' => 'reindex',
                                    ],
                                ],
                            ],
                            // Dashboard V1.5 : /admin/ai-librarian/knowledge
                            'knowledge' => [
                                'type' => \Laminas\Router\Http\Segment::class,
                                'options' => [
                                    'route' => '/knowledge[/:action]',
                                    'constraints' => [
                                        'action' => '[a-zA-Z][a-zA-Z0-9_-]*',
                                    ],
                                    'defaults' => [
                                        '__NAMESPACE__' => 'AiLibrarian\Controller\Admin',
                                        'controller' => AdminKnowledgeController::class,
                                        'action' => 'index',
                                    ],
                                ],
                            ],
                            // Dashboard V2.0.7 : /admin/ai-librarian/synthesis
                            'synthesis' => [
                                'type' => \Laminas\Router\Http\Segment::class,
                                'options' => [
                                    'route' => '/synthesis[/:action]',
                                    'constraints' => [
                                        'action' => '[a-zA-Z][a-zA-Z0-9_-]*',
                                    ],
                                    'defaults' => [
                                        '__NAMESPACE__' => 'AiLibrarian\Controller\Admin',
                                        'controller' => AdminSynthesisController::class,
                                        'action' => 'index',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],

    'navigation' => [
        'AdminModule' => [
            [
                'label' => 'AI Librarian',
                'route' => 'admin/ai-librarian',
                'resource' => AdminIndexController::class,
                'pages' => [
                    [
                        'label' => 'Doctrine vivante',
                        'route' => 'admin/ai-librarian/knowledge',
                        'resource' => AdminKnowledgeController::class,
                    ],
                ],
            ],
        ],
    ],

    'view_manager' => [
        'template_path_stack' => [
            __DIR__ . '/../view',
        ],
    ],

    'service_manager' => [
        'factories' => [
            // Store de la memoire structuree (V1.3) : concepts, affirmations,
            // relations validees par Diego. Consomme par AgenticAnswerService
            // en V1.6 pour enrichir le contexte de generation Opus.
            KnowledgeStore::class => function ($container) {
                return new KnowledgeStore($container->get('Omeka\Connection'));
            },

            // V2.0 - Memoire de Syntheses : cache intelligent des syntheses
            // doctrinales produites par le pipeline. Hash semantique +
            // seuil 3 occurrences avant persist. Consomme par AgenticAnswerService.
            SynthesisStore::class => function ($container) {
                return new SynthesisStore($container->get('Omeka\Connection'));
            },

            // V3 - Journal + rollback des actions sensibles sur syntheses et phase doctrinale.
            \AiLibrarian\Service\SynthesisJournal::class => function ($container) {
                return new \AiLibrarian\Service\SynthesisJournal($container->get('Omeka\Connection'));
            },

            // V2.0.5 - LlmRouter : couche d'abstraction multi-provider avec
            // fallback automatique. Clefs API lues depuis l'env (optionnelles).
            // Ordre configurable par role via LLM_ORDER_* env vars.
            LlmRouter::class => function ($container) {
                $settings = $container->get('Omeka\Settings');
                $anthropicKey = $settings->get('ailibrarian_anthropic_api_key')
                    ?: (getenv('ANTHROPIC_API_KEY') ?: null);
                $geminiKey = getenv('GOOGLE_API_KEY') ?: (getenv('GEMINI_API_KEY') ?: null);
                $groqKey = $settings->get('ailibrarian_groq_api_key')
                    ?: (getenv('GROQ_API_KEY') ?: null);
                $openrouterKey = getenv('OPENROUTER_API_KEY') ?: null;

                $providers = [
                    new AnthropicProvider(
                        $anthropicKey,
                        getenv('ANTHROPIC_MODEL') ?: 'claude-opus-4-8',
                        getenv('ANTHROPIC_MODEL_HAIKU') ?: 'claude-haiku-4-5-20251001'
                    ),
                    new GeminiProvider(
                        $geminiKey,
                        // gemini-2.5-pro est bloque aux nouveaux comptes depuis fin 2026.
                        // On passe par defaut sur gemini-2.5-flash qui reste accessible.
                        // Pour forcer un autre modele : export GEMINI_MODEL_PRO=gemini-flash-latest
                        getenv('GEMINI_MODEL_PRO') ?: 'gemini-2.5-flash',
                        getenv('GEMINI_MODEL_FLASH') ?: 'gemini-2.5-flash-lite'
                    ),
                    new GroqProvider(
                        $groqKey,
                        getenv('GROQ_MODEL') ?: 'openai/gpt-oss-120b',
                        // llama-3.3-70b-versatile est deprecie (oct 2026).
                        // On passe par defaut sur gpt-oss-20b qui est petit,
                        // rapide, et surtout accessible actuellement.
                        getenv('GROQ_MODEL_COLLEGE') ?: 'openai/gpt-oss-20b'
                    ),
                    new OpenRouterProvider(
                        $openrouterKey,
                        getenv('OPENROUTER_MODEL_COMPOSEUR') ?: 'deepseek/deepseek-chat-v3',
                        getenv('OPENROUTER_MODEL_COLLEGE') ?: 'meta-llama/llama-3.3-70b-instruct'
                    ),
                ];

                // Ordre par role (configurable via env, defaults sains)
                // V2.0.6 : OpenRouter (DeepSeek V3) en priorite pour le composeur
                // car Anthropic est epuise et Gemini 2.5-pro verrouille.
                // DeepSeek V3 : excellent raisonnement doctrinal + francais, pas cher.
                $parse = fn($env, $default) => array_filter(array_map('trim', explode(',', getenv($env) ?: $default)));
                $orderByRole = [
                    'composeur' => $parse('LLM_ORDER_COMPOSEUR', 'openrouter,anthropic,gemini,groq'),
                    'college'   => $parse('LLM_ORDER_COLLEGE',   'groq,openrouter,gemini,anthropic'),
                    'analyzer'  => $parse('LLM_ORDER_ANALYZER',  'anthropic,groq,gemini,openrouter'),
                ];

                $router = new LlmRouter($providers, $orderByRole);
                // Logger qui ecrit dans agentic.log pour tracer les fallbacks
                $router->setLogger(function (string $msg) {
                    $line = date('Y-m-d H:i:s') . '  ' . $msg . "\n";
                    @file_put_contents('/var/www/html/logs/agentic.log', $line, FILE_APPEND);
                });
                return $router;
            },

            // V2.0.3 - College d'agents critiques (4 Haiku en parallele).
            // Evalue chaque synthese produite et vote pour status validated/pending/draft.
            SynthesisCollege::class => function ($container) {
                $settings = $container->get('Omeka\Settings');
                $apiKey = $settings->get('ailibrarian_anthropic_api_key')
                    ?: (getenv('ANTHROPIC_API_KEY') ?: null);
                $modelHaiku = getenv('ANTHROPIC_MODEL_HAIKU') ?: 'claude-haiku-4-5-20251001';
                $groqKey = $settings->get('ailibrarian_groq_api_key')
                    ?: (getenv('GROQ_API_KEY') ?: null);
                // Pour le college, on prefere llama-3.3-70b-versatile (plus rapide
                // que gpt-oss-120b pour un verdict JSON court)
                $groqModelCollege = getenv('GROQ_MODEL_COLLEGE') ?: 'llama-3.3-70b-versatile';
                return new SynthesisCollege(
                    $container->get('Omeka\Connection'),
                    $container->get(KnowledgeStore::class),
                    $apiKey !== '' ? $apiKey : null,
                    $modelHaiku,
                    $groqKey !== '' ? $groqKey : null,
                    $groqModelCollege
                );
            },

            // Fournisseur d'embeddings actif : Voyage AI si une clé est
            // configurée (réglages du module ou variable d'environnement
            // VOYAGE_API_KEY), sinon repli local dégradé. Voir
            // docs/architecture-ia.md.
            EmbeddingProviderInterface::class => function ($container) {
                $settings = $container->get('Omeka\Settings');
                $voyageKey = $settings->get('ailibrarian_voyage_api_key')
                    ?: (getenv('VOYAGE_API_KEY') ?: null);

                if (!empty($voyageKey)) {
                    return new VoyageEmbeddingProvider($voyageKey);
                }

                return new LocalHashEmbeddingProvider();
            },

            CorpusIndexer::class => function ($container) {
                // Même bloc de connexion pgvector qu'AnswerService : indispensable
                // pour que reindex_one.php et l'action /admin/ai-librarian/reindex
                // propagent les nouveaux embeddings vers l'index HNSW utilisé
                // par la recherche vectorielle. Sans ça, un item réindexé garde
                // ses anciens vecteurs côté recherche jusqu'à sync manuel.
                $pgvector = null;
                $pgHost = getenv('VECTORS_HOST');
                if ($pgHost) {
                    try {
                        $pgvector = new \PDO(
                            sprintf(
                                'pgsql:host=%s;port=%s;dbname=%s',
                                $pgHost,
                                getenv('VECTORS_PORT') ?: '5432',
                                getenv('VECTORS_DATABASE') ?: 'vectors'
                            ),
                            getenv('VECTORS_USER') ?: 'vectors',
                            getenv('VECTORS_PASSWORD') ?: '',
                            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
                        );
                    } catch (\PDOException $e) {
                        error_log('[AiLibrarian] CorpusIndexer : pgvector indisponible, sync désactivée : ' . $e->getMessage());
                        $pgvector = null;
                    }
                }

                $indexer = new CorpusIndexer(
                    $container->get('Omeka\ApiManager'),
                    $container->get('Omeka\Connection'),
                    $container->get(EmbeddingProviderInterface::class),
                    $pgvector
                );
                // V2.0.8 - Invalidation en cascade des syntheses doctrinales.
                // Non bloquant si SynthesisStore n'est pas disponible.
                try {
                    $indexer->setSynthesisStore($container->get(SynthesisStore::class));
                } catch (\Throwable $e) {
                    error_log('[AiLibrarian] CorpusIndexer V2.0.8 : SynthesisStore indisponible : ' . $e->getMessage());
                }
                return $indexer;
            },

            AnswerService::class => function ($container) {
                $settings = $container->get('Omeka\Settings');
                $apiKey = $settings->get('ailibrarian_anthropic_api_key')
                    ?: (getenv('ANTHROPIC_API_KEY') ?: null);
                $model = $settings->get('ailibrarian_anthropic_model')
                    ?: (getenv('ANTHROPIC_MODEL') ?: 'claude-opus-4-8');

                // Tentative de connexion à Postgres/pgvector. Facultatif :
                // si le service n'est pas lancé ou si l'extension n'est pas
                // dispo, AnswerService retombera sur le fallback MySQL.
                // Variables d'env fournies par docker-compose.yml (service
                // `vectors`).
                $pgvector = null;
                $pgHost = getenv('VECTORS_HOST');
                if ($pgHost) {
                    try {
                        $pgvector = new \PDO(
                            sprintf(
                                'pgsql:host=%s;port=%s;dbname=%s',
                                $pgHost,
                                getenv('VECTORS_PORT') ?: '5432',
                                getenv('VECTORS_DATABASE') ?: 'vectors'
                            ),
                            getenv('VECTORS_USER') ?: 'vectors',
                            getenv('VECTORS_PASSWORD') ?: '',
                            [
                                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                                // Pas de ATTR_PERSISTENT : instable en Apache
                                // mod_php avec pdo_pgsql (connexions bloquées
                                // entre workers). Coût re-connect ~5-10 ms,
                                // négligeable vs latence Voyage + Claude.
                            ]
                        );
                    } catch (\PDOException $e) {
                        // On log dans les erreurs Apache mais on ne fait pas
                        // échouer la construction du service — fallback MySQL.
                        error_log('[AiLibrarian] pgvector indisponible, fallback MySQL : ' . $e->getMessage());
                        $pgvector = null;
                    }
                }

                return new AnswerService(
                    $container->get('Omeka\ApiManager'),
                    $container->get('Omeka\Connection'),
                    $container->get(EmbeddingProviderInterface::class),
                    $apiKey !== '' ? $apiKey : null,
                    $model,
                    $pgvector
                );
            },

            // Service Agentic (Anthropic Recipe : Query Understanding +
            // Multi-Query + Rerank + Generation). Utilise AnswerService pour
            // le retrieval bas-niveau et Claude Haiku pour l'analyse de query.
            // Cf. docs/architecture-ia.md et task #53.
            AgenticAnswerService::class => function ($container) {
                $settings = $container->get('Omeka\Settings');
                $apiKey = $settings->get('ailibrarian_anthropic_api_key')
                    ?: (getenv('ANTHROPIC_API_KEY') ?: null);
                $modelOpus = $settings->get('ailibrarian_anthropic_model')
                    ?: (getenv('ANTHROPIC_MODEL') ?: 'claude-opus-4-8');
                // ID versionné exact requis par l'API Anthropic. Le shortcut
                // "claude-haiku-4-5" peut ne pas être reconnu. Utiliser
                // toujours l'ID daté YYYYMMDD sauf override explicite.
                $modelHaiku = getenv('ANTHROPIC_MODEL_HAIKU') ?: 'claude-haiku-4-5-20251001';
                $voyageKey = $settings->get('ailibrarian_voyage_api_key')
                    ?: (getenv('VOYAGE_API_KEY') ?: null);

                // V1.9 : fallback Groq (gpt-oss-120b) quand Anthropic HS.
                // Lit GROQ_API_KEY et GROQ_MODEL depuis l'env. Optionnel : si
                // absent, le fallback ne se declenche pas.
                $groqKey = $settings->get('ailibrarian_groq_api_key')
                    ?: (getenv('GROQ_API_KEY') ?: null);
                $groqModel = getenv('GROQ_MODEL') ?: 'openai/gpt-oss-120b';

                return new AgenticAnswerService(
                    $container->get(AnswerService::class),
                    $container->get('Omeka\ApiManager'),
                    $apiKey !== '' ? $apiKey : null,
                    $modelOpus,
                    $modelHaiku,
                    $voyageKey !== '' ? $voyageKey : null,
                    $container->get(KnowledgeStore::class),
                    $groqKey !== '' ? $groqKey : null,
                    $groqModel,
                    $container->get(SynthesisStore::class),
                    $container->get(SynthesisCollege::class),
                    $container->get(LlmRouter::class)  // V2.0.5 multi-provider
                );
            },
        ],
    ],
];
