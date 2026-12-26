<?php
/**
 * Batch preview orchestration.
 *
 * @package CourtneyRDev\SocialWebmentionImporter
 */

namespace CourtneyRDev\SocialWebmentionImporter\Import;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use CourtneyRDev\SocialWebmentionImporter\Http\Safe_Fetcher;
use CourtneyRDev\SocialWebmentionImporter\Plugin;
use CourtneyRDev\SocialWebmentionImporter\Provider\Provider_Registry;
use CourtneyRDev\SocialWebmentionImporter\Verification\Target_Verifier;

/**
 * Turns a pasted URL list into editable preview records.
 *
 * Each URL is processed independently: a fetch or parse failure produces an
 * editable error row, never a batch failure. Fetches are lightly throttled
 * between rows to stay polite to providers.
 */
class Preview_Service {

	/**
	 * Provider registry.
	 *
	 * @var Provider_Registry
	 */
	protected $registry;

	/**
	 * Fetcher callable, Safe_Fetcher::get by default.
	 *
	 * @var callable
	 */
	protected $fetcher;

	/**
	 * Constructor with injectable collaborators for testing.
	 *
	 * @param Provider_Registry|null $registry Provider registry.
	 * @param callable|null          $fetcher  Fetcher with Safe_Fetcher::get()'s signature.
	 */
	public function __construct( ?Provider_Registry $registry = null, ?callable $fetcher = null ) {
		$this->registry = $registry ?? new Provider_Registry();
		$this->fetcher  = $fetcher ?? array( Safe_Fetcher::class, 'get' );
	}

	/**
	 * Split a textarea of URLs into a clean, capped list.
	 *
	 * Blank lines and surrounding whitespace are tolerated; order and
	 * duplicates within the paste are preserved so the reviewer sees a row
	 * per pasted line (in-batch duplicates get flagged during preview).
	 *
	 * @param string $raw Textarea content.
	 * @return array{urls:string[],truncated:int} URLs and how many lines were dropped over the cap.
	 */
	public static function parse_url_list( $raw ) {
		$lines = preg_split( '/\R+/', (string) $raw );
		$urls  = array();

		foreach ( $lines ? $lines : array() as $line ) {
			$line = trim( $line );
			if ( '' !== $line ) {
				$urls[] = $line;
			}
		}

		$limit     = Plugin::batch_limit();
		$truncated = max( 0, count( $urls ) - $limit );

		return array(
			'urls'      => array_slice( $urls, 0, $limit ),
			'truncated' => $truncated,
		);
	}

	/**
	 * Preview one URL against a target post.
	 *
	 * @param string $url     Pasted URL.
	 * @param int    $post_id Target post ID.
	 * @return Preview_Record
	 */
	public function preview_url( $url, $post_id ) {
		$record             = new Preview_Record();
		$record->source_url = trim( $url );
		$record->post_id    = (int) $post_id;

		$valid = Safe_Fetcher::validate_url( $record->source_url );
		if ( is_wp_error( $valid ) ) {
			$record->error = $valid->get_error_message();
			return $record;
		}

		// Route by where a short link lands, not by the shortener's host:
		// a pasted lnkd.in comment link would otherwise go to the generic
		// provider and import the post author and body.
		$this->expand_short_link( $record );

		$provider         = $this->registry->for_url( $record->source_url );
		$record->provider = $provider->slug();

		$normalized            = $provider->normalize( $record->source_url );
		$record->canonical_url = $normalized['canonical'];
		$record->remote_id     = $normalized['remote_id'];
		$record->author_handle = $normalized['handle'];
		if ( $record->author_handle ) {
			$record->extraction['author_handle'] = 'path-handle';
		}

		$provider->extract( $record, $this->fetcher );

		// Reviewer-confirmed identities outrank every parser source, but
		// only once extraction has actually confirmed whichever field
		// Identity_Store::key() will look the store up by — the handle
		// when one is set, otherwise the author URL. Gating on
		// author_handle alone missed most providers: LinkedIn and generic
		// sources never raise the handle's own confidence (LinkedIn
		// confirms the profile via author_url; generic sources have no
		// handle at all), so the gate blocked the store even when a real
		// parser signal had confirmed the identity. Looking the store up
		// off the bare, unverified path-derived guess (e.g. when every
		// fetch failed) is what stays blocked: it risks matching a
		// completely different person's stored identity by coincidence.
		$key_field  = '' !== $record->author_handle ? 'author_handle' : 'author_url';
		$key_method = $record->extraction[ $key_field ] ?? 'none';
		$key_rank   = Preview_Record::CONFIDENCE[ $key_method ] ?? 0;
		if ( $key_rank > Preview_Record::CONFIDENCE['path-handle'] ) {
			Identity_Store::apply( $record );
		}

		$this->verify( $record );
		$this->flag_duplicates( $record );

		return $record;
	}

