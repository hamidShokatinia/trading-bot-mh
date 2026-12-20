<?php

declare(strict_types=1);

/**
 * Reset paper book to $1000 and clear trade/log history for SP2L + BTB restart.
 *
 * CLI:
 *   php scripts/reset_fresh_start.php
 *
 * Browser (requires ?password= or POST password matching DASHBOARD_SETTING_PASS):
 *   https://yoursite/trade/scripts/reset_fresh_start.php?password=YOUR_PASS
 */

use TradingBot\Support\Application;
use TradingBot\Support\FreshStartReset;

$isCli = PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg';
$root = dirname(__DIR__);

/** @var Application $app */
$app = require $root . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'bootstrap.php';

if (!$app instanceof Application) {
    $msg = 'Application bootstrap failed';
    if ($isCli) {
        fwrite(defined('STDERR') ? STDERR : STDOUT, $msg . PHP_EOL);
    } else {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
    }
    exit(1);
}

if (!$isCli) {
    header('Content-Type: application/json; charset=utf-8');

    $pass = (string) ($_POST['password'] ?? $_GET['password'] ?? '');
    $expected = trim((string) $app->config()->get('dashboard.setting_pass', ''));
    if ($expected === '' || !hash_equals($expected, $pass)) {
        http_response_code(403);
        echo json_encode([
            'ok' => false,
            'error' => 'forbidden',
            'message' => 'Pass ?password= matching DASHBOARD_SETTING_PASS',
        ], JSON_UNESCAPED_UNICODE);
        exit(1);
    }
}

try {
    $result = (new FreshStartReset($app->db(), $root, 1000.0))->run();
    $app->logger()->event('Fresh start reset completed', $result);
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    if ($isCli) {
        echo PHP_EOL;
    }
} catch (Throwable $e) {
    $payload = ['ok' => false, 'error' => 'reset_failed', 'message' => $e->getMessage()];
    if ($isCli) {
        fwrite(defined('STDERR') ? STDERR : STDOUT, 'RESET_FAILED: ' . $e->getMessage() . PHP_EOL);
    } else {
        http_response_code(500);
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    }
    exit(1);
}
