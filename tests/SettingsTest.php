<?php
use UserWatch\Settings;

class SettingsTest extends WP_UnitTestCase {
	public function tear_down(): void {
		delete_option( Settings::OPTION );
		parent::tear_down();
	}

	public function test_catalog_has_exactly_the_four_events(): void {
		$this->assertSame(
			[ 'user_created', 'password_changed', 'role_changed', 'user_deleted' ],
			array_keys( Settings::events() )
		);
	}

	public function test_defaults_watch_administrators_on_every_event(): void {
		foreach ( array_keys( Settings::events() ) as $slug ) {
			$config = Settings::event_config( $slug );
			$this->assertTrue( $config['enabled'], "$slug should default to enabled" );
			$this->assertSame( [ 'administrator' ], $config['roles'], "$slug should default to administrator" );
			$this->assertSame( [], $config['caps'] );
		}
	}

	public function test_recipients_default_to_the_site_admin_email(): void {
		$this->assertSame( [ get_option( 'admin_email' ) ], Settings::recipients() );
	}

	public function test_sanitize_drops_unregistered_roles(): void {
		$clean = Settings::sanitize( [
			'recipients' => 'a@example.com',
			'events'     => [
				'user_created' => [ 'enabled' => '1', 'roles' => [ 'administrator', 'not_a_real_role' ], 'caps' => '' ],
			],
		] );

		$this->assertSame( [ 'administrator' ], $clean['events']['user_created']['roles'] );
	}

	public function test_sanitize_parses_and_validates_recipient_list(): void {
		$clean = Settings::sanitize( [
			'recipients' => "good@example.com, not-an-email\nsecond@example.com",
			'events'     => [],
		] );

		$this->assertSame( [ 'good@example.com', 'second@example.com' ], $clean['recipients'] );
	}

	public function test_sanitize_falls_back_to_admin_email_when_no_valid_recipient(): void {
		$clean = Settings::sanitize( [ 'recipients' => 'nonsense', 'events' => [] ] );

		$this->assertSame( [ get_option( 'admin_email' ) ], $clean['recipients'] );
	}

	public function test_sanitize_normalises_capability_list(): void {
		$clean = Settings::sanitize( [
			'recipients' => 'a@example.com',
			'events'     => [
				'user_deleted' => [ 'enabled' => '1', 'roles' => [], 'caps' => 'manage_options, edit_users' ],
			],
		] );

		$this->assertSame( [ 'manage_options', 'edit_users' ], $clean['events']['user_deleted']['caps'] );
	}

	public function test_sanitize_marks_an_event_missing_from_the_post_disabled(): void {
		$clean = Settings::sanitize( [ 'recipients' => 'a@example.com', 'events' => [] ] );

		$this->assertFalse( $clean['events']['role_changed']['enabled'] );
	}

	public function test_sanitize_disables_an_event_whose_checkbox_was_not_ticked(): void {
		// What the settings form actually posts for an unticked event. The
		// roles and capabilities fields are still submitted, so events[<slug>]
		// is an array and only `enabled` is absent — a different branch from
		// an event missing from the request altogether, which is all the test
		// above reaches.
		$clean = Settings::sanitize( [
			'recipients' => 'a@example.com',
			'events'     => [
				'role_changed' => [ 'roles' => [ 'administrator' ], 'caps' => 'manage_options' ],
			],
		] );

		$this->assertFalse( $clean['events']['role_changed']['enabled'] );

		// The filter comes back intact, which is what shows the array branch
		// was the one taken: the other branch discards it.
		$this->assertSame( [ 'administrator' ], $clean['events']['role_changed']['roles'] );
		$this->assertSame( [ 'manage_options' ], $clean['events']['role_changed']['caps'] );
	}

	/**
	 * Writes the option without going through sanitize(), the way WP-CLI's
	 * `wp option patch`, a migration, a staging-to-production copy, another
	 * plugin or direct SQL can.
	 *
	 * @param mixed $config Whatever ends up under events[user_created].
	 * @param mixed $recipients Whatever ends up under recipients.
	 */
	private function store_raw( $config, $recipients = [ 'a@example.com' ] ): void {
		update_option( Settings::OPTION, [
			'recipients' => $recipients,
			'events'     => [ 'user_created' => $config ],
		] );
	}

	public function test_get_reads_a_role_filter_stored_as_a_string_as_that_one_role(): void {
		$this->store_raw( [ 'enabled' => true, 'roles' => 'administrator', 'caps' => [] ] );

		$this->assertSame( [ 'administrator' ], Settings::event_config( 'user_created' )['roles'] );
	}

	public function test_get_reads_a_capability_filter_stored_as_a_string_as_a_list(): void {
		$this->store_raw( [ 'enabled' => true, 'roles' => [], 'caps' => 'manage_options, edit_users' ] );

		$this->assertSame(
			[ 'manage_options', 'edit_users' ],
			Settings::event_config( 'user_created' )['caps']
		);
	}

