<?php
namespace TatarDev\AccountAlerts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Settings {
	const OPTION = 'tatardev_account_alerts_settings';

	/**
	 * The event catalog. Single source of truth for which events exist.
	 */
	public static function events(): array {
		return [
			'user_created'     => __( 'User account created', 'tatardev-account-alerts' ),
			'password_changed' => __( 'Password changed', 'tatardev-account-alerts' ),
			'email_changed'    => __( 'Email address changed', 'tatardev-account-alerts' ),
			'role_changed'     => __( 'Role changed', 'tatardev-account-alerts' ),
			'user_deleted'     => __( 'User account deleted', 'tatardev-account-alerts' ),
		];
	}

	/**
	 * The emails WordPress sends on registration that this plugin can hold back.
	 *
	 * Slug => label. Not events: these are core's own messages, and the setting
	 * against each says only whether to stop it being sent.
	 */
	public static function core_emails(): array {
		return [
			'admin_registration' => __( 'New user registration notice, sent to the site administrator', 'tatardev-account-alerts' ),
			'user_registration'  => __( 'Account details, sent to the new user', 'tatardev-account-alerts' ),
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
			'recipients' => self::string_list( get_option( 'admin_email' ) ),
			'events'     => $events,
			// Off: installing a plugin that watches user accounts is not a
			// reason to start changing which mail WordPress itself sends.
			'suppress'   => array_fill_keys( array_keys( self::core_emails() ), false ),
		];
	}

