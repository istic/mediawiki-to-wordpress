<?php

namespace Ludoistic\WikiImport;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;

/**
 * Turns the HTML MediaWiki renders for a page into standard editor blocks.
 *
 * Handles both current output and the older heading and thumbnail markup.
 * Anything without a clean block equivalent is kept as a Custom HTML block.
 */
class PageConverter
{
    private const INLINE = ['a', 'abbr', 'b', 'bdi', 'big', 'br', 'cite', 'code', 'del', 'em', 'i', 'img', 'ins', 'kbd', 'mark', 'q', 's', 'samp', 'small', 'span', 'strike', 'strong', 'sub', 'sup', 'tt', 'u', 'var', 'wbr'];

    private const FURNITURE = [
        '//comment()', '//script', '//style', '//*[@id="toc"]',
        '//*[contains(concat(" ", @class, " "), " mw-editsection ")]',
        '//*[contains(concat(" ", @class, " "), " magnify ")]',
        '//*[contains(concat(" ", @class, " "), " mw-empty-elt ")]',
    ];

    /** @var callable(string, string): ?string */
    private $pageUrl;

    /** @var callable(string): ?array{id: int, url: string} */
    private $media;

    private DOMDocument $document;

    /** @var array<string, true> */
    private array $deadLinks = [];

    /** @var array<string, true> */
    private array $missingFiles = [];

    private int $customHtmlBlocks = 0;

    /** @var DOMElement[] Image links that already have their new address, which may be on the wiki's own domain. */
    private array $finishedLinks = [];

    /**
     * @param  callable(string, string): ?string  $pageUrl  Page title and section to new address.
     * @param  callable(string): ?array{id: int, url: string}  $media  File name to attachment.
     */
    public function __construct(callable $pageUrl, callable $media, private string $wikiHost)
    {
        $this->pageUrl = $pageUrl;
        $this->media = $media;
    }

    public function convert(string $html): ConvertedPage
    {
        $this->deadLinks = [];
        $this->missingFiles = [];
        $this->customHtmlBlocks = 0;
        $this->finishedLinks = [];

        $this->load($html);
        foreach ($this->find('//span[contains(concat(" ", @class, " "), " mw-headline ")]') as $headline) {
            if ($headline->parentNode instanceof DOMElement) {
                $headline->parentNode->setAttribute('id', $headline->getAttribute('id'));
            }
            $this->unwrap($headline);
        }

        $names = array_map(static fn (DOMNode $node): string => $node->nodeName, $this->find('//body//*'));
        $removed = array_values(array_unique(array_diff($names, array_keys(wp_kses_allowed_html('post')))));

        $this->removeScripts();
        $this->rewriteImages();
        $this->rewriteLinks();

        $body = $this->document->getElementsByTagName('body')->item(0);

        return new ConvertedPage(
            implode("\n\n", $body ? $this->blocks($body) : []),
            array_map('strval', array_keys($this->deadLinks)),
            array_map('strval', array_keys($this->missingFiles)),
            $this->customHtmlBlocks,
            $removed,
        );
    }

    /**
     * The links to other pages, in order.
     *
     * @return list<array{title: string, leads: bool}> A link leads if it starts a list entry, cell or line, as in an index.
     */
    public function pageLinks(string $html): array
    {
        $this->load($html);
        $links = [];
        $atStart = true;
        $walk = function (DOMNode $parent) use (&$walk, &$links, &$atStart): void {
            foreach ($parent->childNodes as $node) {
                if ($node instanceof DOMText) {
                    $atStart = $atStart && trim($node->data, " \t\r\n\u{A0}:•*–-") === '';

                    continue;
                }
                $breaksLine = $node->nodeName === 'br' || ! in_array($node->nodeName, self::INLINE, true);
                $atStart = $atStart || $breaksLine;
                $target = $node->nodeName === 'a' && ! $this->hasClass($node, 'new') ? $this->wikiTarget($node->getAttribute('href')) : null;
                if (($target['title'] ?? '') !== '') {
                    $links[] = ['title' => $target['title'], 'leads' => $atStart];
                }
                $walk($node);
                $atStart = $atStart || $breaksLine;
            }
        };
        foreach ($this->find('//body') as $body) {
            $walk($body);
        }

        return $links;
    }

