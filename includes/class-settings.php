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

	public static function get(): array {
		$defaults = self::defaults();
		$stored   = get_option( self::OPTION );

		if ( ! is_array( $stored ) ) {
			return $defaults;
		}

		$settings = [
			'recipients' => isset( $stored['recipients'] ) && is_array( $stored['recipients'] ) && $stored['recipients']
				? $stored['recipients']
				: $defaults['recipients'],
			'events'     => [],
		];

		foreach ( $defaults['events'] as $slug => $default_config ) {
			$settings['events'][ $slug ] = isset( $stored['events'][ $slug ] ) && is_array( $stored['events'][ $slug ] )
				? array_merge( $default_config, $stored['events'][ $slug ] )
				: $default_config;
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
			array_map( 'trim', preg_split( '/[\s,]+/', (string) ( $raw['recipients'] ?? '' ) ) ),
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

			$roles = isset( $submitted['roles'] ) && is_array( $submitted['roles'] )
				? array_values( array_intersect( array_map( 'sanitize_key', $submitted['roles'] ), $valid_roles ) )
				: [];

			$caps = array_values( array_filter( array_map(
				'sanitize_key',
				array_map( 'trim', preg_split( '/[\s,]+/', (string) ( $submitted['caps'] ?? '' ) ) )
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
