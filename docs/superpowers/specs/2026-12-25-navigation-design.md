# Navigation for imported wikis

## Why

A wiki's menu covers only part of the site: 45 of Death unto Darkness's 230 pages. The rest are reached through hub pages that list them. After importing, WordPress knew nothing of that, and the header listed every page. Players need to find their way around from the first import, without anyone building menus by hand.

## What it does

1. **Header.** With a block theme, the wiki's menu becomes the site's navigation, unless someone has already made one.
2. **Filing.** Each page not in the menu becomes a child of the hub that links to it. Hubs are found by the shortest path from the menu. A link that starts a list entry, table cell or line counts as listing the page; one in the middle of a sentence counts for much less. Ties go to the hub that lists more pages.
3. **On the page.** A trail above the title (`Setting › The Story So Far › Sector Report VII`), and links to the previous page, the next page and the hub below the text. The order is the hub's own.
4. **Report.** Guesses, where hubs tied or only a passing link was found, and pages nothing leads to.

A page is filed once. Later imports never move it, so addresses stay put and moves made in WordPress are respected. Old wiki addresses, and the flat addresses of earlier imports, redirect to the new ones.

If any page can't be read, nothing is filed on that run, because the missing links could send pages to the wrong hub.

## Approaches

- **File pages under hubs (chosen).** Uses WordPress's own page hierarchy, so it can be corrected with the Parent setting. Some guesses will be wrong.
- **Every page in the menu.** No guessing, but 230 entries is too long to use.
- **Search only.** Helps only people who know what they're looking for.

## Not included

Styling per game, footer links, and search improvements.
