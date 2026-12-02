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
	 * CSS named colors, so `accent-color: red` counts as a literal.
	 */
	const NAMED_COLORS = 'aliceblue|antiquewhite|aqua|aquamarine|azure|beige|bisque|black|blanchedalmond|blue|blueviolet|brown|burlywood|cadetblue|chartreuse|chocolate|coral|cornflowerblue|cornsilk|crimson|cyan|darkblue|darkcyan|darkgoldenrod|darkgray|darkgreen|darkgrey|darkkhaki|darkmagenta|darkolivegreen|darkorange|darkorchid|darkred|darksalmon|darkseagreen|darkslateblue|darkslategray|darkslategrey|darkturquoise|darkviolet|deeppink|deepskyblue|dimgray|dimgrey|dodgerblue|firebrick|floralwhite|forestgreen|fuchsia|gainsboro|ghostwhite|gold|goldenrod|gray|green|greenyellow|grey|honeydew|hotpink|indianred|indigo|ivory|khaki|lavender|lavenderblush|lawngreen|lemonchiffon|lightblue|lightcoral|lightcyan|lightgoldenrodyellow|lightgray|lightgreen|lightgrey|lightpink|lightsalmon|lightseagreen|lightskyblue|lightslategray|lightslategrey|lightsteelblue|lightyellow|lime|limegreen|linen|magenta|maroon|mediumaquamarine|mediumblue|mediumorchid|mediumpurple|mediumseagreen|mediumslateblue|mediumspringgreen|mediumturquoise|mediumvioletred|midnightblue|mintcream|mistyrose|moccasin|navajowhite|navy|oldlace|olive|olivedrab|orange|orangered|orchid|palegoldenrod|palegreen|paleturquoise|palevioletred|papayawhip|peachpuff|peru|pink|plum|powderblue|purple|rebeccapurple|red|rosybrown|royalblue|saddlebrown|salmon|sandybrown|seagreen|seashell|sienna|silver|skyblue|slateblue|slategray|slategrey|snow|springgreen|steelblue|tan|teal|thistle|tomato|turquoise|violet|wheat|white|whitesmoke|yellow|yellowgreen';

	/**
	 * Read assets/css/front.css.
	 *
	 * @return string
	 */
	private function front_css() {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/front.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin file.
	}

	/**
	 * Selector and declarations of every rule. Declarations are split on `;`
	 * inside each block, so the last one needs no trailing semicolon.
	 *
	 * @param string $css Stylesheet.
	 * @return array<int,array{selector:string,declarations:array<int,array{0:string,1:string}>}>
	 */
	private function rules( $css ) {
		$css = (string) preg_replace( '#/\*.*?\*/#s', '', $css );
		preg_match_all( '/([^{}]+)\{([^{}]*)\}/', $css, $blocks, PREG_SET_ORDER );
		$rules = array();
		foreach ( $blocks as $block ) {
			$declarations = array();
			foreach ( $this->split_declarations( $block[2] ) as $declaration ) {
				$parts = explode( ':', $declaration, 2 );
				if ( 2 === count( $parts ) && '' !== trim( $parts[0] ) ) {
					$declarations[] = array( strtolower( trim( $parts[0] ) ), trim( $parts[1] ) );
				}
			}
			$rules[] = array(
				'selector'     => trim( $block[1] ),
				'declarations' => $declarations,
			);
		}
		return $rules;
	}

	/**
	 * Split a declaration block on `;`, but not inside quotes or parentheses,
	 * so `url("data:image/svg+xml;utf8,…")` stays one value.
	 *
	 * @param string $body Declaration block.
	 * @return string[]
	 */
	private function split_declarations( $body ) {
		$parts = array();
		$part  = '';
		$quote = '';
		$depth = 0;
		$len   = strlen( $body );
		for ( $i = 0; $i < $len; $i++ ) {
			$char = $body[ $i ];
			if ( '' !== $quote ) {
				if ( '\\' === $char && $i + 1 < $len ) {
					$part .= $char . $body[ ++$i ];
					continue;
				}
				if ( $char === $quote ) {
					$quote = '';
				}
			} elseif ( '"' === $char || "'" === $char ) {
				$quote = $char;
			} elseif ( '(' === $char ) {
				++$depth;
			} elseif ( ')' === $char && $depth > 0 ) {
				--$depth;
			} elseif ( ';' === $char && 0 === $depth ) {
				$parts[] = $part;
				$part    = '';
				continue;
			}
			$part .= $char;
		}
		$parts[] = $part;
		return $parts;
	}

	/**
	 * Everything in a stylesheet that isn't theme paint or theme type.
	 *
	 * Any property counts, shorthands included: no color literal (hex, color
	 * function or named color) and no custom property other than a WordPress
	 * preset. Text color and text fill are never transparent. Font families
	 * come from a preset or inherit; font sizes come from a preset; the `font`
	 * shorthand only inherits.
	 *
	 * @param string $css Stylesheet.
	 * @return string[]
	 */
	private function paint_problems( $css ) {
		$problems = array();
		foreach ( $this->rules( $css ) as $rule ) {
			foreach ( $rule['declarations'] as list( $property, $value ) ) {
				$where = "{$rule['selector']} { {$property}: {$value} }";
				if ( preg_match( '/#[0-9a-f]{3,8}\b|\b(rgba?|hsla?|hwb|lab|lch|oklab|oklch|color|color-mix|light-dark)\s*\(/i', $value )
					|| preg_match( '/(?<![\w-])(' . self::NAMED_COLORS . ')(?![\w-])/i', $value ) ) {
					$problems[] = "color literal: {$where}";
				}
				if ( preg_match_all( '/var\(\s*(--[\w-]+)/', $value, $vars ) ) {
					foreach ( $vars[1] as $var ) {
						if ( ! str_starts_with( $var, '--wp--preset--' ) ) {
							$problems[] = "non-preset variable {$var}: {$where}";
						}
					}
				}
				if ( ( 'color' === $property || '-webkit-text-fill-color' === $property ) && preg_match( '/(?<![\w-])transparent(?![\w-])/i', $value ) ) {
					$problems[] = "transparent ink: {$where}";
				}
				if ( 'font-family' === $property && ! preg_match( '/^(inherit|var\(--wp--preset--font-family--[a-z0-9-]+\))$/i', $value ) ) {
					$problems[] = "font family: {$where}";
				}
				if ( 'font' === $property && 'inherit' !== strtolower( $value ) ) {
					$problems[] = "font shorthand: {$where}";
				}
				if ( 'text-decoration-style' === $property || 'text-decoration-thickness' === $property ) {
					$problems[] = "underline override: {$where}";
				}
				if ( 'text-decoration' === $property && preg_match( '/(?<![\w-])(wavy|dotted|dashed|double|from-font|[0-9.]+(px|em|rem|%))(?![\w-])/i', $value ) ) {
					$problems[] = "underline override: {$where}";
				}
				if ( 'font-size' === $property && ! preg_match( '/^var\(--wp--preset--font-size--[a-z0-9-]+(,\s*[0-9.]+rem)?\)$/', $value ) ) {
					$problems[] = "font size: {$where}";
				}
			}
		}
		return $problems;
	}

	public function test_every_selector_targets_a_plugin_class() {
		$rules = $this->rules( $this->front_css() );

		$this->assertNotEmpty( $rules );
		foreach ( $rules as $rule ) {
			foreach ( explode( ',', $rule['selector'] ) as $selector ) {
				$this->assertStringContainsString( '.swi-', $selector, "Selector does not target plugin markup: {$selector}" );
			}
		}
	}

	public function test_no_theme_classes_or_theme_tokens() {
		$css = (string) preg_replace( '#/\*.*?\*/#s', '', $this->front_css() );

		$this->assertStringNotContainsString( 'single-post__', $css );
		$this->assertStringNotContainsString( '--cr-', $css );
	}

	/**
	 * Colors, fonts and type sizes come from the theme: a preset variable,
	 * currentColor or inheritance. Structural values (margins, display,
	 * offsets) stay literal.
	 */
	public function test_paint_and_type_come_from_the_theme() {
		$rules = $this->rules( $this->front_css() );

		$this->assertNotEmpty( $rules );
		$this->assertGreaterThan( 0, array_sum( array_map( fn( $rule ) => count( $rule['declarations'] ), $rules ) ) );
		$this->assertSame( array(), $this->paint_problems( $this->front_css() ) );
	}

	/**
	 * Each planted declaration must be caught, wherever it sits in the block.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function planted_css() {
		return array(
			'accent-color named'       => array( '.swi-a { accent-color: red; }' ),
			'background shorthand hex' => array( '.swi-a { background: #fff url(x.png) no-repeat; }' ),
			'border shorthand'         => array( '.swi-a { border: 1px solid #241c4a; }' ),
			'outline named'            => array( '.swi-a { outline: 2px solid rebeccapurple; }' ),
			'text-decoration color'    => array( '.swi-a { text-decoration: underline rgb(0 0 0); }' ),
			'box-shadow hsl'           => array( '.swi-a { box-shadow: 0 0 0 1px hsl(0 0% 0%); }' ),
			'oklch'                    => array( '.swi-a { color: oklch(40% 0.1 280); }' ),
			'theme token'              => array( '.swi-a { color: var(--cr-ink); }' ),
			'fallback hex'             => array( '.swi-a { color: var(--wp--preset--color--contrast, #111); }' ),
			'font shorthand'           => array( '.swi-a { font: 14px/1.4 Arial; }' ),
			'font family'              => array( '.swi-a { font-family: Barlow, sans-serif; }' ),
			'font size literal'        => array( '.swi-a { font-size: 14px; }' ),
			'last without semicolon'   => array( '.swi-a { margin: 0; color: #000 }' ),
			'only without semicolon'   => array( '.swi-a{color:navy}' ),
			'hex after a data URI'     => array( '.swi-a { background: url("data:image/svg+xml;utf8,<svg/>") #241c4a; }' ),
			'data URI then a color'    => array( ".swi-a { background-image: url('data:a;b,c'); color: #000 }" ),
			'text fill literal'        => array( '.swi-a { -webkit-text-fill-color: transparent; -webkit-text-fill-color: #000; }' ),
			'underline style'          => array( '.swi-a a { text-decoration-style: wavy; }' ),
			'underline thickness'      => array( '.swi-a a { text-decoration-thickness: 3px; }' ),
			'underline shorthand'      => array( '.swi-a a { text-decoration: underline dotted; }' ),
			'transparent text fill'    => array( '.swi-a a { -webkit-text-fill-color: transparent; }' ),
			'transparent color'        => array( '.swi-a a { color: transparent; }' ),
		);
	}

	/**
	 * @dataProvider planted_css
	 *
	 * @param string $css Planted stylesheet.
	 */
	public function test_planted_paint_is_caught( $css ) {
		$this->assertNotEmpty( $this->paint_problems( $css ), "Not caught: {$css}" );
	}

	public function test_theme_paint_passes() {
		$this->assertSame(
			array(),
			$this->paint_problems( '.swi-a { color: currentColor; background: transparent; border: 1px solid currentcolor; text-decoration: underline; font-size: var(--wp--preset--font-size--small, 0.875rem); font-family: var(--wp--preset--font-family--body); outline-color: var(--wp--preset--color--contrast) }' )
		);
	}
}
