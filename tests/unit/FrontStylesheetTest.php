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

	/**
	 * Colors, fonts and type sizes come from the theme: a preset variable,
	 * currentColor or inheritance. Structural values (margins, display,
	 * offsets) stay literal.
	 */
	public function test_paint_and_type_come_from_the_theme() {
		preg_match_all( '/([a-z-]+)\s*:\s*([^;{}]+);/i', $this->front_css(), $declarations, PREG_SET_ORDER );

		$this->assertNotEmpty( $declarations );
		$checked = 0;
		foreach ( $declarations as $declaration ) {
			$property = strtolower( $declaration[1] );
			$value    = trim( $declaration[2] );
			if ( ! preg_match( '/^(color|background|background-color|border(-[a-z]+)*-color|border|outline(-color)?|fill|stroke|box-shadow|text-shadow|text-decoration-color|font|font-family|font-size)$/', $property ) ) {
				continue;
			}
			++$checked;
			if ( 'font-size' === $property ) {
				$this->assertMatchesRegularExpression( '/^var\(--wp--preset--font-size--[a-z0-9-]+(,\s*[0-9.]+rem)?\)$/', $value, "font-size is not a theme preset: {$value}" );
				continue;
			}
			$this->assertMatchesRegularExpression( '/^(currentcolor|inherit|transparent|none|var\(--wp--preset--[a-z-]+--[a-z0-9-]+\))$/i', $value, "{$property} is not theme paint: {$value}" );
		}
		$this->assertGreaterThan( 0, $checked, 'No paint or type declaration found to check.' );
	}
}
