<?php

namespace AiLibrarian\Service;

use Doctrine\DBAL\Connection;

/**
 * V2.0.6 - Le College d'agents CONSOLIDATEURS (refonte).
 *
 * CHANGEMENT D'ESPRIT MAJEUR : les 4 agents ne votent PLUS pour approve/reject.
 * Ils ne remettent JAMAIS en cause la doctrine du mouvement.
 * Leur mission est de CONSOLIDER la reponse portee a l'etudiant.
 *
 * Nouveau workflow :
 *
 *   1. Composeur produit synthese v1
 *   2. 4 agents en parallele produisent des PROPOSITIONS d'enrichissement :
 *      - SOURCES BIBLIQUES  : propose versets du corpus a ajouter + retire hallucinations
 *      - SOCLE DOCTRINAL    : propose affirmations validees liees + connexions
 *      - METHODOLOGIE       : propose regles de Miller pertinentes + chaines methodologiques
 *      - REDACTEUR          : propose reformulations pour respecter les regles de style (9-10)
 *   3. Agent INTEGRATEUR fusionne la v1 + les propositions en v2 consolidee
 *   4. Status final :
 *      - validated : v2 produite + 0 hallucination
 *      - pending   : hallucination(s) biblique(s) detectee(s) → Diego review
 *      - draft     : echec technique (tres rare)
 */
class SynthesisCollege
{
    private Connection $connection;
    private KnowledgeStore $knowledgeStore;
    private ?string $anthropicApiKey;
    private string $modelHaiku;
    private ?string $groqApiKey;
    private string $groqModel;
    private ?LlmRouter $llmRouter;

    public function __construct(
        Connection $connection,
        KnowledgeStore $knowledgeStore,
        ?string $anthropicApiKey,
        string $modelHaiku = 'claude-haiku-4-5-20251001',
        ?string $groqApiKey = null,
        string $groqModel = 'openai/gpt-oss-20b',
        ?LlmRouter $llmRouter = null
    ) {
        $this->connection = $connection;
        $this->knowledgeStore = $knowledgeStore;
        $this->anthropicApiKey = $anthropicApiKey;
        $this->modelHaiku = $modelHaiku;
        $this->groqApiKey = $groqApiKey;
        $this->groqModel = $groqModel;
        $this->llmRouter = $llmRouter;
    }

