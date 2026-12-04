#!/usr/bin/env php
<?php
/**
 * publish.php
 * Publishes a Markdown Draft from the vault as an Interview on peopleandblogs.com:
 * renders interviews/<slug>.html, records its Sitemap Entry in sitemap.xml,
 * runs the Site Build, commits, then ships: pushes to every Remote and deploys
 * the changed files over SFTP (see ship.php).
 *
 * Usage:
 *   php assets/files/scripts/publish.php ~/files/notes/work/people-blogs-drafts/rusty.md
 *
 * Options:
 *   --dry-run      Check the Draft and show what would happen; change nothing.
 *   --no-preview   Skip the local preview before the publish prompt.
 *   --no-deploy    Commit and push, but don't upload to the server.
 *   --queue        Schedule it even if Note Published is today or unset, so the
 *                  server's cron releases it (see release.php).
 *   --yes          Answer yes to every prompt, so it runs without a terminal
 *                  (cron, scripts, agents).
 *   --now=DATE     Pretend today is DATE (YYYY-MM-DD), to test.
 *   -m "message"   Use this commit message instead of the generated one.
 *
 * Drafts live in the vault's work/people-blogs-drafts/ folder, and nowhere else.
 *
 * Draft frontmatter (vault style; list or plain values both work):
 *   Note Title        required, the Interviewee's name, e.g. "Rusty"
 *   Note Slug         required, e.g. "rusty" -> /interviews/rusty
 *   Note Description  required, one sentence
 *   Note Site         required, the blog's address as shown on its card, e.g. "alien.c64sets.com"
 *   Note Blurb        optional sitemap line (defaults to the Description)
 *   Note Published    optional, to backdate a new Interview, or, if it's a date
 *                     after today, to schedule it (see below)
 *   Note Topics       optional list, in the same style as Note Status. Each name
 *                     must already be used in sitemap.xml (a typo lists the valid
 *                     ones). Written to the Sitemap Entry as <pb:topic>, and the
 *                     build turns them into /topics. With none, a new Interview
 *                     publishes with a warning and an update keeps the topics it has.
 * Written back after publishing: Note Status, Note Type, Note Published,
 * Note Updated, Note URL.
 *
 * Scheduling: a new Interview whose Note Published is after today (or any new
 * one with --queue) is rendered as usual but not published. It is written as a
 * bundle in scheduled/<date>-<slug>/ (gitignored) and uploaded to
 * DEPLOY_QUEUE_BASE on the server; nothing in the site changes and nothing is
 * committed. The draft gets Note Status "Scheduled" (and Note URL). Running it
 * again replaces the bundle, and drops one for another date. The server's cron
 * runs release.php to publish it on its date; ship.php and publish.php also
 * release anything due locally first, and commit it.
 *
 * Draft body: the text before the first heading finishes the intro, after the
 * series line ("This conversation is with Rusty."). The visit sentence ("Do go
 * visit alien.c64sets.com and say hello!") is generated from Note Site, linked
 * to https:// plus that address; a Draft that still writes its own "Do go
 * visit ... say hello!" sentence has it replaced by the generated one. Each
 * "## Question" heading starts one question and its answer. Headings are put in
 * title case.
 */

declare(strict_types=1);

require __DIR__ . '/release-lib.php';
require __DIR__ . '/smartquotes.php';
require __DIR__ . '/toc.php';
require __DIR__ . '/jsonld.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const BRANCH = 'main';
const DRAFTS_FOLDER = 'work/people-blogs-drafts';
const SNAPSHOT_EXTENSIONS = ['html', 'xml', 'opml', 'json'];
const SKIP_DIRS = ['.git', 'vendor', 'node_modules'];
const DEFAULT_AUTHOR = ['Zachary Kai', 'https://zacharykai.net/'];
const AUTHORS = [
    'Manuel Moreale' => 'https://manuelmoreale.com/',
    'Zachary Kai' => 'https://zacharykai.net/',
];
const INTRO_START = '<a href="/about">People And Blogs</a> is a series founded by '
    . '<a href="https://manuelmoreale.com/" rel="noopener">Manuel Moreale</a> and now run by '
    . '<a href="https://zacharykai.net/" rel="noopener">Zachary Kai</a>, featuring the people behind '
    . 'personal blogs and the stories of their corners of the web.';

/** The intro's visit sentence for a blog address (Note Site): the address is the link text. */
function visit_sentence(string $site): string {
    $address = rtrim(preg_replace('#^https?://#i', '', trim($site)), '/');
    return 'Do go visit <a href="https://' . esc_attr($address) . '" rel="noopener">' . esc($address) . '</a> and say hello!';
}

$siteDir = dirname(__DIR__, 3);
$errors = [];

// Helpers

function say(string $msg = ''): void {
    echo $msg . PHP_EOL;
}

function fail(string $msg): never {
    fwrite(STDERR, PHP_EOL . 'Error: ' . $msg . PHP_EOL);
    exit(1);
}

function ask(string $question): bool {
    global $opts;
    if ($opts['yes']) {
        say("$question yes (--yes)");
        return true;
    }
    if (!stream_isatty(STDIN)) {
        fail("$question needs an answer, but there's no terminal. Run it again with --yes to answer yes.");
    }
    $answer = readline($question . ' [y/N] ');
    return is_string($answer) && in_array(strtolower(trim($answer)), ['y', 'yes'], true);
}

