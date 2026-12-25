<?php

namespace Ludoistic\WikiImport;

class ConvertedPage
{
    /**
     * @param  string[]  $deadLinks  Titles linked to that have no page.
     * @param  string[]  $missingFiles
     */
    public function __construct(
        public readonly string $content,
        public readonly array $deadLinks,
        public readonly array $missingFiles,
        public readonly int $customHtmlBlocks,
    ) {}
}
