<?php

namespace Ludoistic\WikiImport;

/**
 * Imports a wiki into the current subsite.
 *
 * Everything is read from the wiki's listings before anything is written, and
 * empty pages are created before files, so that a page keeps its address when
 * a file has the same name.
 */
class ImportRunner
{
    /** Set once the front page has been chosen, so that a later choice is respected. */
    private const FRONT_PAGE_SET = 'wiki_front_page_set';

    private const SIDEBAR = 'MediaWiki:Tweeki-navbar-left';

    private PageImporter $pageImporter;

    private MediaImporter $mediaImporter;

    private AddressMap $addressMap;

    private Report $report;

    private bool $dryRun = false;

    private string $mainPage = '';

    private int $frontPageId = 0;

    /** @var array<string, int> Wiki title => page ID. */
    private array $pageIds = [];

    /** @var array<string, array{name: string, url: string, mime: string, sha1: string}> */
    private array $files = [];

    /** @var array<string, true> */
    private array $usedFiles = [];

    /** @var callable(int, int, string): void */
    private $progress;

    /** @param  callable(int, int, string): void|null  $progress  Called with the step number, total steps and what is being imported. */
    public function __construct(private WikiClient $wiki, int $authorId, ?callable $progress = null)
    {
        $this->progress = $progress ?? static function (): void {};
        $this->pageImporter = new PageImporter($authorId);
        $this->mediaImporter = new MediaImporter($authorId);
        $this->addressMap = new AddressMap;
    }

    /** @param  array{dry_run?: bool, page?: string|null, overwrite?: bool}  $options */
    public function run(array $options = []): Report
    {
        $this->report = new Report;
        $this->dryRun = $options['dry_run'] ?? false;
        $this->usedFiles = [];

        $site = $this->wiki->siteInfo()['general'];
        if ($site['articlepath'] !== '/$1') {
            throw new WikiException("This wiki's pages live at {$site['articlepath']}; only /\$1 is supported.");
        }
        $pages = array_column($this->wiki->pages(), 'title', 'id');
        $redirects = $this->wiki->redirects();
        $this->files = array_column($this->wiki->files(), null, 'name');
        $sidebar = $this->wiki->source(self::SIDEBAR);
        $resolver = new RedirectResolver($redirects, $pages);
        $this->mainPage = $resolver->resolve($site['mainpage'] ?? 'Main Page')['title'] ?? '';

        $selected = $pages;
        $single = isset($options['page']);
        if ($single) {
            $title = $resolver->resolve($options['page'])['title'] ?? null;
            if ($title === null) {
                throw new WikiException("The wiki has no page called \"{$options['page']}\".");
            }
            $selected = array_filter($pages, static fn (string $page): bool => $page === $title);
        }

        $this->prepare($pages, $selected);
        $files = $single || $this->dryRun ? [] : $this->files;
        $total = count($files) + count($selected);
        $done = 0;
        foreach ($files as $file) {
            ($this->progress)(++$done, $total, $file['name']);
            $this->importFile($file);
        }

        $converter = new PageConverter(
            fn (string $title, string $fragment): ?string => $this->pageUrl($resolver->resolve($title === '' ? $this->mainPage : $title), $fragment),
            fn (string $name): ?array => $this->media($name),
            (string) wp_parse_url($site['server'], PHP_URL_HOST)
        );
        $html = [];
        foreach ($selected as $title) {
            ($this->progress)(++$done, $total, $title);
            try {
                $html[$title] = $this->wiki->render($title);
            } catch (WikiException $exception) {
                $this->report->add('failed page', $title, $exception->getMessage());
            }
        }
        if (! $single) {
            $this->filePages($html, $selected, WikiMenu::sections($sidebar ?? ''), $converter, $resolver);
        }
        foreach ($html as $title => $source) {
            $this->importPage((string) $title, $source, $converter, $options['overwrite'] ?? false);
        }

        $entries = $this->addresses($selected, $single ? [] : $redirects, $resolver);
        if (! $this->dryRun) {
            $this->setFrontPage();
            $known = array_filter($this->addressMap->all(), static fn (array $entry): bool => get_post($entry['id']) !== null);
            $this->addressMap->save($entries + $known);
        }
        if (! $single) {
            $this->finish($pages, $sidebar, $resolver);
        }

        return $this->report;
    }

