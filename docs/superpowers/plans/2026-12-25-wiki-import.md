# Wiki Import Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A WordPress network plugin whose WP-CLI command turns a MediaWiki site into a Ludoistic subsite and keeps the old addresses working.

**Architecture:** A client reads the wiki's public API. A pure converter turns rendered HTML into blocks. Importers write pages, media and the menu, and save an old-address map that a front-end redirector uses. Page shells are created before media, because attachments and pages share one slug space and pages must win.

**Tech Stack:** PHP, WordPress multisite, WP-CLI, DOMDocument, PHPUnit with `wp-phpunit/wp-phpunit`, MariaDB.

**Spec:** `docs/superpowers/specs/2026-12-25-wiki-import-design.md`

## Global Constraints

- Repo `istic/mediawiki-to-wordpress`; one plugin named `mediawiki-to-wordpress`; no runtime Composer dependencies.
- `Requires PHP: 8.1`, `Requires at least: 6.6`, `Network: true`. Confirm Ludoistic's PHP version before installing.
- Namespace `Ludoistic\WikiImport`; classes in `src/`, tests in `tests/`.
- Supports MediaWiki 1.39 and 1.45 output.
- User-Agent is `mediawiki-to-wordpress/1.0`, with no personal details.
- Never overwrite a WordPress edit without `--overwrite`. Never drop content without a report entry.
- Tests never use the network; they use fixtures in `tests/fixtures/`.
- Every task runs test-first: write the listed tests, run `composer test -- --filter <TestClass>` and see them fail, implement, see them pass, commit.

## Review Focus

1. Titles with `’`, `'`, `&`, `(`, or `/` (`Mawson’s Wake`, `Downtime E7/E8`), raw or percent-encoded: old address still redirects. (Task 8)
2. An image named like a page (`Vallum.png`, `Vallum`): the page keeps `/vallum/`. (Task 7)
3. Backslashes and non-ASCII text survive saving. (Task 5)
4. A run killed halfway: the next run finishes it, with no duplicates or empty published pages. (Task 7)
5. The subsite's domain changes, then the import re-runs: no page is mistaken for hand-edited. (Task 5)

## Files

| File | Responsibility |
|---|---|
| `mediawiki-to-wordpress.php` | Header, autoloader, hooks |
| `src/WikiClient.php`, `src/WikiException.php` | API requests, paging, retries |
| `src/RedirectResolver.php` | Follows wiki redirects |
| `src/PageConverter.php`, `src/ConvertedPage.php` | HTML to blocks |
| `src/PageImporter.php` | Shells, saving, fingerprints |
| `src/MediaImporter.php` | Files to attachments |
| `src/MenuImporter.php` | Sidebar to menu |
| `src/AddressMap.php`, `src/OldAddressRedirector.php` | Old addresses |
| `src/ImportRunner.php`, `src/Report.php`, `src/ImportCommand.php` | Orchestration, report, CLI |

---

### Task 1: Scaffold and wiki client

**Files:** plugin file, `composer.json`, `phpunit.xml`, `tests/bootstrap.php`, `.github/workflows/tests.yml`, `src/WikiClient.php`, `src/WikiException.php`, `tests/WikiClientTest.php`

**Produces:**
- `new WikiClient(string $wikiUrl, ?callable $sleep = null)`
- `siteInfo(): array`
- `pages(): array` of `['id' => int, 'title' => string]`, main namespace, no redirects
- `redirects(): array` of `from => ['to' => string, 'fragment' => string]`, one hop each
- `files(): array` of `['name' => string, 'url' => string, 'mime' => string]`
- `render(string $title): string` (HTML)
- `source(string $title): ?string` (wikitext, null if missing)

- [ ] Scaffold; test suite runs as multisite (`WP_TESTS_MULTISITE=1`) locally and in CI. WordPress core comes from a dev Composer package.
- [ ] Tests, faking HTTP with `pre_http_request`:
  - `test_follows_continuation`: two responses, all pages returned
  - `test_response_without_query_is_empty`: returns `[]`
  - `test_api_error_throws`: `WikiException` carrying the API's message
  - `test_retries_then_succeeds`: 503, 503, 200 succeeds, sleeping 1 then 2 seconds
  - `test_gives_up_after_three_attempts`: throws
  - `test_finds_api_path`: tries `/w/api.php`, then `/api.php`; throws if neither returns JSON
- [ ] Implement and commit.

### Task 2: Redirect resolver

