#!/usr/bin/env php
<?php
/**
 * server-install.php
 * Uploads the release tooling to the server, so a cron job can release
 * scheduled Interviews, and prints the crontab line to add. It installs
 * nothing itself: you add the cron line by hand.
 *
 * Usage:
 *   php assets/files/scripts/server-install.php [--dry-run]
 *
 * Options:
 *   --dry-run  Show the files and the crontab line; make no connection.
 *
 * Uploaded to the bin folder (DEPLOY_BIN_BASE, or <DEPLOY_QUEUE_BASE>/../bin):
 *   release.php, release-lib.php, sitebuild.php, smartquotes.php,
 *   templates/page.html
 * None of it needs git or composer. The log goes beside the queue folder
 * (DEPLOY_LOG_PATH, or <DEPLOY_QUEUE_BASE>/../release.log).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/deploy-common.php';

use phpseclib3\Net\SFTP;

const INSTALL_FILES = ['release.php', 'release-lib.php', 'sitebuild.php', 'smartquotes.php', 'templates/page.html'];

loadEnvFile(dirname(__DIR__, 3) . '/.env');

$dry = false;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--dry-run') {
        $dry = true;
    } else {
        fail("Unknown option: $arg");
    }
}

$docroot = env('DEPLOY_REMOTE_BASE');
$queue = env('DEPLOY_QUEUE_BASE');
if (!env('DEPLOY_HOST') || !env('DEPLOY_USER') || !$docroot || !$queue) {
    fail("DEPLOY_HOST, DEPLOY_USER, DEPLOY_REMOTE_BASE and DEPLOY_QUEUE_BASE must be set (via .env or the environment). See .env.example.");
}
$docroot = rtrim($docroot, '/');
$queue = rtrim($queue, '/');
$bin = rtrim(env('DEPLOY_BIN_BASE', dirname($queue) . '/bin'), '/');
$log = env('DEPLOY_LOG_PATH', dirname($queue) . '/release.log');

foreach (INSTALL_FILES as $rel) {
    if (!is_file(__DIR__ . '/' . $rel)) {
        fail("Missing local file: $rel");
    }
}

echo "Files to upload:\n";
foreach (INSTALL_FILES as $rel) {
    echo "  $rel -> $bin/$rel\n";
}
echo "\nAdd this line to the server's crontab (crontab -e). Nothing has been installed:\n\n";
echo "  7 * * * * php $bin/release.php --root=$docroot --queue=$queue >> $log 2>&1\n\n";

if ($dry) {
    echo "Dry run: no connection made, nothing uploaded.\n";
    exit(0);
}

$sftp = connectSftp();
$sftp->mkdir($queue, -1, true);
$failures = [];
foreach (INSTALL_FILES as $rel) {
    $local = __DIR__ . '/' . $rel;
    $remote = "$bin/$rel";
    $sftp->mkdir(dirname($remote), -1, true);
    $ok = $sftp->put($remote, $local, SFTP::SOURCE_LOCAL_FILE) && $sftp->filesize($remote) === filesize($local);
    echo ($ok ? '  uploaded  ' : '  FAILED    ') . "$rel\n";
    if (!$ok) {
        $failures[] = $rel;
    }
}
echo "\n";
if ($failures) {
    fwrite(STDERR, 'Failed to upload: ' . implode(', ', $failures) . "\n");
    exit(1);
}
echo "Uploaded. The queue folder $queue exists. Now add the crontab line above.\n";
