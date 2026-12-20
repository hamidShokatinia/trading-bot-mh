<?php

declare(strict_types=1);

try {
    $app = require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'bootstrap.php';
    $handler = $app->services()->adminHandler();
    $handler->handle();
} catch (Throwable $exception) {
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    $message = htmlspecialchars($exception->getMessage(), ENT_QUOTES, 'UTF-8');
    echo '<!DOCTYPE html><html><body style="background:#0a0e17;color:#eef2ff;font-family:sans-serif;padding:2rem;max-width:720px">';
    echo '<h1>Admin unavailable</h1>';
    echo '<p>' . $message . '</p>';
    echo '<p>On cPanel, put a <code>.env</code> file in <code>public_html/trade/.env</code> (same folder as <code>src</code> and <code>public</code>), not only inside <code>public</code>.</p>';
    echo '</body></html>';
}
