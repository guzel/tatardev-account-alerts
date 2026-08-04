<?php
use UserWatch\Admin_Page;
use UserWatch\Settings;

/**
 * Stands in for the exit that follows handle_save()'s redirect, so the redirect
 * can be observed without the test process exiting with it.
 */
class UserWatchRedirected extends Exception {}

class AdminPageTest extends WP_UnitTestCase {
	/** Where the intercepted wp_safe_redirect() was heading. */
	private string $redirected_to = '';

	public function tear_down(): void {
		delete_option( Settings::OPTION );
		$_POST    = [];
		$_GET     = [];
		$_REQUEST = [];
		parent::tear_down();
	}

	/**
	 * Turns handle_save()'s redirect into a catchable exception.
	 *
	 * handle_save() ends in exit, which would take the whole test run with it.
	 * wp_redirect() applies a filter to the location before it sends any
	 * header, and throwing from that filter unwinds before the exit is
	 * reached — the only way to reach handle_save() at all.
	 */
	private function intercept_redirect(): void {
		add_filter( 'wp_redirect', function ( $location ) {
			$this->redirected_to = (string) $location;

			throw new UserWatchRedirected( 'redirected' );
		} );
	}

	/**
	 * Renders the settings screen with the given settings stored.
	 *
	 * @param array $raw sanitize()-shaped settings to store first.
	 */
	private function render_with( array $raw ): string {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		update_option( Settings::OPTION, Settings::sanitize( $raw ) );

		ob_start();
		Admin_Page::render();

		return ob_get_clean();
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

		// The screen must not merely survive: it must show the state the plugin
		// is actually running on, which for a rejected filter is the shipped
		// default — administrator, no capabilities — and not a guess at what
		// the stored string might have meant.
		$this->assertStringContainsString(
			'name="events[user_created][roles][]" value="administrator"  checked=',
			$html
		);
		$this->assertStringContainsString(
			'name="events[user_created][caps]" value=""',
			$html
		);
		$this->assertStringContainsString( 'name="recipients" value="security@example.com"', $html );
	}

	public function test_render_warns_when_a_stored_event_config_was_rejected(): void {
		// Falling back silently leaves the admin reading a screen that agrees
		// with them while the plugin runs on different rules. The warning is
		// the only thing that tells them their stored configuration was not
		// the one in force.
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		update_option( Settings::OPTION, [
			'recipients' => [ 'a@example.com' ],
			'events'     => [
				'user_created' => [ 'enabled' => true, 'roles' => 'administrator', 'caps' => [] ],
			],
		] );

		ob_start();
		Admin_Page::render();
		$html = ob_get_clean();

		// The label has to be inside the notice itself, not merely somewhere on
		// a page that names every event anyway.
		$this->assertMatchesRegularExpression(
			'/class="notice notice-warning"><p>[^<]*User account created[^<]*<\/p>/',
			$html
		);
	}

	public function test_render_warns_when_the_stored_recipients_were_rejected(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		update_option( Settings::OPTION, [
			'recipients' => new stdClass(),
			'events'     => [],
		] );

		ob_start();
		Admin_Page::render();
		$html = ob_get_clean();

		$this->assertMatchesRegularExpression(
			'/class="notice notice-warning"><p>[^<]*Send notifications to[^<]*<\/p>/',
			$html
		);
	}

