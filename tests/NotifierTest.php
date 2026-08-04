<?php
use UserWatch\Event;
use UserWatch\Notifier;
use UserWatch\Settings;

class NotifierTest extends WP_UnitTestCase {
	/** @var array<int,array> */
	private array $sent = [];

	public function set_up(): void {
		parent::set_up();
		Notifier::reset();
		$this->sent = [];

		add_filter( 'pre_wp_mail', function ( $short_circuit, $atts ) {
			$this->sent[] = $atts;
			return true;
		}, 10, 2 );
	}

	public function tear_down(): void {
		Notifier::reset();
		delete_option( Settings::OPTION );
		parent::tear_down();
	}

	private function event( string $slug, int $user_id = 5 ): Event {
		return new Event( $slug, $user_id, 'jo', 'jo@example.com', [], [ 'administrator' ] );
	}

	public function test_flushing_an_empty_buffer_sends_nothing(): void {
		Notifier::flush();

		$this->assertSame( [], $this->sent );
	}

	public function test_single_event_sends_one_plain_email(): void {
		Notifier::add( $this->event( 'user_deleted' ) );
		Notifier::flush();

		$this->assertCount( 1, $this->sent );
		$this->assertSame( [ get_option( 'admin_email' ) ], $this->sent[0]['to'] );
		$this->assertStringContainsString( 'jo', $this->sent[0]['message'] );
	}

	public function test_two_events_send_one_digest_not_two_emails(): void {
		Notifier::add( $this->event( 'role_changed', 5 ) );
		Notifier::add( $this->event( 'role_changed', 6 ) );
		Notifier::flush();

		$this->assertCount( 1, $this->sent );
		$this->assertStringContainsString( '2', $this->sent[0]['subject'] );
	}

	public function test_exact_duplicates_are_collapsed(): void {
		Notifier::add( $this->event( 'role_changed', 5 ) );
		Notifier::add( $this->event( 'role_changed', 5 ) );
		Notifier::flush();

		$this->assertCount( 1, $this->sent );
		$this->assertStringNotContainsString( '2 ', $this->sent[0]['subject'] );
	}

	public function test_role_change_is_suppressed_for_a_user_created_this_request(): void {
		Notifier::mark_created( 9 );
		Notifier::add( $this->event( 'user_created', 9 ) );
		Notifier::add( $this->event( 'role_changed', 9 ) );
		Notifier::flush();

		$this->assertCount( 1, $this->sent );
		$this->assertStringNotContainsString( 'Role changed', $this->sent[0]['message'] );
	}

	public function test_password_change_is_suppressed_for_a_user_created_this_request(): void {
		Notifier::mark_created( 9 );
		Notifier::add( $this->event( 'password_changed', 9 ) );
		Notifier::flush();

		$this->assertSame( [], $this->sent );
	}

	public function test_creation_suppression_applies_even_when_user_created_is_disabled(): void {
		// The regression guard: nothing is buffered for user_created here.
		Notifier::mark_created( 9 );
		Notifier::add( $this->event( 'role_changed', 9 ) );
		Notifier::flush();

		$this->assertSame( [], $this->sent );
	}

	public function test_role_change_for_an_untouched_user_is_not_suppressed(): void {
		Notifier::mark_created( 9 );
		Notifier::add( $this->event( 'role_changed', 11 ) );
		Notifier::flush();

		$this->assertCount( 1, $this->sent );
	}

	public function test_flush_clears_the_buffer_so_it_cannot_send_twice(): void {
		Notifier::add( $this->event( 'user_deleted' ) );
		Notifier::flush();
		Notifier::flush();

		$this->assertCount( 1, $this->sent );
	}

	public function test_email_goes_to_every_configured_recipient(): void {
		update_option( Settings::OPTION, Settings::sanitize( [
			'recipients' => 'one@example.com, two@example.com',
			'events'     => [],
		] ) );

		Notifier::add( $this->event( 'user_deleted' ) );
		Notifier::flush();

		$this->assertSame( [ 'one@example.com', 'two@example.com' ], $this->sent[0]['to'] );
	}

	public function test_body_names_the_actor_when_one_is_known(): void {
		$actor = self::factory()->user->create( [ 'user_login' => 'admin_jane' ] );
		wp_set_current_user( $actor );

		Notifier::add( new Event( 'user_deleted', 5, 'jo', 'jo@example.com', [ 'administrator' ], [] ) );
		Notifier::flush();

		$this->assertStringContainsString( 'admin_jane', $this->sent[0]['message'] );
	}

	public function test_body_is_explicit_when_the_actor_is_unknown(): void {
		wp_set_current_user( 0 );

		Notifier::add( new Event( 'password_changed', 5, 'jo', 'jo@example.com', [ 'administrator' ], [ 'administrator' ] ) );
		Notifier::flush();

		$this->assertStringContainsString( 'not attributable', $this->sent[0]['message'] );
	}
}
