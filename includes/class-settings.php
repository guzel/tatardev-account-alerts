<?php
namespace UserWatch;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Settings {
	const OPTION = 'user_watch_settings';

	/**
	 * The event catalog. Single source of truth for which events exist.
	 */
	public static function events(): array {
		return [
			'user_created'     => __( 'User account created', 'user-watch' ),
			'password_changed' => __( 'Password changed', 'user-watch' ),
			'role_changed'     => __( 'Role changed', 'user-watch' ),
			'user_deleted'     => __( 'User account deleted', 'user-watch' ),
		];
	}

	public static function defaults(): array {
		$events = [];
		foreach ( array_keys( self::events() ) as $slug ) {
			$events[ $slug ] = [
				'enabled' => true,
				'roles'   => [ 'administrator' ],
				'caps'    => [],
			];
		}

		return [
			'recipients' => [ get_option( 'admin_email' ) ],
			'events'     => $events,
		];
	}

	/**
	 * Coerces a stored or submitted value into a list of non-empty strings.
	 *
	 * The option is not only ever written by sanitize(). WP-CLI's
	 * `wp option patch`, a migration, a staging-to-production copy, another
	 * plugin or direct SQL can all leave a bare string where this code expects
	 * a list, and a hand-built POST can do the same to a submitted field.
	 *
	 * A scalar is read as the value whoever wrote it meant rather than thrown
	 * away. Discarding it would empty the filter, and an enabled event with no
	 * roles and no capabilities watches every user — so repairing the shape
	 * would silently widen what is reported, which is the more surprising
	 * outcome for an admin looking at the settings screen. Splitting on commas
	 * and whitespace is how the capability field is typed in, and is lossless
	 * for role slugs, which sanitize_key() leaves neither commas nor spaces in.
	 *
	 * Nested arrays, objects and null have no reading as a slug and are
	 * dropped. Guarding them here also keeps sanitize_key() off values it
	 * cannot take: its is_scalar() guard only arrived in WP 6.6, and this
	 * plugin supports 6.2.
	 *
	 * @param mixed $value Whatever was stored or submitted.
	 * @return string[] A re-indexed list with no empty and no duplicate entries.
	 */
	private static function string_list( $value ): array {
		if ( is_scalar( $value ) ) {
			$value = preg_split( '/[\s,]+/', (string) $value );
		}

		if ( ! is_array( $value ) ) {
			return [];
		}

		$list = [];
		foreach ( $value as $item ) {
			if ( ! is_scalar( $item ) ) {
				continue;
			}

			$item = trim( (string) $item );
			if ( '' !== $item ) {
				$list[] = $item;
			}
		}

		return array_values( array_unique( $list ) );
	}

	/**
	 * The settings, guaranteed to be structurally valid whatever is stored.
	 *
	 * Every event config comes back with a bool `enabled` and string lists for
	 * `roles` and `caps`, and `recipients` comes back as a list of addresses
	 * that is_email() accepts. Callers downstream — array_intersect() in the
	 * matcher, in_array() on the settings screen, wp_mail() in the notifier —
	 * take these on trust, and a malformed option reaching any of them is fatal
	 * or silent rather than merely wrong.
	 */
	public static function get(): array {
		$defaults = self::defaults();
		$stored   = get_option( self::OPTION );

		if ( ! is_array( $stored ) ) {
			return $defaults;
		}

		// An address the option was handed directly can be an empty string, and
		// wp_mail( [ '' ], ... ) fails silently, losing every notification.
		$recipients = array_values( array_filter(
			self::string_list( $stored['recipients'] ?? null ),
			'is_email'
		) );

		$settings = [
			'recipients' => $recipients ?: $defaults['recipients'],
			'events'     => [],
		];

		// Read once, and only if it is safe to subscript: taking an offset off a
		// stored object is a fatal in its own right, which ?? does not suppress.
		$stored_events = isset( $stored['events'] ) && is_array( $stored['events'] )
			? $stored['events']
			: [];

		foreach ( $defaults['events'] as $slug => $default_config ) {
			$config = $stored_events[ $slug ] ?? null;

			if ( ! is_array( $config ) ) {
				$settings['events'][ $slug ] = $default_config;
				continue;
			}

			// Merged first so an absent key still falls back to its default,
			// then normalised so a present one cannot be the wrong type.
			$config = array_merge( $default_config, $config );

			$settings['events'][ $slug ] = [
				'enabled' => ! empty( $config['enabled'] ),
				'roles'   => self::string_list( $config['roles'] ),
				'caps'    => self::string_list( $config['caps'] ),
			];
		}

		return $settings;
	}

	public static function event_config( string $slug ): array {
		$settings = self::get();

		return $settings['events'][ $slug ] ?? [ 'enabled' => false, 'roles' => [], 'caps' => [] ];
	}

	public static function recipients(): array {
		return self::get()['recipients'];
	}

	/**
	 * @param array $raw Unslashed $_POST-shaped input.
	 */
	public static function sanitize( array $raw ): array {
		$valid_roles = array_keys( wp_roles()->get_names() );

		$recipients = array_values( array_filter(
			self::string_list( $raw['recipients'] ?? null ),
			'is_email'
		) );

		if ( ! $recipients ) {
			$recipients = [ get_option( 'admin_email' ) ];
		}

		$events = [];
		foreach ( array_keys( self::events() ) as $slug ) {
			$submitted = $raw['events'][ $slug ] ?? null;

			if ( ! is_array( $submitted ) ) {
				$events[ $slug ] = [ 'enabled' => false, 'roles' => [], 'caps' => [] ];
				continue;
			}

			$roles = array_values( array_unique( array_intersect(
				array_map( 'sanitize_key', self::string_list( $submitted['roles'] ?? null ) ),
				$valid_roles
			) ) );

			// The capability field is a comma-separated text input, but a
			// hand-built request can post events[<slug>][caps][] instead.
			// Casting that to a string warns — inside persist(), before
			// wp_safe_redirect(), so with display_errors on the redirect breaks
			// — and stores the meaningless capability "array", which matches no
			// role, silently switching the event off behind a "Settings saved."
			$caps = array_values( array_unique( array_filter(
				array_map( 'sanitize_key', self::string_list( $submitted['caps'] ?? null ) )
			) ) );

			$events[ $slug ] = [
				'enabled' => ! empty( $submitted['enabled'] ),
				'roles'   => $roles,
				'caps'    => $caps,
			];
		}

		return [ 'recipients' => $recipients, 'events' => $events ];
	}
}
