<?php
/**
 * The avatar picker needs the Media Library's scripts and templates on the import screen.
 *
 * @package CourtneyRDev\SocialWebmentionImporter
 */

namespace CourtneyRDev\SocialWebmentionImporter\Tests\Integration;

use CourtneyRDev\SocialWebmentionImporter\Admin\Import_Page;
use WP_UnitTestCase;

/**
 * @covers \CourtneyRDev\SocialWebmentionImporter\Admin\Import_Page::enqueue_assets
 */
class AvatarPickerAssetsTest extends WP_UnitTestCase {

	/**
	 * Script and style queues from before the test.
	 *
	 * @var array<string, mixed>
	 */
	private $queues = array();

	public function set_up() {
		parent::set_up();
		foreach ( array( 'wp_scripts', 'wp_styles' ) as $name ) {
			$this->queues[ $name ] = $GLOBALS[ $name ] ?? null;
			$GLOBALS[ $name ]      = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored in tear_down().
		}
	}

	public function tear_down() {
		foreach ( $this->queues as $name => $queue ) {
			$GLOBALS[ $name ] = $queue; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Puts back what set_up() took.
		}
		parent::tear_down();
	}

	public function test_import_screen_loads_the_media_library() {
		// wp_enqueue_media() works once per request, so another test may not have called it first.
		$this->assertSame( 0, did_action( 'wp_enqueue_media' ), 'nothing loaded the Media Library before this test' );

		Import_Page::enqueue_assets( 'edit.php' );
		$this->assertFalse( wp_script_is( 'swi-admin' ), 'other screens load nothing' );
		$this->assertSame( 0, did_action( 'wp_enqueue_media' ) );

		Import_Page::enqueue_assets( 'tools_page_social-webmention-importer' );

		$this->assertTrue( wp_script_is( 'swi-admin' ) );
		$this->assertTrue( wp_script_is( 'media-editor' ), 'wp.media opens the picker' );
		$this->assertTrue( wp_style_is( 'media-views' ), 'the picker is styled' );
		$this->assertNotFalse( has_action( 'admin_footer', 'wp_print_media_templates' ), 'the picker has its templates' );

		// assets/js/admin.js reads wp.media as it loads, so its script must come later.
		wp_scripts()->all_deps( wp_scripts()->queue );
		$order = array_flip( wp_scripts()->to_do );
		$this->assertArrayHasKey( 'media-views', $order );
		$this->assertLessThan( $order['swi-admin'], $order['media-views'], 'the picker loads before our script' );
	}
}
