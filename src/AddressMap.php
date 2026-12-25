<?php

namespace Ludoistic\WikiImport;

/**
 * Where each old wiki address now lives on this subsite.
 *
 * Keys are wiki titles with underscores for spaces; files are "File:Name".
 */
class AddressMap
{
    private const OPTION = 'wiki_address_map';

    /** @return array<string, array{id: int, fragment: string}> */
    public function all(): array
    {
        return get_option(self::OPTION, []);
    }

    /** @param  array<string, array{id: int, fragment: string}>  $entries */
    public function save(array $entries): void
    {
        update_option(self::OPTION, $entries, false);
    }

    public function hasExactly(string $key): bool
    {
        return isset($this->all()[$key]);
    }

    /** @return array{id: int, fragment: string}|null */
    public function lookup(string $key): ?array
    {
        $entries = $this->all();
        if (isset($entries[$key])) {
            return $entries[$key];
        }

        $lower = mb_strtolower($key);
        foreach ($entries as $candidate => $entry) {
            if (mb_strtolower((string) $candidate) === $lower) {
                return $entry;
            }
        }

        return null;
    }
}
