<?php

namespace Ludoistic\WikiImport\Tests;

use Ludoistic\WikiImport\PageImporter;
use WP_UnitTestCase;

class PageImporterTest extends WP_UnitTestCase
{
    private const CONTENT = "<!-- wp:paragraph -->\n<p>Hello</p>\n<!-- /wp:paragraph -->";

    private PageImporter $importer;

    private int $author;

    public function set_up(): void
    {
        parent::set_up();
        $this->author = self::factory()->user->create(['role' => 'administrator']);
        $this->importer = new PageImporter($this->author);
    }

    private function import(string $content = self::CONTENT): int
    {
        $id = $this->importer->ensureShell(5, 'A Page');
        $this->importer->save($id, 'A Page', $content);

        return $id;
    }

    private function edit(int $id): void
    {
        wp_update_post(['ID' => $id, 'post_content' => 'Edited by hand']);
    }

    public function test_shell_is_an_empty_draft_that_reserves_its_address(): void
    {
        $id = $this->importer->ensureShell(5, 'A Page (Draft)');
        $post = get_post($id);

        $this->assertSame(['draft', 'page', 'a-page-draft', '', (string) $this->author], [$post->post_status, $post->post_type, $post->post_name, $post->post_content, $post->post_author]);
        $this->assertSame($id, $this->importer->ensureShell(5, 'A Page (Draft)'));
    }

    public function test_trashed_page_is_not_recreated(): void
    {
        $id = $this->import();
        wp_trash_post($id);

        $this->assertSame($id, $this->importer->ensureShell(5, 'A Page'));
        $this->assertSame('kept', $this->importer->save($id, 'A Page', self::CONTENT));
        $this->assertSame('trash', get_post_status($id));
    }

    public function test_first_save_publishes(): void
    {
        $id = $this->importer->ensureShell(5, 'A Page');

        $this->assertSame('created', $this->importer->save($id, 'A Page', self::CONTENT));
        $this->assertSame('publish', get_post_status($id));
        $this->assertSame(self::CONTENT, get_post($id)->post_content);
    }

    public function test_same_content_again_changes_nothing(): void
    {
        $id = $this->import();
        $before = get_post($id)->post_modified_gmt;
        $revisions = count(wp_get_post_revisions($id));

        $this->assertSame('unchanged', $this->importer->save($id, 'A Page', self::CONTENT));
        $this->assertSame($before, get_post($id)->post_modified_gmt);
        $this->assertCount($revisions, wp_get_post_revisions($id));
    }

    public function test_new_wiki_content_updates_the_page(): void
    {
        $id = $this->import();

        $this->assertSame('updated', $this->importer->save($id, 'New Title', 'New content'));
        $this->assertSame(['New Title', 'New content'], [get_post($id)->post_title, get_post($id)->post_content]);
        $this->assertSame('unchanged', $this->importer->save($id, 'New Title', 'New content'));
    }

    public function test_page_edited_in_wordpress_is_left_alone(): void
    {
        $id = $this->import();
        $this->edit($id);

        $this->assertSame('kept', $this->importer->save($id, 'A Page', self::CONTENT));
        $this->assertSame('conflict', $this->importer->save($id, 'A Page', 'Newer on the wiki'));
        $this->assertSame('Edited by hand', get_post($id)->post_content);
    }

    public function test_unpublished_by_hand_stays_unpublished(): void
    {
        $id = $this->import();
        wp_update_post(['ID' => $id, 'post_status' => 'private']);

        $this->assertSame('updated', $this->importer->save($id, 'A Page', 'Newer'));
        $this->assertSame('private', get_post_status($id));
    }

    public function test_overwrite_replaces_an_edited_page(): void
    {
        $id = $this->import();
        $this->edit($id);

        $this->assertSame('updated', $this->importer->save($id, 'A Page', self::CONTENT, true));
        $this->assertSame(self::CONTENT, get_post($id)->post_content);
    }

    public function test_awkward_content_survives_saving(): void
    {
        $content = '<!-- wp:html --><div style="border: 2px solid black; background: #EEE">C:\new “it’s” é &amp; \\\\</div><!-- /wp:html -->';
        wp_set_current_user(0);
        kses_init();

        $id = $this->import($content);

        $this->assertSame($content, get_post($id)->post_content);
        $this->assertNotFalse(has_filter('content_save_pre', 'wp_filter_post_kses'), 'kses filters must be restored');
    }

    public function test_domain_change_is_not_an_edit(): void
    {
        $id = $this->import('See '.home_url('/other/'));
        $old = home_url();
        $changed = str_replace($old, 'https://game.test', get_post($id)->post_content);
        wp_update_post(['ID' => $id, 'post_content' => $changed]);
        update_option('home', 'https://game.test');

        $this->assertSame('unchanged', $this->importer->save($id, 'A Page', 'See https://game.test/other/'));
    }
}