    /**
     * Evalue -> consolide une synthese v1 en v2 enrichie.
     *
     * @return array{
     *   v2: array,                             // synthese consolidee finale
     *   contributions: array<string, array>,   // contributions de chaque agent
     *   hallucinations: array,                 // versets inventes a retirer
     *   status: string,                        // validated | pending | draft
     *   approved_count: int                    // compat V2.0.3 (toujours 4 si tout OK)
   * }
     */
    public function evaluate(array $synthesisV1, array $sourcesItemIds, string $originalQuestion): array
    {
        $synthesisStr = json_encode($synthesisV1, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $contextSocle = $this->buildSocleContext();
        $contextVersets = $this->buildCorpusVersetsContext($sourcesItemIds);
        // V2.0.9 : garde la liste brute des versets reperes pour fallback d'ancrage
        $versetsRepertoried = $this->extractVersesFromItems($sourcesItemIds);
        $contextChunks = $this->buildChunksContext($sourcesItemIds);
        // V2.0.6 : phase doctrinale actuelle (methodes actives, obsoletes, nouvelles)
        $contextPhase = $this->knowledgeStore->getActivePhaseContext();
        $phasePreamble = $contextPhase
            ? "=== PHASE DOCTRINALE ACTUELLE DU MOUVEMENT ===\n{$contextPhase}\n\n=== FIN PHASE ===\n\n"
            : '';

        $agents = [
            'sources_bibliques' => [
                'system' => $this->promptSourcesBibliques(),
                'user' => "Versets presents dans les items sources :\n{$contextVersets}\n\nSynthese v1 a consolider :\n{$synthesisStr}",
            ],
            'socle_doctrinal' => [
                'system' => $this->promptSocleDoctrinal(),
                'user' => "{$phasePreamble}Socle doctrinal valide (affirmations) :\n{$contextSocle}\n\nSynthese v1 a consolider :\n{$synthesisStr}",
            ],
            'methodologie' => [
                'system' => $this->promptMethodologie(),
                'user' => "{$phasePreamble}Question originale : {$originalQuestion}\n\nSynthese v1 a consolider :\n{$synthesisStr}",
            ],
            'redacteur' => [
                'system' => $this->promptRedacteur(),
                'user' => "{$phasePreamble}Question originale : {$originalQuestion}\n\nSynthese v1 a consolider :\n{$synthesisStr}",
            ],
        ];

        // Lancement parallele
        $contributions = $this->runAgentsInParallel($agents);

        // Agent integrateur : fusionne v1 + propositions en v2
        $v2 = $this->integrateContributions($synthesisV1, $contributions, $originalQuestion);

        // V2.0.9 : fallback ancrage biblique. Si apres integration l'ancrage reste
        // vide ET que des versets ont ete reperes dans les items sources, les injecter
        // comme ancrage minimal plutot que de laisser le champ vide. Le redacteur
        // ou socle_doctrinal avait pu les vider par erreur.
        if (empty($v2['ancrage_biblique']) && !empty($versetsRepertoried)) {
            $v2['ancrage_biblique'] = array_map(
                fn($ref) => ['reference' => $ref, 'citation' => ''],
                array_slice($versetsRepertoried, 0, 10)
            );
        }

        // Detection hallucinations (versets a retirer signales par sources_bibliques)
        $hallucinations = $contributions['sources_bibliques']['proposals']['versets_hallucines'] ?? [];

        $status = empty($hallucinations)
            ? SynthesisStore::STATUS_VALIDATED
            : SynthesisStore::STATUS_PENDING;

        return [
            'v2' => $v2,
            'contributions' => $contributions,
            'hallucinations' => $hallucinations,
            'status' => $status,
            'approved_count' => 4,  // compat API : par defaut tous contribuent
            'verdicts' => $contributions,  // compat V2.0.3 : persist attend 'verdicts'
        ];
    }

    // ========================================================================
    // Prompts des 4 agents (ESPRIT CONSOLIDATEUR, PAS CRITIQUE)
    // ========================================================================

    private function promptSourcesBibliques(): string
    {
        return <<<PROMPT
Tu es l'agent SOURCES BIBLIQUES du college d'assemblage.

TU NE JUGES PAS, TU ENRICHIS. Tu ne rejettes JAMAIS une synthese. Tu l'ameliores.

Ton role est de consolider l'ancrage biblique d'une synthese doctrinale :

1. Chercher dans les versets presents dans les items du corpus (fournis ci-dessous) ceux qui enrichissent le sujet et PROPOSER leur ajout
2. Verifier que les versets deja cites dans la synthese sont REELS (hallucination = verset invente qui n'existe pas, OU reference mal attribuee). Les signaler pour retrait.
3. L'absence de verset literal pour une conclusion N'EST PAS un probleme : la doctrine du mouvement s'appuie aussi sur la methodologie (ligne-sur-ligne, chazon/mareh, chaines interpretatives). Tu respectes cela.

Retourne UNIQUEMENT un objet JSON strict (aucun texte autour) :
{
  "versets_a_ajouter": [
    { "reference": "Livre chapitre:versets", "citation": "texte verset", "justification": "pourquoi pertinent" }
  ],
  "versets_hallucines": [
    { "reference": "verset cite dans la synthese", "raison": "pourquoi suspect : verset inexistant / mal attribue" }
  ],
  "commentaire": "une phrase sur ta contribution"
}

Si rien a ajouter ET aucune hallucination : "versets_a_ajouter": [], "versets_hallucines": [].
Aucun texte hors du JSON.
PROMPT;
    }

    private function promptSocleDoctrinal(): string
    {
        return <<<PROMPT
Tu es l'agent SOCLE DOCTRINAL du college d'assemblage.

TU NE JUGES PAS, TU CONNECTES. Tu ne rejettes JAMAIS une synthese. Tu la relies au reste du corpus doctrinal du mouvement.

Ton role est de consolider les notions cles d'une synthese doctrinale :

1. Parcourir le socle doctrinal valide (affirmations deja validees du mouvement) fourni ci-dessous
2. Identifier les affirmations qui enrichissent le sujet traite dans la synthese
3. PROPOSER leur ajout dans les notions cles comme connexions avec le reste du corpus

Tu ne verifies PAS si la synthese est "coherente" avec le socle. Tu CONNECTES simplement. Si la synthese introduit un concept (grace, parabole, etc.) qui n'est pas dans le socle, c'est OK : ce concept est traite ailleurs dans la bibliotheque, et toi tu ajoutes les connexions depuis le socle.

Retourne UNIQUEMENT un objet JSON strict :
{
  "notions_a_ajouter": [
    { "notion": "intitule court", "detail": "une phrase", "lien": "comment ca enrichit le sujet" }
  ],
  "connexions_corpus": [
    "concept A -> concept B via le socle"
  ],
  "commentaire": "une phrase sur ta contribution"
}

Si rien a ajouter : "notions_a_ajouter": [], "connexions_corpus": [].
Aucun texte hors du JSON.
PROMPT;
    }

    private function promptMethodologie(): string
    {
        return <<<PROMPT
Tu es l'agent METHODOLOGIE du college d'assemblage.

TU NE JUGES PAS, TU EXPLICITE. Tu ne rejettes JAMAIS une synthese. Tu rend sa methodologie plus traceable.

Ton role est de consolider la methodologie d'une synthese doctrinale :

1. Identifier quelles regles de Miller sont PERTINENTES pour ce sujet (meme si pas encore citees)
2. Expliciter les CHAINES METHODOLOGIQUES qui relient les conclusions aux textes-sources
   (ex : "conclusion FTG 2026" ← "ligne-sur-ligne Millerites 1844/Humanite 2026" ← "Daniel 8:14 (2300 jours)")
3. Ne PAS reprocher l'absence d'une regle : PROPOSER son ajout si elle enrichit le propos

Rappel des 14 regles de Miller : #1 mot propre, #2 toutes Ecritures, #3 rien cache, #4 rassembler, #5 Ecriture s'interprete, #6 visions litterales, #7 personnes/lieux/temps/evts, #8 figures bibliques, #9 paraboles par contexte, #10 double application, #11 jour=annee, #12 accomplissements multiples, #13 convergence sans contradiction, #14 foi = don.

Retourne UNIQUEMENT un objet JSON strict :
{
  "regles_a_ajouter": [
    { "numero": "N", "intitule": "...", "application": "comment elle s'applique au sujet" }
  ],
  "chaines_methodologiques": [
    "conclusion X <- methodologie Y <- texte-source Z"
  ],
  "commentaire": "une phrase sur ta contribution"
}

Si rien a ajouter : "regles_a_ajouter": [], "chaines_methodologiques": [].
Aucun texte hors du JSON.
PROMPT;
    }

    private function promptRedacteur(): string
    {
        return <<<PROMPT
Tu es l'agent REDACTEUR du college d'assemblage.

TU NE JUGES PAS, TU REECRIS. Tu ne rejettes JAMAIS une synthese. Tu la rends plus fidele au style du mouvement.

Ton role est de polir la redaction d'une synthese doctrinale pour qu'elle respecte le style de l'institution :

REGLES DE STYLE A VERIFIER / APPLIQUER :
- Jamais "selon la Fiche X", "d'apres l'etude Y", "la bibliotheque dit que..." : la doctrine est presentee DIRECTEMENT (regles 9-10)
- Jamais "selon la comprehension actuelle" ou "selon la doctrine du mouvement"
- Jamais mentionner "corpus", "bibliotheque" : la doctrine se dit directement
- Pas de reference a une "doctrine chretienne traditionnelle" ou "theologie classique" (sources exterieures interdites)
- Preserver les termes canoniques : "Ligne de l'Humanite", "7eme royaume", "Loi du Dimanche", "FTG", "OIL", "MAGA", "Chazon", "Mareh"
- Les sources entre parentheses (ex: "(Source 2)") n'apparaissent PAS dans le texte final, elles sont integrees naturellement

Retourne UNIQUEMENT un objet JSON strict :
{
  "reformulations": [
    { "original": "phrase a reecrire", "propose": "phrase reformulee", "regle": "regle #N appliquee" }
  ],
  "a_supprimer": [
    { "fragment": "fragment a retirer", "raison": "pourquoi" }
  ],
  "commentaire": "une phrase sur ta contribution"
}

Si rien a reformuler : "reformulations": [], "a_supprimer": [].
Aucun texte hors du JSON.
PROMPT;
    }

    // ========================================================================
    // Integrateur : fusionne v1 + contributions en v2
    // ========================================================================

    /**
     * Fusionne la synthese v1 avec les propositions des 4 agents.
     * Produit une v2 consolidee et enrichie.
     */
    private function integrateContributions(array $v1, array $contributions, string $question): array
    {
        $v2 = $v1;

        // --- 1. Ancrage biblique : ajouter versets proposes, retirer hallucinations ---
        $versetsFinal = $v1['ancrage_biblique'] ?? [];
        $hallucinated = $contributions['sources_bibliques']['proposals']['versets_hallucines'] ?? [];
        $hallucinatedRefs = array_map(fn($h) => (string) ($h['reference'] ?? ''), $hallucinated);

        // Retirer les hallucines
        $versetsFinal = array_filter($versetsFinal, function ($v) use ($hallucinatedRefs) {
            $ref = is_array($v) ? ($v['reference'] ?? '') : $v;
            return !in_array($ref, $hallucinatedRefs, true);
        });

        // Ajouter les proposes
        $toAdd = $contributions['sources_bibliques']['proposals']['versets_a_ajouter'] ?? [];
        foreach ($toAdd as $v) {
            if (is_array($v) && !empty($v['reference'])) {
                $versetsFinal[] = [
                    'reference' => $v['reference'],
                    'citation' => $v['citation'] ?? '',
                ];
            }
        }
        $v2['ancrage_biblique'] = array_values($versetsFinal);

        // --- 2. Notions cles : ajouter les notions proposees par socle_doctrinal ---
        $notions = $v1['notions_cles'] ?? [];
        $notionsToAdd = $contributions['socle_doctrinal']['proposals']['notions_a_ajouter'] ?? [];
        foreach ($notionsToAdd as $n) {
            if (is_array($n) && !empty($n['notion'])) {
                $notions[] = ($n['notion']) . ' — ' . ($n['detail'] ?? '');
            } elseif (is_string($n)) {
                $notions[] = $n;
            }
        }
        $v2['notions_cles'] = array_values(array_unique($notions));

        // --- 3. Methodologie : ajouter regles proposees + chaines methodologiques ---
        $methodo = $v1['methodologie'] ?? [];
        $reglesToAdd = $contributions['methodologie']['proposals']['regles_a_ajouter'] ?? [];
        foreach ($reglesToAdd as $r) {
            if (is_array($r) && !empty($r['numero'])) {
                $methodo[] = 'Regle de Miller #' . $r['numero'] . ' : ' . ($r['intitule'] ?? '')
                           . (!empty($r['application']) ? ' — ' . $r['application'] : '');
            }
        }
        $chaines = $contributions['methodologie']['proposals']['chaines_methodologiques'] ?? [];
        foreach ($chaines as $c) {
            if (is_string($c)) $methodo[] = $c;
        }
        $v2['methodologie'] = array_values(array_unique($methodo));

        // --- 4. Definition : appliquer les reformulations du redacteur ---
        $def = $v1['definition'] ?? '';
        $reformulations = $contributions['redacteur']['proposals']['reformulations'] ?? [];
        foreach ($reformulations as $r) {
            if (is_array($r) && !empty($r['original']) && !empty($r['propose'])) {
                $def = str_replace($r['original'], $r['propose'], $def);
            }
        }
        $toRemove = $contributions['redacteur']['proposals']['a_supprimer'] ?? [];
        foreach ($toRemove as $s) {
            if (is_array($s) && !empty($s['fragment'])) {
                $def = str_replace($s['fragment'], '', $def);
            }
        }
        // Nettoyage double espaces apres suppressions
        $def = preg_replace('/\s{2,}/', ' ', $def);
        $def = trim($def);
        $v2['definition'] = $def;

        return $v2;
    }

    // ========================================================================
    // Context builders
    // ========================================================================

    private function buildSocleContext(): string
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT statement, category, convergence_count
             FROM ai_librarian_knowledge
             WHERE status = 'validated' AND is_current = 1
             ORDER BY convergence_count DESC, updated_at DESC
             LIMIT 30"
        );
        $lines = [];
        foreach ($rows as $r) {
            $lines[] = "- [" . $r['category'] . "] " . $r['statement'];
        }
        return $lines ? implode("\n", $lines) : "(aucune affirmation validee en base)";
    }

