<?php
namespace TatarDev\AccountAlerts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Decides whether an event's user falls inside an event's configured filter.
 *
 * Pure apart from reading the global role definitions. Capabilities are
 * resolved from the role objects rather than from a live WP_User, so this
 * still works for a user who is about to be deleted.
 */
class Matcher {
	public static function matches( Event $event, array $config ): bool {
		if ( empty( $config['enabled'] ) ) {
			return false;
		}

		$roles = $config['roles'] ?? [];
		$caps  = $config['caps'] ?? [];

		// An enabled event with no filter at all watches every user.
		if ( ! $roles && ! $caps ) {
			return true;
		}

		$relevant = $event->relevant_roles();

		if ( $roles && array_intersect( $relevant, $roles ) ) {
			return true;
		}

		if ( $caps && array_intersect( self::capabilities_for_roles( $relevant ), $caps ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Every capability granted by any of the given roles.
	 *
	 * @param string[] $role_slugs
	 * @return string[]
	 */
	public static function capabilities_for_roles( array $role_slugs ): array {
		$granted = [];

		foreach ( $role_slugs as $slug ) {
			$role = wp_roles()->get_role( $slug );
			if ( ! $role ) {
				continue;
			}

			// A capability present but set to false is denied, not granted.
			$granted = array_merge( $granted, array_keys( array_filter( $role->capabilities ) ) );
		}

		return array_values( array_unique( $granted ) );
	}
}
