<?php

namespace Ludoistic\WikiImport\Tests;

use Ludoistic\WikiImport\ConvertedPage;
use Ludoistic\WikiImport\PageConverter;
use WP_UnitTestCase;

class PageConverterTest extends WP_UnitTestCase
{
    private const FILES = [
        'Map One.png' => ['id' => 7, 'url' => 'https://new.test/map-one.png'],
        'Cards.pdf' => ['id' => 8, 'url' => 'https://new.test/cards.pdf'],
    ];

    private function convert(string $html): ConvertedPage
    {
        return (new PageConverter(
            static fn (string $title, string $fragment): ?string => $title === 'Missing' ? null
                : 'https://new.test/'.sanitize_title($title).'/'.($fragment === '' ? '' : "#$fragment"),
            static fn (string $name): ?array => self::FILES[str_replace('_', ' ', $name)] ?? null,
            'wiki.test'
        ))->convert('<div class="mw-parser-output">'.$html.'</div>');
    }

    private function fixture(string $name): string
    {
        return file_get_contents(__DIR__."/fixtures/$name.html");
    }

    /** @return array<int, array<string, mixed>> */
    private function blocks(ConvertedPage $page): array
    {
        return array_values(array_filter(parse_blocks($page->content), static function (array $block): bool {
            if ($block['blockName'] === null) {
                self::assertSame('', trim($block['innerHTML']), 'Content outside any block');
            }

            return $block['blockName'] !== null;
        }));
    }

    /** @return string[] */
    private function names(ConvertedPage $page): array
    {
        return array_column($this->blocks($page), 'blockName');
    }

    /** @dataProvider headings */
    public function test_headings_keep_level_and_anchor(string $html): void
    {
        [$block] = $this->blocks($this->convert($html));

        $this->assertSame('core/heading', $block['blockName']);
        $this->assertSame(3, $block['attrs']['level']);
        $this->assertSame('<h3 class="wp-block-heading" id="Foo">Foo</h3>', trim($block['innerHTML']));
    }

    /** @return array<string, array{0: string}> */
    public function headings(): array
    {
        return [
            'current' => ['<div class="mw-heading mw-heading3"><h3 id="Foo">Foo</h3></div>'],
            'legacy' => ['<h3><span class="mw-headline" id="Foo">Foo</span></h3>'],
            'edit link' => ['<h3><span class="mw-headline" id="Foo">Foo</span><span class="mw-editsection">[edit]</span></h3>'],
        ];
    }

    public function test_wiki_furniture_is_removed(): void
    {
        $page = $this->convert('<div id="toc" class="toc">Contents</div><!-- report --><p class="mw-empty-elt"></p><p><br /></p><p>Kept</p>');

        $this->assertSame(['core/paragraph'], $this->names($page));
        $this->assertStringNotContainsString('report', $page->content);
    }

    public function test_paragraph_keeps_inline_formatting(): void
    {
        [$block] = $this->blocks($this->convert("<p><br />\nA <b>b</b>\n<i>c</i><br />d’s <span style=\"color:red\">e</span>\n</p>"));

        $this->assertSame('<p>A <b>b</b> <i>c</i><br>d’s <span style="color:red">e</span></p>', trim($block['innerHTML']));
    }

    public function test_loose_text_becomes_a_paragraph(): void
    {
        $page = $this->convert('Loose <b>text</b><hr />');

        $this->assertSame(['core/paragraph', 'core/separator'], $this->names($page));
        $this->assertStringContainsString('<p>Loose <b>text</b></p>', $page->content);
    }

    public function test_nested_lists(): void
    {
        [$list] = $this->blocks($this->convert("<ul><li>One</li>\n<li>Two\n<ol><li>Deep</li></ol></li></ul>"));

        $this->assertSame('core/list', $list['blockName']);
        $this->assertSame(['core/list-item', 'core/list-item'], array_column($list['innerBlocks'], 'blockName'));
        $inner = $list['innerBlocks'][1]['innerBlocks'][0];
        $this->assertSame('core/list', $inner['blockName']);
        $this->assertTrue($inner['attrs']['ordered']);
        $this->assertStringContainsString('<li>Deep</li>', $inner['innerBlocks'][0]['innerHTML']);
    }

