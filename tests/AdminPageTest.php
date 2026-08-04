<?php
use UserWatch\Admin_Page;
use UserWatch\Settings;

class AdminPageTest extends WP_UnitTestCase {
	public function tear_down(): void {
		delete_option( Settings::OPTION );
		$_POST = [];
		parent::tear_down();
	}

	public function test_settings_page_is_registered_under_users(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		global $submenu;
		$submenu = [];
		Admin_Page::add_menu();

		$slugs = array_column( $submenu['users.php'] ?? [], 2 );
		$this->assertContains( Admin_Page::MENU_SLUG, $slugs );
	}

	public function test_render_requires_the_capability(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );

		$this->expectException( WPDieException::class );
		Admin_Page::render();
	}

	public function test_render_outputs_a_checkbox_for_every_event(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		ob_start();
		Admin_Page::render();
		$html = ob_get_clean();

		foreach ( array_keys( Settings::events() ) as $slug ) {
			$this->assertStringContainsString( "events[$slug][enabled]", $html );
			$this->assertStringContainsString( "events[$slug][roles][]", $html );
			$this->assertStringContainsString( "events[$slug][caps]", $html );
		}
	}

	public function test_render_states_that_an_empty_filter_matches_everyone(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		ob_start();
		Admin_Page::render();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'every user', $html );
	}

	public function test_render_survives_a_role_filter_stored_as_a_string(): void {
		// in_array( $role_slug, $config['roles'], true ) fatals on a scalar the
		// same way the matcher does, so a malformed option takes the settings
		// screen down too and the admin cannot use the UI to repair it.
		// The administrator is created before the option is corrupted, so this
		// exercises render() rather than the factory's own registration.
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		update_option( Settings::OPTION, [
			'recipients' => 'security@example.com',
			'events'     => [
				'user_created' => [ 'enabled' => true, 'roles' => 'administrator', 'caps' => 'manage_options' ],
			],
		] );

		ob_start();
		Admin_Page::render();
		$html = ob_get_clean();

		// The screen must not merely survive: it must show the filter whoever
		// wrote the option meant, so the admin can see and correct it.
		$this->assertStringContainsString(
			'name="events[user_created][roles][]" value="administrator"  checked=',
			$html
		);
		$this->assertStringContainsString(
			'name="events[user_created][caps]" value="manage_options"',
			$html
		);
		$this->assertStringContainsString( 'name="recipients" value="security@example.com"', $html );
	}

	public function test_save_persists_sanitized_settings(): void {
		// persist() is called directly rather than handle_save(), because
		// handle_save() ends in exit and would terminate the test process.
		Admin_Page::persist( [
			'recipients' => 'security@example.com',
			'events'     => [
				'user_deleted' => [ 'enabled' => '1', 'roles' => [ 'administrator', 'bogus' ], 'caps' => 'manage_options' ],
			],
		] );

		$saved = get_option( Settings::OPTION );
		$this->assertSame( [ 'security@example.com' ], $saved['recipients'] );
		$this->assertSame( [ 'administrator' ], $saved['events']['user_deleted']['roles'] );
		$this->assertSame( [ 'manage_options' ], $saved['events']['user_deleted']['caps'] );
		$this->assertFalse( $saved['events']['role_changed']['enabled'] );
	}

	public function test_save_rejects_a_user_without_the_capability(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );

		$_POST = [ '_wpnonce' => wp_create_nonce( 'user_watch_save' ), 'recipients' => 'x@example.com' ];

		$this->expectException( WPDieException::class );
		Admin_Page::handle_save();
	}
}
