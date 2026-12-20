<?php

declare(strict_types=1);

use TradingBot\Deploy\SchemaMigrator;
use TradingBot\Support\Application;

$app = require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'bootstrap.php';

if (!$app instanceof Application) {
    fwrite(STDERR, "Application bootstrap failed\n");
    exit(1);
}

$sql = file_get_contents(__DIR__ . DIRECTORY_SEPARATOR . 'schema.sql');

if ($sql === false) {
    fwrite(STDERR, "Unable to read schema.sql\n");
    exit(1);
}

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Deploy' . DIRECTORY_SEPARATOR . 'SchemaMigrator.php';

echo SchemaMigrator::apply($app->db(), $sql) . PHP_EOL;
echo "Schema installed.\n";