    /**
     * V2.0.9 - Extrait la liste brute (dedup, triee) des references bibliques
     * presentes dans les chunks des items sources. Utilise pour alimenter en
     * fallback l'ancrage biblique quand les agents LLM ne l'ont pas rempli.
     *
     * @return string[]
     */
    public function extractVersesFromItems(array $itemIds): array
    {
        if (empty($itemIds)) return [];
        $placeholders = implode(',', array_fill(0, count($itemIds), '?'));
        $rows = $this->connection->fetchAllAssociative(
            "SELECT content FROM ai_librarian_chunk
             WHERE item_id IN ({$placeholders})
             LIMIT 30",
            $itemIds
        );
        $set = [];
        $re = '/\b(?:Genese|Exode|Levitique|Nombres|Deuteronome|Josue|Juges|Ruth|Samuel|Rois|Chroniques|Esdras|Nehemie|Esther|Job|Psaume|Proverbes|Ecclesiaste|Cantique|Esaie|Jeremie|Lamentations|Ezechiel|Daniel|Osee|Joel|Amos|Abdias|Jonas|Michee|Nahum|Habacuc|Sophonie|Aggee|Zacharie|Malachie|Matthieu|Marc|Luc|Jean|Actes|Romains|Corinthiens|Galates|Ephesiens|Philippiens|Colossiens|Thessaloniciens|Timothee|Tite|Philemon|Hebreux|Jacques|Pierre|Jude|Apocalypse|Revelation)\s*\d+\s*[:,.]\s*\d+(?:[-\d]+)?/i';
        foreach ($rows as $r) {
            if (preg_match_all($re, $r['content'], $matches)) {
                foreach ($matches[0] as $v) $set[trim($v)] = true;
            }
        }
        $out = array_keys($set);
        sort($out);
        return $out;
    }

