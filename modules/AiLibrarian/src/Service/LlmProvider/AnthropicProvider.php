<?php

namespace AiLibrarian\Service\LlmProvider;

use Anthropic\Client as AnthropicClient;

class AnthropicProvider implements LlmProviderInterface
{
    private ?string $apiKey;
    private array $modelsByRole;

    public function __construct(
        ?string $apiKey,
        string $modelOpus = 'claude-opus-4-8',
        string $modelHaiku = 'claude-haiku-4-5-20251001'
    ) {
        $this->apiKey = $apiKey;
        $this->modelsByRole = [
            self::ROLE_COMPOSEUR => $modelOpus,
            self::ROLE_COLLEGE => $modelHaiku,
            self::ROLE_ANALYZER => $modelHaiku,
        ];
    }

    public function getName(): string { return 'anthropic'; }

    public function isAvailable(): bool { return !empty($this->apiKey); }

    public function supports(string $role): bool { return isset($this->modelsByRole[$role]); }

    public function getModelForRole(string $role): ?string { return $this->modelsByRole[$role] ?? null; }

    public function call(string $role, string $system, array $messages, int $maxTokens): string
    {
        $model = $this->getModelForRole($role);
        if (!$model) throw new \InvalidArgumentException("role '{$role}' non supporte par anthropic");

        try {
            $client = new AnthropicClient(apiKey: $this->apiKey);
            $msg = $client->messages->create(
                model: $model,
                maxTokens: $maxTokens,
                system: $system,
                messages: $messages,
            );
            foreach ($msg->content as $block) {
                if ($block->type === 'text') return $block->text;
            }
            return '';
        } catch (\Throwable $e) {
            $m = $e->getMessage();
            if (stripos($m, 'credit balance') !== false
                || stripos($m, 'insufficient') !== false
                || stripos($m, 'quota') !== false
                || stripos($m, 'rate_limit') !== false
                || stripos($m, '429') !== false
                || stripos($m, '529') !== false
                || stripos($m, 'overloaded') !== false) {
                throw new LlmTemporaryException('anthropic: ' . mb_substr($m, 0, 200), 0, $e);
            }
            throw $e;
        }
    }
}
