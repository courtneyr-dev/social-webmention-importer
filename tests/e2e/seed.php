<?php
/**
 * E2E fixture: one post with a curated LinkedIn reply, a curated X reply and
 * a plain comment, with the author URL and meta a real import writes. Run with `wp eval-file`; prints the post URL and comment
 * IDs as JSON on its last line.
 *
 * Every comment has the same text and the same control link, so the spec has
 * to find each one by comment ID, not by its content.
 *
 * @package CourtneyRDev\SocialWebmentionImporter
 */

use CourtneyRDev\SocialWebmentionImporter\Plugin;

if ( ! class_exists( Plugin::class ) ) {
	fwrite( STDERR, "Social Webmention Importer is not active.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	exit( 1 );
}

$swi_e2e_post = wp_insert_post(
	array(
		'post_title'     => 'SWI e2e',
		'post_name'      => 'swi-e2e',
		'post_status'    => 'publish',
		'post_content'   => '<!-- wp:paragraph --><p>Fixture post.</p><!-- /wp:paragraph -->',
		'comment_status' => 'open',
	),
	true
);
if ( is_wp_error( $swi_e2e_post ) ) {
	fwrite( STDERR, $swi_e2e_post->get_error_message() . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	exit( 1 );
}

$swi_e2e_text = 'Same reply text. <a href="https://example.com/control">control link</a>';
$swi_e2e_ids  = array( 'url' => get_permalink( $swi_e2e_post ) );
$swi_e2e_rows = array(
	'linkedin' => array( 'https://www.linkedin.com/feed/update/urn:li:activity:1/', 'https://www.linkedin.com/in/same-name/' ),
	'x'        => array( 'https://x.com/example/status/1', 'https://x.com/example' ),
	'plain'    => array( '', '' ),
);
foreach ( $swi_e2e_rows as $swi_e2e_key => list( $swi_e2e_source, $swi_e2e_author_url ) ) {
	$swi_e2e_id = wp_insert_comment(
		array(
			'comment_post_ID'      => $swi_e2e_post,
			'comment_author'       => 'Same Name',
			'comment_author_email' => '',
			'comment_author_url'   => $swi_e2e_author_url,
			'comment_content'      => $swi_e2e_text,
			'comment_approved'     => 1,
		)
	);
	if ( ! $swi_e2e_id ) {
		fwrite( STDERR, "Could not insert the {$swi_e2e_key} comment.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		exit( 1 );
	}
	if ( $swi_e2e_source ) {
		add_comment_meta( $swi_e2e_id, 'protocol', 'social-linkback', true );
		add_comment_meta( $swi_e2e_id, '_swi_original_source_url', $swi_e2e_source, true );
		add_comment_meta( $swi_e2e_id, '_swi_provider', $swi_e2e_key, true );
		add_comment_meta( $swi_e2e_id, '_swi_import_mode', Plugin::MODE_SOCIAL_LINKBACK, true );
		add_comment_meta( $swi_e2e_id, 'url', $swi_e2e_source, true );
	}
	$swi_e2e_ids[ $swi_e2e_key ] = (int) $swi_e2e_id;
}

if ( in_array( 'admin-tokens', $args ?? array(), true ) ) {
	$swi_e2e_admin = get_user_by( 'login', 'admin' );
	if ( $swi_e2e_admin ) {
		$swi_e2e_prefix                = 'swi_batch_' . $swi_e2e_admin->ID . '_';
		$swi_e2e_record                = new \CourtneyRDev\SocialWebmentionImporter\Import\Preview_Record();
		$swi_e2e_record->post_id       = $swi_e2e_post;
		$swi_e2e_record->source_url    = 'https://example.com/verified';
		$swi_e2e_record->canonical_url = $swi_e2e_record->source_url;
		$swi_e2e_record->provider      = 'generic';
		$swi_e2e_record->verification  = 'verified';
		$swi_e2e_record->warnings      = array( 'Review fixture warning' );
		$swi_e2e_error                 = clone $swi_e2e_record;
		$swi_e2e_error->source_url     = 'https://example.com/unavailable';
		$swi_e2e_error->canonical_url  = $swi_e2e_error->source_url;
		$swi_e2e_error->error          = 'Review fixture error';
		set_transient(
			$swi_e2e_prefix . 'token-probe',
			array(
				'post_id' => $swi_e2e_post,
				'records' => array( $swi_e2e_record->to_array(), $swi_e2e_error->to_array() ),
			),
			HOUR_IN_SECONDS
		);
		$swi_e2e_results = array();
		foreach ( array( 'imported', 'skipped_duplicate', 'failed_fetch' ) as $swi_e2e_status ) {
			$swi_e2e_results[] = array(
				'source_url' => 'https://example.com/' . $swi_e2e_status,
				'status'     => $swi_e2e_status,
				'comment_id' => 0,
			);
		}
		set_transient(
			$swi_e2e_prefix . 'results_token-probe',
			array(
				'post_id' => $swi_e2e_post,
				'results' => $swi_e2e_results,
			),
			HOUR_IN_SECONDS
		);
	}
}

if ( in_array( 'admin-retry', $args ?? array(), true ) ) {
	$swi_e2e_admin                 = get_user_by( 'login', 'admin' );
	$swi_e2e_record                = new \CourtneyRDev\SocialWebmentionImporter\Import\Preview_Record();
	$swi_e2e_record->post_id       = $swi_e2e_post;
	$swi_e2e_record->source_url    = 'https://93.184.216.34/swi-existing';
	$swi_e2e_record->canonical_url = $swi_e2e_record->source_url;
	$swi_e2e_record->provider      = 'generic';
	$swi_e2e_record->verification  = 'verified';
	$swi_e2e_record->author_name   = 'Existing author';
	$swi_e2e_record->content       = 'Existing response';
	$swi_e2e_error                 = clone $swi_e2e_record;
	$swi_e2e_error->source_url     = 'bad source URL';
	$swi_e2e_error->canonical_url  = '';
	$swi_e2e_error->error          = 'Review fixture error';

	$swi_e2e_other_error             = clone $swi_e2e_error;
	$swi_e2e_other_error->source_url = 'another bad source URL';
	set_transient(
		'swi_batch_' . $swi_e2e_admin->ID . '_retry-probe',
		array(
			'post_id' => $swi_e2e_post,
			'records' => array( $swi_e2e_record->to_array(), $swi_e2e_error->to_array(), $swi_e2e_other_error->to_array() ),
		),
		HOUR_IN_SECONDS
	);
}

echo wp_json_encode( $swi_e2e_ids ) . "\n";
