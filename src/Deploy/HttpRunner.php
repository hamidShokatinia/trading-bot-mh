<?php

declare(strict_types=1);

namespace TradingBot\Deploy;

use TradingBot\Support\Application;
use FilesystemIterator;
use RuntimeException;
use Throwable;

final class HttpRunner
{
    public static function handle(string $root): void
    {
        self::prepare();

        $action = trim((string) ($_GET['deploy'] ?? $_POST['deploy'] ?? ''));
        $provided = self::providedToken();
        $tokenPath = self::tokenPath($root);
        $expected = $tokenPath !== null ? trim((string) file_get_contents($tokenPath)) : '';

        if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
            self::respond(403, 'Forbidden');
        }

        self::execute($action, $root, $tokenPath ?? ($root . DIRECTORY_SEPARATOR . 'deploy.token'));
    }

    public static function run(string $action, string $root): void
    {
        self::prepare();
        self::execute($action, $root, self::tokenPath($root) ?? ($root . DIRECTORY_SEPARATOR . 'deploy.token'));
    }

    private static function prepare(): void
    {
        ini_set('display_errors', '0');
        ini_set('html_errors', '0');
        error_reporting(E_ALL);
        ob_start();
        ignore_user_abort(true);
        set_time_limit(0);
    }

    private static function providedToken(): string
    {
        foreach (['HTTP_X_DEPLOY_TOKEN', 'REDIRECT_HTTP_X_DEPLOY_TOKEN'] as $key) {
            $value = trim((string) ($_SERVER[$key] ?? ''));

            if ($value !== '') {
                return $value;
            }
        }

        return trim((string) ($_POST['token'] ?? ''));
    }

    private static function tokenPath(string $root): ?string
    {
        foreach ([
            $root . DIRECTORY_SEPARATOR . 'deploy.token',
            $root . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'deploy.token',
        ] as $path) {
            if (is_file($path) && is_readable($path)) {
                return $path;
            }
        }

        return null;
    }

    private static function execute(string $action, string $root, string $tokenPath): void
    {
        if ($action === 'vendor') {
            self::deployVendor($root);
        } elseif ($action === 'migrate') {
            self::deployMigrations($root);
        } elseif ($action === 'cleanup') {
            self::cleanup($root, $tokenPath);
        } else {
            self::respond(400, 'Unknown deploy action');
        }
    }

    private static function deployVendor(string $root): void
    {
        $archivePath = $root . DIRECTORY_SEPARATOR . 'vendor.zip';
        $vendorPath = $root . DIRECTORY_SEPARATOR . 'vendor';

        if (!is_file($archivePath) || !is_readable($archivePath)) {
            self::respond(500, 'Vendor archive is missing or unreadable');
        }

        foreach (glob($root . DIRECTORY_SEPARATOR . '.vendor-staging-*') ?: [] as $leftover) {
            self::removePath($leftover);
        }

        foreach (glob($root . DIRECTORY_SEPARATOR . '.vendor-backup-*') ?: [] as $leftover) {
            self::removePath($leftover);
        }

        if (!self::removePath($vendorPath)) {
            self::respond(500, 'Unable to remove existing vendor directory');
        }

        try {
            if (!class_exists(\ZipArchive::class)) {
                throw new RuntimeException('ZipArchive is not available');
            }

            $zip = new \ZipArchive();
            $openResult = $zip->open($archivePath);

            if ($openResult !== true) {
                throw new RuntimeException('ZipArchive open failed with code ' . $openResult);
            }

            if (!$zip->extractTo($root)) {
                $zip->close();
                throw new RuntimeException('ZipArchive extraction failed (check disk quota)');
            }

            $zip->close();
        } catch (Throwable $exception) {
            self::removePath($vendorPath);
            self::respond(500, $exception::class . ': ' . $exception->getMessage());
        }

        if (!is_dir($vendorPath)) {
            self::respond(500, 'Extracted vendor directory is missing');
        }

        if (is_file($archivePath) && !unlink($archivePath)) {
            self::respond(500, 'Vendor deployed, but archive deletion failed');
        }

        self::respond(200, 'Vendor deployed successfully');
    }

    private static function deployMigrations(string $root): void
    {
        $lockDir = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'locks';

        if (!is_dir($lockDir) && !mkdir($lockDir, 0775, true) && !is_dir($lockDir)) {
            self::respond(500, 'Unable to create lock directory');
        }

        $lockPath = $lockDir . DIRECTORY_SEPARATOR . 'deploy-migrate.lock';
        $lock = fopen($lockPath, 'c+');

        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            self::respond(409, 'Another migration process is already running');
        }

        try {
            $app = require $root . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'bootstrap.php';

            if (!$app instanceof Application) {
                self::respond(500, 'Application bootstrap failed');
            }

            $sql = file_get_contents($root . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'schema.sql');

            if ($sql === false) {
                self::respond(500, 'Unable to read schema.sql');
            }

            require_once $root . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Deploy' . DIRECTORY_SEPARATOR . 'SchemaMigrator.php';
            $notes = SchemaMigrator::apply($app->db(), $sql);

            self::respond(200, 'Database schema applied', $notes);
        } catch (Throwable $exception) {
            self::respond(500, $exception::class . ': ' . $exception->getMessage());
        }
    }

    private static function cleanup(string $root, string $tokenPath): void
    {
        $publicPath = $root . DIRECTORY_SEPARATOR . 'public';
        $targets = [
            $publicPath . DIRECTORY_SEPARATOR . 'deploy-vendor.php',
            $publicPath . DIRECTORY_SEPARATOR . 'deploy-migrations.php',
            $publicPath . DIRECTORY_SEPARATOR . 'deploy-cleanup.php',
            $publicPath . DIRECTORY_SEPARATOR . 'deploy.token',
            $root . DIRECTORY_SEPARATOR . 'deploy.token',
            $root . DIRECTORY_SEPARATOR . 'vendor.zip',
            $tokenPath,
        ];

        $removed = [];
        $seen = [];

        foreach ($targets as $path) {
            $real = realpath($path) ?: $path;

            if (isset($seen[$real])) {
                continue;
            }

            $seen[$real] = true;

            if (is_file($path) && @unlink($path)) {
                $removed[] = basename($path);
            }
        }

        self::respond(200, 'Temp deploy files removed: ' . ($removed === [] ? 'none' : implode(', ', $removed)));
    }

    private static function removePath(string $path): bool
    {
        if (!file_exists($path) && !is_link($path)) {
            return true;
        }

        if (is_file($path) || is_link($path)) {
            return unlink($path);
        }

        foreach (new FilesystemIterator($path) as $item) {
            if (!self::removePath($item->getPathname())) {
                return false;
            }
        }

        return rmdir($path);
    }

    private static function respond(int $status, string $message, string $output = ''): never
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        http_response_code($status);
        header('Content-Type: application/json');
        echo json_encode([
            'success' => $status >= 200 && $status < 300,
            'message' => $message,
            'output' => $output,
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }
}
