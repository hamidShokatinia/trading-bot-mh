<?php

declare(strict_types=1);

use TradingBot\Support\Application;

$app = require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'bootstrap.php';

if (!$app instanceof Application) {
    fwrite(STDERR, "Application bootstrap failed\n");
    exit(1);
}

$live = $app->services()->riskManager()->profile('live');
$paper = $app->services()->riskManager()->profile('paper');
$budget = 1;
foreach ([$live, $paper] as $profile) {
    if (!$profile->enabled) {
        continue;
    }
    if ($profile->openPositionWsEnabled) {
        $budget = max($budget, max(5, min(120, $profile->openPositionWsSeconds)));
    } elseif ($profile->openPositionPollEnabled) {
        $budget = max($budget, max(1, $profile->openPositionPollBudgetSeconds));
    }
}
$ttl = max(60, $budget + 5);

exit($app->runLockedCron('position_monitor', $ttl, static function (Application $app): void {
    $app->services()->positionMonitor()->run(true);
    $app->services()->dailyStatusService()->maybeSend(true);
}));