**Files:** `src/RedirectResolver.php`, `tests/RedirectResolverTest.php`

**Produces:** `new RedirectResolver(array $redirects, array $pageTitles)`; `resolve(string $title): ?array` returning `['title' => string, 'fragment' => string]`, or null.

- [ ] Tests:
  - a real page resolves to itself with fragment `''`
  - `A -> B -> C` resolves to `C`
  - the last non-empty fragment in a chain wins; spaces become underscores
  - a loop and a missing target each give null
  - exact title beats a case-insensitive match (`House di Firro` / `House Di Firro`); with no exact match, case-insensitive is used
  - underscores equal spaces
- [ ] Implement and commit.

### Task 3: Converter: text, headings, lists, tables

**Files:** `src/PageConverter.php`, `src/ConvertedPage.php`, `tests/PageConverterTest.php`, `tests/fixtures/*.html`

**Produces:**
- `new PageConverter(callable $pageUrl, callable $media)`
  - `$pageUrl(string $title, string $fragment): ?string`
  - `$media(string $fileName): ?array` returning `['id' => int, 'url' => string]`
- `convert(string $html): ConvertedPage`
- `ConvertedPage` readonly: `string $content`, `array $deadLinks`, `array $missingFiles`, `int $customHtmlBlocks`

- [ ] Save fixtures from both wikis: a DuD table page, a DuD image page, a DuD PDF page, the DuD Main Page, and a Forsaken page with headings.
- [ ] Tests (assert with `parse_blocks()`):
  - 1.45 `div.mw-heading > h3#Foo` and 1.39 `h3 > span.mw-headline#Foo` both give a level-3 `core/heading` with id `Foo`
  - edit links, table of contents and parser comments are removed
  - paragraphs keep bold, italic and `<br>`; empty paragraphs are removed
  - nested lists give nested `core/list` / `core/list-item`
  - a table keeps its header row, `colspan` and `rowspan`
  - `hr` gives `core/separator`
  - an unknown element (`div.jumbotron`) gives `core/html` with its content intact and counts 1
  - for every fixture, visible text before and after conversion is identical, ignoring whitespace
- [ ] Implement and commit.

### Task 4: Converter: links and media

**Files:** Modify `src/PageConverter.php`, `tests/PageConverterTest.php`

- [ ] Tests:
  - `/Combat_and_Injury#Bleeding` becomes `$pageUrl('Combat and Injury', 'Bleeding')`
  - an absolute link to the wiki's own host is treated the same; external links are unchanged
  - `#Bleeding` on the same page is unchanged
  - `a.new`, and any link where `$pageUrl` returns null, becomes plain text and is listed in `deadLinks`
  - `[[File:]]` images give `core/image` with id, URL, displayed width, alt and caption, for both `figure[typeof^="mw:File"]` and legacy `div.thumb`
  - PDF and `/File:` links point at the attachment URL
  - `.mw-broken-media` is listed in `missingFiles` and its label is kept as text
- [ ] Implement and commit. `PageConverter` gains a third constructor argument, `string $wikiHost`.

### Task 5: Page importer

**Files:** `src/PageImporter.php`, `tests/PageImporterTest.php`

**Produces:**
- `new PageImporter(int $authorId)`
- `ensureShell(int $wikiId, string $title): int`: finds by meta, or creates an empty draft with its slug set
- `save(int $postId, string $title, string $content, bool $overwrite = false): string`, returning `created`, `updated`, `unchanged`, `kept` or `conflict`

Post meta: `_wiki_page_id`, `_wiki_source_hash` (converter output), `_wiki_saved_hash` (title and content re-read after saving). Before hashing, replace `home_url()` with `{home}`.

- [ ] Tests:
  - first save publishes and returns `created`; second identical save returns `unchanged` and creates no revision
  - new wiki content returns `updated`
  - edited in WordPress, wiki unchanged: `kept`; wiki changed too: `conflict`; content untouched in both
  - `$overwrite` replaces an edited page
  - backslashes, `’` and inline styles survive saving (slash the input; lift the kses filters only for the import, and restore them)
  - after a domain change and matching search-replace, an untouched page returns `unchanged`
  - `ensureShell` twice returns the same ID; a trashed page is not recreated
- [ ] Implement and commit.

### Task 6: Media and menu importers

**Files:** `src/MediaImporter.php`, `src/MenuImporter.php`, tests for each

