<?php

namespace Ludoistic\WikiImport\Tests;

use Ludoistic\WikiImport\WikiClient;
use Ludoistic\WikiImport\WikiException;

/** A small in-memory wiki. */
class FakeWiki extends WikiClient
{
    /** @var array<string, string> Title => HTML */
    public array $html = [
        'Main Page' => '<p>Welcome to <a href="/Vallum">Vallum</a></p>',
        'Vallum' => '<p><span typeof="mw:File"><a href="/File:Vallum.png"><img src="x" width="50"/></a></span></p><p>See <a href="/Old_Name">old</a> and <a href="/Nowhere">nowhere</a></p>',
        'Combat and Injury' => '<h3 id="Bleeding">Bleeding</h3><p>Ow</p>',
    ];

    /** @var array<string, array{to: string, fragment: string}> */
    public array $redirects = [
        'Old Name' => ['to' => 'Combat and Injury', 'fragment' => 'Bleeding'],
        'Dead End' => ['to' => 'Nowhere', 'fragment' => ''],
    ];

    /** @var string[] */
    public array $files = ['Vallum.png', 'Spare.png'];

    /** @var string[] */
    public array $broken = [];

    public string $sidebar = "Rules,\n* Combat and Injury\n* Gone";

    public string $sha1 = '';

    public string $articlePath = '/$1';

    public function __construct()
    {
        parent::__construct('https://wiki.test');
    }

    public function siteInfo(): array
    {
        $this->failIfBroken('siteinfo');

        return ['general' => ['sitename' => 'Test', 'mainpage' => 'Main Page', 'server' => 'https://wiki.test', 'articlepath' => $this->articlePath]];
    }

    public function pages(): array
    {
        $this->failIfBroken('pages');
        $ids = array_flip(['', 'Main Page', 'Vallum', 'Combat and Injury', 'Extra']);

        return array_map(static fn (string $title): array => ['id' => $ids[$title] ?? 100 + crc32($title) % 1000, 'title' => $title], array_keys($this->html));
    }

    public function redirects(): array
    {
        return $this->redirects;
    }

    public function files(): array
    {
        return array_map(fn (string $name): array => ['name' => $name, 'url' => "https://wiki.test/w/images/a/ab/$name", 'mime' => 'image/png', 'sha1' => $this->sha1], $this->files);
    }

    public function render(string $title): string
    {
        $this->failIfBroken($title);

        return $this->html[$title];
    }

    public function source(string $title): ?string
    {
        return $title === 'MediaWiki:Tweeki-navbar-left' ? $this->sidebar : null;
    }

    private function failIfBroken(string $what): void
    {
        if (in_array($what, $this->broken, true)) {
            throw new WikiException("$what is broken");
        }
    }
}
