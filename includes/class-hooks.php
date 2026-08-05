<?php
namespace UserWatch;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adapters from WordPress core actions to Event objects.
 *
 * Every quirk of WordPress's user hooks is contained in this class. Nothing
 * downstream needs to know which core action produced an event.
 */
class Hooks {
	/**
	 * User IDs whose row wp_insert_user() has rewritten during this request
	 * without yet clearing the cache that still describes the old row.
	 *
	 * @var array<int,true>
	 */
	private static array $cache_is_stale = [];

	/**
	 * Role events already buffered by the add_user_role and remove_user_role
	 * handlers, keyed by user, kept only so that a set_user_role arriving next
	 * for that same user can take them back. Each entry records the role the
	 * run granted alongside the events themselves.
	 *
	 * @var array<int,array{granted:string,events:Event[]}>
	 */
	private static array $supersedable = [];

	public static function register(): void {
		add_action( 'user_register', [ __CLASS__, 'on_user_register' ], 10, 1 );
		add_action( 'set_user_role', [ __CLASS__, 'on_set_user_role' ], 10, 3 );
		add_action( 'add_user_role', [ __CLASS__, 'on_add_user_role' ], 10, 2 );
		add_action( 'remove_user_role', [ __CLASS__, 'on_remove_user_role' ], 10, 2 );
		add_action( 'wp_set_password', [ __CLASS__, 'on_wp_set_password' ], 10, 3 );
		add_action( 'profile_update', [ __CLASS__, 'on_profile_update' ], 10, 2 );
		add_action( 'delete_user', [ __CLASS__, 'on_delete_user' ], 10, 3 );
		add_action( 'wpmu_delete_user', [ __CLASS__, 'on_wpmu_delete_user' ], 10, 2 );

		// Three arguments, not the four core passes: the fourth is $userdata,
		// which carries the plaintext user_pass. Asking for it would put the
		// plaintext into a plugin frame that has no #[\SensitiveParameter] to
		// keep it out of a stack trace or an error log. Nothing here needs it,
		// so it is never requested. This 3 is load-bearing.
		add_filter( 'insert_user_meta', [ __CLASS__, 'note_stale_user_cache' ], 10, 3 );
	}

	/**
	 * Notes that the cached copy of a user has just been left behind by a write.
	 *
	 * wp_insert_user() writes the users row (wp-includes/user.php:2553) and then
	 * calls set_role() (:2641) while the object cache still holds the row as it
	 * was before the write — clean_user_cache() only runs afterwards, at :2646.
	 * A get_userdata() from the set_user_role hook therefore reads the old
	 * email, so a wp_update_user() that changes the email and the role in one
	 * call captures a role change against the previous address.
	 *
	 * This filter fires at :2598, after the write and before the role change,
	 * which makes it the last point at which the staleness can be recorded
	 * without a query of its own. Only updates are noted: on a creation there is
	 * no earlier row to be stale.
	 *
	 * The meta is passed straight back; nothing here changes it.
	 *
	 * @param array    $meta   Meta values and keys for the user.
	 * @param \WP_User $user   The user being created or updated.
	 * @param bool     $update Whether the user is being updated rather than created.
	 * @return array The meta, unchanged.
	 */
	public static function note_stale_user_cache( $meta, $user, $update = false ) {
		if ( $update && is_object( $user ) ) {
			self::$cache_is_stale[ (int) $user->ID ] = true;
		}

		return $meta;
	}

	/**
	 * The user as they are now, re-read only when the cache is known to be stale.
	 *
	 * Role changes made the ordinary way — WP_User::set_role(), as the Users
	 * screen does for every user in a bulk promotion — leave the users row
	 * untouched, so the cached copy is accurate and free. Paying for a query on
	 * each of those to fix the one case that needs it would be the wrong trade.
	 *
	 * @return \WP_User|false
	 */
	private static function fresh_userdata( int $user_id ) {
		if ( isset( self::$cache_is_stale[ $user_id ] ) ) {
			unset( self::$cache_is_stale[ $user_id ] );
			clean_user_cache( $user_id );
		}

		return get_userdata( $user_id );
	}

