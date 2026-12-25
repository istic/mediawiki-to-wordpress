<?php

namespace Ludoistic\WikiImport\Tests;

use Ludoistic\WikiImport\PageTree;
use WP_UnitTestCase;

class PageTreeTest extends WP_UnitTestCase
{
    /**
     * @param  array<string, string>  $links  Page => titles it links to; a leading "~" marks a passing mention.
     * @param  array<string, string>  $menu
     * @return array<string, array{parent: ?string, order: int, alternatives: string[]}>
     */
    private function tree(array $links, array $menu = ['Hub' => 'Setting', 'Other' => 'Setting']): array
    {
        $parse = static fn (string $list): array => array_map(
            static fn (string $title): array => ['title' => ltrim($title, '~'), 'leads' => $title[0] !== '~'],
            explode(',', $list)
        );

        return (new PageTree)->build(array_keys($menu), array_map($parse, $links), 'Main Page');
    }

    public function test_pages_belong_to_the_hub_that_lists_them_in_its_order(): void
    {
        $tree = $this->tree(['Hub' => 'B,A,Other,Hub', 'B' => 'C']);

        $this->assertSame(['parent' => 'Hub', 'order' => 1, 'alternatives' => []], $tree['B']);
        $this->assertSame(['parent' => 'Hub', 'order' => 2, 'alternatives' => []], $tree['A']);
        $this->assertSame('B', $tree['C']['parent']);
        $this->assertArrayNotHasKey('Hub', $tree);
        $this->assertArrayNotHasKey('Other', $tree);
    }

    public function test_being_listed_deeper_beats_a_passing_mention(): void
    {
        $tree = $this->tree(['Hub' => '~World,Worlds', 'Worlds' => 'World']);

        $this->assertSame('Worlds', $tree['World']['parent']);
        $this->assertSame([], $tree['World']['alternatives']);
    }

    public function test_page_mentioned_then_listed_counts_from_where_it_is_listed(): void
    {
        $this->assertSame(['parent' => 'Hub', 'order' => 2, 'alternatives' => []], $this->tree(['Hub' => '~A,B,A'])['A']);
    }

    public function test_ties_go_to_the_hub_listing_more_and_are_reported(): void
    {
        $tree = $this->tree(['Hub' => 'A', 'Other' => 'A,B,C']);

        $this->assertSame('Other', $tree['A']['parent']);
        $this->assertSame(['Hub'], $tree['A']['alternatives']);
    }

    public function test_page_only_mentioned_in_passing_is_a_guess(): void
    {
        $this->assertSame(['parent' => 'Hub', 'order' => 1, 'alternatives' => ['only mentioned in passing']], $this->tree(['Hub' => '~A'])['A']);
    }

    public function test_main_page_is_only_a_last_resort_and_never_a_parent(): void
    {
        $tree = $this->tree(['Main Page' => 'A,B', 'Hub' => '~A,Main Page', 'B' => 'C']);

        $this->assertSame('Hub', $tree['A']['parent']);
        $this->assertNull($tree['B']['parent']);
        $this->assertSame('B', $tree['C']['parent']);
        $this->assertArrayNotHasKey('Main Page', $tree);
    }

    public function test_pages_nothing_leads_to_are_left_out(): void
    {
        $this->assertArrayNotHasKey('Lost', $this->tree(['Hub' => 'A', 'Lost' => 'A']));
    }

    public function test_circles_of_links_end(): void
    {
        $tree = $this->tree(['Hub' => 'A', 'A' => 'B', 'B' => 'A,Hub']);

        $this->assertSame(['Hub', 'A'], [$tree['A']['parent'], $tree['B']['parent']]);
    }

    public function test_numeric_titles(): void
    {
        $this->assertSame('1984', $this->tree(['Hub' => '1984', '1984' => 'A'])['A']['parent']);
    }
}
