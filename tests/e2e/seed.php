<?php
/**
 * E2E fixture: one post with a curated LinkedIn reply, a curated X reply and
 * a plain comment. Run with `wp eval-file`; prints the post URL and comment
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
	'linkedin' => 'https://www.linkedin.com/feed/update/urn:li:activity:1/',
	'x'        => 'https://x.com/example/status/1',
	'plain'    => '',
);
foreach ( $swi_e2e_rows as $swi_e2e_key => $swi_e2e_source ) {
	$swi_e2e_id = wp_insert_comment(
		array(
			'comment_post_ID'      => $swi_e2e_post,
			'comment_author'       => 'Same Name',
			'comment_author_email' => '',
			'comment_content'      => $swi_e2e_text,
			'comment_approved'     => 1,
		)
	);
	if ( ! $swi_e2e_id ) {
		fwrite( STDERR, "Could not insert the {$swi_e2e_key} comment.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		exit( 1 );
	}
	if ( $swi_e2e_source ) {
		add_comment_meta( $swi_e2e_id, '_swi_provider', $swi_e2e_key, true );
		add_comment_meta( $swi_e2e_id, '_swi_import_mode', Plugin::MODE_SOCIAL_LINKBACK, true );
		add_comment_meta( $swi_e2e_id, 'url', $swi_e2e_source, true );
	}
	$swi_e2e_ids[ $swi_e2e_key ] = (int) $swi_e2e_id;
}

echo wp_json_encode( $swi_e2e_ids ) . "\n";
