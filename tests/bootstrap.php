<?php
/**
 * PHPUnit bootstrap: a fake, WordPress-less environment backed by a per-run temp directory.
 *
 * - `ABSPATH` points to `<system temp>/fe-tests-<pid>/wp/` (with a trailing slash, like WP).
 * - WP functions/classes the plugin needs are stubbed in `tests/stubs/`.
 * - `global $wp_filesystem` is a native-PHP `WP_Filesystem_Direct` stand-in.
 * - The whole run directory is removed on shutdown.
 */

declare( strict_types=1 );

// Patchwork first (Composer doesn't load it eagerly), so it sees every stub defined below and the
// stubs can still be redefined per test with `Brain\Monkey\Functions\when()`.
require_once dirname( __DIR__ ) . '/vendor/antecedent/patchwork/Patchwork.php';
require_once dirname( __DIR__ ) . '/vendor/autoload.php';

require_once __DIR__ . '/stubs/wp-functions.php';
require_once __DIR__ . '/stubs/class-wp-error.php';
require_once __DIR__ . '/stubs/class-wp-filesystem.php';
require_once __DIR__ . '/stubs/class-wp-rest.php';

/*
 * Per-run sandbox. `realpath()` resolves symlinks and, on Windows, 8.3 short names
 * (e.g. `C:\Users\BAGUSJ~1\...`), so paths returned by `realpath()` inside the service compare
 * equal to `ABSPATH`.
 */
$fe_tests_run_dir = sys_get_temp_dir() . '/fe-tests-' . getmypid();

if ( ! is_dir( $fe_tests_run_dir . '/wp' ) && ! mkdir( $fe_tests_run_dir . '/wp', 0777, true ) ) {
	fwrite( STDERR, "Could not create test directory: {$fe_tests_run_dir}/wp\n" );
	exit( 1 );
}

$fe_tests_run_dir = wp_normalize_path( (string) realpath( $fe_tests_run_dir ) );

define( 'FE_TESTS_RUN_DIR', $fe_tests_run_dir );
define( 'ABSPATH', $fe_tests_run_dir . '/wp/' );
define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
define( 'WP_PLUGIN_DIR', WP_CONTENT_DIR . '/plugins' );
define( 'FS_CHMOD_DIR', 0755 );
define( 'FS_CHMOD_FILE', 0644 );

$GLOBALS['wp_filesystem'] = new WP_Filesystem_Direct();

register_shutdown_function(
	static function (): void {
		// Safety net: only ever delete our own run directory inside the system temp dir.
		$temp_dir = wp_normalize_path( (string) realpath( sys_get_temp_dir() ) );

		if ( $temp_dir === '' || ! str_starts_with( FE_TESTS_RUN_DIR, $temp_dir . '/fe-tests-' ) ) {
			return;
		}

		( new WP_Filesystem_Direct() )->delete( FE_TESTS_RUN_DIR, true );
	}
);

unset( $fe_tests_run_dir );
