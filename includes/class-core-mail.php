<?php
namespace TatarDev\AccountAlerts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Holds back the emails WordPress sends when an account is registered.
 *
 * Registering a user makes WordPress send up to two messages of its own: a
 * notice to the site administrator, and the new account's details to the user.
 * The first says roughly what this plugin already reports and arrives beside
 * it, which is why an administrator would want it stopped. The second is not
 * the same kind of thing at all — it carries the link the account is set up
 * with — so each is its own setting and both start off.
 *
 * Core asks by filter rather than being overridden here: both
 * wp_send_new_user_notification_to_admin and
 * wp_send_new_user_notification_to_user exist for this
 * (wp-includes/pluggable.php, since WP 6.1), so the pluggable function is left
 * alone and anything else filtering it still gets its say.
 */
class Core_Mail {
	public static function register(): void {
		add_filter( 'wp_send_new_user_notification_to_admin', [ __CLASS__, 'admin_notification' ], 10, 1 );
		add_filter( 'wp_send_new_user_notification_to_user', [ __CLASS__, 'user_notification' ], 10, 1 );
	}

	/**
	 * @param bool $send Whether core intends to send it.
	 * @return bool
	 */
	public static function admin_notification( $send ) {
		return self::decide( $send, 'admin_registration' );
	}

	/**
	 * @param bool $send Whether core intends to send it.
	 * @return bool
	 */
	public static function user_notification( $send ) {
		return self::decide( $send, 'user_registration' );
	}

	/**
	 * Only ever answers "no", and only when asked to.
	 *
	 * Where the setting is off the value is passed back untouched rather than
	 * returned as true: another plugin may already have said no for its own
	 * reasons, and this one is not entitled to overrule that.
	 *
	 * @param bool   $send Whatever the filter was given.
	 * @param string $slug A key of Settings::core_emails().
	 * @return bool
	 */
	private static function decide( $send, string $slug ) {
		return Settings::suppresses( $slug ) ? false : $send;
	}
}
