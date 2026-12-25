<?php

namespace Ludoistic\WikiImport\Tests;

use Ludoistic\WikiImport\MenuImporter;
use WP_UnitTestCase;

class MenuImporterTest extends WP_UnitTestCase
{
    private const SIDEBAR = "The Game,\n* Events\n* Calls \n* Never Written\n\nContact\n\nEmpty Group,\n* Also Missing";

    /** @var array<string, int> */
    private array $pages = [];

    public function set_up(): void
    {
        parent::set_up();
        foreach (['Events', 'Calls', 'Contact'] as $title) {
            $this->pages[$title] = self::factory()->post->create(['post_type' => 'page', 'post_title' => $title]);
        }
    }

    public function tear_down(): void
    {
        unregister_nav_menu('primary');
        parent::tear_down();
    }

    /** @return string[] */
    private function import(string $wikitext = self::SIDEBAR): array
    {
        return (new MenuImporter)->import($wikitext, fn (string $title): ?int => $this->pages[$title] ?? null);
    }

    public function test_builds_groups_and_links(): void
    {
        $unresolved = $this->import();
        $items = wp_get_nav_menu_items('Wiki menu');

        $this->assertSame(['The Game', 'Events', 'Calls', 'Contact'], array_column($items, 'title'));
        $this->assertSame('#', $items[0]->url);
        $this->assertSame([(string) $items[0]->ID, (string) $items[0]->ID, '0'], array_map(static fn (int $i): string => $items[$i]->menu_item_parent, [1, 2, 3]));
        $this->assertSame((string) $this->pages['Contact'], $items[3]->object_id);
        $this->assertSame(['Never Written', 'Also Missing'], $unresolved);
    }

    public function test_link_with_its_own_label(): void
    {
        $this->import("Group,\n* Events|Next up");

        $this->assertSame('Next up', wp_get_nav_menu_items('Wiki menu')[1]->title);
    }

    public function test_group_without_children_can_be_a_page_or_is_reported(): void
    {
        $this->assertSame(['Nothing'], $this->import("Contact,\n\nNothing,\n"));
        $this->assertSame((string) $this->pages['Contact'], wp_get_nav_menu_items('Wiki menu')[0]->object_id);
    }

    public function test_external_links(): void
    {
        $this->assertSame([], $this->import("Elsewhere,\n* [https://x.test/a Our site]"));
        $item = wp_get_nav_menu_items('Wiki menu')[1];

        $this->assertSame(['https://x.test/a', 'Our site'], [$item->url, $item->title]);
    }

    public function test_is_assigned_to_the_primary_location(): void
    {
        register_nav_menu('primary', 'Primary');
        $this->import();

        $this->assertSame(wp_get_nav_menu_object('Wiki menu')->term_id, get_nav_menu_locations()['primary']);
    }

    public function test_existing_menu_is_left_alone(): void
    {
        $id = wp_create_nav_menu('Wiki menu');
        $this->import();

        $this->assertSame([], wp_get_nav_menu_items($id));
    }

    public function test_half_built_menu_is_rebuilt(): void
    {
        $added = 0;
        $kill = static function () use (&$added): void {
            if (++$added === 2) {
                throw new \RuntimeException('killed');
            }
        };
        add_action('wp_update_nav_menu_item', $kill);
        try {
            $this->import();
            $this->fail('Expected to be killed');
        } catch (\RuntimeException) {
            remove_action('wp_update_nav_menu_item', $kill);
        }
        $this->import();

        $this->assertCount(4, wp_get_nav_menu_items('Wiki menu'));
    }
}