function run(string $cmd, ?array &$output = null): int {
    $output = [];
    exec($cmd . ' 2>&1', $output, $code);
    return $code;
}

function git(string $args, ?array &$output = null): int {
    global $siteDir;
    return run('git -C ' . escapeshellarg($siteDir) . ' ' . $args, $output);
}

function esc(string $s): string {
    return htmlspecialchars($s, ENT_NOQUOTES | ENT_HTML5, 'UTF-8', false);
}

function esc_attr(string $s): string {
    return htmlspecialchars($s, ENT_COMPAT | ENT_HTML5, 'UTF-8', false);
}

function human_date(string $ymd): string {
    return date('j M Y', strtotime($ymd));
}

/** Title case: capitalise the first letter of every space-separated word, in text only (not inside tags or entities). */
function title_case(string $html): string {
    $parts = preg_split('/(<[^>]*>|&(?:#\d+|#[xX][0-9a-fA-F]+|[A-Za-z][A-Za-z0-9]*);)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    foreach ($parts as $i => $part) {
        if ($part === '' || $part[0] === '<' || $part[0] === '&') {
            continue;
        }
        // After an entity inside a word (don&#39;t) only a space starts a new word;
        // after one that opens a word (&quot;hi) the text still starts one.
        $afterEntity = $i > 1 && ($parts[$i - 1][0] ?? '') === '&' && preg_match('/\S$/', $parts[$i - 2]) === 1;
        $start = $afterEntity ? '(\s)' : '(^|\s)';
        $parts[$i] = preg_replace_callback('/' . $start . '([^\sA-Za-z0-9]*)([a-z])/', fn($m) => $m[1] . $m[2] . strtoupper($m[3]), $part);
    }
    return implode('', $parts);
}

// Arguments

$opts = ['dry-run' => false, 'no-preview' => false, 'no-deploy' => false, 'queue' => false, 'yes' => false, 'message' => null, 'now' => null];
$draftArg = null;
for ($i = 1; $i < count($argv); $i++) {
    $arg = $argv[$i];
    if ($arg === '-m') {
        $opts['message'] = $argv[++$i] ?? fail('-m needs a message.');
    } elseif (str_starts_with($arg, '--now=')) {
        $opts['now'] = substr($arg, strlen('--now='));
    } elseif (in_array(ltrim($arg, '-'), ['dry-run', 'no-preview', 'no-deploy', 'queue', 'yes'], true) && str_starts_with($arg, '--')) {
        $opts[ltrim($arg, '-')] = true;
    } elseif (str_starts_with($arg, '-')) {
        fail("Unknown option: $arg");
    } else {
        $draftArg = $arg;
    }
}
if ($draftArg === null) {
    fail('No Draft given. Usage: publish path/to/draft.md [--dry-run] [--no-preview] [--no-deploy] [--queue] [--yes] [--now=DATE] [-m "message"]');
}
$today = site_today($opts['now']);

// Only the Drafts folder: refuse before reading anything

$draftPath = realpath($draftArg);
if ($draftPath === false || !is_file($draftPath)) {
    fail("Draft not found: $draftArg");
}
if (strtolower(pathinfo($draftPath, PATHINFO_EXTENSION)) !== 'md') {
    fail('The Draft must be a Markdown (.md) file.');
}

function find_vault_root(string $dir): ?string {
    while ($dir !== '/' && $dir !== '' && $dir !== '.') {
        if (is_dir($dir . '/.obsidian')) {
            return $dir;
        }
        $dir = dirname($dir);
    }
    return null;
}

// The outreach tracker (work/people-blogs/) and the walled-off folders are
// private, so an Interview Draft has to sit directly in the Drafts folder.
$vaultRoot = find_vault_root(dirname($draftPath));
if ($vaultRoot === null || dirname($draftPath) !== $vaultRoot . '/' . DRAFTS_FOLDER) {
    fail('Interview Drafts must sit directly in the vault\'s ' . DRAFTS_FOLDER . '/ folder. Publish reads nothing from anywhere else.');
}

// Scheduled Interviews that have come due go out first (and are committed), so
// this publish builds on what the server's cron has already released.

if ($opts['dry-run']) {
    release_due($siteDir, $siteDir . '/scheduled', $today, true);
} else {
    exec('git -C ' . escapeshellarg($siteDir) . ' rev-parse --abbrev-ref HEAD 2>&1', $headOut);
    if (is_dir($siteDir . '/scheduled') && list_bundles($siteDir . '/scheduled') && trim($headOut[0] ?? '') !== BRANCH) {
        fail('The site repo is not on ' . BRANCH . '. Switch to ' . BRANCH . ' before publishing.');
    }
    release_and_commit($siteDir, $today, false);
}

// Frontmatter

/** Splits a Draft into [frontmatter lines, body]. */
function split_draft(string $text): array {
    $text = str_replace("\r\n", "\n", $text);
    if (!preg_match('/\A---\n(.*?)\n---\n?(.*)\z/s', $text, $m)) {
        return [[], $text];
    }
    return [explode("\n", $m[1]), $m[2]];
}

