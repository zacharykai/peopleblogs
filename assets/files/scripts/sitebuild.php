#!/usr/bin/env php
<?php
/**
 * sitebuild.php
 * Site Build for peopleandblogs.com.
 *
 * Reads every Sitemap Entry in sitemap.xml (the source of truth) and
 * regenerates the derived pages and feed:
 *   - interviews/index.html   all Interviews, grouped by year, newest first
 *   - index.html              the latest Interviews, between markers
 *   - topics.html             every Interview, grouped by topic (topics come from pb:topic in sitemap.xml)
 *   - sitemap.html            every page and Interview
 *   - assets/rss.xml          the latest 25 Interviews, full text
 *   - assets/atom.xml         the same Interviews, as Atom
 *   - assets/feed.json        the same Interviews, as JSON Feed 1.1
 *   - assets/blogroll.opml    every interviewee's blog, as an OPML outline
 *   - interviews/<slug>.html  the Previous and Next links of every Interview, between markers
 *   - interviews/<slug>.html  the Topics line of every Interview, between markers
 *
 * Usage:
 *   php assets/files/scripts/sitebuild.php [--root=<site root>] [--now=YYYY-MM-DD]
 *
 * --root  Build another copy of the site (default: the repo this script is in).
 *         Templates always come from beside this script, so a copy of
 *         sitebuild.php, smartquotes.php and templates/page.html can build a
 *         docroot on its own (see server-install.php).
 * --now   Pretend today is this date (only matters for an empty site).
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require __DIR__ . '/smartquotes.php';

// Topics, in the order topics.html lists them: how it is built, money,
// the blog itself, subjects. Every pb:topic in sitemap.xml must be listed here.
const TOPICS = [
    'Static Site Generators' => 'Blogs built with Jekyll, Hugo, Eleventy, Astro and the like.',
    'WordPress' => 'Blogs that run on WordPress, hosted or installed on their own server.',
    'Hosted Platforms' => 'Blogs published on a service that runs the software for them.',
    'Custom-Built CMS' => 'Blogs that run on a publishing system their author wrote.',
    'Hand-Coded HTML' => 'Blogs written as plain HTML and CSS, by hand.',
    'Neocities' => 'Blogs hosted on Neocities.',
    'Self-Hosting' => 'Blogs on servers or home hardware their authors run themselves.',
    'IndieWeb' => 'Blogs that follow IndieWeb ideas: your own domain, webmentions, posting on your own site first.',
    'Reader-Supported' => 'Blogs that earn money from their readers, through memberships, donations or paid subscriptions.',
    'Free To Run' => 'Blogs that cost little or nothing to keep online.',
    'Long-Running Blogs' => 'Blogging for roughly fifteen years or more.',
    'Newsletters' => 'Blogs that also go out by email.',
    'Personal Journaling' => 'Blogs kept as a diary or a record of everyday life.',
    'Tech And Programming' => 'Blogs about software, the web and building things with code.',
    'Design And Art' => 'Blogs about design, illustration and other visual art.',
    'Writing And Books' => 'Blogs about writing, reading and books.',
    'Photography' => 'Blogs built around photographs.',
];

// Helpers

function log_msg(string $msg): void {
    echo '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
}

function esc(string $text): string {
    return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

// Body text gets curly quotes (see smartquotes.php); attributes stay as they are.
function esc_text(string $text): string {
    return esc(smart_quotes($text));
}

function topic_slug(string $topic): string {
    return trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($topic)), '-');
}

function display_date(string $date): string {
    return date('j M Y', strtotime($date));
}

function replace_between_markers(string $file, string $name, string $replacement): bool {
    $start   = "<!-- $name-START -->";
    $end     = "<!-- $name-END -->";
    $pattern = '/' . preg_quote($start, '/') . '.*?' . preg_quote($end, '/') . '/s';

    if (!file_exists($file)) {
        log_msg('SKIP ' . basename($file) . ': file not found');
        return false;
    }

    $content    = file_get_contents($file);
    $newContent = preg_replace($pattern, $start . "\n" . $replacement . $end, $content);

    if ($newContent === null || !preg_match($pattern, $content)) {
        log_msg('ERROR: ' . $name . ' markers not found in ' . basename($file));
        return false;
    }

    file_put_contents($file, $newContent);
    return true;
}

// Sitemap Entries

function load_entries(string $site_dir, string $site_url): array {
    $xml = simplexml_load_file($site_dir . 'sitemap.xml');
    if ($xml === false) {
        log_msg('ERROR: could not read sitemap.xml');
        exit(1);
    }

    $entries = ['interviews' => [], 'pages' => []];

    foreach ($xml->url as $url) {
        $pb   = $url->children('pb', true);
        $loc  = (string) $url->loc;
        $path = '/' . ltrim(substr($loc, strlen($site_url)), '/');

        $entry = [
            'title'     => (string) $pb->title,
            'path'      => $path,
            'published' => (string) $pb->published,
            'updated'   => (string) $url->lastmod,
            'blurb'     => (string) $pb->content,
            'site'      => (string) $pb->site,
            'author'    => (string) $pb->author,
            'topics'    => array_map('strval', iterator_to_array($pb->topic, false)),
        ];

        if (strpos($path, '/interviews/') === 0) {
            $entries['interviews'][] = $entry;
        } else {
            $entries['pages'][] = $entry;
        }
    }

    usort($entries['interviews'], fn($a, $b) => strcmp($b['published'], $a['published']));
    usort($entries['pages'], fn($a, $b) => strcmp($a['title'], $b['title']));

    return $entries;
}

function newest_date(array $interviews): string {
    $dates = array_merge(array_column($interviews, 'published'), array_column($interviews, 'updated'));
    return $dates ? max($dates) : ($GLOBALS['build_now'] ?? date('Y-m-d'));
}

// Pages

function render_page(string $site_dir, array $vars, string $current_nav = ''): string {
    $page = file_get_contents(__DIR__ . '/templates/page.html');
    foreach ($vars as $key => $value) {
        $page = str_replace('{{' . $key . '}}', $value, $page);
    }
    if ($current_nav !== '') {
        $page = str_replace('<a href="' . $current_nav . '">', '<a href="' . $current_nav . '" aria-current="page">', $page);
    }
    return $page;
}

function interview_cards(array $interviews, string $indent, bool $dates = true): string {
    $cards = '';
    foreach ($interviews as $i) {
        $cards .= $indent . '<a href="' . esc($i['path']) . '" class="card">'
                . '<span class="card-name">' . esc_text($i['title']) . '</span>'
                . '<span class="card-site">' . esc($i['site']) . '</span>'
                . ($dates ? '<time class="card-date" datetime="' . esc($i['published']) . '">' . display_date($i['published']) . '</time>' : '')
                . "</a>\n";
    }
    return $cards;
}

function bake_interviews_index(string $site_dir, array $entries): void {
    $interviews = $entries['interviews'];
    $count      = count($interviews);

    // The page's own Sitemap Entry keeps its published date stable; the
    // last-modified date follows the newest Interview.
    $self      = array_values(array_filter($entries['pages'], fn($p) => $p['path'] === '/interviews'));
    $published = $self[0]['published'] ?? newest_date($interviews);
    $updated   = max($self[0]['updated'] ?? '', newest_date($interviews));

    $by_year = [];
    foreach ($interviews as $i) {
        $by_year[substr($i['published'], 0, 4)][] = $i;
    }
    krsort($by_year);

    $groups = '';
    foreach ($by_year as $year => $group) {
        $cards   = interview_cards($group, '                    ');
        $groups .= "\n                <h2>$year</h2>\n"
                 . "                <div class=\"cards\">\n$cards                </div>\n";
    }

    $content = <<<HTML
            <!-- Page Header -->
            <header>
                <!-- Breadcrumbs -->
                <p class="crumbs"><a href="/">Home</a> / Interviews</p>
                <!-- Page Title -->
                <h1 id="top" class="p-name">Interviews</h1>
            </header>

            <!-- Page Body -->
            <section class="e-content">

                <p>All $count interviews are listed below, newest first. Pick a name and wander in.</p>

                <p>Prefer a list to wander through? Every interviewee’s blog is in <a href="/assets/blogroll.opml">one OPML file</a>.</p>

                <!-- Interview List -->$groups
            </section>
HTML;

    $page = render_page($site_dir, [
        'SLUG'        => 'interviews',
        'TITLE'       => 'Interviews',
        'PUBLISHED'   => $published,
        'UPDATED'     => $updated,
        'DESCRIPTION' => "All $count People And Blogs interviews, newest first.",
        'CONTENT'     => $content,
    ], '/interviews');

    file_put_contents($site_dir . 'interviews/index.html', $page);
    log_msg("WROTE interviews/index.html ($count Interviews)");
}

// Topics

/** Interviews by topic, in TOPICS order, each list alphabetical by name. Stops on a topic TOPICS doesn't know. */
function group_by_topic(array $interviews): array {
    $groups = [];
    foreach ($interviews as $i) {
        foreach ($i['topics'] as $topic) {
            if (!isset(TOPICS[$topic])) {
                log_msg('ERROR: unknown topic "' . $topic . '" on ' . $i['path'] . ' (add it to TOPICS in sitebuild.php)');
                exit(1);
            }
            $groups[$topic][] = $i;
        }
    }
    $ordered = [];
    foreach (array_keys(TOPICS) as $topic) {
        if (isset($groups[$topic])) {
            usort($groups[$topic], fn($a, $b) => strcasecmp($a['title'], $b['title']));
            $ordered[$topic] = $groups[$topic];
        }
    }
    return $ordered;
}

