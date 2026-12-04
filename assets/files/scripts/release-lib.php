<?php
/**
 * release-lib.php
 * Shared by publish.php, release.php and ship.php: Sitemap Entry helpers and
 * the release of scheduled Interview bundles. No composer dependencies, so it
 * also runs on the server (see server-install.php).
 *
 * A bundle is a folder named <YYYY-MM-DD>-<slug>/ in the queue holding
 * interview.html, entry.xml (the Sitemap Entry) and any images at their
 * site-relative paths (assets/imgs/interviews/<slug>/...).
 */

declare(strict_types=1);

const SITE_URL = 'https://peopleandblogs.com';
const BUNDLE_PATTERN = '/^(\d{4}-\d{2}-\d{2})-([a-z0-9]+(?:-[a-z0-9]+)*)$/';
// Written by a release, so a local one commits exactly these besides the Interview and its images.
const RELEASE_DERIVED = ['sitemap.xml', 'index.html', 'interviews/index.html', 'topics.html', 'sitemap.html', 'assets/rss.xml', 'assets/blogroll.opml', 'assets/atom.xml', 'assets/feed.json'];

// PHP's own ini may say UTC; dates should be the machine's local day.
if (preg_match('#zoneinfo/(.+)$#', (string) @readlink('/etc/localtime'), $m)) {
    date_default_timezone_set($m[1]);
}

function valid_ymd(string $s): bool {
    $d = DateTime::createFromFormat('!Y-m-d', $s);
    return $d !== false && $d->format('Y-m-d') === $s;
}

/** Today's site-local date, or the --now override. */
function site_today(?string $now): string {
    if ($now === null) {
        return date('Y-m-d');
    }
    if (!valid_ymd($now)) {
        fwrite(STDERR, PHP_EOL . "Error: --now must be a date like 2026-12-01: '$now'" . PHP_EOL);
        exit(1);
    }
    return $now;
}

/** Returns [start, length] of the <url> block for $url in the sitemap, or null. */
function find_entry(string $xml, string $url): ?array {
    $loc = strpos($xml, '<loc>' . $url . '</loc>');
    if ($loc === false) {
        return null;
    }
    $start = strrpos(substr($xml, 0, $loc), '    <url>');
    $end = strpos($xml, "    </url>\n", $loc);
    if ($start === false || $end === false) {
        return null;
    }
    return [$start, $end + strlen("    </url>\n") - $start];
}

function sitemap_entry(string $title, string $url, string $published, string $lastmod, string $blurb, string $site, string $author, array $topics = []): string {
    $x = fn($s) => htmlspecialchars($s, ENT_XML1 | ENT_NOQUOTES, 'UTF-8');
    $comment = str_replace('--', '–', $title);
    return "    <url>\n"
        . "        <!-- $comment -->\n"
        . "        <pb:title>{$x($title)}</pb:title>\n"
        . "        <loc>$url</loc>\n"
        . "        <pb:published>$published</pb:published>\n"
        . "        <lastmod>$lastmod</lastmod>\n"
        . "        <pb:content>{$x($blurb)}</pb:content>\n"
        . "        <pb:site>{$x($site)}</pb:site>\n"
        . "        <pb:author>{$x($author)}</pb:author>\n"
        . implode('', array_map(fn($t) => "        <pb:topic>{$x($t)}</pb:topic>\n", $topics))
        . "    </url>\n";
}

/** The topics of one <url> block, in the order they are written. */
function entry_topics(string $entry): array {
    preg_match_all('#<pb:topic>(.*?)</pb:topic>#s', $entry, $m);
    return array_map(fn($s) => html_entity_decode($s, ENT_XML1, 'UTF-8'), $m[1]);
}

/** Every topic already used by an Interview in the sitemap, sorted. */
function sitemap_topics(string $xml): array {
    $topics = array_values(array_unique(entry_topics($xml)));
    sort($topics, SORT_NATURAL | SORT_FLAG_CASE);
    return $topics;
}

