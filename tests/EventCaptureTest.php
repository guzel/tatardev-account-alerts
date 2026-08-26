<?php
use TatarDev\AccountAlerts\Hooks;
use TatarDev\AccountAlerts\Notifier;
use TatarDev\AccountAlerts\Settings;

class EventCaptureTest extends WP_UnitTestCase {
	public function set_up(): void {
		parent::set_up();
		Notifier::reset();
		Hooks::reset();

		// Watch every user on every event so these tests exercise capture,
		// not filtering. Filtering has its own tests in MatcherTest.
		update_option( Settings::OPTION, Settings::sanitize( [
			'recipients' => 'watch@example.com',
			'events'     => [
				'user_created'     => [ 'enabled' => '1', 'roles' => [], 'caps' => '' ],
				'password_changed' => [ 'enabled' => '1', 'roles' => [], 'caps' => '' ],
				'email_changed'    => [ 'enabled' => '1', 'roles' => [], 'caps' => '' ],
				'role_changed'     => [ 'enabled' => '1', 'roles' => [], 'caps' => '' ],
				'user_deleted'     => [ 'enabled' => '1', 'roles' => [], 'caps' => '' ],
			],
		] ) );
	}

	public function tear_down(): void {
		Notifier::reset();
		Hooks::reset();
		delete_option( Settings::OPTION );
		parent::tear_down();
	}

	/** @return string[] */
	private function buffered_slugs(): array {
		return array_map( fn( $e ) => $e->slug, Notifier::buffered() );
	}

	/**
	 * The slugs the plugin would report, rather than the ones it merely heard.
	 *
	 * @return string[]
	 */
	private function reported_slugs(): array {
		return array_map( fn( $e ) => $e->slug, Notifier::prepared() );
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
		$this->assertSame( '[Account Alerts] User account created', $sent[0]['subject'] );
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
		Hooks::reset();

		// A subscriber signing up matches user_created's filter. The
		// set_user_role that wp_insert_user() fires on the way does not match
		// role_changed's, which watches administrators only.
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );

		$this->assertSame( [ 'user_created' ], $this->reported_slugs() );

		Notifier::reset();
		Hooks::reset();

		// Promoting them is the mirror image: role_changed's filter matches and
		// there is no creation for user_created's to match.
		( new WP_User( $user_id ) )->set_role( 'administrator' );

