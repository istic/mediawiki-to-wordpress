<?php

namespace Ludoistic\WikiImport\Tests;

use Ludoistic\WikiImport\MediaImporter;
use WP_Error;
use WP_UnitTestCase;

class MediaImporterTest extends WP_UnitTestCase
{
    private const FILE = ['name' => 'Map_One.png', 'url' => 'https://files.test/a/ab/Map_One.png', 'mime' => 'image/png'];

    private int $downloads = 0;

    private MediaImporter $importer;

    public function set_up(): void
    {
        parent::set_up();
        $this->importer = new MediaImporter(self::factory()->user->create());
    }

    public function tear_down(): void
    {
        $this->remove_added_uploads();
        parent::tear_down();
    }

    private function serve(int $status = 200, ?string $body = null): void
    {
        $body ??= base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        add_filter('pre_http_request', function ($pre, $args) use ($status, $body) {
            $this->downloads++;
            file_put_contents($args['filename'], $body);

            return ['headers' => [], 'cookies' => [], 'filename' => $args['filename'], 'response' => ['code' => $status, 'message' => 'Status'], 'body' => ''];
        }, 10, 2);
    }

    private function attachments(): int
    {
        return count(get_posts(['post_type' => 'attachment', 'post_status' => 'any', 'numberposts' => -1]));
    }

    public function test_imports_once(): void
    {
        $this->serve();
        $id = $this->importer->import(self::FILE);

        $this->assertIsInt($id);
        $this->assertSame($id, $this->importer->import(self::FILE));
        $this->assertSame(1, $this->downloads);
        $this->assertSame(1, $this->attachments());
        $this->assertStringEndsWith('Map_One.png', wp_get_attachment_url($id));
    }

    public function test_finds_by_name_with_spaces_or_underscores(): void
    {
        $this->serve();
        $id = $this->importer->import(self::FILE);
        $expected = ['id' => $id, 'url' => wp_get_attachment_url($id)];

        $this->assertSame($expected, $this->importer->find('Map_One.png'));
        $this->assertSame($expected, $this->importer->find('Map One.png'));
        $this->assertNull($this->importer->find('Other.png'));
        $this->assertNull($this->importer->find(''));
    }

    public function test_large_images_keep_their_original(): void
    {
        $this->assertFalse(has_filter('big_image_size_threshold', '__return_false'));
        $this->serve();
        $threshold = null;
        add_filter('big_image_size_threshold', static function ($value) use (&$threshold) {
            return $threshold = $value;
        }, 99);
        $this->importer->import(self::FILE);

        $this->assertFalse($threshold);
        $this->assertFalse(has_filter('big_image_size_threshold', '__return_false'));
    }

    public function test_failed_download_leaves_nothing_behind(): void
    {
        $this->serve(404);

        $this->assertInstanceOf(WP_Error::class, $this->importer->import(self::FILE));
        $this->assertSame(0, $this->attachments());
    }

    public function test_refused_type_gives_wordpress_message(): void
    {
        $this->serve(200, 'MZ');
        $result = $this->importer->import(['name' => 'Bad.exe', 'url' => 'https://files.test/Bad.exe', 'mime' => 'application/x-msdownload']);

        $this->assertInstanceOf(WP_Error::class, $result);
        $this->assertStringContainsString('not allowed to upload', $result->get_error_message());
        $this->assertSame(0, $this->attachments());
    }
}
