<?php
/**
 * Plugin Name: User Watch
 * Plugin URI: https://github.com/guzel/user-watch
 * Description: Sends configurable email notifications when user accounts are created, have passwords changed, have email addresses changed, have roles changed, or are deleted.
 * Version: 0.1.0
 * Requires PHP: 8.0
 * Requires at least: 6.2
 * Author: Guzel Mitroshina
 * Author URI: https://profiles.wordpress.org/mitgiselle/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: user-watch
 * Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'USER_WATCH_VERSION', '0.1.0' );
define( 'USER_WATCH_DIR', __DIR__ );

require_once __DIR__ . '/includes/class-settings.php';
require_once __DIR__ . '/includes/class-event.php';
require_once __DIR__ . '/includes/class-matcher.php';
require_once __DIR__ . '/includes/class-notifier.php';

UserWatch\Notifier::register();

require_once __DIR__ . '/includes/class-core-mail.php';
require_once __DIR__ . '/includes/class-hooks.php';

UserWatch\Core_Mail::register();
UserWatch\Hooks::register();

require_once __DIR__ . '/includes/class-admin-page.php';

UserWatch\Admin_Page::register();
