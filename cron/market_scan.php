<?php

declare(strict_types=1);

use TradingBot\Support\Application;

$app = require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'bootstrap.php';

if (!$app instanceof Application) {
    fwrite(STDERR, "Application bootstrap failed\n");
    exit(1);
}

exit($app->runLockedCron('market_scan', 180, static function (Application $app): void {
    $app->services()->marketScanner()->run(true);
}));