    private function load(string $html): void
    {
        $this->document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $this->document->loadHTML('<?xml encoding="utf-8"?><html><body>'.$html.'</body></html>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        foreach (self::FURNITURE as $path) {
            foreach ($this->find($path) as $node) {
                $node->parentNode?->removeChild($node);
            }
        }
    }

    /** @return DOMNode[] */
    private function find(string $path, ?DOMNode $within = null): array
    {
        return iterator_to_array((new DOMXPath($this->document))->query($path, $within), false);
    }

    private function hasClass(DOMNode $node, string $class): bool
    {
        return $node instanceof DOMElement && in_array($class, preg_split('/\s+/', $node->getAttribute('class')), true);
    }

    private function unwrap(DOMNode $node): void
    {
        while ($node->firstChild) {
            $node->parentNode->insertBefore($node->firstChild, $node);
        }
        $node->parentNode->removeChild($node);
    }

    /** Tidies away what would otherwise leave dead links behind. PageImporter does the real filtering. */
    private function removeScripts(): void
    {
        foreach ($this->find('//@*') as $attribute) {
            $isHandler = str_starts_with(strtolower($attribute->nodeName), 'on');
            $isUnsafeAddress = in_array($attribute->nodeName, ['href', 'src', 'action', 'formaction'], true)
                && preg_match('/^[\s\x00-\x20]*([a-z][a-z0-9+.\-]*):/i', $attribute->nodeValue, $match)
                && ! in_array(strtolower($match[1]), wp_allowed_protocols(), true);
            if ($isHandler || $isUnsafeAddress) {
                $attribute->ownerElement->removeAttributeNode($attribute);
            }
        }
    }

    private function rewriteImages(): void
    {
        foreach ($this->find('//img | //*[contains(concat(" ", @class, " "), " mw-broken-media ")]') as $image) {
            $link = $image->parentNode instanceof DOMElement && $image->parentNode->nodeName === 'a' ? $image->parentNode : null;
            $linkTarget = $link ? $this->wikiTarget($link->getAttribute('href')) : null;
            $linksToItsFile = isset($linkTarget['file']);
            $source = $image->getAttribute('src');
            $isLocal = $linksToItsFile || $image->nodeName !== 'img' || isset($this->wikiTarget($source)['file']);
            if (! $isLocal) {
                continue;
            }

            $file = $linkTarget['file'] ?? $this->fileFromAddress($source);
            $media = ($this->media)($file);
            $outer = $linksToItsFile ? $link : $image;

            if ($media === null) {
                $this->missingFiles[$file] = true;
                $label = $image->nodeName === 'img' ? $image->getAttribute('alt') : $image->textContent;
                $outer->parentNode->replaceChild($this->document->createTextNode($label !== '' ? $label : $file), $outer);

                continue;
            }

            $replacement = $this->document->createElement('img');
            $replacement->setAttribute('src', $media['url']);
            $replacement->setAttribute('alt', $image->getAttribute('alt'));
            $replacement->setAttribute('class', 'wp-image-'.$media['id']);
            $width = (int) ($image->getAttribute('width') ?: $image->getAttribute('data-width'));
            if ($width > 0) {
                $replacement->setAttribute('style', "width:{$width}px");
            }
            $image->parentNode->replaceChild($replacement, $image);
            if ($linksToItsFile) {
                $this->setOnlyHref($link, $media['url']);
                $this->finishedLinks[] = $link;
            }
        }

        foreach ($this->find('//span[starts-with(@typeof, "mw:")]') as $wrapper) {
            $this->unwrap($wrapper);
        }
    }

    private function rewriteLinks(): void
    {
        foreach ($this->find('//a') as $link) {
            if (in_array($link, $this->finishedLinks, true)) {
                continue;
            }
            $href = $link->getAttribute('href');
            $target = $this->wikiTarget($href);

            if ($href === '') {
                $this->unwrap($link);
            } elseif ($target === null) {
                $this->setOnlyHref($link, $href);
            } elseif (isset($target['file'])) {
                $media = ($this->media)($target['file']);
                if ($media === null) {
                    $this->missingFiles[$target['file']] = true;
                    $this->unwrap($link);
                } else {
                    $this->setOnlyHref($link, $media['url']);
                }
            } else {
                $url = $this->hasClass($link, 'new') ? null : ($this->pageUrl)($target['title'], $target['fragment']);
                if ($url === null) {
                    $this->deadLinks[$target['title']] = true;
                    $this->unwrap($link);
                } else {
                    $this->setOnlyHref($link, $url);
                }
            }
        }
    }

