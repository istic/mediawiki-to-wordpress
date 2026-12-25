<?php

namespace Ludoistic\WikiImport;

use WP_CLI;

/**
 * Imports a MediaWiki site into a subsite.
 */
class ImportCommand
{
    /**
     * Imports a MediaWiki site into the subsite given by --url.
     *
     * Safe to run again: pages edited in WordPress are left alone.
     *
     * ## OPTIONS
     *
     * <wiki>
     * : The wiki's address, such as https://wiki.example.com
     *
     * [--dry-run]
     * : Report what would happen without changing anything.
     *
     * [--page=<title>]
     * : Import only this page.
     *
     * [--overwrite]
     * : With --page, replace the page even if it was edited in WordPress.
     *
     * [--author=<user>]
     * : Login, email or ID of the user who will own new pages. Defaults to the subsite's first administrator.
     *
     * ## EXAMPLES
     *
     *     wp ludoistic import-wiki https://wiki.example.com --url=game.example.com --dry-run
     *
     * @param  string[]  $arguments
     * @param  array<string, string|bool>  $options
     */
    public function __invoke(array $arguments, array $options): void
    {
        if (is_main_site()) {
            WP_CLI::error('Choose a subsite with --url. This command does not run on the main site.');
        }
        if (isset($options['overwrite']) && ! isset($options['page'])) {
            WP_CLI::error('--overwrite needs --page.');
        }

        try {
            $report = (new ImportRunner(new WikiClient($arguments[0]), $this->author($options['author'] ?? null), static function (int $done, int $total, string $what): void {
                WP_CLI::log("[$done/$total] $what");
            }))->run([
                'dry_run' => isset($options['dry-run']),
                'page' => $options['page'] ?? null,
                'overwrite' => isset($options['overwrite']),
            ]);
            $path = getcwd().'/wiki-import-'.gmdate('Y-m-d-His').'.csv';
            foreach ($report->counts() as $kind => $count) {
                WP_CLI::log("$kind: $count");
            }
            $report->writeCsv($path);
        } catch (WikiException $exception) {
            WP_CLI::error($exception->getMessage());
        }

        WP_CLI::log("Full report: $path");
        if ($report->hasFailures()) {
            WP_CLI::error('Some items failed. Run the command again to retry them.');
        }
        WP_CLI::success(isset($options['dry-run']) ? 'Dry run finished. Nothing was changed.' : 'Import finished.');
    }

    private function author(string|bool|null $user): int
    {
        if ($user !== null) {
            return (new WP_CLI\Fetchers\User)->get_check((string) $user)->ID;
        }
        $administrators = get_users(['role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'fields' => 'ID']);
        if ($administrators === []) {
            WP_CLI::error('This subsite has no administrator. Choose an owner for the pages with --author.');
        }

        return (int) $administrators[0];
    }
}
