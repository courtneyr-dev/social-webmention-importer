<?php
/**
 * Comment creation, updates, dedupe, moderation, and display integration.
 *
 * @package CourtneyRDev\SocialWebmentionImporter
 */

namespace CourtneyRDev\SocialWebmentionImporter\Tests\Integration;

use CourtneyRDev\SocialWebmentionImporter\Admin\Import_Controller;
use CourtneyRDev\SocialWebmentionImporter\Admin\Import_Page;
use CourtneyRDev\SocialWebmentionImporter\Display\Attribution;
use CourtneyRDev\SocialWebmentionImporter\Import\Comment_Importer;
use CourtneyRDev\SocialWebmentionImporter\Import\Duplicate_Detector;
use CourtneyRDev\SocialWebmentionImporter\Import\Identity_Store;
use CourtneyRDev\SocialWebmentionImporter\Import\Preview_Record;
use CourtneyRDev\SocialWebmentionImporter\Plugin;
use WP_UnitTestCase;

/**
 * @covers \CourtneyRDev\SocialWebmentionImporter\Import\Comment_Importer
 * @covers \CourtneyRDev\SocialWebmentionImporter\Import\Duplicate_Detector
 * @covers \CourtneyRDev\SocialWebmentionImporter\Import\Identity_Store
 * @covers \CourtneyRDev\SocialWebmentionImporter\Display\Attribution
 */
class ImporterTest extends WP_UnitTestCase {

	/**
	 * Target post shared by the tests.
	 *
	 * @var int
	 */
	protected static $post_id;

	public static function wpSetUpBeforeClass( $factory ) {
		self::$post_id = $factory->post->create(
			array(
				'post_title'  => 'Sample article',
				'post_status' => 'publish',
			)
		);
	}

	public function set_up() {
		parent::set_up();
		Comment_Importer::register_meta();
		delete_option( Plugin::OPTION_ALLOW_APPROVE );
	}

	/**
	 * Comment text as visitors see it. The display filters only load with
	 * Webmention active, which CI doesn't install, so hook them for parity tests.
	 *
	 * @param \WP_Comment $comment Comment.
	 * @return string
	 */
	protected function public_comment_text( $comment ) {
		if ( false === has_filter( 'comment_text', array( Attribution::class, 'append_source_label' ) ) ) {
			add_filter( 'comment_text', array( Attribution::class, 'append_source_label' ), 20, 2 );
		}
		return apply_filters( 'comment_text', get_comment_text( $comment ), $comment, array() );
	}

	/**
	 * A reviewed curated (Mode B) record for the shared post.
	 */
	protected function curated_record() {
		$record                = new Preview_Record();
		$record->source_url    = 'https://x.com/alexdoe/status/1234567890123456789';
		$record->canonical_url = 'https://x.com/alexdoe/status/1234567890123456789';
		$record->provider      = 'x';
		$record->remote_id     = '1234567890123456789';
		$record->post_id       = self::$post_id;
		$record->verification  = 'unverified';
		$record->mode          = Plugin::MODE_SOCIAL_LINKBACK;
		$record->response_type = 'comment';
		$record->author_name   = 'Alex Doe';
		$record->author_handle = 'alexdoe';
		$record->author_url    = 'https://x.com/alexdoe';
		$record->avatar        = 'https://pbs.twimg.com/profile_images/000000000000000000/FIXTURE_400x400.jpg';
		$record->content       = 'This sample article changed how I think about docs.';
		$record->published_gmt = '2026-08-18 00:00:00';
		return $record;
	}

	/**
	 * A reviewed verified (Mode A) record.
	 */
	protected function verified_record() {
		$record               = $this->curated_record();
		$record->verification = 'verified';
		$record->mode         = Plugin::MODE_WEBMENTION;
		return $record;
	}

	public function test_front_stylesheet_version_includes_its_content_hash() {
		$this->go_to( get_permalink( self::$post_id ) );
		Attribution::enqueue_front_styles();

		try {
			$this->assertTrue( wp_style_is( 'swi-front' ) );
			$style = wp_styles()->query( 'swi-front' );
			$file  = SWI_PLUGIN_DIR . 'assets/css/front.css';

			$this->assertSame( SWI_PLUGIN_URL . 'assets/css/front.css', $style->src );
			$this->assertSame( SWI_VERSION . '.' . substr( hash_file( 'md5', $file ), 0, 8 ), $style->ver );
		} finally {
			wp_dequeue_style( 'swi-front' );
			wp_deregister_style( 'swi-front' );
		}
	}