/**
 * Matches draft topic names against the valid ones, ignoring case.
 * Returns [names as the sitemap spells them, names that matched nothing].
 */
function resolve_topics(array $names, array $valid): array {
    $byLower = [];
    foreach ($valid as $v) {
        $byLower[strtolower($v)] = $v;
    }
    $resolved = [];
    $unknown = [];
    foreach ($names as $name) {
        $hit = $byLower[strtolower(trim($name))] ?? null;
        if ($hit === null) {
            $unknown[] = $name;
        } elseif (!in_array($hit, $resolved, true)) {
            $resolved[] = $hit;
        }
    }
    return [$resolved, $unknown];
}

/** Replaces the entry for $url, or puts a new one first (newest first). Null if the marker is missing. */
function sitemap_insert(string $sitemap, string $url, string $entry): ?string {
    $found = find_entry($sitemap, $url);
    if ($found) {
        return substr_replace($sitemap, $entry, $found[0], $found[1]);
    }
    $marker = "    <!-- INTERVIEWS -->\n\n";
    if (!str_contains($sitemap, $marker)) {
        return null;
    }
    return str_replace($marker, $marker . $entry . "\n", $sitemap);
}

/** Deletes a folder and everything in it. */
function remove_tree(string $dir): void {
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($dir);
}