    public function test_table_keeps_header_and_merged_cells(): void
    {
        [$table] = $this->blocks($this->convert('<table class="wikitable"><caption>Cap</caption><tbody><tr><th colspan="2">Head</th></tr><tr><td rowspan="2" style="text-align:center">a</td><td>b</td></tr></tbody></table>'));

        $this->assertSame('core/table', $table['blockName']);
        $this->assertSame(
            '<figure class="wp-block-table"><table><thead><tr><th colspan="2">Head</th></tr></thead><tbody><tr><td class="has-text-align-center" data-align="center" rowspan="2">a</td><td>b</td></tr></tbody></table><figcaption class="wp-element-caption">Cap</figcaption></figure>',
            trim($table['innerHTML'])
        );
    }

    public function test_floated_table_is_aligned(): void
    {
        [$table] = $this->blocks($this->convert('<table style="float:right; margin-left: 10px;"><tr><td>a</td></tr></table>'));

        $this->assertSame('right', $table['attrs']['align']);
        $this->assertStringContainsString('<figure class="wp-block-table alignright">', $table['innerHTML']);
    }

    public function test_unknown_markup_is_kept_as_html(): void
    {
        $page = $this->convert('<div class="jumbotron"><h1>Big</h1></div><table><tr><td><ul><li>x</li></ul></td></tr></table>');

        $this->assertSame(['core/html', 'core/html'], $this->names($page));
        $this->assertSame(2, $page->customHtmlBlocks);
        $this->assertStringContainsString('<div class="jumbotron"><h1>Big</h1></div>', $page->content);
    }

    public function test_links_between_pages(): void
    {
        $page = $this->convert('<p><a href="/Combat_and_Injury#Bleeding" class="mw-redirect" title="x">a</a> <a href="https://wiki.test/It%27s_here">b</a> <a href="/w/index.php?title=Other_Page">c</a></p>');

        $this->assertStringContainsString('<a href="https://new.test/combat-and-injury/#Bleeding">a</a>', $page->content);
        $this->assertStringContainsString('<a href="https://new.test/its-here/">b</a>', $page->content);
        $this->assertStringContainsString('<a href="https://new.test/other-page/">c</a>', $page->content);
    }

    public function test_external_and_same_page_links_are_unchanged(): void
    {
        $page = $this->convert('<p><a rel="nofollow" class="external text" href="https://x.test/a?b=1&amp;c=2">a</a> <a href="#Bit">b</a> <a href="mailto:a@b.test">c</a></p>');

        $this->assertStringContainsString('<a href="https://x.test/a?b=1&amp;c=2">a</a> <a href="#Bit">b</a> <a href="mailto:a@b.test">c</a>', $page->content);
        $this->assertSame([], $page->deadLinks);
    }

    public function test_dead_links_become_text(): void
    {
        $page = $this->convert('<p><a href="/w/index.php?title=Never_Written&amp;action=edit&amp;redlink=1" class="new">a <b>b</b></a> <a href="/Missing">c</a></p>');

        $this->assertStringContainsString('<p>a <b>b</b> c</p>', $page->content);
        $this->assertSame(['Never Written', 'Missing'], $page->deadLinks);
    }

