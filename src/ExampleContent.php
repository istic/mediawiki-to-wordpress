<?php

namespace Ludoistic\WikiImport;

use WP_Site;

/**
 * Clears out the example post and page WordPress adds to a new subsite.
 */
class ExampleContent
{
    /** WordPress announces a new site while still on the current one, so switch first. */
    public static function remove(WP_Site $site): void
    {
        switch_to_blog((int) $site->blog_id);
        wp_delete_post(1, true);
        wp_delete_post(2, true);
        restore_current_blog();
    }
}