		$this->assertSame( [ 'role_changed' ], $this->reported_slugs() );
	}

	public function test_changing_a_role_buffers_a_role_change_with_both_sides(): void {
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		Notifier::reset();
		Hooks::reset();

		( new WP_User( $user_id ) )->set_role( 'administrator' );

		$events = Notifier::prepared();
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
		Hooks::reset();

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
		Hooks::reset();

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
		Hooks::reset();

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
		Hooks::reset();

		( new WP_User( $user_id ) )->set_role( 'administrator' );

		$events = Notifier::prepared();
		$this->assertCount( 1, $events );
		$this->assertSame( 'role_changed', $events[0]->slug );
		$this->assertSame( [ 'subscriber', 'editor' ], $events[0]->old_roles );
		$this->assertSame( [ 'administrator' ], $events[0]->new_roles );
	}

	/**
	 * Calls $callback from $depth extra stack frames down.
	 *
	 * @param mixed ...$args Arguments for $callback.
	 * @return mixed Whatever $callback returns.
	 */
	private function from_nested_frames( int $depth, callable $callback, ...$args ) {
		if ( $depth > 0 ) {
			return $this->from_nested_frames( $depth - 1, $callback, ...$args );
		}

		return $callback( ...$args );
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
		Hooks::reset();

		( new WP_User( $user_id ) )->set_role( 'administrator' );

		$events = Notifier::prepared();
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
		Hooks::reset();

		( new TatarDev_Subclassed_User( $user_id ) )->set_role( 'administrator' );

		$events = Notifier::buffered();
		$this->assertCount( 1, $events, 'an escalation through a subclass may not be silent' );
		$this->assertSame( 'role_changed', $events[0]->slug );
		$this->assertSame( [ 'subscriber' ], $events[0]->old_roles );
		$this->assertSame( [ 'subscriber', 'administrator' ], $events[0]->new_roles );
	}

	public function test_changing_a_password_through_wp_update_user_is_captured(): void {
		$user_id = self::factory()->user->create( [ 'role' => 'editor' ] );
		Notifier::reset();
		Hooks::reset();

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
		Hooks::reset();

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
		Hooks::reset();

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
		Hooks::reset();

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
		Hooks::reset();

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
		Hooks::reset();

		wp_update_user( [
			'ID'         => $user_id,
			'user_pass'  => 'a-brand-new-password',
			'user_email' => 'fresh@example.com',
			'role'       => 'administrator',
		] );

		$role_events = array_values( array_filter(
			Notifier::prepared(),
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
		$property = new ReflectionProperty( Hooks::class, 'cache_is_stale' );
		$property->setAccessible( true );

		return (array) $property->getValue();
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
		Hooks::reset();

		( new WP_User( $user_id ) )->set_role( '' );

		$events = Notifier::prepared();
		$this->assertCount( 1, $events );
		$this->assertSame( 'role_changed', $events[0]->slug );
		$this->assertSame( [], $events[0]->new_roles );
	}

	public function test_removing_every_role_is_reported_as_none(): void {
		$user_id = self::factory()->user->create( [ 'role' => 'editor' ] );
		Notifier::reset();
		Hooks::reset();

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
		Hooks::reset();

		wp_update_user( [ 'ID' => $user_id, 'display_name' => 'Renamed' ] );

		$this->assertNotContains( 'password_changed', $this->buffered_slugs() );
	}

	public function test_changing_the_email_through_wp_update_user_captures_both_addresses(): void {
		$user_id = self::factory()->user->create( [ 'role' => 'editor', 'user_email' => 'old@example.com' ] );
		Notifier::reset();
		Hooks::reset();

		wp_update_user( [ 'ID' => $user_id, 'user_email' => 'new@example.com' ] );

		$events = array_values( array_filter(
			Notifier::buffered(),
			fn( $e ) => 'email_changed' === $e->slug
		) );

		$this->assertCount( 1, $events );
		$this->assertSame( 'old@example.com', $events[0]->old_email );
		$this->assertSame( 'new@example.com', $events[0]->user_email );
	}

	public function test_a_profile_save_that_does_not_touch_the_email_is_not_an_email_change(): void {
		$user_id = self::factory()->user->create( [ 'role' => 'editor' ] );
		Notifier::reset();
		Hooks::reset();

		wp_update_user( [ 'ID' => $user_id, 'display_name' => 'Renamed' ] );

		$this->assertNotContains( 'email_changed', $this->buffered_slugs() );
	}

	public function test_changing_both_password_and_email_in_one_call_captures_both_events(): void {
		$user_id = self::factory()->user->create( [ 'role' => 'editor', 'user_email' => 'old@example.com' ] );
		Notifier::reset();
		Hooks::reset();

		wp_update_user( [
			'ID'         => $user_id,
			'user_pass'  => 'a-brand-new-password',
			'user_email' => 'new@example.com',
		] );

		$slugs = $this->buffered_slugs();
		$this->assertContains( 'password_changed', $slugs );
		$this->assertContains( 'email_changed', $slugs );
	}

	public function test_an_email_change_for_a_user_created_this_request_is_not_suppressed(): void {
		// password_changed and role_changed are suppressed for a user created
		// this request because core's own wp_insert_user() fires their
		// underlying hooks as an intrinsic part of creation. profile_update
		// never fires during creation at all, so an email change made in a
		// separate, later call within the same request is a genuine,
		// independent change and must not be swept up by that suppression.
		// No reset() here on purpose: creation and the follow-up update must
		// share one request's buffer, which is the scenario being tested.
		$user_id = wp_insert_user( [
			'user_login' => 'freshuser',
			'user_pass'  => 'initial-pass',
			'user_email' => 'freshuser@example.com',
			'role'       => 'subscriber',
		] );

		wp_update_user( [ 'ID' => $user_id, 'user_email' => 'changed@example.com' ] );

		$this->assertContains( 'email_changed', $this->reported_slugs() );
	}

	public function test_a_password_reset_is_captured(): void {
		// The regression test for the bug Admin Notify has: reset_password()
		// goes through wp_set_password() and never fires profile_update.
		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		Notifier::reset();
		Hooks::reset();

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
		if ( ! function_exists( 'wp_password_needs_rehash' ) ) {
			$this->markTestSkipped( 'Login-time password rehashing requires wp_password_needs_rehash(), added in WP 6.8.' );
		}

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
		Hooks::reset();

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
		Hooks::reset();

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
		Hooks::reset();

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
		Hooks::reset();

		reset_password( new WP_User( $user_id ), 'a-genuinely-different-password' );

		$this->assertContains( 'password_changed', $this->buffered_slugs() );
	}

	public function test_a_password_set_without_old_user_data_is_still_reported(): void {
		// WordPress before 6.7 passes no $old_user_data, so the re-hash check is
		// impossible. The handler must fail open and report rather than go silent.
		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		Notifier::reset();
		Hooks::reset();

		do_action( 'wp_set_password', 'some-new-password', $user_id );

		$this->assertContains( 'password_changed', $this->buffered_slugs() );
	}

	public function test_a_password_set_without_old_user_data_does_not_pay_for_a_verification(): void {
		// There is nothing to verify the plaintext against, so asking is not
		// merely useless: wp_password_needs_rehash() says an empty hash needs
		// rehashing (pluggable.php:2922 — bcrypt is in use and '' carries no
		// $wp prefix), which sends every one of these into a full check. The
		// cheap emptiness test in front of it is what stops that. It is the
		// path every pre-6.7 site takes on every single password write.
		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		Notifier::reset();
		Hooks::reset();

		$calls = 0;
		$this->count_password_checks( $calls );

		do_action( 'wp_set_password', 'some-new-password', $user_id );

		$this->assertSame( 0, $calls, 'there is no previous hash to verify against' );
	}

	/**
	 * How many arguments each callback on the check_password filter asks for,
	 * read while the plugin's own capture is registered.
	 *
	 * Reading it afterwards would find nothing: the capture is taken off again
	 * before still_verifies() returns.
	 *
	 * @return int[]
	 */
	private function check_password_accepted_args(): array {
		global $wp_filter;

		$accepted = [];
		foreach ( ( $wp_filter['check_password'] ?? null )?->callbacks ?? [] as $priority => $at_priority ) {
			if ( PHP_INT_MIN !== $priority ) {
				continue;
			}

			foreach ( $at_priority as $callback ) {
				$accepted[] = (int) $callback['accepted_args'];
			}
		}

		return $accepted;
	}

	public function test_the_re_hash_capture_is_never_handed_the_plaintext(): void {
		// wp_check_password() passes the plaintext to every check_password
		// callback as the second argument. The capture wants only the first,
		// and asking for more would put the plaintext into a closure frame that
		// carries no #[\SensitiveParameter] — so any uncaught error underneath
		// it writes the password into the PHP error log with the trace.
		// WP_Hook slices the call to accepted_args, so the registration is
		// where that is decided and the only place it can be observed.
		// The gate is the guard's own precondition, not a WordPress version.
		// $old_user_data arrives in 6.7, but the guard also needs
		// wp_password_needs_rehash(), which is 6.8 — so on 6.7 exactly the
		// chain short-circuits and no verification runs to observe.
		if ( ! function_exists( 'wp_password_needs_rehash' ) ) {
			$this->markTestSkipped( 'The re-hash guard requires wp_password_needs_rehash(), added in WP 6.8.' );
		}

		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$this->downgrade_password_hash( $user_id, 'the-old-password' );
		Notifier::reset();
		Hooks::reset();

		$accepted = null;
		add_filter( 'check_password', function ( $check ) use ( &$accepted ) {
			$accepted ??= $this->check_password_accepted_args();

			return $check;
		}, PHP_INT_MIN + 1, 1 );

		reset_password( new WP_User( $user_id ), 'a-genuinely-different-password' );

		$this->assertSame(
			[ 1 ],
			$accepted,
			'the re-hash capture must ask for the filtered value alone'
		);
	}

	/**
	 * The arguments PHP would show for the plugin's password handler in a stack
	 * trace, read from inside its own call.
	 *
	 * debug_backtrace() carries argument values, and that is what an error
	 * handler, a logging plugin and every APM agent read when a request fails.
	 * Whatever this frame holds is what would be written to the log.
	 *
	 * @return array|null The frame's arguments, or null if the frame is not on
	 *                    the stack at all.
	 */
	private function password_handler_frame_args(): ?array {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Test tooling: reads the live call stack to prove a plaintext password never appears in it, not leftover debug code.
		foreach ( debug_backtrace() as $frame ) {
			if ( Hooks::class === ( $frame['class'] ?? '' )
				&& 'on_wp_set_password' === ( $frame['function'] ?? '' ) ) {
				return $frame['args'] ?? [];
			}
		}

		return null;
	}

	public function test_the_password_handler_keeps_the_plaintext_out_of_a_stack_trace(): void {
		// #[\SensitiveParameter] redaction is a PHP 8.2 runtime feature. Below
		// that, the attribute is inert: valid syntax, present on the parameter,
		// but the engine never wraps the argument in a SensitiveParameterValue.
		if ( PHP_VERSION_ID < 80200 ) {
			$this->markTestSkipped( 'SensitiveParameterValue redaction requires PHP 8.2.' );
		}

		// The plugin is handed every password the site sets. It compares one
		// against the previous hash and discards it, but a plugin frame holding
		// a plaintext argument does not need the plugin to do anything with it:
		// any uncaught error below this point writes the whole trace, arguments
		// and all, to the PHP error log — where it is readable by everyone with
		// log access and by whatever ships the logs off-site.
		//
		// The observation point is the option read the handler makes on its way
		// to buffering the event, so the frame is inspected while it is live.
		$plaintext = 'Correct-Horse-Battery-Staple-42';
		$captured  = null;

		add_filter( 'pre_option_' . Settings::OPTION, function ( $pre ) use ( &$captured ) {
			if ( null === $captured ) {
				$captured = $this->password_handler_frame_args();
			}

			return $pre;
		} );

		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		Notifier::reset();
		Hooks::reset();

		reset_password( new WP_User( $user_id ), $plaintext );

		$this->assertIsArray( $captured, 'precondition: the handler frame must have been on the stack' );
		$this->assertNotContains(
			$plaintext,
			$captured,
			'the plaintext password may never be readable in a plugin stack frame'
		);
		$this->assertInstanceOf(
			SensitiveParameterValue::class,
			$captured[0],
			'the password parameter must be redacted by #[\SensitiveParameter]'
		);
	}

	public function test_the_meta_filter_is_never_handed_the_plaintext_password(): void {
		// wp_insert_user() passes four arguments to insert_user_meta, and the
		// fourth is the raw $userdata array — plaintext user_pass and all. This
		// handler has no #[\SensitiveParameter] to keep an argument out of a
		// stack trace, so the only protection is never asking for it: it is
		// registered for three arguments, and WP_Hook slices the call to that
		// (wp-includes/class-wp-hook.php, array_slice on accepted_args).
		$plaintext = 'Correct-Horse-Battery-Staple-42';
		$probe     = new TatarDev_Meta_Filter_Probe();

		apply_filters(
			'insert_user_meta',
			[ 'nickname' => 'someone' ],
			$probe,
			true,
			[ 'user_login' => 'someone', 'user_pass' => $plaintext ]
		);

		try {
			$this->assertNotSame( '', $probe->handler_args, 'precondition: the handler must have run and read the user' );
			$this->assertStringNotContainsString( $plaintext, $probe->handler_args );
		} finally {
			// The probe answers to ID 0, so the handler noted a staleness flag
			// against it. profile_update is where such a note is discharged.
			Hooks::on_profile_update( 0, null );
		}
	}

	public function test_the_meta_filter_passes_the_user_meta_through_untouched(): void {
		// The filter is hooked to note something in passing and nothing else.
		// Returning anything but the meta it was given destroys the meta of
		// every user created or updated anywhere on the site — first name,
		// nickname, description, the lot — silently, on every request.
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );

		wp_update_user( [
			'ID'         => $user_id,
			'first_name' => 'Jo',
			'nickname'   => 'jojo',
		] );

		$this->assertSame( 'Jo', get_user_meta( $user_id, 'first_name', true ) );
		$this->assertSame( 'jojo', get_user_meta( $user_id, 'nickname', true ) );
	}

	public function test_creating_a_user_notes_no_staleness_to_discharge(): void {
		// A creation has no earlier row for the cache to be stale against, and
		// nothing discharges a note taken during one: profile_update is the last
		// statement of wp_insert_user()'s *update* branch and never fires for a
		// creation. Noting it anyway buys every registration on the site a
		// needless clean_user_cache() and the re-read that follows it.
		$flags = null;

		add_filter( 'insert_user_meta', function ( $meta ) use ( &$flags ) {
			$flags = $this->stale_cache_flags();

			return $meta;
		}, 11 );

		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );

		$this->assertIsArray( $flags, 'precondition: the filter must have run during the creation' );
		$this->assertArrayNotHasKey( $user_id, $flags );
	}

	public function test_a_role_grant_held_for_one_user_is_not_taken_back_by_another(): void {
		// Only a set_user_role for the *same* user supersedes what is being
		// held. A bulk promotion, or any plugin that announces a role change it
		// wrote itself, fires set_user_role for a different account — and a
		// standalone add_role() for the first one is a real escalation that
		// nothing else will ever report.
		$granted  = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$replaced = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		Notifier::reset();
		Hooks::reset();

		( new WP_User( $granted ) )->add_role( 'administrator' );
		do_action( 'set_user_role', $replaced, 'editor', [ 'subscriber' ] );

		$this->assertSame(
			[ $granted, $replaced ],
			array_map( fn( $e ) => $e->user_id, Notifier::prepared() ),
			'a grant held for one user may not be withdrawn by another user’s role change'
		);
	}

	public function test_a_second_user_touched_mid_burst_does_not_steal_the_first_run(): void {
		// A callback on add_user_role may change another account's roles. When
		// the run being held was kept in a single slot, that second user took
		// it over, so set_role()'s own add and remove were never withdrawn and
		// the digest reported the promotion backwards: previously
		// "Administrator, Subscriber", as though the account had held the role
		// it was in the middle of being granted.
		$promoted   = self::factory()->user->create( [ 'user_login' => 'promoted', 'role' => 'subscriber' ] );
		$bystander  = self::factory()->user->create( [ 'user_login' => 'bystander', 'role' => 'subscriber' ] );
		$interfered = false;

		add_action( 'add_user_role', function ( $user_id ) use ( &$interfered, $promoted, $bystander ) {
			if ( $user_id === $promoted && ! $interfered ) {
				$interfered = true;
				( new WP_User( $bystander ) )->add_role( 'editor' );
			}
		}, 10, 1 );

		Notifier::reset();
		Hooks::reset();
		( new WP_User( $promoted ) )->set_role( 'administrator' );

		$this->assertTrue( $interfered, 'precondition: the interfering callback must have run' );

		$for_promoted = array_values( array_filter(
			Notifier::prepared(),
			fn( $e ) => $e->user_id === $promoted && 'role_changed' === $e->slug
		) );

		$this->assertCount( 1, $for_promoted, 'set_role() must still report exactly one change' );
		$this->assertSame( [ 'subscriber' ], $for_promoted[0]->old_roles, 'the old side must not be reported backwards' );
		$this->assertSame( [ 'administrator' ], $for_promoted[0]->new_roles );
	}

	public function test_a_password_check_leaves_no_filter_behind_when_a_callback_throws(): void {
		// still_verifies() registers a capture on check_password. Any other
		// callback on that filter may throw, and the capture must not outlive
		// the call when one does.
		global $wp_filter;

		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$this->downgrade_password_hash( $user_id, 'the-old-password' );
		Notifier::reset();
		Hooks::reset();

		add_filter( 'check_password', function () {
			throw new RuntimeException( 'a third-party callback exploded' );
		}, 5 );

		try {
			reset_password( new WP_User( $user_id ), 'a-genuinely-different-password' );
		} catch ( RuntimeException $e ) {
			unset( $e );
		}

		$left = isset( $wp_filter['check_password']->callbacks[ PHP_INT_MIN ] )
			? count( $wp_filter['check_password']->callbacks[ PHP_INT_MIN ] )
			: 0;

		$this->assertSame( 0, $left, 'the capture filter must be removed even when the chain throws' );
	}

	public function test_an_earlier_grant_does_not_stop_a_later_change_being_reported_once(): void {
		// A standalone grant used to be remembered against the user until
		// something matched it, so a later set_role() naming a different role
		// found the wrong thing remembered, left its own steps in place, and
		// reported one change twice.
		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		( new WP_User( $user_id ) )->add_role( 'editor' );
		Notifier::reset();
		Hooks::reset();

		( new WP_User( $user_id ) )->remove_role( 'editor' );
		( new WP_User( $user_id ) )->set_role( '' );

		$reported = Notifier::prepared();

		$this->assertCount( 1, $reported, 'one change may not be reported twice' );
		$this->assertSame( [ 'administrator' ], $reported[0]->old_roles );
		$this->assertSame( [], $reported[0]->new_roles );
	}

	public function test_a_grant_and_a_later_change_naming_the_same_role_report_once(): void {
		// Deciding what belonged together by the role named meant two unrelated
		// runs that happened to name the same role were treated as one.
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		Notifier::reset();
		Hooks::reset();

		( new WP_User( $user_id ) )->add_role( 'administrator' );
		( new WP_User( $user_id ) )->set_role( 'administrator' );

		$reported = Notifier::prepared();

		$this->assertCount( 1, $reported );
		$this->assertContains( 'administrator', $reported[0]->old_roles,
			'the granted role must still be named' );
	}

	public function test_a_run_whose_grant_could_not_be_read_is_still_reconciled(): void {
		// The grant handler returns early when the user cannot be read. What it
		// would have recorded must not be what decides whether the rest of the
		// run is core's own; set_user_role having fired is enough.
		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		( new WP_User( $user_id ) )->add_role( 'editor' );
		Notifier::reset();
		Hooks::reset();

		do_action( 'remove_user_role', $user_id, 'editor' );
		do_action( 'set_user_role', $user_id, 'administrator', [ 'administrator', 'editor' ] );

		$this->assertCount( 1, Notifier::prepared(),
			'core’s account must replace the step even when the grant was never seen' );
	}

	public function test_a_standalone_grant_folded_into_a_later_change_is_still_named(): void {
		// A standalone add_role() and a later, unrelated set_user_role for the
		// same user are indistinguishable from the two halves of one set_role()
		// until the request ends, and where core has spoken for a user its own
		// account is the one kept. So this reports one change for that user
		// rather than two — but the role that was granted is not lost with the
		// step that announced it: core's previous set still names it, because
		// the grant had already happened when core read it.
		$granted = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$other   = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		Notifier::reset();
		Hooks::reset();

		( new WP_User( $granted ) )->add_role( 'administrator' );
		do_action( 'set_user_role', $other, 'editor', [ 'subscriber' ] );
		do_action( 'set_user_role', $granted, 'editor', [ 'subscriber', 'administrator' ] );

		$reported = Notifier::prepared();

		$this->assertSame(
			[ $granted, $other ],
			array_map( fn( $e ) => $e->user_id, $reported ),
			'core’s own account replaces the step it superseded'
		);
		$this->assertContains(
			'administrator',
			$reported[0]->old_roles,
			'the granted role must still be named, not lost with the step that announced it'
		);
	}

	public function test_a_role_change_nobody_asked_to_watch_does_not_release_another_hold(): void {
		// What is held is only ever an event that was actually buffered. An
		// event the filter rejected was never in the buffer, so holding it puts
		// a placeholder in the way of the real one: the set_user_role that
		// should have taken back the earlier user's grant finds the hold now
		// belongs to someone else and leaves it in place. The grant is then
		// reported alongside the set_user_role event that supersedes it — the
		// same change twice, one of them reconstructed the wrong way round.
		$this->watch_administrators_only();

		$watched   = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$unwatched = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		Notifier::reset();
		Hooks::reset();

		( new WP_User( $watched ) )->add_role( 'administrator' );
		$this->assertCount( 1, Notifier::prepared(), 'precondition: the grant must have been buffered' );

		( new WP_User( $unwatched ) )->add_role( 'editor' );
		$this->assertCount( 1, Notifier::prepared(), 'precondition: an editor grant must not be watched' );

		// The set_user_role that closes a run names the role the run granted —
		// administrator here, because that is what was granted above. Naming a
		// different role would make this a standalone grant followed by an
		// unrelated change, which is the case the test below covers and which
		// must keep both events.
		do_action( 'set_user_role', $watched, 'administrator', [ 'subscriber' ] );

		$events = Notifier::prepared();
		$this->assertCount( 1, $events, 'the grant set_role() fired on its way here must have been taken back' );
		$this->assertSame( [ 'subscriber' ], $events[0]->old_roles );
	}

	public function test_a_held_role_event_is_taken_back_even_when_the_user_is_already_gone(): void {
		// set_user_role supersedes what set_role() fired on its way here whether
		// or not the account can still be read. An account removed in the same
		// request otherwise leaves the add_user_role event behind, and that one
		// reconstructs the old role set from a list set_role() had already
		// rewritten — so it reports the change the wrong way round.
		global $wpdb;

		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		Notifier::reset();
		Hooks::reset();

		( new WP_User( $user_id ) )->add_role( 'administrator' );
		$this->assertCount( 1, Notifier::prepared(), 'precondition: the grant must have been buffered' );

		$wpdb->delete( $wpdb->users, [ 'ID' => $user_id ] );
		clean_user_cache( $user_id );
		$this->assertFalse( get_userdata( $user_id ), 'precondition: the account must no longer be readable' );

		do_action( 'set_user_role', $user_id, 'administrator', [ 'subscriber' ] );

		$this->assertSame( [], Notifier::prepared() );
	}

	/**
	 * How many callbacks are registered on the check_password filter.
	 */
	private function check_password_callbacks(): int {
		global $wp_filter;

		$total = 0;
		foreach ( ( $wp_filter['check_password'] ?? null )?->callbacks ?? [] as $at_priority ) {
			$total += count( $at_priority );
		}

		return $total;
	}

	public function test_a_password_verification_leaves_no_filter_behind(): void {
		// The re-hash guard registers a callback on check_password to read
		// core's own answer before any other plugin can replace it, and takes it
		// off again. Left registered it accumulates one closure per password
		// change — a bulk password rotation over 200,000 accounts leaves 200,000
		// of them on the hook — each still writing into a by-reference variable
		// belonging to a call that returned long ago.
		// The gate is the guard's own precondition, not a WordPress version.
		// $old_user_data arrives in 6.7, but the guard also needs
		// wp_password_needs_rehash(), which is 6.8 — so on 6.7 exactly the
		// chain short-circuits and no verification runs to observe.
		if ( ! function_exists( 'wp_password_needs_rehash' ) ) {
			$this->markTestSkipped( 'The re-hash guard requires wp_password_needs_rehash(), added in WP 6.8.' );
		}

		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$this->downgrade_password_hash( $user_id, 'the-old-password' );
		Notifier::reset();
		Hooks::reset();

		$calls = 0;
		$this->count_password_checks( $calls );
		$before = $this->check_password_callbacks();

		reset_password( new WP_User( $user_id ), 'a-genuinely-different-password' );

		$this->assertSame( 1, $calls, 'precondition: the re-hash guard must have run a verification' );
		$this->assertSame( $before, $this->check_password_callbacks() );
	}

	public function test_a_network_deletion_without_the_user_object_is_still_captured(): void {
		// WordPress before 5.5 passes no WP_User to wpmu_delete_user, and
		// on_delete_user() is where that is made good: the row is still there
		// when this fires, so the account can be read back. Without the re-read
		// a network deletion on those versions reports nothing at all — and
		// silent deletion of an administrator is the worst thing this plugin
		// can miss.
		$user_id = self::factory()->user->create( [
			'user_login' => 'noobject',
			'role'       => 'administrator',
		] );
		Notifier::reset();
		Hooks::reset();

		do_action( 'wpmu_delete_user', $user_id );

		$events = Notifier::buffered();
		$this->assertCount( 1, $events );
		$this->assertSame( 'user_deleted', $events[0]->slug );
		$this->assertSame( 'noobject', $events[0]->user_login );
		$this->assertSame( [ 'administrator' ], $events[0]->old_roles );
	}

	public function test_deleting_a_user_captures_their_roles_before_deletion(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';

		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		Notifier::reset();
		Hooks::reset();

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
		Hooks::reset();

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
		Hooks::reset();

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
		Hooks::reset();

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
		Hooks::reset();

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
		Hooks::reset();

		self::factory()->user->create( [ 'role' => 'subscriber' ] );

		$this->assertSame( [], $this->buffered_slugs() );
	}
}

