<?php

define('WP_TESTS_CONFIG_FILE_PATH', __DIR__.'/wp-tests-config.php');
define('WP_DEFAULT_THEME', 'test-theme');

require dirname(__DIR__).'/vendor/autoload.php';

$testsDir = getenv('WP_PHPUNIT__DIR') ?: dirname(__DIR__).'/vendor/wp-phpunit/wp-phpunit';

require $testsDir.'/includes/functions.php';
tests_add_filter('muplugins_loaded', static function (): void {
    require dirname(__DIR__).'/mediawiki-to-wordpress.php';
});
require $testsDir.'/includes/bootstrap.php';