/** Strips one pair of matching YAML quotes, unescaping as YAML does. */
function unquote(string $v): string {
    $v = trim($v);
    if (strlen($v) >= 2 && $v[0] === '"' && str_ends_with($v, '"')) {
        return stripcslashes(substr($v, 1, -1));
    }
    if (strlen($v) >= 2 && $v[0] === "'" && str_ends_with($v, "'")) {
        return str_replace("''", "'", substr($v, 1, -1));
    }
    return $v;
}

/** Parses the simple YAML Obsidian writes: scalars, inline [lists] and "- item" lists. */
function parse_frontmatter(array $lines): array {
    $fields = [];
    $key = null;
    foreach ($lines as $line) {
        if (preg_match('/^\s+-\s*(.*)$/', $line, $m) && $key !== null) {
            $fields[$key][] = unquote($m[1]);
        } elseif (preg_match('/^([^\s:#][^:]*):\s*(.*)$/', $line, $m)) {
            $key = trim($m[1]);
            $value = trim($m[2]);
            if ($value === '') {
                $fields[$key] = [];
            } elseif (str_starts_with($value, '[') && str_ends_with($value, ']')) {
                $fields[$key] = array_values(array_filter(array_map(
                    fn($v) => unquote($v), explode(',', substr($value, 1, -1))
                ), 'strlen'));
            } else {
                $fields[$key] = [unquote($value)];
            }
        }
    }
    return $fields;
}

function field(array $fields, string $key): string {
    return trim($fields[$key][0] ?? '');
}

/** Replaces (or appends) a frontmatter key, written in the vault's list style. */
function set_frontmatter(array $lines, string $key, string $value, bool $asList = true): array {
    $new = $asList ? ["$key:", "  - $value"] : ["$key: $value"];
    $out = [];
    $placed = false;
    $skipping = false;
    foreach ($lines as $line) {
        if ($skipping && preg_match('/^\s+-/', $line)) {
            continue;
        }
        $skipping = false;
        if (preg_match('/^' . preg_quote($key, '/') . ':/', $line)) {
            array_push($out, ...$new);
            $placed = true;
            $skipping = true;
            continue;
        }
        $out[] = $line;
    }
    if (!$placed) {
        array_push($out, ...$new);
    }
    return $out;
}

$draftText = file_get_contents($draftPath);
[$fmLines, $body] = split_draft($draftText);
$fm = parse_frontmatter($fmLines);

// A leading "# Title" line is the title, not part of the body.
$h1 = null;
if (preg_match('/\A\s*#\s+(.+?)\s*\n/', $body, $m)) {
    $h1 = $m[1];
    $body = substr($body, strlen($m[0]));
}

$title = field($fm, 'Note Title') ?: ($h1 ?? '');
$slug = strtolower(field($fm, 'Note Slug'));
$description = field($fm, 'Note Description');
$blurb = field($fm, 'Note Blurb') ?: lcfirst($description);
$site = field($fm, 'Note Site');

foreach (['Note Title' => $title, 'Note Slug' => $slug, 'Note Description' => $description,
          'Note Site' => $site] as $key => $value) {
    if ($value === '') {
        $errors[] = "Missing frontmatter: $key";
    }
}
if ($slug !== '' && !preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug)) {
    $errors[] = "Note Slug must be lowercase letters, numbers and hyphens: '$slug'";
}
if ($slug === 'index') {
    $errors[] = "Note Slug can't be 'index': that's the Interviews page.";
}

// Sitemap

$sitemapPath = $siteDir . '/sitemap.xml';
$sitemap = file_get_contents($sitemapPath);
$interviewUrl = SITE_URL . '/interviews/' . $slug;

// New Interview or update?

$interviewPath = $siteDir . "/interviews/$slug.html";
$isUpdate = false;
$published = $today;
[$author, $authorUrl] = DEFAULT_AUTHOR;

if ($slug !== '' && is_file($interviewPath)) {
    if (rtrim(field($fm, 'Note URL'), '/') !== $interviewUrl) {
        $errors[] = "interviews/$slug.html already exists, and this Draft isn't linked to it. Pick another Note Slug, "
            . "or, if this Draft really is that Interview, add `Note URL: $interviewUrl` to its frontmatter.";
    } else {
        $isUpdate = true;
        $existing = file_get_contents($interviewPath);
        if (preg_match('/class="dt-published" datetime="(\d{4}-\d{2}-\d{2})"/', $existing, $m)) {
            $published = $m[1];
        }
        // An update keeps the Interview's original byline.
        if (preg_match('/class="p-author h-card"[^>]*>([^<]+)</', $existing, $m) && isset(AUTHORS[$m[1]])) {
            [$author, $authorUrl] = [$m[1], AUTHORS[$m[1]]];
        }
    }
} elseif (field($fm, 'Note Published') !== '') {
    $ts = strtotime(field($fm, 'Note Published'));
    if ($ts === false) {
        $errors[] = "Can't read Note Published as a date: '" . field($fm, 'Note Published') . "'";
    } else {
        $published = date('Y-m-d', $ts);
    }
}
$updated = $isUpdate ? $today : $published;
$scheduled = !$isUpdate && ($opts['queue'] || $published > $today);
if ($isUpdate && $opts['queue']) {
    $errors[] = "--queue is for new Interviews: interviews/$slug.html is already published.";
}

// Topics

