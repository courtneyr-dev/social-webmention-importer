<?php
/**
 * Intercept the synthetic retry sources before WordPress opens a connection.
 *
 * @package CourtneyRDev\SocialWebmentionImporter
 */

add_filter(
	'pre_http_request',
	static function ( $preempt, $args, $url ) {
		if ( ! str_starts_with( $url, 'https://93.184.216.34/swi-' ) ) {
			return $preempt;
		}

		if ( 'https://93.184.216.34/swi-recovered' !== $url ) {
			return new WP_Error( 'swi_unexpected_fetch', 'The existing row must not be fetched again.' );
		}

		$target = get_permalink( get_page_by_path( 'swi-e2e', OBJECT, 'post' ) );
		return array(
			'headers'  => array( 'content-type' => 'text/html' ),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'body'     => '<html><head><title>Recovered fixture</title></head><body><article><p>Recovered response. <a href="' . esc_url( $target ) . '">Target</a></p></article></body></html>',
		);
	},
	10,
	3
);
