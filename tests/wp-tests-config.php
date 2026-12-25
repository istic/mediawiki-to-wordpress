<?php

/**
 * Test site configuration. The named database is wiped on every run.
 */
define('ABSPATH', dirname(__DIR__).'/vendor/roots/wordpress-no-content/');
define('WP_DEBUG', true);
define('DB_NAME', getenv('WP_TESTS_DB_NAME') ?: 'wptest');
define('DB_USER', getenv('WP_TESTS_DB_USER') ?: 'wp');
define('DB_PASSWORD', getenv('WP_TESTS_DB_PASSWORD') ?: 'wp');
define('DB_HOST', getenv('WP_TESTS_DB_HOST') ?: '127.0.0.1');
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');
define('WP_TESTS_DOMAIN', 'example.org');
define('WP_TESTS_EMAIL', 'admin@example.org');
define('WP_TESTS_TITLE', 'Test');
define('WP_PHP_BINARY', PHP_BINARY);
define('WP_CONTENT_DIR', __DIR__.'/wp-content');
$table_prefix = 'wptests_';
