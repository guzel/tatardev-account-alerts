<?php
use TatarDev\AccountAlerts\Settings;

class UninstallTest extends WP_UnitTestCase {
	public function test_uninstall_removes_the_option(): void {
		update_option( Settings::OPTION, Settings::defaults() );

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'tatardev-account-alerts/tatardev-account-alerts.php' );
		}
		require TATARDEV_ACCOUNT_ALERTS_DIR . '/uninstall.php';

		$this->assertFalse( get_option( Settings::OPTION ) );
	}

	/**
	 * Executes uninstall.php in a subprocess and reports what it did.
	 *
	 * delete_option() is stubbed rather than loaded, so the run needs no
	 * WordPress and cannot touch this process's database. The verdict is
	 * printed from a shutdown handler because the guard being tested ends the
	 * script with exit, which nothing after the require would survive.
	 *
	 * @param bool $uninstalling Whether WP_UNINSTALL_PLUGIN is defined for the run.
	 * @return string 'GUARDED', or 'DELETED:' and the options that were removed.
	 */
	private function run_uninstall_file( bool $uninstalling ): string {
		$stub = <<<'PHP'
		<?php
		$GLOBALS['deleted'] = [];

		function delete_option( $name ) {
			$GLOBALS['deleted'][] = $name;
			return true;
		}

		if ( '1' === $argv[2] ) {
			define( 'WP_UNINSTALL_PLUGIN', 'tatardev-account-alerts/tatardev-account-alerts.php' );
		}

		register_shutdown_function( function () {
			echo $GLOBALS['deleted'] ? 'DELETED:' . implode( ',', $GLOBALS['deleted'] ) : 'GUARDED';
		} );

		require $argv[1];
		PHP;

		$stub_path = tempnam( get_temp_dir(), 'tatardev-account-alerts-uninstall' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- No WordPress runtime exists yet in the subprocess this stub runs in; WP_Filesystem isn't available to use.
		file_put_contents( $stub_path, $stub );

		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec -- Runs uninstall.php in a real subprocess so WP_UNINSTALL_PLUGIN is genuinely undefined, which requires spawning PHP outside this process.
			$output = shell_exec( sprintf(
				'%s %s %s %s 2>&1',
				escapeshellarg( PHP_BINARY ),
				escapeshellarg( $stub_path ),
				escapeshellarg( TATARDEV_ACCOUNT_ALERTS_DIR . '/uninstall.php' ),
				escapeshellarg( $uninstalling ? '1' : '0' )
			) );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleaning up a tempnam() file from a context with no WordPress runtime to provide wp_delete_file().
			unlink( $stub_path );
		}

		return trim( (string) $output );
	}

	public function test_uninstall_file_refuses_to_run_when_not_uninstalling(): void {
		// Reading the source only showed that the constant is named somewhere
		// in the file, which a guard neutered to do nothing would still
		// satisfy. The file has to be run for real without
		// WP_UNINSTALL_PLUGIN — and this process defines it permanently as
		// soon as the sibling test above has run, so the run happens outside
		// it. That also keeps the two tests independent of their order.
		$this->assertSame(
			'DELETED:tatardev_account_alerts_settings',
			$this->run_uninstall_file( true ),
			'precondition: the subprocess must be able to see a deletion happen'
		);

		$this->assertSame( 'GUARDED', $this->run_uninstall_file( false ) );
	}
}
