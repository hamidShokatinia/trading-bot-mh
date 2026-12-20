<?php

declare(strict_types=1);

use TradingBot\Support\Application;

date_default_timezone_set('Asia/Tehran');

$root = dirname(__DIR__);
$vendorAutoload = $root . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

if (is_file($vendorAutoload)) {
    require $vendorAutoload;
}

require $root . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'autoload.php';

return Application::boot($root);
