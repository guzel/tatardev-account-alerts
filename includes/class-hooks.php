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
	public static function register(): void {
		add_action( 'user_register', [ __CLASS__, 'on_user_register' ], 10, 1 );
		add_action( 'set_user_role', [ __CLASS__, 'on_set_user_role' ], 10, 3 );
		add_action( 'wp_set_password', [ __CLASS__, 'on_wp_set_password' ], 10, 3 );
		add_action( 'profile_update', [ __CLASS__, 'on_profile_update' ], 10, 2 );
		add_action( 'delete_user', [ __CLASS__, 'on_delete_user' ], 10, 3 );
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

	public static function on_set_user_role( int $user_id, string $role, array $old_roles ): void {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}

		self::consider( new Event(
			'role_changed',
			$user_id,
			$user->user_login,
			$user->user_email,
			array_values( $old_roles ),
			[ $role ]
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
	 * Covers password changes made through wp_update_user(), which do not fire
	 * wp_set_password because wp_insert_user() only fires it when creating.
	 *
	 * @param \WP_User $old_user_data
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
