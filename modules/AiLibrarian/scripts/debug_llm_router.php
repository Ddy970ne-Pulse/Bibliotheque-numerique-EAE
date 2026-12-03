<?php
/**
 * Diagnostic LlmRouter : affiche l'ordre configure et la disponibilite
 * de chaque provider pour chaque role.
 */
chdir('/var/www/html');
require '/var/www/html/bootstrap.php';
$config = require '/var/www/html/application/config/application.config.php';
$app = \Omeka\Mvc\Application::init($config);
$container = $app->getServiceManager();

/** @var \AiLibrarian\Service\LlmRouter $router */
$router = $container->get(\AiLibrarian\Service\LlmRouter::class);

foreach (['composeur', 'college', 'analyzer'] as $role) {
    echo "=== role: {$role} ===\n";
    $order = $router->getOrderForRole($role);
    foreach ($order as $p) {
        printf("  %-12s  available=%s  supports_role=%s  model=%s\n",
            $p['name'],
            $p['available'] ? 'YES' : 'NO ',
            $p['supports_role'] ? 'YES' : 'NO ',
            $p['model'] ?? '(none)'
        );
    }
    echo "\n";
}

echo "ENV vars :\n";
foreach (['ANTHROPIC_API_KEY', 'GROQ_API_KEY', 'GOOGLE_API_KEY', 'GEMINI_API_KEY', 'OPENROUTER_API_KEY',
          'LLM_ORDER_COMPOSEUR', 'LLM_ORDER_COLLEGE', 'LLM_ORDER_ANALYZER',
          'OPENROUTER_MODEL_COMPOSEUR'] as $k) {
    $v = getenv($k);
    if ($v === false || $v === '') {
        printf("  %-28s  (vide)\n", $k);
    } else {
        $preview = str_starts_with($k, strpos($k, 'KEY') !== false ? '' : '-') || strpos($k, 'KEY') !== false
            ? mb_substr($v, 0, 10) . '...'
            : $v;
        printf("  %-28s  %s\n", $k, $preview);
    }
}
