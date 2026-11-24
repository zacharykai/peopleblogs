<?php
/**
 * toc.php
 * Table of contents for an Interview page. Shared by publish.php (every new
 * Interview) and any one-off retrofit, so ids and the contents block always
 * come out the same.
 *
 *   heading_slug($html)  "Let’s Start Here?" -> "lets-start-here"
 *   add_toc($html)       gives every question (<h3>) an id, then puts a
 *                        <details class="toc"> before <!-- Interview -->
 *
 * Existing ids are kept, and a page already holding a contents block is left
 * alone. A page with fewer than two questions gets no contents block (the ids
 * are still added). sitebuild.php leaves the block out of the RSS feed.
 */

/** Lowercase, ASCII, hyphen-separated; apostrophes and quotes simply vanish. */
function heading_slug(string $html): string {
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = str_replace(["'", '’', '‘', '"', '“', '”'], '', $text);
    if (function_exists('transliterator_transliterate')) {
        $text = transliterator_transliterate('Any-Latin; Latin-ASCII', $text);
    } else {
        $text = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
    }
    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $text)), '-');
    return $slug !== '' ? $slug : 'section';
}

/** Returns the page with ids on its <h3> questions and a contents block before <!-- Interview -->. */
function add_toc(string $html): string {
    if (str_contains($html, '<details class="toc">')) {
        return $html;
    }
    preg_match_all('/\bid="([^"]*)"/', $html, $found);
    $used  = array_flip($found[1]);
    $items = [];

    $html = preg_replace_callback('/<h3((?:\s[^>]*)?)>(.*?)<\/h3>/s', function ($m) use (&$used, &$items) {
        $attrs = $m[1];
        if (preg_match('/\bid="([^"]*)"/', $attrs, $idm)) {
            $id = $idm[1];
        } else {
            $base = $id = heading_slug($m[2]);
            for ($n = 2; isset($used[$id]); $n++) {
                $id = "$base-$n";
            }
            $used[$id] = true;
            $attrs .= ' id="' . $id . '"';
        }
        $items[] = [$id, trim(strip_tags($m[2]))];
        return "<h3$attrs>{$m[2]}</h3>";
    }, $html);

    if (count($items) < 2 || !preg_match('/^( *)<!-- Interview -->$/m', $html, $at, PREG_OFFSET_CAPTURE)) {
        return $html;
    }
    $pad   = $at[1][0];
    $lines = [$pad . '<!-- Contents -->', $pad . '<details class="toc">', $pad . '    <summary>Contents</summary>',
              $pad . '    <nav aria-label="Contents">', $pad . '        <ol>'];
    foreach ($items as [$id, $text]) {
        $lines[] = $pad . '            <li><a href="#' . $id . '">' . $text . '</a></li>';
    }
    array_push($lines, $pad . '        </ol>', $pad . '    </nav>', $pad . '</details>', '');

    return substr_replace($html, implode("\n", $lines) . "\n", $at[0][1], 0);
}
