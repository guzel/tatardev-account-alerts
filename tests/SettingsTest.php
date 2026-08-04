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

	public function test_sanitize_marks_unchecked_events_disabled(): void {
		$clean = Settings::sanitize( [ 'recipients' => 'a@example.com', 'events' => [] ] );

		$this->assertFalse( $clean['events']['role_changed']['enabled'] );
	}
}
