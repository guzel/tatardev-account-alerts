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

	/**
	 * Captures the digest wp_mail() would send. Registered late on purpose, so
	 * core's own password/email change notices are not counted.
	 *
	 * @param array $sent Filled with one entry per email.
	 */
	private function capture_mail( array &$sent ): void {
		add_filter( 'pre_wp_mail', function ( $short_circuit, $atts ) use ( &$sent ) {
			$sent[] = $atts;
			return true;
		}, 10, 2 );
	}

	public function test_a_combined_update_describes_the_user_after_the_update(): void {
		// wp_update_user() fires wp_set_password() before the row is written and
		// profile_update() after it, so one password change is captured twice.
		// The digest must describe the user as they are now, not as they were.
		$user_id = self::factory()->user->create( [
			'user_login' => 'combo',
			'user_email' => 'old@example.com',
			'role'       => 'subscriber',
		] );
		Notifier::reset();

		wp_update_user( [
			'ID'         => $user_id,
			'user_pass'  => 'a-brand-new-password',
			'user_email' => 'new@example.com',
			'role'       => 'administrator',
		] );

		$sent = [];
		$this->capture_mail( $sent );
		Notifier::flush();

		$this->assertCount( 1, $sent );
		$this->assertStringContainsString(
			"Password changed\nUser: combo (new@example.com)\nRole: Administrator",
			$sent[0]['message']
		);
	}

	public function test_two_role_changes_in_one_request_report_the_final_role(): void {
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		Notifier::reset();

		$user = new WP_User( $user_id );
		$user->set_role( 'editor' );
		$user->set_role( 'administrator' );

		$sent = [];
		$this->capture_mail( $sent );
		Notifier::flush();

		$this->assertCount( 1, $sent );
		$this->assertStringContainsString( 'Previous role: Subscriber', $sent[0]['message'] );
		$this->assertStringContainsString( 'New role: Administrator', $sent[0]['message'] );
	}

	public function test_a_combined_update_captures_the_new_email_on_the_role_change(): void {
		// wp_insert_user() calls set_role() before it calls clean_user_cache(),
		// so the cached user still holds the pre-update row when the role event
		// is captured. The capture must not carry the old email.
		$user_id = self::factory()->user->create( [
			'user_login' => 'combo3',
			'user_email' => 'stale@example.com',
			'role'       => 'subscriber',
		] );
		Notifier::reset();

		wp_update_user( [
			'ID'         => $user_id,
			'user_pass'  => 'a-brand-new-password',
			'user_email' => 'fresh@example.com',
			'role'       => 'administrator',
		] );

		$role_events = array_values( array_filter(
			Notifier::buffered(),
			fn( $e ) => 'role_changed' === $e->slug
		) );

		$this->assertCount( 1, $role_events );
		$this->assertSame( 'fresh@example.com', $role_events[0]->user_email );
	}

	public function test_removing_every_role_captures_an_empty_role_set(): void {
		// The "- No role for this site -" bulk action in wp-admin/users.php
		// calls set_role( '' ). An array holding one empty string is not an
		// empty role set, and reads as a role with no name.
		$user_id = self::factory()->user->create( [ 'role' => 'editor' ] );
		Notifier::reset();

		( new WP_User( $user_id ) )->set_role( '' );

		$events = Notifier::buffered();
		$this->assertCount( 1, $events );
		$this->assertSame( 'role_changed', $events[0]->slug );
		$this->assertSame( [], $events[0]->new_roles );
	}

	public function test_removing_every_role_is_reported_as_none(): void {
		$user_id = self::factory()->user->create( [ 'role' => 'editor' ] );
		Notifier::reset();

		( new WP_User( $user_id ) )->set_role( '' );

		$sent = [];
		$this->capture_mail( $sent );
		Notifier::flush();

		$this->assertCount( 1, $sent );
		$this->assertStringContainsString( 'New role: None', $sent[0]['message'] );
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

	/**
	 * Gives a user a pre-6.8 phpass hash, as any long-lived site still has.
	 */
	private function downgrade_password_hash( int $user_id, string $plaintext ): void {
		global $wpdb;

		require_once ABSPATH . 'wp-includes/class-phpass.php';
		$hasher = new PasswordHash( 8, true );

		$wpdb->update( $wpdb->users, [ 'user_pass' => $hasher->HashPassword( $plaintext ) ], [ 'ID' => $user_id ] );
		clean_user_cache( $user_id );
	}

	public function test_a_login_that_only_rehashes_a_legacy_password_is_not_a_password_change(): void {
		// Regression guard: core calls wp_set_password() on a *successful login*
		// when the stored hash predates the bcrypt migration. Nobody changed a
		// password, so nothing may be reported.
		$plaintext = 'CorrectHorseBatteryStaple1!';
		$user_id   = self::factory()->user->create( [
			'user_login' => 'legacyhashuser',
			'role'       => 'administrator',
		] );
		$this->downgrade_password_hash( $user_id, $plaintext );

		$this->assertTrue(
			wp_password_needs_rehash( get_userdata( $user_id )->user_pass, $user_id ),
			'precondition: the stored hash must be one core wants to rehash'
		);

		Notifier::reset();

		$this->assertInstanceOf(
			WP_User::class,
			wp_authenticate_username_password( null, 'legacyhashuser', $plaintext ),
			'precondition: the login must succeed'
		);

		$this->assertNotContains( 'password_changed', $this->buffered_slugs() );
	}

	public function test_a_genuine_reset_is_still_captured_for_a_legacy_hash_user(): void {
		// The guard above must not swallow real changes for the same users.
		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$this->downgrade_password_hash( $user_id, 'the-old-password' );
		Notifier::reset();

		reset_password( new WP_User( $user_id ), 'a-genuinely-different-password' );

		$this->assertContains( 'password_changed', $this->buffered_slugs() );
	}

	public function test_a_password_set_without_old_user_data_is_still_reported(): void {
		// WordPress before 6.7 passes no $old_user_data, so the re-hash check is
		// impossible. The handler must fail open and report rather than go silent.
		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		Notifier::reset();

		do_action( 'wp_set_password', 'some-new-password', $user_id );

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
