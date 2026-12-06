<?php
/**
 * Reconciling an imported response with replies already on the post.
 *
 * @package CourtneyRDev\SocialWebmentionImporter
 */

namespace CourtneyRDev\SocialWebmentionImporter\Tests\Integration;

use CourtneyRDev\SocialWebmentionImporter\Import\Comment_Importer;
use CourtneyRDev\SocialWebmentionImporter\Import\Preview_Record;
use CourtneyRDev\SocialWebmentionImporter\Import\Preview_Service;
use CourtneyRDev\SocialWebmentionImporter\Plugin;
use CourtneyRDev\SocialWebmentionImporter\Tests\Fixtures;
use WP_UnitTestCase;

/**
 * An import updates only records this plugin wrote, on the same post.
 * A reply another importer stored is surfaced and left alone, and a
 * reviewer's approval never promotes a reply someone already moderated.
 *
 * @covers \CourtneyRDev\SocialWebmentionImporter\Import\Comment_Importer
 * @covers \CourtneyRDev\SocialWebmentionImporter\Import\Duplicate_Detector
 * @covers \CourtneyRDev\SocialWebmentionImporter\Import\Preview_Service
 */
class ReplyReconciliationTest extends WP_UnitTestCase {

	/**
	 * Source of the response both importers see. An IP literal, so the
	 * fetch policy resolves no hostname.
	 */
	const SOURCE = 'http://93.184.216.34/replies/riley-1';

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

	public static function wpSetUpBeforeClass( $factory ) {
		self::$post_a = $factory->post->create( array( 'post_status' => 'publish' ) );
		self::$post_b = $factory->post->create( array( 'post_status' => 'publish' ) );
	}

