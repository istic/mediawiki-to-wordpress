# Moving the larp wikis to Ludoistic: design

Status: approved 2026-12-25, with your additions on domains and login folded in. "My call" marks a choice you haven't discussed and can overrule.

## Why

Ludoistic.com becomes the one place larp sites are hosted. Existing MediaWiki sites become WordPress subsites, so there are fewer installs to maintain. Game teams then edit ordinary WordPress pages. (The reason is my reading, not something you've stated.)

## Goals

- One reusable command that turns a MediaWiki site into a Ludoistic subsite.
- Old links, bookmarks and wiki redirects still work after the move.
- Safe to re-run until the result is right.

**Not included:** login (a separate project, below), wiki-style editing, edit history, wiki accounts, talk pages, a custom look for each game, DNS and certificate changes.

**It has failed if** it silently loses content, overwrites someone's WordPress edits, or breaks old links without telling us.

## What exists now

| | Death unto Darkness (DuD) | Forsaken |
|---|---|---|
| Address | www.deathuntodarkness.org | forsaken-wiki.carcosadreams.com |
| MediaWiki | 1.45.0 | 1.39.2 |
| Pages / redirects | 230 / 297 | 15 / 0 |
| Files | 105 (about 9 MB) | 0 |
| Last edited | December 2026 | April 2023 |

- Ludoistic runs WordPress 7.2 with the Understrap theme, and uses subdomains for subsites. Public registration is off.
- Both wikis have an open API at `/w/api.php` and keep their menu in `MediaWiki:Tweeki-navbar-left`.
- The two versions write headings differently in rendered HTML, so the importer must handle both.
- 120 DuD redirects point to a section within a page. Some lead to other redirects or to pages that don't exist.
- DuD has 158 links to pages that were never written.
- Eight pairs of DuD titles or redirects differ only by capitals. No two real pages would get the same WordPress address.
- `deathuntodarkness.org` without `www` has no DNS address record, so it doesn't load today.

## Approaches

1. **Command on the server (chosen).** A network plugin with a WP-CLI command. Direct access to pages, media and menus, and the same plugin serves old addresses. Needs shell access.
2. **Remote script over WordPress's API.** Runs anywhere, but is more fragile with files, needs a password per subsite, and still needs a plugin for old addresses.

Ruled out: WordPress's import file (poor at re-runs) and reading the wiki databases (we would have to convert wiki markup ourselves).

## How you'd use it

```
wp site create --slug=dud --title="Death unto Darkness"
wp ludoistic import-wiki https://www.deathuntodarkness.org --url=dud.ludoistic.com --dry-run
wp ludoistic import-wiki https://www.deathuntodarkness.org --url=dud.ludoistic.com
```

| Option | Effect |
|---|---|
| `--dry-run` | Produces the report, changes nothing |
| `--page="Title"` | Imports only that page |
| `--overwrite` | With `--page`, replaces that page even if it was edited in WordPress |
| `--author=<user>` | WordPress user who owns the imported pages |

It refuses to run against the main Ludoistic site.

## What it does

**Pages.** Every main-namespace page becomes a published WordPress page with the same title. MediaWiki renders the page; the importer converts it to standard editor blocks (headings, paragraphs, lists, tables, images). Anything without a clean equivalent is kept as a Custom HTML block and reported, never dropped. The wiki's Main Page becomes the subsite's front page.

**Drafts and WIP (my call).** Pages marked WIP or named "Draft" are public now, so they are imported as published, with the WIP notice kept. The report lists them.

**Files.** All images and PDFs go into the subsite's media library, including unreferenced ones, which are listed. Full-size originals are imported and displayed at the size the wiki used.

**Links.** Internal links point at the new pages, following redirects. Section links keep working because headings keep their wiki anchors. Links to pages that don't exist become plain text and are reported.

**Menu.** The wiki sidebar becomes a WordPress menu with the same groups. It is created once; later runs leave it alone (my call), so hand edits survive.

**Old addresses.** The plugin permanently redirects these on each subsite:

- `/Combat_and_Injury` to `/combat-and-injury/`
- wiki redirects, straight to the final page and section
- `/w/index.php?title=...`
- `/File:...` pages and direct `/w/images/...` links, to the media file

An exact match wins over one that differs only by capitals. Redirects with no destination are reported. Direct image links work only if the web server passes missing files to WordPress; I'll test this and document it.

**Re-runs.** Each page remembers its wiki page ID and a copy of what was last imported, with the subsite's address at the time. Comparing output rather than wiki revision numbers means a fix to the importer also reaches pages that haven't changed on the wiki. Knowing the earlier address means switching domains doesn't look like an edit, even for pages that already mention the new domain.

| Since last run | Result |
|---|---|
| Nothing changed | Skipped |
| Changed on the wiki only | Updated |
| Changed in WordPress only | Left alone |
| Changed in both | Left alone and reported |
| Deleted from the wiki | Left alone and reported |

**Failures.** Failed requests are retried with a pause. If a page or file still fails, the run continues, reports it, and exits with an error so it can't be mistaken for success. Re-running picks up what is missing. If the API is unavailable, it stops before changing anything.

**Report.** A summary on screen and a full file listing pages created, updated or skipped, failures, missing files, dead links and redirects, and pages needing a human look.

## Moving a game

1. Create a subsite, hidden from search engines, and do a dry run.
2. Import, review with the game team, fix, and re-run.
3. Freeze wiki editing and do a final import.
4. Point the game's domain at Ludoistic, add its certificate, set it as the subsite's address, and update stored links with `wp search-replace`. If the new domain differs from the wiki's, the web server redirects the old host to the new one, keeping the path.
5. Allow search engines. Keep the old wiki read-only at a private address until you're happy.

Order: **Forsaken first** as a quick end-to-end check, then **DuD** as the real test, then survey the remaining wikis.

## Domains (your decision)

- Every subsite is created as `gamename.ludoistic.com`.
- Its public address is the game's proper domain, or `something.larp.me` if it has none.
- `*.larp.me` already reaches Ludoistic's WordPress over HTTPS.

## Login (your decision, separate project)

WordPress login will be OAuth through Alchemistic, which already provides OpenID Connect. The importer doesn't depend on it, so it gets its own design. To settle there: how people get edit rights on a particular game, and how login works across many domains. Alchemistic only accepts pre-registered return addresses, so I expect one central return address on `ludoistic.com`.

## Look (my call)

Subsites start with plain Understrap and the game's name. DuD's banner and background styling won't carry over. Per-game design is a separate piece of work.

## Build and testing

- A new repo of its own, containing one plugin, tested on a throwaway local WordPress network.
- Automated tests use saved samples from both wikis: both heading styles, merged table cells, images, PDFs, section links, capital-letter clashes, and every row of the re-run table.
- A full import of both wikis locally, checking every old address and redirect, before anything is installed on Ludoistic.
- You install and run it on Ludoistic. I have no access to that server.

## Left to the builder

Class structure, storage of the address map, HTML parsing library, request pacing, report file format.
