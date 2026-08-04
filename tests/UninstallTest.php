<?php
use UserWatch\Settings;

class UninstallTest extends WP_UnitTestCase {
	public function test_uninstall_removes_the_option(): void {
		update_option( Settings::OPTION, Settings::defaults() );

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'user-watch/user-watch.php' );
		}
		require USER_WATCH_DIR . '/uninstall.php';

		$this->assertFalse( get_option( Settings::OPTION ) );
	}

	public function test_uninstall_file_refuses_to_run_when_not_uninstalling(): void {
		$source = file_get_contents( USER_WATCH_DIR . '/uninstall.php' );

		$this->assertStringContainsString( "defined( 'WP_UNINSTALL_PLUGIN' )", $source );
	}
}
