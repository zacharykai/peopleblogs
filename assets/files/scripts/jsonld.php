<?php
/**
 * jsonld.php
 * Builds the JSON-LD blocks for the head of a page. JSON-LD is data in a
 * script tag, not code: the site still runs no JavaScript.
 */

declare(strict_types=1);

const JSONLD_SITE_URL = 'https://peopleandblogs.com/';
const JSONLD_SHARE_IMAGE = 'https://peopleandblogs.com/assets/imgs/png/share.png';

/** One <script type="application/ld+json"> block, indented to sit inside the head. The first line carries no indent. */
function jsonld_script(array $data): string {
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_THROW_ON_ERROR);
    $json = implode("\n", array_map(fn($line) => '        ' . $line, explode("\n", $json)));
    return "<script type=\"application/ld+json\">\n$json\n        </script>";
}

/** The WebSite object for the home page. */
function jsonld_website(): string {
    return jsonld_script([
        '@context' => 'https://schema.org',
        '@type' => 'WebSite',
        'name' => 'People And Blogs',
        'url' => JSONLD_SITE_URL,
        'description' => 'A weekly series where interesting people talk about themselves and their blogs.',
        'inLanguage' => 'en-US',
    ]);
}

/**
 * A BlogPosting for one Interview. $name is the interviewee as shown on the
 * page, $site their blog's address as it appears on the Interview's card
 * (no scheme), $author and $authorUrl the byline.
 */
function jsonld_interview(string $name, string $description, string $url, string $published, string $updated, string $author, string $authorUrl, string $site): string {
    return jsonld_script([
        '@context' => 'https://schema.org',
        '@type' => 'BlogPosting',
        'headline' => $name,
        'description' => $description,
        'url' => $url,
        'mainEntityOfPage' => $url,
        'inLanguage' => 'en-US',
        'datePublished' => $published,
        'dateModified' => $updated,
        'image' => JSONLD_SHARE_IMAGE,
        'author' => ['@type' => 'Person', 'name' => $author, 'url' => $authorUrl],
        'publisher' => ['@type' => 'Organization', 'name' => 'People And Blogs', 'url' => JSONLD_SITE_URL],
        'isPartOf' => ['@type' => 'WebSite', 'name' => 'People And Blogs', 'url' => JSONLD_SITE_URL],
        'about' => ['@type' => 'Person', 'name' => $name, 'url' => 'https://' . $site],
    ]);
}
