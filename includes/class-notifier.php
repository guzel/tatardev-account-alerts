<?php
namespace UserWatch;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Collects matching events for the duration of one request and sends at most
 * one email when the request ends.
 */
class Notifier {
	/** @var Event[] */
	private static array $buffer = [];

	/** @var int[] User IDs created during this request. */
	private static array $created = [];

	public static function register(): void {
		add_action( 'shutdown', [ __CLASS__, 'flush' ] );
	}

	public static function add( Event $event ): void {
		self::$buffer[] = $event;
	}

	/**
	 * Record that a user was created this request, regardless of whether the
	 * user_created event matched the filter. Role and password events for that
	 * user are part of creating it, not separate changes.
	 */
	public static function mark_created( int $user_id ): void {
		self::$created[] = $user_id;
	}

	public static function reset(): void {
		self::$buffer  = [];
		self::$created = [];
	}

	/** @return Event[] */
	public static function buffered(): array {
		return self::$buffer;
	}

	public static function flush(): void {
		$events = self::prepare( self::$buffer );

		// Clear before sending so a re-entrant flush cannot send twice. The
		// created list belongs to the same batch: keeping it past a flush would
		// silently suppress a genuine later promotion of that user, which is
		// exactly what a provision-then-promote script does.
		self::$buffer  = [];
		self::$created = [];

		if ( ! $events ) {
			return;
		}

		$recipients = Settings::recipients();
		if ( ! $recipients ) {
			return;
		}

		if ( 1 === count( $events ) ) {
			$subject = self::single_subject( $events[0] );
			$message = self::describe( $events[0] );
		} else {
			$subject = sprintf(
				/* translators: %d: number of user account events. */
				__( '[User Watch] %d user account events', 'user-watch' ),
				count( $events )
			);

			$message = __( 'The following user account events occurred:', 'user-watch' ) . "\n\n"
				. implode( "\n\n" . str_repeat( '-', 40 ) . "\n\n", array_map( [ __CLASS__, 'describe' ], $events ) );
		}

		wp_mail( $recipients, $subject, $message );
	}

	/**
	 * One event per slug and user, in order of first appearance.
	 *
	 * @param Event[] $events
	 * @return Event[]
	 */
	private static function prepare( array $events ): array {
		$groups = [];

		foreach ( $events as $event ) {
			// Role and password events for a user created this request are
			// part of the creation, not independent changes.
			if ( in_array( $event->slug, [ 'role_changed', 'password_changed' ], true )
				&& in_array( $event->user_id, self::$created, true ) ) {
				continue;
			}

			// Keyed by first appearance, so the digest keeps the order the
			// events happened in.
			$groups[ $event->slug . ':' . $event->user_id ][] = $event;
		}

		return array_values( array_map( [ __CLASS__, 'collapse' ], $groups ) );
	}

	/**
	 * Reduce everything one user accumulated under one slug to a single event
	 * that is true at the end of the request.
	 *
	 * The last event holds the freshest snapshot, so that is the one described:
	 * wp_update_user() fires wp_set_password() before it writes the row and
	 * profile_update() after it, and the earlier of those two describes a user
	 * who no longer exists in that shape.
	 *
	 * A role change is the exception, because it is a transition rather than a
	 * snapshot and has to span the whole request. Its old side comes from the
	 * first event and its new side from the last, so subscriber -> editor ->
	 * administrator reports subscriber -> administrator: reporting the first
	 * transition alone would name a role the user does not have and hide the
	 * escalation behind it.
	 *
	 * @param Event[] $group Non-empty, in the order the events were buffered.
	 */
	private static function collapse( array $group ): Event {
		if ( 1 === count( $group ) ) {
			return $group[0];
		}

		$first = $group[0];
		$last  = $group[ count( $group ) - 1 ];

		return new Event(
			$last->slug,
			$last->user_id,
			$last->user_login,
			$last->user_email,
			'role_changed' === $last->slug ? $first->old_roles : $last->old_roles,
			$last->new_roles,
			$last->actor_id,
			$last->occurred_at,
			$last->actor_login,
			$last->actor_email
		);
	}

	private static function single_subject( Event $event ): string {
		$labels = Settings::events();
		$label  = $labels[ $event->slug ] ?? $event->slug;

		/* translators: %s: event label, e.g. "Role changed". */
		return sprintf( __( '[User Watch] %s', 'user-watch' ), $label );
	}

	/**
	 * Plain-text description of one event. Deliberately not escaped: this is
	 * an email body, not HTML, and esc_html() would mangle names like O'Brien.
	 */
	private static function describe( Event $event ): string {
		$labels = Settings::events();
		$label  = $labels[ $event->slug ] ?? $event->slug;

		$lines = [
			$label,
			sprintf( __( 'User: %1$s (%2$s)', 'user-watch' ), $event->user_login, $event->user_email ),
		];

		if ( 'role_changed' === $event->slug ) {
			$lines[] = sprintf(
				__( 'Previous role: %s', 'user-watch' ),
				self::role_labels( $event->old_roles )
			);
			$lines[] = sprintf(
				__( 'New role: %s', 'user-watch' ),
				self::role_labels( $event->new_roles )
			);
		} else {
			$lines[] = sprintf(
				__( 'Role: %s', 'user-watch' ),
				self::role_labels( $event->relevant_roles() )
			);
		}

		$lines[] = sprintf( __( 'Changed by: %s', 'user-watch' ), self::actor_label( $event ) );
		$lines[] = sprintf( __( 'Date (UTC): %s', 'user-watch' ), $event->occurred_at );

		return implode( "\n", $lines );
	}

	/** @param string[] $slugs */
	private static function role_labels( array $slugs ): string {
		if ( ! $slugs ) {
			return __( 'None', 'user-watch' );
		}

		$names  = wp_roles()->get_names();
		$labels = [];

		foreach ( $slugs as $slug ) {
			$labels[] = isset( $names[ $slug ] ) ? translate_user_role( $names[ $slug ] ) : $slug;
		}

		return implode( ', ', $labels );
	}

	/**
	 * Names the actor from the snapshot the event took at hook time.
	 *
	 * Looking the actor up here instead would report an administrator who
	 * deleted their own account as no actor at all, which is not merely vague
	 * but false. Only an event that carries no actor at all gets that wording.
	 */
	private static function actor_label( Event $event ): string {
		if ( $event->actor_id > 0 ) {
			if ( '' !== $event->actor_login ) {
				return sprintf( '%s (%s)', $event->actor_login, $event->actor_email );
			}

			/* translators: %d: numeric ID of the user who made the change. */
			return sprintf( __( 'user ID %d', 'user-watch' ), $event->actor_id );
		}

		return __( 'not attributable to a logged-in user', 'user-watch' );
	}
}