	public function test_get_returns_a_boolean_for_a_truthy_stored_enabled(): void {
		$this->store_raw( [ 'enabled' => '1', 'roles' => [], 'caps' => [] ] );

		$this->assertTrue( Settings::event_config( 'user_created' )['enabled'] );
	}

	public function test_get_returns_a_boolean_for_a_falsy_stored_enabled(): void {
		$this->store_raw( [ 'enabled' => '0', 'roles' => [], 'caps' => [] ] );

		$this->assertFalse( Settings::event_config( 'user_created' )['enabled'] );
	}

	public function test_get_drops_a_nested_array_from_a_stored_role_filter(): void {
		// A nested array has no reading as a role slug, and leaving it in place
		// would reach in_array() on the settings screen and array_intersect()
		// in the matcher as something neither can compare.
		$this->store_raw( [
			'enabled' => true,
			'roles'   => [ 'administrator', [ 'editor' ], null ],
			'caps'    => [],
		] );

		$this->assertSame( [ 'administrator' ], Settings::event_config( 'user_created' )['roles'] );
	}

	public function test_get_falls_back_to_the_default_filter_for_an_event_stored_as_a_scalar(): void {
		$this->store_raw( 'administrator' );

		$config = Settings::event_config( 'user_created' );
		$this->assertTrue( $config['enabled'] );
		$this->assertSame( [ 'administrator' ], $config['roles'] );
		$this->assertSame( [], $config['caps'] );
	}

	public function test_get_reads_recipients_stored_as_a_string_as_a_list(): void {
		$this->store_raw(
			[ 'enabled' => true, 'roles' => [], 'caps' => [] ],
			'one@example.com, two@example.com'
		);

		$this->assertSame( [ 'one@example.com', 'two@example.com' ], Settings::recipients() );
	}

	public function test_get_drops_a_recipient_that_is_not_an_email(): void {
		// wp_mail( [ '' ], ... ) fails silently, so an empty entry written
		// straight into the option loses every notification without a trace.
		$this->store_raw(
			[ 'enabled' => true, 'roles' => [], 'caps' => [] ],
			[ '', 'good@example.com', 'not-an-email' ]
		);

		$this->assertSame( [ 'good@example.com' ], Settings::recipients() );
	}

	public function test_get_falls_back_to_the_admin_email_when_no_stored_recipient_is_usable(): void {
		$this->store_raw( [ 'enabled' => true, 'roles' => [], 'caps' => [] ], [ '' ] );

		$this->assertSame( [ get_option( 'admin_email' ) ], Settings::recipients() );
	}

	public function test_get_falls_back_to_defaults_when_events_is_not_an_array(): void {
		// An object here is not merely ignored: reading an offset off one is
		// itself a fatal, which ?? does not suppress.
		update_option( Settings::OPTION, [
			'recipients' => [ 'a@example.com' ],
			'events'     => new stdClass(),
		] );

		$config = Settings::event_config( 'user_created' );
		$this->assertTrue( $config['enabled'] );
		$this->assertSame( [ 'administrator' ], $config['roles'] );
	}

	public function test_sanitize_accepts_capabilities_posted_as_an_array(): void {
		// events[user_created][caps][]=x&events[user_created][caps][]=y from
		// curl or a tampered form. Casting that to a string warns and leaves the
		// meaningless capability "array" behind, which matches no role, so the
		// event quietly stops firing while the admin is shown "Settings saved."
		$clean = Settings::sanitize( [
			'recipients' => 'a@example.com',
			'events'     => [
				'user_created' => [
					'enabled' => '1',
					'roles'   => [],
					'caps'    => [ 'manage_options', 'edit_users' ],
				],
			],
		] );

		$this->assertSame( [ 'manage_options', 'edit_users' ], $clean['events']['user_created']['caps'] );
	}

	public function test_sanitize_survives_a_nested_array_inside_the_posted_roles(): void {
		// sanitize_key() only grew its is_scalar() guard in WP 6.6; the plugin
		// declares Requires at least 6.2, where this TypeErrors on save.
		$clean = Settings::sanitize( [
			'recipients' => 'a@example.com',
			'events'     => [
				'user_created' => [
					'enabled' => '1',
					'roles'   => [ 'administrator', [ 'editor' ] ],
					'caps'    => '',
				],
			],
		] );

		$this->assertSame( [ 'administrator' ], $clean['events']['user_created']['roles'] );
	}

	public function test_sanitize_survives_recipients_posted_as_an_array(): void {
		$clean = Settings::sanitize( [
			'recipients' => [ 'one@example.com', 'two@example.com' ],
			'events'     => [],
		] );

		$this->assertSame( [ 'one@example.com', 'two@example.com' ], $clean['recipients'] );
	}
}
