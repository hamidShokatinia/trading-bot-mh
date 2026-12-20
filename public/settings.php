<?php

declare(strict_types=1);

$app = require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$handler = $app->services()->dashboardSettingsPageHandler();
$handler->handle();
