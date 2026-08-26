<?php
class SmokeTest extends WP_UnitTestCase {
	public function test_plugin_is_loaded(): void {
		$this->assertTrue( defined( 'TATARDEV_ACCOUNT_ALERTS_VERSION' ) );
	}

	public function test_plugin_dir_points_at_the_plugin(): void {
		$this->assertFileExists( TATARDEV_ACCOUNT_ALERTS_DIR . '/tatardev-account-alerts.php' );
	}

	/**
	 * Every file of the plugin that is meant to refuse to run on its own.
	 *
	 * A plugin file reached directly over HTTP — which is what a scanner does
	 * to every path it finds — runs with no WordPress around it. Each of these
	 * declines to do anything in that case, and that guard is the one piece of
	 * this codebase no in-process test can exercise, because ABSPATH is always
	 * defined in a test run.
	 *
	 * Each is mapped to a constant its own body defines, or '' where it defines
	 * none. The bootstrap needs one: it requires the include files, every one of
	 * which carries the same guard, so a bootstrap whose guard was removed still
	 * dies inside the first include it reaches and looks guarded from the
	 * outside. TATARDEV_ACCOUNT_ALERTS_VERSION is defined before that first require, so it
	 * distinguishes "refused to start" from "started and was stopped later".
	 *
	 * @return array<string,string> Path relative to the plugin directory =>
	 *                              constant defined past the guard, if any.
	 */
	private function guarded_files(): array {
		return [
			'tatardev-account-alerts.php'   => 'TATARDEV_ACCOUNT_ALERTS_VERSION',
			'includes/class-settings.php'   => '',
			'includes/class-event.php'      => '',
			'includes/class-matcher.php'    => '',
			'includes/class-notifier.php'   => '',
			'includes/class-hooks.php'      => '',
			'includes/class-admin-page.php' => '',
		];
	}

	/**
	 * Requires one plugin file in a subprocess with no WordPress loaded, and
	 * reports whether it ran past its guard.
	 *
	 * The verdict is printed from a shutdown handler because the guard ends the
	 * script with exit, which nothing written after the require would survive.
	 * add_action() and add_filter() are stubbed so that the files which
	 * register hooks can be observed running through rather than dying on an
	 * undefined function, which would be indistinguishable from being guarded.
	 *
	 * A file counts as having run if the require returned, or if the constant it
	 * defines past its guard is there — either is proof that execution got past
	 * the guard, and the second survives the exit of a file required further
	 * down.
	 *
	 * @param string $file             Path relative to the plugin directory.
	 * @param string $marker           Constant defined past the guard, or ''.
	 * @param bool   $inside_wordpress Whether ABSPATH is defined for the run.
	 * @return string 'GUARDED' or 'EXECUTED'.
	 */
	private function require_without_wordpress( string $file, string $marker, bool $inside_wordpress ): string {
		$stub = <<<'PHP'
		<?php
		$GLOBALS['reached_the_end'] = false;

		function add_action() {}
		function add_filter() {}

		if ( '1' === $argv[2] ) {
			define( 'ABSPATH', __DIR__ . '/' );
		}

		register_shutdown_function( function () use ( $argv ) {
			$ran = $GLOBALS['reached_the_end'] || ( '' !== $argv[3] && defined( $argv[3] ) );

			echo $ran ? 'EXECUTED' : 'GUARDED';
		} );

		require $argv[1];

		$GLOBALS['reached_the_end'] = true;
		PHP;

		$stub_path = tempnam( get_temp_dir(), 'tatardev-account-alerts-guard' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- No WordPress runtime exists yet in the subprocess this stub runs in; WP_Filesystem isn't available to use.
		file_put_contents( $stub_path, $stub );

		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec -- Runs the plugin file in a real subprocess so the ABSPATH guard is genuinely exercised, which requires spawning PHP outside this process.
			$output = shell_exec( sprintf(
				'%s %s %s %s %s 2>&1',
				escapeshellarg( PHP_BINARY ),
				escapeshellarg( $stub_path ),
				escapeshellarg( TATARDEV_ACCOUNT_ALERTS_DIR . '/' . $file ),
				escapeshellarg( $inside_wordpress ? '1' : '0' ),
				escapeshellarg( $marker )
			) );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleaning up a tempnam() file from a context with no WordPress runtime to provide wp_delete_file().
			unlink( $stub_path );
		}

		return trim( (string) $output );
	}

	public function test_every_plugin_file_refuses_to_run_outside_wordpress(): void {
		// Grepping the source for ABSPATH would be satisfied by a guard edited
		// into a no-op, so each file is run for real. The positive control is
		// what makes the negative one mean anything: without it, a file that
		// died for some unrelated reason would read as guarded.
		foreach ( $this->guarded_files() as $file => $marker ) {
			$this->assertSame(
				'EXECUTED',
				$this->require_without_wordpress( $file, $marker, true ),
				"precondition: $file must be observably runnable when ABSPATH is defined"
			);

			$this->assertSame(
				'GUARDED',
				$this->require_without_wordpress( $file, $marker, false ),
				"$file must do nothing when it is requested directly"
			);
		}
	}
}
