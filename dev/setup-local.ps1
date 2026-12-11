<#
.SYNOPSIS
    Sets up AL AiN Docs for local development on Windows (XAMPP). Safe to run again at any time.

.DESCRIPTION
    Does the README's "Run it locally" steps in one go: checks the tools, installs the PHP and JS
    libraries, applies the PHP 8.2 patch, builds the CSS/JS, creates .env (never overwrites it),
    creates the database, sets APP_KEY and runs the migrations.
    With -WithTestDb it also prepares the bookstack-test database used by the PHPUnit tests.

    Windows blocks .ps1 files by default, so run it like this from the project folder:
        powershell -ExecutionPolicy Bypass -File dev\setup-local.ps1
    Bypass applies to this one run only. It changes no settings.

.PARAMETER XamppPath
    Where XAMPP is installed. Found automatically in C:\xampp or D:\xampp if not given.
.PARAMETER SkipFrontend
    Skip npm ci and the CSS/JS build (e.g. when only PHP changed).
.PARAMETER WithTestDb
    Also create, migrate and seed the bookstack-test database for running the tests.
.PARAMETER TestPhp
    PHP 8.3+ used for the test database (PHPUnit 12 needs 8.3). Default: D:\php83\php.exe or C:\php83\php.exe.
#>
param(
    [string]$XamppPath,
    [switch]$SkipFrontend,
    [switch]$WithTestDb,
    [string]$TestPhp
)

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
Set-Location $root

function Write-Step([string]$text) { Write-Host "`n==> $text" -ForegroundColor Cyan }
function Write-Ok([string]$text) { Write-Host "    OK  $text" -ForegroundColor Green }
function Stop-Setup([string]$text) {
    Write-Host "`nSETUP STOPPED: $text" -ForegroundColor Red
    exit 1
}

# Runs a program and stops the setup if it fails (PowerShell doesn't do that by itself for .exe files).
function Invoke-Checked([string]$exe, [string[]]$arguments, [string]$what) {
    & $exe @arguments
    if ($LASTEXITCODE -ne 0) { Stop-Setup "$what failed (exit code $LASTEXITCODE). See the messages above." }
}

function Get-EnvValue([string]$key) {
    foreach ($line in Get-Content (Join-Path $root '.env')) {
        if ($line -match "^\s*$key\s*=\s*(.*)$") { return $Matches[1].Trim().Trim([char[]]@('"', "'")) }
    }
    return ''
}

function Test-MySql {
    $ErrorActionPreference = 'Continue'
    & $mysql @mysqlArgs -e 'SELECT 1;' 2>$null | Out-Null
    return ($LASTEXITCODE -eq 0)
}

# --- 1. Tools -----------------------------------------------------------------------------------
Write-Step 'Checking tools'
if (-not $XamppPath) {
    foreach ($candidate in 'C:\xampp', 'D:\xampp') {
        if (Test-Path "$candidate\php\php.exe") { $XamppPath = $candidate; break }
    }
}
if (-not $XamppPath -or -not (Test-Path "$XamppPath\php\php.exe")) {
    Stop-Setup 'XAMPP not found. Install it, or tell the script where it is: -XamppPath E:\xampp'
}
$php = "$XamppPath\php\php.exe"
$mysql = "$XamppPath\mysql\bin\mysql.exe"
$phpVersion = & $php -r 'echo PHP_VERSION;'
if ([int](& $php -r 'echo PHP_VERSION_ID;') -lt 80200) { Stop-Setup "PHP 8.2+ is needed, XAMPP has $phpVersion" }
Write-Ok "PHP $phpVersion ($php)"

if (-not (Get-Command composer -ErrorAction SilentlyContinue)) { Stop-Setup 'Composer not found. Install it from getcomposer.org.' }
Write-Ok 'Composer'

if (-not (Get-Command node -ErrorAction SilentlyContinue)) { Stop-Setup 'Node.js not found. Install Node 22+ from nodejs.org.' }
$nodeVersion = & node -v
if ([int]$nodeVersion.TrimStart('v').Split('.')[0] -lt 22) { Stop-Setup "Node 22+ is needed, found $nodeVersion" }
Write-Ok "Node $nodeVersion"

# --- 2. Settings file ---------------------------------------------------------------------------
Write-Step 'Settings file (.env)'
if (Test-Path .env) {
    Write-Ok '.env already exists, keeping it'
} else {
    Copy-Item .env.example .env
    Write-Ok 'Created .env from .env.example'
}
$dbName = Get-EnvValue 'DB_DATABASE'
$mysqlArgs = @('--connect-timeout=5', "--host=$(Get-EnvValue 'DB_HOST')", "--user=$(Get-EnvValue 'DB_USERNAME')")
$dbPassword = Get-EnvValue 'DB_PASSWORD'
if ($dbPassword) { $mysqlArgs += "--password=$dbPassword" }