$topicNames = array_values(array_filter(array_map('trim', $fm['Note Topics'] ?? []), 'strlen'));
$validTopics = sitemap_topics($sitemap);
[$topics, $unknownTopics] = resolve_topics($topicNames, $validTopics);
if ($unknownTopics) {
    $errors[] = 'Unknown Note Topics: ' . implode(', ', $unknownTopics) . '. Valid topics: ' . implode(', ', $validTopics) . '.';
}
$topicsNote = '';
if (!$topicNames) {
    // An update with no Note Topics keeps what the Sitemap Entry already has.
    $found = $isUpdate ? find_entry($sitemap, $interviewUrl) : null;
    $topics = $found ? entry_topics(substr($sitemap, $found[0], $found[1])) : [];
    $topicsNote = $topics
        ? ' (kept from sitemap.xml: the Draft has no Note Topics)'
        : '  WARNING: no Note Topics, so it will not appear on /topics until some are added';
}

// Markdown -> HTML

$images = []; // destination (site-relative) => source path

function resolve_image(string $name): ?string {
    global $draftPath, $vaultRoot;
    $candidates = [dirname($draftPath) . '/' . $name, $vaultRoot . '/' . DRAFTS_FOLDER . '/files/' . $name];
    foreach ($candidates as $c) {
        if (is_file($c)) {
            return realpath($c);
        }
    }
    return null;
}

function image_html(string $src, string $alt, int $lineNo): string {
    global $images, $slug, $errors;
    $size = '';
    if (trim($alt) === '') {
        $errors[] = "Line $lineNo: image '$src' has no alt text. Write it as ![[$src|description]] or ![description]($src).";
    }
    if (!preg_match('#^(https?:)?//|^/#', $src)) {
        $source = resolve_image(rawurldecode($src));
        if ($source === null) {
            $errors[] = "Line $lineNo: can't find image '$src' next to the Draft or in " . DRAFTS_FOLDER . '/files/.';
        } else {
            $file = strtolower(preg_replace('/[^A-Za-z0-9._-]+/', '-', basename($source)));
            $dest = "assets/imgs/interviews/$slug/$file";
            $images[$dest] = $source;
            $src = "/$dest";
            $dims = @getimagesize($source);
            if ($dims !== false) {
                $size = ' width="' . $dims[0] . '" height="' . $dims[1] . '"';
            }
        }
    }
    return '<picture class="interview-img"><img src="' . esc_attr($src) . '"' . $size . ' alt="' . esc_attr($alt) . '" loading="lazy"></picture>';
}

function link_html(string $url, string $textHtml): string {
    $external = preg_match('#^https?://#', $url) && !preg_match('#^https?://(www\.)?peopleandblogs\.com#', $url);
    return '<a href="' . esc_attr($url) . '"' . ($external ? ' rel="noopener"' : '') . '>' . $textHtml . '</a>';
}

function inline(string $s, int $lineNo): string {
    global $errors;
    $ph = [];
    $keep = function (string $html) use (&$ph): string {
        $key = "\x01" . count($ph) . "\x02";
        $ph[$key] = $html;
        return $key;
    };

    $s = preg_replace_callback('/(`+)(.+?)\1/', fn($m) => $keep('<code>' . esc(trim($m[2])) . '</code>'), $s);
    $s = preg_replace_callback('/<(https?:\/\/[^>\s]+)>/', fn($m) => $keep(link_html($m[1], esc($m[1]))), $s);
    $s = preg_replace_callback('/<\/?[A-Za-z][A-Za-z0-9-]*(?:\s[^<>]*)?\/?>/', fn($m) => $keep($m[0]), $s);
    $s = preg_replace_callback('/!\[\[([^\]|]+)(?:\|([^\]]*))?\]\]/', function ($m) use ($keep, $lineNo) {
        $alt = isset($m[2]) && !preg_match('/^\d+(x\d+)?$/', $m[2]) ? $m[2] : '';
        return $keep(image_html(trim($m[1]), $alt, $lineNo));
    }, $s);
    $s = preg_replace_callback('/!\[([^\]]*)\]\(\s*<?([^)\s>]+)>?(?:\s+"[^"]*")?\s*\)/',
        fn($m) => $keep(image_html($m[2], $m[1], $lineNo)), $s);
    $s = preg_replace_callback('/\[([^\]]+)\]\(\s*<?([^)\s>]+)>?(?:\s+"[^"]*")?\s*\)/',
        fn($m) => $keep(link_html($m[2], inline($m[1], $lineNo))), $s);

    if (preg_match('/\[\[([^\]]+)\]\]/', $s, $m)) {
        $errors[] = "Line $lineNo: Obsidian link [[{$m[1]}]] won't work on the site. Use [text](url) instead.";
    }
    if (str_contains($s, '[^')) {
        $errors[] = "Line $lineNo: footnotes aren't supported yet.";
    }

    $s = esc($s);
    $s = preg_replace('/\*\*(?=\S)(.+?)(?<=\S)\*\*/u', '<strong>$1</strong>', $s);
    $s = preg_replace('/(?<!\w)__(?=\S)(.+?)(?<=\S)__(?!\w)/u', '<strong>$1</strong>', $s);
    $s = preg_replace('/(?<![*\w])\*(?=\S)(.+?)(?<=\S)\*(?![*\w])/u', '<em>$1</em>', $s);
    $s = preg_replace('/(?<!\w)_(?=\S)(.+?)(?<=\S)_(?!\w)/u', '<em>$1</em>', $s);
    $s = preg_replace('/~~(?=\S)(.+?)(?<=\S)~~/u', '<del>$1</del>', $s);
    $s = preg_replace('/==(?=\S)(.+?)(?<=\S)==/u', '<mark>$1</mark>', $s);

    for ($i = 0; $i < 5 && str_contains($s, "\x01"); $i++) {
        $s = strtr($s, $ph);
    }
    return $s;
}

