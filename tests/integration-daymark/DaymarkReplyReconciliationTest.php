<?php
/**
 * One response arriving through the importer, the Webmention plugin and
 * Daymark, in both orders.
 *
 * @package CourtneyRDev\SocialWebmentionImporter
 */

namespace CourtneyRDev\SocialWebmentionImporter\Tests\IntegrationDaymark;

use CourtneyRDev\SocialWebmentionImporter\Import\Comment_Importer;
use CourtneyRDev\SocialWebmentionImporter\Import\Preview_Record;
use CourtneyRDev\SocialWebmentionImporter\Import\Preview_Service;
use CourtneyRDev\SocialWebmentionImporter\Plugin;
use Daymark_Plugin;
use Daymark_Settings;
use Daymark_Webmention;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Runs the real Webmention 5.12.0 receiver and Daymark 0.23.0's reply
 * importer. Every HTTP request is answered by pre_http_request; nothing
 * leaves the test process.
 *
 * @coversNothing
 */
class DaymarkReplyReconciliationTest extends WP_UnitTestCase {

	/**
	 * A reply page on an independent site. An IP literal, so neither the
	 * importer nor the Webmention plugin resolves a hostname for it.
	 */
	const SOURCE = 'http://93.184.216.34/replies/riley-1';

	/**
	 * An X reply, as the importer and Daymark's X network name it.
	 */
	const X_ID        = '1234567890123456789';
	const X_CANONICAL = 'https://x.com/alexdoe/status/1234567890123456789';

	/**
	 * First target post.
	 *
	 * @var int
	 */
	protected static $post_a;

	/**
	 * Second target post.
	 *
	 * @var int
	 */
	protected static $post_b;

	/**
	 * URLs requested during the test.
	 *
	 * @var string[]
	 */
	protected $requests = array();

	public static function wpSetUpBeforeClass( $factory ) {
		self::$post_a = $factory->post->create( array( 'post_status' => 'publish' ) );
		self::$post_b = $factory->post->create( array( 'post_status' => 'publish' ) );
	}

