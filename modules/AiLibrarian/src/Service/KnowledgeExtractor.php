<?php

namespace AiLibrarian\Service;

use Anthropic\Client as AnthropicClient;
use Doctrine\DBAL\Connection;
use Omeka\Api\Manager as ApiManager;

/**
 * KnowledgeExtractor — brique cognitive V1 du Living Doctrine Agent.
 *
 * Prend un item Omeka (fiche, transcription, PDF...) et en extrait, via
 * Claude Haiku, une structure JSON :
 *
 *   {
 *     "concepts":    [ {name, type, aliases, description}, ... ],
 *     "affirmations": [ {statement, category, concepts, sources}, ... ],
 *     "relations":   [ {subject, predicate, object}, ... ],
 *     "corrects":    [ {old_statement, new_statement, reason}, ... ]
 *   }
 *
 * L'extracteur n'ecrit RIEN en base : il retourne juste la structure. C'est
 * KnowledgeStore (V1.3) qui persiste, deduplique, incremente la convergence.
 *
 * Cette separation permet :
 *  - de tester l'extraction sans effet de bord ;
 *  - de rejouer l'extraction quand le prompt evolue, sans polluer la base ;
 *  - de brancher V2 (agent critique) entre extraction et persistance.
 *
 * Regles editorial imposees a Haiku :
 *  - Ne pas paraphraser, garder les termes canoniques du mouvement
 *  - Ne pas inventer (si l'affirmation n'est pas dans l'extrait, ne pas la
 *    creer meme si "on sait" que c'est la position doctrinale)
 *  - Ne pas melanger analyse et extraction : sortir uniquement du factuel
 *  - Signaler explicitement les mentions du type "corrige X" ou "auparavant
 *    on pensait X, maintenant on comprend Y"
 */
class KnowledgeExtractor
{
    private ApiManager $api;
    private Connection $connection;
    private ?string $anthropicApiKey;
    private string $modelHaiku;

    public function __construct(
        ApiManager $api,
        Connection $connection,
        ?string $anthropicApiKey,
        string $modelHaiku
    ) {
        $this->api = $api;
        $this->connection = $connection;
        $this->anthropicApiKey = $anthropicApiKey;
        $this->modelHaiku = $modelHaiku;
    }

    /**
     * Extrait la connaissance depuis un item Omeka.
     *
     * @return array{
     *   concepts: array<int, array{name:string, type:string, aliases:array, description:?string}>,
     *   affirmations: array<int, array{statement:string, category:string, concepts:array, sources:array}>,
     *   relations: array<int, array{subject:string, predicate:string, object:string}>,
     *   corrects: array<int, array{old_statement:string, new_statement:string, reason:string}>,
     *   meta: array{model:string, chunks_used:int, item_id:int, item_title:string}
     * }
     */
    public function extract(int $itemId): array
    {
        if (!$this->anthropicApiKey) {
            throw new \RuntimeException('ANTHROPIC_API_KEY absent : KnowledgeExtractor inutilisable');
        }

        // 1. Recupere l'item et ses metadonnees
        $item = $this->api->read('items', $itemId)->getContent();
        $title = $item->displayTitle();
        $classLabel = $item->resourceClass() ? $item->resourceClass()->label() : 'Item';
        $date = (string) ($item->value('dcterms:date') ?: '');
        $creator = (string) ($item->value('dcterms:creator') ?: '');

        // 2. Recupere tous les chunks (contenu textuel) de l'item
        $chunks = $this->connection->fetchAllAssociative(
            'SELECT id, content FROM ai_librarian_chunk
             WHERE item_id = ? ORDER BY chunk_index ASC',
            [$itemId]
        );
        if (empty($chunks)) {
            return $this->emptyResult($itemId, $title, 'aucun chunk indexe');
        }

        // 3. Concatene les chunks pour l'analyse (limite 30k car pour Haiku)
        $content = '';
        $chunksUsed = 0;
        foreach ($chunks as $c) {
            $add = $c['content'] . "\n\n";
            if (mb_strlen($content) + mb_strlen($add) > 30000) break;
            $content .= $add;
            $chunksUsed++;
        }

        // 4. Prompt Haiku
        $systemPrompt = $this->getSystemPrompt();
        $userPrompt = $this->buildUserPrompt($title, $classLabel, $date, $creator, $content);

        try {
            $raw = $this->callHaiku($systemPrompt, $userPrompt);
        } catch (\Throwable $e) {
            return $this->emptyResult($itemId, $title, 'erreur Haiku : ' . $e->getMessage());
        }

        $decoded = $this->parseJson($raw);
        if (!$decoded) {
            return $this->emptyResult($itemId, $title, 'JSON invalide de Haiku');
        }

        // 5. Nettoie et sourcise chaque affirmation avec les chunks
        $affirmations = [];
        foreach (($decoded['affirmations'] ?? []) as $a) {
            $affirmations[] = [
                'statement' => (string) ($a['statement'] ?? ''),
                'category' => (string) ($a['category'] ?? 'doctrinal'),
                'concepts' => array_values(array_map('strval', (array) ($a['concepts'] ?? []))),
                'sources' => $this->attributeSources($a['statement'] ?? '', $chunks, $itemId),
            ];
        }

        return [
            'concepts' => array_map(
                fn($c) => [
                    'name' => (string) ($c['name'] ?? ''),
                    'type' => (string) ($c['type'] ?? 'concept'),
                    'aliases' => array_values(array_map('strval', (array) ($c['aliases'] ?? []))),
                    'description' => isset($c['description']) ? (string) $c['description'] : null,
                ],
                (array) ($decoded['concepts'] ?? [])
            ),
            'affirmations' => $affirmations,
            'relations' => array_map(
                fn($r) => [
                    'subject' => (string) ($r['subject'] ?? ''),
                    'predicate' => (string) ($r['predicate'] ?? ''),
                    'object' => (string) ($r['object'] ?? ''),
                ],
                (array) ($decoded['relations'] ?? [])
            ),
            'corrects' => array_map(
                fn($c) => [
                    'old_statement' => (string) ($c['old_statement'] ?? ''),
                    'new_statement' => (string) ($c['new_statement'] ?? ''),
                    'reason' => (string) ($c['reason'] ?? ''),
                ],
                (array) ($decoded['corrects'] ?? [])
            ),
            'meta' => [
                'model' => $this->modelHaiku,
                'chunks_used' => $chunksUsed,
                'item_id' => $itemId,
                'item_title' => $title,
            ],
        ];
    }

