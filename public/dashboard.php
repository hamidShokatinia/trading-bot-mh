<?php

declare(strict_types=1);

$view = strtolower(trim((string) ($_GET['view'] ?? '')));
$format = strtolower(trim((string) ($_GET['format'] ?? '')));
$action = strtolower(trim((string) ($_GET['action'] ?? '')));

// Default browser requests to modern React Terminal unless explicitly asking for legacy view or JSON/action API
if ($view !== 'legacy' && $format !== 'json' && $action === '') {
    $spaDist = __DIR__ . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'index.html';
    if (is_file($spaDist)) {
        // Redirect so the browser URL becomes ./app/index.html — this is essential for Vite's
        // relative ./assets/... paths to resolve correctly. readfile() serves the HTML at
        // the dashboard.php URL, causing browsers to look for /public/assets/ instead of
        // /public/app/assets/, resulting in a blank white page.
        header('Location: ./app/index.html', true, 302);
        exit;
    }

    require __DIR__ . DIRECTORY_SEPARATOR . 'terminal.php';
    exit;
}

try {
    $app = require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'bootstrap.php';
    $handler = $app->services()->dashboardHandler();
    $handler->handle();
} catch (Throwable $exception) {
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    $message = htmlspecialchars($exception->getMessage(), ENT_QUOTES, 'UTF-8');
    echo '<!DOCTYPE html><html><body style="background:#0a0e17;color:#eef2ff;font-family:sans-serif;padding:2rem;max-width:720px">';
    echo '<h1>Dashboard unavailable</h1>';
    echo '<p>' . $message . '</p>';
    echo '<p>On cPanel, put a <code>.env</code> file in <code>public_html/trade/.env</code> (same folder as <code>src</code> and <code>public</code>), not only inside <code>public</code>.</p>';
    echo '</body></html>';
}
