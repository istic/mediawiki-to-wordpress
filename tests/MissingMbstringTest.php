<?php

namespace Ludoistic\WikiImport\Tests;

use WP_UnitTestCase;

/**
 * Runs in a separate PHP, because an extension can't be unloaded. Recent
 * official PHP images leave mbstring out, and the redirector runs for visitors.
 */
class MissingMbstringTest extends WP_UnitTestCase
{
    private function run_without_mbstring(string $code): string
    {
        $source = dirname(__DIR__).'/src';
        $code = "foreach (glob('$source/{AddressMap,RedirectResolver,Text}.php', GLOB_BRACE) as \$file) { require \$file; } $code";

        return (string) shell_exec(escapeshellarg(PHP_BINARY).' -n -d display_errors=1 -d disable_functions=mb_strtolower -r '.escapeshellarg($code).' 2>&1');
    }

    public function test_old_addresses_are_still_found(): void
    {
        $this->assertSame('5', $this->run_without_mbstring(
            'function get_option() { return ["Old_Rules" => ["id" => 5, "fragment" => ""]]; }
            echo (new Ludoistic\WikiImport\AddressMap)->lookup("old_rules")["id"];'
        ));
    }

    public function test_titles_are_still_resolved(): void
    {
        $this->assertSame('Old Rules', $this->run_without_mbstring(
            'echo (new Ludoistic\WikiImport\RedirectResolver([], ["Old Rules"]))->resolve("old rules")["title"];'
        ));
    }
}
