<?php

namespace Ludoistic\WikiImport;

/**
 * What an import did, and what needs a person to look at it.
 */
class Report
{
    /** @var list<array{kind: string, subject: string, detail: string}> */
    private array $entries = [];

    public function add(string $kind, string $subject, string $detail = ''): void
    {
        $this->entries[] = ['kind' => $kind, 'subject' => $subject, 'detail' => $detail];
    }

    /** @return list<array{kind: string, subject: string, detail: string}> */
    public function entries(): array
    {
        return $this->entries;
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        return array_count_values(array_column($this->entries, 'kind'));
    }

    public function hasFailures(): bool
    {
        foreach ($this->entries as $entry) {
            if (str_starts_with($entry['kind'], 'failed')) {
                return true;
            }
        }

        return false;
    }

    public function writeCsv(string $path): void
    {
        $file = fopen($path, 'w');
        if ($file === false) {
            throw new WikiException("Could not write $path");
        }
        fputcsv($file, ['kind', 'subject', 'detail'], ',', '"', '');
        foreach ($this->entries as $entry) {
            fputcsv($file, array_map([$this, 'asText'], $entry), ',', '"', '');
        }
        fclose($file);
    }

    /** Stops spreadsheets treating wiki text as a formula. */
    private function asText(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }
}
