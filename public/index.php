<?php

declare(strict_types=1);

$deployAction = trim((string) ($_GET['deploy'] ?? $_POST['deploy'] ?? ''));
$deployToken = trim((string) (
    $_SERVER['HTTP_X_DEPLOY_TOKEN']
    ?? $_SERVER['REDIRECT_HTTP_X_DEPLOY_TOKEN']
    ?? $_POST['token']
    ?? ''
));

if (PHP_SAPI !== 'cli' && $deployAction !== '' && $deployToken !== '') {
    require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Deploy' . DIRECTORY_SEPARATOR . 'HttpRunner.php';
    \TradingBot\Deploy\HttpRunner::handle(dirname(__DIR__));
}

$app = require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'bootstrap.php';

// Serve React SPA if opened in a web browser
if (PHP_SAPI !== 'cli' && !isset($_GET['health']) && !isset($_GET['format'])) {
    $accept = strtolower($_SERVER['HTTP_ACCEPT'] ?? '');
    if (str_contains($accept, 'text/html')) {
        $spaDist = __DIR__ . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'index.html';
        if (is_file($spaDist)) {
            // Redirect so relative Vite assets (./assets/...) resolve from the correct base URL
            header('Location: ./app/index.html', true, 302);
            exit;
        }

        $terminalFallback = __DIR__ . DIRECTORY_SEPARATOR . 'terminal.php';
        if (is_file($terminalFallback)) {
            require $terminalFallback;
            exit;
        }
    }
}

$debug = (bool) $app->config()->get('app.debug', false);

$payload = [
    'status' => 'ok',
    'app' => 'trading-bot',
    'env' => (string) $app->config()->get('app.env', 'production'),
    'php' => PHP_VERSION,
    'phase' => 'paper-trading',
];

if ($debug) {
    $payload['logger_writable'] = $app->logger()->isWritable();
    $payload['symbols'] = $app->config()->get('market.symbols', []);
    $payload['timeframe'] = $app->config()->get('market.default_timeframe');

    try {
        $app->db()->query('SELECT 1');
        $payload['database'] = 'connected';
    } catch (Throwable $exception) {
        $payload['database'] = 'unavailable';
        $app->logger()->exception('Health check database unavailable', $exception);
    }
}

$json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

if (PHP_SAPI !== 'cli') {
    header('Content-Type: application/json; charset=utf-8');
}

echo $json === false ? '{"status":"error"}' : $json;
echo PHP_EOL;
