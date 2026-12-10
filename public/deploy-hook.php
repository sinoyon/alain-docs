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
// Hold all output until the end, so an error status set by deployFail() still reaches the client
// (once any text has been sent, PHP can no longer change the HTTP status).
ob_start();

function deployFail(int $code, string $message): never
{
    http_response_code($code);
    echo $message . "\n";
    exit;
}

function lastErrorMessage(): string
{
    return error_get_last()['message'] ?? 'unknown error';
}

function ensureDir(string $dir): bool
{
    return is_dir($dir) || @mkdir($dir, 0755, true) || is_dir($dir);
}

/**
 * True if $path already holds exactly the content of this zip entry, judged by the size and CRC32 checksum the
 * zip records for it. Checking the size first means the checksum is only computed for likely matches.
 */
function fileMatchesZipEntry(string $path, array $stat): bool
{
    if (!is_file($path) || filesize($path) !== $stat['size']) {
        return false;
    }
    $crc = hash_file('crc32b', $path);
    return $crc !== false && hexdec($crc) === ($stat['crc'] & 0xFFFFFFFF);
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

    // Unpacking happens in two phases so that a failure can't leave a mix of old and new code:
    // 1. every CHANGED file is written next to its target as "<file>.deploytmp" (the live site is untouched);
    // 2. only if all of them were written completely, each one is renamed over its target.
    // Files identical to the server's copy (same size and CRC32 as recorded in the zip) are skipped. Most of a
    // release (vendor/ especially) doesn't change between deploys, and the hosting account's disk quota has no
    // room for a temporary copy of the whole app.
    // Any temporary file still listed in $pending when the script ends (e.g. after deployFail) is removed.
    $pending = []; // target path => temporary path
    $unchanged = 0;
    register_shutdown_function(function () use (&$pending) {
        foreach ($pending as $tmp) {
            @unlink($tmp);
        }
    });

    // --- Phase 1: extract to temporary files ---
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if ($name === false || str_contains($name, '..') || str_starts_with($name, '/')) {
            continue;
        }
        $target = $appRoot . '/' . $name;
        if (str_ends_with($name, '/')) {
            if (!ensureDir($target)) {
                deployFail(500, "ERROR: could not create folder {$name}: " . lastErrorMessage() . "\nNothing was changed, the site still runs the previous release.");
            }
            continue;
        }
        if (in_array($name, $keepIfExists, true) && file_exists($target)) {
            continue;
        }
        $stat = $zip->statIndex($i);
        if ($stat !== false && fileMatchesZipEntry($target, $stat)) {
            $unchanged++;
            continue;
        }
        if (!ensureDir(dirname($target))) {
            deployFail(500, "ERROR: could not create the folder for {$name}: " . lastErrorMessage() . "\nNothing was changed, the site still runs the previous release.");
        }

        $tmp = $target . '.deploytmp';
        $stream = $zip->getStream($name);
        if ($stream === false) {
            deployFail(500, "ERROR: could not read {$name} from the release\nNothing was changed, the site still runs the previous release.");
        }
        $out = @fopen($tmp, 'wb');
        if ($out === false) {
            fclose($stream);
            deployFail(500, "ERROR: could not write {$name}: " . lastErrorMessage() . "\nNothing was changed, the site still runs the previous release.");
        }
        $pending[$target] = $tmp;
        $copied = stream_copy_to_stream($stream, $out);
        $closed = fclose($out);
        fclose($stream);

        // Comparing with the size recorded in the zip also catches a write cut short (e.g. a full disk).
        $expectedSize = $stat['size'] ?? null;
        if ($copied === false || !$closed || $copied !== $expectedSize) {
            deployFail(500, "ERROR: could not write all of {$name} (wrote " . var_export($copied, true) . " of {$expectedSize} bytes). Is the disk full?\nNothing was changed, the site still runs the previous release.");
        }
    }
    $zip->close();

    // --- Phase 2: move the new files into place ---
    $total = count($pending);
    $written = 0;
    foreach ($pending as $target => $tmp) {
        if (!@rename($tmp, $target)) {
            $name = substr($target, strlen($appRoot) + 1);
            deployFail(500, "ERROR: could not replace {$name}: " . lastErrorMessage() . "\nThe deploy is INCOMPLETE ({$written} of {$total} files replaced). Fix the cause and run the workflow again.");
        }
        unset($pending[$target]);
        $written++;
    }

    // Only remove the release once it is fully applied, so a failed deploy can simply be re-run.
    unlink($zipPath);
    echo "Unpacked {$written} changed files ({$unchanged} unchanged files skipped)\n";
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
