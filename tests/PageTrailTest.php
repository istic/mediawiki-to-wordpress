<?php

namespace Ludoistic\WikiImport\Tests;

use Ludoistic\WikiImport\PageTrail;
use WP_UnitTestCase;

class PageTrailTest extends WP_UnitTestCase
{
    /** @var array<string, int> */
    private array $ids = [];

    public function set_up(): void
    {
        parent::set_up();
        $this->set_permalink_structure('/%postname%/');
        $this->ids['Story'] = $this->page('Story & Lore');
        update_post_meta($this->ids['Story'], PageTrail::SECTION, 'Setting');
        foreach (['Report X' => 3, 'Report VIII' => 1, 'Report IX' => 2] as $title => $order) {
            $this->ids[$title] = $this->page($title, $this->ids['Story'], $order);
        }
        $this->ids['Loose'] = $this->page('Loose');
    }

    private function page(string $title, int $parent = 0, int $order = 0): int
    {
        return self::factory()->post->create(['post_type' => 'page', 'post_title' => $title, 'post_parent' => $parent, 'menu_order' => $order, 'post_content' => "Text of $title", 'post_excerpt' => '']);
    }

    private function view(string $title): string
    {
        $this->go_to(get_permalink($this->ids[$title]));
        ob_start();
        while (have_posts()) {
            the_post();
            the_content();
        }

        return (string) ob_get_clean();
    }

    private function text(string $html): string
    {
        return trim(preg_replace('/\s+/', ' ', html_entity_decode(wp_strip_all_tags($html))));
    }

    public function test_page_shows_its_trail_and_neighbours(): void
    {
        $html = $this->view('Report IX');

        $this->assertSame('Setting › Story & Lore › Report IX Text of Report IX ‹ Report VIII Report X › All of Story & Lore', $this->text($html));
        $this->assertStringContainsString('href="'.get_permalink($this->ids['Report VIII']).'"', $html);
        $this->assertStringContainsString('href="'.get_permalink($this->ids['Story']).'"', $html);
    }

    public function test_first_and_last_have_one_neighbour(): void
    {
        $this->assertStringEndsWith('Text of Report VIII Report IX › All of Story & Lore', $this->text($this->view('Report VIII')));
        $this->assertStringEndsWith('Text of Report X ‹ Report IX All of Story & Lore', $this->text($this->view('Report X')));
    }

    public function test_hidden_neighbours_are_skipped(): void
    {
        wp_update_post(['ID' => $this->ids['Report IX'], 'post_status' => 'draft']);

        $this->assertStringEndsWith('‹ Report VIII All of Story & Lore', $this->text($this->view('Report X')));
    }

    public function test_menu_page_shows_its_section(): void
    {
        $this->assertSame('Setting › Story & Lore Text of Story & Lore', $this->text($this->view('Story')));
    }

    public function test_other_pages_are_untouched(): void
    {
        $this->assertSame('Text of Loose', $this->text($this->view('Loose')));

        update_option('show_on_front', 'page');
        update_option('page_on_front', $this->ids['Report IX']);
        $this->assertSame('Text of Report IX', $this->text($this->view('Report IX')));
    }

    public function test_sites_that_were_never_wikis_are_untouched(): void
    {
        $this->ids['Child'] = $this->page('Child', $this->ids['Loose']);

        $this->assertSame('Text of Child', $this->text($this->view('Child')));
    }

    public function test_excerpts_and_lists_are_untouched(): void
    {
        $this->go_to(get_permalink($this->ids['Loose']));

        $this->assertSame('Text of Report IX', $this->text(apply_filters('the_content', get_post($this->ids['Report IX'])->post_content)));
        $this->assertSame('Text of Report IX', get_the_excerpt($this->ids['Report IX']));
    }

    public function test_block_themes_show_the_trail_above_the_title(): void
    {
        switch_theme('test-block-theme');
        $this->go_to(get_permalink($this->ids['Report IX']));
        the_post();
        $html = do_blocks('<!-- wp:post-title {"level":1} /--> <!-- wp:post-content /-->');

        $this->assertSame('Setting › Story & Lore › Report IX Report IX Text of Report IX ‹ Report VIII Report X › All of Story & Lore', $this->text($html));
    }

    public function test_titles_are_escaped(): void
    {
        update_post_meta($this->ids['Story'], PageTrail::SECTION, '<script>x</script>');

        $this->assertStringNotContainsString('<script>', $this->view('Report IX'));
    }
}