function bake_topics_page(string $site_dir, array $entries): void {
    $interviews = $entries['interviews'];
    $count      = count($interviews);
    $groups     = group_by_topic($interviews);

    $self      = array_values(array_filter($entries['pages'], fn($p) => $p['path'] === '/topics'));
    $published = $self[0]['published'] ?? newest_date($interviews);
    $updated   = max($self[0]['updated'] ?? '', newest_date($interviews));

    $contents = '';
    $sections = '';
    foreach ($groups as $topic => $group) {
        $slug      = topic_slug($topic);
        $contents .= '                    <li><a href="#' . $slug . '">' . esc_text($topic) . '</a> (' . count($group) . ")</li>\n";
        $sections .= "\n                <h2 id=\"$slug\">" . esc_text($topic) . "</h2>\n"
                   . '                <p>' . esc_text(TOPICS[$topic]) . "</p>\n"
                   . "                <div class=\"cards\">\n"
                   . interview_cards($group, '                    ', false)
                   . "                </div>\n";
    }

    $content = <<<HTML
            <!-- Page Header -->
            <header>
                <!-- Breadcrumbs -->
                <p class="crumbs"><a href="/">Home</a> / Topics</p>
                <!-- Page Title -->
                <h1 id="top" class="p-name">Topics</h1>
            </header>

            <!-- Page Body -->
            <section class="e-content">

                <p>All $count interviews, grouped by topic. An interview can sit under several topics. Prefer the full list? It is on the <a href="/interviews">interviews page</a>.</p>

                <!-- Contents -->
                <nav aria-label="Topics">
                    <ul>
$contents                    </ul>
                </nav>
$sections
            </section>
HTML;

    $page = render_page($site_dir, [
        'SLUG'        => 'topics',
        'TITLE'       => 'Topics',
        'PUBLISHED'   => $published,
        'UPDATED'     => $updated,
        'DESCRIPTION' => "All $count People And Blogs interviews grouped by topic, from how a blog is built to what it is about.",
        'CONTENT'     => $content,
    ], '/topics');

    file_put_contents($site_dir . 'topics.html', $page);
    log_msg('WROTE topics.html (' . count($groups) . " topics, $count Interviews)");
}