/** Bundle folders in the queue as [dir, date, slug], oldest date first. */
function list_bundles(string $queue): array {
    $bundles = [];
    foreach (glob($queue . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
        if (preg_match(BUNDLE_PATTERN, basename($dir), $m)) {
            $bundles[] = ['dir' => $dir, 'date' => $m[1], 'slug' => $m[2]];
        }
    }
    usort($bundles, fn($a, $b) => [$a['date'], $a['slug']] <=> [$b['date'], $b['slug']]);
    return $bundles;
}

function release_log(string $msg): void {
    echo '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
}

/** True if an Interview in the sitemap is already dated $today. */
function published_on(string $sitemap, string $today): bool {
    $marker = strpos($sitemap, '<!-- INTERVIEWS -->');
    $interviews = $marker === false ? $sitemap : substr($sitemap, $marker);
    return str_contains($interviews, "<pb:published>$today</pb:published>");
}

/** Moves a bundle's dates to $today: the entry's pb:published and lastmod, and the Interview's dates and visible text. */
function restamp(string $entry, string $html, string $old, string $today): array {
    $humanOld = date('j M Y', strtotime($old));
    $humanNew = date('j M Y', strtotime($today));
    $entry = str_replace(["<pb:published>$old</pb:published>", '<lastmod>' . $old . '</lastmod>'],
        ["<pb:published>$today</pb:published>", "<lastmod>$today</lastmod>"], $entry);
    $html = str_replace(
        ['<meta name="date" content="' . $old . '">', '<meta name="last-modified" content="' . $old . '">',
         '<meta property="article:published_time" content="' . $old . '">', '<meta property="article:modified_time" content="' . $old . '">',
         '<time class="dt-published" datetime="' . $old . '">' . $humanOld . '</time>',
         '<time class="dt-updated" datetime="' . $old . '">' . $humanOld . '</time>'],
        ['<meta name="date" content="' . $today . '">', '<meta name="last-modified" content="' . $today . '">',
         '<meta property="article:published_time" content="' . $today . '">', '<meta property="article:modified_time" content="' . $today . '">',
         '<time class="dt-published" datetime="' . $today . '">' . $humanNew . '</time>',
         '<time class="dt-updated" datetime="' . $today . '">' . $humanNew . '</time>'],
        $html);
    $html = preg_replace('/("datePublished": ")' . $old . '"/', '${1}' . $today . '"', $html);
    $html = preg_replace('/("dateModified": ")' . $old . '"/', '${1}' . $today . '"', $html);
    return [$entry, $html];
}

/**
 * Releases the oldest bundle dated on or before $today into $root, and only
 * one a day (each Interview is one RSS item and one email): Interview and
 * images copied in, Sitemap Entry inserted, bundle deleted. A bundle the cap
 * delayed is restamped to $today. Nothing is released if an Interview already
 * carries today's date. Safe to repeat.
 * Returns the released bundles as [date, slug, title, files]; the build is not run here.
 */
function release_due(string $root, string $queue, string $today, bool $dry, bool $quiet = false): array {
    $released = [];
    $sitemapPath = $root . '/sitemap.xml';
    $bundles = list_bundles($queue);
    $due = array_values(array_filter($bundles, fn($b) => $b['date'] <= $today));
    if ($due && published_on(file_get_contents($sitemapPath), $today)) {
        release_log("already published today; waiting to release {$due[0]['date']} {$due[0]['slug']}");
        return [];
    }
    foreach ($bundles as $b) {
        if ($b['date'] > $today) {
            continue;
        }
        $dir = $b['dir'];
        $slug = $b['slug'];
        // A bundle is only complete once its last file, entry.xml, has arrived.
        if (!is_file("$dir/interview.html") || !is_file("$dir/entry.xml")) {
            release_log("skipped {$b['date']} $slug: bundle is incomplete");
            continue;
        }
        $entry = file_get_contents("$dir/entry.xml");
        $url = SITE_URL . '/interviews/' . $slug;
        if (!str_contains($entry, '<loc>' . $url . '</loc>')) {
            release_log("skipped {$b['date']} $slug: entry.xml doesn't point at /interviews/$slug");
            continue;
        }
        $title = preg_match('#<pb:title>(.*?)</pb:title>#s', $entry, $m)
            ? html_entity_decode($m[1], ENT_XML1, 'UTF-8') : $slug;

        // Only the Interview's own images may come along.
        $files = ['interviews/' . $slug . '.html' => "$dir/interview.html"];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $rel = substr($f->getPathname(), strlen($dir) + 1);
            if ($rel === 'interview.html' || $rel === 'entry.xml') {
                continue;
            }
            if (str_starts_with($rel, "assets/imgs/interviews/$slug/") && !str_contains($rel, '..')) {
                $files[$rel] = $f->getPathname();
            } else {
                release_log("ignored $rel in {$b['date']}-$slug: not an image of this Interview");
            }
        }

        $html = file_get_contents("$dir/interview.html");
        $restamped = $b['date'] < $today;
        if ($restamped) {
            [$entry, $html] = restamp($entry, $html, $b['date'], $today);
        }

        $images = count($files) - 1;
        $line = "{$b['date']} $slug -> interviews/$slug.html (" . $images . ' image' . ($images === 1 ? '' : 's') . ')'
            . ($restamped ? " restamped to $today" : '');
        if ($dry) {
            $quiet || release_log("would release $line");
            $released[] = ['date' => $b['date'], 'slug' => $slug, 'title' => $title, 'files' => array_keys($files)];
            break;
        }

        $sitemap = file_get_contents($sitemapPath);
        $updated = sitemap_insert($sitemap, $url, $entry);
        if ($updated === null) {
            fwrite(STDERR, "Error: couldn't find where Interviews start in sitemap.xml (looked for '<!-- INTERVIEWS -->')." . PHP_EOL);
            exit(1);
        }
        foreach ($files as $rel => $src) {
            @mkdir(dirname("$root/$rel"), 0755, true);
            $ok = $rel === "interviews/$slug.html" ? file_put_contents("$root/$rel", $html) !== false : copy($src, "$root/$rel");
            if (!$ok) {
                fwrite(STDERR, "Error: couldn't write $rel." . PHP_EOL);
                exit(1);
            }
        }
        // The Sitemap Entry goes in last, then the bundle goes; stopping in between only means a repeat.
        file_put_contents($sitemapPath, $updated);
        remove_tree($dir);
        release_log("released $line");
        $released[] = ['date' => $b['date'], 'slug' => $slug, 'title' => $title, 'files' => array_keys($files)];
        break;
    }
    return $released;
}

