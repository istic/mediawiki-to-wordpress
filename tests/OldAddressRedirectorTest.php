<?php

namespace Ludoistic\WikiImport\Tests;

use Ludoistic\WikiImport\AddressMap;
use Ludoistic\WikiImport\OldAddressRedirector;
use WP_UnitTestCase;

class OldAddressRedirectorTest extends WP_UnitTestCase
{
    /** @var array<string, int> */
    private array $ids = [];

    public function set_up(): void
    {
        parent::set_up();
        $this->set_permalink_structure('/%postname%/');
        $entries = [];
        foreach (['Main Page', 'Combat and Injury', 'Calls', 'Mawson’s Wake', 'Downtime E7/E8', "Your Character's Background", 'Decks & Lore'] as $title) {
            $this->ids[$title] = self::factory()->post->create(['post_type' => 'page', 'post_title' => $title]);
            $entries[str_replace(' ', '_', $title)] = ['id' => $this->ids[$title], 'fragment' => ''];
        }
        update_option('show_on_front', 'page');
        update_option('page_on_front', $this->ids['Main Page']);
        $this->ids['X.jpg'] = self::factory()->attachment->create(['file' => 'x.jpg', 'post_title' => 'X']);
        (new AddressMap)->save($entries + [
            'Old_Rules' => ['id' => $this->ids['Combat and Injury'], 'fragment' => 'Bleeding'],
            'File:X_y.jpg' => ['id' => $this->ids['X.jpg'], 'fragment' => ''],
        ]);
    }

    private function target(string $uri): ?string
    {
        $this->go_to(home_url($uri));

        return (new OldAddressRedirector(new AddressMap))->target($uri);
    }

    /** @dataProvider pageAddresses */
    public function test_old_page_addresses(string $uri, string $title, string $fragment = ''): void
    {
        $this->assertSame(get_permalink($this->ids[$title]).$fragment, $this->target($uri));
    }

    /** @return array<int, string[]> */
    public function pageAddresses(): array
    {
        return [
            ['/Combat_and_Injury', 'Combat and Injury'],
            ['/combat_and_injury', 'Combat and Injury'],
            ['/Combat%20and%20Injury', 'Combat and Injury'],
            ['/Combat_and_Injury?action=history', 'Combat and Injury'],
            ['/w/index.php?title=Combat_and_Injury', 'Combat and Injury'],
            ['/w/index.php/Combat_and_Injury', 'Combat and Injury'],
            ['/Old_Rules', 'Combat and Injury', '#Bleeding'],
            ['/Main_Page', 'Main Page'],
            ['/Calls', 'Calls'],
            ['/Mawson%E2%80%99s_Wake', 'Mawson’s Wake'],
            ['/Downtime_E7/E8', 'Downtime E7/E8'],
            ['/Your_Character%27s_Background', "Your Character's Background"],
            ['/Decks_%26_Lore', 'Decks & Lore'],
            ['/Decks_&_Lore', 'Decks & Lore'],
        ];
    }

    /** @dataProvider fileAddresses */
    public function test_old_file_addresses(string $uri): void
    {
        $this->assertSame(wp_get_attachment_url($this->ids['X.jpg']), $this->target($uri));
    }

    /** @return array<int, string[]> */
    public function fileAddresses(): array
    {
        return [['/File:X_y.jpg'], ['/File:X%20y.jpg'], ['/Image:X_y.jpg'], ['/w/images/a/ab/X_y.jpg'], ['/w/images/thumb/a/ab/X_y.jpg/300px-X_y.jpg']];
    }

    /** @dataProvider otherAddresses */
    public function test_leaves_other_addresses_alone(string $uri): void
    {
        $this->assertNull($this->target($uri));
    }

    /** @return array<int, string[]> */
    public function otherAddresses(): array
    {
        return [['/'], ['/nothing-here/'], ['/wp-admin/'], ['/wp-json/'], ['/combat-and-injury/'], ['/calls/'], ['/File:Gone.jpg'], ['/w/index.php']];
    }

    public function test_deleted_target_is_ignored(): void
    {
        wp_delete_post($this->ids['Calls'], true);
        wp_trash_post($this->ids['Combat and Injury']);

        $this->assertNull($this->target('/Calls'));
        $this->assertNull($this->target('/Combat_and_Injury'));
    }

    public function test_new_page_at_an_old_address_wins(): void
    {
        self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Old rules', 'post_name' => 'old_rules']);
        $this->assertNull($this->target('/old_rules/'));
    }

    public function test_sends_a_permanent_redirect(): void
    {
        $sent = [];
        add_filter('wp_redirect', static function (string $url, int $status) use (&$sent) {
            $sent = [$url, $status];

            return false;
        }, 10, 2);
        $_SERVER['REQUEST_URI'] = '/Combat_and_Injury';
        (new OldAddressRedirector(new AddressMap))->redirect();

        $this->assertSame([get_permalink($this->ids['Combat and Injury']), 301], $sent);
    }

    public function test_is_hooked_up(): void
    {
        $this->assertNotFalse(has_action('template_redirect'));
        $hooked = array_filter($GLOBALS['wp_filter']['template_redirect']->callbacks[0] ?? [], static fn (array $callback): bool => is_array($callback['function']) && $callback['function'][0] instanceof OldAddressRedirector);
        $this->assertCount(1, $hooked);
    }

    public function test_posts_page_at_an_old_address_wins(): void
    {
        update_option('page_for_posts', self::factory()->post->create(['post_type' => 'page', 'post_title' => 'News']));
        (new AddressMap)->save(['News' => ['id' => $this->ids['Calls'], 'fragment' => '']]);

        $this->assertNull($this->target('/news/'));
        $this->assertSame(get_permalink($this->ids['Calls']), $this->target('/News'));
    }

    public function test_section_names_survive_the_redirect(): void
    {
        (new AddressMap)->save(['Guide' => ['id' => $this->ids['Calls'], 'fragment' => "Player's_Guide_–_1"]]);
        $target = $this->target('/Guide');

        $this->assertSame("Player's_Guide_–_1", rawurldecode(wp_parse_url($target, PHP_URL_FRAGMENT)));
        $this->assertSame($target, wp_sanitize_redirect($target));
    }

    public function test_ordinary_page_views_do_not_search_every_old_address(): void
    {
        $map = new class extends AddressMap
        {
            public int $lookups = 0;

            public function lookup(string $key): ?array
            {
                $this->lookups++;

                return parent::lookup($key);
            }
        };
        self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Rules', 'post_name' => 'rules']);
        $this->go_to(home_url('/rules/'));

        $this->assertNull((new OldAddressRedirector($map))->target('/rules/'));
        $this->assertSame(0, $map->lookups);
    }
}