/**
 * Fills the Topics line of every Interview between its TOPICS markers, from
 * the pb:topic elements of its Sitemap Entry. No topics, no line. Only files
 * whose line changes are written.
 */
function bake_interview_topics(string $site_dir, array $interviews): void {
    $count = count($interviews);
    $written = 0;
    foreach ($interviews as $i) {
        $file = $site_dir . ltrim($i['path'], '/') . '.html';
        if (!file_exists($file)) {
            continue;
        }
        $links = array_map(fn($t) => '<a href="/topics#' . topic_slug($t) . '">' . esc_text($t) . '</a>', $i['topics']);
        $line  = $links ? '                <p class="meta topics">Topics: ' . implode(', ', $links) . "</p>\n" : '';

        $old     = file_get_contents($file);
        $pattern = '/<!-- TOPICS-START -->.*?<!-- TOPICS-END -->/s';
        if (!preg_match($pattern, $old)) {
            log_msg('WARNING: TOPICS markers not found in ' . basename($file));
            continue;
        }
        $block = "<!-- TOPICS-START -->\n" . $line . '                <!-- TOPICS-END -->';
        $new   = preg_replace_callback($pattern, fn() => $block, $old);
        if ($new !== $old) {
            file_put_contents($file, $new);
            $written++;
        }
    }
    log_msg("WROTE Topics lines ($written of $count Interviews changed)");
}