/** Runs the Site Build once against $root. Returns true on success. */
function release_build(string $root): bool {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/sitebuild.php')
        . ' --root=' . escapeshellarg($root) . ' 2>&1', $out, $code);
    if ($code !== 0 || preg_grep('/\bERROR\b|Fatal error|Uncaught/', $out)) {
        echo implode(PHP_EOL, $out) . PHP_EOL;
        return false;
    }
    return true;
}

/** md5 of every Interview page, by site-relative path. */
function interview_hashes(string $root): array {
    $hashes = [];
    foreach (glob($root . '/interviews/*.html') ?: [] as $file) {
        $hashes['interviews/' . basename($file)] = md5_file($file);
    }
    return $hashes;
}

/** "A", "A and B", "A, B and C". */
function name_list(array $names): string {
    $last = array_pop($names);
    return $names ? implode(', ', $names) . ' and ' . $last : $last;
}

/**
 * Local convergence for publish.php and ship.php: releases due bundles from
 * <root>/scheduled into the working tree, builds once, and commits them as
 * "post: the interview with <Name>." so the next ship can't put an older
 * index over what the server's cron already released. Exits on failure.
 */
function release_and_commit(string $root, string $now, bool $dry): array {
    $queue = $root . '/scheduled';
    $released = release_due($root, $queue, $now, true, !$dry);
    if (!$released || $dry) {
        return $dry ? $released : [];
    }

    $git = fn(string $args, ?array &$out = null): int => (function () use ($root, $args, &$out) {
        exec('git -C ' . escapeshellarg($root) . ' ' . $args . ' 2>&1', $out, $code);
        return $code;
    })();
    $touched = array_merge(RELEASE_DERIVED, ...array_map(fn($r) => $r['files'], $released));
    $git('status --porcelain -- ' . implode(' ', array_map('escapeshellarg', $touched)), $dirty);
    // The build also gives the Interview before the new one its Next link, so
    // it rewrites an older Interview; note which are dirty to commit only the build's changes.
    $git('status --porcelain -- interviews', $dirtyInterviews);
    $interviewHashes = interview_hashes($root);
    if ($dirty) {
        fwrite(STDERR, PHP_EOL . "Error: scheduled Interviews are due, but these files have uncommitted changes. Commit or stash them first:" . PHP_EOL . '  '
            . implode(PHP_EOL . '  ', $dirty) . PHP_EOL);
        exit(1);
    }

    release_due($root, $queue, $now, false);
    echo 'Building the site...' . PHP_EOL;
    if (!release_build($root)) {
        fwrite(STDERR, PHP_EOL . 'Error: the Site Build failed after releasing scheduled Interviews (output above). Nothing was committed.' . PHP_EOL);
        exit(1);
    }
    // Interviews the build rewrote (the one before the new one) are part of this release.
    $rewritten = array_keys(array_filter(interview_hashes($root), fn($h, $rel) => ($interviewHashes[$rel] ?? null) !== $h, ARRAY_FILTER_USE_BOTH));
    $dirtyPaths = array_map(fn($l) => trim(substr($l, 3), '"'), $dirtyInterviews);
    if ($clash = array_intersect($rewritten, $dirtyPaths)) {
        fwrite(STDERR, PHP_EOL . "Error: the build changed Interviews that already had uncommitted edits. Nothing was committed; review and commit these:" . PHP_EOL . '  '
            . implode(PHP_EOL . '  ', $clash) . PHP_EOL);
        exit(1);
    }
    $touched = array_merge($touched, $rewritten);
    $git('add -- ' . implode(' ', array_map('escapeshellarg', array_unique($touched))));
    $message = 'post: the interview with ' . name_list(array_column($released, 'title')) . '.';
    if ($git('commit -m ' . escapeshellarg($message), $out) !== 0) {
        fwrite(STDERR, implode(PHP_EOL, $out) . PHP_EOL . 'Error: git commit failed (output above). The released files are written but not committed.' . PHP_EOL);
        exit(1);
    }
    echo "Committed: $message" . PHP_EOL;
    return $released;
}