    /**
     * @param  array<int, string>  $pages
     * @param  array<int, string>  $selected
     */
    private function prepare(array $pages, array $selected): void
    {
        $this->pageIds = [];
        foreach ($pages as $wikiId => $title) {
            $id = ! $this->dryRun && isset($selected[$wikiId])
                ? $this->pageImporter->ensureShell($wikiId, $title)
                : $this->pageImporter->find($wikiId);
            if ($id !== null) {
                $this->pageIds[$title] = $id;
            }
        }

        $chosen = get_option('show_on_front') === 'page' ? (int) get_option('page_on_front') : 0;
        $this->frontPageId = $chosen || get_option(self::FRONT_PAGE_SET) ? $chosen : ($this->pageIds[$this->mainPage] ?? 0);
    }

    /** @param  array{name: string, url: string, mime: string, sha1: string}  $file */
    private function importFile(array $file): void
    {
        $isNew = $this->mediaImporter->find($file['name']) === null;
        $result = $isNew ? $this->mediaImporter->import($file) : $this->mediaImporter->refresh($file);
        if (is_wp_error($result)) {
            $this->report->add('failed file', $file['name'], $result->get_error_message());
        } elseif ($result === 'updated') {
            $this->report->add('updated file', $file['name']);
        } elseif ($result === 'conflict') {
            $this->report->add('file conflict', $file['name']);
        }
    }

    /** @return array{id: int, url: string}|null */
    private function media(string $name): ?array
    {
        $name = str_replace(' ', '_', $name);
        if (! isset($this->files[$name])) {
            return null;
        }

        $isFirstUse = ! isset($this->usedFiles[$name]);
        $this->usedFiles[$name] = true;
        if ($this->dryRun) {
            return ['id' => 0, 'url' => $this->files[$name]['url']];
        }

        $media = $this->mediaImporter->find($name);
        if ($media === null && $isFirstUse) {
            $id = $this->mediaImporter->import($this->files[$name]);
            $media = is_wp_error($id) ? null : $this->mediaImporter->find($name);
        }

        return $media;
    }

    /** @param  array{title: string, fragment: string}|null  $target */
    private function pageUrl(?array $target, string $fragment): ?string
    {
        if ($target === null) {
            return null;
        }
        $fragment = $fragment !== '' ? $fragment : $target['fragment'];
        $id = $this->pageIds[$target['title']] ?? null;

        if ($id !== null && $id === $this->frontPageId) {
            $url = home_url('/');
        } elseif ($id !== null) {
            $page = clone get_post($id);
            $page->post_status = 'publish';
            $url = (string) get_permalink($page);
        } else {
            $url = home_url('/'.sanitize_title($target['title']).'/');
        }

        return $url.($fragment === '' ? '' : "#$fragment");
    }

    /**
     * Files pages under their hubs. This comes before any page is saved, because it changes their addresses.
     *
     * @param  array<string, string>  $html
     * @param  array<int, string>  $pages
     * @param  array<string, string>  $sections
     */
    private function filePages(array $html, array $pages, array $sections, PageConverter $converter, RedirectResolver $resolver): void
    {
        if (count($html) < count($pages)) {
            $this->report->add('failed filing', 'Pages', 'Some pages could not be read, so none were filed under their hubs this time');

            return;
        }

        $menu = [];
        foreach ($sections as $entry => $section) {
            $title = $resolver->resolve((string) $entry)['title'] ?? null;
            if ($title !== null) {
                $menu[$title] ??= $section;
            }
        }
        $links = [];
        foreach ($html as $title => $source) {
            $links[$title] = [];
            foreach ($converter->pageLinks($source) as $link) {
                $target = $resolver->resolve($link['title'])['title'] ?? null;
                if ($target !== null) {
                    $links[$title][] = ['title' => $target, 'leads' => $link['leads']];
                }
            }
        }
        $tree = (new PageTree)->build(array_map('strval', array_keys($menu)), $links, $this->mainPage);

        if (! $this->dryRun) {
            foreach ($pages as $title) {
                if (isset($menu[$title])) {
                    update_post_meta($this->pageIds[$title], PageTrail::SECTION, wp_slash($menu[$title]));
                } else {
                    delete_post_meta($this->pageIds[$title], PageTrail::SECTION);
                }
            }
        }
        $filer = new PageFiler;
        foreach ($pages as $title) {
            $id = $this->pageIds[$title] ?? null;
            if ($title === $this->mainPage || isset($menu[$title]) || ($id !== null && ! $filer->canFile($id))) {
                continue;
            }
            $place = $tree[$title] ?? null;
            if ($place === null) {
                $this->report->add('not filed', $title, 'Nothing in the menu leads to it');
            } elseif ($place['parent'] !== null) {
                try {
                    $isFiled = $this->dryRun || $filer->file($id, $this->pageIds[$place['parent']], $place['order']);
                } catch (WikiException $exception) {
                    $this->report->add('failed filing', $title, $exception->getMessage());

                    continue;
                }
                if ($isFiled && $place['alternatives'] !== []) {
                    $this->report->add('filed by guess', $title, $place['parent'].' (or: '.implode('; ', $place['alternatives']).')');
                }
            }
        }
    }