	public function set_up() {
		parent::set_up();
		Comment_Importer::register_meta();
		delete_option( Plugin::OPTION_ALLOW_APPROVE );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * A reviewed, verified record for SOURCE on a post.
	 *
	 * @param int $post_id Target post.
	 * @return Preview_Record
	 */
	protected function record( $post_id ) {
		$record                = new Preview_Record();
		$record->source_url    = self::SOURCE;
		$record->canonical_url = self::SOURCE;
		$record->provider      = 'generic';
		$record->post_id       = $post_id;
		$record->verification  = 'verified';
		$record->mode          = Plugin::MODE_WEBMENTION;
		$record->response_type = 'comment';
		$record->author_name   = 'Riley Fixture';
		$record->author_url    = 'http://93.184.216.34/';
		$record->content       = 'Imported text for this reply.';
		$record->published_gmt = '2026-08-18 12:00:00';
		return $record;
	}

	/**
	 * A reply stored the way the Webmention plugin stores one.
	 *
	 * @param int        $post_id  Target post.
	 * @param int|string $approved Moderation state.
	 * @return int Comment ID.
	 */
	protected function received_reply( $post_id, $approved ) {
		return (int) wp_insert_comment(
			array(
				'comment_post_ID'  => $post_id,
				'comment_author'   => 'Received Author',
				'comment_content'  => 'Received through Webmention.',
				'comment_type'     => 'comment',
				'comment_agent'    => 'Webmention receiver',
				'comment_approved' => $approved,
				'comment_meta'     => array(
					'protocol'              => 'webmention',
					'webmention_source_url' => self::SOURCE,
					'url'                   => self::SOURCE,
				),
			)
		);
	}

	/**
	 * Comments on a post in every moderation state.
	 *
	 * @param int $post_id Post.
	 * @return \WP_Comment[]
	 */
	protected function comments_on( $post_id ) {
		return get_comments(
			array(
				'post_id' => $post_id,
				'status'  => 'any',
			)
		);
	}

	public function test_import_skips_a_reply_another_importer_stored_on_the_same_post() {
		$received = $this->received_reply( self::$post_a, 1 );

		$result = Comment_Importer::import( $this->record( self::$post_a ), array(), true );

		$this->assertSame( 'skipped_conflict', $result['status'] );
		$this->assertSame( $received, $result['comment_id'], 'The result names the reply that already exists.' );
		$this->assertCount( 1, $this->comments_on( self::$post_a ) );

		$comment = get_comment( $received );
		$this->assertSame( 'Received Author', $comment->comment_author );
		$this->assertSame( 'Received through Webmention.', $comment->comment_content );
		$this->assertSame( 'Webmention receiver', $comment->comment_agent );
		$this->assertFalse( metadata_exists( 'comment', $received, '_swi_original_source_url' ), 'The received reply is not claimed.' );
	}

	/**
	 * @dataProvider moderated_states
	 *
	 * @param string $state    Value set on the received reply.
	 * @param string $expected wp_get_comment_status() afterwards.
	 */
	public function test_reviewer_approval_cannot_promote_another_importers_reply( $state, $expected ) {
		$received = $this->received_reply( self::$post_a, 0 );
		wp_set_comment_status( $received, $state );

		$result = Comment_Importer::import( $this->record( self::$post_a ), array(), true );

		$this->assertSame( 'skipped_conflict', $result['status'] );
		$this->assertSame( $expected, wp_get_comment_status( $received ) );
		$this->assertCount( 1, $this->comments_on( self::$post_a ) );
	}

	public function moderated_states() {
		return array(
			'pending' => array( 'hold', 'unapproved' ),
			'spam'    => array( 'spam', 'spam' ),
		);
	}

	/**
	 * @dataProvider moderated_states_for_owned_records
	 *
	 * @param string $state    Value set on the imported reply.
	 * @param string $expected wp_get_comment_status() afterwards.
	 */
	public function test_update_keeps_a_spam_or_trash_verdict_on_an_imported_reply( $state, $expected ) {
		$first = Comment_Importer::import( $this->record( self::$post_a ) );
		wp_set_comment_status( $first['comment_id'], $state );

		$again          = $this->record( self::$post_a );
		$again->content = 'Refreshed text for this reply.';
		$result         = Comment_Importer::import( $again, array(), true );

		$this->assertSame( Comment_Importer::UPDATED, $result['status'] );
		$this->assertSame( $first['comment_id'], $result['comment_id'] );
		$this->assertSame( $expected, wp_get_comment_status( $first['comment_id'] ) );
		$this->assertSame( 'Refreshed text for this reply.', get_comment( $first['comment_id'] )->comment_content );
	}

	public function moderated_states_for_owned_records() {
		return array(
			'spam'  => array( 'spam', 'spam' ),
			'trash' => array( 'trash', 'trash' ),
		);
	}

	public function test_pending_imported_reply_is_approved_only_by_a_moderator_who_asks() {
		$first = Comment_Importer::import( $this->record( self::$post_a ) );
		$this->assertSame( 'unapproved', wp_get_comment_status( $first['comment_id'] ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		Comment_Importer::import( $this->record( self::$post_a ), array(), true );
		$this->assertSame( 'unapproved', wp_get_comment_status( $first['comment_id'] ), 'No capability, no promotion.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Comment_Importer::import( $this->record( self::$post_a ) );
		$this->assertSame( 'unapproved', wp_get_comment_status( $first['comment_id'] ), 'No request, no promotion.' );

		Comment_Importer::import( $this->record( self::$post_a ), array(), true );
		$this->assertSame( 'approved', wp_get_comment_status( $first['comment_id'] ) );
		$this->assertCount( 1, $this->comments_on( self::$post_a ) );
	}

	public function test_preview_surfaces_another_importers_reply_as_a_conflict() {
		$received = $this->received_reply( self::$post_a, 1 );
		$page     = '<html><head><meta name="author" content="Riley Fixture"/><meta property="og:description" content="Imported text for this reply."/></head>'
			. '<body><p>Replying to <a href="' . esc_url( get_permalink( self::$post_a ) ) . '">the post</a>.</p></body></html>';
		$service  = new Preview_Service( null, Fixtures::fetcher( array( '93.184.216.34' => $page ) ) );

		$record = $service->preview_url( self::SOURCE, self::$post_a );

		$this->assertSame( 'verified', $record->verification );
		$this->assertSame( 'conflict', $record->duplicate_status );
		$this->assertSame( $received, $record->existing_comment_id );
		$this->assertStringContainsString( (string) $received, implode( ' ', $record->warnings ) );

		// A record this plugin wrote is still offered as an update.
		wp_delete_comment( $received, true );
		$owned  = Comment_Importer::import( $this->record( self::$post_a ) );
		$record = $service->preview_url( self::SOURCE, self::$post_a );
		$this->assertSame( 'update', $record->duplicate_status );
		$this->assertSame( $owned['comment_id'], $record->existing_comment_id );
	}

	public function test_same_response_on_a_second_post_is_its_own_reply() {
		$received = $this->received_reply( self::$post_a, 1 );

		$first = Comment_Importer::import( $this->record( self::$post_b ) );
		$again = Comment_Importer::import( $this->record( self::$post_b ) );

		$this->assertSame( Comment_Importer::IMPORTED, $first['status'] );
		$this->assertSame( Comment_Importer::UPDATED, $again['status'] );
		$this->assertSame( $first['comment_id'], $again['comment_id'] );
		$this->assertSame( (string) self::$post_b, get_comment( $first['comment_id'] )->comment_post_ID );
		$this->assertCount( 1, $this->comments_on( self::$post_b ) );
		$this->assertCount( 1, $this->comments_on( self::$post_a ) );
		$this->assertSame( 'Received through Webmention.', get_comment( $received )->comment_content );
	}

	public function test_an_existing_id_from_another_post_is_never_updated() {
		$on_a = Comment_Importer::import( $this->record( self::$post_a ) );

		$record                      = $this->record( self::$post_b );
		$record->content             = 'Text meant for the second post.';
		$record->existing_comment_id = $on_a['comment_id'];
		$result                      = Comment_Importer::import( $record, array(), true );

		$this->assertSame( 'skipped_conflict', $result['status'] );
		$this->assertSame( 'Imported text for this reply.', get_comment( $on_a['comment_id'] )->comment_content );
		$this->assertSame( 'unapproved', wp_get_comment_status( $on_a['comment_id'] ) );
		$this->assertCount( 0, $this->comments_on( self::$post_b ) );
	}

	public function test_an_unrelated_reply_survives_reconciliation() {
		$unrelated = (int) wp_insert_comment(
			array(
				'comment_post_ID'      => self::$post_a,
				'comment_author'       => 'Visitor',
				'comment_author_email' => 'visitor@example.org',
				'comment_author_url'   => 'https://visitor.example/',
				'comment_content'      => 'An ordinary comment.',
				'comment_approved'     => 1,
			)
		);
		add_comment_meta( $unrelated, 'protocol', 'webmention' );
		add_comment_meta( $unrelated, 'webmention_source_url', 'https://visitor.example/reply' );
		$before      = get_comment( $unrelated, ARRAY_A );
		$before_meta = get_comment_meta( $unrelated );

		$this->received_reply( self::$post_a, 1 );
		Comment_Importer::import( $this->record( self::$post_a ), array(), true );
		$other                = $this->record( self::$post_a );
		$other->source_url    = 'http://93.184.216.34/replies/riley-2';
		$other->canonical_url = $other->source_url;
		Comment_Importer::import( $other, array(), true );
		Comment_Importer::import( $other, array(), true );

		$this->assertSame( $before, get_comment( $unrelated, ARRAY_A ) );
		$this->assertSame( $before_meta, get_comment_meta( $unrelated ) );
		$this->assertCount( 3, $this->comments_on( self::$post_a ) );
	}
}