function bake_homepage(string $site_dir, array $interviews, int $latest = 6): void {
    $cards = interview_cards(array_slice($interviews, 0, $latest), '                    ');
    $block = "                <div class=\"cards\">\n$cards                </div>\n                ";
    if (replace_between_markers($site_dir . 'index.html', 'LATEST-INTERVIEWS', $block)) {
        log_msg("WROTE index.html (latest $latest Interviews)");
    }
}

function bake_sitemap(string $site_dir, array $entries): void {
    $interviews = $entries['interviews'];
    $count      = count($interviews);

    $pages = '';
    foreach ($entries['pages'] as $p) {
        $pages .= '                    <li><a href="' . esc($p['path']) . '">' . esc_text($p['title']) . '</a>'
                . ($p['blurb'] !== '' ? ': ' . esc_text($p['blurb']) : '') . "</li>\n";
    }
    $pages_section = $pages === '' ? '' : <<<HTML

                <h2 id="pages">Pages</h2>
                <ul>
$pages                </ul>

HTML;

    $items = '';
    foreach ($interviews as $i) {
        $items .= '                    <li><a href="' . esc($i['path']) . '">' . esc_text($i['title']) . '</a>'
                . ' (<time datetime="' . esc($i['published']) . '">' . display_date($i['published']) . '</time>): '
                . esc_text($i['blurb']) . "</li>\n";
    }

    $content = <<<HTML
            <!-- Page Header -->
            <header>
                <!-- Breadcrumbs -->
                <p class="crumbs"><a href="/">Home</a> / Sitemap</p>
                <!-- Page Title -->
                <h1 id="top" class="p-name">Sitemap</h1>
            </header>

            <!-- Page Body -->
            <section class="e-content">
$pages_section
                <h2 id="interviews">Interviews</h2>
                <ul>
$items                </ul>

            </section>
HTML;

    $page = render_page($site_dir, [
        'SLUG'        => 'sitemap',
        'TITLE'       => 'Sitemap',
        'PUBLISHED'   => '2026-10-21',
        'UPDATED'     => newest_date(array_merge($interviews, $entries['pages'])),
        'DESCRIPTION' => 'Every page and interview on People And Blogs.',
        'CONTENT'     => $content,
    ]);

    file_put_contents($site_dir . 'sitemap.html', $page);
    log_msg('WROTE sitemap.html (' . count($entries['pages']) . " pages, $count Interviews)");
}

// Previous And Next

