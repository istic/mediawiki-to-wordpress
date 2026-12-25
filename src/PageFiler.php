<?php

namespace Ludoistic\WikiImport;

/**
 * Files pages under their hub. Each page is only filed once, so its address
 * stays put and a move made in WordPress is respected.
 */
class PageFiler
{
    private const FILED = '_wiki_filed';

    public function canFile(int $postId): bool
    {
        $post = get_post($postId);

        return $post->post_status !== 'trash' && $post->post_parent === 0 && ! get_post_meta($postId, self::FILED, true);
    }

    public function file(int $postId, int $parentId, int $order): bool
    {
        $isLoop = in_array($postId, get_post_ancestors($parentId), true);
        if (! $this->canFile($postId) || $isLoop || get_post_status($parentId) === 'trash') {
            return false;
        }

        $result = WithoutFilters::run(static fn () => wp_update_post(['ID' => $postId, 'post_parent' => $parentId, 'menu_order' => $order], true));
        if (is_wp_error($result)) {
            throw new WikiException('Could not file "'.get_the_title($postId).'": '.$result->get_error_message());
        }
        update_post_meta($postId, self::FILED, '1');

        return true;
    }
}
