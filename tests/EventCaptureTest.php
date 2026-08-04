<?php
use UserWatch\Notifier;
use UserWatch\Settings;

class EventCaptureTest extends WP_UnitTestCase {
	public function set_up(): void {
		parent::set_up();
		Notifier::reset();

		// Watch every user on every event so these tests exercise capture,
		// not filtering. Filtering has its own tests in MatcherTest.
		update_option( Settings::OPTION, Settings::sanitize( [
			'recipients' => 'watch@example.com',
			'events'     => [
				'user_created'     => [ 'enabled' => '1', 'roles' => [], 'caps' => '' ],
				'password_changed' => [ 'enabled' => '1', 'roles' => [], 'caps' => '' ],
				'role_changed'     => [ 'enabled' => '1', 'roles' => [], 'caps' => '' ],
				'user_deleted'     => [ 'enabled' => '1', 'roles' => [], 'caps' => '' ],
			],
		] ) );
	}

	public function tear_down(): void {
		Notifier::reset();
		delete_option( Settings::OPTION );
		parent::tear_down();
	}

	/** @return string[] */
	private function buffered_slugs(): array {
		return array_map( fn( $e ) => $e->slug, Notifier::buffered() );
	}

	public function test_creating_a_user_buffers_a_creation_event(): void {
		// Note: role_changed is also buffered here, because set_user_role
		// genuinely fires during creation. Suppression happens at flush time,
		// which the next test covers.
		wp_insert_user( [
			'user_login' => 'newbie',
			'user_pass'  => 'initial-pass',
			'user_email' => 'newbie@example.com',
			'role'       => 'subscriber',
		] );

		$this->assertContains( 'user_created', $this->buffered_slugs() );
	}

	public function test_creating_a_user_results_in_exactly_one_email(): void {
		$sent = [];
		add_filter( 'pre_wp_mail', function ( $sc, $atts ) use ( &$sent ) {
			$sent[] = $atts;
			return true;
		}, 10, 2 );

		wp_insert_user( [
			'user_login' => 'newbie2',
			'user_pass'  => 'initial-pass',
			'user_email' => 'newbie2@example.com',
			'role'       => 'subscriber',
		] );
		Notifier::flush();

		$this->assertCount( 1, $sent, 'A new user must produce one email, not one per underlying hook.' );
	}

	public function test_changing_a_role_buffers_a_role_change_with_both_sides(): void {
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		Notifier::reset();

		( new WP_User( $user_id ) )->set_role( 'administrator' );

		$events = Notifier::buffered();
		$this->assertCount( 1, $events );
		$this->assertSame( 'role_changed', $events[0]->slug );
		$this->assertSame( [ 'subscriber' ], $events[0]->old_roles );
		$this->assertSame( [ 'administrator' ], $events[0]->new_roles );
	}

	public function test_changing_a_password_through_wp_update_user_is_captured(): void {
		$user_id = self::factory()->user->create( [ 'role' => 'editor' ] );
		Notifier::reset();

		wp_update_user( [ 'ID' => $user_id, 'user_pass' => 'a-brand-new-password' ] );

		$this->assertContains( 'password_changed', $this->buffered_slugs() );
	}

	public function test_a_profile_save_that_does_not_touch_the_password_is_not_a_password_change(): void {
		$user_id = self::factory()->user->create( [ 'role' => 'editor' ] );
		Notifier::reset();

		wp_update_user( [ 'ID' => $user_id, 'display_name' => 'Renamed' ] );

		$this->assertNotContains( 'password_changed', $this->buffered_slugs() );
	}

	public function test_a_password_reset_is_captured(): void {
		// The regression test for the bug Admin Notify has: reset_password()
		// goes through wp_set_password() and never fires profile_update.
		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		Notifier::reset();

		reset_password( new WP_User( $user_id ), 'reset-to-this-password' );

		$this->assertContains( 'password_changed', $this->buffered_slugs() );
	}

	public function test_deleting_a_user_captures_their_roles_before_deletion(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';

		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		Notifier::reset();

		wp_delete_user( $user_id );

		$events = Notifier::buffered();
		$this->assertCount( 1, $events );
		$this->assertSame( 'user_deleted', $events[0]->slug );
		$this->assertSame( [ 'administrator' ], $events[0]->old_roles );
	}

	public function test_a_disabled_event_is_never_buffered(): void {
		update_option( Settings::OPTION, Settings::sanitize( [
			'recipients' => 'watch@example.com',
			'events'     => [
				'role_changed' => [ 'enabled' => '1', 'roles' => [], 'caps' => '' ],
			],
		] ) );

		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		Notifier::reset();

		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $user_id );

		$this->assertNotContains( 'user_deleted', $this->buffered_slugs() );
	}

	public function test_an_unwatched_role_is_filtered_out(): void {
		update_option( Settings::OPTION, Settings::sanitize( [
			'recipients' => 'watch@example.com',
			'events'     => [
				'user_created' => [ 'enabled' => '1', 'roles' => [ 'administrator' ], 'caps' => '' ],
			],
		] ) );
		Notifier::reset();

		self::factory()->user->create( [ 'role' => 'subscriber' ] );

		$this->assertSame( [], $this->buffered_slugs() );
	}
}