/** Renders list items ([lineNo, indent, ordered, text]) as nested <ul>/<ol> lines. */
function render_list(array $items, int $depth = 0): array {
    $pad = str_repeat('    ', $depth);
    $tag = $items[0][2] ? 'ol' : 'ul';
    $base = $items[0][1];
    $out = ["$pad<$tag>"];
    $count = count($items);
    for ($i = 0; $i < $count; $i++) {
        [$no, , , $text] = $items[$i];
        $children = [];
        while ($i + 1 < $count && $items[$i + 1][1] > $base) {
            $children[] = $items[++$i];
        }
        $li = "$pad    <li>" . inline(preg_replace('/^\[[ xX]\]\s+/', '', $text), $no);
        if ($children) {
            $out[] = $li;
            array_push($out, ...render_list($children, $depth + 2));
            $out[] = "$pad    </li>";
        } else {
            $out[] = $li . '</li>';
        }
    }
    $out[] = "$pad</$tag>";
    return $out;
}

/**
 * Turns Markdown lines into a list of blocks: ['type' => question|html|p|pre, 'html' => ...].
 * "## " is a question (h3, inside the Interview's h2); "### " and deeper go one level down.
 */
function render_blocks(array $lines): array {
    global $errors;
    $blocks = [];
    $n = count($lines);
    $i = 0;
    $isBlockStart = fn(string $l) => preg_match('/^(#{1,6}\s|```|~~~|>|(\*\*\*|---|___)\s*$|\s*([-*+]|\d+[.)])\s+)/', $l);

    while ($i < $n) {
        [$no, $line] = $lines[$i];

        if (trim($line) === '') {
            $i++;
            continue;
        }

        if (preg_match('/^(```|~~~)/', $line, $fence)) {
            $code = [];
            for ($i++; $i < $n && !str_starts_with($lines[$i][1], $fence[1]); $i++) {
                $code[] = $lines[$i][1];
            }
            $i++;
            $blocks[] = ['type' => 'pre', 'html' => '<pre><code>' . esc(implode("\n", $code)) . '</code></pre>'];
            continue;
        }

        if (preg_match('/^(#{1,6})\s+(.+?)\s*#*\s*$/', $line, $m)) {
            $level = strlen($m[1]);
            if ($level === 1) {
                $errors[] = "Line $no: use ## for questions. The page title comes from Note Title.";
            }
            $level = min(6, max(3, $level + 1));
            $html = title_case(inline($m[2], $no));
            $blocks[] = ['type' => $level === 3 ? 'question' : 'html', 'html' => "<h$level>$html</h$level>"];
            $i++;
            continue;
        }

        if (preg_match('/^(\*\*\*|---|___)\s*$/', $line)) {
            $blocks[] = ['type' => 'html', 'html' => '<hr>'];
            $i++;
            continue;
        }

        if (str_starts_with($line, '>')) {
            $inner = [];
            for (; $i < $n && str_starts_with($lines[$i][1], '>'); $i++) {
                $inner[] = [$lines[$i][0], preg_replace('/^>\s?/', '', $lines[$i][1])];
            }
            if (preg_match('/^\[!\w+\]/', $inner[0][1])) {
                $errors[] = "Line $no: Obsidian callouts (> [!note]) won't work on the site.";
                continue;
            }
            $innerHtml = array_map(fn($b) => $b['html'], render_blocks($inner));
            $blocks[] = ['type' => 'html', 'html' => "<blockquote>\n    " . implode("\n    ", $innerHtml) . "\n</blockquote>"];
            continue;
        }

        if (preg_match('/^\s*([-*+]|\d+[.)])\s+/', $line)) {
            $items = [];
            for (; $i < $n; $i++) {
                [$lno, $l] = $lines[$i];
                if (preg_match('/^(\s*)([-*+]|\d+[.)])\s+(.*)$/', $l, $m)) {
                    $indent = strlen(str_replace("\t", '    ', $m[1]));
                    $items[] = [$lno, $indent, ctype_digit(rtrim($m[2], '.)')), $m[3]];
                } elseif (trim($l) !== '' && preg_match('/^\s+\S/', $l) && $items) {
                    $items[count($items) - 1][3] .= ' ' . trim($l);
                } else {
                    break;
                }
            }
            $blocks[] = ['type' => 'html', 'html' => implode("\n", render_list($items))];
            continue;
        }

        if (preg_match('/^<\/?[A-Za-z]/', $line)) {
            $raw = [];
            for (; $i < $n && trim($lines[$i][1]) !== ''; $i++) {
                $raw[] = $lines[$i][1];
            }
            $blocks[] = ['type' => 'html', 'html' => implode("\n", $raw)];
            continue;
        }

        // Paragraph: single newlines are line breaks, as in Obsidian.
        $para = [];
        for (; $i < $n && trim($lines[$i][1]) !== '' && !($para && $isBlockStart($lines[$i][1])); $i++) {
            $para[] = inline(rtrim(preg_replace('/(\s{2,}|\\\\)$/', '', $lines[$i][1])), $lines[$i][0]);
        }
        $blocks[] = ['type' => 'p', 'html' => '<p>' . implode('<br>', $para) . '</p>'];
    }
    return $blocks;
}

