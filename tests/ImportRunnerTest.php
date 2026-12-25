<?php

namespace Ludoistic\WikiImport\Tests;

use Ludoistic\WikiImport\AddressMap;
use Ludoistic\WikiImport\ImportRunner;
use Ludoistic\WikiImport\OldAddressRedirector;
use Ludoistic\WikiImport\PageTrail;
use Ludoistic\WikiImport\Report;
use Ludoistic\WikiImport\WikiException;
use WP_UnitTestCase;

class ImportRunnerTest extends WP_UnitTestCase
{
    private FakeWiki $wiki;

    /** @var string[] File names whose download fails. */
    private array $lostFiles = [];

    public function set_up(): void
    {
        parent::set_up();
        $this->set_permalink_structure('/%postname%/');
        $this->wiki = new FakeWiki;
        $this->wiki->sha1 = sha1(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        add_filter('pre_http_request', function ($pre, $args, $url) {
            file_put_contents($args['filename'], base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
            $status = in_array(basename($url), $this->lostFiles, true) ? 404 : 200;

            return ['headers' => [], 'cookies' => [], 'filename' => $args['filename'], 'response' => ['code' => $status, 'message' => 'Not Found'], 'body' => ''];
        }, 10, 3);
    }

    public function tear_down(): void
    {
        $this->remove_added_uploads();
        parent::tear_down();
    }

    /** @param  array<string, mixed>  $options */
    private function import(array $options = []): Report
    {
        return (new ImportRunner($this->wiki, self::factory()->user->create()))->run($options);
    }

    /** @return string[] */
    private function subjects(Report $report, string $kind): array
    {
        return array_column(array_filter($report->entries(), static fn (array $entry): bool => $entry['kind'] === $kind), 'subject');
    }

    /** @return array<string, string> Title => status */
    private function pages(): array
    {
        return array_column(get_posts(['post_type' => 'page', 'post_status' => 'any', 'numberposts' => -1]), 'post_status', 'post_title');
    }

    public function test_full_import(): void
    {
        $report = $this->import();

        $this->assertFalse($report->hasFailures(), print_r($report->entries(), true));
        $this->assertEqualsCanonicalizing(['Main Page', 'Vallum', 'Combat and Injury'], $this->subjects($report, 'created'));
        $front = get_post((int) get_option('page_on_front'));
        $this->assertSame(['page', 'Main Page'], [get_option('show_on_front'), $front->post_title]);
        $this->assertStringContainsString(home_url('/vallum/'), $front->post_content);

        $vallum = get_page_by_path('vallum');
        $this->assertSame('Vallum', $vallum->post_title);
        $this->assertStringContainsString(home_url('/combat-and-injury/#Bleeding'), $vallum->post_content);
        $this->assertStringContainsString('wp-image-', $vallum->post_content);
        $this->assertStringContainsString(' and nowhere</p>', $vallum->post_content);

        $map = new AddressMap;
        $combat = get_page_by_path('combat-and-injury')->ID;
        $this->assertSame(['id' => $combat, 'fragment' => ''], $map->lookup('Combat_and_Injury'));
        $this->assertSame(['id' => $combat, 'fragment' => 'Bleeding'], $map->lookup('Old_Name'));
        $this->assertSame('attachment', get_post_type($map->lookup('File:Vallum.png')['id']));
        $this->assertNull($map->lookup('Dead_End'));
        $this->assertCount(2, wp_get_nav_menu_items('Wiki menu'));
    }

    public function test_report_lists_what_needs_a_look(): void
    {
        $this->wiki->html['Rules Draft'] = '<p>x</p>';
        $this->wiki->html['Half Done'] = '<div style="color:red">This page is currently under construction</div>';
        $report = $this->import();

        $this->assertSame(['Dead End'], $this->subjects($report, 'dead redirect'));
        $this->assertSame(['Vallum'], $this->subjects($report, 'dead link'));
        $this->assertSame(['Spare.png'], $this->subjects($report, 'unused file'));
        $this->assertSame(['Gone'], $this->subjects($report, 'menu entry skipped'));
        $this->assertSame(['Rules Draft', 'Half Done'], $this->subjects($report, 'draft or WIP'));
        $this->assertSame(['Half Done'], $this->subjects($report, 'custom HTML'));
    }

    public function test_second_run_changes_nothing(): void
    {
        $this->import();
        $report = $this->import();

        $this->assertCount(3, $this->subjects($report, 'unchanged'));
        $this->assertCount(3, $this->pages());
    }

    public function test_unreachable_wiki_changes_nothing(): void
    {
        $this->wiki->broken = ['pages'];
        try {
            $this->import();
            $this->fail('Expected an exception');
        } catch (WikiException) {
            $this->assertSame([], $this->pages());
        }
    }

    public function test_unsupported_address_layout_is_refused(): void
    {
        $this->wiki->articlePath = '/wiki/$1';

        $this->expectException(WikiException::class);
        $this->import();
    }

    public function test_failed_page_is_picked_up_by_the_next_run(): void
    {
        $this->wiki->broken = ['Vallum'];
        $first = $this->import();

        $this->assertTrue($first->hasFailures());
        $this->assertSame(['Vallum'], $this->subjects($first, 'failed page'));
        $this->assertSame('draft', $this->pages()['Vallum']);
        $this->assertSame('publish', $this->pages()['Main Page']);

        $this->wiki->broken = [];
        $second = $this->import();

        $this->assertFalse($second->hasFailures());
        $this->assertSame(['Vallum'], $this->subjects($second, 'created'));
        $this->assertCount(3, $this->pages());
    }

    public function test_failed_file_is_reported_and_picked_up_by_the_next_run(): void
    {
        $this->lostFiles = ['Vallum.png'];
        $first = $this->import();

        $this->assertTrue($first->hasFailures());
        $this->assertSame(['Vallum.png'], $this->subjects($first, 'failed file'));

        $this->lostFiles = [];
        $second = $this->import();

        $this->assertSame(['Vallum'], $this->subjects($second, 'updated'));
        $this->assertStringContainsString('wp-image-', get_page_by_path('vallum')->post_content);
    }

    public function test_dry_run_changes_nothing_but_reports(): void
    {
        $before = wp_load_alloptions(true);
        $report = $this->import(['dry_run' => true]);

        $this->assertSame([], $this->pages());
        $this->assertSame([], get_posts(['post_type' => 'attachment', 'post_status' => 'any']));
        $this->assertSame($before, wp_load_alloptions(true));
        $this->assertFalse(wp_get_nav_menu_object('Wiki menu'));
        $this->assertNull((new AddressMap)->lookup('Vallum'));
        $this->assertCount(3, $this->subjects($report, 'would import'));
        $this->assertSame(['Dead End'], $this->subjects($report, 'dead redirect'));
        $this->assertSame(['Vallum'], $this->subjects($report, 'dead link'));
        $this->assertSame([], $this->subjects($report, 'missing file'));
    }

    public function test_single_page_leaves_everything_else(): void
    {
        $this->import();
        $this->wiki->html['Vallum'] = '<p>New Vallum</p>';
        $this->wiki->html['Main Page'] = '<p>New front</p>';
        $report = $this->import(['page' => 'vallum']);

        $this->assertSame(['Vallum'], $this->subjects($report, 'updated'));
        $this->assertStringNotContainsString('New front', get_post((int) get_option('page_on_front'))->post_content);
        $this->assertNotNull((new AddressMap)->lookup('Old_Name'));
        $this->assertSame([], $this->subjects($report, 'unused file'));
    }

    public function test_menu_follows_wiki_redirects(): void
    {
        $this->wiki->sidebar = "Rules,\n* Old Name";
        $this->import();

        $this->assertSame((string) get_page_by_path('combat-and-injury')->ID, wp_get_nav_menu_items('Wiki menu')[1]->object_id);
        $this->assertSame('Old Name', wp_get_nav_menu_items('Wiki menu')[1]->title);
    }

    public function test_reports_progress(): void
    {
        $steps = [];
        (new ImportRunner($this->wiki, 1, static function (int $done, int $total, string $what) use (&$steps): void {
            $steps[] = "$done/$total $what";
        }))->run();

        $this->assertSame(['1/5 Vallum.png', '2/5 Spare.png', '3/5 Main Page', '4/5 Vallum', '5/5 Combat and Injury'], $steps);
    }

    public function test_unknown_single_page_is_refused(): void
    {
        $this->expectException(WikiException::class);
        $this->import(['page' => 'Nope']);
    }

    public function test_page_deleted_from_the_wiki_is_kept_and_reported(): void
    {
        $this->import();
        unset($this->wiki->html['Combat and Injury']);
        $report = $this->import();

        $this->assertSame(['Combat and Injury'], $this->subjects($report, 'gone from wiki'));
        $this->assertSame('publish', $this->pages()['Combat and Injury']);
    }

    public function test_page_gone_from_the_wiki_keeps_its_old_addresses(): void
    {
        $this->import();
        unset($this->wiki->html['Combat and Injury'], $this->wiki->redirects['Old Name']);
        $this->import();

        $map = new AddressMap;
        $this->assertNotNull($map->lookup('Combat_and_Injury'));
        $this->assertNotNull($map->lookup('Old_Name'));

        wp_delete_post(get_page_by_path('combat-and-injury')->ID, true);
        $this->import();
        $this->assertNull($map->lookup('Combat_and_Injury'));
    }

    public function test_trying_one_page_first_does_not_cost_another_its_address(): void
    {
        $this->wiki->html['Main Page'] = '<p><span typeof="mw:File"><a href="/File:Vallum.png"><img src="x"/></a></span></p>';
        $this->import(['page' => 'Main Page']);
        $this->import();

        $this->assertSame('Vallum', get_page_by_path('vallum')->post_title);
        $this->assertSame('page', get_page_by_path('vallum')->post_type);
    }

    public function test_links_are_right_when_an_address_was_taken(): void
    {
        self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Someone else', 'post_name' => 'vallum']);
        $this->import();

        $this->assertStringContainsString(home_url('/vallum-2/'), get_post((int) get_option('page_on_front'))->post_content);
        $this->assertSame('Vallum', get_page_by_path('vallum-2')->post_title);
    }

    public function test_changed_file_is_reported(): void
    {
        $this->import();
        $this->wiki->sha1 = 'something new';
        $report = $this->import();

        $this->assertSame(['Vallum.png', 'Spare.png'], $this->subjects($report, 'updated file'));
    }

    public function test_front_page_choice_is_respected(): void
    {
        $this->import();
        update_option('show_on_front', 'posts');
        $this->import();

        $this->assertSame('posts', get_option('show_on_front'));
    }

    public function test_main_page_can_be_a_redirect(): void
    {
        unset($this->wiki->html['Main Page']);
        $this->wiki->redirects['Main Page'] = ['to' => 'Vallum', 'fragment' => ''];
        $this->import();

        $this->assertSame('Vallum', get_post((int) get_option('page_on_front'))->post_title);
    }

    public function test_link_to_the_wiki_itself_goes_to_the_front_page(): void
    {
        $this->wiki->html['Vallum'] = '<p><a href="https://wiki.test">home</a> <a href="https://wiki.test/">home</a></p>';
        $this->import();

        $link = '<a href="'.home_url('/').'">home</a>';
        $this->assertStringContainsString("$link $link", get_page_by_path('vallum')->post_content);
    }

    public function test_removed_elements_are_reported(): void
    {
        $this->wiki->html['Vallum'] = '<div><iframe src="https://video.test/"></iframe></div>';

        $this->assertSame(['Vallum'], $this->subjects($this->import(), 'removed element'));
    }

    public function test_menu_failure_does_not_lose_the_report(): void
    {
        $refuse = static fn ($term, string $taxonomy) => $taxonomy === 'nav_menu' ? new \WP_Error('no', 'Refused') : $term;
        add_filter('pre_insert_term', $refuse, 10, 2);
        $report = $this->import();
        remove_filter('pre_insert_term', $refuse, 10);

        $this->assertTrue($report->hasFailures());
        $this->assertSame(['Wiki menu'], $this->subjects($report, 'failed menu'));
        $this->assertSame(['Spare.png'], $this->subjects($report, 'unused file'));

        $this->assertFalse($this->import()->hasFailures());
        $this->assertNotFalse(wp_get_nav_menu_object('Wiki menu'));
    }

    private function wikiWithHub(): void
    {
        $this->wiki->sidebar = "Setting,\n* Worlds";
        $this->wiki->html = [
            'Main Page' => '<p><a href="/Vallum">Vallum</a></p>',
            'Worlds' => '<ul><li><a href="/Old_Name">Agrial</a></li><li><a href="/Vallum">Vallum</a></li></ul>',
            'Vallum' => '<p>Near <a href="/Agrial">Agrial</a></p>',
            'Agrial' => '<p>x</p>',
            'Lost' => '<p>x</p>',
        ];
        $this->wiki->redirects = ['Old Name' => ['to' => 'Agrial', 'fragment' => '']];
    }

    public function test_pages_are_filed_under_their_hub(): void
    {
        $this->wikiWithHub();
        $report = $this->import();

        $vallum = get_page_by_path('worlds/vallum');
        $this->assertSame(['Vallum', 2], [$vallum->post_title, $vallum->menu_order]);
        $this->assertStringContainsString(home_url('/worlds/agrial/'), $vallum->post_content);
        $this->assertSame('Setting', get_post_meta($vallum->post_parent, PageTrail::SECTION, true));
        $this->assertSame(['Lost'], $this->subjects($report, 'not filed'));
        $this->assertSame([], $this->subjects($report, 'filed by guess'));
        $this->assertSame($vallum->ID, (new AddressMap)->lookup('Vallum')['id']);

        $again = $this->import();
        $this->assertCount(5, $this->subjects($again, 'unchanged'));
    }

    public function test_guesses_are_reported_once_and_in_a_dry_run(): void
    {
        $this->wikiWithHub();
        $this->wiki->sidebar .= "\n* Lost";
        $this->wiki->html['Lost'] = '<ul><li><a href="/Vallum">Vallum</a></li></ul>';

        $dry = $this->import(['dry_run' => true]);
        $guess = array_values(array_filter($dry->entries(), static fn (array $entry): bool => $entry['kind'] === 'filed by guess'));
        $this->assertSame([['kind' => 'filed by guess', 'subject' => 'Vallum', 'detail' => 'Worlds (or: Lost)']], $guess);
        $this->assertSame(['Vallum'], $this->subjects($this->import(), 'filed by guess'));
        $this->assertSame([], $this->subjects($this->import(), 'filed by guess'));
    }

    public function test_moved_pages_stay_where_they_were_put(): void
    {
        $this->wikiWithHub();
        $this->import();
        $vallum = get_page_by_path('worlds/vallum')->ID;
        wp_update_post(['ID' => $vallum, 'post_parent' => 0]);
        $this->import();

        $this->assertSame(0, get_post($vallum)->post_parent);
    }

    public function test_nothing_is_filed_while_a_page_cannot_be_read(): void
    {
        $this->wikiWithHub();
        $this->wiki->broken = ['Worlds'];
        $report = $this->import();
        $this->assertSame(['Worlds'], $this->subjects($report, 'failed page'));
        $this->assertSame(['Pages'], $this->subjects($report, 'failed filing'));
        $this->assertNotNull(get_page_by_path('vallum'));

        $this->wiki->broken = [];
        $this->import();
        $this->assertNotNull(get_page_by_path('worlds/vallum'));
    }

    public function test_site_imported_before_filing_existed_is_brought_up_to_date(): void
    {
        $this->wikiWithHub();
        foreach (['Main Page', 'Worlds', 'Vallum', 'Agrial', 'Lost'] as $title) {
            $this->import(['page' => $title]);
        }
        $agrial = get_page_by_path('agrial')->ID;
        wp_update_post(['ID' => get_page_by_path('vallum')->ID, 'post_content' => 'By hand']);
        $report = $this->import();

        $this->assertSame($agrial, get_page_by_path('worlds/agrial')->ID);
        $this->assertSame(['Vallum'], $this->subjects($report, 'kept'), 'A changed link address is not a change on the wiki');
        $this->assertSame('By hand', get_page_by_path('worlds/vallum')->post_content);
        $this->go_to(home_url('/agrial/'));
        $this->assertSame(home_url('/worlds/agrial/'), (new OldAddressRedirector(new AddressMap))->target('/agrial/'));
    }

    public function test_block_theme_header_uses_the_wiki_menu(): void
    {
        switch_theme('test-block-theme');
        $this->wikiWithHub();
        $this->import();

        $this->assertStringContainsString('Worlds', do_blocks('<!-- wp:navigation /-->'));
        $this->assertStringNotContainsString('Lost', do_blocks('<!-- wp:navigation /-->'));
    }

    public function test_page_that_cannot_be_filed_does_not_stop_the_import(): void
    {
        $this->wikiWithHub();
        $refuse = static fn (bool $empty, array $post): bool => $empty || ($post['post_title'] === 'Vallum' && $post['post_parent'] > 0);
        add_filter('wp_insert_post_empty_content', $refuse, 10, 2);
        $report = $this->import();
        remove_filter('wp_insert_post_empty_content', $refuse);

        $this->assertSame(['Vallum'], $this->subjects($report, 'failed filing'));
        $this->assertCount(5, $this->subjects($report, 'created'));
        $this->assertNotNull(get_page_by_path('worlds/agrial'));

        $this->import();
        $this->assertNotNull(get_page_by_path('worlds/vallum'));
    }

    public function test_page_taken_out_of_the_menu_loses_its_section(): void
    {
        $this->wikiWithHub();
        $this->import();
        $worlds = get_page_by_path('worlds')->ID;
        $this->wiki->sidebar = "Setting,\n* Lost";

        $this->import(['dry_run' => true]);
        $this->assertSame('Setting', get_post_meta($worlds, PageTrail::SECTION, true));
        $this->import();
        $this->assertSame('', get_post_meta($worlds, PageTrail::SECTION, true));
        $this->assertSame('Setting', get_post_meta(get_page_by_path('lost')->ID, PageTrail::SECTION, true));
    }
}
