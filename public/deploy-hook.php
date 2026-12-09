<?php
/**
 * Deployment hook, called by the GitHub "Deploy to cPanel" workflow after it uploads deploy/release.zip by FTP.
 * It unpacks the release over the app, then runs database migrations and clears caches.
 *
 * Protected by DEPLOY_HOOK_TOKEN in the server's .env (must match the GitHub secret of the same name).
 * If the token is missing from .env, the hook is disabled and answers 404.
 */

$appRoot = dirname(__DIR__);
$zipPath = $appRoot . '/deploy/release.zip';

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

function deployFail(int $code, string $message): never
{
    http_response_code($code);
    echo $message . "\n";
    exit;
}

function readEnvValue(string $envFile, string $key): string
{
    if (!is_file($envFile)) {
        return '';
    }
    foreach (file($envFile, FILE_IGNORE_NEW_LINES) as $line) {
        if (preg_match('/^\s*' . preg_quote($key, '/') . '\s*=\s*(.*)\s*$/', $line, $m)) {
            return trim($m[1], " \t\"'");
        }
    }
    return '';
}

// --- Authentication -------------------------------------------------------
$expected = readEnvValue($appRoot . '/.env', 'DEPLOY_HOOK_TOKEN');
if (strlen($expected) < 20) {
    deployFail(404, 'Not found');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    deployFail(405, 'POST only');
}
$given = $_SERVER['HTTP_X_DEPLOY_TOKEN'] ?? '';
if (!is_string($given) || !hash_equals($expected, $given)) {
    deployFail(403, 'Forbidden');
}

@set_time_limit(900);
ignore_user_abort(true);
echo "Deploy hook started\n";

// --- Unpack the release -----------------------------------------------------
if (is_file($zipPath)) {
    if (!class_exists(ZipArchive::class)) {
        deployFail(500, 'ERROR: PHP zip extension is not enabled on the server');
    }
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        deployFail(500, 'ERROR: could not open deploy/release.zip');
    }

    // Files that belong to the server and must never be overwritten if they already exist.
    $keepIfExists = ['.env', 'public/.htaccess', 'public/.user.ini', 'public/php.ini'];
    $written = 0;

    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if ($name === false || str_contains($name, '..') || str_starts_with($name, '/')) {
            continue;
        }
        $target = $appRoot . '/' . $name;
        if (str_ends_with($name, '/')) {
            if (!is_dir($target)) {
                mkdir($target, 0755, true);
            }
            continue;
        }
        if (in_array($name, $keepIfExists, true) && file_exists($target)) {
            continue;
        }
        $dir = dirname($target);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $stream = $zip->getStream($name);
        if ($stream === false) {
            deployFail(500, "ERROR: could not read {$name} from the release");
        }
        $tmp = $target . '.deploytmp';
        $out = fopen($tmp, 'wb');
        stream_copy_to_stream($stream, $out);
        fclose($out);
        fclose($stream);
        rename($tmp, $target);
        $written++;
    }
    $zip->close();
    unlink($zipPath);
    echo "Unpacked {$written} files\n";
} else {
    echo "No new release.zip found, skipping unpack\n";
}

if (function_exists('opcache_reset')) {
    @opcache_reset();
}

// --- Laravel maintenance tasks ----------------------------------------------
if (!is_file($appRoot . '/.env')) {
    deployFail(500, 'ERROR: no .env file in the app folder. Create it first (see dev/deploy/DEPLOYMENT.md).');
}

try {
    require $appRoot . '/vendor/autoload.php';
    $app = require $appRoot . '/bootstrap/app.php';
    $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
    $kernel->bootstrap();

    if (!str_starts_with((string) readEnvValue($appRoot . '/.env', 'APP_KEY'), 'base64:')) {
        $kernel->call('key:generate', ['--force' => true]);
        echo "Generated APP_KEY\n";
    }

    $kernel->call('migrate', ['--force' => true]);
    echo $kernel->output();
    $kernel->call('optimize:clear');
    echo "Caches cleared\n";
} catch (Throwable $e) {
    deployFail(500, 'ERROR: ' . get_class($e) . ': ' . $e->getMessage());
}

echo "DEPLOY OK\n";
