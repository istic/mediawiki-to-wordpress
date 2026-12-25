<?php

namespace Ludoistic\WikiImport\Tests;

use Ludoistic\WikiImport\PageFiler;
use WP_UnitTestCase;

class PageFilerTest extends WP_UnitTestCase
{
    private PageFiler $filer;

    private int $hub;

    private int $page;

    public function set_up(): void
    {
        parent::set_up();
        $this->filer = new PageFiler;
        $this->hub = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Hub']);
        $this->page = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Decks & Lore', 'post_content' => '<iframe src="https://x.test"></iframe>']);
    }

    /** @return int[] */
    private function place(): array
    {
        $post = get_post($this->page);

        return [$post->post_parent, $post->menu_order];
    }

    public function test_files_a_page_without_touching_its_text(): void
    {
        $before = get_post($this->page);
        kses_init_filters();
        $this->assertTrue($this->filer->file($this->page, $this->hub, 3));
        kses_remove_filters();

        $this->assertSame([$this->hub, 3], $this->place());
        $this->assertSame([$before->post_title, $before->post_content, $before->post_name], [get_post($this->page)->post_title, get_post($this->page)->post_content, get_post($this->page)->post_name]);
    }

    public function test_files_only_once(): void
    {
        $this->filer->file($this->page, $this->hub, 3);
        wp_update_post(['ID' => $this->page, 'post_parent' => 0]);

        $this->assertFalse($this->filer->file($this->page, $this->hub, 3));
        $this->assertSame(0, get_post($this->page)->post_parent);
    }

    public function test_leaves_a_page_someone_already_filed(): void
    {
        $other = self::factory()->post->create(['post_type' => 'page']);
        wp_update_post(['ID' => $this->page, 'post_parent' => $other]);

        $this->assertFalse($this->filer->file($this->page, $this->hub, 3));
        $this->assertSame($other, get_post($this->page)->post_parent);
    }

    public function test_never_files_a_page_under_its_own_child_or_the_bin(): void
    {
        wp_update_post(['ID' => $this->hub, 'post_parent' => $this->page]);
        $this->assertFalse($this->filer->file($this->page, $this->hub, 1));

        wp_update_post(['ID' => $this->hub, 'post_parent' => 0]);
        wp_trash_post($this->hub);
        $this->assertFalse($this->filer->file($this->page, $this->hub, 1));
        $this->assertSame(0, get_post($this->page)->post_parent);

        wp_untrash_post($this->hub);
        wp_trash_post($this->page);
        $this->assertFalse($this->filer->file($this->page, $this->hub, 1));
    }
}
