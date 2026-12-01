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

		ob_start();
		do_action( 'admin_head' );
		$head = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'page=social-webmention-importer', $head, 'admin_head prints no style that targets the importer menu item' );
		$this->assertFalse( has_action( 'admin_head', array( Import_Page::class, 'print_menu_indent_style' ) ), 'the indent printer is not hooked' );
	}
}
