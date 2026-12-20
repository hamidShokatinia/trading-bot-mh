<?php

declare(strict_types=1);

use TradingBot\Support\Helpers;

return [
    'host' => Helpers::envString('DB_HOST', '127.0.0.1'),
    'port' => Helpers::envInt('DB_PORT', 3306),
    'database' => Helpers::envString('DB_DATABASE', 'trading_bot'),
    'username' => Helpers::envString('DB_USERNAME', Helpers::envString('DB_USER', '')),
    'password' => Helpers::envString('DB_PASSWORD', Helpers::envString('DB_PASS', '')),
    'charset' => 'utf8mb4',
];
