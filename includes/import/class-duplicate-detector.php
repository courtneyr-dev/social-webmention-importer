<?php
/**
 * Idempotent-import key generation and duplicate lookup.
 *
 * @package CourtneyRDev\SocialWebmentionImporter
 */

namespace CourtneyRDev\SocialWebmentionImporter\Import;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the normalized source key and finds existing comments for it.
 *
 * Key shape: `{post_id}|{provider}|{remote_id or normalized canonical URL}`.
 * Because the X adapter normalizes twitter.com and x.com status URLs to one
 * canonical identity with the same remote ID, both domains produce the same
 * key and deduplicate.
 */
class Duplicate_Detector {

	/**
	 * Build the normalized source key for a record.
	 *
	 * @param Preview_Record $record Preview record (post_id, provider, remote_id, canonical_url set).
	 * @return string
	 */
	public static function normalized_key( Preview_Record $record ) {
		$identity = $record->remote_id;

		if ( '' === $identity ) {
			$identity = strtolower( untrailingslashit( (string) preg_replace( '#^https?://(www\.)?#i', '', $record->canonical_url ) ) );
		}

		return $record->post_id . '|' . $record->provider . '|' . $identity;
	}

	/**
	 * Find an existing imported or received comment for this record.
	 *
	 * Looks only at comments on the record's target post. Checks, in order:
	 *  1. This plugin's own normalized key.
	 *  2. This plugin's `_swi_original_source_url`, matched against the
	 *     pasted and canonical URL.
	 *  3. Replies other importers stored: the Webmention plugin's
	 *     `webmention_source_url` / `url`, Daymark's
	 *     `_daymark_comment_external_url`, and Daymark's
	 *     `_daymark_comment_external_id` on the same network.
	 *
	 * A match from step 3 may belong to another importer; is_swi_owned()
	 * tells the caller whether it may be updated.
	 *
	 * @param Preview_Record $record Preview record.
	 * @return int Existing comment ID, or 0.
	 */
	public static function find_existing( Preview_Record $record ) {
		$found = self::first_comment(
			$record->post_id,
			array(
				array(
					'key'   => '_swi_normalized_source_key',
					'value' => self::normalized_key( $record ),
				),
			)
		);
		if ( $found ) {
			return $found;
		}

		$urls = array_values( array_unique( array_filter( array( $record->source_url, $record->canonical_url ) ) ) );

		if ( $urls ) {
			$found = self::first_comment(
				$record->post_id,
				array(
					array(
						'key'     => '_swi_original_source_url',
						'value'   => $urls,
						'compare' => 'IN',
					),
				)
			);
			if ( $found ) {
				return $found;
			}
		}

		$meta_query = array( 'relation' => 'OR' );
		if ( $urls ) {
			foreach ( array( 'webmention_source_url', 'url', '_daymark_comment_external_url' ) as $key ) {
				$meta_query[] = array(
					'key'     => $key,
					'value'   => $urls,
					'compare' => 'IN',
				);
			}
		}
		if ( '' !== $record->remote_id && '' !== $record->provider ) {
			$meta_query[] = array(
				'relation' => 'AND',
				array(
					'key'   => '_daymark_comment_external_id',
					'value' => $record->remote_id,
				),
				array(
					'key'   => '_daymark_comment_source',
					'value' => $record->provider,
				),
			);
		}
		if ( 1 === count( $meta_query ) ) {
			return 0;
		}

		return self::first_comment( $record->post_id, $meta_query );
	}

	/**
	 * Whether this plugin wrote the comment, so an import may update it.
	 *
	 * @param int $comment_id Comment ID.
	 * @return bool
	 */
	public static function is_swi_owned( $comment_id ) {
		return '' !== (string) get_comment_meta( $comment_id, '_swi_original_source_url', true );
	}

	/**
	 * Hold Daymark's copy of a reply this plugin already imported.
	 *
	 * Hooked to Daymark's `daymark_comment_import_approved`. Daymark 0.23.0
	 * has no hook to skip an insert, so a second copy of a response this
	 * plugin imported onto the same post is stored held for moderation
	 * instead of shown twice. Daymark still records its own provenance on
	 * that copy. Any other reply keeps the value Daymark chose.
	 *
	 * @param int                  $approved Daymark's approval value, 1 or 0.
	 * @param int                  $post_id  Target post ID.
	 * @param string               $network  Daymark network ID.
	 * @param array<string, mixed> $response Daymark response data.
	 * @return int
	 */
	public static function hold_daymark_copy( $approved, $post_id = 0, $network = '', $response = array() ) {
		if ( ! $approved || ! $post_id || ! is_array( $response ) ) {
			return $approved;
		}

		$matches     = array( 'relation' => 'OR' );
		$url         = esc_url_raw( (string) ( $response['external_url'] ?? '' ) );
		$external_id = sanitize_text_field( (string) ( $response['external_id'] ?? '' ) );

		if ( '' !== $url ) {
			$matches[] = array(
				'key'   => '_swi_original_source_url',
				'value' => $url,
			);
			$matches[] = array(
				'key'   => 'url',
				'value' => $url,
			);
		}
		if ( '' !== $external_id && '' !== (string) $network ) {
			$matches[] = array(
				'relation' => 'AND',
				array(
					'key'   => '_swi_remote_id',
					'value' => $external_id,
				),
				array(
					'key'   => '_swi_provider',
					'value' => sanitize_key( $network ),
				),
			);
		}
		if ( 1 === count( $matches ) ) {
			return $approved;
		}

		$owned = self::first_comment(
			(int) $post_id,
			array(
				'relation' => 'AND',
				array(
					'key'     => '_swi_original_source_url',
					'compare' => 'EXISTS',
				),
				$matches,
			)
		);

		return $owned ? 0 : $approved;
	}

	/**
	 * First comment on a post, in any moderation state, matching a meta query.
	 *
	 * @param int                      $post_id    Post ID.
	 * @param array<int|string, mixed> $meta_query Meta query.
	 * @return int Comment ID, or 0.
	 */
	private static function first_comment( $post_id, $meta_query ) {
		$found = get_comments(
			array(
				'post_id'    => $post_id,
				'status'     => 'any',
				'number'     => 1,
				'orderby'    => 'comment_ID',
				'order'      => 'ASC',
				'fields'     => 'ids',
				'meta_query' => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded lookup on one post's comments.
			)
		);

		return $found ? (int) $found[0] : 0;
	}
}
