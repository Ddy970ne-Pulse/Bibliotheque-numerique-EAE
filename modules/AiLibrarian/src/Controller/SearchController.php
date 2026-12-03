<?php

namespace AiLibrarian\Controller;

use AiLibrarian\Service\AgenticAnswerService;
use AiLibrarian\Service\AnswerService;
use Laminas\Http\Response;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\JsonModel;
use Laminas\View\Model\ViewModel;

/**
 * Recherche publique : recherche sémantique et assistant de questions/réponses
 * sourcé sur la bibliothèque.
 *
 * L'action /ask utilise par défaut AgenticAnswerService (Anthropic Recipe :
 * Query Understanding + Multi-Query + Rerank + Generation). Fallback sur
 * AnswerService::ask() classique si AGENTIC_ENABLED=false ou si le service
 * agentic échoue.
 */
class SearchController extends AbstractActionController
{
    private AnswerService $answerService;
    private AgenticAnswerService $agenticService;

    public function __construct(
        AnswerService $answerService,
        AgenticAnswerService $agenticService
    ) {
        $this->answerService = $answerService;
        $this->agenticService = $agenticService;
    }

    public function indexAction()
    {
        $query = (string) $this->params()->fromQuery('q', '');

        $results = [];
        if ($query !== '') {
            $results = $this->answerService->search($query);
        }

        return new ViewModel([
            'query' => $query,
            'results' => $results,
        ]);
    }

    /**
     * Question en langage naturel -> réponse sourcée par Claude, cloisonnée
     * à la bibliothèque indexée (voir docs/architecture-ia.md).
     *
     * Pipeline Agentic par défaut. Fallback AnswerService::ask() classique
     * si désactivé via AGENTIC_ENABLED=false ou en cas d'erreur.
     */
    public function askAction()
    {
        $query = (string) $this->params()->fromQuery('q', '');

        $answer = null;
        if ($query !== '') {
            $agenticEnabled = filter_var(
                getenv('AGENTIC_ENABLED') ?: '1', FILTER_VALIDATE_BOOL);

            if ($agenticEnabled) {
                try {
                    $answer = $this->agenticService->answer($query);
                } catch (\Throwable $e) {
                    error_log('[SearchController] Agentic échec, fallback classique : ' . $e->getMessage());
                    $answer = $this->answerService->ask($query);
                }
            } else {
                $answer = $this->answerService->ask($query);
            }
        }

        return new ViewModel([
            'query' => $query,
            'answer' => $answer,
        ]);
    }

    /**
     * Endpoint JSON pour l'interface Constellation Vivante V2 (et tout front
     * qui veut consommer l'agent RAG en programme). Retourne la reponse
     * structuree en 4 blocs : definition, notions_cles, ancrage_biblique,
     * methodologie. CORS ouvert pour permettre l'appel depuis un mockup
     * servi ailleurs pendant le dev.
     *
     * URL : /ai-librarian/ask-json?q=...
     */
    public function askJsonAction()
    {
        // CORS pour usage depuis le mockup en dev (http://localhost:8000)
        $response = $this->getResponse();
        $response->getHeaders()
            ->addHeaderLine('Access-Control-Allow-Origin', '*')
            ->addHeaderLine('Access-Control-Allow-Methods', 'GET, POST, OPTIONS')
            ->addHeaderLine('Access-Control-Allow-Headers', 'Content-Type');

        // Preflight OPTIONS
        if ($this->getRequest()->getMethod() === 'OPTIONS') {
            $response->setStatusCode(204);
            return $response;
        }

        // Support GET (?q=) et POST (JSON body {query, history})
        $query = (string) $this->params()->fromQuery('q', '');
        $history = [];
        if ($this->getRequest()->getMethod() === 'POST') {
            $rawBody = (string) $this->getRequest()->getContent();
            $body = json_decode($rawBody, true);
            if (is_array($body)) {
                $query = (string) ($body['query'] ?? $query);
                if (isset($body['history']) && is_array($body['history'])) {
                    // Chaque item doit avoir role in [user, assistant] et content string
                    foreach ($body['history'] as $msg) {
                        if (!is_array($msg)) continue;
                        $role = (string) ($msg['role'] ?? '');
                        $content = (string) ($msg['content'] ?? '');
                        if (in_array($role, ['user', 'assistant'], true) && $content !== '') {
                            $history[] = ['role' => $role, 'content' => $content];
                        }
                    }
                    // Cap : garder au max les 10 derniers echanges (20 messages) pour eviter
                    // que le contexte Opus n'explose. Les plus anciens sont drop.
                    if (count($history) > 20) {
                        $history = array_slice($history, -20);
                    }
                }
            }
        }

        if ($query === '') {
            return new JsonModel(['error' => 'query manquante (param q ou body.query)']);
        }

        $agenticEnabled = filter_var(
            getenv('AGENTIC_ENABLED') ?: '1', FILTER_VALIDATE_BOOL);

        if (!$agenticEnabled) {
            return new JsonModel(['error' => 'AGENTIC_ENABLED=false, endpoint indisponible']);
        }

        try {
            // V1.8 : historique passé pour supporter les follow-ups
            $result = $this->agenticService->answer($query, true, $history);
        } catch (\Throwable $e) {
            error_log('[SearchController] askJson echec : ' . $e->getMessage());
            return new JsonModel([
                'error' => 'echec generation',
                'detail' => $e->getMessage(),
            ]);
        }

        return new JsonModel([
            'query' => $query,
            'answer' => $result,
            'history_len' => count($history),
        ]);
    }

    /**
     * V2.0.9 - Debug endpoint pour auditer ce que la recherche remonte sur
     * une question : analyzer output, items/chunks matches, verdict de
     * recherche, sans appeler les LLMs du pipeline.
     *
     * URL : /ai-librarian/debug-sources?q=qu'est-ce+que+la+grace
     */
    public function debugSourcesAction()
    {
        $response = $this->getResponse();
        $response->getHeaders()
            ->addHeaderLine('Access-Control-Allow-Origin', '*')
            ->addHeaderLine('Access-Control-Allow-Methods', 'GET, OPTIONS');

        $query = (string) $this->params()->fromQuery('q', '');
        if ($query === '') return new JsonModel(['error' => 'q manquant']);

        try {
            $analysis = method_exists($this->agenticService, 'analyzeQueryPublic')
                ? $this->agenticService->analyzeQueryPublic($query)
                : ['note' => 'analyzeQueryPublic indisponible — ajouter la methode publique'];

            // Items trouves via la recherche classique du moteur
            $items = $this->answerService->search($query);
            $itemIds = array_map(fn($i) => $i['id'] ?? null, $items);
            $itemIds = array_values(array_filter($itemIds));

            // Chunks des items trouves (preview)
            $chunks = [];
            if (!empty($itemIds)) {
                $conn = $this->answerService->getConnection();
                if ($conn) {
                    $ph = implode(',', array_fill(0, count($itemIds), '?'));
                    $rows = $conn->fetchAllAssociative(
                        "SELECT item_id, chunk_index, SUBSTRING(content, 1, 300) AS preview
                         FROM ai_librarian_chunk WHERE item_id IN ({$ph})
                         ORDER BY item_id, chunk_index LIMIT 20",
                        $itemIds
                    );
                    $chunks = $rows;
                }
            }

            return new JsonModel([
                'query' => $query,
                'analysis' => $analysis,
                'item_count' => count($items),
                'item_ids' => $itemIds,
                'items' => array_slice($items, 0, 10),
                'chunks_preview' => $chunks,
            ]);
        } catch (\Throwable $e) {
            return new JsonModel(['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
        }
    }
}
