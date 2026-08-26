<?php
use TatarDev\AccountAlerts\Admin_Page;
use TatarDev\AccountAlerts\Settings;

/**
 * Stands in for the exit that follows handle_save()'s redirect, so the redirect
 * can be observed without the test process exiting with it.
 */
class TatarDev_Redirected extends Exception {}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- TatarDev_Redirected above is a tiny helper scoped to this test file, not meant to be reused elsewhere; not worth a file of its own.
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

			throw new TatarDev_Redirected( 'redirected' );
		} );
	}

	/**
	 * Simulates a real POST request: check_admin_referer() reads $_REQUEST, not
	 * $_POST, so the two must carry the same payload.
	 */
	private function post( array $data ): void {
		// phpcs:ignore Squiz.PHP.DisallowMultipleAssignments.Found -- $_POST and $_REQUEST are required to be identical, not merely both set.
		$_POST = $_REQUEST = $data;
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

	public function test_the_settings_screen_is_wired_up_at_load(): void {
		// register() runs once at bootstrap, and nothing else in this file goes
		// through it: every test calls add_menu(), render() or handle_save()
		// directly. Dropping the call from tatardev-account-alerts.php therefore left the
		// whole suite green while the menu entry never appeared and every save
		// 404ed, because admin-post.php has no listener to dispatch to.
		$this->assertSame(
			10,
			has_action( 'admin_menu', [ Admin_Page::class, 'add_menu' ] ),
			'the settings screen must be registered on admin_menu'
		);
		$this->assertSame(
			10,
			has_action( 'admin_post_tatardev_account_alerts_save', [ Admin_Page::class, 'handle_save' ] ),
			'the save endpoint must be registered on admin_post'
		);
	}

	/**
	 * Every submenu slug registered for the current user, under any parent.
	 *
	 * Which parent an entry lands under is not fixed: add_submenu_page()
	 * rewrites `users.php` to `profile.php` for anyone who cannot list users
	 * (wp-admin/includes/plugin.php:1493, via $_wp_real_parent_file). Looking
	 * only under `users.php` therefore finds nothing for a subscriber whether
	 * the entry was registered or not, which is a test that cannot fail.
	 *
	 * @return string[]
	 */
	private function registered_submenu_slugs(): array {
		global $submenu;

		$slugs = [];
		foreach ( (array) $submenu as $entries ) {
			$slugs = array_merge( $slugs, array_column( $entries, 2 ) );
		}

		return $slugs;
	}

	public function test_the_menu_entry_is_not_registered_for_a_user_without_the_capability(): void {
		// add_submenu_page() refuses outright for a user who cannot satisfy the
		// capability (wp-admin/includes/plugin.php:1497), so what the entry
		// demands is observable here rather than only at render time. Widening
		// it to `read` puts a settings screen that governs security alerting in
		// front of every subscriber on the site.
		//
		// The administrator run is the control: without it a helper that looked
		// in the wrong place, or an add_menu() that registered nothing at all,
		// would read as a capability being enforced.
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		global $submenu;

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$submenu = [];
		Admin_Page::add_menu();

		$this->assertContains(
			Admin_Page::MENU_SLUG,
			$this->registered_submenu_slugs(),
			'precondition: an administrator must be offered the settings screen'
		);

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$submenu = [];
		Admin_Page::add_menu();

		$this->assertNotContains(
			Admin_Page::MENU_SLUG,
			$this->registered_submenu_slugs(),
			'a subscriber may not be offered the settings screen'
		);
	}

	public function test_render_offers_a_checkbox_for_each_of_wordpress_own_emails(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		ob_start();
		Admin_Page::render();
		$html = ob_get_clean();

		foreach ( array_keys( Settings::core_emails() ) as $slug ) {
			$this->assertStringContainsString( "suppress[$slug]", $html );
		}
	}

	public function test_render_warns_that_stopping_the_users_copy_withholds_their_password_link(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		ob_start();
		Admin_Page::render();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'password', $html );
		$this->assertStringContainsString( 'unable to sign in', $html );
	}

	public function test_render_ticks_a_suppression_that_is_switched_on(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		Admin_Page::persist( [
			'recipients' => 'a@example.com',
			'events'     => [],
			'suppress'   => [ 'admin_registration' => '1' ],
		] );

		ob_start();
		Admin_Page::render();
		$html = ob_get_clean();

		$admin_box = substr( $html, strpos( $html, 'suppress[admin_registration]' ) - 60, 200 );
		$user_box  = substr( $html, strpos( $html, 'suppress[user_registration]' ) - 60, 200 );

		$this->assertStringContainsString( 'checked', $admin_box, 'the one that was saved must come back ticked' );
		$this->assertStringNotContainsString( 'checked', $user_box, 'the one that was not must not' );
	}

	public function test_save_round_trips_the_suppression_choices(): void {
		Admin_Page::persist( [
			'recipients' => 'a@example.com',
			'events'     => [],
			'suppress'   => [ 'user_registration' => '1' ],
		] );

		$saved = get_option( Settings::OPTION );
		$this->assertFalse( $saved['suppress']['admin_registration'], 'an unticked box posts nothing and stores false' );
		$this->assertTrue( $saved['suppress']['user_registration'] );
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

	/**
	 * A payload that breaks out of an HTML attribute if it is written raw and
	 * is inert once escaped. Kept in one place so every escaping test agrees on
	 * what "escaped" means.
	 */
	private const HOSTILE = '"><script>alert(1)</script>';

	/**
	 * Asserts that a value which reached the page unescaped would have closed
	 * the attribute it sits in.
	 *
	 * Checking only that the raw payload is absent passes for a page that drops
	 * the value altogether, so the escaped form has to be there as well.
	 */
	private function assertHostileValueIsInert( string $html ): void {
		$this->assertStringNotContainsString(
			self::HOSTILE,
			$html,
			'a stored value must not reach the page able to close its attribute'
		);
		$this->assertStringContainsString(
			esc_attr( self::HOSTILE ),
			$html,
			'the value must still be shown, escaped, so the admin can see and correct it'
		);
	}

	public function test_render_escapes_a_hostile_stored_capability(): void {
		// A list of non-empty strings is exactly what a sound `caps` looks like,
		// so this is stored, trusted and echoed back. `wp option patch`, a
		// migration or any plugin with database access can put it there, and it
		// then runs in the session of the next administrator to open the screen
		// — which is a privilege escalation, not a display bug.
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		update_option( Settings::OPTION, [
			'recipients' => [ 'a@example.com' ],
			'events'     => [
				'user_created' => [
					'enabled' => true,
					'roles'   => [ 'administrator' ],
					'caps'    => [ self::HOSTILE ],
				],
			],
		] );

		ob_start();
		Admin_Page::render();
		$html = ob_get_clean();

		$this->assertStringNotContainsString( 'notice notice-warning', $html, 'precondition: this value must be stored and trusted, not rejected' );
		$this->assertHostileValueIsInert( $html );
	}

	public function test_render_escapes_a_hostile_role_slug_registered_by_another_plugin(): void {
		// The role list on this screen is whatever wp_roles() holds, which is
		// every role any other plugin has registered. The slug goes into a
		// checkbox value, and nothing in this plugin ever validated it.
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		add_role( self::HOSTILE, 'Hostile' );

		try {
			ob_start();
			Admin_Page::render();
			$html = ob_get_clean();
		} finally {
			remove_role( self::HOSTILE );
		}

		$this->assertHostileValueIsInert( $html );
	}

	public function test_render_escapes_a_hostile_role_name_registered_by_another_plugin(): void {
		// A role has a slug and a display name, and the screen prints both. The
		// name is the one an unescaped payload gets to be markup in rather than
		// merely breaking out of an attribute, and it is set by whoever called
		// add_role() — every membership, shop and LMS plugin on the site.
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		add_role( 'uw_hostile_name', self::HOSTILE );

		try {
			ob_start();
			Admin_Page::render();
			$html = ob_get_clean();
		} finally {
			remove_role( 'uw_hostile_name' );
		}

		$this->assertHostileValueIsInert( $html );
	}

	public function test_render_escapes_a_hostile_stored_recipient(): void {
		// Recipients are deliberately kept exactly as stored so the field
		// round-trips an address is_email() would refuse — which means whatever
		// is in the option reaches the attribute unfiltered.
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		update_option( Settings::OPTION, [
			'recipients' => [ self::HOSTILE ],
			'events'     => [],
		] );

		ob_start();
		Admin_Page::render();
		$html = ob_get_clean();

		$this->assertHostileValueIsInert( $html );
	}

	public function test_save_stores_a_recipient_exactly_as_it_was_typed(): void {
		// $_POST reaches every admin-post handler slashed, because WordPress
		// re-applies magic quotes to the superglobals on load
		// (wp-includes/load.php, wp_magic_quotes()). Without wp_unslash() the
		// backslashes are stored, is_email() then refuses the address, and the
		// save silently falls back to admin_email behind a "Settings saved."
		Admin_Page::persist( [
			'recipients' => addslashes( "o'brien@example.com" ),
			'events'     => [],
		] );

		$this->assertSame( [ "o'brien@example.com" ], get_option( Settings::OPTION )['recipients'] );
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

		$this->post( [
			'_wpnonce'   => wp_create_nonce( Admin_Page::NONCE ),
			'recipients' => 'security@example.com',
			'events'     => [
				'user_deleted' => [ 'enabled' => '1', 'roles' => [ 'administrator' ], 'caps' => 'manage_options' ],
			],
		] );

		try {
			Admin_Page::handle_save();
			$this->fail( 'handle_save() must redirect once it has saved.' );
		} catch ( TatarDev_Redirected $e ) {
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

	public function test_send_test_email_sends_to_configured_recipients(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		Admin_Page::persist( [ 'recipients' => 'one@example.com, two@example.com', 'events' => [] ] );

		$sent = [];
		add_filter( 'pre_wp_mail', function ( $short_circuit, $atts ) use ( &$sent ) {
			unset( $short_circuit );
			$sent[] = $atts;
			return true;
		}, 10, 2 );

		Admin_Page::send_test_email();

		$this->assertCount( 1, $sent );
		$this->assertSame( [ 'one@example.com', 'two@example.com' ], $sent[0]['to'] );
	}

	public function test_send_test_email_names_the_current_user_and_returns_true(): void {
		wp_set_current_user( self::factory()->user->create( [
			'role'       => 'administrator',
			'user_login' => 'admin_jane',
			'user_email' => 'jane@example.com',
		] ) );
		Admin_Page::persist( [ 'recipients' => 'watch@example.com', 'events' => [] ] );

		$sent = [];
		add_filter( 'pre_wp_mail', function ( $short_circuit, $atts ) use ( &$sent ) {
			unset( $short_circuit );
			$sent[] = $atts;
			return true;
		}, 10, 2 );

		$result = Admin_Page::send_test_email();

		$this->assertTrue( $result );
		$this->assertStringContainsString( 'admin_jane', $sent[0]['message'] );
		$this->assertStringContainsString( 'jane@example.com', $sent[0]['message'] );
	}

	public function test_send_test_email_returns_false_when_wp_mail_fails(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		Admin_Page::persist( [ 'recipients' => 'watch@example.com', 'events' => [] ] );

		add_filter( 'pre_wp_mail', function ( $short_circuit, $atts ) {
			unset( $short_circuit, $atts );
			return false;
		}, 10, 2 );

		$this->assertFalse( Admin_Page::send_test_email() );
	}

	public function test_send_test_email_returns_false_when_there_are_no_recipients(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		add_filter( 'pre_option_admin_email', '__return_empty_string' );

		$sent = [];
		add_filter( 'pre_wp_mail', function ( $short_circuit, $atts ) use ( &$sent ) {
			unset( $short_circuit );
			$sent[] = $atts;
			return true;
		}, 10, 2 );

		$this->assertFalse( Admin_Page::send_test_email() );
		$this->assertSame( [], $sent, 'wp_mail() must never be called with no recipients' );
	}

	public function test_handle_send_test_requires_the_capability(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );

		$this->expectException( WPDieException::class );
		Admin_Page::handle_send_test();
	}

	public function test_handle_send_test_refuses_an_invalid_nonce_and_sends_nothing(): void {
		// A logged-in administrator following a forged link from elsewhere.
		// Without the nonce check this would send a test email on command from
		// any page that can get an admin's browser to load this URL.
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		Admin_Page::persist( [ 'recipients' => 'watch@example.com', 'events' => [] ] );
		$this->intercept_redirect();

		$sent = [];
		add_filter( 'pre_wp_mail', function ( $short_circuit, $atts ) use ( &$sent ) {
			unset( $short_circuit );
			$sent[] = $atts;
			return true;
		}, 10, 2 );

		$this->post( [ '_wpnonce' => 'not-a-valid-nonce' ] );

		try {
			Admin_Page::handle_send_test();
			$this->fail( 'handle_send_test() must refuse a request with an invalid nonce.' );
		} catch ( WPDieException $e ) {
			unset( $e );
		}

		$this->assertSame( [], $sent, 'a forged test-send request must not send mail' );
	}

	public function test_handle_send_test_redirects_reporting_the_outcome(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		Admin_Page::persist( [ 'recipients' => 'watch@example.com', 'events' => [] ] );
		$this->intercept_redirect();

		add_filter( 'pre_wp_mail', '__return_true' );

		$this->post( [ '_wpnonce' => wp_create_nonce( Admin_Page::TEST_NONCE ) ] );

		try {
			Admin_Page::handle_send_test();
			$this->fail( 'handle_send_test() must redirect once it has sent.' );
		} catch ( TatarDev_Redirected $e ) {
			unset( $e );
		}

		$this->assertStringContainsString( 'page=' . Admin_Page::MENU_SLUG, $this->redirected_to );
		$this->assertStringContainsString( 'test_email=sent', $this->redirected_to );
	}

	public function test_render_shows_a_success_notice_for_test_email_sent(): void {
		$_GET['test_email'] = 'sent';

		$html = $this->render_with( [ 'recipients' => 'watch@example.com', 'events' => [] ] );

		$this->assertMatchesRegularExpression(
			'/class="notice notice-success is-dismissible"><p>[^<]*watch@example\.com[^<]*<\/p>/',
			$html
		);
	}

	public function test_render_shows_an_error_notice_for_test_email_failed(): void {
		$_GET['test_email'] = 'failed';

		$html = $this->render_with( [ 'recipients' => 'watch@example.com', 'events' => [] ] );

		$this->assertMatchesRegularExpression(
			'/class="notice notice-error is-dismissible"><p>[^<]*<\/p>/',
			$html
		);
	}

	public function test_render_shows_no_test_email_notice_by_default(): void {
		$html = $this->render_with( [ 'recipients' => 'watch@example.com', 'events' => [] ] );

		$this->assertStringNotContainsString( 'Test email sent to', $html );
		$this->assertStringNotContainsString( 'Test email could not be sent', $html );
	}

	public function test_render_shows_the_test_email_button(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		ob_start();
		Admin_Page::render();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'name="action" value="tatardev_account_alerts_send_test"', $html );
		$this->assertStringContainsString( wp_create_nonce( Admin_Page::TEST_NONCE ), $html );
		$this->assertStringContainsString( 'Send test email', $html );
		$this->assertLessThan(
			strpos( $html, 'name="action" value="tatardev_account_alerts_send_test"' ),
			strpos( $html, '</form>' ),
			'the test-send form must not be nested inside the main settings form'
		);
	}

	public function test_save_refuses_an_invalid_nonce_and_stores_nothing(): void {
		// A logged-in administrator following a forged link from elsewhere.
		// Without the nonce check this saves whatever the link carried, and
		// the redirect — not wp_die() — is what ends the request.
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->intercept_redirect();

		$this->post( [
			'_wpnonce'   => 'not-a-valid-nonce',
			'recipients' => 'attacker@example.com',
			'events'     => [],
		] );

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
		$this->post( [ '_wpnonce' => 'not-a-valid-nonce', 'recipients' => 'x@example.com' ] );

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