	public function set_up() {
		parent::set_up();
		Comment_Importer::register_meta();
		delete_option( Plugin::OPTION_ALLOW_APPROVE );
		delete_option( Daymark_Settings::HOLD_IMPORTED_REPLIES );
		$this->requests         = array();
		$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
		add_filter( 'pre_http_request', array( $this, 'answer_http' ), 10, 3 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'answer_http' ), 10 );
		delete_option( Daymark_Settings::HOLD_IMPORTED_REPLIES );
		parent::tear_down();
	}

	/**
	 * Serve the reply page; answer anything else with a 404.
	 *
	 * @param false|array $pre  Short-circuit value.
	 * @param array       $args Request arguments.
	 * @param string      $url  Requested URL.
	 * @return array
	 */
	public function answer_http( $pre, $args, $url ) {
		$this->requests[] = $url;
		$found            = 0 === strpos( $url, 'http://93.184.216.34/replies/' );
		return array(
			'headers'  => array( 'content-type' => 'text/html; charset=utf-8' ),
			'body'     => $found ? $this->reply_page( $url ) : '',
			'response' => array(
				'code'    => $found ? 200 : 404,
				'message' => $found ? 'OK' : 'Not Found',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * A reply page with the metadata the importer reads and the mf2 the
	 * Webmention plugin reads. The slug names the target post.
	 *
	 * @param string $url Requested URL.
	 * @return string
	 */
	protected function reply_page( $url ) {
		$post_id = false !== strpos( $url, 'for-b' ) ? self::$post_b : self::$post_a;
		$target  = esc_url( get_permalink( $post_id ) );
		return '<!DOCTYPE html><html><head><meta charset="utf-8"/>'
			. '<meta name="author" content="Riley Fixture"/>'
			. '<meta property="og:description" content="This changed how I read docs."/>'
			. '<title>Reply</title></head><body>'
			. '<article class="h-entry"><a class="u-in-reply-to" href="' . $target . '">In reply to</a>'
			. '<a class="p-author h-card" href="http://93.184.216.34/">Riley Fixture</a>'
			. '<div class="e-content">This changed how I read docs.</div></article></body></html>';
	}

	/**
	 * Send a Webmention through the Webmention plugin's REST route.
	 *
	 * @param string $source  Source URL.
	 * @param int    $post_id Target post.
	 * @return \WP_REST_Response
	 */
	protected function send_webmention( $source, $post_id ) {
		$request = new WP_REST_Request( 'POST', '/webmention/1.0/endpoint' );
		$request->set_param( 'source', $source );
		$request->set_param( 'target', get_permalink( $post_id ) );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		return $response;
	}

	/**
	 * Preview a source through the importer's real fetch path.
	 *
	 * @param string $source  Source URL.
	 * @param int    $post_id Target post.
	 * @return Preview_Record
	 */
	protected function preview( $source, $post_id ) {
		$record = ( new Preview_Service() )->preview_url( $source, $post_id );
		$this->assertSame( '', $record->error );
		$this->assertSame( 'verified', $record->verification );
		return $record;
	}

	/**
	 * Import a reply through Daymark's own importer.
	 *
	 * @param int    $post_id      Target post.
	 * @param string $network      Daymark network ID.
	 * @param string $external_id  Platform response ID.
	 * @param string $external_url Platform response URL.
	 * @param string $content      Reply text. Unrelated replies get their own
	 *                             text, so core's duplicate-comment check
	 *                             never decides a test.
	 * @return int Comment ID.
	 */
	protected function daymark_import( $post_id, $network, $external_id, $external_url, $content = 'This sample article changed how I think about docs.' ) {
		$comment_id = Daymark_Plugin::instance()->notifications->import_response(
			$post_id,
			$network,
			array(
				'content'      => $content,
				'author'       => 'Alex Doe',
				'source_label' => 'Reply from X',
				'external_id'  => $external_id,
				'external_url' => $external_url,
				'created_at'   => '2026-08-18 00:00:00',
			)
		);
		$this->assertIsInt( $comment_id );
		return $comment_id;
	}

	/**
	 * A reviewed curated X record.
	 *
	 * @param int $post_id Target post.
	 * @return Preview_Record
	 */
	protected function x_record( $post_id ) {
		$record                = new Preview_Record();
		$record->source_url    = self::X_CANONICAL;
		$record->canonical_url = self::X_CANONICAL;
		$record->provider      = 'x';
		$record->remote_id     = self::X_ID;
		$record->post_id       = $post_id;
		$record->verification  = 'unverified';
		$record->mode          = Plugin::MODE_SOCIAL_LINKBACK;
		$record->response_type = 'comment';
		$record->author_name   = 'Alex Doe';
		$record->author_handle = 'alexdoe';
		$record->author_url    = 'https://x.com/alexdoe';
		$record->content       = 'This sample article changed how I think about docs.';
		$record->published_gmt = '2026-08-18 00:00:00';
		return $record;
	}

	/**
	 * Comments on a post.
	 *
	 * @param int    $post_id Post.
	 * @param string $status  Comment query status.
	 * @return \WP_Comment[]
	 */
	protected function comments_on( $post_id, $status = 'any' ) {
		return get_comments(
			array(
				'post_id' => $post_id,
				'status'  => $status,
			)
		);
	}

	public function test_the_suite_runs_beside_the_webmention_plugin() {
		$this->assertTrue( is_plugin_active( 'webmention/webmention.php' ) );
		$this->assertFalse( Daymark_Webmention::builtin_active(), "Daymark's own receiver is off." );
		$this->assertTrue( Plugin::dependency_active() );
	}

	public function test_webmention_first_then_import_keeps_the_received_reply() {
		$this->send_webmention( self::SOURCE, self::$post_a );
		$received = $this->comments_on( self::$post_a );
		$this->assertCount( 1, $received );
		$received_id = (int) $received[0]->comment_ID;
		$approved    = $received[0]->comment_approved;

		$record = $this->preview( self::SOURCE, self::$post_a );
		$this->assertSame( 'conflict', $record->duplicate_status );
		$this->assertSame( $received_id, $record->existing_comment_id );

		$result = Comment_Importer::import( $record, array(), true );

		$this->assertSame( 'skipped_conflict', $result['status'] );
		$this->assertCount( 1, $this->comments_on( self::$post_a ) );
		$comment = get_comment( $received_id );
		$this->assertSame( $approved, $comment->comment_approved );
		$this->assertSame( self::SOURCE, get_comment_meta( $received_id, 'webmention_source_url', true ), 'The source record stays inspectable.' );
		$this->assertFalse( metadata_exists( 'comment', $received_id, '_swi_original_source_url' ) );
		$this->assertStringNotContainsString( 'Social Webmention Importer', $comment->comment_agent );
	}

	public function test_import_first_then_webmention_keeps_one_reply_with_both_records() {
		$result = Comment_Importer::import( $this->preview( self::SOURCE, self::$post_a ), array(), true );
		$this->assertSame( Comment_Importer::IMPORTED, $result['status'] );
		$this->assertSame( 'approved', wp_get_comment_status( $result['comment_id'] ) );

		$this->send_webmention( self::SOURCE, self::$post_a );

		$this->assertCount( 1, $this->comments_on( self::$post_a ) );
		$this->assertSame( 'approved', wp_get_comment_status( $result['comment_id'] ) );
		$this->assertSame( self::SOURCE, get_comment_meta( $result['comment_id'], '_swi_original_source_url', true ) );
		$this->assertSame( self::SOURCE, get_comment_meta( $result['comment_id'], 'webmention_source_url', true ) );
	}

	public function test_webmention_on_one_post_leaves_the_import_for_another_post_separate() {
		$this->send_webmention( self::SOURCE, self::$post_a );
		$received = $this->comments_on( self::$post_a );

		$result = Comment_Importer::import( $this->preview( 'http://93.184.216.34/replies/riley-1-for-b', self::$post_b ) );

		$this->assertSame( Comment_Importer::IMPORTED, $result['status'] );
		$this->assertCount( 1, $this->comments_on( self::$post_b ) );
		$this->assertEquals( $received, $this->comments_on( self::$post_a ) );
	}

	/**
	 * @dataProvider daymark_identities
	 *
	 * @param string $external_id  Daymark external ID.
	 * @param string $external_url Daymark external URL.
	 */
	public function test_daymark_first_then_import_keeps_the_daymark_reply( $external_id, $external_url ) {
		$daymark = $this->daymark_import( self::$post_a, 'x', $external_id, $external_url );
		$this->assertSame( 'approved', wp_get_comment_status( $daymark ) );

		$result = Comment_Importer::import( $this->x_record( self::$post_a ), array(), true );

		$this->assertSame( 'skipped_conflict', $result['status'] );
		$this->assertSame( $daymark, $result['comment_id'] );
		$this->assertCount( 1, $this->comments_on( self::$post_a ) );
		$this->assertSame( 'x', get_comment_meta( $daymark, '_daymark_comment_source', true ) );
		$this->assertFalse( metadata_exists( 'comment', $daymark, '_swi_original_source_url' ) );
	}

	public function daymark_identities() {
		return array(
			'canonical URL' => array( 'daymark-x-reply-1', self::X_CANONICAL ),
			'external ID'   => array( self::X_ID, 'https://x.com/i/web/status/' . self::X_ID ),
		);
	}

	public function test_an_external_id_from_another_network_is_not_a_match() {
		$daymark = $this->daymark_import( self::$post_a, 'bluesky', self::X_ID, 'https://bsky.app/profile/alex.example/post/3k', 'A Bluesky reply.' );

		$result = Comment_Importer::import( $this->x_record( self::$post_a ) );

		$this->assertSame( Comment_Importer::IMPORTED, $result['status'] );
		$this->assertCount( 2, $this->comments_on( self::$post_a ) );
		$this->assertSame( 'approved', wp_get_comment_status( $daymark ) );
	}

	/**
	 * @dataProvider daymark_identities
	 *
	 * @param string $external_id  Daymark external ID.
	 * @param string $external_url Daymark external URL.
	 */
	public function test_import_first_then_daymark_holds_the_second_copy( $external_id, $external_url ) {
		$imported = Comment_Importer::import( $this->x_record( self::$post_a ), array(), true );
		$this->assertSame( 'approved', wp_get_comment_status( $imported['comment_id'] ) );

		$daymark = $this->daymark_import( self::$post_a, 'x', $external_id, $external_url );

		$visible = $this->comments_on( self::$post_a, 'approve' );
		$this->assertCount( 1, $visible, 'One visible reply.' );
		$this->assertSame( (string) $imported['comment_id'], $visible[0]->comment_ID );
		$this->assertSame( 'unapproved', wp_get_comment_status( $daymark ), 'The second copy waits for review.' );
		$this->assertSame( $external_url, get_comment_meta( $daymark, '_daymark_comment_external_url', true ) );
		$this->assertSame( $external_id, get_comment_meta( $daymark, '_daymark_comment_external_id', true ) );
	}

	public function test_daymark_copy_on_another_post_is_not_held() {
		$imported = Comment_Importer::import( $this->x_record( self::$post_a ), array(), true );
		$this->assertSame( Comment_Importer::IMPORTED, $imported['status'] );

		$daymark = $this->daymark_import( self::$post_b, 'x', self::X_ID, self::X_CANONICAL );

		$this->assertSame( 'approved', wp_get_comment_status( $daymark ), 'Each target post keeps its own reply.' );
		$this->assertSame( 'approved', wp_get_comment_status( $imported['comment_id'] ) );
	}

	/**
	 * @dataProvider moderated_states
	 *
	 * @param string $state    Value set on Daymark's reply.
	 * @param string $expected wp_get_comment_status() afterwards.
	 */
	public function test_reviewer_approval_cannot_promote_a_moderated_daymark_reply( $state, $expected ) {
		update_option( Daymark_Settings::HOLD_IMPORTED_REPLIES, '1' );
		$daymark = $this->daymark_import( self::$post_a, 'x', 'daymark-x-reply-1', self::X_CANONICAL );
		$this->assertSame( 'unapproved', wp_get_comment_status( $daymark ), "Daymark's hold setting applied." );
		wp_set_comment_status( $daymark, $state );

		$result = Comment_Importer::import( $this->x_record( self::$post_a ), array(), true );

		$this->assertSame( 'skipped_conflict', $result['status'] );
		$this->assertSame( $expected, wp_get_comment_status( $daymark ) );
		$this->assertCount( 1, $this->comments_on( self::$post_a ) );
	}

	public function moderated_states() {
		return array(
			'pending' => array( 'hold', 'unapproved' ),
			'spam'    => array( 'spam', 'spam' ),
		);
	}

	public function test_each_moderation_setting_keeps_its_own_scope() {
		// The importer's pending default never reaches Daymark's replies.
		$daymark = $this->daymark_import( self::$post_a, 'x', 'daymark-x-unrelated', 'https://x.com/sam/status/42', 'Unrelated reply one.' );
		$this->assertSame( 'approved', wp_get_comment_status( $daymark ) );

		// An importer record on the post doesn't hold an unrelated Daymark reply.
		Comment_Importer::import( $this->x_record( self::$post_a ) );
		$other = $this->daymark_import( self::$post_a, 'x', 'daymark-x-unrelated-2', 'https://x.com/sam/status/43', 'Unrelated reply two.' );
		$this->assertSame( 'approved', wp_get_comment_status( $other ) );

		// Daymark's hold setting holds Daymark's replies, not imports.
		update_option( Daymark_Settings::HOLD_IMPORTED_REPLIES, '1' );
		$held = $this->daymark_import( self::$post_b, 'x', 'daymark-x-unrelated-3', 'https://x.com/sam/status/44', 'Unrelated reply three.' );
		$this->assertSame( 'unapproved', wp_get_comment_status( $held ) );

		$pending = Comment_Importer::import( $this->x_record( self::$post_b ) );
		$this->assertSame( 'unapproved', wp_get_comment_status( $pending['comment_id'] ), 'Imports stay pending by default.' );

		$record                = $this->x_record( self::$post_b );
		$record->source_url    = 'https://x.com/alexdoe/status/777';
		$record->canonical_url = $record->source_url;
		$record->remote_id     = '777';
		$record->content       = 'A second reply from Alex.';
		$approved              = Comment_Importer::import( $record, array(), true );
		$this->assertSame( 'approved', wp_get_comment_status( $approved['comment_id'] ), "A moderator's approval isn't held by Daymark's setting." );
	}

	public function test_an_unrelated_reply_survives_every_arrival_order() {
		$unrelated   = (int) wp_insert_comment(
			array(
				'comment_post_ID'      => self::$post_a,
				'comment_author'       => 'Visitor',
				'comment_author_email' => 'visitor@example.org',
				'comment_content'      => 'An ordinary comment.',
				'comment_approved'     => 1,
			)
		);
		$before      = get_comment( $unrelated, ARRAY_A );
		$before_meta = get_comment_meta( $unrelated );

		$this->send_webmention( self::SOURCE, self::$post_a );
		$received = $this->comments_on( self::$post_a );
		$received = end( $received );
		$visible  = 'approved' === wp_get_comment_status( $received ) ? 3 : 2;
		Comment_Importer::import( $this->preview( self::SOURCE, self::$post_a ), array(), true );
		Comment_Importer::import( $this->x_record( self::$post_a ), array(), true );
		$this->daymark_import( self::$post_a, 'x', self::X_ID, self::X_CANONICAL );

		$this->assertSame( $before, get_comment( $unrelated, ARRAY_A ) );
		$this->assertSame( $before_meta, get_comment_meta( $unrelated ) );
		$this->assertCount( 4, $this->comments_on( self::$post_a ), 'Visitor, Webmention, import, held Daymark copy.' );
		$this->assertCount( $visible, $this->comments_on( self::$post_a, 'approve' ), 'The held Daymark copy stays out of view.' );
	}

	public function test_every_request_was_answered_in_process() {
		$this->send_webmention( self::SOURCE, self::$post_a );
		$this->preview( self::SOURCE, self::$post_a );

		$this->assertNotEmpty( $this->requests );
		foreach ( $this->requests as $url ) {
			$this->assertStringStartsWith( 'http://93.184.216.34/', $url );
		}
	}
}
