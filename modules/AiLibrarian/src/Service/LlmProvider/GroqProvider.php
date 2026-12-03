<?php

namespace AiLibrarian\Service\LlmProvider;

/**
 * Groq via API compatible OpenAI.
 */
class GroqProvider implements LlmProviderInterface
{
    private ?string $apiKey;
    private array $modelsByRole;

    public function __construct(
        ?string $apiKey,
        string $modelComposeur = 'openai/gpt-oss-120b',
        string $modelCollege = 'llama-3.3-70b-versatile'
    ) {
        $this->apiKey = $apiKey;
        $this->modelsByRole = [
            self::ROLE_COMPOSEUR => $modelComposeur,
            self::ROLE_COLLEGE => $modelCollege,
            self::ROLE_ANALYZER => $modelCollege,
        ];
    }

    public function getName(): string { return 'groq'; }
    public function isAvailable(): bool { return !empty($this->apiKey); }
    public function supports(string $role): bool { return isset($this->modelsByRole[$role]); }
    public function getModelForRole(string $role): ?string { return $this->modelsByRole[$role] ?? null; }

    public function call(string $role, string $system, array $messages, int $maxTokens): string
    {
        $model = $this->getModelForRole($role);
        if (!$model) throw new \InvalidArgumentException("role '{$role}' non supporte par groq");

        $openaiMsgs = [['role' => 'system', 'content' => $system]];
        foreach ($messages as $m) $openaiMsgs[] = ['role' => $m['role'], 'content' => $m['content']];

        $payload = [
            'model' => $model,
            'messages' => $openaiMsgs,
            'max_tokens' => $maxTokens,
            'temperature' => 0.2,
        ];
        $ch = curl_init('https://api.groq.com/openai/v1/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $this->apiKey,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
        ]);
        $resp = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if (in_array($status, [429, 500, 502, 503, 504], true)) {
            throw new LlmTemporaryException("groq HTTP {$status} : " . mb_substr((string) $resp, 0, 200));
        }
        if ($status === 404
            || ($status === 400 && (stripos((string) $resp, 'model') !== false
                || stripos((string) $resp, 'quota') !== false
                || stripos((string) $resp, 'not found') !== false))) {
            throw new LlmTemporaryException("groq model indisponible (HTTP {$status}) : " . mb_substr((string) $resp, 0, 200));
        }
        if ($status !== 200 || $resp === false) {
            throw new \RuntimeException("groq HTTP {$status} : " . mb_substr((string) $resp, 0, 300));
        }

        $d = json_decode($resp, true);
        $content = $d['choices'][0]['message']['content'] ?? '';
        if ($content === '') throw new \RuntimeException('groq : reponse vide');
        return $content;
    }
}