    private function setOnlyHref(DOMElement $link, string $href): void
    {
        foreach (iterator_to_array($link->attributes, false) as $attribute) {
            $link->removeAttribute($attribute->name);
        }
        if ($href !== '') {
            $link->setAttribute('href', $href);
        }
    }

    /**
     * Works out what an address on the wiki refers to; null if it isn't on the wiki. An empty title is the front page.
     *
     * @return array{file: string}|array{title: string, fragment: string}|null
     */
    private function wikiTarget(string $href): ?array
    {
        $parts = parse_url($href);
        if ($parts === false || str_starts_with($href, '#')) {
            return null;
        }
        if (isset($parts['scheme']) && ! in_array($parts['scheme'], ['http', 'https'], true)) {
            return null;
        }
        if (isset($parts['host']) && strcasecmp($parts['host'], $this->wikiHost) !== 0) {
            return null;
        }
        $path = rawurldecode($parts['path'] ?? '');
        if ($path === '' && ! isset($parts['host'])) {
            return null;
        }
        if (str_contains($path, '/images/')) {
            return ['file' => $this->fileFromAddress($href)];
        }

        parse_str($parts['query'] ?? '', $query);
        if (is_string($query['wpDestFile'] ?? null)) {
            return ['file' => $query['wpDestFile']];
        }
        $title = is_string($query['title'] ?? null) ? $query['title'] : ltrim($path, '/');
        $title = str_replace('_', ' ', $title);
        if (preg_match('/^(?:File|Image|Media):(.+)$/i', $title, $match)) {
            return ['file' => str_replace(' ', '_', trim($match[1]))];
        }

        return ['title' => $title, 'fragment' => rawurldecode($parts['fragment'] ?? '')];
    }

    /** Original file name for an image address, whether full size or a thumbnail. */
    private function fileFromAddress(string $address): string
    {
        $path = rawurldecode((string) parse_url($address, PHP_URL_PATH));
        if (preg_match('~/thumb/\w/\w\w/([^/]+)/[^/]+$~', $path, $match)) {
            return $match[1];
        }

        return basename($path);
    }

    /** @return string[] */
    private function blocks(DOMNode $parent): array
    {
        $blocks = [];
        $loose = [];
        $flush = function () use (&$blocks, &$loose): void {
            array_push($blocks, ...$this->paragraph($loose));
            $loose = [];
        };

        foreach (iterator_to_array($parent->childNodes, false) as $node) {
            if ($node instanceof DOMText || in_array($node->nodeName, self::INLINE, true)) {
                $loose[] = $node;

                continue;
            }
            $flush();
            array_push($blocks, ...$this->block($node));
        }
        $flush();

        return $blocks;
    }

    /** @return string[] */
    private function block(DOMNode $node): array
    {
        if (! $node instanceof DOMElement) {
            return [];
        }

        switch ($node->nodeName) {
            case 'p':
                return $this->paragraph(iterator_to_array($node->childNodes, false));
            case 'h1':
            case 'h2':
            case 'h3':
            case 'h4':
            case 'h5':
            case 'h6':
                return [$this->heading($node)];
            case 'ul':
            case 'ol':
                return [$this->list($node) ?? $this->html($node)];
            case 'table':
                return [$this->table($node) ?? $this->html($node)];
            case 'hr':
                return [$this->comment('separator', [], '<hr class="wp-block-separator has-alpha-channel-opacity"/>')];
            case 'figure':
                return [$this->figure($node) ?? $this->html($node)];
            case 'div':
                if ($this->hasClass($node, 'thumb')) {
                    return [$this->figure($node) ?? $this->html($node)];
                }
                foreach (['mw-parser-output', 'mw-heading', 'file-download'] as $wrapper) {
                    if ($this->hasClass($node, $wrapper)) {
                        return $this->blocks($node);
                    }
                }
        }

        return [$this->html($node)];
    }

    /**
     * @param  DOMNode[]  $nodes
     * @return string[]
     */
    private function paragraph(array $nodes): array
    {
        $images = [];
        foreach ($nodes as $node) {
            if ($this->isBlank($node)) {
                continue;
            }
            $image = $this->loneImage($node);
            if ($image === null) {
                $content = $this->inline($nodes);

                return $content === '' ? [] : [$this->comment('paragraph', [], "<p>$content</p>")];
            }
            $images[] = $this->image($image, $node->nodeName === 'a' ? $node : null);
        }

        return $images;
    }

