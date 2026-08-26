<?php
$_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $_tests_dir ) {
	$_tests_dir = __DIR__ . '/../vendor/wp-phpunit/wp-phpunit';
}

define( 'WP_TESTS_CONFIG_FILE_PATH', __DIR__ . '/wp-tests-config.php' );

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';
require_once $_tests_dir . '/includes/functions.php';

function _tatardev_account_alerts_manually_load_plugin() {
	require dirname( __DIR__ ) . '/tatardev-account-alerts.php';
}
tests_add_filter( 'muplugins_loaded', '_tatardev_account_alerts_manually_load_plugin' );

require $_tests_dir . '/includes/bootstrap.php';
