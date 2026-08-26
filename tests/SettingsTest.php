<?php
use TatarDev\AccountAlerts\Event;
use TatarDev\AccountAlerts\Matcher;
use TatarDev\AccountAlerts\Settings;

class SettingsTest extends WP_UnitTestCase {
	public function tear_down(): void {
		delete_option( Settings::OPTION );
		parent::tear_down();
	}

	public function test_catalog_has_exactly_the_five_events(): void {
		$this->assertSame(
			[ 'user_created', 'password_changed', 'email_changed', 'role_changed', 'user_deleted' ],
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

	/**
	 * A registration event for a user holding exactly one role.
	 *
	 * Feeding get()'s own output back into the matcher is what turns a shape
	 * assertion into a statement about who is watched, which is the property
	 * that actually matters: an enabled event whose roles and caps are both
	 * empty matches every user, and one naming nothing real matches nobody.
	 */
	private function event_for( string $role ): Event {
		return new Event( 'user_created', 7, 'jo', 'jo@example.com', [], [ $role ] );
	}

	/**
	 * Every shape a filter can be stored in that is not a list of slugs.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public function malformed_filter_values(): array {
		return [
			'a nested array'          => [ [ [ 'administrator' ] ] ],
			'null'                    => [ null ],
			'false'                   => [ false ],
			'an empty string'         => [ '' ],
			'a whitespace string'     => [ '   ' ],
			'an object'               => [ new stdClass() ],
			'a list of nulls'         => [ [ null, null ] ],
			'the integer zero'        => [ 0 ],
			'a string naming a role'  => [ 'editor' ],
			'a pipe separated string' => [ 'administrator|editor' ],
			'a list with an empty'    => [ [ 'administrator', '' ] ],
			'a list with a nested'    => [ [ 'administrator', [ 'editor' ], null ] ],
			'a string keyed array'    => [ [ 'role' => 'administrator' ] ],
		];
	}

	/**
	 * @dataProvider malformed_filter_values
	 * @param mixed $value
	 */
	public function test_a_malformed_role_filter_falls_back_to_the_shipped_default( $value ): void {
		// Reading the stored value as best it can be guessed at gets it wrong in
		// both directions: [ [ 'administrator' ] ] coerced to an empty list
		// watches every user, and 0 coerced to the slug "0" watches nobody. The
		// shipped default is neither, and is a state the admin can see.
		$this->store_raw( [ 'enabled' => true, 'roles' => $value, 'caps' => [] ] );

		$config = Settings::event_config( 'user_created' );

		$this->assertSame( [ 'administrator' ], $config['roles'] );
		$this->assertSame( [], $config['caps'] );
		$this->assertTrue( $config['enabled'] );
	}

	/**
	 * @dataProvider malformed_filter_values
	 * @param mixed $value
	 */
	public function test_a_malformed_role_filter_neither_widens_nor_narrows( $value ): void {
		$this->store_raw( [ 'enabled' => true, 'roles' => $value, 'caps' => [] ] );

		$config = Settings::event_config( 'user_created' );

		$this->assertFalse(
			Matcher::matches( $this->event_for( 'subscriber' ), $config ),
			'a malformed filter must not widen to every user'
		);
		$this->assertTrue(
			Matcher::matches( $this->event_for( 'administrator' ), $config ),
			'a malformed filter must not narrow to nobody'
		);
	}

	/**
	 * @dataProvider malformed_filter_values
	 * @param mixed $value
	 */
	public function test_a_malformed_capability_filter_does_not_widen_an_empty_role_filter( $value ): void {
		// roles => [] is well formed and means "no role filter". Falling caps
		// back to its own empty default beside it would leave roles and caps
		// both empty, which is exactly the state that watches every user — so
		// the two halves of one filter have to fall back together.
		$this->store_raw( [ 'enabled' => true, 'roles' => [], 'caps' => $value ] );

		$config = Settings::event_config( 'user_created' );

		$this->assertFalse(
			Matcher::matches( $this->event_for( 'subscriber' ), $config ),
			'half a filter is not a filter: it must not fall back into watching everyone'
		);
		$this->assertTrue( Matcher::matches( $this->event_for( 'administrator' ), $config ) );
	}

	public function test_a_well_formed_empty_filter_still_watches_every_user(): void {
		// The other side of the rule above: an empty list is a legitimate
		// stored value, documented on the settings screen, and must not be
		// mistaken for a malformed one.
		$this->store_raw( [ 'enabled' => true, 'roles' => [], 'caps' => [] ] );

		$this->assertTrue(
			Matcher::matches( $this->event_for( 'subscriber' ), Settings::event_config( 'user_created' ) )
		);
		$this->assertSame( [], Settings::rejected() );
	}

	public function test_a_well_formed_filter_is_returned_exactly_as_stored(): void {
		$this->store_raw( [ 'enabled' => false, 'roles' => [ 'editor' ], 'caps' => [ 'manage_options' ] ] );

		$this->assertSame(
			[ 'enabled' => false, 'roles' => [ 'editor' ], 'caps' => [ 'manage_options' ] ],
			Settings::event_config( 'user_created' )
		);
		$this->assertSame( [], Settings::rejected() );
	}

	public function test_get_returns_a_boolean_for_a_truthy_stored_enabled(): void {
		$this->store_raw( [ 'enabled' => '1', 'roles' => [], 'caps' => [] ] );

		$this->assertTrue( Settings::event_config( 'user_created' )['enabled'] );
	}

	public function test_a_non_boolean_enabled_falls_back_to_the_shipped_default(): void {
		// '0' is what `wp option patch` and a JSON round trip leave behind, and
		// reading it as the boolean it looks like switched the event off with
		// nothing anywhere on screen to say the plugin had stopped watching.
		$this->store_raw( [ 'enabled' => '0', 'roles' => [ 'administrator' ], 'caps' => [] ] );

		$this->assertTrue( Settings::event_config( 'user_created' )['enabled'] );
		$this->assertContains( 'user_created', Settings::rejected() );
	}

	public function test_an_array_enabled_falls_back_to_the_shipped_default(): void {
		$this->store_raw( [ 'enabled' => [], 'roles' => [ 'administrator' ], 'caps' => [] ] );

		$this->assertTrue( Settings::event_config( 'user_created' )['enabled'] );
	}

	public function test_a_stored_false_enabled_survives_a_malformed_filter(): void {
		// `enabled` is validated on its own, because an unreadable filter says
		// nothing about whether the admin wanted the event watched at all.
		// Resetting the whole config would switch a deliberately silenced event
		// back on and flood the inbox this plugin exists to keep readable.
		$this->store_raw( [ 'enabled' => false, 'roles' => 'administrator', 'caps' => [] ] );

		$config = Settings::event_config( 'user_created' );

		$this->assertFalse( $config['enabled'] );
		$this->assertSame( [ 'administrator' ], $config['roles'] );
	}

	public function test_a_partially_written_config_falls_back_and_is_reported(): void {
		// sanitize() always writes all three keys, so a config missing one did
		// not come from this plugin and cannot be trusted for the rest.
		$this->store_raw( [ 'enabled' => true ] );

		$config = Settings::event_config( 'user_created' );

		$this->assertSame( [ 'administrator' ], $config['roles'] );
		$this->assertSame( [], $config['caps'] );
		$this->assertContains( 'user_created', Settings::rejected() );
	}

	public function test_rejected_is_empty_when_no_option_is_stored_at_all(): void {
		$this->assertSame( [], Settings::rejected() );
	}

	public function test_rejected_is_empty_for_an_option_written_by_sanitize(): void {
		update_option( Settings::OPTION, Settings::sanitize( [
			'recipients' => 'a@example.com',
			'events'     => [
				'user_created' => [ 'enabled' => '1', 'roles' => [ 'editor' ], 'caps' => 'manage_options' ],
			],
		] ) );

		$this->assertSame( [], Settings::rejected() );
	}

	public function test_rejected_names_only_the_events_that_were_replaced(): void {
		// role_changed and user_deleted are absent rather than malformed. An
		// absent slug is what a fresh install and a version that adds a new
		// event both look like, so it takes the default without complaining.
		update_option( Settings::OPTION, [
			'recipients' => [ 'a@example.com' ],
			'events'     => [
				'user_created'     => [ 'enabled' => true, 'roles' => 'administrator', 'caps' => [] ],
				'password_changed' => [ 'enabled' => true, 'roles' => [ 'editor' ], 'caps' => [] ],
			],
		] );

		$this->assertSame( [ 'user_created' ], Settings::rejected() );
	}

	public function test_rejected_names_everything_when_the_option_is_not_an_array(): void {
		update_option( Settings::OPTION, 'nonsense' );

		$this->assertSame(
			array_merge( [ 'recipients' ], array_keys( Settings::events() ) ),
			Settings::rejected()
		);
	}

	public function test_rejected_names_recipients_stored_as_an_object(): void {
		$this->store_raw( [ 'enabled' => true, 'roles' => [ 'administrator' ], 'caps' => [] ], new stdClass() );

		$this->assertSame( [ 'recipients' ], Settings::rejected() );
		$this->assertSame( [ get_option( 'admin_email' ) ], Settings::recipients() );
	}

	public function test_get_falls_back_to_the_default_filter_for_an_event_stored_as_a_scalar(): void {
		$this->store_raw( 'administrator' );

		$config = Settings::event_config( 'user_created' );
		$this->assertTrue( $config['enabled'] );
		$this->assertSame( [ 'administrator' ], $config['roles'] );
		$this->assertSame( [], $config['caps'] );

		// The whole config was thrown away, which is the loudest rejection there
		// is: whatever the admin saved for this event — including whether they
		// wanted it watched at all — is not what the plugin is running on.
		$this->assertSame( [ 'user_created' ], Settings::rejected() );
	}

	public function test_an_option_with_no_recipients_key_is_not_a_rejection(): void {
		// An absent value is absent, not unreadable. Reporting it puts a "some
		// stored settings could not be read" warning on the screen of a site
		// where nothing is wrong, and a warning that cries wolf is one an
		// administrator stops reading — which costs the real ones their effect.
		update_option( Settings::OPTION, [ 'events' => [] ] );

		$this->assertSame( [], Settings::rejected() );
		$this->assertSame( [ get_option( 'admin_email' ) ], Settings::recipients() );
	}

	public function test_get_reads_recipients_stored_as_a_string_as_a_list(): void {
		$this->store_raw(
			[ 'enabled' => true, 'roles' => [], 'caps' => [] ],
			'one@example.com, two@example.com'
		);

		$this->assertSame( [ 'one@example.com', 'two@example.com' ], Settings::recipients() );
	}

	public function test_get_drops_an_empty_recipient_and_keeps_the_rest(): void {
		// wp_mail( [ '' ], ... ) fails silently, so an empty entry written
		// straight into the option loses every notification without a trace.
		// An entry that merely looks wrong is a different matter: it is kept,
		// because only the admin can say what it was meant to be.
		$this->store_raw(
			[ 'enabled' => true, 'roles' => [], 'caps' => [] ],
			[ '', 'good@example.com', '   ', 'not-an-email' ]
		);

		$this->assertSame( [ 'good@example.com', 'not-an-email' ], Settings::recipients() );
	}

	public function test_get_keeps_a_stored_recipient_that_is_not_a_valid_email(): void {
		// is_email() rejects dotless domains, underscores in a domain and IDN,
		// all of which a real MTA on an intranet delivers to. Filtering them out
		// on read replaced them with admin_email, hid them from the settings
		// field, and made the loss permanent at the next save.
		$addresses = [ 'alerts@intranet', 'root@localhost', 'ops@mail_server.example' ];

		$this->store_raw( [ 'enabled' => true, 'roles' => [], 'caps' => [] ], $addresses );

		$this->assertSame( $addresses, Settings::recipients() );
	}

	public function test_recipients_are_empty_when_the_site_has_no_admin_email(): void {
		// The admin_email fallback is deliberately not validated — is_email()
		// would throw away a working intranet address — but it must never hand
		// wp_mail() an empty string, which fails silently. Notifier already
		// declines to send when there is no recipient at all.
		//
		// The option is filtered rather than written: sanitize_option() runs
		// sanitize_email() over admin_email and puts the old value back when
		// the result is empty, so update_option() cannot clear it.
		add_filter( 'pre_option_admin_email', '__return_empty_string' );

		$this->assertSame( [], Settings::recipients() );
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
		$this->assertSame( array_keys( Settings::events() ), Settings::rejected() );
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