    private function isBlank(DOMNode $node): bool
    {
        return $node->nodeName === 'br' || ($node instanceof DOMText && trim($node->data, " \t\r\n") === '');
    }

    /** The imported image a node consists of, if it is nothing else. */
    private function loneImage(DOMNode $node): ?DOMElement
    {
        if ($node->nodeName === 'a' && $node->childNodes->length === 1) {
            $node = $node->firstChild;
        }

        return $node instanceof DOMElement && $node->nodeName === 'img' && str_starts_with($node->getAttribute('class'), 'wp-image-') ? $node : null;
    }

    private function image(DOMElement $image, ?DOMElement $link, string $align = '', string $caption = ''): string
    {
        $url = $image->getAttribute('src');
        $width = preg_match('/^width:(\d+px)$/', $image->getAttribute('style'), $match) ? $match[1] : null;
        $attributes = array_filter([
            'id' => (int) substr($image->getAttribute('class'), strlen('wp-image-')),
            'width' => $width,
            'sizeSlug' => 'full',
            'linkDestination' => $link === null ? 'none' : ($link->getAttribute('href') === $url ? 'media' : 'custom'),
            'align' => $align,
        ]);

        $html = sprintf(
            '<img src="%s" alt="%s" class="%s"%s/>',
            esc_url($url),
            esc_attr($image->getAttribute('alt')),
            esc_attr($image->getAttribute('class')),
            $width === null ? '' : " style=\"width:$width\""
        );
        if ($link !== null) {
            $html = '<a href="'.esc_url($link->getAttribute('href')).'">'.$html.'</a>';
        }
        if ($caption !== '') {
            $html .= '<figcaption class="wp-element-caption">'.$caption.'</figcaption>';
        }
        $class = 'wp-block-image'.($align === '' ? '' : " align$align").' size-full'.($width === null ? '' : ' is-resized');

        return $this->comment('image', $attributes, "<figure class=\"$class\">$html</figure>");
    }

    /** Current (figure) and legacy (div.thumb) framed images. */
    private function figure(DOMElement $figure): ?string
    {
        $images = $this->find('.//img', $figure);
        $image = $images[0] ?? null;
        if (count($images) !== 1 || $this->loneImage($image) === null) {
            return null;
        }
        $caption = $this->find('.//figcaption | .//div[contains(@class, "thumbcaption")]', $figure)[0] ?? null;
        if (trim($figure->textContent) !== trim($caption->textContent ?? '')) {
            return null;
        }
        $align = match (true) {
            $this->hasClass($figure, 'mw-halign-right'), $this->hasClass($figure, 'tright') => 'right',
            $this->hasClass($figure, 'mw-halign-left'), $this->hasClass($figure, 'tleft') => 'left',
            $this->hasClass($figure, 'mw-halign-center'), $this->hasClass($figure, 'tnone') => 'center',
            default => '',
        };
        $link = $image->parentNode instanceof DOMElement && $image->parentNode->nodeName === 'a' ? $image->parentNode : null;

        return $this->image($image, $link, $align, $caption ? $this->inline(iterator_to_array($caption->childNodes, false)) : '');
    }

    private function heading(DOMElement $heading): string
    {
        $level = (int) $heading->nodeName[1];
        $id = $heading->getAttribute('id');

        return $this->comment(
            'heading',
            $level === 2 ? [] : ['level' => $level],
            sprintf(
                '<h%1$d class="wp-block-heading"%2$s>%3$s</h%1$d>',
                $level,
                $id === '' ? '' : ' id="'.esc_attr($id).'"',
                $this->inline(iterator_to_array($heading->childNodes, false))
            )
        );
    }

