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

		// Clear before sending so a re-entrant flush cannot send twice.
		self::$buffer = [];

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
	 * @param Event[] $events
	 * @return Event[]
	 */
	private static function prepare( array $events ): array {
		$kept = [];
		$seen = [];

		foreach ( $events as $event ) {
			// Role and password events for a user created this request are
			// part of the creation, not independent changes.
			if ( in_array( $event->slug, [ 'role_changed', 'password_changed' ], true )
				&& in_array( $event->user_id, self::$created, true ) ) {
				continue;
			}

			$key = $event->slug . ':' . $event->user_id;
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}

			$seen[ $key ] = true;
			$kept[]       = $event;
		}

		return $kept;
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

		$lines[] = sprintf( __( 'Changed by: %s', 'user-watch' ), self::actor_label( $event->actor_id ) );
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

	private static function actor_label( int $actor_id ): string {
		if ( $actor_id > 0 ) {
			$actor = get_userdata( $actor_id );
			if ( $actor ) {
				return sprintf( '%s (%s)', $actor->user_login, $actor->user_email );
			}
		}

		return __( 'not attributable to a logged-in user', 'user-watch' );
	}
}