	/**
	 * Replace a pasted provider short link with its destination.
	 *
	 * Uses the redirect's final URL (lnkd.in/p/… comment links, t.co) or,
	 * when the shortener answers with a 200 interstitial, the page's
	 * outbound link. The destination must pass the same fetch policy as a
	 * pasted URL; otherwise the short link stays and the reviewer is told.
	 *
	 * @param Preview_Record $record Record whose source_url may be a short link.
	 * @return void
	 */
	protected function expand_short_link( Preview_Record $record ) {
		$short = $record->source_url;
		$host  = strtolower( (string) wp_parse_url( $short, PHP_URL_HOST ) );
		if ( ! in_array( $host, Target_Verifier::SHORTENER_HOSTS, true ) ) {
			return;
		}

		$response    = call_user_func( $this->fetcher, $short );
		$destination = '';

		if ( is_array( $response ) ) {
			$final = (string) ( $response['final_url'] ?? '' );
			if ( '' !== $final && strtolower( (string) wp_parse_url( $final, PHP_URL_HOST ) ) !== $host ) {
				$destination = $final;
			} elseif ( preg_match( '#<a\s[^>]*href="(https?://[^"]+)"[^>]*data-tracking-will-navigate#i', (string) ( $response['body'] ?? '' ), $m ) ) {
				$destination = html_entity_decode( $m[1], ENT_QUOTES | ENT_HTML5 );
			}
		}

		if ( '' === $destination || is_wp_error( Safe_Fetcher::validate_url( $destination ) ) ) {
			$record->warnings[] = sprintf(
				/* translators: %s: short link URL. */
				__( 'The short link %s could not be expanded; paste the full post or comment URL instead.', 'social-webmention-importer' ),
				$short
			);
			return;
		}

		$record->source_url = $destination;
		$record->warnings[] = sprintf(
			/* translators: 1: short link URL, 2: expanded URL. */
			__( 'Expanded the short link %1$s to %2$s.', 'social-webmention-importer' ),
			$short,
			$destination
		);
	}

	/**
	 * Preview a failed row again without re-fetching the other batch URLs.
	 *
	 * @param string                           $url     Replacement input.
	 * @param int                              $post_id Target post ID.
	 * @param array<int, array<string, mixed>> $records Stored batch records.
	 * @param int                              $index   Index of the row being replaced.
	 * @return Preview_Record
	 */
	public function preview_replacement( $url, $post_id, array $records, $index ) {
		$replacement = $this->preview_url( $url, $post_id );
		if ( $replacement->error ) {
			return $replacement;
		}

		$key = Duplicate_Detector::normalized_key( $replacement );
		foreach ( $records as $other_index => $stored ) {
			if ( $index === $other_index || ! empty( $stored['error'] ) ) {
				continue;
			}
			$other = Preview_Record::from_array( $stored );
			if ( Duplicate_Detector::normalized_key( $other ) === $key ) {
				$replacement->duplicate_status = 'duplicate';
				$replacement->warnings[]       = __( 'Duplicate of another row in this batch.', 'social-webmention-importer' );
				break;
			}
		}
		return $replacement;
	}

