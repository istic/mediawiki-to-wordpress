<?php

namespace Ludoistic\WikiImport;

use WP_Post;

/**
 * Saves wiki pages as WordPress pages, without overwriting edits made in WordPress.
 */
class PageImporter
{
    public const WIKI_ID = '_wiki_page_id';

    /** Fingerprint of what the importer last produced. */
    private const SOURCE_HASH = '_wiki_source_hash';

    /** Fingerprint of what WordPress stored for it. */
    private const SAVED_HASH = '_wiki_saved_hash';

    public function __construct(private int $authorId) {}

    public function find(int $wikiId): ?int
    {
        $ids = get_posts([
            'post_type' => 'page',
            'post_status' => ['publish', 'draft', 'pending', 'private', 'future', 'trash'],
            'meta_key' => self::WIKI_ID,
            'meta_value' => (string) $wikiId,
            'fields' => 'ids',
            'numberposts' => 1,
        ]);

        return $ids[0] ?? null;
    }

    /** @return array<int, int> Wiki page ID => page ID, for every imported page. */
    public function all(): array
    {
        $ids = get_posts([
            'post_type' => 'page',
            'post_status' => ['publish', 'draft', 'pending', 'private', 'future'],
            'meta_key' => self::WIKI_ID,
            'fields' => 'ids',
            'numberposts' => -1,
        ]);
        $pages = [];
        foreach ($ids as $id) {
            $pages[(int) get_post_meta($id, self::WIKI_ID, true)] = $id;
        }

        return $pages;
    }

    /** Finds the page, or creates an empty draft holding its address. */
    public function ensureShell(int $wikiId, string $title): int
    {
        $id = $this->find($wikiId);
        if ($id !== null) {
            return $id;
        }

        $id = wp_insert_post(wp_slash([
            'post_type' => 'page',
            'post_status' => 'draft',
            'post_title' => $title,
            'post_name' => sanitize_title($title),
            'post_author' => $this->authorId,
            'meta_input' => [self::WIKI_ID => $wikiId],
        ]), true);
        if (is_wp_error($id)) {
            throw new WikiException("Could not create \"$title\": ".$id->get_error_message());
        }

        return $id;
    }

    /** @return string One of created, updated, unchanged, kept (edited in WordPress), conflict (edited in both). */
    public function save(int $postId, string $title, string $content, bool $overwrite = false): string
    {
        $post = get_post($postId);
        $savedHash = get_post_meta($postId, self::SAVED_HASH, true);
        $sourceHash = $this->hash($title, $content);
        $sourceChanged = $sourceHash !== get_post_meta($postId, self::SOURCE_HASH, true);
        $isNew = $savedHash === '';
        $edited = $post->post_status === 'trash' || (! $isNew && $savedHash !== $this->hashOf($post));

        if (! $overwrite) {
            if ($edited) {
                return $sourceChanged ? 'conflict' : 'kept';
            }
            if (! $sourceChanged) {
                return 'unchanged';
            }
        }

        $update = ['ID' => $postId, 'post_title' => $title, 'post_content' => $content];
        if ($isNew || $post->post_status === 'trash') {
            $update['post_status'] = 'publish';
        }

        $filtered = has_filter('content_save_pre', 'wp_filter_post_kses') !== false;
        kses_remove_filters();
        try {
            $result = wp_update_post(wp_slash($update), true);
        } finally {
            if ($filtered) {
                kses_init_filters();
            }
        }
        if (is_wp_error($result)) {
            throw new WikiException("Could not save \"$title\": ".$result->get_error_message());
        }

        update_post_meta($postId, self::SOURCE_HASH, $sourceHash);
        update_post_meta($postId, self::SAVED_HASH, $this->hashOf(get_post($postId)));

        return $isNew ? 'created' : 'updated';
    }

    private function hashOf(WP_Post $post): string
    {
        return $this->hash($post->post_title, $post->post_content);
    }

    /** Ignores the site's own address, so that moving to a new domain doesn't look like an edit. */
    private function hash(string $title, string $content): string
    {
        return md5($title."\n".str_replace(home_url(), '{home}', $content));
    }
}
