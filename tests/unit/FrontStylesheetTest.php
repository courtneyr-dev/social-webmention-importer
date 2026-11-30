<?php
/**
 * The front-end stylesheet styles only the plugin's own markup.
 *
 * @package CourtneyRDev\SocialWebmentionImporter
 */

namespace CourtneyRDev\SocialWebmentionImporter\Tests\Unit;

use WP_UnitTestCase;

/**
 * @coversNothing
 */
class FrontStylesheetTest extends WP_UnitTestCase {

	/**
	 * Read assets/css/front.css with comments removed.
	 *
	 * @return string
	 */
	private function front_css() {
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/front.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin file.
		return (string) preg_replace( '#/\*.*?\*/#s', '', $css );
	}

	public function test_every_selector_targets_a_plugin_class() {
		preg_match_all( '/([^{}]+)\{/', $this->front_css(), $matches );

		$this->assertNotEmpty( $matches[1] );
		foreach ( $matches[1] as $selector_list ) {
			foreach ( explode( ',', $selector_list ) as $selector ) {
				$this->assertStringContainsString( '.swi-', $selector, "Selector does not target plugin markup: {$selector}" );
			}
		}
	}

	public function test_no_theme_classes_or_theme_tokens() {
		$css = $this->front_css();

		$this->assertStringNotContainsString( 'single-post__', $css );
		$this->assertStringNotContainsString( '--cr-', $css );
	}
}
