#!/usr/bin/env php
<?php
/**
 * Upload specific files to the live site over SFTP.
 *
 * Setup (one-time):
 *   composer install -d assets/files/scripts
 *   cp .env.example .env   # in the repo root, then fill in DEPLOY_HOST / DEPLOY_USER / etc.
 *
 * Usage:
 *   php assets/files/scripts/deploy.php interviews/rusty.html interviews/index.html ...
 *   php assets/files/scripts/deploy.php --manifest=deploy-manifest.txt
 *   php assets/files/scripts/deploy.php --dry-run interviews/rusty.html
 *
 * File paths are given relative to the repo root and uploaded to the same
 * relative path under DEPLOY_REMOTE_BASE. A manifest file lists one path
 * per line; blank lines and lines starting with # are ignored.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/vendor/autoload.php';

// This script lives at <site>/assets/files/scripts/, so the site root is three
// directories up.
$repoRoot = dirname(__DIR__, 3);

use phpseclib3\Net\SFTP;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\System\SSH\Agent;

function fail(string $message): never
{
    fwrite(STDERR, "Error: {$message}\n");
    exit(1);
}

function loadEnvFile(string $path): void
{
    if (!is_file($path)) {
        return;
    }
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value, " \t\"'");
        if ($key !== '' && getenv($key) === false) {
            putenv("{$key}={$value}");
        }
    }
}

function env(string $key, ?string $default = null): ?string
{
    $value = getenv($key);
    return ($value === false || $value === '') ? $default : $value;
}

/** Parse CLI args into [files[], options{}]. */
function parseArgs(array $argv): array
{
    $files = [];
    $options = ['dry-run' => false, 'manifest' => null];

    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--dry-run') {
            $options['dry-run'] = true;
        } elseif (str_starts_with($arg, '--manifest=')) {
            $options['manifest'] = substr($arg, strlen('--manifest='));
        } else {
            $files[] = $arg;
        }
    }

    if ($options['manifest'] !== null) {
        if (!is_file($options['manifest'])) {
            fail("Manifest file not found: {$options['manifest']}");
        }
        foreach (file($options['manifest'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $files[] = $line;
        }
    }

    return [$files, $options];
}

loadEnvFile($repoRoot . '/.env');

[$files, $options] = parseArgs($argv);

if (empty($files)) {
    fail("No files given. Usage: php assets/files/scripts/deploy.php file1 file2 ... OR --manifest=path.txt");
}

$remoteBase = env('DEPLOY_REMOTE_BASE');
$host = env('DEPLOY_HOST');
$port = (int) env('DEPLOY_PORT', '22');
$user = env('DEPLOY_USER');
$pass = env('DEPLOY_PASS');
$keyPath = env('DEPLOY_KEY_PATH');
$keyPassphrase = env('DEPLOY_KEY_PASSPHRASE', '');

if (!$host || !$user || !$remoteBase) {
    fail("DEPLOY_HOST, DEPLOY_USER, and DEPLOY_REMOTE_BASE must be set (via .env or the environment). See .env.example.");
}

// Local-only files that must never reach the web root.
function isExcluded(string $relativePath): bool
{
    $basename = basename($relativePath);
    $excludedNames = ['deploy-manifest.txt', '.gitignore', 'README.md', 'LICENSE'];
    $excludedPrefixes = ['.git/', '.claude/', 'assets/files/scripts/'];

    if ($basename === '.env' || str_starts_with($basename, '.env.') || in_array($relativePath, $excludedNames, true)) {
        return true;
    }
    foreach ($excludedPrefixes as $prefix) {
        if (str_starts_with($relativePath . '/', $prefix)) {
            return true;
        }
    }
    return false;
}

// Resolve + validate every local file before opening a connection.
$resolved = [];
foreach ($files as $relativePath) {
    $relativePath = ltrim($relativePath, '/');
    $localPath = $repoRoot . '/' . $relativePath;

    if (!is_file($localPath)) {
        fail("Local file not found: {$relativePath}");
    }

    // Normalise against the real path so "./.env" or "interviews/../.env" can't slip through.
    $realRoot = realpath($repoRoot);
    $realLocal = realpath($localPath);
    if ($realLocal === false || !str_starts_with($realLocal, $realRoot . '/')) {
        fail("Refusing to upload a file outside the repo: {$relativePath}");
    }
    $relativePath = substr($realLocal, strlen($realRoot) + 1);

    if (isExcluded($relativePath)) {
        fail("Refusing to upload local-only file: {$relativePath}");
    }

    $resolved[] = [
        'relative' => $relativePath,
        'local' => $localPath,
        'remote' => rtrim($remoteBase, '/') . '/' . $relativePath,
    ];
}

echo "Files to upload:\n";
foreach ($resolved as $file) {
    echo "  {$file['relative']} -> {$file['remote']}\n";
}
echo "\n";

if ($options['dry-run']) {
    echo "Dry run: no connection made, nothing uploaded.\n";
    exit(0);
}

$sftp = new SFTP($host, $port);

$authed = false;
if ($keyPath) {
    if (!is_file($keyPath)) {
        fail("DEPLOY_KEY_PATH set but file not found: {$keyPath}");
    }
    $key = PublicKeyLoader::load(file_get_contents($keyPath), $keyPassphrase ?: false);
    $authed = $sftp->login($user, $key);
} elseif ($pass) {
    $authed = $sftp->login($user, $pass);
} elseif (getenv('SSH_AUTH_SOCK')) {
    // No key or password configured: fall back to the running SSH agent.
    $authed = $sftp->login($user, new Agent());
} else {
    fail("No credentials configured. Set DEPLOY_PASS or DEPLOY_KEY_PATH, or run an SSH agent.");
}

if (!$authed) {
    fail("Authentication failed for {$user}@{$host}:{$port}.");
}

$failures = [];
foreach ($resolved as $file) {
    $remoteDir = dirname($file['remote']);
    // mkdir() with $recursive=true is a no-op if the directory already exists.
    $sftp->mkdir($remoteDir, -1, true);

    $ok = $sftp->put($file['remote'], $file['local'], SFTP::SOURCE_LOCAL_FILE);
    $localSize = filesize($file['local']);
    $remoteSize = $ok ? $sftp->filesize($file['remote']) : false;

    if ($ok && $remoteSize === $localSize) {
        echo "  uploaded  {$file['relative']} ({$localSize} bytes)\n";
    } else {
        echo "  FAILED    {$file['relative']}\n";
        $failures[] = $file['relative'];
    }
}

echo "\n";
if ($failures) {
    fwrite(STDERR, "Failed to upload: " . implode(', ', $failures) . "\n");
    exit(1);
}

echo "All " . count($resolved) . " file(s) uploaded successfully.\n";