    // ========================================================================
    // Prompts
    // ========================================================================

    private function getSystemPrompt(): string
    {
        return <<<PROMPT
Tu es un extracteur de connaissances doctrinales pour une bibliotheque numerique
d'un mouvement (post-adventiste). Ton role est de lire un texte et d'en sortir
STRICTEMENT ce qui y est ecrit, sous forme JSON structuree.

REGLES ABSOLUES :

1. Ne cite QUE ce qui est ecrit dans le texte fourni. Ne "corrige" pas, ne
   "complete" pas, ne "clarifie" pas depuis tes connaissances externes.

2. Si un point est marque "a peaufiner", "a verifier", "peut-etre" dans le
   texte, tu ne l'affirme PAS. Tu peux le marquer category="incertain".

3. Preserve les termes canoniques du mouvement : "Ligne de l'Humanite", "Roi
   du Nord", "7eme royaume", "Loi du Dimanche" (LD), "FTG" (Fin du Temps de
   Grace), "OIL" (Ordre International Liberal), etc. Ne les traduis pas et
   ne les paraphrases pas.

4. Ne mentionne JAMAIS le mot "corpus". Utilise "l'etude", "la fiche", "le
   texte".

5. Si le texte contient une phrase du type "auparavant on pensait X,
   maintenant on comprend Y" ou "correction : X est en realite Y", tu dois
   remplir le champ "corrects" avec {old, new, reason}.

6. Ne produis PAS d'affirmations vagues ou tautologiques ("le mouvement
   enseigne la verite", "la prophetie est importante"). Seulement du concret :
   personnes, dates, evenements, relations, corrections.

7. Une affirmation doit etre autoportante : lisible et comprehensible sans
   contexte externe.

FORMAT DE SORTIE : uniquement du JSON valide, aucun texte autour, aucune balise
markdown. Structure :

{
  "concepts": [
    {
      "name": "Biden",
      "type": "personne",
      "aliases": ["Joe Biden"],
      "description": "President americain 2020-2024, identifie comme premier president du 7eme royaume"
    }
  ],
  "affirmations": [
    {
      "statement": "Biden est le premier president du 7eme royaume prophetique.",
      "category": "doctrinal",
      "concepts": ["Biden", "7eme royaume"]
    }
  ],
  "relations": [
    {
      "subject": "Biden",
      "predicate": "est_le_premier_president_de",
      "object": "7eme royaume"
    }
  ],
  "corrects": [
    {
      "old_statement": "Trump n2 est le premier president du 7eme royaume",
      "new_statement": "Biden est le premier president du 7eme royaume",
      "reason": "Correction doctrinale attestee par Parminder Biant le 23/06/2026"
    }
  ]
}

Categories valides pour affirmations : doctrinal, prophetique, historique,
methodologique, correction, incertain.

Types valides pour concepts : personne, evenement, concept, date, lieu,
texte_biblique, royaume, mouvement.

Si le texte ne contient rien d'exploitable, retourne :
{"concepts": [], "affirmations": [], "relations": [], "corrects": []}
PROMPT;
    }

    private function buildUserPrompt(string $title, string $classLabel, string $date, string $creator, string $content): string
    {
        $meta = "Titre : {$title}\nType : {$classLabel}";
        if ($date !== '') $meta .= "\nDate : {$date}";
        if ($creator !== '') $meta .= "\nAuteur : {$creator}";

        return "{$meta}\n\n=== TEXTE A ANALYSER ===\n\n{$content}\n\n=== FIN DU TEXTE ===\n\n"
             . "Extrais les connaissances doctrinales de ce texte au format JSON specifie.";
    }

    // ========================================================================
    // Utilitaires
    // ========================================================================

    private function callHaiku(string $system, string $user): string
    {
        $client = new AnthropicClient(apiKey: $this->anthropicApiKey);
        $message = $client->messages->create(
            model: $this->modelHaiku,
            maxTokens: 4096,
            system: $system,
            messages: [['role' => 'user', 'content' => $user]],
        );
        foreach ($message->content as $block) {
            if ($block->type === 'text') return $block->text;
        }
        return '';
    }

    private function parseJson(string $raw): ?array
    {
        $raw = trim($raw);
        // Nettoie fences markdown si Haiku les a mis malgre les instructions
        $raw = preg_replace('/^```(?:json)?\s*/i', '', $raw);
        $raw = preg_replace('/\s*```$/', '', $raw);

        $decoded = json_decode($raw, true);
        if (is_array($decoded)) return $decoded;

        // Essaie de trouver le premier bloc {...} valide
        if (preg_match('/\{.*\}/s', $raw, $m)) {
            $decoded = json_decode($m[0], true);
            if (is_array($decoded)) return $decoded;
        }
        return null;
    }

    /**
     * Attribue les chunks sources pour une affirmation donnee. Cherche
     * le(s) chunk(s) qui contiennent la statement (ou une portion).
     */
    private function attributeSources(string $statement, array $chunks, int $itemId): array
    {
        if ($statement === '') return [];
        // Extrait 3-4 mots-cles significatifs du statement
        $keywords = $this->extractKeywords($statement);
        if (empty($keywords)) return [['item_id' => $itemId]];

        $matched = [];
        foreach ($chunks as $c) {
            $content = mb_strtolower($c['content']);
            $matches = 0;
            foreach ($keywords as $kw) {
                if (mb_strpos($content, $kw) !== false) $matches++;
            }
            if ($matches >= 2) {
                $matched[] = [
                    'item_id' => $itemId,
                    'chunk_id' => (int) $c['id'],
                    'extract' => mb_substr($c['content'], 0, 200),
                ];
                if (count($matched) >= 3) break;
            }
        }
        return $matched ?: [['item_id' => $itemId]];
    }

    private function extractKeywords(string $s): array
    {
        $s = mb_strtolower($s);
        $s = preg_replace('/[^a-z0-9àâäéèêëîïôöùûüç\s]/i', ' ', $s);
        $tokens = preg_split('/\s+/', trim($s));
        $stopwords = ['le', 'la', 'les', 'de', 'du', 'des', 'un', 'une', 'et',
            'ou', 'est', 'sont', 'a', 'au', 'aux', 'ce', 'cette', 'ces',
            'que', 'qui', 'dans', 'pour', 'par', 'sur', 'plus'];
        $kw = [];
        foreach ($tokens as $t) {
            if (mb_strlen($t) < 4) continue;
            if (in_array($t, $stopwords, true)) continue;
            $kw[] = $t;
            if (count($kw) >= 5) break;
        }
        return $kw;
    }

    private function emptyResult(int $itemId, string $title, string $reason): array
    {
        return [
            'concepts' => [],
            'affirmations' => [],
            'relations' => [],
            'corrects' => [],
            'meta' => [
                'model' => $this->modelHaiku,
                'chunks_used' => 0,
                'item_id' => $itemId,
                'item_title' => $title,
                'skipped_reason' => $reason,
            ],
        ];
    }
}