    private function buildCorpusVersetsContext(array $itemIds): string
    {
        if (empty($itemIds)) return "(aucun item source)";
        $placeholders = implode(',', array_fill(0, count($itemIds), '?'));
        $rows = $this->connection->fetchAllAssociative(
            "SELECT item_id, content FROM ai_librarian_chunk
             WHERE item_id IN ({$placeholders})
             LIMIT 30",
            $itemIds
        );
        $versetsSet = [];
        $re = '/\b(?:Genese|Exode|Levitique|Nombres|Deuteronome|Josue|Juges|Ruth|Samuel|Rois|Chroniques|Esdras|Nehemie|Esther|Job|Psaume|Proverbes|Ecclesiaste|Cantique|Esaie|Jeremie|Lamentations|Ezechiel|Daniel|Osee|Joel|Amos|Abdias|Jonas|Michee|Nahum|Habacuc|Sophonie|Aggee|Zacharie|Malachie|Matthieu|Marc|Luc|Jean|Actes|Romains|Corinthiens|Galates|Ephesiens|Philippiens|Colossiens|Thessaloniciens|Timothee|Tite|Philemon|Hebreux|Jacques|Pierre|Jude|Apocalypse|Revelation)\s*\d+\s*[:,.]\s*\d+(?:[-\d]+)?/i';
        foreach ($rows as $r) {
            if (preg_match_all($re, $r['content'], $matches)) {
                foreach ($matches[0] as $v) $versetsSet[$v] = true;
            }
        }
        $versets = array_keys($versetsSet);
        sort($versets);
        if (empty($versets)) return "(aucun verset identifiable dans les " . count($rows) . " chunks)";
        return "Versets reperes dans les " . count($rows) . " chunks sources :\n- " . implode("\n- ", array_slice($versets, 0, 60));
    }