	public function test_curated_import_is_pending_labeled_and_fully_attributed() {
		$result = Comment_Importer::import( $this->curated_record() );

		$this->assertSame( Comment_Importer::IMPORTED, $result['status'] );
		$comment = get_comment( $result['comment_id'] );

		$this->assertSame( '0', $comment->comment_approved, 'Imports default to pending.' );
		$this->assertSame( 'comment', $comment->comment_type );
		$this->assertSame( 'Alex Doe', $comment->comment_author );
		// The author URL drives the theme's CSS network badge.
		$this->assertSame( 'https://x.com/alexdoe', $comment->comment_author_url );

		$this->assertSame( 'social-linkback', get_comment_meta( $comment->comment_ID, 'protocol', true ) );
		$this->assertSame( 'x', get_comment_meta( $comment->comment_ID, '_swi_provider', true ) );
		$this->assertSame( Plugin::MODE_SOCIAL_LINKBACK, get_comment_meta( $comment->comment_ID, '_swi_import_mode', true ) );
		$this->assertNotEmpty( get_comment_meta( $comment->comment_ID, 'avatar', true ) );
		// A curated response never claims Webmention storage.
		$this->assertSame( '', get_comment_meta( $comment->comment_ID, 'webmention_source_url', true ) );

		// The front-end label names the network, links the source, and
		// carries screen-reader text.
		$text = Attribution::append_source_label( $comment->comment_content, $comment );
		$this->assertStringContainsString( 'Originally posted on X', $text );
		$this->assertStringContainsString( 'https://x.com/alexdoe/status/1234567890123456789', $text );
		$this->assertStringContainsString( 'screen-reader-text', $text );
	}

	public function test_imported_comment_never_carries_the_reviewing_admin_ip() {
		$result  = Comment_Importer::import( $this->curated_record() );
		$comment = get_comment( $result['comment_id'] );

		// The comment records a curated snapshot of someone else's public
		// post, not a real submission from this request; stamping the
		// reviewing admin's own REMOTE_ADDR on it would misattribute their
		// IP to the imported author.
		$this->assertSame( '', $comment->comment_author_IP );
	}

	public function test_attachment_avatar_keeps_its_id_and_follows_the_current_url() {
		$attachment_id = wp_insert_attachment(
			array( 'post_mime_type' => 'image/jpeg' ),
			'swi-avatar.jpg'
		);
		$record        = $this->curated_record();
		$original      = Comment_Importer::import( $record );
		$this->assertSame( Comment_Importer::IMPORTED, $original['status'] );

		$manual_fields = Import_Controller::apply_reviewer_edits( $record, array( 'avatar' => (string) $attachment_id ) );
		$result        = Comment_Importer::import( $record, $manual_fields );
		$this->assertSame( Comment_Importer::UPDATED, $result['status'] );
		$this->assertSame( $original['comment_id'], $result['comment_id'] );
		$this->assertSame( (string) $attachment_id, get_comment_meta( $result['comment_id'], 'avatar', true ) );

		if ( class_exists( '\Webmention\Avatar' ) ) {
			$comment      = get_comment( $result['comment_id'] );
			$original_url = wp_get_attachment_url( $attachment_id );
			$this->assertSame( $original_url, get_avatar_url( $comment ) );

			update_post_meta( $attachment_id, '_wp_attached_file', 'swi-avatar-moved.jpg' );
			$current_url = wp_get_attachment_url( $attachment_id );
			$this->assertNotSame( $original_url, $current_url );
			$this->assertSame( $current_url, get_avatar_url( $comment ) );
		}
	}