/** Returns [intro html, body html]: the text before the first question, then one <section> per question. */
function render_body(string $markdown, int $lineOffset): array {
    global $errors;
    // Obsidian %%comments%% are private and never published (newlines kept, so line numbers stay right).
    $markdown = preg_replace_callback('/%%.*?%%/s', fn($m) => str_repeat("\n", substr_count($m[0], "\n")), $markdown);
    $lines = [];
    foreach (explode("\n", rtrim($markdown)) as $k => $l) {
        $lines[] = [$k + 1 + $lineOffset, $l];
    }
    $blocks = render_blocks($lines);

    $intro = [];
    $questions = [];
    foreach ($blocks as $b) {
        if ($b['type'] === 'question') {
            $questions[] = [$b];
        } elseif ($questions) {
            $questions[count($questions) - 1][] = $b;
        } elseif ($b['type'] === 'p') {
            // The visit sentence is generated from Note Site; one a Draft still carries is dropped.
            $text = trim(preg_replace('/\s*Do go visit\b.*?say hello!\s*/s', ' ', substr($b['html'], 3, -4)));
            if ($text !== '') {
                $intro[] = $text;
            }
        } else {
            $errors[] = 'Only plain paragraphs can go before the first question; they finish the intro.';
        }
    }
    if (!$intro) {
        $errors[] = 'The Draft needs an intro line before the first question, e.g. "This conversation is with Rusty."';
    }
    if (!$questions) {
        $errors[] = 'The Draft has no questions. Start each one with a "## " heading.';
    }

    $out = [str_repeat(' ', 16) . '<!-- Interview -->', str_repeat(' ', 16) . '<section>',
            str_repeat(' ', 20) . '<h2>Interview</h2>'];
    foreach ($questions as $q) {
        $out[] = '';
        $out[] = str_repeat(' ', 20) . '<section>';
        foreach ($q as $b) {
            $pad = str_repeat(' ', 24);
            $out[] = $b['type'] === 'pre' ? $pad . $b['html'] : $pad . str_replace("\n", "\n" . $pad, $b['html']);
        }
        $out[] = str_repeat(' ', 20) . '</section>';
    }
    $out[] = str_repeat(' ', 16) . '</section>';

    return [implode(' ', $intro), implode("\n", $out)];
}

$normalized = str_replace("\r\n", "\n", $draftText);
[$introHtml, $bodyHtml] = render_body($body, substr_count($normalized, "\n") - substr_count($body, "\n"));

if ($errors) {
    fail("The Draft needs fixing first:\n  - " . implode("\n  - ", array_unique($errors)));
}

// Curly quotes in the rendered text nodes (smartquotes.php); tags, attributes and code are untouched.
$introHtml = smart_quotes_html($introHtml);
// Every question gets an id, and a native <details> contents block goes above the interview (toc.php).
$bodyHtml = smart_quotes_html(add_toc($bodyHtml));

$interviewHtml = strtr(file_get_contents(__DIR__ . '/templates/interview.html'), [
    '{{SLUG}}' => $slug,
    '{{NAME}}' => esc($title),
    '{{NAME_BODY}}' => esc(smart_quotes($title)),
    '{{DESCRIPTION}}' => esc_attr($description),
    '{{PUBLISHED}}' => $published,
    '{{UPDATED}}' => $updated,
    '{{PUBLISHED_HUMAN}}' => human_date($published),
    '{{UPDATED_HUMAN}}' => human_date($updated),
    '{{AUTHOR}}' => $author,
    '{{AUTHOR_URL}}' => $authorUrl,
    '{{INTRO}}' => INTRO_START . ' ' . $introHtml . ' ' . visit_sentence($site),
    '{{CONTENT}}' => $bodyHtml,
    '{{JSONLD}}' => jsonld_interview(smart_quotes($title), $description, $interviewUrl, $published, $updated, $author, $authorUrl, $site),
]);

$entry = sitemap_entry($title, $interviewUrl, $published, $updated, $blurb, $site, $author, $topics);

$message = $opts['message'] ?? ($isUpdate
    ? "edit: revised the interview with $title."
    : "post: the interview with $title.");

say(($isUpdate ? 'Updating' : ($scheduled ? 'Scheduling' : 'Publishing')) . ": $title");
say("  URL:       $interviewUrl");
say("  Site:      $site");
say("  Byline:    $author");
say('  Topics:    ' . ($topics ? implode(', ', $topics) : 'none') . $topicsNote);
say("  Published: " . human_date($published) . ($isUpdate ? '  |  Updated: ' . human_date($updated) : ''));
if ($images) {
    say('  Images:    ' . implode(', ', array_keys($images)));
}
say($scheduled ? "  Releases:  " . human_date($published) . ' (no commit now; the release commits it)' : "  Commit:    $message");

// Scheduled: a bundle for the server's queue, and nothing else changes

