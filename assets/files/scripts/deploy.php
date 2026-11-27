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
 *   php assets/files/scripts/deploy.php --queue --queue-replace=mike scheduled/2026-12-01-mike/entry.xml ...
 *   php assets/files/scripts/deploy.php --queue --queue-replace=mike     (cancels a scheduled Interview)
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

require __DIR__ . '/deploy-common.php';

// This script lives at <site>/assets/files/scripts/, so the site root is three
// directories up.
$repoRoot = dirname(__DIR__, 3);

use phpseclib3\Net\SFTP;

/** Parse CLI args into [files[], options{}]. */
function parseArgs(array $argv): array
{
    $files = [];
    $options = ['dry-run' => false, 'manifest' => null, 'queue' => false, 'queue-replace' => null];

    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--dry-run') {
            $options['dry-run'] = true;
        } elseif ($arg === '--queue') {
            $options['queue'] = true;
        } elseif (str_starts_with($arg, '--queue-replace=')) {
            $options['queue-replace'] = substr($arg, strlen('--queue-replace='));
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

if ($options['queue-replace'] !== null && !$options['queue']) {
    fail("--queue-replace only works with --queue.");
}
if ($options['queue-replace'] !== null && !preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $options['queue-replace'])) {
    fail("--queue-replace needs a slug: lowercase letters, numbers and hyphens.");
}
if (empty($files) && $options['queue-replace'] === null) {
    fail("No files given. Usage: php assets/files/scripts/deploy.php file1 file2 ... OR --manifest=path.txt");
}

$remoteKey = $options['queue'] ? 'DEPLOY_QUEUE_BASE' : 'DEPLOY_REMOTE_BASE';
$remoteBase = env($remoteKey);
$host = env('DEPLOY_HOST');
$user = env('DEPLOY_USER');

if (!$host || !$user || !$remoteBase) {
    fail("DEPLOY_HOST, DEPLOY_USER, and {$remoteKey} must be set (via .env or the environment). See .env.example.");
}

// Local-only files that must never reach the web root.
function isExcluded(string $relativePath): bool
{
    $basename = basename($relativePath);
    $excludedNames = ['deploy-manifest.txt', '.gitignore', 'README.md', 'LICENSE'];
    $excludedPrefixes = ['.git/', '.claude/', 'assets/files/scripts/', 'scheduled/'];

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

    if ($options['queue']) {
        if (!preg_match('#^scheduled/\d{4}-\d{2}-\d{2}-[a-z0-9-]+/#', $relativePath)) {
            fail("--queue only uploads files inside a scheduled/<date>-<slug>/ bundle: {$relativePath}");
        }
        $remotePath = substr($relativePath, strlen('scheduled/'));
    } elseif (isExcluded($relativePath)) {
        fail("Refusing to upload local-only file: {$relativePath}");
    } else {
        $remotePath = $relativePath;
    }

    $resolved[] = [
        'relative' => $relativePath,
        'local' => $localPath,
        'remote' => rtrim($remoteBase, '/') . '/' . $remotePath,
    ];
}

if ($options['queue-replace'] !== null) {
    echo "Queue bundles to delete first: *-{$options['queue-replace']}/ in {$remoteBase}\n\n";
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

$sftp = connectSftp();

if ($options['queue-replace'] !== null) {
    $listing = $sftp->nlist(rtrim($remoteBase, '/'));
    foreach (is_array($listing) ? $listing : [] as $name) {
        if (preg_match('/^\d{4}-\d{2}-\d{2}-' . preg_quote($options['queue-replace'], '/') . '$/', $name)) {
            $sftp->delete(rtrim($remoteBase, '/') . '/' . $name, true);
            echo "  removed   {$name}/\n";
        }
    }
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