	public function test_external_avatar_remains_a_url_and_nonimage_id_is_ignored() {
		$record        = $this->curated_record();
		$avatar_url    = 'https://example.org/reviewer-avatar.png';
		$manual_fields = Import_Controller::apply_reviewer_edits( $record, array( 'avatar' => $avatar_url ) );
		$result        = Comment_Importer::import( $record, $manual_fields );
		$this->assertSame( Comment_Importer::IMPORTED, $result['status'] );
		$this->assertSame( $avatar_url, get_comment_meta( $result['comment_id'], 'avatar', true ) );

		$attachment_id = wp_insert_attachment(
			array( 'post_mime_type' => 'application/pdf' ),
			'swi-document.pdf'
		);
		$manual_fields = Import_Controller::apply_reviewer_edits( $record, array( 'avatar' => (string) $attachment_id ) );
		$result        = Comment_Importer::import( $record, $manual_fields );
		$this->assertSame( Comment_Importer::UPDATED, $result['status'] );
		$this->assertSame( $avatar_url, get_comment_meta( $result['comment_id'], 'avatar', true ) );
	}

	public function test_public_preview_matches_the_approved_comment_after_a_form_edit() {
		$record  = $this->curated_record();
		$edited  = "Loved this 🎉\nSecond line with &lt;b&gt;, C:\\\\temp, and <a href=\"https://example.org/?a=1&amp;b=2\">a link</a>. (edited excerpt)";
		$rows    = array( array( 'content' => $edited ) );
		$records = Import_Controller::apply_edits_to_batch( array( $record->to_array() ), $rows );
		$record  = Preview_Record::from_array( $records[0] );
		$preview = Import_Page::preview_html( $record );

		$manual_fields = Import_Controller::apply_reviewer_edits( $record, $rows[0] );
		$this->assertContains( 'content', $manual_fields );
		$result = Comment_Importer::import( $record, $manual_fields );
		$this->assertSame( Comment_Importer::IMPORTED, $result['status'] );
		wp_set_comment_status( $result['comment_id'], 'approve' );
		$comment = get_comment( $result['comment_id'] );

		$this->assertSame( $this->public_comment_text( $comment ), $preview );
		$this->assertStringContainsString( '🎉', $preview );
		$this->assertStringContainsString( '(edited excerpt)', $preview );
		$this->assertStringContainsString( 'C:\\\\temp', $comment->comment_content );
		$this->assertStringContainsString( 'Originally posted on', $preview );
	}

	public function test_update_preview_keeps_review_choices_and_unselects_unsubmitted_rows() {
		$state = Import_Controller::review_form_state(
			array( 0, 1, 2 ),
			array(
				0 => array(
					'import'          => '1',
					'confirm_curated' => '1',
				),
				1 => array( 'content' => 'unchecked or filtered-out row' ),
			),
			array(
				'swi_skip_author_email' => '1',
				'swi_queue_source'      => 'x.com',
				'swi_queue_order'       => 'state',
			)
		);
		$this->assertSame( array( true, false, false ), array_column( $state['rows'], 'import' ) );
		$this->assertTrue( $state['rows'][0]['confirm_curated'] );
		$this->assertFalse( $state['rows'][0]['remember_identity'] );
		$this->assertFalse( $state['approve_now'] );
		$this->assertTrue( $state['skip_author_email'] );
		$this->assertSame( 'x.com', $state['queue_source'] );
		$this->assertSame( 'state', $state['queue_order'] );
	}

	public function test_preview_of_an_existing_import_applies_update_kses_for_admins() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
		kses_remove_filters();
		$record = $this->curated_record();
		$result = Comment_Importer::import( $record );

		$refetched                      = $this->curated_record();
		$refetched->content             = 'First<br>Second';
		$refetched->existing_comment_id = $result['comment_id'];
		$preview                        = Import_Page::preview_html( $refetched );

