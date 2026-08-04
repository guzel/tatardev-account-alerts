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
		add_action( 'wp_set_password', [ __CLASS__, 'on_wp_set_password' ], 10, 2 );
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
	 * @param string $password Plaintext. Deliberately ignored and never stored.
	 */
	public static function on_wp_set_password( string $password, int $user_id ): void {
		unset( $password );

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
