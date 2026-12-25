<?php

/**
 * Plugin Name: MediaWiki to WordPress
 * Description: Imports MediaWiki sites into subsites, and keeps their old addresses working.
 * Version: 0.1.0
 * Requires at least: 6.6
 * Requires PHP: 8.1
 * Network: true
 * License: GPL-2.0-or-later
 */
use Ludoistic\WikiImport\AddressMap;
use Ludoistic\WikiImport\ExampleContent;
use Ludoistic\WikiImport\ImportCommand;
use Ludoistic\WikiImport\OldAddressRedirector;
use Ludoistic\WikiImport\PageTrail;

defined('ABSPATH') || exit;

spl_autoload_register(static function (string $class): void {
    $prefix = 'Ludoistic\\WikiImport\\';
    if (! str_starts_with($class, $prefix)) {
        return;
    }
    $file = __DIR__.'/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
    if (is_file($file)) {
        require $file;
    }
});

add_action('template_redirect', [new OldAddressRedirector(new AddressMap), 'redirect'], 0);

(new PageTrail)->register();
add_action('wp_initialize_site', [ExampleContent::class, 'remove'], 100);

if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('ludoistic import-wiki', ImportCommand::class);
}