	public static function on_user_register( int $user_id ): void {
		// Recorded unconditionally, before any filtering: role and password
		// events for this user are part of the creation even when the
		// user_created event itself is switched off.
		Notifier::mark_created( $user_id );

		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}

		$roles = (array) $user->roles;

		self::consider( new Event(
			'user_created',
			$user_id,
			$user->user_login,
			$user->user_email,
			$roles,
			$roles
		) );
	}

	/**
	 * @param string $role The new role. Empty when every role is being removed:
	 *                     that is what the "No role for this site" bulk action
	 *                     in wp-admin/users.php passes.
	 */
	public static function on_set_user_role( int $user_id, string $role, array $old_roles ): void {
		// Before anything else, including the early return below: this event
		// supersedes whatever WP_User::set_role() fired on its way here, and
		// that is true whether or not the user can still be read.
		self::supersede( $user_id, $role );

		$user = self::fresh_userdata( $user_id );
		if ( ! $user ) {
			return;
		}

		self::consider( new Event(
			'role_changed',
			$user_id,
			$user->user_login,
			$user->user_email,
			array_values( $old_roles ),
			'' === $role ? [] : [ $role ]
		) );
	}

	/**
	 * Covers a role granted alongside the ones a user already has.
	 *
	 * WP_User::add_role() (wp-includes/class-wp-user.php:553-576) fires only
	 * add_user_role, never set_user_role, so a subscriber handed the
	 * administrator role this way — by a plugin, an mu-plugin, a WP-CLI script
	 * or attacker code — produces no set_user_role event at all. The user ends
	 * up with both roles and the escalation goes unreported.
	 *
	 * The action fires at :575, after the meta write and after get_role_caps()
	 * has rebuilt the role list, so the user now reads as having the new role.
	 * That makes the current roles the new side of the change, and the current
	 * roles without $role the old side.
	 *
	 * WP_User::set_role() fires this action too, where that reconstruction is
	 * wrong; hold_supersedable() explains how the two are told apart.
	 *
	 * @param int    $user_id The user who was given the role.
	 * @param string $role    The role added.
	 */
	public static function on_add_user_role( int $user_id, string $role ): void {
		$user = self::fresh_userdata( $user_id );
		if ( ! $user ) {
			return;
		}

		$new_roles = array_values( (array) $user->roles );

		self::hold_supersedable( $user_id, new Event(
			'role_changed',
			$user_id,
			$user->user_login,
			$user->user_email,
			array_values( array_diff( $new_roles, [ $role ] ) ),
			$new_roles
		), $role );
	}

	/**
	 * Covers a single role taken away while others remain.
	 *
	 * WP_User::remove_role() (wp-includes/class-wp-user.php:585-604) is the
	 * mirror of add_role() and fires only remove_user_role, at :603 — again
	 * after the write, so the role is already gone from the user by the time
	 * this runs. The old side is therefore the current roles plus $role.
	 *
	 * Reconstructing the old set that way cannot restore where $role sat in
	 * the original order, so it is appended. A role set is unordered and the
	 * notification names roles rather than positions, so nothing depends on it.
	 *
	 * WP_User::set_role() fires this action too, where that reconstruction is
	 * wrong; hold_supersedable() explains how the two are told apart.
	 *
	 * @param int    $user_id The user the role was taken from.
	 * @param string $role    The role removed.
	 */
	public static function on_remove_user_role( int $user_id, string $role ): void {
		$user = self::fresh_userdata( $user_id );
		if ( ! $user ) {
			return;
		}

		$new_roles = array_values( (array) $user->roles );

		self::hold_supersedable( $user_id, new Event(
			'role_changed',
			$user_id,
			$user->user_login,
			$user->user_email,
			array_values( array_unique( array_merge( $new_roles, [ $role ] ) ) ),
			$new_roles
		) );
	}

	/**
	 * Buffers a role grant or revocation, and remembers it in case the
	 * set_user_role that supersedes it is still to come.
	 *
	 * set_role() does not only fire set_user_role. It fires remove_user_role
	 * for every role it drops and add_user_role for the one it sets
	 * (wp-includes/class-wp-user.php:645 and :650) *before* set_user_role at
	 * :663, so one ordinary promotion reaches all three handlers.
	 *
	 * Those extra two must not be reported, and not merely because three
	 * events for one change would be two too many. set_role() rewrites
	 * $this->roles at :630 before it fires any of them, so a remove_user_role
	 * handler that reconstructs the old set from the current roles reports a
	 * user promoted to administrator as having already been an administrator
	 * beforehand — a role change the wrong way round, which is worse than one
	 * not reported at all. Only set_user_role carries the real old set.
	 *
	 * Nothing core passes says which call the action came from, so the events
	 * are buffered and taken back rather than guessed at: set_user_role for
	 * the same user, arriving next, withdraws them and reports the change
	 * itself. What is never withdrawn is a standalone add_role() or
	 * remove_role(), which fires no set_user_role at all and is reported as it
	 * stands.
	 *
	 * That the actions belong together is core's own guarantee: set_role()
	 * fires all three in one uninterrupted run for one user. Only the user ID
	 * is compared, so nothing here depends on how deep the stack is, on what
	 * a class is called, or on which of them a subclass overrides — the three
	 * ways the call stack answered this question wrongly.
	 *
	 * Held per user rather than one run at a time. A callback on add_user_role
	 * or remove_user_role is free to change a second user's roles, and a single
	 * slot would hand that user the run belonging to the first — leaving the
	 * first's events unwithdrawn and reporting the promotion the wrong way
	 * round, which is the failure this mechanism exists to prevent.
	 *
	 * Keeping one entry per user does not repeat the unbounded map this class
	 * used to carry. Every event held here is one Notifier has already
	 * buffered, so this cannot outgrow the buffer that outlives it; the map it
	 * replaced grew on updates that produced no event at all.
	 *
	 * @param string $granted The role this event granted, if it granted one.
	 */
	private static function hold_supersedable( int $user_id, Event $event, string $granted = '' ): void {
		if ( ! isset( self::$supersedable[ $user_id ] ) ) {
			self::$supersedable[ $user_id ] = [ 'granted' => '', 'events' => [] ];
		}

		// Recorded even when the event itself is filtered out. Which role the
		// run granted is how the set_user_role that follows is recognised, and
		// a watch that does not cover the new role must not cost the run the
		// only thing that identifies it.
		if ( '' !== $granted ) {
			self::$supersedable[ $user_id ]['granted'] = $granted;
		}

		if ( self::consider( $event ) ) {
			self::$supersedable[ $user_id ]['events'][] = $event;
		}
	}

	/**
	 * Takes back the role events set_role() fired on its way to set_user_role.
	 *
	 * Only this user's run is discharged. Another user's, opened from inside a
	 * callback partway through this one, is still owed its own set_user_role.
	 *
	 * Belonging together is decided on what the events say, not on when they
	 * arrived. set_role() ends by granting the role it was called with, so a
	 * run that granted that same role is the one this event is reporting, and
	 * the two are the same change seen twice. A run that granted something else
	 * is a standalone add_role() that merely concerns the same user, and
	 * withdrawing it would lose an escalation nothing else reports — a later,
	 * unrelated demotion would swallow the grant that came before it. Either
	 * way the run is closed: what one set_user_role did not supersede, the ones
	 * after it should not be able to either.
	 */
	private static function supersede( int $user_id, string $role ): void {
		$held = self::$supersedable[ $user_id ] ?? null;
		unset( self::$supersedable[ $user_id ] );

		if ( null === $held || $held['granted'] !== $role ) {
			return;
		}

		if ( $held['events'] ) {
			Notifier::withdraw( ...$held['events'] );
		}
	}

	/**
	 * Covers password resets, which never reach profile_update.
	 *
	 * WordPress also calls wp_set_password() on a *successful login*, when the
	 * stored hash predates the bcrypt migration: wp_authenticate_username_password()
	 * and wp_authenticate_email_password() do so behind wp_password_needs_rehash().
	 * That is the same password being re-hashed, not a change, and reporting it
	 * would raise a compromise-looking alert for every user of an upgraded site.
	 *
	 * Telling a re-hash from a change needs the plaintext checked against the
	 * previous hash: if it still verifies, nothing changed. The plaintext is
	 * used for that single comparison and for nothing else — it is never
	 * assigned to an Event, logged, stored, or emailed.
	 *
	 * That comparison is a full bcrypt verify, so it only runs where core
	 * would have re-hashed at all: both login paths do so behind
	 * wp_password_needs_rehash() on the stored hash (wp-includes/user.php:224
	 * and :307), and a hash core is content with can never be the old side of
	 * a re-hash. Reading the cheap precondition first also settles user
	 * creation without any verify: wp_insert_user() builds its WP_User after
	 * the insert (:2559) and passes it at :2563, so the "previous" hash there
	 * is the one just written and needs no re-hashing. Every wp_insert_user()
	 * used to pay 53-224 ms at a production cost factor for that answer, which
	 * was then discarded — creation-time password events are dropped when the
	 * buffer is prepared.
	 *
	 * @param string        $password      Plaintext. Compared once, then discarded.
	 * @param int           $user_id       The user whose password was set.
	 * @param \WP_User|null $old_user_data User data prior to the update. Added in WP 6.7;
	 *                                     null on older versions, where no re-hash check
	 *                                     is possible and the event is reported.
	 */
	public static function on_wp_set_password(
		#[\SensitiveParameter]
		string $password,
		int $user_id,
		$old_user_data = null
	): void {
		$old_hash = is_object( $old_user_data ) ? (string) $old_user_data->user_pass : '';

		$is_rehash = '' !== $old_hash
			&& wp_password_needs_rehash( $old_hash, $user_id )
			&& self::still_verifies( $password, $old_hash, $user_id );

		unset( $password );

		if ( $is_rehash ) {
			return;
		}

		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}

		self::record_password_change( $user );
	}

	/**
	 * Whether the plaintext still matches the previous hash, as WordPress
	 * itself computes that and not as a plugin would like it answered.
	 *
	 * wp_check_password() ends in the `check_password` filter
	 * (wp-includes/pluggable.php:2882), and SSO, LDAP and master-password
	 * plugins routinely register add_filter( 'check_password', '__return_true' )
	 * so that any password is accepted. Taking that answer at face value turns
	 * a "yes" into "nothing changed" and silences a genuine reset — the Lost
	 * Password flow, which is the classic account takeover path.
	 *
	 * So the filtered return value is discarded and core's own answer is read
	 * instead, captured on the way into the filter chain before any other
	 * callback has been given the chance to replace it. The callback is
	 * registered for one argument only, so it never receives the plaintext.
	 *
	 * @param string $password Plaintext. Passed to wp_check_password() and to
	 *                         nothing else.
	 * @param string $hash     The hash to check it against.
	 * @param int    $user_id  The user the hash belongs to.
	 */
	private static function still_verifies(
		#[\SensitiveParameter]
		string $password,
		string $hash,
		int $user_id
	): bool {
		$unfiltered = false;

		$capture = static function ( $check ) use ( &$unfiltered ) {
			$unfiltered = (bool) $check;

			return $check;
		};

		// Removed in a finally: another callback on this filter is entitled to
		// throw, and leaving the capture registered would outlive the call.
		add_filter( 'check_password', $capture, PHP_INT_MIN, 1 );

		try {
			wp_check_password( $password, $hash, $user_id );
		} finally {
			remove_filter( 'check_password', $capture, PHP_INT_MIN );
		}

		return $unfiltered;
	}

	/**
	 * Reports a password change by comparing the stored hash before and after
	 * the write, for the paths that change a password without announcing it.
	 *
	 * wp_update_user() is not one of them: it fires wp_set_password() itself
	 * (wp-includes/user.php:2750, since WP 6.2), so on_wp_set_password() has
	 * already reported that change by the time this runs. What is left over is
	 * every path that reaches the row through wp_insert_user() directly, which
	 * fires wp_set_password() only when creating a user (:2561) — a plugin or
	 * an importer calling wp_insert_user() with an existing ID and a new
	 * user_pass produces no other signal at all. profile_update is the last
	 * hook in wp_insert_user() that still sees both sides of the write, so the
	 * comparison is possible here and nowhere later.
	 *
	 * On wp_update_user() this does buffer the same change a second time. That
	 * is not waste: this one runs after the row is written and after the cache
	 * is cleared, so its snapshot is the one that describes the user as they
	 * now are, and Notifier::collapse() keeps it and drops the earlier one.
	 *
	 * It is also where the staleness note for this user is discharged. This
	 * action is the last statement of the update branch of wp_insert_user()
	 * (wp-includes/user.php:2659), so it fires once for every call that took
	 * the note in the first place, whether or not a role changed on the way —
	 * and it fires after clean_user_cache() at :2646, by which point the
	 * cached copy is accurate again and the note is worthless. Left in place
	 * it would never be cleared for the updates that change no role, which is
	 * most of them: a bulk import touching 200,000 users would accumulate
	 * 200,000 of them for the life of the process, and the one charged later
	 * to an unrelated role change on that user would cost a needless query.
	 *
	 * @param \WP_User $old_user_data User data prior to the update.
	 */
	public static function on_profile_update( int $user_id, $old_user_data ): void {
		unset( self::$cache_is_stale[ $user_id ] );

		$user = get_userdata( $user_id );
		if ( ! $user || ! is_object( $old_user_data ) ) {
			return;
		}

		if ( $old_user_data->user_pass === $user->user_pass ) {
			return;
		}

		self::record_password_change( $user );
	}

	/**
	 * @param \WP_User $user
	 */
	public static function on_delete_user( int $user_id, $reassign, $user ): void {
		unset( $reassign );

		if ( ! is_object( $user ) ) {
			$user = get_userdata( $user_id );
		}

		if ( ! $user ) {
			return;
		}

		$roles = (array) $user->roles;

		self::consider( new Event(
			'user_deleted',
			$user_id,
			$user->user_login,
			$user->user_email,
			$roles,
			$roles
		) );
	}

	/**
	 * Covers deletion of an account from a network install.
	 *
	 * Network Admin -> Users -> "Delete permanently" goes through
	 * wpmu_delete_user() (wp-admin/includes/ms.php:145), which never fires
	 * delete_user: an administrator can be erased from a network without a
	 * delete_user listener hearing anything. It fires wpmu_delete_user at :173
	 * and deleted_user at :211.
	 *
	 * wpmu_delete_user is the one to take. It fires before the row is removed,
	 * so the roles can be read whether or not the WP_User is passed, whereas
	 * deleted_user fires after the delete and after clean_user_cache(), where
	 * the only surviving description of the user is the object in the argument
	 * — and that argument only carries a WP_User since WP 5.5.
	 *
	 * deleted_user is deliberately not hooked as well: it fires on both paths,
	 * so hooking it would buffer a second event for every single-site deletion,
	 * where wp_delete_user() fires delete_user and deleted_user in turn.
	 *
	 * remove_user_from_blog() is not hooked either. It removes a user from one
	 * site of a network and leaves the account in place, which is a different
	 * event from the one this reports; wpmu_delete_user() calls it once per
	 * site, so hooking it would also report an account deletion once per site
	 * the user belonged to.
	 *
	 * @param int      $user_id ID of the user about to be deleted.
	 * @param \WP_User $user    The user about to be deleted. Passed since WP 5.5;
	 *                          on_delete_user() re-reads the row without it, which
	 *                          still works here because the row is still there.
	 */
	public static function on_wpmu_delete_user( int $user_id, $user = null ): void {
		self::on_delete_user( $user_id, null, $user );
	}

	/**
	 * @param \WP_User $user
	 */
	private static function record_password_change( $user ): void {
		$roles = (array) $user->roles;

		self::consider( new Event(
			'password_changed',
			(int) $user->ID,
			$user->user_login,
			$user->user_email,
			$roles,
			$roles
		) );
	}

	/**
	 * @return bool Whether the event passed the filter and was buffered.
	 */
	private static function consider( Event $event ): bool {
		if ( ! Matcher::matches( $event, Settings::event_config( $event->slug ) ) ) {
			return false;
		}

		Notifier::add( $event );

		return true;
	}
}
