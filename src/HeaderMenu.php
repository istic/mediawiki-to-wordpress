<?php

namespace Ludoistic\WikiImport;

use WP_Classic_To_Block_Menu_Converter;

/**
 * Shows the wiki's menu in the header of a block theme, which uses the newest navigation it finds.
 */
class HeaderMenu
{
    private const DONE = '_wiki_menu_in_header';

    /** @return bool Whether the header changed. It only ever does so once, and never replaces a menu someone made. */
    public function publish(): bool
    {
        $menu = wp_get_nav_menu_object(MenuImporter::NAME);
        if (! $menu || ! wp_is_block_theme() || get_term_meta($menu->term_id, self::DONE, true) || $this->hasOwnMenu()) {
            return false;
        }

        $content = WP_Classic_To_Block_Menu_Converter::convert($menu);
        if (! is_string($content) || $content === '') {
            return false;
        }
        $id = WithoutFilters::run(static fn () => wp_insert_post(wp_slash([
            'post_type' => 'wp_navigation',
            'post_status' => 'publish',
            'post_title' => $menu->name,
            'post_content' => $content,
        ]), true));
        if (is_wp_error($id)) {
            throw new WikiException('Could not put the menu in the header: '.$id->get_error_message());
        }
        update_term_meta($menu->term_id, self::DONE, '1');

        return true;
    }

    /** WordPress makes its own navigation, listing every page, the first time a site is viewed. That one doesn't count. */
    private function hasOwnMenu(): bool
    {
        foreach (get_posts(['post_type' => 'wp_navigation', 'post_status' => 'publish', 'numberposts' => -1]) as $navigation) {
            if (! in_array(trim($navigation->post_content), ['', '<!-- wp:page-list /-->'], true)) {
                return true;
            }
        }

        return false;
    }
}