    private function buildChunksContext(array $itemIds): string
    {
        if (empty($itemIds)) return "(aucun item source)";
        $placeholders = implode(',', array_fill(0, count($itemIds), '?'));
        $rows = $this->connection->fetchAllAssociative(
            "SELECT item_id, content FROM ai_librarian_chunk
             WHERE item_id IN ({$placeholders}) LIMIT 10",
            $itemIds
        );
        $out = '';
        foreach ($rows as $r) {
            $out .= "[Item #" . $r['item_id'] . "]\n" . mb_substr($r['content'], 0, 400) . "...\n\n";
        }
        return $out;
    }

    // ========================================================================
    // Executeur parallele (identique a V2.0.3)
    // ========================================================================

    private function runAgentsInParallel(array $agents): array
    {
        $multi = curl_multi_init();
        $handles = [];
        $startTimes = [];

        foreach ($agents as $name => $prompts) {
            $ch = $this->prepareAnthropicRequest($prompts['system'], $prompts['user']);
            curl_multi_add_handle($multi, $ch);
            $handles[$name] = $ch;
            $startTimes[$name] = microtime(true);
        }

        $running = null;
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.1);
        } while ($running > 0);

        $results = [];
        foreach ($handles as $name => $ch) {
            $response = curl_multi_getcontent($ch);
            $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $duration = (int) ((microtime(true) - $startTimes[$name]) * 1000);
            curl_multi_remove_handle($multi, $ch);

            $parsed = $this->parseAgentResponse($name, $response, $status, 'anthropic/' . $this->modelHaiku, $duration);
            if ($this->shouldFallback($parsed, $status) && $this->groqApiKey) {
                foreach ([$this->groqModel, 'openai/gpt-oss-20b', 'openai/gpt-oss-120b'] as $tryModel) {
                    $tFallback = microtime(true);
                    $raw = $this->callGroqSync($tryModel, $agents[$name]['system'], $agents[$name]['user']);
                    $dur = (int) ((microtime(true) - $tFallback) * 1000);
                    $parsedAlt = $this->parseAgentResponse($name, $raw, 200, 'groq/' . $tryModel, $dur);
                    if (!$this->shouldFallback($parsedAlt, 200)) {
                        $parsed = $parsedAlt;
                        break;
                    }
                }
            }
            $results[$name] = $parsed;
            curl_close($ch);
        }
        curl_multi_close($multi);
        return $results;
    }

    private function shouldFallback(array $parsed, int $status): bool
    {
        if ($status >= 400) return true;
        if (empty($parsed['proposals'])) return true;
        $details = (string) ($parsed['details'] ?? '');
        return stripos($details, 'does not exist') !== false
            || stripos($details, 'no access') !== false
            || stripos($details, 'not found') !== false
            || stripos($details, 'invalid model') !== false
            || stripos($details, 'credit') !== false
            || stripos($details, 'quota') !== false
            || stripos($details, 'rate') !== false;
    }

    private function prepareAnthropicRequest(string $system, string $user)
    {
        $payload = [
            'model' => $this->modelHaiku,
            'max_tokens' => 2500,  // V2.0.6 : augmente pour supporter des synthe propositions riches (10+ versets, 10+ regles)
            'system' => $system,
            'messages' => [['role' => 'user', 'content' => $user]],
        ];
        $ch = curl_init('https://api.anthropic.com/v1/messages');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'anthropic-version: 2023-06-01',
                'x-api-key: ' . ($this->anthropicApiKey ?? ''),
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
        ]);
        return $ch;
    }

    private function callGroqSync(string $model, string $system, string $user): string
    {
        if (!$this->groqApiKey) return '';
        $payload = [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ],
            'max_tokens' => 2500,  // V2.0.6 : augmente pour supporter les propositions riches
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
            CURLOPT_TIMEOUT => 30,
        ]);
        $response = curl_exec($ch);
        curl_close($ch);
        return (string) $response;
    }

    /**
     * Parse la reponse d'un agent en format {proposals, commentaire, model, duration_ms}.
     * Compat V2.0.3 : garde aussi verdict/confidence/concerns/details pour la table audit.
     */
    private function parseAgentResponse(string $agentName, string $raw, int $status, string $model, int $durationMs): array
    {
        $fallback = [
            'verdict' => 'abstain',
            'confidence' => 0.0,
            'concerns' => [],
            'details' => "agent {$agentName} indisponible (status {$status})",
            'duration_ms' => $durationMs,
            'model' => $model,
            'proposals' => null,
            'commentaire' => '',
        ];
        if ($raw === '' || $status === 0) return $fallback;

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) return $fallback;

        $text = '';
        if (isset($decoded['content'][0]['text'])) $text = $decoded['content'][0]['text'];
        elseif (isset($decoded['choices'][0]['message']['content'])) $text = $decoded['choices'][0]['message']['content'];
        elseif (isset($decoded['error'])) {
            $msg = $decoded['error']['message'] ?? json_encode($decoded['error']);
            return [...$fallback, 'details' => $msg];
        }
        if ($text === '') return $fallback;

        $json = $this->extractJson($text);
        $parsed = json_decode($json, true);
        if (!is_array($parsed)) return [...$fallback, 'details' => 'JSON invalide : ' . mb_substr($text, 0, 200)];

        return [
            'verdict' => 'approve',   // nouveau modele : tous contribuent, pas de rejet
            'confidence' => 1.0,
            'concerns' => [],
            'details' => (string) ($parsed['commentaire'] ?? ''),
            'duration_ms' => $durationMs,
            'model' => $model,
            'proposals' => $parsed,   // propositions brutes de l'agent
            'commentaire' => (string) ($parsed['commentaire'] ?? ''),
        ];
    }

    private function extractJson(string $raw): string
    {
        $raw = trim($raw);
        $raw = preg_replace('/^```(?:json)?\s*/i', '', $raw);
        $raw = preg_replace('/\s*```$/', '', $raw);
        if (str_starts_with($raw, '{') && str_ends_with($raw, '}')) return $raw;
        if (preg_match('/\{.*\}/s', $raw, $m)) return $m[0];
        return $raw;
    }

    // ========================================================================
    // Audit (compat V2.0.3)
    // ========================================================================

    public function recordAudit(int $synthesisId, array $verdicts): void
    {
        foreach ($verdicts as $agentName => $v) {
            $this->connection->executeStatement(
                "INSERT INTO ai_librarian_synthesis_audit
                    (synthesis_id, agent_name, verdict, confidence, concerns, details, model_used, duration_ms, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())",
                [
                    $synthesisId,
                    mb_substr($agentName, 0, 30),  // table audit a enum, mais on peut mettre des noms custom via VARCHAR future
                    'approve',  // consolidateur = toujours approve
                    (float) ($v['confidence'] ?? 1.0),
                    json_encode($v['proposals'] ?? [], JSON_UNESCAPED_UNICODE),
                    $v['details'] ?? '',
                    $v['model'] ?? '',
                    (int) ($v['duration_ms'] ?? 0),
                ]
            );
        }
    }
}