    private function importPage(string $title, string $html, PageConverter $converter, bool $overwrite): void
    {
        try {
            $page = $converter->convert($html);
            $result = $this->dryRun ? 'would import' : $this->pageImporter->save($this->pageIds[$title], $title, $page->content, $overwrite);
        } catch (WikiException $exception) {
            $this->report->add('failed page', $title, $exception->getMessage());

            return;
        }

        $this->report->add($result, $title);
        if ($page->deadLinks !== []) {
            $this->report->add('dead link', $title, implode('; ', $page->deadLinks));
        }
        if ($page->missingFiles !== []) {
            $this->report->add('missing file', $title, implode('; ', $page->missingFiles));
        }
        if ($page->removedElements !== []) {
            $this->report->add('removed element', $title, implode('; ', $page->removedElements));
        }
        if ($page->customHtmlBlocks > 0) {
            $this->report->add('custom HTML', $title, (string) $page->customHtmlBlocks);
        }
        if (preg_match('/\bdraft\b/i', $title) || preg_match('/\bWIP\b|work in progress|under construction/i', wp_strip_all_tags($page->content))) {
            $this->report->add('draft or WIP', $title);
        }
    }

    /**
     * @param  array<int, string>  $pages
     * @param  array<string, array{to: string, fragment: string}>  $redirects
     * @return array<string, array{id: int, fragment: string}>
     */
    private function addresses(array $pages, array $redirects, RedirectResolver $resolver): array
    {
        $entries = [];
        foreach ($pages as $title) {
            if (isset($this->pageIds[$title])) {
                $entries[$this->key($title)] = ['id' => $this->pageIds[$title], 'fragment' => ''];
            }
        }
        foreach (array_keys($redirects) as $from) {
            $target = $resolver->resolve((string) $from);
            if ($target === null) {
                $this->report->add('dead redirect', (string) $from, $redirects[$from]['to']);
            } elseif (isset($this->pageIds[$target['title']])) {
                $entries += [$this->key((string) $from) => ['id' => $this->pageIds[$target['title']], 'fragment' => $target['fragment']]];
            }
        }
        if (! $this->dryRun) {
            foreach (array_keys($this->files) as $name) {
                $media = $this->mediaImporter->find((string) $name);
                if ($media !== null) {
                    $entries['File:'.$this->key((string) $name)] = ['id' => $media['id'], 'fragment' => ''];
                }
            }
        }

        return $entries;
    }

    private function key(string $title): string
    {
        return str_replace(' ', '_', $title);
    }

    private function setFrontPage(): void
    {
        $id = $this->pageIds[$this->mainPage] ?? 0;
        if ($id !== 0 && $id === $this->frontPageId && get_post_status($id) === 'publish') {
            update_option('show_on_front', 'page');
            update_option('page_on_front', $id);
            update_option(self::FRONT_PAGE_SET, '1', false);
        }
    }

    /** @param  array<int, string>  $pages */
    private function finish(array $pages, ?string $sidebar, RedirectResolver $resolver): void
    {
        if (! $this->dryRun && $sidebar !== null) {
            $skipped = [];
            try {
                $skipped = (new MenuImporter)->import($sidebar, fn (string $title): ?int => $this->pageIds[$resolver->resolve($title)['title'] ?? ''] ?? null);
                if ((new HeaderMenu)->publish()) {
                    $this->report->add('header menu', MenuImporter::NAME, 'Now shown in the header');
                }
            } catch (WikiException $exception) {
                $this->report->add('failed menu', MenuImporter::NAME, $exception->getMessage());
            }
            foreach ($skipped as $entry) {
                $this->report->add('menu entry skipped', $entry);
            }
        }
        foreach (array_keys(array_diff_key($this->files, $this->usedFiles)) as $name) {
            $this->report->add('unused file', (string) $name);
        }
        foreach ($this->pageImporter->all() as $wikiId => $postId) {
            if (! isset($pages[$wikiId])) {
                $this->report->add('gone from wiki', get_post($postId)->post_title);
            }
        }
    }
}