/**
 * Fills the Previous and Next links of every Interview, in the head and at the
 * end of the page, between the PAGER-LINKS and PAGER markers. Interviews are
 * ordered by published date. "Previous" is the one before it, "Next" the one
 * after; the oldest has no Previous and the newest no Next. Only files whose
 * links change are written, so publishing one Interview touches the page
 * before it and nothing else.
 */
function bake_pagers(string $site_dir, array $interviews): void {
    $count = count($interviews);
    $written = 0;
    foreach ($interviews as $k => $i) {
        // $interviews is newest first.
        $next = $interviews[$k - 1] ?? null;
        $prev = $interviews[$k + 1] ?? null;
        $file = $site_dir . ltrim($i['path'], '/') . '.html';
        if (!file_exists($file)) {
            continue;
        }

        $links = '';
        $items = '';
        foreach ([['prev', 'Previous', $prev], ['next', 'Next', $next]] as [$rel, $label, $target]) {
            if ($target === null) {
                continue;
            }
            $links .= '        <link rel="' . $rel . '" href="' . esc($target['path']) . '">' . "\n";
            $items .= '                <a class="pager-' . $rel . '" href="' . esc($target['path']) . '" rel="' . $rel . '">'
                    . '<span class="pager-label">' . $label . ':</span> '
                    . '<span class="pager-name">' . esc_text($target['title']) . '</span></a>' . "\n";
        }
        $nav = $items === '' ? '' : "            <nav class=\"pager\" aria-label=\"More Interviews\">\n$items            </nav>\n";

        $old = file_get_contents($file);
        $new = $old;
        foreach (['PAGER-LINKS' => [$links, '        '], 'PAGER' => [$nav, '            ']] as $name => [$replacement, $indent]) {
            $pattern = '/<!-- ' . $name . '-START -->.*?<!-- ' . $name . '-END -->/s';
            if (!preg_match($pattern, $new)) {
                log_msg('WARNING: ' . $name . ' markers not found in ' . basename($file));
                continue 2;
            }
            $block = '<!-- ' . $name . "-START -->\n" . $replacement . $indent . '<!-- ' . $name . '-END -->';
            $new = preg_replace_callback($pattern, fn() => $block, $new);
        }
        if ($new !== $old) {
            file_put_contents($file, $new);
            $written++;
        }
    }
    log_msg("WROTE Previous and Next links ($written of $count Interviews changed)");
}

// Blogroll

function bake_blogroll(string $site_dir, array $interviews): void {
    $rows = array_filter($interviews, fn($i) => $i['site'] !== '');
    usort($rows, fn($a, $b) => strcasecmp($a['title'], $b['title']));

    $dom = new DOMDocument('1.0', 'UTF-8');
    $opml = $dom->createElement('opml');
    $opml->setAttribute('version', '2.0');
    $dom->appendChild($opml);

    $head = $dom->createElement('head');
    $opml->appendChild($head);
    $head->appendChild($dom->createElement('title', 'People And Blogs Interviewees'));
    $head->appendChild($dom->createElement('ownerName', 'Zachary Kai'));
    // The newest Interview's date, so a rebuild with no new content leaves the file unchanged.
    $head->appendChild($dom->createElement('dateModified', date(DATE_RFC2822, strtotime(newest_date($interviews)))));

    $body = $dom->createElement('body');
    $opml->appendChild($body);
    $group = $dom->createElement('outline');
    $group->setAttribute('text', 'People And Blogs Interviewees');
    $body->appendChild($group);

    foreach ($rows as $i) {
        $link = $dom->createElement('outline');
        $link->setAttribute('type', 'link');
        $link->setAttribute('text', $i['title']);
        $link->setAttribute('title', $i['title']);
        $link->setAttribute('htmlUrl', 'https://' . $i['site']);
        $link->setAttribute('url', 'https://' . $i['site']);
        $group->appendChild($link);
    }

    $dom->formatOutput = true;
    file_put_contents($site_dir . 'assets/blogroll.opml', $dom->saveXML());
    log_msg('WROTE assets/blogroll.opml (' . count($rows) . ' blogs)');
}

