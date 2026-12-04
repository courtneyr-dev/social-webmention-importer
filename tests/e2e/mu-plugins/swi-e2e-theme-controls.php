<?php
/**
 * E2E only: lets the spec change the theme around the plugin per request.
 *
 * - swi_e2e_small=<n>rem   sets the theme's `small` font-size preset.
 * - swi_e2e_small=none     drops the theme's `small`, core default sizes off.
 * - swi_e2e_small=core     drops the theme's `small`, core default sizes on.
 * - swi_e2e_variation=<s>  applies the active theme's styles/<s>.json the way
 *                          the Site Editor does (user global styles).
 * - swi_e2e_underline=1    adds a theme rule giving comment links a wavy #555
 *                          3px underline.
 * - swi_e2e_colors=<case>  gives the Comment Content block author colors:
 *                          text, background, both or link.
 *
 * The footer prints a #swi-e2e-applied JSON node with the active theme and
 * each applied control, so the spec can refuse another theme or a page where
 * a control did nothing.
 *
 * @package CourtneyRDev\SocialWebmentionImporter
 */

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only test switches.

/**
 * Record an applied control for the footer marker.
 *
 * @param string|null $add Control to record.
 * @return string[]
 */
function swi_e2e_applied( $add = null ) {
	static $applied = array();
	if ( null !== $add ) {
		$applied[] = $add;
	}
	return $applied;
}

add_action(
	'send_headers',
	function () {
		header( 'Cache-Control: no-store' );
	}
);

add_action(
	'wp_footer',
	function () {
		printf(
			'<script type="application/json" id="swi-e2e-applied">%s</script>',
			wp_json_encode(
				array(
					'theme'   => get_stylesheet(),
					'applied' => array_values( array_unique( swi_e2e_applied() ) ),
				)
			)
		);
	}
);

add_filter(
	'wp_theme_json_data_theme',
	function ( $theme_json ) {
		$size = isset( $_GET['swi_e2e_small'] ) ? sanitize_text_field( wp_unslash( $_GET['swi_e2e_small'] ) ) : '';
		if ( ! preg_match( '/^([0-9]+(\.[0-9]+)?rem|none|core)$/', $size ) ) {
			return $theme_json;
		}
		// get_data() keys presets by origin; update_with() takes them unkeyed
		// and replaces the theme's whole list.
		$data  = $theme_json->get_data();
		$sizes = $data['settings']['typography']['fontSizes'] ?? array();
		$sizes = $sizes['theme'] ?? $sizes;
		if ( 'none' === $size || 'core' === $size ) {
			$kept = array_values( array_filter( $sizes, fn( $preset ) => 'small' !== ( $preset['slug'] ?? '' ) ) );
			if ( count( $kept ) === count( $sizes ) ) {
				return $theme_json;
			}
			swi_e2e_applied( 'small=' . $size );
			return $theme_json->update_with(
				array(
					'version'  => $data['version'] ?? 3,
					'settings' => array(
						'typography' => array(
							'fontSizes'        => $kept,
							'defaultFontSizes' => 'core' === $size,
						),
					),
				)
			);
		}
		foreach ( $sizes as $i => $preset ) {
			if ( 'small' === ( $preset['slug'] ?? '' ) ) {
				$sizes[ $i ]['size']  = $size;
				$sizes[ $i ]['fluid'] = false;
				swi_e2e_applied( 'small=' . $size );
				return $theme_json->update_with(
					array(
						'version'  => $data['version'] ?? 3,
						'settings' => array( 'typography' => array( 'fontSizes' => $sizes ) ),
					)
				);
			}
		}
		return $theme_json;
	}
);

add_filter(
	'wp_theme_json_data_user',
	function ( $user_json ) {
		$slug = isset( $_GET['swi_e2e_variation'] ) ? wp_unslash( $_GET['swi_e2e_variation'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The next check validates the full relative path.
		if ( ! is_string( $slug ) || ! preg_match( '/\A(?:colors\/)?[a-z0-9_-]+\z/', $slug ) ) {
			return $user_json;
		}
		$file = get_stylesheet_directory() . '/styles/' . $slug . '.json';
		$data = is_readable( $file ) ? wp_json_file_decode( $file, array( 'associative' => true ) ) : null;
		if ( ! is_array( $data ) ) {
			return $user_json;
		}
		swi_e2e_applied( 'variation=' . $slug );
		return $user_json->update_with( $data );
	}
);

add_filter(
	'render_block_data',
	function ( $block ) {
		$case = isset( $_GET['swi_e2e_colors'] ) ? sanitize_key( wp_unslash( $_GET['swi_e2e_colors'] ) ) : '';
		if ( 'core/comment-content' !== ( $block['blockName'] ?? '' ) || '' === $case ) {
			return $block;
		}
		$colors = array(
			'text'       => array( 'text' => '#1f4d1f' ),
			'background' => array( 'background' => '#1a1a40' ),
			'both'       => array(
				'text'       => '#f5f5dc',
				'background' => '#1a1a40',
			),
		);
		if ( isset( $colors[ $case ] ) ) {
			$block['attrs']['style']['color'] = $colors[ $case ];
		} elseif ( 'link' === $case ) {
			$block['attrs']['style']['elements']['link']['color']['text'] = '#7a1f5c';
		} else {
			return $block;
		}
		swi_e2e_applied( 'colors=' . $case );
		return $block;
	},
	5
);

add_action(
	'wp_head',
	function () {
		if ( empty( $_GET['swi_e2e_underline'] ) ) {
			return;
		}
		$priority = 'ipsum' === get_stylesheet() ? ' !important' : '';
		printf(
			'<style id="swi-e2e-underline">:where(.wp-block-comment-content) a { text-decoration-line: underline; text-decoration-color: #555; text-decoration-style: wavy%1$s; text-decoration-thickness: 3px%1$s; }</style>',
			esc_html( $priority )
		);
		swi_e2e_applied( 'underline=1' );
	},
	1000
);