**Produces:**
- `MediaImporter::import(array $file): int|WP_Error`, reusing by `_wiki_file_name` meta
- `MediaImporter::find(string $fileName): ?array` (`id`, `url`; underscores equal spaces)
- `MenuImporter::import(string $wikitext, callable $pageId): array` of unresolved entries. `$pageId(string $title): ?int`

- [ ] Media tests: importing twice gives one attachment; a type or size WordPress refuses returns its message; a failed download returns `WP_Error` and leaves no attachment.
- [ ] Menu tests, using both wikis' real sidebar text: `The Game,` followed by `* Events` gives a parent with a child; a plain line that names a page (`Contact`) becomes a top-level link; unresolved entries are returned and left out; an existing menu named `Wiki menu` is untouched; the menu is assigned to the theme's `primary` location if there is one.
- [ ] Implement and commit.

### Task 7: Runner, report and command

**Files:** `src/ImportRunner.php`, `src/Report.php`, `src/ImportCommand.php`, `src/AddressMap.php`, tests for runner and map

**Produces:**
- `ImportRunner::run(array $options): Report`; options `dry_run`, `page`, `overwrite`
- `Report::add(string $kind, string $subject, string $detail = '')`, `hasFailures(): bool`, `counts(): array`, `writeCsv(string $path)`
- `AddressMap::save(array $entries)` and `lookup(string $key): ?array`, giving `['id' => int, 'fragment' => string]`. Stored as a non-autoloaded option. Keys are titles with underscores, or `File:Name`. Exact match first, then case-insensitive.

Order: read everything from the wiki, page shells, media, convert and save, front page, menu, address map.

- [ ] Tests, with a fake client:
  - full run: pages published, `Main Page` is the static front page, map contains pages, redirects and files
  - image `Vallum.png` and page `Vallum`: the page's slug is `vallum`
  - client fails before the first write: nothing is created
  - one page fails: the others import, `hasFailures()` is true; the next run completes it with no duplicates and no empty published page
  - `dry_run`: no change to posts, options or files, and the report still lists dead links and redirects
  - `page` imports only that page and leaves the map's other entries intact
  - pages deleted from the wiki, unreferenced files, dead redirects, WIP and Draft pages are all reported
- [ ] `ImportCommand` registers `wp ludoistic import-wiki <url> [--dry-run] [--page=<title>] [--overwrite] [--author=<user>]`. It refuses the main site, and refuses `--overwrite` without `--page`. `--author` defaults to the subsite's first administrator. It prints counts, writes `wiki-import-<date-time>.csv` to the current directory, and exits 1 on failures.
- [ ] Implement and commit.

### Task 8: Old addresses

**Files:** `src/OldAddressRedirector.php`, `tests/OldAddressRedirectorTest.php`

**Produces:** `target(string $requestUri): ?string`, and a `template_redirect` hook at priority 0 that sends a 301.

- [ ] Tests:
  - `/Combat_and_Injury`, `/combat_and_injury` and `/w/index.php?title=Combat_and_Injury` give `/combat-and-injury/`
  - `/Main_Page` gives the home page
  - a wiki redirect with a section gives page plus `#Section`
  - `/Mawson%E2%80%99s_Wake`, `/Downtime_E7/E8`, `/Your_Character%27s_Background` and an address with `%26` all resolve
  - `/File:X.pdf`, `/w/images/a/ab/X.jpg` and `/w/images/thumb/a/ab/X.jpg/300px-X.jpg` give the attachment URL
  - a request already at a published page's own address gives null, so there are no loops and new WordPress pages win
  - an unknown address, `/wp-admin/` and `/wp-json/` give null
- [ ] Implement and commit.

### Task 9: Trial of both wikis and README

**Files:** `README.md`, `bin/check-addresses.php`

- [ ] Build a throwaway local WordPress network with Understrap. Import Forsaken, then DuD.
- [ ] Write `bin/check-addresses.php <wiki-url> <subsite-url>`: requests every page, redirect and file address on the subsite and lists any that don't end in a 200. Expected: only redirects the report already lists as dead.
- [ ] Re-run both imports. Expected: every page `unchanged`.
- [ ] Change the DuD subsite's domain, run `wp search-replace`, and re-run. Expected: every page `unchanged`.
- [ ] Compare the ten most complex DuD pages with the originals by screenshot; fix what's wrong, test-first.
- [ ] README: install, commands, reading the report, the domain move, redirecting an old host, and the web server rule that sends `/w/index.php` and `/w/images/` to WordPress.
- [ ] Commit, and share the reports and screenshots for review before anything goes on Ludoistic.
