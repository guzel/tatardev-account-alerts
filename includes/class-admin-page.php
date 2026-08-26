<?php
namespace TatarDev\AccountAlerts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Admin_Page {
	const CAPABILITY = 'manage_options';
	const MENU_SLUG  = 'tatardev-account-alerts';
	const NONCE      = 'tatardev_account_alerts_save';
	const TEST_NONCE = 'tatardev_account_alerts_send_test';

	public static function register(): void {
		add_action( 'admin_menu', [ __CLASS__, 'add_menu' ] );
		add_action( 'admin_post_tatardev_account_alerts_save', [ __CLASS__, 'handle_save' ] );
		add_action( 'admin_post_tatardev_account_alerts_send_test', [ __CLASS__, 'handle_send_test' ] );
	}

	public static function add_menu(): void {
		add_users_page(
			__( 'TatarDev Account Alerts', 'tatardev-account-alerts' ),
			__( 'TatarDev Account Alerts', 'tatardev-account-alerts' ),
			self::CAPABILITY,
			self::MENU_SLUG,
			[ __CLASS__, 'render' ]
		);
	}

	public static function handle_save(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'tatardev-account-alerts' ) );
		}

		check_admin_referer( self::NONCE );

		self::persist( $_POST );

		wp_safe_redirect( add_query_arg(
			[ 'page' => self::MENU_SLUG, 'updated' => '1' ],
			admin_url( 'users.php' )
		) );
		exit;
	}

	public static function handle_send_test(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'tatardev-account-alerts' ) );
		}

		check_admin_referer( self::TEST_NONCE );

		$sent = self::send_test_email();

		wp_safe_redirect( add_query_arg(
			[ 'page' => self::MENU_SLUG, 'test_email' => $sent ? 'sent' : 'failed' ],
			admin_url( 'users.php' )
		) );
		exit;
	}

	/**
	 * Unslash, sanitize and store. Kept separate from handle_save() so it can
	 * be tested without the exit that follows the redirect.
	 *
	 * @param array $post Raw, still-slashed request data.
	 */
	public static function persist( array $post ): void {
		$raw = [
			'recipients' => isset( $post['recipients'] ) ? sanitize_text_field( wp_unslash( $post['recipients'] ) ) : '',
			'events'     => isset( $post['events'] ) && is_array( $post['events'] )
				? wp_unslash( $post['events'] )
				: [],
			'suppress'   => isset( $post['suppress'] ) && is_array( $post['suppress'] )
				? wp_unslash( $post['suppress'] )
				: [],
		];

		update_option( Settings::OPTION, Settings::sanitize( $raw ) );
	}

	/**
	 * Composes and sends the test email to the currently saved recipients.
	 *
	 * Kept separate from handle_send_test() so it can be tested without the
	 * exit that follows the redirect — the same reason persist() is kept
	 * apart from handle_save().
	 */
	public static function send_test_email(): bool {
		$recipients = Settings::recipients();
		if ( ! $recipients ) {
			return false;
		}

		$user = wp_get_current_user();

		$message = sprintf(
			/* translators: %1$s: user login of whoever clicked the button. %2$s: their email address. %3$s: UTC timestamp. */
			__( "This is a test email from TatarDev Account Alerts. If you received it, email delivery for these notifications is working.\n\nSent by: %1\$s (%2\$s)\nDate (UTC): %3\$s", 'tatardev-account-alerts' ),
			$user->user_login,
			$user->user_email,
			gmdate( 'Y-m-d H:i:s' )
		);

		return wp_mail( $recipients, __( '[Account Alerts] Test email', 'tatardev-account-alerts' ), $message );
	}

	/**
	 * Says so when Settings::get() had to throw a stored value away.
	 *
	 * Without this the screen is actively misleading: the fields show the
	 * defaults the plugin fell back to, the admin reads them as the settings
	 * they saved, and the two only differ in who actually gets watched. Naming
	 * the affected settings is what makes the fallback something an admin can
	 * see and act on rather than a silent change of rules.
	 */
	private static function render_rejection_notice(): void {
		$rejected = Settings::rejected();

		if ( ! $rejected ) {
			return;
		}

		$labels = Settings::events() + Settings::core_emails()
			+ [ 'suppress' => __( 'WordPress’s own emails', 'tatardev-account-alerts' ) ];
		$names  = [];

		foreach ( $rejected as $key ) {
			// Anything that is not an event slug is the recipients field, which
			// is named on screen by the heading above it.
			$names[] = $labels[ $key ] ?? __( 'Send notifications to', 'tatardev-account-alerts' );
		}

		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html( sprintf(
				/* translators: %s: comma-separated list of setting names. */
				__( 'Some stored settings could not be read and have been replaced below by the plugin defaults, which are what is in force right now: %s. Check them and press Save settings to store a valid configuration.', 'tatardev-account-alerts' ),
				implode( ', ', $names )
			) )
		);
	}

	/**
	 * Reports the outcome of a test email, when the page was reached by way of one.
	 */
	private static function render_test_email_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display-only flag set by handle_send_test(), which already verified the nonce before redirecting here.
		if ( ! isset( $_GET['test_email'] ) ) {
			return;
		}

		if ( 'sent' === $_GET['test_email'] ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html( sprintf(
					/* translators: %s: comma-separated list of email addresses the test email was sent to. */
					__( 'Test email sent to: %s', 'tatardev-account-alerts' ),
					implode( ', ', Settings::recipients() )
				) )
			);
		} elseif ( 'failed' === $_GET['test_email'] ) {
			printf(
				'<div class="notice notice-error is-dismissible"><p>%s</p></div>',
				esc_html__( 'Test email could not be sent. Check your site’s email configuration.', 'tatardev-account-alerts' )
			);
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'tatardev-account-alerts' ) );
		}

		$settings  = Settings::get();
		$all_roles = wp_roles()->get_names();

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'TatarDev Account Alerts', 'tatardev-account-alerts' ) . '</h1>';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only flag set by handle_save(), which already verified the nonce before redirecting here.
		if ( ! empty( $_GET['updated'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>'
				. esc_html__( 'Settings saved.', 'tatardev-account-alerts' ) . '</p></div>';
		}

		self::render_test_email_notice();

		self::render_rejection_notice();

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="tatardev_account_alerts_save" />';
		wp_nonce_field( self::NONCE );

		echo '<h2>' . esc_html__( 'Send notifications to', 'tatardev-account-alerts' ) . '</h2>';
		printf(
			'<p><input type="text" name="recipients" value="%s" class="regular-text" /></p>',
			esc_attr( implode( ', ', $settings['recipients'] ) )
		);
		echo '<p class="description">'
			. esc_html__( 'One or more email addresses, separated by commas.', 'tatardev-account-alerts' )
			. '</p>';

		echo '<h2>' . esc_html__( 'Events', 'tatardev-account-alerts' ) . '</h2>';
		echo '<p class="description">'
			. esc_html__( 'For each event, choose which users it applies to. Leaving both the roles and the capabilities empty watches every user.', 'tatardev-account-alerts' )
			. '</p>';

		foreach ( Settings::events() as $slug => $label ) {
			$config = $settings['events'][ $slug ];

			echo '<div style="margin:1.5em 0;padding:1em;border:1px solid #ccd0d4;background:#fff;">';

			printf(
				'<p><label><input type="checkbox" name="events[%1$s][enabled]" value="1" %2$s /> <strong>%3$s</strong></label></p>',
				esc_attr( $slug ),
				checked( ! empty( $config['enabled'] ), true, false ),
				esc_html( $label )
			);

			echo '<p>' . esc_html__( 'Only for these roles:', 'tatardev-account-alerts' ) . '</p>';
			foreach ( $all_roles as $role_slug => $role_label ) {
				printf(
					'<label style="display:inline-block;min-width:12em;"><input type="checkbox" name="events[%1$s][roles][]" value="%2$s" %3$s /> %4$s</label>',
					esc_attr( $slug ),
					esc_attr( $role_slug ),
					checked( in_array( $role_slug, $config['roles'], true ), true, false ),
					esc_html( $role_label )
				);
			}

			printf(
				'<p><label>%1$s<br /><input type="text" name="events[%2$s][caps]" value="%3$s" class="regular-text" /></label></p>',
				esc_html__( '…or any user with these capabilities (comma separated):', 'tatardev-account-alerts' ),
				esc_attr( $slug ),
				esc_attr( implode( ', ', $config['caps'] ) )
			);

			echo '</div>';
		}

		echo '<h2>' . esc_html__( 'WordPress’s own emails', 'tatardev-account-alerts' ) . '</h2>';
		echo '<p class="description">'
			. esc_html__( 'Registering an account makes WordPress send messages of its own, separately from the notifications above.', 'tatardev-account-alerts' )
			. '</p>';

		$warnings = [
			'user_registration' => __( 'This message carries the link the account sets its password with. Stopping it leaves a new user unable to sign in unless something else gives them one.', 'tatardev-account-alerts' ),
		];

		echo '<div style="margin:1.5em 0;padding:1em;border:1px solid #ccd0d4;background:#fff;">';

		foreach ( Settings::core_emails() as $slug => $label ) {
			printf(
				'<p><label><input type="checkbox" name="suppress[%1$s]" value="1" %2$s /> %3$s</label>',
				esc_attr( $slug ),
				checked( ! empty( $settings['suppress'][ $slug ] ), true, false ),
				sprintf(
					/* translators: %s: description of one of WordPress's own emails. */
					esc_html__( 'Do not send: %s', 'tatardev-account-alerts' ),
					esc_html( $label )
				)
			);

			if ( isset( $warnings[ $slug ] ) ) {
				echo '<br /><span class="description" style="color:#b32d2e;">'
					. esc_html( $warnings[ $slug ] ) . '</span>';
			}

			echo '</p>';
		}

		echo '</div>';

		submit_button( __( 'Save settings', 'tatardev-account-alerts' ) );
		echo '</form>';

		echo '<h2>' . esc_html__( 'Test email', 'tatardev-account-alerts' ) . '</h2>';
		echo '<p class="description">'
			. esc_html__( 'Sends a test message to the saved recipients above. Save your changes first if you have edited that field.', 'tatardev-account-alerts' )
			. '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="tatardev_account_alerts_send_test" />';
		wp_nonce_field( self::TEST_NONCE );
		submit_button( __( 'Send test email', 'tatardev-account-alerts' ), 'secondary', 'tatardev_account_alerts_send_test', false );
		echo '</form>';

		echo '</div>';
	}
}
