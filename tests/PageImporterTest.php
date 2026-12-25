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
        $content = '<!-- wp:html --><div style="border: 2px solid black;background: #EEE">C:\new “it’s” é &amp; \\\\</div><!-- /wp:html -->';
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

    /** @dataProvider metaRewritten */
    public function test_page_naming_the_new_domain_survives_the_move(bool $metaRewritten): void
    {
        $old = home_url();
        $id = $this->import("See $old/other/ or https://game.test today");
        wp_update_post(['ID' => $id, 'post_content' => 'See https://game.test/other/ or https://game.test today']);
        if ($metaRewritten) {
            $saved = get_post_meta($id, '_wiki_saved', true);
            update_post_meta($id, '_wiki_saved', str_replace($old, 'https://game.test', $saved));
        }
        update_option('home', 'https://game.test');

        $this->assertSame('unchanged', $this->importer->save($id, 'A Page', 'See https://game.test/other/ or https://game.test today'));
        $this->assertSame('updated', $this->importer->save($id, 'A Page', 'Newer'));
    }

    /** @return array<string, array{0: bool}> */
    public function metaRewritten(): array
    {
        return ['search-replace covered post meta' => [true], 'search-replace skipped post meta' => [false]];
    }

    public function test_text_added_to_an_unfinished_page_is_kept(): void
    {
        $id = $this->importer->ensureShell(5, 'A Page');
        wp_update_post(['ID' => $id, 'post_content' => 'Written by hand', 'post_status' => 'publish']);

        $this->assertSame('conflict', $this->importer->save($id, 'A Page', self::CONTENT));
        $this->assertSame('Written by hand', get_post($id)->post_content);
    }

    /** @dataProvider earlierImports */
    public function test_save_killed_before_it_was_recorded_is_picked_up(bool $importedBefore): void
    {
        $id = $this->importer->ensureShell(5, 'A Page');
        if ($importedBefore) {
            $this->importer->save($id, 'A Page', 'First version');
        }
        $kill = static function (): void {
            throw new \RuntimeException('killed');
        };
        add_action('save_post_page', $kill);
        try {
            $this->importer->save($id, 'A Page', self::CONTENT);
            $this->fail('Expected to be killed');
        } catch (\RuntimeException) {
            remove_action('save_post_page', $kill);
        }

        $this->assertSame($importedBefore ? 'updated' : 'created', $this->importer->save($id, 'A Page', 'Newer still'));
        $this->assertSame('Newer still', get_post($id)->post_content);
    }

    /** @return array<string, array{0: bool}> */
    public function earlierImports(): array
    {
        return ['first import' => [false], 'later import' => [true]];
    }

    public function test_shell_avoids_an_address_already_taken(): void
    {
        self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Sample Page', 'post_name' => 'sample-page']);
        $id = $this->importer->ensureShell(6, 'Sample Page');
        $before = get_post($id)->post_name;
        $this->importer->save($id, 'Sample Page', self::CONTENT);

        $this->assertSame('sample-page-2', $before);
        $this->assertSame($before, get_post($id)->post_name);
    }

    /** @dataProvider unsafeMarkup */
    public function test_markup_wordpress_does_not_allow_is_never_saved(string $html, string $danger): void
    {
        $id = $this->import("<!-- wp:html -->\n<div>Kept $html</div>\n<!-- /wp:html -->");

        $this->assertStringNotContainsString($danger, get_post($id)->post_content);
        $this->assertStringContainsString('<div>Kept ', get_post($id)->post_content);
        $this->assertSame('unchanged', $this->importer->save($id, 'A Page', "<!-- wp:html -->\n<div>Kept $html</div>\n<!-- /wp:html -->"));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public function unsafeMarkup(): array
    {
        return [
            'framed script' => ['<iframe srcdoc="&lt;script&gt;alert(1)&lt;/script&gt;"></iframe>', 'srcdoc'],
            'object' => ['<object data="https://evil.test/x.html"></object>', 'evil.test'],
            'vector link' => ['<svg><a xlink:href="javascript:alert(1)">x</a></svg>', 'javascript'],
            'refresh' => ['<meta http-equiv="refresh" content="0;url=https://evil.test"/>', '<meta'],
            'base' => ['<base href="https://evil.test/"/>', '<base'],
        ];
    }

    /** @dataProvider changedAddresses */
    public function test_edited_page_is_only_a_conflict_if_the_wiki_text_changed(string $before, string $after, string $expected): void
    {
        $id = $this->import('<p>'.sprintf($before, home_url()).'</p>');
        $this->edit($id);

        $this->assertSame($expected, $this->importer->save($id, 'A Page', '<p>'.sprintf($after, home_url()).'</p>'));
    }

    /** @return array<string, string[]> */
    public function changedAddresses(): array
    {
        $link = '<a href="%s/vallum/#top">V</a>';
        $filed = '<a href="%s/setting/worlds/vallum/#top">V</a>';

        return [
            'linked page was filed' => [$link, $filed, 'kept'],
            'text changed too' => [$link, "$filed new", 'conflict'],
            'link goes to another page' => [$link, '<a href="%s/worlds/agrial/#top">V</a>', 'conflict'],
            'image was replaced' => ['<img src="%s/wp-content/uploads/2026/12/x.png">', '<img src="%s/wp-content/uploads/2027/12/x.png">', 'conflict'],
        ];
    }
}
