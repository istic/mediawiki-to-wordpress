<?php

namespace Ludoistic\WikiImport;

/**
 * Reads the wiki's menu, a list of headings with entries under them.
 */
class WikiMenu
{
    /** @return list<array{label: string, entries: string[]}> */
    public static function parse(string $wikitext): array
    {
        $groups = [];
        foreach (preg_split('/\R/', $wikitext) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if ($line[0] === '*' && $groups !== []) {
                $groups[array_key_last($groups)]['entries'][] = trim(ltrim($line, '*'));
            } else {
                $groups[] = ['label' => rtrim(ltrim($line, '* '), ', '), 'entries' => []];
            }
        }

        return $groups;
    }

    /** The page an entry links to. */
    public static function title(string $entry): string
    {
        return trim(explode('|', trim($entry, '[]'), 2)[0]);
    }

    /** @return array<string, string> Entry title => heading, or '' for an entry that stands alone. */
    public static function sections(string $wikitext): array
    {
        $sections = [];
        foreach (self::parse($wikitext) as $group) {
            foreach ($group['entries'] ?: [$group['label']] as $entry) {
                $sections[self::title($entry)] ??= $group['entries'] === [] ? '' : $group['label'];
            }
        }

        return $sections;
    }
}
