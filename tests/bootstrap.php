<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$vendorAutoload = $root . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

if (
    is_file($vendorAutoload)
    && PHP_VERSION_ID >= 80200
    && PHP_INT_SIZE === 8
    && extension_loaded('mbstring')
    && extension_loaded('xml')
    && extension_loaded('fileinfo')
) {
    require $vendorAutoload;
}

require $root . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'autoload.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'TradingBot\\Tests\\';

    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . $relative . '.php';

    if (is_file($file)) {
        require $file;
    }
});
