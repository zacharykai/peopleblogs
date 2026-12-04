# People And Blogs

The source for [peopleandblogs.com](https://peopleandblogs.com), a weekly series where interesting people talk about themselves and their blogs.

Manuel Moreale started the series in 2023. Zachary Kai maintains it now.

## How The Site Works

The site is plain HTML and CSS. It uses no JavaScript. A few PHP scripts build and publish it from the command line.

- Pages live in the repo root: `index.html`, `about.html`, `faqs.html`, `participate.html`, `supporters.html`, `topics.html`, `sitemap.html` and `404.html`.
- Interviews live in `interviews/`, one HTML file each.
- `sitemap.xml` is the source of truth. Every page and interview has an entry, and the build reads it to make the derived files. An interview's entry also lists its topics as `<pb:topic>` elements.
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
| `sitebuild.php` | Rebuilds everything derived from `sitemap.xml`: the interviews index, the latest-interviews list on the home page, `topics.html`, the sitemap page, the Previous and Next links and Topics line on every interview, `assets/blogroll.opml`, and the RSS, Atom and JSON feeds. |
| `publish.php` | Turns a Markdown draft into an interview page, records it in `sitemap.xml`, runs the build, commits and ships. |
| `ship.php` | Pushes `main` to every remote, then uploads every file changed since the last deploy. |
| `deploy.php` | Uploads named files, or a manifest of files, over SFTP. |
| `release.php` | Publishes scheduled interviews whose date has come. Runs from cron on the server. |
| `server-install.php` | Uploads the release tooling to the server and prints the crontab line. |
| `preview-router.php` | Router for the local preview server. |

Each script documents its options at the top of the file. `publish.php`, `ship.php` and `deploy.php` all accept `--dry-run`, which shows what would happen and changes nothing.

## Publishing An Interview

1. Write the interview as a Markdown draft with the frontmatter `publish.php` expects (see the top of the script). Add `Note Topics:` as a list of topic names. Each must already be used in `sitemap.xml`; a typo prints the valid names. A new interview without topics publishes with a warning and stays off `/topics`. The draft's intro before the first question only needs "This conversation is with NAME."; the "Do go visit ... and say hello!" sentence is generated from `Note Site` and links to it, and one already written in a draft is replaced.
2. Run a dry run: `php assets/files/scripts/publish.php --dry-run path/to/draft.md`
3. Run it for real, check the local preview, and confirm the prompt.

The script commits, pushes and deploys for you.

## Scheduling

Set `Note Published` in the draft to a date after today and run `publish.php` as usual. Nothing is published. The script renders the interview, writes it as a bundle in `scheduled/<date>-<slug>/` (gitignored) and uploads that to `DEPLOY_QUEUE_BASE`, a folder on the server outside the docroot. The draft gets `Note Status: Scheduled`. Add `--queue` to schedule a post for today and let the server release it. Run it again to replace the bundle; if the date changed, the old bundle goes.

On the date, `release.php` moves the interview and its images into the site, adds its entry to `sitemap.xml`, deletes the bundle and runs the build once. It does nothing when nothing is due. Only one interview goes out per day (so each RSS email carries one): it releases the oldest due bundle, leaves the rest queued, and restamps a delayed one to the day it actually goes live. `publish.php` and `ship.php` run the same release locally first and commit it ("post: the interview with ..."), so the next ship never puts older pages over a release.

To cancel, delete `scheduled/<date>-<slug>/` and the remote copy with `php assets/files/scripts/deploy.php --queue --queue-replace=<slug>`.

One-time server setup: `php assets/files/scripts/server-install.php` uploads `release.php` and its helpers (no git or composer needed there) and prints the crontab line to add by hand. Use `--dry-run` to see it first:

```
7 * * * * php <bin>/release.php --root=<docroot> --queue=<queue> >> <log> 2>&1
```

Every script that checks the date takes `--now=YYYY-MM-DD` to pretend it is another day.

## License And Copyright

The code, the stylesheet, the templates and the text written by the maintainer are in the public domain. See [LICENSE](LICENSE).

The interviews are not covered. Each interview is copyright of its interviewee, all rights reserved by them. Please ask them before republishing or quoting at length.

## Contact

[hello@peopleandblogs.com](mailto:hello@peopleandblogs.com)
