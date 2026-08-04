<?php
use UserWatch\Hooks;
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
		// assertCount( 1, $sent ) cannot fail on its own — flush() sends at most
		// one email however many events are buffered — so the claim that this
		// is not "one per underlying hook" has to be made about the contents.
		// wp_insert_user() fires set_user_role and wp_set_password on the way,
		// and both belong to the creation rather than being changes of their
		// own; if they were reported the one email would be a digest.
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
		$this->assertSame( '[User Watch] User account created', $sent[0]['subject'] );
		$this->assertStringNotContainsString( 'Role changed', $sent[0]['message'] );
		$this->assertStringNotContainsString( 'Password changed', $sent[0]['message'] );
	}

	public function test_each_event_is_filtered_by_its_own_configuration(): void {
		// Every other scenario in this file gives all four events the same
		// filter, so a config lookup that ignored the slug would satisfy them
		// all. These two are configured to watch different users.
		update_option( Settings::OPTION, Settings::sanitize( [
			'recipients' => 'watch@example.com',
			'events'     => [
				'user_created' => [ 'enabled' => '1', 'roles' => [ 'subscriber' ], 'caps' => '' ],
				'role_changed' => [ 'enabled' => '1', 'roles' => [ 'administrator' ], 'caps' => '' ],
			],
		] ) );
		Notifier::reset();

		// A subscriber signing up matches user_created's filter. The
		// set_user_role that wp_insert_user() fires on the way does not match
		// role_changed's, which watches administrators only.
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );

		$this->assertSame( [ 'user_created' ], $this->buffered_slugs() );

		Notifier::reset();

		// Promoting them is the mirror image: role_changed's filter matches and
		// there is no creation for user_created's to match.
		( new WP_User( $user_id ) )->set_role( 'administrator' );

		$this->assertSame( [ 'role_changed' ], $this->buffered_slugs() );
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

	public function test_adding_a_role_is_reported_as_a_role_change(): void {
		// WP_User::add_role() fires add_user_role and nothing else, so a
		// promotion written this way — by a plugin, an mu-plugin, WP-CLI or
		// attacker code — is invisible to a set_user_role-only listener.
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		Notifier::reset();

		( new WP_User( $user_id ) )->add_role( 'administrator' );

		$events = Notifier::buffered();
		$this->assertCount( 1, $events );
		$this->assertSame( 'role_changed', $events[0]->slug );
		$this->assertSame( [ 'subscriber' ], $events[0]->old_roles );
		$this->assertSame( [ 'subscriber', 'administrator' ], $events[0]->new_roles );
	}

	public function test_removing_one_of_several_roles_is_reported_as_a_role_change(): void {
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		( new WP_User( $user_id ) )->add_role( 'editor' );
		Notifier::reset();

		( new WP_User( $user_id ) )->remove_role( 'editor' );

		$events = Notifier::buffered();
		$this->assertCount( 1, $events );
		$this->assertSame( 'role_changed', $events[0]->slug );
		$this->assertSame( [ 'subscriber', 'editor' ], $events[0]->old_roles );
		$this->assertSame( [ 'subscriber' ], $events[0]->new_roles );
	}

	public function test_a_role_added_alongside_an_existing_one_is_reported_once(): void {
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		Notifier::reset();

		( new WP_User( $user_id ) )->add_role( 'administrator' );

		$sent = [];
		$this->capture_mail( $sent );
		Notifier::flush();

		$this->assertCount( 1, $sent );
		$this->assertStringContainsString( 'Previous role: Subscriber', $sent[0]['message'] );
		$this->assertStringContainsString( 'New role: Subscriber, Administrator', $sent[0]['message'] );
	}

	public function test_set_role_is_reported_once_despite_its_internal_add_and_remove(): void {
		// WP_User::set_role() fires remove_user_role for every old role and
		// add_user_role for the new one before it fires set_user_role
		// (wp-includes/class-wp-user.php:645 and :650). Listening to those must not
		// turn one promotion into three events, nor invent an old role set that
		// already contains the new role.
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		( new WP_User( $user_id ) )->add_role( 'editor' );
		Notifier::reset();

		( new WP_User( $user_id ) )->set_role( 'administrator' );

		$events = Notifier::buffered();
		$this->assertCount( 1, $events );
		$this->assertSame( 'role_changed', $events[0]->slug );
		$this->assertSame( [ 'subscriber', 'editor' ], $events[0]->old_roles );
		$this->assertSame( [ 'administrator' ], $events[0]->new_roles );
	}

	/**
	 * Calls $fn from $depth extra stack frames down.
	 *
	 * @param mixed ...$args Arguments for $fn.
	 * @return mixed Whatever $fn returns.
	 */
	private function from_nested_frames( int $depth, callable $fn, ...$args ) {
		if ( $depth > 0 ) {
			return $this->from_nested_frames( $depth - 1, $fn, ...$args );
		}

		return $fn( ...$args );
	}

	/**
	 * Re-registers the add_user_role and remove_user_role handlers behind a
	 * chain of wrapper frames, as every plugin that dispatches hook callbacks
	 * through its own indirection produces: hook instrumentation, a
	 * membership plugin's event bus, a container-resolved listener.
	 */
	private function dispatch_role_hooks_indirectly( int $depth ): void {
		remove_action( 'add_user_role', [ Hooks::class, 'on_add_user_role' ], 10 );
		remove_action( 'remove_user_role', [ Hooks::class, 'on_remove_user_role' ], 10 );

		add_action( 'add_user_role', function ( $user_id, $role ) use ( $depth ) {
			$this->from_nested_frames( $depth, [ Hooks::class, 'on_add_user_role' ], $user_id, $role );
		}, 10, 2 );

		add_action( 'remove_user_role', function ( $user_id, $role ) use ( $depth ) {
			$this->from_nested_frames( $depth, [ Hooks::class, 'on_remove_user_role' ], $user_id, $role );
		}, 10, 2 );
	}

	public function test_a_promotion_dispatched_through_extra_frames_is_not_reported_backwards(): void {
		// set_role() rewrites the role list before it fires remove_user_role
		// and add_user_role, so a handler that reconstructs the old set from
		// the current roles reports a promotion to administrator as a user who
		// was already an administrator. Whether those two are recognised as
		// belonging to set_role() may not depend on how far away it is: five
		// frames of plugin indirection is an ordinary amount.
		$this->dispatch_role_hooks_indirectly( 5 );

		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		Notifier::reset();

		( new WP_User( $user_id ) )->set_role( 'administrator' );

		$events = Notifier::buffered();
		$this->assertCount( 1, $events, 'one promotion is one event however the hook was dispatched' );
		$this->assertSame( 'role_changed', $events[0]->slug );
		$this->assertSame( [ 'subscriber' ], $events[0]->old_roles );
		$this->assertSame( [ 'administrator' ], $events[0]->new_roles );
	}

	public function test_a_subclass_with_its_own_set_role_still_reports_the_escalation(): void {
		// A WP_User subclass with a set_role() of its own — a membership or
		// multi-role plugin's user object — is not WP_User::set_role() and
		// must not be treated as it. Here it grants a role rather than
		// replacing one, and that escalation is the whole of the news.
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		Notifier::reset();

		( new UserWatch_Subclassed_User( $user_id ) )->set_role( 'administrator' );

		$events = Notifier::buffered();
		$this->assertCount( 1, $events, 'an escalation through a subclass may not be silent' );
		$this->assertSame( 'role_changed', $events[0]->slug );
		$this->assertSame( [ 'subscriber' ], $events[0]->old_roles );
		$this->assertSame( [ 'subscriber', 'administrator' ], $events[0]->new_roles );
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

	/**
	 * Restores the filter the plugin ships with: every event on, scoped to
	 * administrators. The regression this guards is only visible under a
	 * filter, because filtering happens per raw event and collapsing happens
	 * after it.
	 */
	private function watch_administrators_only(): void {
		$events = [];
		foreach ( array_keys( Settings::events() ) as $slug ) {
			$events[ $slug ] = [ 'enabled' => '1', 'roles' => [ 'administrator' ], 'caps' => '' ];
		}

		update_option( Settings::OPTION, Settings::sanitize( [
			'recipients' => 'watch@example.com',
			'events'     => $events,
		] ) );
	}

	public function test_a_role_granted_and_taken_back_in_one_request_still_names_it(): void {
		// Both raw events name administrator, which is the only reason either
		// of them was buffered. Reporting only the two ends of the request
		// turns a transient administrator grant into "nothing happened".
		$this->watch_administrators_only();

		$user_id = self::factory()->user->create( [
			'user_login' => 'victim',
			'role'       => 'subscriber',
		] );
		Notifier::reset();

		$user = new WP_User( $user_id );
		$user->add_role( 'administrator' );
		$user->remove_role( 'administrator' );

		$sent = [];
		$this->capture_mail( $sent );
		Notifier::flush();

		$this->assertCount( 1, $sent );
		$this->assertStringContainsString( 'Administrator', $sent[0]['message'] );
		$this->assertStringContainsString(
			'Roles during this request: Subscriber, Administrator',
			$sent[0]['message']
		);
		$this->assertStringNotContainsString( 'New role: Subscriber', $sent[0]['message'] );
	}

	public function test_a_role_swapped_and_restored_in_one_request_names_the_role_in_between(): void {
		// administrator -> editor -> administrator. The window in which the
		// account was only an editor is a real change and must be visible.
		$this->watch_administrators_only();

		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		Notifier::reset();

		$user = new WP_User( $user_id );
		$user->set_role( 'editor' );
		$user->set_role( 'administrator' );

		$sent = [];
		$this->capture_mail( $sent );
		Notifier::flush();

		$this->assertCount( 1, $sent );
		$this->assertStringContainsString(
			'Roles during this request: Administrator, Editor',
			$sent[0]['message']
		);
		$this->assertStringNotContainsString( 'Previous role:', $sent[0]['message'] );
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

	/**
	 * The user IDs Hooks is still holding as having a stale cached copy.
	 *
	 * Read through reflection on purpose: the map is an implementation detail
	 * with no output of its own, and its unbounded growth is invisible from
	 * outside until the process runs out of memory.
	 *
	 * @return array<int,true>
	 */
	private function stale_cache_flags(): array {
		return (array) ( new ReflectionProperty( Hooks::class, 'cache_is_stale' ) )->getValue();
	}

	public function test_updates_that_change_no_role_leave_nothing_behind(): void {
		// Only the role handlers ever consumed a flag, so every wp_update_user()
		// that changed no role left one for the life of the process. A WP-CLI or
		// REST import touching 200,000 users accumulates 200,000 of them — in
		// exactly the long-running scenario the map exists for.
		$user_ids = self::factory()->user->create_many( 25, [ 'role' => 'subscriber' ] );

		foreach ( $user_ids as $i => $user_id ) {
			wp_update_user( [ 'ID' => $user_id, 'display_name' => 'Renamed ' . $i ] );
		}

		$this->assertSame( [], $this->stale_cache_flags() );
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

	/**
	 * Counts every wp_check_password() call, which is where the cost of the
	 * re-hash guard is. The filter is the last statement of that function, so
	 * it fires exactly once per call.
	 *
	 * @param int $calls Incremented once per password verification.
	 */
	private function count_password_checks( int &$calls ): void {
		add_filter( 'check_password', function ( $check ) use ( &$calls ) {
			++$calls;
			return $check;
		}, 10, 1 );
	}

	public function test_creating_a_user_does_not_pay_for_a_password_verification(): void {
		// wp_insert_user() builds its WP_User *after* the insert
		// (wp-includes/user.php:2559) and passes it to wp_set_password at
		// :2563, so the "old" hash is already the new one and the plaintext
		// always verifies. A bcrypt verify at a production cost factor is
		// 53-224 ms, and the answer is discarded: creation-time password
		// events are dropped when the buffer is prepared regardless.
		$calls = 0;
		$this->count_password_checks( $calls );

		wp_insert_user( [
			'user_login' => 'nocheck',
			'user_pass'  => 'initial-pass',
			'user_email' => 'nocheck@example.com',
			'role'       => 'subscriber',
		] );

		$this->assertSame( 0, $calls, 'creating a user must not cost a password verification' );
	}

	public function test_a_password_change_on_a_current_hash_does_not_pay_for_a_verification(): void {
		// Core only ever re-hashes a password whose stored hash
		// wp_password_needs_rehash() rejects. A current hash cannot be one, so
		// there is nothing for the verification to decide.
		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		Notifier::reset();

		$calls = 0;
		$this->count_password_checks( $calls );

		reset_password( new WP_User( $user_id ), 'a-genuinely-different-password' );

		$this->assertSame( 0, $calls, 'a current hash cannot be a re-hash and needs no verification' );
		$this->assertContains( 'password_changed', $this->buffered_slugs() );
	}

	public function test_a_reset_is_reported_even_when_a_plugin_passes_every_password_check(): void {
		// SSO, LDAP and master-password plugins commonly register
		// add_filter( 'check_password', '__return_true' ). Trusting that
		// filtered answer makes the Lost Password flow — the classic account
		// takeover path — report nothing at all.
		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$this->downgrade_password_hash( $user_id, 'the-old-password' );
		add_filter( 'check_password', '__return_true' );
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

	public function test_a_network_deletion_is_captured(): void {
		// wpmu_delete_user() (wp-admin/includes/ms.php:145) never fires
		// delete_user, so Network Admin -> Users -> "Delete permanently" is
		// invisible to a delete_user-only listener. It fires wpmu_delete_user
		// with the WP_User while the row is still there, which is the last
		// point at which the roles can be read.
		//
		// This install is single site, so the action is fired directly rather
		// than through wpmu_delete_user() itself; the handler is what is under
		// test, and it is reached the same way on a network install.
		$user_id = self::factory()->user->create( [
			'user_login' => 'networkadmin',
			'role'       => 'administrator',
		] );
		Notifier::reset();

		do_action( 'wpmu_delete_user', $user_id, new WP_User( $user_id ) );

		$events = Notifier::buffered();
		$this->assertCount( 1, $events );
		$this->assertSame( 'user_deleted', $events[0]->slug );
		$this->assertSame( 'networkadmin', $events[0]->user_login );
		$this->assertSame( [ 'administrator' ], $events[0]->old_roles );
	}

	public function test_a_real_network_deletion_is_captured(): void {
		// The same event through the real function rather than the raw action.
		// Only runnable on a network install: WP_MULTISITE=1 ./vendor/bin/phpunit
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Requires a network install (WP_MULTISITE=1).' );
		}

		require_once ABSPATH . 'wp-admin/includes/ms.php';

		$user_id = self::factory()->user->create( [
			'user_login' => 'realnetworkadmin',
			'role'       => 'administrator',
		] );
		Notifier::reset();

		$this->assertTrue( wpmu_delete_user( $user_id ) );
		$this->assertFalse( get_userdata( $user_id ), 'precondition: the account must really be gone' );

		$events = Notifier::buffered();
		$this->assertCount( 1, $events );
		$this->assertSame( 'user_deleted', $events[0]->slug );
		$this->assertSame( 'realnetworkadmin', $events[0]->user_login );
		$this->assertSame( [ 'administrator' ], $events[0]->old_roles );
	}

	public function test_a_single_site_deletion_still_sends_exactly_one_email(): void {
		// wp_delete_user() fires delete_user and then deleted_user, and on a
		// network install wpmu_delete_user() is a third way in. One deletion
		// must remain one report.
		require_once ABSPATH . 'wp-admin/includes/user.php';

		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		Notifier::reset();

		wp_delete_user( $user_id );

		$sent = [];
		$this->capture_mail( $sent );
		Notifier::flush();

		$this->assertCount( 1, $sent );
		$this->assertStringContainsString( 'User account deleted', $sent[0]['message'] );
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

	/**
	 * Stores an event filter exactly as given, bypassing sanitize().
	 *
	 * @param mixed $roles Whatever ends up under events[user_created][roles].
	 */
	private function store_raw_user_created_roles( $roles ): void {
		update_option( Settings::OPTION, [
			'recipients' => [ 'watch@example.com' ],
			'events'     => [
				'user_created' => [ 'enabled' => true, 'roles' => $roles, 'caps' => '' ],
			],
		] );
	}

	public function test_a_registration_survives_a_role_filter_stored_as_a_string(): void {
		// `wp option patch`, a migration, a staging-to-production option copy,
		// another plugin or direct SQL can leave a bare string where the plugin
		// expects a list. user_register is the last statement of
		// wp_insert_user() (wp-includes/user.php:2692), so a TypeError there
		// leaves a fully created user row, meta and role behind while the caller
		// sees a failure — every registration on a site with open signup 500s.
		$this->store_raw_user_created_roles( 'administrator' );

		$user_id = wp_insert_user( [
			'user_login' => 'corruptopt',
			'user_pass'  => 'initial-pass',
			'user_email' => 'corruptopt@example.com',
			'role'       => 'administrator',
		] );

		$this->assertIsInt( $user_id, 'registration must survive a malformed stored option' );
		$this->assertContains( 'user_created', $this->buffered_slugs() );
	}

	public function test_a_role_filter_stored_as_a_nested_array_does_not_watch_every_user(): void {
		// Repairing the shape by dropping what could not be read as a slug left
		// this filter empty, and an enabled event with no roles and no
		// capabilities watches every user: on a site with open registration
		// every subscriber signup started emailing the administrator.
		$this->store_raw_user_created_roles( [ [ 'administrator' ] ] );

		self::factory()->user->create( [ 'role' => 'subscriber' ] );

		$this->assertNotContains( 'user_created', $this->buffered_slugs() );
	}

	public function test_a_role_filter_stored_as_a_nested_array_still_reports_an_administrator(): void {
		// The other direction: falling back must not narrow the filter to
		// nobody, which loses every alert with nothing to show for it.
		$this->store_raw_user_created_roles( [ [ 'administrator' ] ] );

		self::factory()->user->create( [ 'role' => 'administrator' ] );

		$this->assertContains( 'user_created', $this->buffered_slugs() );
	}

	public function test_a_role_filter_stored_as_zero_does_not_narrow_to_nobody(): void {
		// 0 read as the slug "0" matches no role that exists, so an event whose
		// filter was patched to 0 stopped reporting anything at all.
		$this->store_raw_user_created_roles( 0 );

		self::factory()->user->create( [ 'role' => 'administrator' ] );

		$this->assertContains( 'user_created', $this->buffered_slugs() );
	}

	public function test_a_role_filter_stored_as_zero_does_not_watch_every_user(): void {
		$this->store_raw_user_created_roles( 0 );

		self::factory()->user->create( [ 'role' => 'subscriber' ] );

		$this->assertNotContains( 'user_created', $this->buffered_slugs() );
	}

	public function test_a_role_filter_stored_as_a_string_still_filters(): void {
		// A scalar is rejected outright, and the shipped default — watch
		// administrators — takes its place. What must not happen either way is
		// the filter being left empty: an enabled event with no roles and no
		// capabilities watches every user, so this would start reporting every
		// subscriber signup on the site.
		$this->store_raw_user_created_roles( 'administrator' );

		self::factory()->user->create( [ 'role' => 'subscriber' ] );

		$this->assertNotContains( 'user_created', $this->buffered_slugs() );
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

/**
 * A WP_User subclass carrying a set_role() of its own, as membership and
 * multi-role plugins ship. It grants a role rather than replacing one, so
 * nothing about it may be mistaken for WP_User::set_role().
 */
class UserWatch_Subclassed_User extends WP_User {
	/**
	 * @param string $role Role name.
	 */
	public function set_role( $role ) {
		$this->add_role( $role );
	}
}
