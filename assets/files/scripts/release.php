#!/usr/bin/env php
<?php
/**
 * release.php
 * Releases scheduled Interviews: for the oldest bundle in the queue dated today or
 * earlier (one a day, so one Interview per RSS email; the rest wait), moves the Interview and its images into the site, inserts its
 * Sitemap Entry into sitemap.xml, deletes the bundle, then runs the Site Build
 * once. Safe to run again and again: with nothing due, it does nothing.
 *
 * Runs on the server from cron (see server-install.php) and locally, where
 * publish.php and ship.php call the same code. Needs no git and no vendor/.
 *
 * Usage:
 *   php release.php [--root=<site root>] [--queue=<queue dir>] [--now=YYYY-MM-DD] [--dry-run]
 *
 * Options:
 *   --root     The site to release into (default: the repo this script is in).
 *   --queue    Where bundles wait (default: <root>/scheduled).
 *   --now      Pretend today is this date, to test.
 *   --dry-run  Say what would be released; change nothing.
 *
 * Prints one line per release.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/release-lib.php';

function release_fail(string $msg): never {
    fwrite(STDERR, 'Error: ' . $msg . PHP_EOL);
    exit(1);
}

$root = null;
$queue = null;
$now = null;
$dry = false;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--root=')) {
        $root = substr($arg, strlen('--root='));
    } elseif (str_starts_with($arg, '--queue=')) {
        $queue = substr($arg, strlen('--queue='));
    } elseif (str_starts_with($arg, '--now=')) {
        $now = substr($arg, strlen('--now='));
    } elseif ($arg === '--dry-run') {
        $dry = true;
    } else {
        release_fail("Unknown option: $arg");
    }
}

$root = rtrim($root ?? dirname(__DIR__, 3), '/');
if (!is_file("$root/sitemap.xml")) {
    release_fail("No sitemap.xml in $root. Pass --root=<site root>.");
}
$queue = rtrim($queue ?? "$root/scheduled", '/');
$today = site_today($now);

if (!is_dir($queue)) {
    exit(0); // Nothing was ever scheduled.
}

$released = release_due($root, $queue, $today, $dry);
if ($released && !$dry) {
    if (!release_build($root)) {
        release_fail('The Site Build failed (output above). The released files are in place; run sitebuild.php --root=<site root> to rebuild.');
    }
}
exit(0);
