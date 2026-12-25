<?php

namespace Ludoistic\WikiImport;

use WP_Error;

/**
 * Copies wiki files into the media library, once each.
 */
class MediaImporter
{
    private const FILE_NAME = '_wiki_file_name';

    private const SHA1 = '_wiki_file_sha1';

    public function __construct(private int $authorId)
    {
        require_once ABSPATH.'wp-admin/includes/file.php';
        require_once ABSPATH.'wp-admin/includes/image.php';
        require_once ABSPATH.'wp-admin/includes/media.php';
    }

    /** @param  array{name: string, url: string, mime: string, sha1: string}  $file */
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
            [
                'post_author' => $this->authorId,
                // Attachments and pages share addresses, so keep "Map.png" from taking "/map/".
                'post_name' => 'wiki-file-'.sanitize_title($file['name']),
                'meta_input' => wp_slash([self::FILE_NAME => $this->key($file['name']), self::SHA1 => $file['sha1']]),
            ]
        );
        remove_filter('big_image_size_threshold', '__return_false');
        if (is_file($download)) {
            unlink($download);
        }

        return $id;
    }

    /**
     * Brings an imported file up to date with the wiki, unless it was replaced in WordPress.
     *
     * @param  array{name: string, url: string, mime: string, sha1: string}  $file
     * @return string|WP_Error One of unchanged, updated, conflict.
     */
    public function refresh(array $file): string|WP_Error
    {
        $id = $this->find($file['name'])['id'];
        $savedSha1 = get_post_meta($id, self::SHA1, true);
        if ($savedSha1 === $file['sha1']) {
            return 'unchanged';
        }
        $path = wp_get_original_image_path($id) ?: get_attached_file($id);
        if (is_file($path) && sha1_file($path) !== $savedSha1) {
            return 'conflict';
        }

        $download = download_url($file['url']);
        if (is_wp_error($download)) {
            return $download;
        }
        $name = basename($path);
        $type = wp_check_filetype_and_ext($download, $name);
        if (! $type['ext'] || ! $type['type'] || $type['proper_filename']) {
            unlink($download);

            return new WP_Error('wiki_file_wrong_type', "The new version of $name isn't the type of file its name says, or that type isn't allowed");
        }
        $copied = copy($download, $path);
        unlink($download);
        if (! $copied) {
            return new WP_Error('wiki_file_not_saved', "Could not write to $path");
        }

        add_filter('big_image_size_threshold', '__return_false');
        wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $path));
        remove_filter('big_image_size_threshold', '__return_false');
        update_post_meta($id, self::SHA1, $file['sha1']);

        return 'updated';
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
