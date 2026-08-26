<?php
/**
 * Configuration for the WordPress test suite.
 *
 * The defaults are DDEV's, because that is what this plugin is developed
 * against: `ddev exec -d /var/www/html/wp-content/plugins/tatardev-account-alerts
 * ./vendor/bin/phpunit` needs nothing beyond a test database to exist.
 *
 * They are only defaults. Each can be replaced from the environment, so the
 * suite also runs against a plain MySQL, a container, or a CI service without
 * editing a tracked file:
 *
 *     WP_TESTS_DB_NAME=wp_test WP_TESTS_DB_USER=root \
 *     WP_TESTS_DB_PASSWORD=secret WP_TESTS_DB_HOST=127.0.0.1:3306 \
 *     ./vendor/bin/phpunit
 *
 * The test database is dropped and rebuilt on every run, so point these at one
 * that exists for nothing else.
 */

/**
 * An environment value, or the default where it is unset or empty.
 *
 * @param string $name    Environment variable to read.
 * @param string $default Value to use when it is not set.
 */
function tatardev_account_alerts_test_env( string $name, string $default ): string {
	$value = getenv( $name );

	return ( false === $value || '' === $value ) ? $default : $value;
}

define( 'DB_NAME', tatardev_account_alerts_test_env( 'WP_TESTS_DB_NAME', 'test_tatardev_account_alerts' ) );
define( 'DB_USER', tatardev_account_alerts_test_env( 'WP_TESTS_DB_USER', 'db' ) );
define( 'DB_PASSWORD', tatardev_account_alerts_test_env( 'WP_TESTS_DB_PASSWORD', 'db' ) );
define( 'DB_HOST', tatardev_account_alerts_test_env( 'WP_TESTS_DB_HOST', 'db' ) );
define( 'DB_CHARSET', 'utf8' );
define( 'DB_COLLATE', '' );

$table_prefix = tatardev_account_alerts_test_env( 'WP_TESTS_TABLE_PREFIX', 'wptests_' );

define( 'WP_TESTS_DOMAIN', tatardev_account_alerts_test_env( 'WP_TESTS_DOMAIN', 'example.org' ) );
define( 'WP_TESTS_EMAIL', tatardev_account_alerts_test_env( 'WP_TESTS_EMAIL', 'admin@example.org' ) );
define( 'WP_TESTS_TITLE', 'Test Blog' );

define( 'WP_PHP_BINARY', tatardev_account_alerts_test_env( 'WP_PHP_BINARY', 'php' ) );
define( 'WPLANG', '' );
define( 'WP_DEBUG', true );

if ( ! defined( 'ABSPATH' ) ) {
	/*
	 * Worked out from where this file is rather than named outright. A plugin
	 * sits at <WordPress>/wp-content/plugins/<plugin>/tests, so four levels up
	 * is the WordPress root — wherever the checkout happens to live, and
	 * whatever it is mounted as inside a container. WP_TESTS_ABSPATH overrides
	 * it for a layout that is not that one.
	 */
	define( 'ABSPATH', tatardev_account_alerts_test_env( 'WP_TESTS_ABSPATH', dirname( __DIR__, 4 ) ) . '/' );
}

if ( ! file_exists( ABSPATH . 'wp-includes/version.php' ) ) {
	echo 'No WordPress at ' . ABSPATH . ".\n"
		. "The tests run against the core found there, so it has to be a WordPress\n"
		. "checkout. Set WP_TESTS_ABSPATH if this plugin does not sit inside one.\n";
	exit( 1 );
}
