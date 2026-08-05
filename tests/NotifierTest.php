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

	public function test_the_plugin_flushes_on_shutdown(): void {
		// Every other test in this file calls flush() by hand, so without this
		// the wiring that makes the plugin send anything at all is unverified:
		// dropping the add_action() turns the plugin into a silent no-op.
		//
		// register() runs once at bootstrap, so the registration is asserted
		// rather than fired. Firing `shutdown` here would also run every other
		// listener the suite has left on it, and could not be undone.
		$this->assertSame(
			10,
			has_action( 'shutdown', [ Notifier::class, 'flush' ] )
		);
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
		// Spelled out in full: 'jo' on its own is a substring of the address
		// as well as of the login, so either field alone satisfied it and
		// dropping the other from the body went unnoticed.
		$this->assertStringContainsString( 'User: jo (jo@example.com)', $this->sent[0]['message'] );
	}

	public function test_the_date_in_the_body_is_utc_whatever_the_server_timezone(): void {
		// The line is labelled "Date (UTC)". A server-local timestamp under that
		// label is worse than no timestamp: an incident timeline assembled from
		// these emails is then wrong by the site's offset, and nothing in the
		// message says so. The timezone is set explicitly and restored, because
		// a suite that happens to run in UTC cannot tell the two apart at all.
		$original = date_default_timezone_get();
		date_default_timezone_set( 'Pacific/Kiritimati' );

		try {
			$before = gmdate( 'Y-m-d H:i:s' );
			Notifier::add( $this->event( 'user_deleted' ) );
			$after = gmdate( 'Y-m-d H:i:s' );
			Notifier::flush();
		} finally {
			date_default_timezone_set( $original );
		}

		$this->assertCount( 1, $this->sent );
		$this->assertSame(
			1,
			preg_match( '/^Date \(UTC\): (.+)$/m', $this->sent[0]['message'], $matches ),
			'the body must carry a date line'
		);
		// UTC+14 puts server-local time most of a day outside this window.
		$this->assertGreaterThanOrEqual( $before, $matches[1] );
		$this->assertLessThanOrEqual( $after, $matches[1] );
	}

	public function test_the_subject_of_a_single_event_names_that_event(): void {
		Notifier::add( $this->event( 'role_changed' ) );
		Notifier::flush();

		$this->assertCount( 1, $this->sent );
		$this->assertSame( '[User Watch] Role changed', $this->sent[0]['subject'] );
	}

	public function test_two_events_send_one_digest_not_two_emails(): void {
		Notifier::add( $this->event( 'role_changed', 5 ) );
		Notifier::add( $this->event( 'role_changed', 6 ) );
		Notifier::flush();

		$this->assertCount( 1, $this->sent );
		$this->assertStringContainsString( '2', $this->sent[0]['subject'] );
	}

	public function test_exact_duplicates_are_collapsed(): void {
		// assertCount( 1, $this->sent ) proves nothing here: flush() sends at
		// most one email however many events survive deduplication. The guard
		// that did the work was `no "2 " in the subject`, which is coupled to
		// the exact digest wording — reword the digest and the collapse stops
		// being checked at all. Naming the single-event subject and counting
		// the description in the body pins the same thing without that tie.
		Notifier::add( $this->event( 'role_changed', 5 ) );
		Notifier::add( $this->event( 'role_changed', 5 ) );
		Notifier::flush();

		$this->assertCount( 1, $this->sent );
		$this->assertSame( '[User Watch] Role changed', $this->sent[0]['subject'] );
		$this->assertSame(
			1,
			substr_count( $this->sent[0]['message'], 'User: jo (jo@example.com)' )
		);
	}

	public function test_two_different_events_for_one_user_are_both_reported(): void {
		// The deduplication key is the slug *and* the user. Dropping the slug
		// from it would fold a password change and a role change on the same
		// account into one line and lose whichever came first.
		Notifier::add( new Event( 'password_changed', 5, 'jo', 'jo@example.com', [ 'administrator' ], [ 'administrator' ], 0, '2026-08-04 10:00:00' ) );
		Notifier::add( new Event( 'role_changed', 5, 'jo', 'jo@example.com', [ 'administrator' ], [ 'editor' ], 0, '2026-08-04 10:00:01' ) );
		Notifier::flush();

		$this->assertCount( 1, $this->sent );
		$this->assertSame( '[User Watch] 2 user account events', $this->sent[0]['subject'] );

		// Both events described in full, so a digest built from one of them is
		// not mistaken for a digest built from both.
		$this->assertStringContainsString(
			"Password changed\nUser: jo (jo@example.com)\nRole: Administrator",
			$this->sent[0]['message']
		);
		$this->assertStringContainsString(
			"Role changed\nUser: jo (jo@example.com)\nPrevious role: Administrator\nNew role: Editor",
			$this->sent[0]['message']
		);
	}

	public function test_a_repeated_event_is_described_from_the_latest_snapshot(): void {
		// wp_update_user() buffers the same password change twice, once from
		// before the row is written and once from after. Keeping the earlier
		// one describes a user who no longer exists in that shape.
		Notifier::add( new Event( 'password_changed', 5, 'combo', 'old@example.com', [ 'subscriber' ], [ 'subscriber' ], 0, '2026-08-04 10:00:00' ) );
		Notifier::add( new Event( 'password_changed', 5, 'combo', 'new@example.com', [ 'administrator' ], [ 'administrator' ], 0, '2026-08-04 10:00:01' ) );
		Notifier::flush();

		$this->assertCount( 1, $this->sent );
		$this->assertStringContainsString( 'User: combo (new@example.com)', $this->sent[0]['message'] );
		$this->assertStringNotContainsString( 'old@example.com', $this->sent[0]['message'] );
		$this->assertStringContainsString( 'Role: Administrator', $this->sent[0]['message'] );
		$this->assertStringContainsString( '2026-08-04 10:00:01', $this->sent[0]['message'] );
	}

	public function test_two_role_changes_report_the_span_of_the_whole_request(): void {
		Notifier::add( new Event( 'role_changed', 5, 'jo', 'jo@example.com', [ 'subscriber' ], [ 'editor' ] ) );
		Notifier::add( new Event( 'role_changed', 5, 'jo', 'jo@example.com', [ 'editor' ], [ 'administrator' ] ) );
		Notifier::flush();

		$this->assertCount( 1, $this->sent );
		$this->assertStringContainsString( 'Previous role: Subscriber', $this->sent[0]['message'] );
		$this->assertStringContainsString( 'New role: Administrator', $this->sent[0]['message'] );
		$this->assertStringNotContainsString( 'Editor', $this->sent[0]['message'] );
	}

	public function test_a_role_change_that_ends_where_it_started_is_not_reported_as_a_demotion(): void {
		Notifier::add( new Event( 'role_changed', 5, 'jo', 'jo@example.com', [ 'administrator' ], [ 'editor' ] ) );
		Notifier::add( new Event( 'role_changed', 5, 'jo', 'jo@example.com', [ 'editor' ], [ 'administrator' ] ) );
		Notifier::flush();

		$this->assertCount( 1, $this->sent );
		$this->assertStringNotContainsString( 'Previous role: Administrator', $this->sent[0]['message'] );
		$this->assertStringNotContainsString( 'New role: Administrator', $this->sent[0]['message'] );
	}

	public function test_a_role_change_never_reports_the_same_role_on_both_sides(): void {
		// A "Previous role" identical to the "New role" is not a report of a
		// change, it is a report that nothing happened — and it is emitted for
		// exactly the requests where something did.
		Notifier::add( new Event( 'role_changed', 5, 'jo', 'jo@example.com', [ 'administrator' ], [ 'editor' ] ) );
		Notifier::add( new Event( 'role_changed', 5, 'jo', 'jo@example.com', [ 'editor' ], [ 'administrator' ] ) );
		Notifier::flush();

		$this->assertCount( 1, $this->sent );
		$this->assertStringNotContainsString( 'Previous role:', $this->sent[0]['message'] );
		$this->assertStringNotContainsString( 'New role:', $this->sent[0]['message'] );
	}

	public function test_a_role_held_only_in_the_middle_of_the_request_is_still_named(): void {
		// administrator -> editor -> administrator. The net transition is a
		// no-op, so reporting only the two ends hides the window in which the
		// account was an editor.
		Notifier::add( new Event( 'role_changed', 5, 'jo', 'jo@example.com', [ 'administrator' ], [ 'editor' ] ) );
		Notifier::add( new Event( 'role_changed', 5, 'jo', 'jo@example.com', [ 'editor' ], [ 'administrator' ] ) );
		Notifier::flush();

		$this->assertCount( 1, $this->sent );
		$this->assertStringContainsString(
			'Roles during this request: Administrator, Editor',
			$this->sent[0]['message']
		);
		$this->assertStringContainsString(
			'Role at the end of the request: Administrator (unchanged from the start)',
			$this->sent[0]['message']
		);
	}

	public function test_a_role_granted_and_taken_back_in_one_request_is_still_named(): void {
		// The shape of an attacker covering their tracks: the event only
		// entered the buffer because it named administrator, and the net
		// transition subscriber -> subscriber mentions no such thing.
		Notifier::add( new Event( 'role_changed', 5, 'victim', 'victim@example.com', [ 'subscriber' ], [ 'subscriber', 'administrator' ] ) );
		Notifier::add( new Event( 'role_changed', 5, 'victim', 'victim@example.com', [ 'subscriber', 'administrator' ], [ 'subscriber' ] ) );
		Notifier::flush();

		$this->assertCount( 1, $this->sent );
		$this->assertStringContainsString(
			'Roles during this request: Subscriber, Administrator',
			$this->sent[0]['message']
		);
		$this->assertStringContainsString(
			'Role at the end of the request: Subscriber (unchanged from the start)',
			$this->sent[0]['message']
		);
	}

	public function test_a_role_granted_and_taken_back_from_a_user_with_no_other_role_is_still_named(): void {
		// Both ends of this one are the empty role set, so the net transition
		// is a no-op *and* the union is a single role. It is still a transient
		// administrator grant and may not be mistaken for nothing happening.
		Notifier::add( new Event( 'role_changed', 5, 'victim', 'victim@example.com', [], [ 'administrator' ] ) );
		Notifier::add( new Event( 'role_changed', 5, 'victim', 'victim@example.com', [ 'administrator' ], [] ) );
		Notifier::flush();

		$this->assertCount( 1, $this->sent );
		$this->assertStringContainsString(
			'Roles during this request: Administrator',
			$this->sent[0]['message']
		);
		$this->assertStringContainsString(
			'Role at the end of the request: None (unchanged from the start)',
			$this->sent[0]['message']
		);
	}

	public function test_a_role_held_before_a_no_op_re_assertion_is_still_reported(): void {
		// Both events *end* on subscriber, so judging the group by where each
		// event finished sees nothing happening at all and drops it. The second
		// event's old side says the account was an administrator when the
		// request reached it, and that is the whole of the news.
		Notifier::add( new Event( 'role_changed', 5, 'jo', 'jo@example.com', [ 'subscriber' ], [ 'subscriber' ] ) );
		Notifier::add( new Event( 'role_changed', 5, 'jo', 'jo@example.com', [ 'administrator' ], [ 'subscriber' ] ) );
		Notifier::flush();

		$this->assertCount( 1, $this->sent, 'an administrator seen on any side of any event may not be suppressed' );
		$this->assertStringContainsString(
			'Roles during this request: Subscriber, Administrator',
			$this->sent[0]['message']
		);
	}

	public function test_role_sets_that_differ_only_in_order_are_not_a_change(): void {
		// add_role() appends and set_role() replaces, so one request reaches the
		// buffer holding the same two roles in either order. A role set is
		// unordered, and reporting [Editor, Administrator] -> [Administrator,
		// Editor] as a change is an alert about nothing.
		Notifier::add( new Event(
			'role_changed',
			5,
			'jo',
			'jo@example.com',
			[ 'editor', 'administrator' ],
			[ 'administrator', 'editor' ]
		) );
		Notifier::flush();

		$this->assertSame( [], $this->sent );
	}

	public function test_a_role_repeated_in_a_set_is_not_a_change(): void {
		// WP_User::add_role() appends the slug without checking whether the user
		// already holds it, so a stored capability list can carry the same role
		// twice. One editor and two editors are the same account.
		Notifier::add( new Event(
			'role_changed',
			5,
			'jo',
			'jo@example.com',
			[ 'editor', 'editor' ],
			[ 'editor' ]
		) );
		Notifier::flush();

		$this->assertSame( [], $this->sent );
	}

	public function test_a_role_event_that_changed_nothing_at_all_is_not_reported(): void {
		// set_role() with the role the user already has, or any other caller
		// that fires set_user_role without moving anything. The account was
		// never anything but an editor, so there is nothing to disclose and an
		// alert saying so is noise.
		Notifier::add( new Event( 'role_changed', 5, 'jo', 'jo@example.com', [ 'editor' ], [ 'editor' ] ) );
		Notifier::flush();

		$this->assertSame( [], $this->sent );
	}

	public function test_repeated_role_events_that_changed_nothing_are_not_reported(): void {
		Notifier::add( new Event( 'role_changed', 5, 'jo', 'jo@example.com', [ 'editor' ], [ 'editor' ] ) );
		Notifier::add( new Event( 'role_changed', 5, 'jo', 'jo@example.com', [ 'editor' ], [ 'editor' ] ) );
		Notifier::flush();

		$this->assertSame( [], $this->sent );
	}

	public function test_a_role_event_that_changed_nothing_does_not_suppress_a_real_one(): void {
		// Dropping the no-op may not cost the digest anything else it holds.
		Notifier::add( new Event( 'role_changed', 5, 'jo', 'jo@example.com', [ 'editor' ], [ 'editor' ] ) );
		Notifier::add( new Event( 'role_changed', 6, 'sam', 'sam@example.com', [ 'subscriber' ], [ 'administrator' ] ) );
		Notifier::flush();

		$this->assertCount( 1, $this->sent );
		$this->assertSame( '[User Watch] Role changed', $this->sent[0]['subject'] );
		$this->assertStringContainsString( 'User: sam (sam@example.com)', $this->sent[0]['message'] );
		$this->assertStringNotContainsString( 'jo@example.com', $this->sent[0]['message'] );
	}

	public function test_the_no_op_rule_does_not_touch_the_other_events(): void {
		// user_created, password_changed and user_deleted deliberately carry
		// the same role set on both sides: it is a snapshot, not a transition.
		// They keep their single Role: line.
		Notifier::add( new Event( 'password_changed', 5, 'jo', 'jo@example.com', [ 'editor' ], [ 'editor' ] ) );
		Notifier::add( new Event( 'user_created', 6, 'sam', 'sam@example.com', [ 'editor' ], [ 'editor' ] ) );
		Notifier::add( new Event( 'user_deleted', 7, 'pat', 'pat@example.com', [ 'editor' ], [ 'editor' ] ) );
		Notifier::flush();

		$this->assertCount( 1, $this->sent );
		$this->assertSame( 3, substr_count( $this->sent[0]['message'], 'Role: Editor' ) );
	}

	public function test_collapsing_keeps_the_order_of_first_appearance(): void {
		Notifier::add( new Event( 'password_changed', 5, 'first', 'first@example.com', [ 'administrator' ], [ 'administrator' ] ) );
		Notifier::add( new Event( 'role_changed', 6, 'second', 'second@example.com', [ 'subscriber' ], [ 'editor' ] ) );
		Notifier::add( new Event( 'password_changed', 5, 'first', 'first@example.com', [ 'administrator' ], [ 'administrator' ] ) );
		Notifier::flush();

		$this->assertCount( 1, $this->sent );
		$this->assertLessThan(
			strpos( $this->sent[0]['message'], 'second@example.com' ),
			strpos( $this->sent[0]['message'], 'first@example.com' )
		);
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

	public function test_flush_clears_the_created_list_so_a_later_promotion_is_reported(): void {
		// Long-running processes (WP-CLI, batched REST) flush more than once.
		// Creation suppression may not outlive the flush it belongs to.
		Notifier::mark_created( 9 );
		Notifier::add( $this->event( 'user_created', 9 ) );
		Notifier::flush();

		Notifier::add( $this->event( 'role_changed', 9 ) );
		Notifier::flush();

		$this->assertCount( 2, $this->sent );
		$this->assertStringContainsString( 'Role changed', $this->sent[1]['message'] );
	}

	public function test_a_withdrawn_event_is_not_reported(): void {
		// An event buffered before it was known whether a later, authoritative
		// one would supersede it. Withdrawing it must leave the buffer as if it
		// had never been added.
		$provisional = $this->event( 'role_changed', 5 );

		Notifier::add( $provisional );
		Notifier::withdraw( $provisional );
		Notifier::flush();

		$this->assertSame( [], $this->sent );
	}

	public function test_withdrawing_an_event_leaves_the_rest_of_the_buffer_in_order(): void {
		// Withdrawal is by identity and may not take an equal-looking event
		// with it, nor disturb the order of first appearance the digest keeps.
		$first       = new Event( 'password_changed', 5, 'first', 'first@example.com', [ 'administrator' ], [ 'administrator' ] );
		$provisional = new Event( 'role_changed', 6, 'second', 'second@example.com', [ 'subscriber' ], [ 'editor' ] );
		$last        = new Event( 'role_changed', 6, 'second', 'second@example.com', [ 'subscriber' ], [ 'editor' ] );

		Notifier::add( $first );
		Notifier::add( $provisional );
		Notifier::add( $last );
		Notifier::withdraw( $provisional );

		$this->assertSame( [ $first, $last ], Notifier::buffered() );
	}

	public function test_withdrawing_takes_back_one_event_and_not_its_twin(): void {
		// The same user promoted the same way twice in one request buffers two
		// events equal in every field, right down to the second they were
		// stamped with. Superseding the later one may not take the earlier one
		// with it: a promotion that really happened would vanish from the digest
		// because a second, identical-looking one was withdrawn afterwards.
		// The timestamp is pinned so the two are genuinely equal by value and
		// only identity can tell them apart.
		$earlier = new Event( 'role_changed', 5, 'jo', 'jo@example.com', [ 'subscriber' ], [ 'administrator' ], 0, '2026-01-01 00:00:00', '', '' );
		$later   = new Event( 'role_changed', 5, 'jo', 'jo@example.com', [ 'subscriber' ], [ 'administrator' ], 0, '2026-01-01 00:00:00', '', '' );

		$this->assertEquals( $earlier, $later, 'precondition: the two events must be indistinguishable by value' );

		Notifier::add( $earlier );
		Notifier::add( $later );
		Notifier::withdraw( $later );

		$this->assertSame( [ $earlier ], Notifier::buffered() );
	}

	public function test_withdrawing_an_event_that_was_never_buffered_changes_nothing(): void {
		// The buffer can be reset between the two, and a filtered-out event is
		// never added at all.
		Notifier::add( $this->event( 'user_deleted', 5 ) );
		Notifier::withdraw( $this->event( 'role_changed', 5 ) );

		$this->assertCount( 1, Notifier::buffered() );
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

	public function test_body_names_an_actor_who_deleted_their_own_account(): void {
		// The case attribution matters most in: an administrator deletes their
		// own account, so by flush time there is nothing left to look up. The
		// event was built while they still existed and must still name them.
		require_once ABSPATH . 'wp-admin/includes/user.php';

		$actor_id = self::factory()->user->create( [
			'user_login' => 'selfdeleter',
			'user_email' => 'selfdeleter@example.com',
			'role'       => 'administrator',
		] );
		wp_set_current_user( $actor_id );

		// Built at hook time, while the actor is still in the database.
		$event = new Event( 'user_deleted', $actor_id, 'selfdeleter', 'selfdeleter@example.com', [ 'administrator' ], [] );

		wp_delete_user( $actor_id );

		// Drop whatever the real hooks buffered; this test is about the flush.
		Notifier::reset();
		Notifier::add( $event );
		Notifier::flush();

		$this->assertCount( 1, $this->sent );
		$this->assertStringContainsString(
			'Changed by: selfdeleter (selfdeleter@example.com)',
			$this->sent[0]['message']
		);
	}

	public function test_body_is_explicit_when_the_actor_is_unknown(): void {
		wp_set_current_user( 0 );

		Notifier::add( new Event( 'password_changed', 5, 'jo', 'jo@example.com', [ 'administrator' ], [ 'administrator' ] ) );
		Notifier::flush();

		$this->assertStringContainsString( 'not attributable', $this->sent[0]['message'] );
	}

	public function test_an_actor_who_could_not_be_named_is_still_reported_as_an_actor(): void {
		// There was an actor; only their name is missing. Saying the change is
		// not attributable to a logged-in user would be a false statement.
		Notifier::add( new Event( 'password_changed', 5, 'jo', 'jo@example.com', [ 'administrator' ], [ 'administrator' ], 987654 ) );
		Notifier::flush();

		$this->assertStringContainsString( 'Changed by: user ID 987654', $this->sent[0]['message'] );
		$this->assertStringNotContainsString( 'not attributable', $this->sent[0]['message'] );
	}
}