/**
 * Stands in for the WP_User the insert_user_meta filter is passed, and reports
 * what the plugin's own frame was handed at the moment it read the ID.
 *
 * A magic property is the only observation point inside a handler that calls
 * nothing else: reading ->ID is the one thing note_stale_user_cache() does.
 * The arguments are flattened to text there and then, so a value nested inside
 * one of them cannot hide from the search, and objects are reduced to their
 * class name so this probe cannot recurse into itself.
 */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test double scoped to this test file, not meant to be reused elsewhere; not worth a file of its own.
class TatarDev_Meta_Filter_Probe {
	/** Every argument the plugin's frame carried, as text. */
	public string $handler_args = '';

	/**
	 * @param string $name The property asked for; the handler only asks for ID.
	 * @return int A user ID, which is what the handler is reading.
	 */
	public function __get( $name ) {
		unset( $name );

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Test tooling: reads the live call stack to prove no plaintext argument leaks into it, not leftover debug code.
		foreach ( debug_backtrace() as $frame ) {
			if ( Hooks::class !== ( $frame['class'] ?? '' )
				|| 'note_stale_user_cache' !== ( $frame['function'] ?? '' ) ) {
				continue;
			}

			foreach ( $frame['args'] ?? [] as $arg ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Flattening a captured frame argument to text for the assertion, not leftover debug code.
				$this->handler_args .= is_object( $arg ) ? get_class( $arg ) : var_export( $arg, true );
				$this->handler_args .= "\n";
			}

			break;
		}

		return 0;
	}
}

/**
 * A WP_User subclass carrying a set_role() of its own, as membership and
 * multi-role plugins ship. It grants a role rather than replacing one, so
 * nothing about it may be mistaken for WP_User::set_role().
 */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test double scoped to this test file, not meant to be reused elsewhere; not worth a file of its own.
class TatarDev_Subclassed_User extends WP_User {
	/**
	 * @param string $role Role name.
	 */
	public function set_role( $role ) {
		$this->add_role( $role );
	}
}