	public function test_render_does_not_warn_when_the_stored_settings_are_sound(): void {
		$html = $this->render_with( [
			'recipients' => 'a@example.com',
			'events'     => [
				'user_created' => [ 'enabled' => '1', 'roles' => [ 'editor' ], 'caps' => 'manage_options' ],
			],
		] );

		$this->assertStringNotContainsString( 'notice notice-warning', $html );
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

	public function test_save_stores_the_posted_settings_and_redirects_back(): void {
		// The happy path through handle_save() itself: the capability check,
		// the nonce check, the POST reaching persist() and the redirect. Only
		// persist() was reachable before, so none of the wiring around it was
		// exercised at all.
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->intercept_redirect();

		$_POST = $_REQUEST = [
			'_wpnonce'   => wp_create_nonce( Admin_Page::NONCE ),
			'recipients' => 'security@example.com',
			'events'     => [
				'user_deleted' => [ 'enabled' => '1', 'roles' => [ 'administrator' ], 'caps' => 'manage_options' ],
			],
		];

		try {
			Admin_Page::handle_save();
			$this->fail( 'handle_save() must redirect once it has saved.' );
		} catch ( UserWatchRedirected $e ) {
			unset( $e );
		}

		$saved = get_option( Settings::OPTION );
		$this->assertSame( [ 'security@example.com' ], $saved['recipients'] );
		$this->assertTrue( $saved['events']['user_deleted']['enabled'] );
		$this->assertSame( [ 'administrator' ], $saved['events']['user_deleted']['roles'] );
		$this->assertSame( [ 'manage_options' ], $saved['events']['user_deleted']['caps'] );

		$this->assertStringContainsString( 'page=' . Admin_Page::MENU_SLUG, $this->redirected_to );
		$this->assertStringContainsString( 'updated=1', $this->redirected_to );
	}

	public function test_save_refuses_an_invalid_nonce_and_stores_nothing(): void {
		// A logged-in administrator following a forged link from elsewhere.
		// Without the nonce check this saves whatever the link carried, and
		// the redirect — not wp_die() — is what ends the request.
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->intercept_redirect();

		$_POST = $_REQUEST = [
			'_wpnonce'   => 'not-a-valid-nonce',
			'recipients' => 'attacker@example.com',
			'events'     => [],
		];

		try {
			Admin_Page::handle_save();
			$this->fail( 'handle_save() must refuse a request with an invalid nonce.' );
		} catch ( WPDieException $e ) {
			unset( $e );
		}

		$this->assertFalse( get_option( Settings::OPTION ), 'a forged save must store nothing' );
	}

	public function test_save_rejects_a_user_without_the_capability(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$this->intercept_redirect();

		// The nonce is deliberately invalid, so the two guards fail with
		// different wording and the message says which one ran first. Setting
		// _wpnonce in $_POST alone — where check_admin_referer() never looks,
		// because it reads $_REQUEST — left this passing under either
		// ordering, and so proved nothing about the capability at all.
		$_POST = $_REQUEST = [ '_wpnonce' => 'not-a-valid-nonce', 'recipients' => 'x@example.com' ];

		try {
			Admin_Page::handle_save();
			$this->fail( 'handle_save() must refuse a user without the capability.' );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'You do not have permission', $e->getMessage() );
		}

		$this->assertFalse( get_option( Settings::OPTION ) );
	}

	public function test_render_ticks_the_checkbox_of_an_enabled_event_only(): void {
		// A saved setting that does not come back to the form is the likeliest
		// real admin bug here and leaves no trace on screen. checked() emits
		// checked='checked' with single quotes and its own spacing, so the
		// assertion looks for the attribute inside the right input rather than
		// for an exact run of characters.
		$html = $this->render_with( [
			'recipients' => 'a@example.com',
			'events'     => [
				'user_created' => [ 'enabled' => '1', 'roles' => [], 'caps' => '' ],
			],
		] );

		$this->assertMatchesRegularExpression(
			'/name="events\[user_created\]\[enabled\]"[^>]*checked/',
			$html
		);
		$this->assertDoesNotMatchRegularExpression(
			'/name="events\[role_changed\]\[enabled\]"[^>]*checked/',
			$html
		);
	}

	public function test_render_confirms_a_save_only_when_the_request_says_so(): void {
		$settings = [ 'recipients' => 'a@example.com', 'events' => [] ];

		$this->assertStringNotContainsString( 'Settings saved.', $this->render_with( $settings ) );

		$_GET['updated'] = '1';

		$this->assertStringContainsString( 'Settings saved.', $this->render_with( $settings ) );
	}
}