    /** @dataProvider images */
    public function test_images_become_image_blocks(string $html, string $expected): void
    {
        [$image] = $this->blocks($this->convert($html));

        $this->assertSame('core/image', $image['blockName']);
        $this->assertSame(7, $image['attrs']['id']);
        $this->assertSame($expected, trim($image['innerHTML']));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public function images(): array
    {
        $img = static fn (int $width, string $alt = ''): string => '<a href="https://new.test/map-one.png"><img src="https://new.test/map-one.png" alt="'.$alt.'" class="wp-image-7" style="width:'.$width.'px"/></a>';

        return [
            'in a paragraph' => [
                '<p><span typeof="mw:File"><a href="/File:Map_One.png" class="mw-file-description"><img src="https://files.test/a/ab/Map_One.png" width="600" class="mw-file-element"/></a></span></p>',
                '<figure class="wp-block-image size-full is-resized">'.$img(600).'</figure>',
            ],
            'current thumbnail' => [
                '<figure class="mw-halign-right" typeof="mw:File/Thumb"><a href="/File:Map_One.png" class="mw-file-description"><img alt="A map" src="x" width="180"/></a><figcaption>The <b>map</b></figcaption></figure>',
                '<figure class="wp-block-image alignright size-full is-resized">'.$img(180, 'A map').'<figcaption class="wp-element-caption">The <b>map</b></figcaption></figure>',
            ],
            'legacy thumbnail' => [
                '<div class="thumb tright"><div class="thumbinner"><a href="/File:Map_One.png" class="image"><img alt="A map" src="x" width="180"/></a><div class="thumbcaption"><div class="magnify"><a href="/File:Map_One.png"></a></div>The <b>map</b></div></div></div>',
                '<figure class="wp-block-image alignright size-full is-resized">'.$img(180, 'A map').'<figcaption class="wp-element-caption">The <b>map</b></figcaption></figure>',
            ],
            'thumbnail the wiki failed to make' => [
                '<p><span typeof="mw:Error mw:File"><a href="/File:Map_One.png"><span class="mw-file-element mw-broken-media" data-width="600">Error creating thumbnail</span></a></span></p>',
                '<figure class="wp-block-image size-full is-resized">'.$img(600).'</figure>',
            ],
        ];
    }

    public function test_image_without_a_file_link_is_found_by_its_address(): void
    {
        $page = $this->convert('<p>See <img src="/w/images/thumb/a/ab/Map_One.png/180px-Map_One.png" width="180"/></p>');

        $this->assertStringContainsString('<img src="https://new.test/map-one.png" alt="" class="wp-image-7" style="width:180px">', $page->content);
    }

    public function test_file_links_point_at_the_file(): void
    {
        $page = $this->convert('<div class="file-download"><p><a href="/File:Cards.pdf">Cards</a> <a href="https://wiki.test/w/images/c/cd/Cards.pdf">direct</a></p></div>');

        $this->assertSame(['core/paragraph'], $this->names($page));
        $this->assertStringContainsString('<a href="https://new.test/cards.pdf">Cards</a> <a href="https://new.test/cards.pdf">direct</a>', $page->content);
    }

    public function test_missing_files_are_reported_and_named(): void
    {
        $page = $this->convert('<p><span typeof="mw:Error mw:File"><a href="/File:Gone.png"><span class="mw-broken-media">Gone label</span></a></span> and <a href="/File:Lost.pdf">lost</a> and <span typeof="mw:File"><a href="/File:Away.png"><img src="x" alt=""/></a></span></p>');

        $this->assertEqualsCanonicalizing(['Gone.png', 'Lost.pdf', 'Away.png'], $page->missingFiles);
        $this->assertStringContainsString('<p>Gone label and lost and Away.png</p>', $page->content);
    }

    public function test_never_uploaded_file_is_reported_by_name(): void
    {
        $page = $this->convert('<p><span typeof="mw:Error mw:File"><a href="/w/index.php?title=Special:Upload&amp;wpDestFile=Never_Sent.jpg" class="new"><span class="mw-broken-media">World Type</span></a></span></p>');

        $this->assertSame(['Never_Sent.jpg'], $page->missingFiles);
        $this->assertSame([], $page->deadLinks);
        $this->assertStringContainsString('<p>World Type</p>', $page->content);
    }

    /** @dataProvider fixtures */
    public function test_no_visible_text_is_lost(string $name): void
    {
        $html = $this->fixture($name);
        $page = $this->convert($html);
        $text = static fn (string $html): string => preg_replace('/\s+/u', '', html_entity_decode(wp_strip_all_tags($html)));

        $before = preg_replace(['~<div id="toc".*?</div>~s', '~<span class="mw-editsection">.*?</span>~'], '', $html);
        $this->assertSame($text($before), $text($page->content));
        $this->assertSame([], $page->missingFiles);
    }

    /** @return array<string, array{0: string}> */
    public function fixtures(): array
    {
        return ['current' => ['current'], 'legacy' => ['legacy']];
    }

    public function test_current_fixture_block_order(): void
    {
        $this->assertSame([
            'core/html', 'core/paragraph', 'core/heading', 'core/list', 'core/table', 'core/separator', 'core/html', 'core/paragraph',
        ], $this->names($this->convert($this->fixture('current'))));
    }

    /** @dataProvider crowdedThumbnails */
    public function test_thumbnails_with_more_than_one_image_are_kept_whole(string $html, string $kept): void
    {
        $page = $this->convert($html);

        $this->assertSame(['core/html'], $this->names($page));
        $this->assertStringContainsString($kept, $page->content);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public function crowdedThumbnails(): array
    {
        $image = '<a href="/File:Map_One.png" class="image"><img alt="%s" src="x" width="10"/></a>';

        return [
            'two images' => ['<div class="thumb tmulti">'.sprintf($image, 'first').sprintf($image, 'second').'</div>', 'alt="second"'],
            'other text' => ['<div class="thumb"><p>important</p>'.sprintf($image, 'first').'</div>', 'important'],
        ];
    }

    /** @dataProvider numberedLists */
    public function test_special_numbering_is_kept(string $html): void
    {
        $page = $this->convert($html);

        $this->assertSame(['core/html'], $this->names($page));
        $this->assertStringContainsString($html, $page->content);
    }

    /** @return array<int, string[]> */
    public function numberedLists(): array
    {
        return [['<ol type="a"><li>x</li></ol>'], ['<ol reversed><li>x</li></ol>'], ['<ol start="0"><li>x</li></ol>'], ['<ol><li value="4">x</li></ol>']];
    }

    public function test_block_markup_hidden_in_an_attribute_stays_text(): void
    {
        $page = $this->convert('<p><span title="&lt;!-- wp:latest-posts /--&gt;">a</span></p><div class="odd" title="&lt;!-- wp:latest-posts /--&gt;">b</div>');

        $this->assertSame(['core/paragraph', 'core/html'], $this->names($page));
        $this->assertStringNotContainsString('<!-- wp:latest-posts', $page->content);
    }

    public function test_scripts_in_attributes_are_removed(): void
    {
        $page = $this->convert('<p><a href="javascript:alert(1)">a</a> <span onclick="x()" style="color:red">b</span></p>');

        $this->assertStringContainsString('<p>a <span style="color:red">b</span></p>', $page->content);
    }

    public function test_image_links_survive_when_the_site_uses_the_wikis_own_domain(): void
    {
        $page = (new PageConverter(
            static fn (string $title, string $fragment): ?string => null,
            static fn (string $name): array => ['id' => 7, 'url' => 'https://wiki.test/wp-content/uploads/map.png'],
            'wiki.test'
        ))->convert('<p><span typeof="mw:File"><a href="/File:Map.png"><img src="x"/></a></span></p>');

        $this->assertSame([], $page->deadLinks);
        $this->assertStringContainsString('<a href="https://wiki.test/wp-content/uploads/map.png"><img', $page->content);
    }

    public function test_elements_wordpress_will_remove_are_reported(): void
    {
        $page = $this->convert('<p>a</p><div><iframe src="https://video.test/"></iframe><iframe src="x"></iframe></div>');

        $this->assertSame(['iframe'], $page->removedElements);
        $this->assertSame([], $this->convert('<p>a</p>')->removedElements);
    }

    /** @dataProvider pageLinks */
    public function test_finds_links_to_pages(string $html, array $expected): void
    {
        $converter = new PageConverter(static fn (): ?string => null, static fn (): ?array => null, 'wiki.test');

        $this->assertSame($expected, $converter->pageLinks($html));
    }

    /** @return array<string, array{0: string, 1: list<array{title: string, leads: bool}>}> */
    public function pageLinks(): array
    {
        $lead = static fn (string $title): array => ['title' => $title, 'leads' => true];

        return [
            'list' => ['<ul><li><a href="/A_One">A</a> - about</li><li> <b><a href="/B">B</a></b></li></ul>', [$lead('A One'), $lead('B')]],
            'sentence' => ['<p>See <a href="/A">A</a></p>', [['title' => 'A', 'leads' => false]]],
            'table and lines' => ['<table><tr><td><a href="/A">A</a></td><th><a href="/B">B</a></th></tr></table><p>x<br/><a href="/C">C</a></p>', [$lead('A'), $lead('B'), $lead('C')]],
            'after a closed block' => ['<div><p>Intro</p><a href="/A">A</a></div>', [$lead('A')]],
            'not pages' => ['<p><a href="https://x.test/A">x</a><a href="/File:A.png">f</a><a href="#s">s</a><a class="new" href="/N">n</a><a href="https://wiki.test/">w</a></p><div id="toc"><a href="/T">t</a></div>', []],
        ];
    }
}