	/**
	 * Preview a whole batch.
	 *
	 * @param string[] $urls    URLs (already capped).
	 * @param int      $post_id Target post ID.
	 * @return Preview_Record[]
	 */
	public function preview_batch( $urls, $post_id ) {
		$records   = array();
		$seen_keys = array();

		foreach ( $urls as $index => $url ) {
			if ( $index > 0 ) {
				// Politeness delay between remote fetches within a batch.
				usleep( 250000 );
			}

			$record = $this->preview_url( $url, $post_id );

			// Flag duplicates *within* the pasted batch too.
			$key = Duplicate_Detector::normalized_key( $record );
			if ( isset( $seen_keys[ $key ] ) && '' === $record->error ) {
				$record->duplicate_status = 'duplicate';
				$record->warnings[]       = __( 'Duplicate of another row in this batch.', 'social-webmention-importer' );
			}
			$seen_keys[ $key ] = true;

			$records[] = $record;
		}

		return $records;
	}

	/**
	 * Run source-contains-target verification and propose the import mode.
	 *
	 * @param Preview_Record $record Record with raw_body when a fetch succeeded.
	 * @return void
	 */
	protected function verify( Preview_Record $record ) {
		$target = get_permalink( $record->post_id );
		if ( ! $target ) {
			$record->error = __( 'Target post does not exist.', 'social-webmention-importer' );
			return;
		}

		/**
		 * Filters the URL the source must contain to verify.
		 *
		 * Lets a staging site verify sources that link to the production
		 * permalink instead of the staging domain.
		 *
		 * @param string         $target Target permalink.
		 * @param Preview_Record $record The record being verified.
		 */
		$target = apply_filters( 'swi_verification_target_url', $target, $record );

		if ( '' === $record->raw_body ) {
			$record->verification = 'unknown';
			$record->mode         = Plugin::MODE_SOCIAL_LINKBACK;
			$record->warnings[]   = __( 'The source page could not be read, so the target link could not be verified. Import is available as a curated social response.', 'social-webmention-importer' );
			return;
		}

		if ( Target_Verifier::body_contains_target( $record->raw_body, $target ) ) {
			$record->verification = 'verified';
			$record->mode         = Plugin::MODE_WEBMENTION;
		} elseif ( $this->short_links_reach_target( $record->raw_body, $target ) ) {
			// Providers rewrite outbound links (lnkd.in, t.co), so the
			// literal target may only exist behind the shortener.
			$record->verification = 'verified';
			$record->mode         = Plugin::MODE_WEBMENTION;
			$record->warnings[]   = __( 'The link to this post is wrapped in the network’s URL shortener; it was expanded and verified.', 'social-webmention-importer' );
		} else {
			$record->verification = 'unverified';
			$record->mode         = Plugin::MODE_SOCIAL_LINKBACK;
			$record->warnings[]   = __( 'The source does not link to this post, so it cannot be stored as a Webmention. Import it as a curated social response instead.', 'social-webmention-importer' );
		}

		// The raw body has served verification; drop it (never persisted).
		$record->raw_body = '';
	}

	/**
	 * Whether any provider short link in the body resolves to the target.
	 *
	 * Fetches at most five unique short links through the same constrained
	 * fetcher used for sources.
	 *
	 * @param string $body   Fetched source document.
	 * @param string $target Target permalink.
	 * @return bool
	 */
	protected function short_links_reach_target( $body, $target ) {
		foreach ( Target_Verifier::find_short_links( $body ) as $short_url ) {
			$response = call_user_func( $this->fetcher, $short_url );
			if ( Target_Verifier::short_link_resolves_to_target( $response, $target ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Mark create/update/skip status against existing comments.
	 *
	 * @param Preview_Record $record Record.
	 * @return void
	 */
	protected function flag_duplicates( Preview_Record $record ) {
		if ( '' !== $record->error ) {
			return;
		}

		$existing = Duplicate_Detector::find_existing( $record );
		if ( ! $existing ) {
			return;
		}

		$record->existing_comment_id = $existing;

		if ( ! Duplicate_Detector::is_swi_owned( $existing ) ) {
			$record->duplicate_status = 'conflict';
			$record->warnings[]       = sprintf(
				/* translators: %d: comment ID. */
				__( 'Another importer already stored this response on this post (comment %d). Importing skips it; that reply and its moderation stay as they are.', 'social-webmention-importer' ),
				$existing
			);
			return;
		}

		$record->duplicate_status = 'update';
		$record->warnings[]       = sprintf(
			/* translators: %d: comment ID. */
			__( 'A response for this source already exists (comment %d); importing will update it.', 'social-webmention-importer' ),
			$existing
		);
	}
}