if ($scheduled) {
    $bundleName = "$published-$slug";
    $bundleDir = "$siteDir/scheduled/$bundleName";
    $oldBundles = array_values(array_filter(list_bundles("$siteDir/scheduled"), fn($b) => $b['slug'] === $slug));
    $bundleFiles = array_merge(
        array_map(fn($d) => "scheduled/$bundleName/$d", array_keys($images)),
        ["scheduled/$bundleName/interview.html", "scheduled/$bundleName/entry.xml"] // entry.xml last: it completes the bundle
    );
    $deployCmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/deploy.php') . ' --queue --queue-replace=' . escapeshellarg($slug)
        . ' ' . implode(' ', array_map('escapeshellarg', $bundleFiles));

    say("  Bundle:    scheduled/$bundleName/");
    $sameDay = array_filter(list_bundles("$siteDir/scheduled"), fn($b) => $b['date'] === $published && $b['slug'] !== $slug);
    if ($sameDay || published_on($sitemap, $published)) {
        say("  Warning:   another Interview already has " . human_date($published) . '; only one goes out a day, so this one will slip to a later day.');
    }
    foreach ($oldBundles as $b) {
        if ($b['dir'] !== $bundleDir) {
            say('  Replaces:  scheduled/' . basename($b['dir']) . '/ (dropped here and in the queue)');
        }
    }

    if ($opts['dry-run']) {
        $preview = sys_get_temp_dir() . "/publish-preview-$slug.html";
        file_put_contents($preview, $interviewHtml);
        say();
        say('Sitemap Entry (inserted on release):');
        echo $entry;
        say();
        say("Dry run: nothing changed. The rendered Interview is at $preview");
        exit(0);
    }

    $deploying = !$opts['no-deploy'];
    if ($deploying) {
        say();
        if (!ask('Schedule and upload to the queue?')) {
            exit(1);
        }
    }

    foreach ($oldBundles as $b) {
        remove_tree($b['dir']);
    }
    foreach ($images as $dest => $source) {
        @mkdir(dirname("$bundleDir/$dest"), 0755, true);
        copy($source, "$bundleDir/$dest");
    }
    @mkdir($bundleDir, 0755, true);
    file_put_contents("$bundleDir/interview.html", $interviewHtml);
    file_put_contents("$bundleDir/entry.xml", $entry);
    say();
    say("Bundle written: scheduled/$bundleName/");

    if ($deploying) {
        say();
        passthru($deployCmd, $queueCode);
        if ($queueCode !== 0) {
            fail("The upload to the queue failed (output above). The bundle is written locally; run publish again to retry.");
        }
    } else {
        say("Not uploaded (--no-deploy). To upload it:");
        say("  php assets/files/scripts/deploy.php --queue --queue-replace=$slug " . implode(' ', $bundleFiles));
    }

    $fmLines = set_frontmatter($fmLines, 'Note Status', 'Scheduled');
    if (!isset($fm['Note Type'])) {
        $fmLines = set_frontmatter($fmLines, 'Note Type', 'Interview');
    }
    $fmLines = set_frontmatter($fmLines, 'Note Published', $published, false);
    $fmLines = set_frontmatter($fmLines, 'Note URL', $interviewUrl, false);
    [, $originalBody] = split_draft($draftText);
    file_put_contents($draftPath, "---\n" . implode("\n", $fmLines) . "\n---\n" . $originalBody);
    say('Draft updated with Note Status "Scheduled", Note Published and Note URL.');
    say();
    say("Scheduled: $interviewUrl goes live on " . human_date($published) . ' when release.php runs.');
    exit(0);
}

// Dry run stops here

if ($opts['dry-run']) {
    $preview = sys_get_temp_dir() . "/publish-preview-$slug.html";
    file_put_contents($preview, $interviewHtml);
    say();
    say('Sitemap Entry:');
    echo $entry;
    say();
    say("Dry run: nothing changed. The rendered Interview is at $preview");
    exit(0);
}

// Git preflight

git('rev-parse --abbrev-ref HEAD', $out);
if (trim($out[0] ?? '') !== BRANCH) {
    fail('The site repo is not on ' . BRANCH . '. Switch to ' . BRANCH . ' before publishing.');
}
git('status --porcelain', $dirtyBefore);

// Snapshot, so a "no" (or a failed build) puts every file back

function snapshot(string $root): array {
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        fn($f) => !($f->isDir() && in_array($f->getFilename(), SKIP_DIRS, true))
    ));
    foreach ($it as $f) {
        if (in_array(strtolower($f->getExtension()), SNAPSHOT_EXTENSIONS, true)) {
            $files[substr($f->getPathname(), strlen($root) + 1)] = file_get_contents($f->getPathname());
        }
    }
    return $files;
}

$before = snapshot($siteDir);
$copiedImages = []; // site-relative path => previous contents (null if new)

function rollback(): void {
    global $siteDir, $before, $copiedImages;
    foreach (snapshot($siteDir) as $rel => $content) {
        if (!array_key_exists($rel, $before)) {
            unlink("$siteDir/$rel");
        } elseif ($before[$rel] !== $content) {
            file_put_contents("$siteDir/$rel", $before[$rel]);
        }
    }
    foreach ($copiedImages as $rel => $old) {
        $old === null ? @unlink("$siteDir/$rel") : file_put_contents("$siteDir/$rel", $old);
        @rmdir(dirname("$siteDir/$rel"));
    }
    say('Rolled back: the site is exactly as it was.');
}

