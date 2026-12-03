<?php

namespace AiLibrarian\Service\LlmProvider;

/**
 * V2.0.5 - Contrat commun des fournisseurs LLM.
 *
 * Les 3 roles supportes :
 *   - 'composeur' : generation de la synthese principale (qualite editoriale, FR, raisonnement)
 *   - 'college'   : critique courte en JSON strict (verdict + confidence, rapide)
 *   - 'analyzer'  : query understanding (classification, extraction entites)
 *
 * Chaque provider declare quels roles il peut remplir et quel modele il
 * utilise pour chacun. Le LlmRouter orchestre les fallbacks dans un ordre
 * configurable par role.
 */
interface LlmProviderInterface
{
    public const ROLE_COMPOSEUR = 'composeur';
    public const ROLE_COLLEGE = 'college';
    public const ROLE_ANALYZER = 'analyzer';

    public function getName(): string;

    public function isAvailable(): bool;

    public function supports(string $role): bool;

    public function getModelForRole(string $role): ?string;

    /**
     * Appel bloquant. Retourne la reponse text brute.
     *
     * @param string $role
     * @param string $system Prompt systeme
     * @param array $messages Format Anthropic/OpenAI : [{role, content}, ...]
     * @param int $maxTokens
     * @throws LlmTemporaryException Si l'erreur est recuperable (crédit, rate limit, 5xx)
     *                               -> le router doit basculer sur le suivant
     * @throws \Throwable Pour les erreurs non recuperables (bug, 400 syntaxe...)
     */
    public function call(string $role, string $system, array $messages, int $maxTokens): string;
}

/**
 * Signale une erreur temporaire qui autorise le router a tenter un autre
 * provider. Credit epuise, rate limit, timeout, 5xx, etc.
 */
class LlmTemporaryException extends \RuntimeException {}
