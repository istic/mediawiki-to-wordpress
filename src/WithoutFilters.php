<?php

namespace Ludoistic\WikiImport;

/**
 * Runs a save without WordPress's markup filters, which would re-encode titles
 * and change text the save isn't about. Filter anything from the wiki first.
 */
class WithoutFilters
{
    public static function run(callable $save): mixed
    {
        $filtered = has_filter('content_save_pre', 'wp_filter_post_kses') !== false;
        kses_remove_filters();
        try {
            return $save();
        } finally {
            if ($filtered) {
                kses_init_filters();
            }
        }
    }
}
