<?php
class SmokeTest extends WP_UnitTestCase {
	public function test_plugin_is_loaded(): void {
		$this->assertTrue( defined( 'USER_WATCH_VERSION' ) );
	}

	public function test_plugin_dir_points_at_the_plugin(): void {
		$this->assertFileExists( USER_WATCH_DIR . '/user-watch.php' );
	}
}
