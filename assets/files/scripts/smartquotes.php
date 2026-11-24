<?php
/**
 * smartquotes.php
 * Curly quotes for the body text of generated pages. Shared by sitebuild.php
 * and publish.php, so a rebuild or a new Interview never brings straight
 * quotes back.
 *
 *   smart_quotes($text)       plain text (escape it for HTML afterwards)
 *   smart_quotes_html($html)  an HTML fragment: only text nodes change; tags,
 *                             attributes, comments and <code>/<pre> stay as written
 */

/** Plain text: " becomes “ ” and ' becomes ’ (apostrophe, closing) or ‘ (opening). */
function smart_quotes(string $text): string {
    $open = '(?<![^\s(\[{—–“‘])';
    $text = preg_replace('/' . $open . '"/u', '“', $text);
    $text = str_replace('"', '”', $text);
    // Leading elisions (’90s, ’cause) are apostrophes, not opening quotes.
    $text = preg_replace('/' . $open . '\'(?=\d|(?:cause|em|til|tis|twas|round|bout|cuz)\b)/u', '’', $text);
    $text = preg_replace('/' . $open . '\'(?=\S)/u', '‘', $text);
    return str_replace('\'', '’', $text);
}

/** HTML fragment: the same rules on text nodes only, reading across inline tags as if they were not there. */
function smart_quotes_html(string $html): string {
    $inline = ['a', 'em', 'strong', 'i', 'b', 'span', 'cite', 'mark', 'time', 'abbr', 'small', 'sup', 'sub', 'del', 'ins', 'q', 'u', 's'];
    $raw    = ['script', 'style', 'pre', 'code', 'textarea', 'title'];
    $unit   = '/&(?:#\d+|#[xX][0-9a-fA-F]+|[A-Za-z][A-Za-z0-9]*);|./su';
    $dq     = ['"', '&quot;', '&#34;', '&#x22;'];
    $sq     = ["'", '&apos;', '&#39;', '&#x27;'];
    $elide  = ['cause', 'em', 'til', 'tis', 'twas', 'round', 'bout', 'cuz'];
    $openers = ['(', '[', '{', '—', '–', '‘', '“'];

    $parts = preg_split('/(<!--.*?-->|<(?:[^>"\']|"[^"]*"|\'[^\']*\')*>)/s', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    $isSpace = fn(string $u) => $u === '&nbsp;' || preg_match('/^\s$/u', $u) === 1;
    $units = [];
    foreach ($parts as $k => $p) {
        if ($k % 2 === 0) {
            preg_match_all($unit, $p, $mm);
            $units[$k] = $mm[0];
        }
    }
    // The next character a reader would see after unit $j of text part $k.
    $nextUnit = function (int $k, int $j) use (&$parts, &$units, $inline): string {
        if (isset($units[$k][$j + 1])) {
            return $units[$k][$j + 1];
        }
        for ($kk = $k + 1; $kk < count($parts); $kk++) {
            if ($kk % 2 === 1) {
                if (str_starts_with($parts[$kk], '<!--')) {
                    continue;
                }
                preg_match('/^<\/?\s*([A-Za-z][A-Za-z0-9-]*)/', $parts[$kk], $m);
                if (in_array(strtolower($m[1] ?? ''), $inline, true)) {
                    continue;
                }
                return ' ';
            }
            if ($units[$kk]) {
                return $units[$kk][0];
            }
        }
        return ' ';
    };

    $depth = 0;
    $prev  = ' ';
    $open  = 0;
    $out   = '';
    foreach ($parts as $k => $p) {
        if ($k % 2 === 1) {
            if (!str_starts_with($p, '<!--')) {
                preg_match('/^<(\/?)\s*([A-Za-z][A-Za-z0-9-]*)/', $p, $m);
                $name = strtolower($m[2] ?? '');
                if (in_array($name, $raw, true)) {
                    $depth = max(0, $depth + (($m[1] ?? '') === '/' ? -1 : 1));
                }
                if (!in_array($name, $inline, true)) {
                    $prev = ' ';
                    $open = 0;
                }
            }
            $out .= $p;
            continue;
        }
        if ($depth > 0) {
            if ($units[$k]) {
                $prev = $isSpace(end($units[$k])) ? ' ' : 'x';
            }
            $out .= $p;
            continue;
        }
        foreach ($units[$k] as $j => $u) {
            $opening = $prev === ' ' || in_array($prev, $openers, true) || preg_match('/^\s$/u', $prev) === 1;
            if (in_array($u, $dq, true)) {
                // A lone quote between spaces closes if one is still open.
                if ($opening && $isSpace($nextUnit($k, $j)) && $open > 0) {
                    $opening = false;
                }
                $open += $opening ? 1 : -1;
                $u = $opening ? '“' : '”';
            } elseif (in_array($u, $sq, true)) {
                $next = $nextUnit($k, $j);
                if ($opening && mb_strlen($next) === 1 && preg_match('/^[\p{L}\p{N}]$/u', $next)) {
                    $rest = implode('', array_slice($units[$k], $j + 1, 12));
                    preg_match('/^[A-Za-z]+/', $rest, $w);
                    $word = strtolower($w[0] ?? '');
                    $afterS = $rest[1] ?? ' ';
                    $u = (ctype_digit($next) || in_array($word, $elide, true) || ($word === 's' && !ctype_alnum($afterS))) ? '’' : '‘';
                } elseif ($opening && !$isSpace($next)) {
                    $u = '‘';
                } else {
                    $u = '’';
                }
            }
            $prev = $isSpace($u) ? ' ' : (mb_strlen($u) === 1 ? $u : 'x');
            $out .= $u;
        }
    }
    return $out;
}
