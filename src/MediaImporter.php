<?php

namespace Ludoistic\WikiImport;

use WP_Error;

/**
 * Copies wiki files into the media library, once each.
 */
class MediaImporter
{
    private const FILE_NAME = '_wiki_file_name';

    public function __construct(private int $authorId)
    {
        require_once ABSPATH.'wp-admin/includes/file.php';
        require_once ABSPATH.'wp-admin/includes/image.php';
        require_once ABSPATH.'wp-admin/includes/media.php';
    }

    /** @param  array{name: string, url: string, mime: string}  $file */
    public function import(array $file): int|WP_Error
    {
        $existing = $this->find($file['name']);
        if ($existing !== null) {
            return $existing['id'];
        }

        $download = download_url($file['url']);
        if (is_wp_error($download)) {
            return $download;
        }

        add_filter('big_image_size_threshold', '__return_false');
        $id = media_handle_sideload(
            ['name' => $file['name'], 'tmp_name' => $download],
            0,
            null,
            ['post_author' => $this->authorId, 'meta_input' => [self::FILE_NAME => wp_slash($this->key($file['name']))]]
        );
        remove_filter('big_image_size_threshold', '__return_false');
        if (is_file($download)) {
            unlink($download);
        }

        return $id;
    }

    /** @return array{id: int, url: string}|null */
    public function find(string $fileName): ?array
    {
        if ($fileName === '') {
            return null;
        }
        $ids = get_posts([
            'post_type' => 'attachment',
            'post_status' => 'any',
            'meta_key' => self::FILE_NAME,
            'meta_value' => $this->key($fileName),
            'fields' => 'ids',
            'numberposts' => 1,
        ]);

        return $ids === [] ? null : ['id' => $ids[0], 'url' => (string) wp_get_attachment_url($ids[0])];
    }

    private function key(string $fileName): string
    {
        return str_replace(' ', '_', $fileName);
    }
}