// Feed

function interview_content(string $file, string $site_url): array {
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8">' . file_get_contents($file));
    libxml_clear_errors();
    $xpath = new DOMXPath($dom);

    $description = '';
    $meta = $xpath->query('//meta[@name="description"]');
    if ($meta->length > 0) {
        $description = $meta->item(0)->getAttribute('content');
    }

    $section = $xpath->query('//section[contains(concat(" ", normalize-space(@class), " "), " e-content ")]');
    if ($section->length === 0) {
        return [$description, ''];
    }
    $node = $section->item(0);

    // The contents block is for the page itself; the feed carries the text only.
    $tocs = $xpath->query('.//details[contains(concat(" ", normalize-space(@class), " "), " toc ")]', $node);
    foreach (iterator_to_array($tocs) as $toc) {
        $parent = $toc->parentNode;
        // Take the "Contents" comment above it, and the blank line after it, too.
        $prev = $toc->previousSibling;
        while ($prev && $prev->nodeType === XML_TEXT_NODE && trim($prev->textContent) === '') {
            $prev = $prev->previousSibling;
        }
        if ($prev && $prev->nodeType === XML_COMMENT_NODE && trim($prev->textContent) === 'Contents') {
            while ($prev->nextSibling !== $toc) {
                $parent->removeChild($prev->nextSibling);
            }
            $parent->removeChild($prev);
        }
        $next = $toc->nextSibling;
        if ($next && $next->nodeType === XML_TEXT_NODE && trim($next->textContent) === '') {
            $parent->removeChild($next);
        }
        $parent->removeChild($toc);
    }

    // Feed readers need absolute links and image sources.
    $base = rtrim($site_url, '/');
    foreach ($xpath->query('.//*[@href or @src or @srcset]', $node) as $el) {
        foreach (['href', 'src', 'srcset'] as $attr) {
            $value = $el->getAttribute($attr);
            if (strpos($value, '/') === 0 && strpos($value, '//') !== 0) {
                $el->setAttribute($attr, $base . $value);
            }
        }
    }

    $html = '';
    foreach ($node->childNodes as $child) {
        $html .= $dom->saveHTML($child);
    }
    return [$description, trim($html)];
}

/** The latest Interviews with their full text, shared by every feed format. */
function feed_items(string $site_dir, string $site_url, array $interviews, int $latest = 25): array {
    $items = [];
    foreach (array_slice($interviews, 0, $latest) as $i) {
        $file = $site_dir . ltrim($i['path'], '/') . '.html';
        if (!file_exists($file)) {
            log_msg('WARNING: no page for ' . $i['path']);
            continue;
        }
        [$description, $content] = interview_content($file, $site_url);
        if ($content === '') {
            // The feeds are always full text, never a summary alone.
            log_msg('ERROR: no e-content in ' . $i['path'] . ', feed not written');
            exit(1);
        }
        $items[] = [
            'title'       => $i['title'],
            'url'         => rtrim($site_url, '/') . $i['path'],
            'description' => $description,
            'content'     => $content,
            'author'      => $i['author'],
            'published'   => $i['published'],
            'updated'     => $i['updated'],
        ];
    }
    return $items;
}

