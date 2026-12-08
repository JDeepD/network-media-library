<?php
/**
 * Loads Network Media Library before WordPress loads regular plugins.
 *
 * @package network-media-library
 */

$tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $tests_dir ) {
	$tests_dir = dirname( __DIR__ ) . '/.wp-tests';
}

if ( is_readable( $tests_dir . '/release-name' ) ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the local path before bootstrapping WordPress.
	$tests_dir .= '/' . trim( file_get_contents( $tests_dir . '/release-name' ) );
}

if ( ! is_readable( $tests_dir . '/includes/functions.php' ) ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Report bootstrap errors on stderr.
	fwrite( STDERR, "WordPress test library not found. Run bin/install-wp-tests.sh first.\n" );
	exit( 1 );
}

define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills' );

define( 'MEDIA_TRASH', '1' === getenv( 'NML_MEDIA_TRASH' ) );

require_once $tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () {
		// An isolated PHPUnit process runs from stdin and has no script path.
		if ( empty( $_SERVER['SCRIPT_FILENAME'] ) ) {
			$_SERVER['SCRIPT_FILENAME'] = ABSPATH . 'index.php';
		}

		require dirname( __DIR__ ) . '/network-media-library.php';
	}
);

require_once $tests_dir . '/includes/bootstrap.php';
require_once __DIR__ . '/class-multisite-test-case.php';