    /** Null if an item holds something a list block can't. */
    private function list(DOMElement $list): ?string
    {
        $hasSpecialNumbering = $list->hasAttribute('type') || $list->hasAttribute('reversed') || $list->getAttribute('start') === '0';
        if ($hasSpecialNumbering || $this->find('./li[@value]', $list) !== []) {
            return null;
        }

        $items = [];
        foreach ($list->childNodes as $item) {
            if ($this->isBlank($item)) {
                continue;
            }
            if ($item->nodeName !== 'li') {
                return null;
            }

            $text = [];
            $nested = [];
            foreach ($item->childNodes as $child) {
                if (in_array($child->nodeName, ['ul', 'ol'], true)) {
                    $block = $this->list($child);
                    if ($block === null) {
                        return null;
                    }
                    $nested[] = $block;
                } elseif ($nested !== [] && ! $this->isBlank($child)) {
                    return null;
                } elseif ($child instanceof DOMText || in_array($child->nodeName, self::INLINE, true)) {
                    $text[] = $child;
                } else {
                    return null;
                }
            }
            $items[] = $this->comment('list-item', [], '<li>'.$this->inline($text).implode('', $nested).'</li>');
        }

        $tag = $list->nodeName;
        $start = $tag === 'ol' ? (int) $list->getAttribute('start') : 0;

        return $this->comment(
            'list',
            array_filter(['ordered' => $tag === 'ol', 'start' => $start]),
            "<$tag".($start === 0 ? '' : " start=\"$start\"").' class="wp-block-list">'.implode("\n\n", $items)."</$tag>"
        );
    }

    /** Null if a cell holds something a table block can't. */
    private function table(DOMElement $table): ?string
    {
        $sections = ['thead' => '', 'tbody' => ''];
        $caption = '';
        foreach ($this->find('./caption', $table) as $node) {
            $caption .= $this->inline(iterator_to_array($node->childNodes, false));
        }

        foreach ($this->find('./tr | ./thead/tr | ./tbody/tr | ./tfoot/tr', $table) as $row) {
            $cells = '';
            $isHeader = true;
            foreach ($this->find('./td | ./th', $row) as $cell) {
                foreach ($cell->childNodes as $child) {
                    if (! $child instanceof DOMText && ! in_array($child->nodeName, self::INLINE, true)) {
                        return null;
                    }
                }
                $isHeader = $isHeader && $cell->nodeName === 'th';
                $cells .= $this->cell($cell);
            }
            if ($cells !== '') {
                $sections[$isHeader && $sections['tbody'] === '' ? 'thead' : 'tbody'] .= "<tr>$cells</tr>";
            }
        }

        $html = '';
        foreach ($sections as $tag => $rows) {
            $html .= $rows === '' ? '' : "<$tag>$rows</$tag>";
        }
        if ($html === '') {
            return null;
        }

        $align = preg_match('/float:\s*(left|right)/', $table->getAttribute('style'), $match) ? $match[1] : '';

        return $this->comment(
            'table',
            ['hasFixedLayout' => false] + array_filter(['align' => $align]),
            '<figure class="wp-block-table'.($align === '' ? '' : " align$align").'"><table>'.$html.'</table>'
                .($caption === '' ? '' : '<figcaption class="wp-element-caption">'.$caption.'</figcaption>').'</figure>'
        );
    }

    private function cell(DOMElement $cell): string
    {
        $attributes = '';
        if (preg_match('/text-align:\s*(left|center|right)/', $cell->getAttribute('style'), $match)) {
            $attributes .= " class=\"has-text-align-{$match[1]}\" data-align=\"{$match[1]}\"";
        }
        foreach (['colspan', 'rowspan'] as $name) {
            if ((int) $cell->getAttribute($name) > 1) {
                $attributes .= sprintf(' %s="%d"', $name, (int) $cell->getAttribute($name));
            }
        }

        return "<{$cell->nodeName}$attributes>".$this->inline(iterator_to_array($cell->childNodes, false))."</{$cell->nodeName}>";
    }

    private function html(DOMElement $node): string
    {
        $this->customHtmlBlocks++;

        return $this->comment('html', [], $this->markup($node));
    }

    /** Comments are already gone, so any left is attribute text that would be read as a block. */
    private function markup(DOMNode $node): string
    {
        return str_replace('<!--', '&lt;!--', (string) $this->document->saveHTML($node));
    }

    /** @param  DOMNode[]  $nodes */
    private function inline(array $nodes): string
    {
        $html = implode('', array_map(fn (DOMNode $node): string => $this->markup($node), $nodes));
        $html = preg_replace('/[ \t\r\n]+/', ' ', $html);

        return preg_replace('/^(?:\s|<br>)+|(?:\s|<br>)+$/', '', $html);
    }

    /** @param  array<string, mixed>  $attributes */
    private function comment(string $name, array $attributes, string $content): string
    {
        return get_comment_delimited_block_content("core/$name", $attributes, "\n$content\n");
    }
}