// Write the Interview, its images and its Sitemap Entry, then build

foreach ($images as $dest => $source) {
    $abs = "$siteDir/$dest";
    $copiedImages[$dest] = is_file($abs) ? file_get_contents($abs) : null;
    @mkdir(dirname($abs), 0755, true);
    copy($source, $abs);
}

file_put_contents($interviewPath, $interviewHtml);

// Newest first: a new Interview goes straight after the marker.
$sitemap = sitemap_insert($sitemap, $interviewUrl, $entry);
if ($sitemap === null) {
    rollback();
    fail("Couldn't find where Interviews start in sitemap.xml (looked for '<!-- INTERVIEWS -->').");
}
file_put_contents($sitemapPath, $sitemap);

say();
say('Building the site...');
$code = run(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/sitebuild.php'), $buildOutput);
$buildFailed = $code !== 0 || preg_grep('/\bERROR\b|Fatal error|Uncaught/', $buildOutput);
if ($buildFailed) {
    say(implode(PHP_EOL, $buildOutput));
    rollback();
    fail('The Site Build failed (output above).');
}

$after = snapshot($siteDir);
$changed = array_keys(array_filter($after, fn($c, $rel) => ($before[$rel] ?? null) !== $c, ARRAY_FILTER_USE_BOTH));
$changed = array_merge($changed, array_keys($images));
sort($changed);

say();
say('Changed files (' . count($changed) . '):');
foreach ($changed as $rel) {
    say('  ' . (array_key_exists($rel, $before) || isset($copiedImages[$rel]) ? 'M ' : 'A ') . $rel);
}

// Preview, then confirm

$server = null;
if (!$opts['no-preview']) {
    for ($port = 8000; $port < 8020; $port++) {
        $sock = @fsockopen('127.0.0.1', $port);
        if (!$sock) {
            break;
        }
        fclose($sock);
    }
    $server = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $siteDir, __DIR__ . '/preview-router.php'],
        [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
        $pipes
    );
    usleep(300000);
    $previewUrl = "http://127.0.0.1:$port/interviews/$slug";
    say();
    say("Preview: $previewUrl");
    run('xdg-open ' . escapeshellarg($previewUrl) . ' >/dev/null 2>&1 &');
}

// Files that already had uncommitted edits: any the build also touched get
// committed and deployed with this Interview, so say so before asking.
$swept = [];
$untouched = [];
foreach ($dirtyBefore as $line) {
    $path = trim(substr($line, 3), '"');
    if (in_array($path, $changed, true)) {
        $swept[] = $path;
    } else {
        $untouched[] = $path;
    }
}
if ($untouched) {
    say();
    say('Left alone (uncommitted before publishing, not part of this publish):');
    foreach ($untouched as $p) {
        say("  $p");
    }
}
if ($swept) {
    say();
    say('WARNING: these files already had your uncommitted edits, and this publish changed them too.');
    say('Publishing commits and deploys those edits along with the Interview:');
    foreach ($swept as $p) {
        say("  $p");
    }
}

say();
$go = ask('Publish?');
if ($server) {
    proc_terminate($server);
    proc_close($server);
}
if (!$go) {
    rollback();
    exit(1);
}

// Commit only what this publish wrote

$tracked = array_values(array_filter($changed, fn($rel) => git('check-ignore -q ' . escapeshellarg($rel)) !== 0));
git('add -- ' . implode(' ', array_map('escapeshellarg', $tracked)));
if (git('commit -m ' . escapeshellarg($message), $out) !== 0) {
    say(implode(PHP_EOL, $out));
    fail('git commit failed (output above). The files are written but not committed.');
}
say();
say("Committed: $message");

// Record the publish in the Draft

$fmLines = set_frontmatter($fmLines, 'Note Status', 'Published');
if (!isset($fm['Note Type'])) {
    $fmLines = set_frontmatter($fmLines, 'Note Type', 'Interview');
}
$fmLines = set_frontmatter($fmLines, 'Note Published', $published, false);
if ($isUpdate) {
    $fmLines = set_frontmatter($fmLines, 'Note Updated', $updated, false);
}
$fmLines = set_frontmatter($fmLines, 'Note URL', $interviewUrl, false);
[, $originalBody] = split_draft($draftText);
file_put_contents($draftPath, "---\n" . implode("\n", $fmLines) . "\n---\n" . $originalBody);
say('Draft updated with Note Status, Note Published' . ($isUpdate ? ', Note Updated' : '') . ' and Note URL.');

// Ship: push to every Remote, then deploy

// Ship finds the tracked files from git; any gitignored ones it can't see,
// so name them.
$ignored = array_values(array_diff($changed, $tracked));
say();
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/ship.php')
    . ($opts['no-deploy'] ? ' --no-deploy' : '')
    . ($opts['now'] !== null ? ' --now=' . escapeshellarg($opts['now']) : '')
    . ($ignored ? ' ' . implode(' ', array_map('escapeshellarg', $ignored)) : ''), $shipCode);

say();
if ($shipCode !== 1 && !$opts['no-deploy']) {
    say("Live at: $interviewUrl");
} else {
    say("Not live yet: $interviewUrl goes live once a Ship deploys it.");
}
exit($shipCode);
