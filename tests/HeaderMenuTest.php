<?php

namespace Ludoistic\WikiImport\Tests;

use Ludoistic\WikiImport\HeaderMenu;
use Ludoistic\WikiImport\MenuImporter;
use WP_Navigation_Fallback;
use WP_UnitTestCase;

class HeaderMenuTest extends WP_UnitTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        switch_theme('test-block-theme');
        $page = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Decks & Lore']);
        (new MenuImporter)->import("Rules,\n* Decks & Lore\n* [https://x.test/a Elsewhere]", static fn (string $title): ?int => $title === 'Decks & Lore' ? $page : null);
    }

    private function navigation(string $content): int
    {
        return self::factory()->post->create(['post_type' => 'wp_navigation', 'post_content' => $content, 'post_date' => '2020-01-01 00:00:00']);
    }

    public function test_header_shows_the_wiki_menu(): void
    {
        kses_init_filters();
        $this->assertTrue((new HeaderMenu)->publish());
        kses_remove_filters();

        $html = do_blocks('<!-- wp:navigation /-->');
        $this->assertStringContainsString('Rules', $html);
        $this->assertStringContainsString('Decks &amp; Lore', $html);
        $this->assertStringContainsString('https://x.test/a', $html);
    }

    public function test_replaces_the_automatic_list_of_every_page(): void
    {
        $this->navigation('<!-- wp:page-list /-->');

        $this->assertTrue((new HeaderMenu)->publish());
        $this->assertStringContainsString('Elsewhere', WP_Navigation_Fallback::get_fallback()->post_content);
    }

    public function test_leaves_a_menu_someone_made(): void
    {
        $id = $this->navigation('<!-- wp:navigation-link {"label":"Mine","url":"/mine"} /-->');

        $this->assertFalse((new HeaderMenu)->publish());
        $this->assertSame($id, WP_Navigation_Fallback::get_fallback()->ID);
    }

    public function test_is_only_done_once(): void
    {
        (new HeaderMenu)->publish();
        wp_delete_post(WP_Navigation_Fallback::get_fallback()->ID, true);

        $this->assertFalse((new HeaderMenu)->publish());
    }

    public function test_classic_themes_use_the_ordinary_menu(): void
    {
        switch_theme('test-theme');

        $this->assertFalse((new HeaderMenu)->publish());
        $this->assertSame([], get_posts(['post_type' => 'wp_navigation']));
    }
}
