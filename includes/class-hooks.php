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

	public static function register(): void {
		add_action( 'user_register', [ __CLASS__, 'on_user_register' ], 10, 1 );
		add_action( 'set_user_role', [ __CLASS__, 'on_set_user_role' ], 10, 3 );
		add_action( 'wp_set_password', [ __CLASS__, 'on_wp_set_password' ], 10, 3 );
		add_action( 'profile_update', [ __CLASS__, 'on_profile_update' ], 10, 2 );
		add_action( 'delete_user', [ __CLASS__, 'on_delete_user' ], 10, 3 );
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
	 * Covers password resets, which never reach profile_update.
	 *
	 * WordPress also calls wp_set_password() on a *successful login*, when the
	 * stored hash predates the bcrypt migration: wp_authenticate_username_password()
	 * and wp_authenticate_email_password() do so behind wp_password_needs_rehash().
	 * That is the same password being re-hashed, not a change, and reporting it
	 * would raise a compromise-looking alert for every user of an upgraded site.
	 *
	 * The only reliable way to tell a re-hash from a change is to check the
	 * plaintext against the previous hash: if it still verifies, nothing changed.
	 * The plaintext is used for that single comparison and for nothing else — it
	 * is never assigned to an Event, logged, stored, or emailed.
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
		$is_rehash = is_object( $old_user_data )
			&& ! empty( $old_user_data->user_pass )
			&& wp_check_password( $password, $old_user_data->user_pass );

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
	 * @param \WP_User $old_user_data User data prior to the update.
	 */
	public static function on_profile_update( int $user_id, $old_user_data ): void {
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

	private static function consider( Event $event ): void {
		if ( Matcher::matches( $event, Settings::event_config( $event->slug ) ) ) {
			Notifier::add( $event );
		}
	}
}
