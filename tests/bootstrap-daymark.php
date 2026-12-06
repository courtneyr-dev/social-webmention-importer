<?php
/**
 * PHPUnit bootstrap for the Daymark reply reconciliation suite.
 *
 * Runs the importer beside the real Webmention plugin and Daymark. The
 * Webmention plugin must sit in the test site's plugins folder as
 * webmention/webmention.php: WordPress loads it as an active plugin, so
 * Daymark's own plugin check sees it and turns its built-in receiver off,
 * as it does on a site. DAYMARK_PLUGIN_DIR names a Daymark checkout.
 *
 * @package CourtneyRDev\SocialWebmentionImporter
 */

$_swi_daymark_dir  = getenv( 'DAYMARK_PLUGIN_DIR' );
$_swi_daymark_file = $_swi_daymark_dir ? rtrim( $_swi_daymark_dir, '/\\' ) . '/daymark.php' : '';
if ( ! $_swi_daymark_file || ! is_readable( $_swi_daymark_file ) ) {
	echo "DAYMARK_PLUGIN_DIR must point to a Daymark checkout containing daymark.php.\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	exit( 1 );
}

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

$_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $_tests_dir ) {
	$_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
}

if ( file_exists( dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php' ) ) {
	define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills/' );
}

if ( ! file_exists( $_tests_dir . '/includes/functions.php' ) ) {
	echo "Could not find {$_tests_dir}/includes/functions.php. Set WP_TESTS_DIR to a WordPress tests checkout.\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	exit( 1 );
}

require_once $_tests_dir . '/includes/functions.php';

tests_add_filter(
	'pre_option_active_plugins',
	static function () {
		return array( 'webmention/webmention.php' );
	}
);

/**
 * Load Daymark, then the importer, before the regular plugins load.
 */
function swi_daymark_load_plugins() {
	require getenv( 'DAYMARK_PLUGIN_DIR' ) . '/daymark.php';
	require dirname( __DIR__ ) . '/social-webmention-importer.php';
}

tests_add_filter( 'muplugins_loaded', 'swi_daymark_load_plugins' );

require $_tests_dir . '/includes/bootstrap.php';

if ( ! class_exists( '\Webmention\Receiver' ) ) {
	echo "The Webmention plugin did not load. Unzip webmention 5.12.0 into the test site's wp-content/plugins.\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	exit( 1 );
}

require_once __DIR__ . '/class-fixtures.php';
