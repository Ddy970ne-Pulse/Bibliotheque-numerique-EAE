<?php

namespace AiLibrarian\Service;

use AiLibrarian\Service\LlmProvider\LlmProviderInterface;
use AiLibrarian\Service\LlmProvider\LlmTemporaryException;

/**
 * V2.0.5 - LlmRouter : orchestrateur multi-provider avec fallback automatique.
 *
 * Pour chaque role (composeur, college, analyzer), on definit un ordre de
 * preference. Le router essaie dans l'ordre, et bascule sur le suivant si :
 *   - le provider n'est pas disponible (pas de cle API)
 *   - il ne supporte pas le role demande
 *   - il remonte une LlmTemporaryException (credit, rate limit, 5xx)
 *
 * Les erreurs non recuperables (prompt mal forme, 400 syntaxe) ne basculent
 * pas : elles sont remontees telles quelles.
 *
 * Configuration via env (modules/AiLibrarian/config/module.config.php) :
 *   LLM_ORDER_COMPOSEUR = "anthropic,gemini,groq,openrouter"
 *   LLM_ORDER_COLLEGE   = "groq,gemini,anthropic,openrouter"
 *   LLM_ORDER_ANALYZER  = "anthropic,groq,gemini,openrouter"
 */
class LlmRouter
{
    /** @var array<string, LlmProviderInterface> */
    private array $providers = [];

    /** @var array<string, string[]>  role => [providerName, ...] ordonne */
    private array $orderByRole;

    /** @var callable|null  function(string $msg) : void */
    private $logger = null;

    public function __construct(array $providers = [], array $orderByRole = [])
    {
        foreach ($providers as $p) {
            if ($p instanceof LlmProviderInterface) {
                $this->providers[$p->getName()] = $p;
            }
        }
        $this->orderByRole = $orderByRole ?: [
            LlmProviderInterface::ROLE_COMPOSEUR => ['anthropic', 'gemini', 'groq', 'openrouter'],
            LlmProviderInterface::ROLE_COLLEGE   => ['groq', 'gemini', 'anthropic', 'openrouter'],
            LlmProviderInterface::ROLE_ANALYZER  => ['anthropic', 'groq', 'gemini', 'openrouter'],
        ];
    }

    public function setLogger(callable $logger): void { $this->logger = $logger; }

    private function log(string $msg): void
    {
        if ($this->logger) ($this->logger)($msg);
    }

    /**
     * Appelle le premier provider dispo pour ce role. Bascule sur le suivant
     * en cas d'erreur temporaire (credit, rate limit, 5xx).
     *
     * @return array{text:string, provider:string, model:string} Le texte retourne + metadata
     */
    public function call(string $role, string $system, array $messages, int $maxTokens): array
    {
        $order = $this->orderByRole[$role] ?? [];
        if (empty($order)) {
            throw new \InvalidArgumentException("aucun ordre configure pour le role '{$role}'");
        }

        $errors = [];
        foreach ($order as $providerName) {
            $provider = $this->providers[$providerName] ?? null;
            if (!$provider) { $errors[$providerName] = 'inconnu'; continue; }
            if (!$provider->isAvailable()) { $errors[$providerName] = 'cle manquante'; continue; }
            if (!$provider->supports($role)) { $errors[$providerName] = 'role non supporte'; continue; }

            $model = $provider->getModelForRole($role);
            try {
                $t0 = microtime(true);
                $text = $provider->call($role, $system, $messages, $maxTokens);
                $dur = (int) ((microtime(true) - $t0) * 1000);
                $this->log("[LlmRouter] role={$role} provider={$providerName} model={$model} duration={$dur}ms OK");
                return [
                    'text' => $text,
                    'provider' => $providerName,
                    'model' => $model,
                    'duration_ms' => $dur,
                ];
            } catch (LlmTemporaryException $e) {
                $errors[$providerName] = 'TEMP: ' . $e->getMessage();
                $this->log("[LlmRouter] role={$role} provider={$providerName} TEMP → fallback suivant : " . mb_substr($e->getMessage(), 0, 150));
                continue;
            } catch (\Throwable $e) {
                $errors[$providerName] = 'FATAL: ' . $e->getMessage();
                $this->log("[LlmRouter] role={$role} provider={$providerName} FATAL : " . mb_substr($e->getMessage(), 0, 150));
                throw $e;
            }
        }

        throw new \RuntimeException(
            "Aucun provider dispo pour role '{$role}'. Essais : " .
            json_encode($errors, JSON_UNESCAPED_UNICODE)
        );
    }

    /**
     * Donne l'ordre configure pour un role (pour debug/dashboard admin).
     */
    public function getOrderForRole(string $role): array
    {
        $out = [];
        foreach ($this->orderByRole[$role] ?? [] as $name) {
            $p = $this->providers[$name] ?? null;
            $out[] = [
                'name' => $name,
                'available' => $p ? $p->isAvailable() : false,
                'supports_role' => $p ? $p->supports($role) : false,
                'model' => $p ? $p->getModelForRole($role) : null,
            ];
        }
        return $out;
    }
}
