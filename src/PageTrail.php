<?php

namespace Ludoistic\WikiImport;

use WP_Post;

/**
 * Shows visitors where a wiki page sits, and links to its neighbours.
 */
class PageTrail
{
    /** Post meta holding the menu heading a top-level page is listed under. */
    public const SECTION = '_wiki_section';

    private ?int $shownFor = null;

    public function register(): void
    {
        add_filter('render_block_core/post-title', [$this, 'aboveTitle'], 10, 2);
        add_filter('the_content', [$this, 'aroundContent'], 20);
        add_action('wp_head', [$this, 'style']);
    }

    /** @param  array<string, mixed>  $block */
    public function aboveTitle(string $html, array $block): string
    {
        $page = $this->currentPage();
        if ($page === null || $this->shownFor === $page->ID || (int) ($block['attrs']['level'] ?? 2) !== 1) {
            return $html;
        }
        $this->shownFor = $page->ID;

        return $this->trail($page).$html;
    }

    public function aroundContent(string $content): string
    {
        $page = $this->currentPage();
        if ($page === null || ! in_the_loop() || ! is_main_query()) {
            return $content;
        }
        $trail = $this->shownFor === $page->ID ? '' : $this->trail($page);
        $this->shownFor = null;

        return $trail.$content.$this->neighbours($page);
    }

    public function style(): void
    {
        if ($this->currentPage() !== null) {
            echo '<style>.wiki-trail,.wiki-neighbours{font-size:.875em}.wiki-neighbours{display:flex;flex-wrap:wrap;gap:.5em 1.5em;margin-top:3em;padding-top:1em;border-top:1px solid}.wiki-neighbours .wiki-hub{margin-left:auto}</style>'."\n";
        }
    }

    /** The page being viewed, if it's part of an imported wiki. */
    private function currentPage(): ?WP_Post
    {
        $page = is_page() && ! is_front_page() ? get_queried_object() : null;
        if (! $page instanceof WP_Post || get_the_ID() !== $page->ID || post_password_required($page)) {
            return null;
        }
        foreach ([$page->ID, ...get_post_ancestors($page)] as $id) {
            if (get_post_meta($id, self::SECTION, true) || get_post_meta($id, PageImporter::WIKI_ID, true)) {
                return $page;
            }
        }

        return null;
    }

    private function trail(WP_Post $page): string
    {
        $ancestors = array_reverse(get_post_ancestors($page));
        $section = (string) get_post_meta($ancestors[0] ?? $page->ID, self::SECTION, true);
        $steps = $section === '' ? [] : [esc_html($section)];
        foreach ($ancestors as $id) {
            if (get_post_status($id) === 'publish') {
                $steps[] = $this->link($id, get_the_title($id));
            }
        }
        if ($steps === []) {
            return '';
        }
        $steps[] = '<span aria-current="page">'.get_the_title($page).'</span>';

        return '<nav class="wiki-trail" aria-label="'.esc_attr__('Breadcrumb').'">'.implode(' › ', $steps).'</nav>'."\n";
    }

    private function neighbours(WP_Post $page): string
    {
        if ($page->post_parent === 0 || get_post_status($page->post_parent) !== 'publish') {
            return '';
        }
        $siblings = get_posts([
            'post_type' => 'page',
            'post_parent' => $page->post_parent,
            'orderby' => ['menu_order' => 'ASC', 'title' => 'ASC'],
            'numberposts' => -1,
            'fields' => 'ids',
        ]);
        $position = (int) array_search($page->ID, $siblings, true);
        $links = [];
        if (isset($siblings[$position - 1])) {
            $links[] = $this->link($siblings[$position - 1], '‹ '.get_the_title($siblings[$position - 1]));
        }
        if (isset($siblings[$position + 1])) {
            $links[] = $this->link($siblings[$position + 1], get_the_title($siblings[$position + 1]).' ›');
        }
        $links[] = $this->link($page->post_parent, 'All of '.get_the_title($page->post_parent), 'wiki-hub');

        return "\n".'<nav class="wiki-neighbours" aria-label="In this section">'.implode(' ', $links).'</nav>';
    }

    private function link(int $id, string $label, string $class = ''): string
    {
        return '<a'.($class === '' ? '' : ' class="'.$class.'"').' href="'.esc_url((string) get_permalink($id)).'">'.$label.'</a>';
    }
}