function bake_feed(string $site_dir, string $site_url, array $items): void {
    $dom = new DOMDocument('1.0', 'UTF-8');

    $rss = $dom->createElement('rss');
    $rss->setAttribute('version', '2.0');
    $rss->setAttribute('xmlns:content', 'http://purl.org/rss/1.0/modules/content/');
    $rss->setAttribute('xmlns:atom', 'http://www.w3.org/2005/Atom');
    $dom->appendChild($rss);

    $channel = $dom->createElement('channel');
    $rss->appendChild($channel);

    $channel->appendChild($dom->createElement('title', 'People And Blogs'));
    $channel->appendChild($dom->createElement('link', $site_url));
    $channel->appendChild($dom->createElement('description', 'A weekly series where interesting people talk about themselves and their blogs.'));
    $channel->appendChild($dom->createElement('language', 'en-US'));
    $channel->appendChild($dom->createElement('managingEditor', 'hello@peopleandblogs.com (Zachary Kai)'));
    $channel->appendChild($dom->createElement('webMaster', 'hello@peopleandblogs.com (Zachary Kai)'));
    // The newest Interview's date, not the build time, so a rebuild with no
    // new content leaves the feed unchanged.
    $channel->appendChild($dom->createElement('lastBuildDate', date(DATE_RSS, strtotime(feed_newest($items)))));

    $atom = $dom->createElement('atom:link');
    $atom->setAttribute('href', $site_url . 'assets/rss.xml');
    $atom->setAttribute('rel', 'self');
    $atom->setAttribute('type', 'application/rss+xml');
    $channel->appendChild($atom);

    foreach ($items as $i) {
        $item = $dom->createElement('item');
        $channel->appendChild($item);

        $title = $dom->createElement('title');
        $title->appendChild($dom->createTextNode($i['title']));
        $item->appendChild($title);
        $item->appendChild($dom->createElement('link', $i['url']));

        $desc = $dom->createElement('description');
        $desc->appendChild($dom->createTextNode($i['description']));
        $item->appendChild($desc);

        $encoded = $dom->createElement('content:encoded');
        $encoded->appendChild($dom->createCDATASection($i['content']));
        $item->appendChild($encoded);

        $creator = $dom->createElement('author');
        $creator->appendChild($dom->createTextNode('hello@peopleandblogs.com (' . $i['author'] . ')'));
        $item->appendChild($creator);

        $item->appendChild($dom->createElement('pubDate', date(DATE_RSS, strtotime($i['published']))));

        $guid = $dom->createElement('guid', $i['url']);
        $guid->setAttribute('isPermaLink', 'true');
        $item->appendChild($guid);
    }

    $dom->formatOutput = true;
    file_put_contents($site_dir . 'assets/rss.xml', $dom->saveXML());
    log_msg('WROTE assets/rss.xml (latest ' . count($items) . ' Interviews)');
}

/** The newest date among the items, published or updated. */
function feed_newest(array $items): string {
    $dates = array_merge(array_column($items, 'published'), array_column($items, 'updated'));
    return $dates ? max($dates) : ($GLOBALS['build_now'] ?? date('Y-m-d'));
}

function bake_atom(string $site_dir, string $site_url, array $items): void {
    $ns  = 'http://www.w3.org/2005/Atom';
    $dom = new DOMDocument('1.0', 'UTF-8');
    $add = function (DOMElement $parent, string $name, ?string $text = null, array $attrs = []) use ($dom, $ns): DOMElement {
        $el = $dom->createElementNS($ns, $name);
        if ($text !== null) {
            $el->appendChild($dom->createTextNode($text));
        }
        foreach ($attrs as $key => $value) {
            $el->setAttribute($key, $value);
        }
        $parent->appendChild($el);
        return $el;
    };

    $feed = $dom->createElementNS($ns, 'feed');
    $feed->setAttribute('xml:lang', 'en-US');
    $dom->appendChild($feed);

    $add($feed, 'title', 'People And Blogs');
    $add($feed, 'subtitle', 'A weekly series where interesting people talk about themselves and their blogs.');
    $add($feed, 'link', null, ['rel' => 'self', 'type' => 'application/atom+xml', 'href' => $site_url . 'assets/atom.xml']);
    $add($feed, 'link', null, ['rel' => 'alternate', 'type' => 'text/html', 'href' => $site_url]);
    $add($feed, 'id', $site_url);
    // The newest Interview's date, so a rebuild with no new content leaves the feed unchanged.
    $add($feed, 'updated', date(DATE_ATOM, strtotime(feed_newest($items))));
    $author = $add($feed, 'author');
    $add($author, 'name', 'Zachary Kai');
    $add($author, 'email', 'hello@peopleandblogs.com');

    foreach ($items as $i) {
        $entry = $add($feed, 'entry');
        $add($entry, 'title', $i['title']);
        $add($entry, 'link', null, ['rel' => 'alternate', 'type' => 'text/html', 'href' => $i['url']]);
        $add($entry, 'id', $i['url']);
        $add($entry, 'published', date(DATE_ATOM, strtotime($i['published'])));
        $add($entry, 'updated', date(DATE_ATOM, strtotime($i['updated'])));
        $by = $add($entry, 'author');
        $add($by, 'name', $i['author']);
        $add($entry, 'summary', $i['description']);
        $add($entry, 'content', $i['content'], ['type' => 'html']);
    }

    $dom->formatOutput = true;
    file_put_contents($site_dir . 'assets/atom.xml', $dom->saveXML());
    log_msg('WROTE assets/atom.xml (latest ' . count($items) . ' Interviews)');
}

