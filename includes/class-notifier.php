<?php
namespace TatarDev\AccountAlerts;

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

	/**
	 * Users created during this request, as keys.
	 *
	 * Keyed rather than listed because both of these are written once per
	 * announcement and read once per group: a list repeats a user for every
	 * announcement about them and is scanned end to end for every group, which
	 * on a bulk operation is a cost that grows with the square of its size.
	 *
	 * @var array<int,true>
	 */
	private static array $created = [];

	/**
	 * Users core reported a role change for during this request, as keys.
	 *
	 * Recorded whether or not an event followed, so this counts announcements
	 * rather than events and can hold users the buffer never did — a role
	 * change nobody asked to watch still means core spoke. One key per user
	 * keeps that bounded by the users a request touches.
	 *
	 * @var array<int,true>
	 */
	private static array $core_role_reports = [];

	public static function register(): void {
		add_action( 'shutdown', [ __CLASS__, 'flush' ] );
	}

	public static function add( Event $event ): void {
		self::$buffer[] = $event;
	}

	/**
	 * Record that core reported a role change for this user itself.
	 *
	 * Whether the role actions WP_User::set_role() fires on its way are its own
	 * or standalone cannot be answered when they arrive — nothing core passes
	 * distinguishes them, and every attempt to guess from the order they came
	 * in, or from the stack they came through, was wrong in some other case.
	 *
	 * By the end of the request it is not a guess. Either set_user_role fired
	 * for this user or it did not, and where it did, its account of the change
	 * is the one core gave the real previous roles to. So the question is asked
	 * once, at flush, against a set of events that is finished.
	 *
	 * Recorded regardless of whether an event followed: a user who cannot be
	 * read, or a change the filter rejects, still means core spoke for them.
	 */
	public static function mark_core_role_report( int $user_id ): void {
		self::$core_role_reports[ $user_id ] = true;
	}

	/**
	 * Record that a user was created this request, regardless of whether the
	 * user_created event matched the filter. Role and password events for that
	 * user are part of creating it, not separate changes.
	 */
	public static function mark_created( int $user_id ): void {
		self::$created[ $user_id ] = true;
	}

	public static function reset(): void {
		self::$buffer            = [];
		self::$created           = [];
		self::$core_role_reports = [];
	}

	/**
	 * Everything captured so far, before anything is reconciled.
	 *
	 * @return Event[]
	 */
	public static function buffered(): array {
		return self::$buffer;
	}

	/**
	 * What flush() would report if the request ended now, without sending.
	 *
	 * The buffer is the raw record of what core announced; several of those
	 * announcements describe one change, and which of them is true is only
	 * settled once the request is over. Anything asking what the plugin
	 * reports, rather than what it heard, wants this.
	 *
	 * @return Event[]
	 */
	public static function prepared(): array {
		return self::prepare( self::$buffer );
	}

	public static function flush(): void {
		$events = self::prepare( self::$buffer );

		// Clear before sending so a re-entrant flush cannot send twice. The
		// created list belongs to the same batch: keeping it past a flush would
		// silently suppress a genuine later promotion of that user, which is
		// exactly what a provision-then-promote script does.
		self::$buffer            = [];
		self::$created           = [];
		self::$core_role_reports = [];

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
				__( '[Account Alerts] %d user account events', 'tatardev-account-alerts' ),
				count( $events )
			);

			$message = __( 'The following user account events occurred:', 'tatardev-account-alerts' ) . "\n\n"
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
				&& isset( self::$created[ $event->user_id ] ) ) {
				continue;
			}

			// Keyed by first appearance, so the digest keeps the order the
			// events happened in.
			$groups[ $event->slug . ':' . $event->user_id ][] = $event;
		}

		$prepared = [];

		foreach ( $groups as $group ) {
			if ( 'role_changed' === $group[0]->slug ) {
				$group = self::core_account_of( $group );

				if ( ! $group || self::never_moved( $group ) ) {
					continue;
				}
			}

			$prepared[] = self::collapse( $group );
		}

		return $prepared;
	}

	/**
	 * The group as core told it, where core told it at all.
	 *
	 * WP_User::set_role() fires add_user_role and remove_user_role on its way
	 * to set_user_role, and those two name only the role that moved, so the set
	 * it moved from has to be reconstructed from the roles the user holds now —
	 * which set_role() has already replaced. The reconstruction is therefore
	 * wrong for exactly the events set_role() fired, and right for a standalone
	 * add_role() or remove_role(), which fires no set_user_role at all.
	 *
	 * Nothing distinguishes them as they arrive. What distinguishes them is
	 * whether set_user_role ever came for that user, and by the time the buffer
	 * is prepared that is settled. Where it came, core's own account replaces
	 * the steps it took; where it never came, the reconstruction is all there
	 * is and it stands.
	 *
	 * The cost is a standalone add_role() or remove_role() that happens to
	 * share a request with an unrelated set_role() for the same user: its step
	 * is dropped as though it had been part of that call. A grant survives the
	 * fold, because it had already happened when core read the previous roles
	 * and so is named in them. A removal does not: core read the roles after it,
	 * so a role given up earlier in the request goes unmentioned. Reporting both
	 * steps instead would mean reporting the reconstruction that set_role()
	 * makes wrong, which is the worse of the two — a privilege given up is not
	 * the reading this plugin exists to protect.
	 *
	 * @param Event[] $group
	 * @return Event[] Possibly empty, when core spoke and its own event was
	 *                 filtered out or its user could no longer be read.
	 */
	private static function core_account_of( array $group ): array {
		if ( ! isset( self::$core_role_reports[ $group[0]->user_id ] ) ) {
			return $group;
		}

		return array_values( array_filter( $group, static fn( Event $e ) => ! $e->derived ) );
	}

	/**
	 * Every role named on either side of any event in a group.
	 *
	 * @param Event[] $group
	 * @return string[]
	 */
	private static function spanned_roles( array $group ): array {
		$spanned = [];

		foreach ( $group as $event ) {
			$spanned = array_merge( $spanned, $event->old_roles, $event->new_roles );
		}

		return array_values( array_unique( $spanned ) );
	}

	/**
	 * Whether a role_changed group left the account exactly as it found it,
	 * without holding anything else at any point in between.
	 *
	 * set_user_role fires whether or not the role it names is the one the user
	 * already has, so a caller that re-asserts the current role buffers a
	 * change in which nothing changed. Reporting that as a role change is
	 * noise, and noise in a security alert is expensive: it is what teaches an
	 * administrator to stop reading these emails.
	 *
	 * The test is every side of every event in the group, not the two ends.
	 * A grant and a revoke of the only role a user has also begins and ends at
	 * the same place — the empty role set — and that one is a transient
	 * administrator grant, which is the opposite of nothing happening.
	 *
	 * @param Event[] $group Non-empty, in the order the events were buffered.
	 */
	private static function never_moved( array $group ): bool {
		$baseline = self::role_key( $group[0]->old_roles );

		foreach ( $group as $event ) {
			if ( self::role_key( $event->old_roles ) !== $baseline
				|| self::role_key( $event->new_roles ) !== $baseline ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * A comparable form of a role set, which is unordered and may repeat.
	 *
	 * @param string[] $roles
	 */
	private static function role_key( array $roles ): string {
		$roles = array_unique( $roles );
		sort( $roles );

		return implode( '|', $roles );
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
	 * An email change is the same kind of exception, for the same reason: its
	 * previous address has to come from the first event too, or a request that
	 * changes the email twice reports only the most recent hop instead of the
	 * whole story.
	 *
	 * Two ends are not always enough, though. Filtering happened per raw event,
	 * before anything was folded, so an event can be in the buffer because it
	 * named administrator and still have administrator on neither end — grant
	 * then revoke leaves subscriber -> subscriber. The union of every side of
	 * every event in the group is therefore carried on the collapsed event, so
	 * describe() can name a role that was only ever held in between.
	 *
	 * @param Event[] $group Non-empty, in the order the events were buffered.
	 */
	private static function collapse( array $group ): Event {
		if ( 1 === count( $group ) ) {
			return $group[0];
		}

		$first   = $group[0];
		$last    = $group[ count( $group ) - 1 ];
		$spanned = self::spanned_roles( $group );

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
			$last->actor_email,
			$spanned,
			false,
			'email_changed' === $last->slug ? $first->old_email : ''
		);
	}

	private static function single_subject( Event $event ): string {
		$labels = Settings::events();
		$label  = $labels[ $event->slug ] ?? $event->slug;

		/* translators: %s: event label, e.g. "Role changed". */
		return sprintf( __( '[Account Alerts] %s', 'tatardev-account-alerts' ), $label );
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
			sprintf(
				/* translators: %1$s: the account's user login. %2$s: the account's email address. */
				__( 'User: %1$s (%2$s)', 'tatardev-account-alerts' ),
				$event->user_login,
				$event->user_email
			),
		];

		if ( 'role_changed' === $event->slug ) {
			// A role change whose two ends are the same is not a report of a
			// change but a report that nothing happened, and prepare() has
			// already dropped the groups where that is true. What is left ended
			// where it began by way of somewhere else, so the roles held along
			// the way are the whole of the news.
			if ( self::role_key( $event->old_roles ) === self::role_key( $event->new_roles ) ) {
				$lines[] = sprintf(
					/* translators: %s: every role the account held at any point during the request. */
					__( 'Roles during this request: %s', 'tatardev-account-alerts' ),
					self::role_labels( $event->spanned_roles )
				);
				$lines[] = sprintf(
					/* translators: %s: the role or roles the account ended the request with. */
					__( 'Role at the end of the request: %s (unchanged from the start)', 'tatardev-account-alerts' ),
					self::role_labels( $event->new_roles )
				);
			} else {
				$lines[] = sprintf(
					/* translators: %s: the role or roles the account held before the change. */
					__( 'Previous role: %s', 'tatardev-account-alerts' ),
					self::role_labels( $event->old_roles )
				);
				$lines[] = sprintf(
					/* translators: %s: the role or roles the account holds after the change. */
					__( 'New role: %s', 'tatardev-account-alerts' ),
					self::role_labels( $event->new_roles )
				);
			}
		} else {
			$lines[] = sprintf(
				/* translators: %s: the role or roles the account currently holds. */
				__( 'Role: %s', 'tatardev-account-alerts' ),
				self::role_labels( $event->relevant_roles() )
			);
		}

		if ( 'email_changed' === $event->slug ) {
			$lines[] = sprintf(
				/* translators: %s: the email address before the change. */
				__( 'Previous email: %s', 'tatardev-account-alerts' ),
				$event->old_email
			);
			$lines[] = sprintf(
				/* translators: %s: the email address after the change. */
				__( 'New email: %s', 'tatardev-account-alerts' ),
				$event->user_email
			);
		}

		$lines[] = sprintf(
			/* translators: %s: who made the change, or that it could not be attributed to a logged-in user. */
			__( 'Changed by: %s', 'tatardev-account-alerts' ),
			self::actor_label( $event )
		);
		$lines[] = sprintf(
			/* translators: %s: the UTC date and time the change occurred. */
			__( 'Date (UTC): %s', 'tatardev-account-alerts' ),
			$event->occurred_at
		);

		return implode( "\n", $lines );
	}

	/** @param string[] $slugs */
	private static function role_labels( array $slugs ): string {
		if ( ! $slugs ) {
			return __( 'None', 'tatardev-account-alerts' );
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
			return sprintf( __( 'user ID %d', 'tatardev-account-alerts' ), $event->actor_id );
		}

		return __( 'not attributable to a logged-in user', 'tatardev-account-alerts' );
	}
}
