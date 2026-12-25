<?php

namespace Ludoistic\WikiImport\Tests;

use WP_UnitTestCase;

class ExampleContentTest extends WP_UnitTestCase
{
    public function test_new_subsites_start_without_example_content(): void
    {
        $ours = [];
        foreach ([1, 2] as $id) {
            $ours[] = get_post($id) ? $id : self::factory()->post->create(['import_id' => $id]);
        }
        $this->assertSame([1, 2], $ours);

        $blogId = self::factory()->blog->create();

        $this->assertNotNull(get_post(1), 'The current site must not lose anything');
        $this->assertNotNull(get_post(2), 'The current site must not lose anything');
        switch_to_blog($blogId);
        $left = get_posts(['post_type' => ['post', 'page'], 'post_status' => 'any', 'numberposts' => -1]);
        $comments = get_comments(['count' => true]);
        restore_current_blog();
        $this->assertSame([], array_column($left, 'post_title'));
        $this->assertSame(0, $comments);
    }
}