		Comment_Importer::import( $refetched );
		$comment = get_comment( $result['comment_id'] );
		$this->assertSame( $this->public_comment_text( $comment ), $preview );
	}

	public function test_preview_of_locked_content_applies_update_kses_for_admins() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
		kses_remove_filters();
		$record        = $this->curated_record();
		$manual_fields = Import_Controller::apply_reviewer_edits( $record, array( 'content' => 'First<br>Second' ) );
		$result        = Comment_Importer::import( $record, $manual_fields );

		$refetched                      = $this->curated_record();
		$refetched->content             = 'Fresh parser text.';
		$refetched->existing_comment_id = $result['comment_id'];
		$preview                        = Import_Page::preview_html( $refetched );

		Comment_Importer::import( $refetched );
		$comment = get_comment( $result['comment_id'] );
		$this->assertSame( $this->public_comment_text( $comment ), $preview );
	}

	public function test_public_preview_shows_a_previously_locked_excerpt() {
		$record        = $this->curated_record();
		$manual_fields = Import_Controller::apply_reviewer_edits( $record, array( 'content' => 'Reviewer wording that stays.' ) );
		$result        = Comment_Importer::import( $record, $manual_fields );

		$refetched                      = $this->curated_record();
		$refetched->content             = 'Fresh parser text.';
		$refetched->existing_comment_id = $result['comment_id'];
		$preview                        = Import_Page::preview_html( $refetched );

		$this->assertStringContainsString( 'Reviewer wording that stays.', $preview );
		$this->assertStringNotContainsString( 'Fresh parser text.', $preview );
	}

	public function test_verified_import_uses_webmention_schema() {
		$result  = Comment_Importer::import( $this->verified_record() );
		$comment = get_comment( $result['comment_id'] );

		$this->assertSame( 'webmention', get_comment_meta( $comment->comment_ID, 'protocol', true ) );
		$this->assertSame( 'https://x.com/alexdoe/status/1234567890123456789', get_comment_meta( $comment->comment_ID, 'webmention_source_url', true ) );
		$this->assertSame( get_permalink( self::$post_id ), get_comment_meta( $comment->comment_ID, 'webmention_target_url', true ) );
		$this->assertNotEmpty( get_comment_meta( $comment->comment_ID, 'webmention_last_modified', true ) );
		$this->assertSame( '1', get_comment_meta( $comment->comment_ID, '_swi_target_verified', true ) );

		// No visible source label on verified Webmentions — their display
		// belongs to the Webmention plugin — but the network badge next to
		// the avatar is CSS-only, so a hidden text equivalent is still
		// required for screen readers.
		$text = Attribution::append_source_label( $comment->comment_content, $comment );
		$this->assertStringNotContainsString( 'Originally posted on', $text );
		$this->assertStringContainsString( 'screen-reader-text', $text );
		$this->assertStringContainsString( 'via X', $text );
	}

	public function test_unverified_record_cannot_import_as_webmention() {
		$record       = $this->curated_record();
		$record->mode = Plugin::MODE_WEBMENTION; // Verification stays 'unverified'.

		$result = Comment_Importer::import( $record );
		$this->assertSame( Comment_Importer::FAILED_VERIFICATION, $result['status'] );
	}

	public function test_missing_author_name_fails_validation_instead_of_using_network_name() {
		$record              = $this->curated_record();
		$record->author_name = '';

		$result = Comment_Importer::import( $record );
		$this->assertSame( Comment_Importer::FAILED_VALIDATION, $result['status'] );
	}

	public function test_reimport_updates_instead_of_duplicating_and_twitter_url_dedupes() {
		$first = Comment_Importer::import( $this->curated_record() );
		$this->assertSame( Comment_Importer::IMPORTED, $first['status'] );

		// Same tweet pasted with the legacy domain: same normalized key.
		$again                      = $this->curated_record();
		$again->source_url          = 'https://twitter.com/alexdoe/status/1234567890123456789';
		$again->content             = 'This sample article changed how I think about docs. (edited)';
		$again->existing_comment_id = 0; // Force detector lookup.

		$this->assertSame( $first['comment_id'], Duplicate_Detector::find_existing( $again ) );

		$second = Comment_Importer::import( $again );
		$this->assertSame( Comment_Importer::UPDATED, $second['status'] );
		$this->assertSame( $first['comment_id'], $second['comment_id'] );

		$comments = get_comments(
			array(
				'post_id' => self::$post_id,
				'status'  => 'any',
			)
		);
		$this->assertCount( 1, $comments, 'No duplicate comment rows.' );
		$this->assertStringContainsString( '(edited)', $comments[0]->comment_content );
	}

	public function test_only_successful_update_from_available_source_clears_gone_flag() {
		$record     = $this->curated_record();
		$result     = Comment_Importer::import( $record );
		$comment_id = $result['comment_id'];
		$this->assertSame( Comment_Importer::IMPORTED, $result['status'] );
		update_comment_meta( $comment_id, '_swi_source_gone', true );

		$record->existing_comment_id = $comment_id;
		$record->verification        = 'unknown';
		$result                      = Comment_Importer::import( $record );
		$this->assertSame( Comment_Importer::UPDATED, $result['status'] );
		$this->assertSame( '1', get_comment_meta( $comment_id, '_swi_source_gone', true ) );

		$record->verification = 'unverified';
		$record->author_name  = '';
		$result               = Comment_Importer::import( $record );
		$this->assertSame( Comment_Importer::FAILED_VALIDATION, $result['status'] );
		$this->assertSame( '1', get_comment_meta( $comment_id, '_swi_source_gone', true ) );

		$record->author_name = 'Recovered author';
		$result              = Comment_Importer::import( $record );
		$this->assertSame( Comment_Importer::UPDATED, $result['status'] );
		$this->assertSame( $comment_id, $result['comment_id'] );
		$this->assertFalse( metadata_exists( 'comment', $comment_id, '_swi_source_gone' ) );
		$this->assertSame( 'unapproved', wp_get_comment_status( $comment_id ) );
	}

	public function test_reviewer_locked_fields_survive_refresh() {
		$result = Comment_Importer::import( $this->curated_record(), array( 'author_name' ) );

		// A later parser-driven update (no manual fields) proposes a worse name.
		$refresh                      = $this->curated_record();
		$refresh->author_name         = 'Wrong Parser Name';
		$refresh->existing_comment_id = $result['comment_id'];

		Comment_Importer::import( $refresh, array() );

		$comment = get_comment( $result['comment_id'] );
		$this->assertSame( 'Alex Doe', $comment->comment_author, 'Locked field kept the reviewer value.' );
		// Unlocked fields did refresh.
		$this->assertNotEmpty( get_comment_meta( $result['comment_id'], '_swi_snapshot_hash', true ) );
	}

	public function test_moderation_state_survives_update() {
		$result = Comment_Importer::import( $this->curated_record() );
		wp_set_comment_status( $result['comment_id'], 'approve' );

		$again                      = $this->curated_record();
		$again->existing_comment_id = $result['comment_id'];
		Comment_Importer::import( $again );

		$this->assertSame( '1', get_comment( $result['comment_id'] )->comment_approved, 'Approval survived the update.' );
	}

	public function test_imports_stay_pending_even_when_site_moderation_is_open() {
		update_option( 'comment_moderation', 0 );
		update_option( 'comment_previously_approved', 0 );

		$result  = Comment_Importer::import( $this->curated_record() );
		$comment = get_comment( $result['comment_id'] );

		$this->assertSame( '0', $comment->comment_approved, 'Pending by default regardless of site settings.' );
	}

	public function test_content_is_sanitized_against_comment_policy() {
		$record          = $this->curated_record();
		$record->content = 'Nice <script>alert(1)</script> post <img src=x onerror=alert(1)> <a href="https://example.org" onclick="evil()">link</a>';

		$result  = Comment_Importer::import( $record );
		$comment = get_comment( $result['comment_id'] );

		$this->assertStringNotContainsString( '<script', $comment->comment_content );
		$this->assertStringNotContainsString( 'onerror', $comment->comment_content );
		$this->assertStringNotContainsString( 'onclick', $comment->comment_content );
		$this->assertStringNotContainsString( '<img', $comment->comment_content );
		$this->assertStringContainsString( '<a href="https://example.org"', $comment->comment_content );
	}

	public function test_short_links_are_resolved_at_import_time_and_are_idempotent_on_refresh() {
		$calls = 0;
		$probe = function ( $preempt, $args, $url ) use ( &$calls ) {
			if ( false === strpos( $url, 't.co/FIXTURE00' ) ) {
				return $preempt;
			}
			++$calls;
			return array(
				'headers'       => array(),
				'body'          => 'ok',
				'response'      => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'       => array(),
				'filename'      => null,
				'http_response' => new class() {
					/**
					 * Stand-in for WP_HTTP_Requests_Response, whose
					 * get_response_object()->url is all Safe_Fetcher::get()
					 * reads to learn the redirect's final destination.
					 */
					public function get_response_object() {
						return (object) array( 'url' => 'https://example-blog.test/2026/08/17/sample-article/' );
					}
				},
			);
		};

		$record          = $this->curated_record();
		$record->content = 'Great read <a href="https://t.co/FIXTURE00">https://t.co/FIXTURE00</a>';

		add_filter( 'pre_http_request', $probe, 10, 3 );
		$result = Comment_Importer::import( $record );
		remove_filter( 'pre_http_request', $probe, 10 );

		$comment = get_comment( $result['comment_id'] );
		$this->assertStringContainsString(
			'<a href="https://example-blog.test/2026/08/17/sample-article/" rel="nofollow ugc">example-blog.test/2026/08/17/sample-article/</a>',
			$comment->comment_content
		);
		$this->assertStringNotContainsString( 't.co', $comment->comment_content );
		$this->assertSame( 1, $calls, 'One fetch to resolve the short link.' );

		// A refresh whose parser output already carries the resolved link
		// (e.g. a second import pass in the same request) must not re-fetch it.
		$again                      = $this->curated_record();
		$again->existing_comment_id = $result['comment_id'];
		$again->content             = $comment->comment_content;

		add_filter( 'pre_http_request', $probe, 10, 3 );
		Comment_Importer::import( $again );
		remove_filter( 'pre_http_request', $probe, 10 );

		$this->assertSame( 1, $calls, 'An already-resolved link is not re-fetched on refresh.' );
	}

	public function test_short_link_resolution_failure_leaves_the_link_untouched() {
		$probe = function ( $preempt, $args, $url ) {
			if ( false === strpos( $url, 't.co/DEAD0000' ) ) {
				return $preempt;
			}
			return new \WP_Error( 'http_request_failed', 'Could not resolve host' );
		};

		$record          = $this->curated_record();
		$record->content = 'Broken link <a href="https://t.co/DEAD0000">https://t.co/DEAD0000</a>';

		add_filter( 'pre_http_request', $probe, 10, 3 );
		$result = Comment_Importer::import( $record );
		remove_filter( 'pre_http_request', $probe, 10 );

		$comment = get_comment( $result['comment_id'] );
		$this->assertStringContainsString( 'href="https://t.co/DEAD0000"', $comment->comment_content );
	}

	public function test_one_failed_row_does_not_roll_back_successes() {
		$good = Comment_Importer::import( $this->curated_record() );
		$this->assertSame( Comment_Importer::IMPORTED, $good['status'] );

		$bad                = $this->curated_record();
		$bad->source_url    = 'https://x.com/other/status/999';
		$bad->canonical_url = 'https://x.com/other/status/999';
		$bad->remote_id     = '999';
		$bad->author_name   = ''; // Fails validation.
		$result             = Comment_Importer::import( $bad );

		$this->assertSame( Comment_Importer::FAILED_VALIDATION, $result['status'] );
		$this->assertNotNull( get_comment( $good['comment_id'] ), 'Successful import survived.' );
	}

	public function test_identity_store_round_trip() {
		Identity_Store::save(
			'x',
			array(
				'handle' => 'AlexDoe',
				'name'   => 'Alex Doe',
				'url'    => 'https://x.com/alexdoe',
				'avatar' => 'https://pbs.twimg.com/profile_images/000000000000000000/FIXTURE_400x400.jpg',
			)
		);

		$record                = new Preview_Record();
		$record->provider      = 'x';
		$record->author_handle = 'alexdoe'; // Case-insensitive key.
		Identity_Store::apply( $record );

		$this->assertSame( 'Alex Doe', $record->author_name );
		$this->assertSame( 'identity-store', $record->extraction['author_name'] );

		// A parser value can no longer displace the confirmed identity.
		$record->offer( 'author_name', 'Scraped Name', 'jsonld' );
		$this->assertSame( 'Alex Doe', $record->author_name );
	}

	public function test_capability_gate() {
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $subscriber );
		$this->assertFalse( Plugin::user_can_import( self::$post_id ) );

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$this->assertTrue( Plugin::user_can_import( self::$post_id ) );
	}

	public function test_menu_registers_beside_webmention_under_indieweb() {
		global $submenu;
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		if ( ! class_exists( 'IndieWeb_Plugin' ) ) {
			eval( 'class IndieWeb_Plugin {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test stub for the menu gate.
		}

		\CourtneyRDev\SocialWebmentionImporter\Admin\Import_Page::register_page();

		$slugs = wp_list_pluck( $submenu['indieweb'] ?? array(), 2 );
		$this->assertContains( 'tools.php?page=social-webmention-importer', $slugs );
	}

	public function test_tools_entry_nests_directly_under_webmention() {
		global $submenu;
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$submenu['tools.php'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test fixture resets the WordPress submenu before exercising the ordering callback.
		add_submenu_page( 'tools.php', 'Import', 'Import', 'manage_options', 'import.php' );
		\CourtneyRDev\SocialWebmentionImporter\Admin\Import_Page::register_page();
		add_submenu_page( 'tools.php', 'Scheduled Actions', 'Scheduled Actions', 'manage_options', 'scheduled-actions' );
		add_submenu_page( 'tools.php', 'Webmention', 'Webmention', 'manage_options', 'webmention-tools' );

		\CourtneyRDev\SocialWebmentionImporter\Admin\Import_Page::nest_under_webmention_tools();

		$slugs = array_values( wp_list_pluck( $submenu['tools.php'], 2 ) );
		$wm    = array_search( 'webmention-tools', $slugs, true );
		$this->assertSame( $wm + 1, array_search( 'social-webmention-importer', $slugs, true ) );
	}

	public function test_reviewer_approve_on_import() {
		// Without moderation rights the approve request is ignored.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$result = Comment_Importer::import( $this->curated_record(), array(), true );
		$this->assertSame( '0', get_comment( $result['comment_id'] )->comment_approved );

		// A moderator's explicit request publishes on import.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$record                = $this->curated_record();
		$record->source_url    = 'https://x.com/alexdoe/status/555';
		$record->canonical_url = 'https://x.com/alexdoe/status/555';
		$record->remote_id     = '555';
		$record->content       = 'Approved-on-import content.';
		$result                = Comment_Importer::import( $record, array(), true );
		$this->assertSame( '1', get_comment( $result['comment_id'] )->comment_approved );

		// Default stays pending.
		$record                = $this->curated_record();
		$record->source_url    = 'https://x.com/alexdoe/status/556';
		$record->canonical_url = 'https://x.com/alexdoe/status/556';
		$record->remote_id     = '556';
		$record->content       = 'Default pending content.';
		$result                = Comment_Importer::import( $record );
		$this->assertSame( '0', get_comment( $result['comment_id'] )->comment_approved );
	}

	public function test_provider_and_no_avatar_comment_classes() {
		$with_avatar = Comment_Importer::import( $this->curated_record() );

		$without                = $this->curated_record();
		$without->source_url    = 'https://www.linkedin.com/feed/update/urn:li:activity:123?commentUrn=urn%3Ali%3Acomment%3A%28activity%3A123%2C456%29';
		$without->canonical_url = 'https://www.linkedin.com/feed/update/urn:li:activity:123?commentUrn=urn%3Ali%3Acomment%3A%28activity%3A123%2C456%29';
		$without->provider      = 'linkedin';
		$without->remote_id     = '123.456';
		$without->avatar        = '';
		$without->author_name   = 'Jordan Sample';
		$without->content       = 'A different LinkedIn reply.';
		$no_avatar              = Comment_Importer::import( $without );

		$classes = Attribution::provider_comment_class( array( 'comment' ), array(), $with_avatar['comment_id'], get_comment( $with_avatar['comment_id'] ) );
		$this->assertContains( 'swi-provider-x', $classes );
		$this->assertNotContains( 'swi-no-avatar', $classes );

		$classes = Attribution::provider_comment_class( array( 'comment' ), array(), $no_avatar['comment_id'], get_comment( $no_avatar['comment_id'] ) );
		$this->assertContains( 'swi-provider-linkedin', $classes );
		$this->assertContains( 'swi-no-avatar', $classes );

		// A non-imported comment gets no swi classes.
		$plain   = self::factory()->comment->create( array( 'comment_post_ID' => self::$post_id ) );
		$classes = Attribution::provider_comment_class( array( 'comment' ), array(), $plain, get_comment( $plain ) );
		$this->assertSame( array( 'comment' ), $classes );
	}

	public function test_registered_meta_is_typed_and_authorized() {
		$registered = get_registered_meta_keys( 'comment' );

		$this->assertArrayHasKey( '_swi_provider', $registered );
		$this->assertSame( 'string', $registered['_swi_provider']['type'] );
		$this->assertFalse( $registered['_swi_provider']['show_in_rest'] );
		$this->assertSame( 'boolean', $registered['_swi_target_verified']['type'] );

		// Unauthorized users cannot edit protected _swi meta.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertFalse( current_user_can( 'edit_comment_meta', 0, '_swi_provider' ) );
	}

	public function data_alert_locales() {
		return array(
			'default' => array( '', 'de_DE', false ),
			'explicit' => array( 'fr_FR', 'fr_FR', false ),
			'no user' => array( null, 'de_DE', false ),
			'same' => array( 'es_ES', 'es_ES', false ),
			'exception' => array( 'fr_FR', 'fr_FR', true ),
		);
	}

	/** @dataProvider data_alert_locales */
	public function test_alert_locales( $preference, $expected, $fail ) {
		global $wp_locale_switcher;
		$old = $wp_locale_switcher;
		$before = array( $_GET, $_REQUEST );
		add_filter( 'pre_wp_mail', '__return_true' );
		add_filter( 'get_available_languages', static fn() => array( 'de_DE','es_ES','fr_FR' ) );
		update_option( 'WPLANG', 'de_DE' );
		$wp_locale_switcher = new \WP_Locale_Switcher();
		$wp_locale_switcher->init();
		$email = 'recipient@example.invalid';
		if ( null !== $preference ) {
			$admin = self::factory()->user->create( array( 'role'=>'administrator','user_email'=>$email ) );
			update_user_meta( $admin, 'locale', $preference );
		}
		update_option( 'admin_email', $email );
		$editor = self::factory()->user->create( array( 'role'=>'editor' ) );
		update_user_meta( $editor, 'locale', 'es_ES' );
		wp_set_current_user( $editor );
		$id = self::factory()->comment->create( array( 'comment_post_ID'=>self::$post_id, 'comment_approved'=>1 ) );
		update_comment_meta( $id, '_swi_original_source_url', 'https://example.org/gone' );
		add_filter( 'pre_http_request', static fn() => new \WP_Error( 'gone', 'Gone' ) );
		$_GET = $_REQUEST = array( 'comment_id'=>$id, '_wpnonce'=>wp_create_nonce( 'swi_refresh_'.$id ) );
		$locales = array();
		add_filter( 'gettext_social-webmention-importer', static function ( $text, $original ) use ( &$locales ) {
			if ( str_starts_with( $original, 'Imported social response needs review' ) || str_starts_with( $original, 'The source %1$s' ) ) $locales[] = get_locale();
			return $text;
		}, 10, 2 );
		$sent = array();
		add_filter( 'pre_wp_mail', static function ( $skip, $args ) use ( &$sent, $fail ) {
			$sent[] = array( $args['to'], get_locale() );
			if ( $fail ) throw new \RuntimeException( 'mail error' );
			return true;
		}, 99, 2 );
		add_filter( 'wp_redirect', static function ( $url ) { throw new \RuntimeException( $url ); } );
		try {
			$this->assertTrue( switch_to_user_locale( $editor ) );
			try {
				Import_Controller::handle_refresh();
				$this->fail('Expected a redirect or mail error');
			} catch ( \RuntimeException $e ) {
				$this->assertStringContainsString( $fail ? 'mail error' : 'swi_refreshed=gone', $e->getMessage() );
			}
			echo "Alert expected $expected observed " . implode(',', $locales) . " caller " . get_locale() . PHP_EOL;
			$this->assertSame( array($expected,$expected), $locales );
			$this->assertSame( array(array($email,$expected)), $sent );
			$this->assertSame( 'es_ES', get_locale() );
			$this->assertSame( '0', get_comment($id)->comment_approved );
		} finally {
			restore_current_locale();
			$wp_locale_switcher = $old;
			list( $_GET, $_REQUEST ) = $before;
		}
	}
}
