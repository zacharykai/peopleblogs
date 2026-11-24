# People And Blogs

The source for [peopleandblogs.com](https://peopleandblogs.com), a weekly series where interesting people talk about themselves and their blogs.

Manuel Moreale started the series in 2023. Zachary Kai maintains it now.

## How The Site Works

The site is plain HTML and CSS. It uses no JavaScript. A few PHP scripts build and publish it from the command line.

- Pages live in the repo root: `index.html`, `about.html`, `faqs.html`, `participate.html`, `supporters.html`, `sitemap.html` and `404.html`.
- Interviews live in `interviews/`, one HTML file each.
- `sitemap.xml` is the source of truth. Every page and interview has an entry, and the build reads it to make the derived files.
- Styles live in `assets/style.css`. The feed is `assets/rss.xml`.
- The scripts live in `assets/files/scripts/`.

## Requirements

- PHP 8 or newer, on the command line
- [Composer](https://getcomposer.org), for the deploy script's SFTP library
- Git

## Setup

```bash
composer install -d assets/files/scripts
cp .env.example .env
```

Fill in `.env` with your SFTP details. It is gitignored. Never commit it.

## Preview Locally

```bash
php -S localhost:8090 assets/files/scripts/preview-router.php
```

The router serves clean URLs such as `/interviews/rusty`, the way the live server does.

## Scripts

All scripts run from the repo root with `php assets/files/scripts/<name>.php`.

| Script | What it does |
| --- | --- |
| `sitebuild.php` | Rebuilds the interviews index, the latest-interviews list on the home page, the sitemap page and the RSS feed from `sitemap.xml`. |
| `publish.php` | Turns a Markdown draft into an interview page, records it in `sitemap.xml`, runs the build, commits and ships. |
| `ship.php` | Pushes `main` to every remote, then uploads every file changed since the last deploy. |
| `deploy.php` | Uploads named files, or a manifest of files, over SFTP. |
| `preview-router.php` | Router for the local preview server. |

Each script documents its options at the top of the file. `publish.php`, `ship.php` and `deploy.php` all accept `--dry-run`, which shows what would happen and changes nothing.

## Publishing An Interview

1. Write the interview as a Markdown draft with the frontmatter `publish.php` expects (see the top of the script).
2. Run a dry run: `php assets/files/scripts/publish.php --dry-run path/to/draft.md`
3. Run it for real, check the local preview, and confirm the prompt.

The script commits, pushes and deploys for you.

## Licence And Copyright

The code, the stylesheet, the templates and the text written by the maintainer are in the public domain. See [LICENSE](LICENSE).

The interviews are not covered. Each interview is copyright of its interviewee, all rights reserved by them. Please ask them before republishing or quoting at length.

## Contact

[hello@peopleandblogs.com](mailto:hello@peopleandblogs.com)