if (-not (Test-MySql)) {
    Stop-Setup 'MySQL is not answering. Start it in the XAMPP Control Panel and check the DB_ values in .env, then run this again.'
}
Write-Ok 'MySQL is running'

# --- 3. Libraries and build ---------------------------------------------------------------------
Write-Step 'Installing PHP libraries (composer)'
Invoke-Checked 'composer' @('install', '--ignore-platform-reqs', '--no-interaction') 'composer install'

Write-Step 'Patching the libraries for PHP 8.2'
Invoke-Checked $php @('dev\deploy\patch-php82.php') 'The PHP 8.2 patch'

if ($SkipFrontend) {
    Write-Step 'Skipping the CSS/JS build (-SkipFrontend)'
} else {
    Write-Step 'Installing JS tools and building CSS/JS (npm)'
    # npm.cmd, not npm: PowerShell blocks npm.ps1 on many Windows PCs. npm ci never changes package-lock.json.
    Invoke-Checked 'npm.cmd' @('ci', '--no-audit', '--no-fund') 'npm ci'
    Invoke-Checked 'npm.cmd' @('run', 'build') 'npm run build'
}

# --- 4. Database and app ------------------------------------------------------------------------
Write-Step "Database $dbName"
$createDb = 'CREATE DATABASE IF NOT EXISTS `{0}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;' -f $dbName
Invoke-Checked $mysql ($mysqlArgs + @('-e', $createDb)) 'Creating the database'
Write-Ok "Database $dbName is ready"

if ((Get-EnvValue 'APP_KEY') -like 'base64:*') {
    Write-Ok 'APP_KEY already set'
} else {
    Invoke-Checked $php @('artisan', 'key:generate', '--force') 'Generating APP_KEY'
}

Write-Step 'Creating or updating the tables (migrate)'
Invoke-Checked $php @('artisan', 'migrate', '--force') 'php artisan migrate'

# --- 5. Optional: test database -----------------------------------------------------------------
if ($WithTestDb) {
    Write-Step 'Test database (bookstack-test)'
    if (-not $TestPhp) {
        foreach ($candidate in 'D:\php83\php.exe', 'C:\php83\php.exe') {
            if (Test-Path $candidate) { $TestPhp = $candidate; break }
        }
    }
    if (-not $TestPhp -or -not (Test-Path $TestPhp)) {
        Stop-Setup 'The tests need PHP 8.3+. Get the zip from windows.php.net, unzip it (e.g. to D:\php83), enable pdo_mysql in its php.ini, and pass -TestPhp D:\php83\php.exe'
    }
    $testSql = @(
        'CREATE DATABASE IF NOT EXISTS `bookstack-test` CHARACTER SET utf8mb4;',
        "CREATE USER IF NOT EXISTS 'bookstack-test'@'localhost' IDENTIFIED BY 'bookstack-test';",
        "CREATE USER IF NOT EXISTS 'bookstack-test'@'127.0.0.1' IDENTIFIED BY 'bookstack-test';",
        "GRANT ALL ON ``bookstack-test``.* TO 'bookstack-test'@'localhost';",
        "GRANT ALL ON ``bookstack-test``.* TO 'bookstack-test'@'127.0.0.1';",
        'FLUSH PRIVILEGES;'
    ) -join ' '
    Invoke-Checked $mysql ($mysqlArgs + @('-e', $testSql)) 'Creating the test database and user'

    # The tests expect seeded demo users, books and pages (same as composer's refresh-test-database script).
    $env:APP_TIMEZONE = 'UTC'
    # migrate:fresh drops the test tables and rebuilds them. migrate:refresh would undo every migration
    # one by one instead, which is slower and crashed XAMPP's MariaDB 10.4 on 2026-12-11.
    Invoke-Checked $TestPhp @('artisan', 'migrate:fresh', '--force', '--database=mysql_testing') 'Rebuilding the test database'
    Invoke-Checked $TestPhp @('artisan', 'db:seed', '--force', '--class=DummyContentSeeder', '--database=mysql_testing') 'Seeding the test database'
    Write-Ok "Test database ready (PHP for tests: $TestPhp)"
}

# --- Done ---------------------------------------------------------------------------------------
Write-Host "`nAll done!" -ForegroundColor Green
Write-Host "  Start the site:  $php artisan serve"
Write-Host '  Then open:       http://localhost:8000   (use localhost, not 127.0.0.1, or login fails)'
Write-Host '  Log in:          admin@admin.com / password'
if ($WithTestDb) { Write-Host "  Run the tests:   $TestPhp vendor\bin\phpunit" }