function bake_jsonfeed(string $site_dir, string $site_url, array $items): void {
    $feed = [
        'version'       => 'https://jsonfeed.org/version/1.1',
        'title'         => 'People And Blogs',
        'home_page_url' => $site_url,
        'feed_url'      => $site_url . 'assets/feed.json',
        'description'   => 'A weekly series where interesting people talk about themselves and their blogs.',
        'language'      => 'en-US',
        'authors'       => [['name' => 'Zachary Kai']],
        'items'         => [],
    ];
    foreach ($items as $i) {
        $feed['items'][] = [
            'id'             => $i['url'],
            'url'            => $i['url'],
            'title'          => $i['title'],
            'summary'        => $i['description'],
            'content_html'   => $i['content'],
            'date_published' => date(DATE_ATOM, strtotime($i['published'])),
            'date_modified'  => date(DATE_ATOM, strtotime($i['updated'])),
            'authors'        => [['name' => $i['author']]],
        ];
    }
    file_put_contents($site_dir . 'assets/feed.json',
        json_encode($feed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
    log_msg('WROTE assets/feed.json (latest ' . count($items) . ' Interviews)');
}

// Run

// This script lives at <site>/assets/files/scripts/sitebuild.php, so the site
// root is three directories up.
$site_dir = dirname(__DIR__, 3);
$build_now = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--root=')) {
        $site_dir = substr($arg, strlen('--root='));
    } elseif (str_starts_with($arg, '--now=')) {
        $build_now = substr($arg, strlen('--now='));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $build_now)) {
            log_msg('ERROR: --now must be a date like 2026-12-01');
            exit(1);
        }
    } else {
        log_msg('ERROR: unknown option: ' . $arg);
        exit(1);
    }
}
$site_dir = rtrim($site_dir, '/') . DIRECTORY_SEPARATOR;
if (!is_file($site_dir . 'sitemap.xml')) {
    log_msg('ERROR: no sitemap.xml in ' . $site_dir);
    exit(1);
}
$site_url = 'https://peopleandblogs.com/';

$entries = load_entries($site_dir, $site_url);

log_msg('RUN  bake-interviews-index');
bake_interviews_index($site_dir, $entries);

log_msg('RUN  bake-homepage');
bake_homepage($site_dir, $entries['interviews']);

log_msg('RUN  bake-topics');
bake_topics_page($site_dir, $entries);
bake_interview_topics($site_dir, $entries['interviews']);

log_msg('RUN  bake-sitemap');
bake_sitemap($site_dir, $entries);

log_msg('RUN  bake-pagers');
bake_pagers($site_dir, $entries['interviews']);

log_msg('RUN  bake-blogroll');
bake_blogroll($site_dir, $entries['interviews']);

log_msg('RUN  bake-feeds');
$feed_items = feed_items($site_dir, $site_url, $entries['interviews']);
bake_feed($site_dir, $site_url, $feed_items);
bake_atom($site_dir, $site_url, $feed_items);
bake_jsonfeed($site_dir, $site_url, $feed_items);

log_msg('sitebuild done');
exit(0);
