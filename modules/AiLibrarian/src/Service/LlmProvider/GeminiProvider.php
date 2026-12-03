<?php

namespace AiLibrarian\Service\LlmProvider;

/**
 * Google Gemini via l'API AI Studio (generativelanguage.googleapis.com).
 * Format : POST /v1beta/models/{model}:generateContent?key={API_KEY}
 */
class GeminiProvider implements LlmProviderInterface
{
    private ?string $apiKey;
    private array $modelsByRole;

    public function __construct(
        ?string $apiKey,
        string $modelPro = 'gemini-2.5-pro',
        string $modelFlash = 'gemini-2.5-flash'
    ) {
        $this->apiKey = $apiKey;
        $this->modelsByRole = [
            self::ROLE_COMPOSEUR => $modelPro,
            self::ROLE_COLLEGE => $modelFlash,
            self::ROLE_ANALYZER => $modelFlash,
        ];
    }

    public function getName(): string { return 'gemini'; }
    public function isAvailable(): bool { return !empty($this->apiKey); }
    public function supports(string $role): bool { return isset($this->modelsByRole[$role]); }
    public function getModelForRole(string $role): ?string { return $this->modelsByRole[$role] ?? null; }

    public function call(string $role, string $system, array $messages, int $maxTokens): string
    {
        $model = $this->getModelForRole($role);
        if (!$model) throw new \InvalidArgumentException("role '{$role}' non supporte par gemini");

        // Gemini : systemInstruction + contents array
        $contents = [];
        foreach ($messages as $m) {
            $role_g = $m['role'] === 'assistant' ? 'model' : 'user';
            $contents[] = [
                'role' => $role_g,
                'parts' => [['text' => (string) $m['content']]],
            ];
        }

        $payload = [
            'systemInstruction' => ['parts' => [['text' => $system]]],
            'contents' => $contents,
            'generationConfig' => [
                'maxOutputTokens' => $maxTokens,
                'temperature' => 0.2,
            ],
        ];

        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key=" . urlencode($this->apiKey);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
        ]);
        $resp = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        // Erreurs recuperables : rate limit, serveur HS, modele indisponible, quota
        if (in_array($status, [429, 500, 502, 503, 504], true)) {
            throw new LlmTemporaryException("gemini HTTP {$status} : " . mb_substr((string) $resp, 0, 200));
        }
        // 404 = modele inexistant pour l'utilisateur (Gemini verrouille certains modeles aux
        // comptes recents). Idem 400 avec "no longer available" / "not found" / "invalid model".
        if ($status === 404
            || ($status === 400 && (stripos((string) $resp, 'no longer available') !== false
                || stripos((string) $resp, 'not found') !== false
                || stripos((string) $resp, 'invalid model') !== false
                || stripos((string) $resp, 'quota') !== false))) {
            throw new LlmTemporaryException("gemini model indisponible (HTTP {$status}) : " . mb_substr((string) $resp, 0, 200));
        }
        if ($status !== 200 || $resp === false) {
            throw new \RuntimeException("gemini HTTP {$status} : " . mb_substr((string) $resp, 0, 300));
        }

        $d = json_decode($resp, true);
        $text = $d['candidates'][0]['content']['parts'][0]['text'] ?? '';
        if ($text === '') {
            // Vérifier blocage par safety filters
            $block = $d['promptFeedback']['blockReason'] ?? ($d['candidates'][0]['finishReason'] ?? '');
            if ($block === 'SAFETY' || $block === 'OTHER') {
                throw new LlmTemporaryException("gemini bloque : {$block}");
            }
            throw new \RuntimeException('gemini : reponse vide');
        }
        return $text;
    }
}