	/**
	 * Whether a value is usable as a role or capability filter exactly as it
	 * stands: a list of non-empty strings, and nothing else.
	 *
	 * Deliberately has no repair branch. Everything downstream compares these
	 * with in_array() and array_intersect(), and both a wrong reading and an
	 * emptied list are answered silently by the wrong set of users — so the
	 * only safe question to ask a stored value is whether it is already right.
	 *
	 * An empty list passes: it is what the settings screen stores when the
	 * admin unticks every role, and it means "no role filter".
	 *
	 * @param mixed $value Whatever was stored.
	 */
	private static function is_slug_list( $value ): bool {
		if ( ! is_array( $value ) ) {
			return false;
		}

		foreach ( $value as $key => $item ) {
			if ( ! is_int( $key ) || ! is_string( $item ) || '' === trim( $item ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Coerces a submitted value into a list of non-empty strings.
	 *
	 * This is for input a human is in the middle of typing, not for stored
	 * configuration. The recipients and capabilities fields are comma separated
	 * text inputs, so splitting on commas and whitespace is reading the form's
	 * own format rather than guessing at one; a hand-built POST can send those
	 * same fields as an array, which is accepted too.
	 *
	 * Nested arrays, objects and null have no reading as a value here and are
	 * dropped. Guarding them also keeps sanitize_key() off values it cannot
	 * take: its is_scalar() guard only arrived in WP 6.6, and this plugin
	 * supports 6.2.
	 *
	 * Stored event filters go nowhere near this. A guess that comes out wrong
	 * there changes who is watched, silently — see is_slug_list().
	 *
	 * @param mixed $value Whatever was submitted.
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
	 * Every event config comes back with a bool `enabled` and lists of non-empty
	 * strings for `roles` and `caps`. Callers downstream — array_intersect() in
	 * the matcher, in_array() on the settings screen, wp_mail() in the notifier
	 * — take that on trust, and a malformed option reaching any of them is
	 * fatal or silent rather than merely wrong.
	 *
	 * What is stored but unreadable is rejected outright in favour of the
	 * shipped default, never repaired into a guess. See read() for why, and
	 * rejected() for how the admin gets to hear about it.
	 */
	public static function get(): array {
		return self::read()['settings'];
	}

	/**
	 * The settings keys whose stored value get() had to throw away.
	 *
	 * Event slugs, and 'recipients'. Empty when the option is sound or absent.
	 * A fallback nobody is told about leaves the administrator reading a screen
	 * that agrees with them while the plugin runs on different rules, so the
	 * settings screen turns this into a warning.
	 *
	 * @return string[]
	 */
	public static function rejected(): array {
		return self::read()['rejected'];
	}

	/**
	 * Reads the option, replacing what cannot be trusted and saying what it
	 * replaced.
	 *
	 * The option is not only ever written by sanitize(). WP-CLI's
	 * `wp option patch`, a migration, a staging-to-production copy, another
	 * plugin or direct SQL can all leave a shape this code never wrote.
	 *
	 * Reading such a value as the nearest thing it resembles gets the answer
	 * wrong in both directions, and both directions are alert-integrity bugs:
	 * [ [ 'administrator' ] ] flattened to an empty list leaves an enabled event
	 * with no roles and no capabilities, which watches *every* user, while 0
	 * read as the slug "0" matches no role that exists and watches *nobody*.
	 * Neither is visible anywhere — one floods the inbox, the other loses
	 * alerts in silence. There is no reading of a malformed value that is
	 * knowably right, so none is attempted.
	 *
	 * The shipped default is used instead. It is the one state that is safe in
	 * both directions (administrator is a real role, so it is neither everyone
	 * nor nobody), documented, and visible on the settings screen, where the
	 * warning rejected() drives tells the admin to go and look.
	 *
	 * @return array{settings: array, rejected: string[]}
	 */
	private static function read(): array {
		$defaults = self::defaults();
		$stored   = get_option( self::OPTION );

		if ( ! is_array( $stored ) ) {
			// No option at all is a fresh install, not a rejection. Anything
			// else stored under this name is unusable in its entirety.
			$rejected = false === $stored
				? []
				: array_merge( [ 'recipients' ], array_keys( $defaults['events'] ) );

			return [ 'settings' => $defaults, 'rejected' => $rejected ];
		}

		$rejected = [];

		// Recipients are addresses, not a filter: getting one wrong misdirects
		// an email, it does not change who is watched. They are kept as stored
		// so the settings field round-trips them and the admin can correct
		// them; see recipients() for what delivery does with them.
		$stored_recipients = $stored['recipients'] ?? null;
		$recipients        = self::string_list( $stored_recipients );

		if ( ! $recipients ) {
			$recipients = $defaults['recipients'];

			// An absent or empty value is simply absent. A value that was
			// there and yielded nothing usable is a rejection.
			if ( ! empty( $stored_recipients ) ) {
				$rejected[] = 'recipients';
			}
		}

		$settings = [
			'recipients' => $recipients,
			'events'     => [],
		];

		// Read once, and only if it is safe to subscript: taking an offset off a
		// stored object is a fatal in its own right, which ?? does not suppress.
		$stored_events = isset( $stored['events'] ) && is_array( $stored['events'] )
			? $stored['events']
			: [];

		// An `events` that is there but is not an array takes every event down
		// with it, and the admin is owed the same warning as for one bad slug.
		$events_unreadable = array_key_exists( 'events', $stored ) && ! is_array( $stored['events'] );

		foreach ( $defaults['events'] as $slug => $default_config ) {
			if ( $events_unreadable ) {
				$settings['events'][ $slug ] = $default_config;
				$rejected[]                  = $slug;
				continue;
			}

			// A slug the option has never carried is what a fresh install and a
			// release that adds a new event both look like. That is the default
			// by definition, and warning about it would fire on every site the
			// first time the catalog grows.
			if ( ! array_key_exists( $slug, $stored_events ) ) {
				$settings['events'][ $slug ] = $default_config;
				continue;
			}

			[ $config, $sound ] = self::read_event_config( $stored_events[ $slug ], $default_config );

			$settings['events'][ $slug ] = $config;

			if ( ! $sound ) {
				$rejected[] = $slug;
			}
		}

		// Each of these decides whether an email WordPress would otherwise send
		// is held back, so anything that is not plainly true or false is not a
		// thing to guess at: it falls back to sending, and says that it did.
		$settings['suppress'] = [];
		$stored_suppress      = isset( $stored['suppress'] ) && is_array( $stored['suppress'] )
			? $stored['suppress']
			: [];

		foreach ( $defaults['suppress'] as $slug => $default_suppress ) {
			if ( ! array_key_exists( $slug, $stored_suppress ) ) {
				$settings['suppress'][ $slug ] = $default_suppress;
				continue;
			}

			if ( is_bool( $stored_suppress[ $slug ] ) ) {
				$settings['suppress'][ $slug ] = $stored_suppress[ $slug ];
				continue;
			}

			$settings['suppress'][ $slug ] = $default_suppress;
			$rejected[]                    = $slug;
		}

		if ( array_key_exists( 'suppress', $stored ) && ! is_array( $stored['suppress'] ) ) {
			$rejected[] = 'suppress';
		}

		return [ 'settings' => $settings, 'rejected' => $rejected ];
	}

	/**
	 * One event's stored config, and whether it was usable as it stood.
	 *
	 * `enabled` is judged on its own, because an unreadable filter says nothing
	 * about whether the admin wanted the event watched at all: resetting the
	 * whole config would switch a deliberately silenced event back on and flood
	 * the inbox this plugin exists to keep worth reading. It has to be a real
	 * boolean — '0' out of `wp option patch` or a JSON round trip is a truthy
	 * string, and reading it as the false it looks like switched the event off
	 * with nothing on screen to say the plugin had stopped watching.
	 *
	 * `roles` and `caps` are judged together and fall back together, because
	 * they are two halves of one filter rather than two settings. Falling
	 * `caps` back to its own empty default beside a legitimately empty `roles`
	 * would leave both empty — the state that watches every user — so half a
	 * filter is treated as no filter at all.
	 *
	 * A key that is missing is as bad as one that is wrong: sanitize() always
	 * writes all three, so a config short of one did not come from this plugin
	 * and nothing else in it can be taken on trust either.
	 *
	 * @param mixed $stored         Whatever was stored under this event slug.
	 * @param array $default_config The shipped config for this event.
	 * @return array{0: array, 1: bool}
	 */
	private static function read_event_config( $stored, array $default_config ): array {
		if ( ! is_array( $stored ) ) {
			return [ $default_config, false ];
		}

		$sound   = true;
		$enabled = $stored['enabled'] ?? null;

		if ( ! is_bool( $enabled ) ) {
			$enabled = $default_config['enabled'];
			$sound   = false;
		}

		$roles = $stored['roles'] ?? null;
		$caps  = $stored['caps'] ?? null;

		if ( ! self::is_slug_list( $roles ) || ! self::is_slug_list( $caps ) ) {
			$roles = $default_config['roles'];
			$caps  = $default_config['caps'];
			$sound = false;
		}

		return [ [ 'enabled' => $enabled, 'roles' => $roles, 'caps' => $caps ], $sound ];
	}

	/**
	 * Whether one of WordPress's own registration emails is to be held back.
	 *
	 * @param string $slug A key of core_emails().
	 */
	public static function suppresses( string $slug ): bool {
		return ! empty( self::get()['suppress'][ $slug ] );
	}

	public static function event_config( string $slug ): array {
		$settings = self::get();

		return $settings['events'][ $slug ] ?? [ 'enabled' => false, 'roles' => [], 'caps' => [] ];
	}

	/**
	 * The addresses to deliver to.
	 *
	 * No address validation happens here, and that is deliberate. is_email()
	 * rejects dotless domains, underscores in a domain and IDN, all of which a
	 * real MTA — an intranet relay, a container hostname — delivers to happily.
	 * Filtering on read silently swapped those for admin_email, hid them from
	 * the settings field, and let the next Save Changes write the loss back
	 * permanently. Addresses are therefore checked once, at the point a human
	 * types them in: sanitize() still rejects what is_email() will not take.
	 *
	 * What is left for delivery is wp_mail()'s own judgement, and only it can
	 * make that call: it validates each address with PHPMailer against the
	 * validator the site has configured, skips the ones it cannot use and still
	 * sends to the rest (wp-includes/pluggable.php, addAddress() inside the
	 * per-address try/catch). The one input it cannot survive is the empty
	 * string, which fails the whole send silently and loses every notification
	 * — and string_list() has already dropped those on the way in.
	 */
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
			$recipients = self::defaults()['recipients'];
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

		// An unticked checkbox posts nothing at all, so absence is the answer
		// rather than a gap: what is not there is not suppressed.
		$submitted_suppress = isset( $raw['suppress'] ) && is_array( $raw['suppress'] )
			? $raw['suppress']
			: [];

		$suppress = [];
		foreach ( array_keys( self::core_emails() ) as $slug ) {
			$suppress[ $slug ] = ! empty( $submitted_suppress[ $slug ] );
		}

		return [ 'recipients' => $recipients, 'events' => $events, 'suppress' => $suppress ];
	}
}
