<?php
use TatarDev\AccountAlerts\Hooks;
use TatarDev\AccountAlerts\Notifier;
use TatarDev\AccountAlerts\Settings;

class CoreMailTest extends WP_UnitTestCase {
	/** @var array<int,array> */
	private array $sent = [];

	public function set_up(): void {
		parent::set_up();
		Notifier::reset();
		Hooks::reset();
		$this->sent = [];
	}

	public function tear_down(): void {
		Notifier::reset();
		Hooks::reset();
		delete_option( Settings::OPTION );
		parent::tear_down();
	}

	/**
	 * Records the mail WordPress would send, without sending it.
	 */
	private function capture_mail(): void {
		add_filter( 'pre_wp_mail', function ( $short_circuit, $atts ) {
			$this->sent[] = $atts;
			return true;
		}, 10, 2 );
	}

	/** @param array<string,bool> $suppress */
	private function store( array $suppress ): void {
		update_option( Settings::OPTION, Settings::sanitize( [
			'recipients' => 'watch@example.com',
			'events'     => [],
			'suppress'   => array_map( fn( $on ) => $on ? '1' : '', $suppress ),
		] ) );
	}

	/** @return string[] */
	private function sent_subjects(): array {
		return array_map( fn( $m ) => $m['subject'], $this->sent );
	}

	public function test_nothing_is_suppressed_by_default(): void {
		$this->assertFalse( Settings::suppresses( 'admin_registration' ) );
		$this->assertFalse( Settings::suppresses( 'user_registration' ) );
	}

	public function test_both_of_wordpress_own_emails_are_sent_when_nothing_is_suppressed(): void {
		$this->store( [ 'admin_registration' => false, 'user_registration' => false ] );

		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$this->capture_mail();
		wp_new_user_notification( $user_id, null, 'both' );

		$this->assertCount( 2, $this->sent, 'core sends one to the admin and one to the user' );
	}

	public function test_the_admin_notice_is_held_back_when_it_is_switched_off(): void {
		$this->store( [ 'admin_registration' => true, 'user_registration' => false ] );

		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$this->capture_mail();
		wp_new_user_notification( $user_id, null, 'both' );

		$this->assertCount( 1, $this->sent, 'only the message to the new user is left' );
		$this->assertStringNotContainsString(
			'New User Registration',
			implode( ' ', $this->sent_subjects() ),
			'the administrator’s copy must not have been sent'
		);
	}

	public function test_the_message_to_the_new_user_is_held_back_when_it_is_switched_off(): void {
		$this->store( [ 'admin_registration' => false, 'user_registration' => true ] );

		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$this->capture_mail();
		wp_new_user_notification( $user_id, null, 'both' );

		$this->assertCount( 1, $this->sent, 'only the administrator’s copy is left' );
		$this->assertStringContainsString( 'New User Registration', $this->sent[0]['subject'] );
	}

	public function test_both_can_be_held_back_at_once(): void {
		$this->store( [ 'admin_registration' => true, 'user_registration' => true ] );

		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$this->capture_mail();
		wp_new_user_notification( $user_id, null, 'both' );

		$this->assertSame( [], $this->sent );
	}

	public function test_a_real_registration_sends_no_core_mail_when_both_are_off(): void {
		// The whole point, driven the way a site does it rather than by calling
		// the notification function directly.
		$this->store( [ 'admin_registration' => true, 'user_registration' => true ] );
		$this->capture_mail();

		$user_id = wp_insert_user( [
			'user_login' => 'signup',
			'user_pass'  => 'a-password-they-chose',
			'user_email' => 'signup@example.com',
			'role'       => 'subscriber',
		] );
		wp_new_user_notification( $user_id, null, 'both' );

		$this->assertIsInt( $user_id, 'the account is still created' );
		$this->assertSame( [], $this->sent, 'and WordPress sends nothing about it' );
	}

	public function test_suppression_does_not_stop_this_plugin_reporting_the_event(): void {
		// Holding back WordPress's message must not hold back the notification
		// that replaces it.
		update_option( Settings::OPTION, Settings::sanitize( [
			'recipients' => 'watch@example.com',
			'events'     => [
				'user_created' => [ 'enabled' => '1', 'roles' => [], 'caps' => '' ],
			],
			'suppress'   => [ 'admin_registration' => '1', 'user_registration' => '1' ],
		] ) );
		Notifier::reset();
		Hooks::reset();

		wp_insert_user( [
			'user_login' => 'watched',
			'user_pass'  => 'a-password',
			'user_email' => 'watched@example.com',
			'role'       => 'subscriber',
		] );

		$this->capture_mail();
		Notifier::flush();

		$this->assertCount( 1, $this->sent );
		$this->assertSame( '[Account Alerts] User account created', $this->sent[0]['subject'] );
	}

	public function test_another_plugin_saying_no_is_not_overruled(): void {
		// The filter is answered only to say no. A site that already stops one
		// of these some other way must keep that answer.
		$this->store( [ 'admin_registration' => false, 'user_registration' => false ] );

		// Earlier than this plugin's own filter on purpose. Registered after it,
		// the other answer would be the last word whatever this plugin returned,
		// and the test would pass without proving anything.
		add_filter( 'wp_send_new_user_notification_to_admin', '__return_false', 5 );

		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$this->capture_mail();
		wp_new_user_notification( $user_id, null, 'both' );

		$this->assertCount( 1, $this->sent, 'the other plugin’s refusal still stands' );
	}

	public function test_a_stored_value_that_is_not_a_boolean_is_rejected_and_sends(): void {
		// Anything but true or false is not a thing to guess at: it falls back
		// to sending, and the settings screen is told to say so.
		update_option( Settings::OPTION, [
			'recipients' => [ 'watch@example.com' ],
			'events'     => [],
			'suppress'   => [ 'admin_registration' => 'yes please' ],
		] );

		$this->assertFalse( Settings::suppresses( 'admin_registration' ) );
		$this->assertContains( 'admin_registration', Settings::rejected() );
	}

	public function test_a_suppress_key_that_is_not_an_array_is_rejected(): void {
		update_option( Settings::OPTION, [
			'recipients' => [ 'watch@example.com' ],
			'events'     => [],
			'suppress'   => 'off',
		] );

		$this->assertFalse( Settings::suppresses( 'admin_registration' ) );
		$this->assertContains( 'suppress', Settings::rejected() );
	}

	public function test_an_option_written_before_this_setting_existed_is_not_a_rejection(): void {
		// Upgrading from a release without these keys must not warn.
		update_option( Settings::OPTION, [
			'recipients' => [ 'watch@example.com' ],
			'events'     => [],
		] );

		$this->assertFalse( Settings::suppresses( 'admin_registration' ) );
		$this->assertSame( [], Settings::rejected() );
	}
}
