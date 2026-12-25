# MediaWiki to WordPress

A WordPress network plugin that imports a MediaWiki site into a subsite, and keeps the wiki's old addresses working afterwards.

It reads the wiki through its public API, so it needs no database access or export. Pages become ordinary, editable WordPress pages. Edit history, wiki accounts and talk pages are not imported.

## Requirements

- WordPress 6.6 or later, as a multisite network, with pretty permalinks
- PHP 8.1 or later, with the `dom` and `gd` extensions. `mbstring` is recommended: without it, old addresses with accented capitals only work when typed exactly
- [WP-CLI](https://wp-cli.org/)
- A wiki with an open API at `/w/api.php` or `/api.php`, and pages at the top level (`/Page_Name`). Tested with MediaWiki 1.39 and 1.45.

## Install

Copy this repository to `wp-content/plugins/mediawiki-to-wordpress`, then:

```bash
wp plugin activate mediawiki-to-wordpress --network
```

While it's active, new subsites start without WordPress's "Hello world!" post and "Sample Page". Existing subsites aren't touched.

There is nothing to build, and Composer is only needed for development. Leave the plugin active after importing: it does the redirecting.

Run WP-CLI as the user that owns `wp-content/uploads`, usually `www-data`. Files imported as root can't be managed from WordPress.

## Import a wiki

```bash
wp site create --slug=game --title="My Game"
```

```bash
wp ludoistic import-wiki https://wiki.example.com --url=game.example.com --dry-run
```

```bash
wp ludoistic import-wiki https://wiki.example.com --url=game.example.com
```

| Option | Effect |
|---|---|
| `--dry-run` | Reports what would happen and changes nothing |
| `--page="Title"` | Imports only that page |
| `--overwrite` | With `--page`, replaces the page even if it was edited in WordPress |
| `--author=<user>` | Owner of new pages. Defaults to the subsite's first administrator |

It's safe to run again. Pages edited in WordPress are never overwritten unless you use `--overwrite`, and anything that failed is retried. The menu is only created once, as "Wiki menu", so your changes to it are kept.

## Navigation

A full import also sets up the site's navigation:

- **Header.** With a block theme, the wiki's menu is shown in the header, unless you've already made one. With a classic theme it's assigned to the theme's primary menu.
- **Filing.** Pages that aren't in the menu are filed under the page that lists them, so `Sector Report VII` ends up at `/the-story-so-far/sector-report-vii/`. Old addresses still work.
- **On each page.** A trail above the title, and links to the previous page, the next page and the parent below the text.

Some pages are listed in several places, so their parent is a guess. The report lists those, and pages nothing leads to. To move a page, change its **Parent** in WordPress; to reorder pages, change their **Order**. Each page is only filed once, so later imports won't undo your changes.

## The report

Each run writes `wiki-import-<date>.csv` to the current folder.

| Kind | Meaning |
|---|---|
| `created`, `updated`, `unchanged` | What happened to the page |
| `kept` | Edited in WordPress, so left alone |
| `conflict` | Edited in WordPress and on the wiki. Left alone; compare them yourself |
| `failed page`, `failed file`, `failed menu` | The detail column says why. Run the command again to retry, unless WordPress refused the file type |
| `updated file` | The wiki's file had changed, so it was replaced |
| `file conflict` | Replaced in WordPress and on the wiki. Left alone |
| `dead link` | Links to pages that don't exist, now plain text |
| `dead redirect` | Wiki redirects that lead nowhere, not carried over |
| `missing file` | Files the page uses that the wiki doesn't have |
| `removed element` | WordPress does not allow this kind of element, such as an embedded frame, so it was left out |
| `filed by guess` | Could belong under more than one page. The detail column has the one chosen, then the others |
| `not filed` | Nothing in the menu leads to it, so it's only reachable by search or a direct link |
| `failed filing` | The page couldn't be filed, or some pages couldn't be read and so none were. Run the command again |
| `header menu` | The wiki's menu is now in the header |
| `custom HTML` | Has parts with no block equivalent, kept as Custom HTML |
| `draft or WIP` | Looks unfinished. Published, as it was on the wiki |
| `unused file` | Imported, but no page shows it |
| `gone from wiki` | Imported earlier, since deleted from the wiki |
| `menu entry skipped` | Sidebar entry with no matching page |

## Move to the game's own domain

1. Ask people to stop editing the wiki, and run the import a last time.
2. Point the domain at the WordPress server and add its certificate.
3. Change the subsite's address, then update the links stored in its content:

   ```bash
   wp site list --fields=blog_id,url
   ```

   ```bash
   wp db query "UPDATE wp_blogs SET domain = 'www.game.example' WHERE blog_id = 5"
   ```

   ```bash
   wp search-replace '//game.example.com' '//www.game.example' 'wp_5_*' --network --skip-columns=guid
   ```

   ```bash
   wp cache flush
   ```

4. Check that every old address works:

   ```bash
   php bin/check-addresses.php https://old-wiki.example.com https://www.game.example
   ```

If the wiki used a different domain, redirect it to the new one in your web server, keeping the path. For nginx: `return 301 https://www.game.example$request_uri;`

To check addresses after the switch, the wiki must still be reachable somewhere, such as a private address.

Old `/w/index.php` and `/w/images/` addresses only redirect if the web server passes requests for files that don't exist to WordPress. The standard WordPress Apache rules do.

## Development

```bash
composer install
```

```bash
composer test
```

Tests need a MariaDB or MySQL database, which is **wiped on every run**. The defaults, and the environment variables that override them, are in `tests/wp-tests-config.php`.

Run `pre-commit install` to check formatting and secrets on each commit.
