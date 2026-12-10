<?php
/**
 * Makes the installed vendor libraries load on PHP 8.2 (local XAMPP and the cPanel server).
 * PHP 8.3 added typed class constants ("const string FOO = ..."), which are a parse error on 8.2.
 * This strips the type from those declarations ("const FOO = ..."); behaviour is unchanged.
 * Re-run after every `composer install` / `composer update`:
 *   Locally:  C:\xampp\php\php.exe dev\deploy\patch-php82.php
 *   (The GitHub deploy workflow runs it automatically.)
 */

$vendor = $argv[1] ?? (getcwd() . DIRECTORY_SEPARATOR . 'vendor');
if (!is_dir($vendor)) {
    fwrite(STDERR, "vendor folder not found: {$vendor}\n");
    exit(1);
}

// Matches "<modifiers> const <type> NAME =" and keeps everything except the type.
// Modifiers (final/public/protected/private) are optional: "const string FOO = ..." is valid in PHP 8.3 too.
// Types may be nullable (?int), union (int|string), intersection (A&B) or DNF ((A&B)|null).
// An untyped "const FOO = 1" is not matched, because FOO is followed by "=", not by a second name.
$pattern = '/^(\s*(?:(?:final|public|protected|private)\s+)*const\s+)\??[A-Za-z0-9_\\\\|&()]+\s+([A-Za-z_][A-Za-z0-9_]*\s*=)/m';
$patched = 0;

$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($vendor, FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }
    $code = file_get_contents($file->getPathname());
    if (!str_contains($code, 'const ')) {
        continue;
    }
    $new = preg_replace($pattern, '$1$2', $code);
    if ($new !== null && $new !== $code) {
        file_put_contents($file->getPathname(), $new);
        $patched++;
    }
}

echo "Patched {$patched} file(s) for PHP 8.2 compatibility.\n";
