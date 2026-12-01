<?php
/**
 * SWI-01: no inline <style> on every admin page to indent the menu item.
 *
 * @package SocialWebmentionImporter
 */

namespace CourtneyRDev\SocialWebmentionImporter\Tests\Integration;

use CourtneyRDev\SocialWebmentionImporter\Admin\Import_Page;
use WP_UnitTestCase;

class AdminMenuStyleTest extends WP_UnitTestCase {

	public function test_admin_head_prints_no_menu_indent_style() {
		Import_Page::init();
		$this->assertNotFalse( has_action( 'admin_menu', array( Import_Page::class, 'register_page' ) ), 'the import page hooks are registered' );

		// Run only this plugin's admin_head callbacks: core's need a full
		// admin screen that a unit test doesn't build.
		global $wp_filter;
		ob_start();
		foreach ( $wp_filter['admin_head']->callbacks ?? array() as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$fn    = $callback['function'];
				$class = is_array( $fn ) ? ( is_object( $fn[0] ) ? get_class( $fn[0] ) : (string) $fn[0] ) : '';
				if ( 0 === strpos( $class, 'CourtneyRDev\\SocialWebmentionImporter\\' ) ) {
					call_user_func( $fn );
				}
			}
		}
		$head = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'page=social-webmention-importer', $head, 'admin_head prints no style that targets the importer menu item' );
		$this->assertFalse( has_action( 'admin_head', array( Import_Page::class, 'print_menu_indent_style' ) ), 'the indent printer is not hooked' );
	}
}
