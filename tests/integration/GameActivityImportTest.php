<?php
/**
 * Imported conversations land on game activity posts, never on a
 * Games Collector catalog record.
 *
 * Post Kinds for IndieWeb stores a play as an ordinary `post` with a term in
 * its `kind` taxonomy. Games Collector stores catalog records as the
 * `gc_game` post type. Neither plugin loads in this test runtime, so set_up()
 * registers both names as bare stand-ins. No code from either plugin is used.
 *
 * Fixtures follow the shared contract: FX-A1 is a play of FX-W1 linked to
 * catalog record FX-C1. IDs are synthetic (9000001 and up).
 *
 * @package CourtneyRDev\SocialWebmentionImporter
 */

namespace CourtneyRDev\SocialWebmentionImporter\Tests\Integration;

use CourtneyRDev\SocialWebmentionImporter\Admin\Import_Controller;
use CourtneyRDev\SocialWebmentionImporter\Import\Comment_Importer;
use CourtneyRDev\SocialWebmentionImporter\Import\Preview_Record;
use CourtneyRDev\SocialWebmentionImporter\Plugin;
use WPAjaxDieContinueException;
use WP_Ajax_UnitTestCase;

/**
 * @covers \CourtneyRDev\SocialWebmentionImporter\Import\Comment_Importer
 * @covers \CourtneyRDev\SocialWebmentionImporter\Admin\Import_Controller
 */
class GameActivityImportTest extends WP_Ajax_UnitTestCase {

	/**
	 * Post Kinds' taxonomy name, read from post-kinds-for-indieweb main 4ee6bdfe.
	 */
	const KIND_TAXONOMY = 'kind';

	/**
	 * Games Collector's catalog post type.
	 */
	const CATALOG_TYPE = 'gc_game';

	/**
	 * PKIW's game_ref meta key: CONTRACT.md §8 O5's proposed default until PKIW-ID names it.
	 */
	const GAME_REF_KEY = '_pkiw_game_ref';

	/**
	 * Administrator running the import.
	 *
	 * @var int
	 */
	protected static $admin_id;

	/**
	 * FX-C1: published Harbor Lights catalog record.
	 *
	 * @var int
	 */
	protected $catalog_id;

	/**
	 * FX-A1: play of Harbor Lights linked to FX-C1.
	 *
	 * @var int
	 */
	protected $play_id;

	/**
	 * FX-A1's game_ref value.
	 *
	 * @var array
	 */
	protected $game_ref;

	public static function wpSetUpBeforeClass( $factory ) {
		self::$admin_id = $factory->user->create( array( 'role' => 'administrator' ) );
	}

	public function set_up() {
		parent::set_up();

		// WP_UnitTestCase resets post types and taxonomies before each test.
		if ( ! post_type_exists( self::CATALOG_TYPE ) ) {
			register_post_type( self::CATALOG_TYPE, array( 'public' => false ) );
		}
		if ( ! taxonomy_exists( self::KIND_TAXONOMY ) ) {
			register_taxonomy( self::KIND_TAXONOMY, 'post', array( 'public' => true ) );
		}
		// The Webmention plugin adds this support to posts and pages.
		add_post_type_support( 'post', 'webmentions' );

		// Import_Controller::init() registers this only in wp-admin.
		if ( ! has_action( 'wp_ajax_swi_post_search' ) ) {
			add_action( 'wp_ajax_swi_post_search', array( Import_Controller::class, 'handle_post_search' ) );
		}

		Comment_Importer::register_meta();
		delete_option( Plugin::OPTION_ALLOW_APPROVE );
		wp_set_current_user( self::$admin_id );

		$this->catalog_id = self::factory()->post->create(
			array(
				'post_type'   => self::CATALOG_TYPE,
				'post_title'  => 'Harbor Lights',
				'post_status' => 'publish',
				'meta_input'  => array(
					'_gc_min_players' => 2,
					'_gc_max_players' => 4,
					'_gc_age'         => 10,
					'_gc_link'        => 'https://www.boardgamegeek.com/boardgame/9000001/',
					'_gc_bgg_id'      => 9000001,
					'_gc_time'        => '45-60',
				),
			)
		);
		$cover_id         = self::factory()->attachment->create_object(
			'harbor-lights-cover.jpg',
			$this->catalog_id,
			array( 'post_mime_type' => 'image/jpeg' )
		);
		set_post_thumbnail( $this->catalog_id, $cover_id );

		$this->game_ref = array(
			'ids'            => array(
				array(
					'provider' => 'bgg',
					'type'     => 'boardgame',
					'id'       => '9000001',
				),
			),
			'catalog'        => array(
				'plugin'  => 'games-collector',
				'post_id' => $this->catalog_id,
			),
			'classification' => '',
			'snapshot'       => array(
				'title'       => 'Harbor Lights',
				'url'         => 'https://boardgamegeek.com/boardgame/9000001',
				'year'        => 1998,
				'cover_url'   => 'https://example.com/fixtures/harbor-lights-cover.jpg',
				'cover_alt'   => 'Harbor Lights box cover',
				'captured_at' => '2026-12-06T00:00:00Z',
			),
			'match'          => 'selected',
		);

		$this->play_id = self::factory()->post->create(
			array(
				'post_title'  => 'Played Harbor Lights',
				'post_status' => 'publish',
				'meta_input'  => array( self::GAME_REF_KEY => $this->game_ref ),
			)
		);
		wp_set_object_terms( $this->play_id, 'play', self::KIND_TAXONOMY );
	}

	/**
	 * A reviewed record for a reply to the play post.
	 *
	 * @param string $mode Import mode.
	 * @return Preview_Record
	 */
	protected function reply_record( $mode ) {
		$record                = new Preview_Record();
		$record->source_url    = 'https://x.com/fixtureplayer/status/9000000000000000001';
		$record->canonical_url = $record->source_url;
		$record->provider      = 'x';
		$record->remote_id     = '9000000000000000001';
		$record->post_id       = $this->play_id;
		$record->mode          = $mode;
		$record->verification  = Plugin::MODE_WEBMENTION === $mode ? 'verified' : 'unverified';
		$record->response_type = 'comment';
		$record->author_name   = 'Fixture Replier';
		$record->author_handle = 'fixtureplayer';
		$record->author_url    = 'https://x.com/fixtureplayer';
		$record->content       = 'Good call on the storm round.';
		$record->published_gmt = '2026-12-06 00:00:00';
		return $record;
	}

	/**
	 * Comment IDs stored on a post, any status.
	 *
	 * @param int $post_id Post ID.
	 * @return int[]
	 */
	protected function comment_ids_on( $post_id ) {
		return array_map(
			'intval',
			get_comments(
				array(
					'post_id' => $post_id,
					'status'  => 'all',
					'fields'  => 'ids',
				)
			)
		);
	}

	/**
	 * Both import modes.
	 *
	 * @return array<string,array{0:string}>
	 */
	public function data_import_modes() {
		return array(
			'verified webmention' => array( Plugin::MODE_WEBMENTION ),
			'curated response'    => array( Plugin::MODE_SOCIAL_LINKBACK ),
		);
	}

	/**
	 * @dataProvider data_import_modes
	 *
	 * @param string $mode Import mode.
	 */
	public function test_reply_on_a_play_post_lands_on_the_play_and_stays_pending( $mode ) {
		// Core's own settings would publish this reply; the importer must still hold it.
		update_option( 'comment_moderation', 0 );
		update_option( 'comment_previously_approved', 0 );
		$this->assertFalse( get_option( Plugin::OPTION_ALLOW_APPROVE ), 'Reviewer approval stays off by default.' );

		$result = Comment_Importer::import( $this->reply_record( $mode ) );

		$this->assertSame( Comment_Importer::IMPORTED, $result['status'], $result['message'] );
		$comment = get_comment( $result['comment_id'] );
		$this->assertInstanceOf( \WP_Comment::class, $comment );
		$this->assertSame( $this->play_id, (int) $comment->comment_post_ID );
		$this->assertSame( '0', $comment->comment_approved, 'An import without an explicit reviewer approval stays pending.' );
		$this->assertSame( $mode, get_comment_meta( $comment->comment_ID, '_swi_import_mode', true ) );
		$this->assertSame( 'https://x.com/fixtureplayer/status/9000000000000000001', get_comment_meta( $comment->comment_ID, '_swi_original_source_url', true ) );
		$this->assertSame( array( (int) $comment->comment_ID ), $this->comment_ids_on( $this->play_id ) );

		// The play keeps its kind and its game_ref.
		$this->assertSame( array( 'play' ), wp_get_post_terms( $this->play_id, self::KIND_TAXONOMY, array( 'fields' => 'slugs' ) ) );
		$this->assertSame( $this->game_ref, get_post_meta( $this->play_id, self::GAME_REF_KEY, true ) );

		// The catalog record gets no comment and no sibling record appears.
		$this->assertSame( array(), $this->comment_ids_on( $this->catalog_id ) );
		$this->assertSame(
			array( $this->catalog_id ),
			get_posts(
				array(
					'post_type'   => self::CATALOG_TYPE,
					'post_status' => 'any',
					'fields'      => 'ids',
				)
			)
		);
	}

	public function test_post_search_offers_the_play_post_and_never_the_catalog_record() {
		$_GET['term']        = 'Harbor Lights';
		$_GET['_ajax_nonce'] = wp_create_nonce( 'swi_post_search' );

		try {
			$this->_handleAjax( 'swi_post_search' );
		} catch ( WPAjaxDieContinueException $e ) {
			unset( $e );
		}

		$response = json_decode( $this->_last_response, true );
		$this->assertIsArray( $response, 'The search returned JSON.' );
		$this->assertTrue( $response['success'] );

		$ids = array_map( 'intval', wp_list_pluck( $response['data'], 'id' ) );
		$this->assertContains( $this->play_id, $ids, 'The play post is a target.' );
		$this->assertNotContains( $this->catalog_id, $ids, 'A gc_game is never a target.' );
	}

	/**
	 * The admin form, refresh and the import ability all write through
	 * Comment_Importer::import() with a caller-supplied post ID, so the
	 * importer itself must refuse a catalog record.
	 *
	 * @dataProvider data_import_modes
	 *
	 * @param string $mode Import mode.
	 */
	public function test_import_aimed_at_a_catalog_record_writes_no_comment( $mode ) {
		$record          = $this->reply_record( $mode );
		$record->post_id = $this->catalog_id;

		$result = Comment_Importer::import( $record );

		$this->assertNotContains( $result['status'], array( Comment_Importer::IMPORTED, Comment_Importer::UPDATED ), $result['message'] );
		$this->assertSame( 0, $result['comment_id'] );
		$this->assertSame( array(), $this->comment_ids_on( $this->catalog_id ) );
	}

	public function test_import_row_action_appears_on_the_play_post_and_not_on_the_catalog_record() {
		$play_actions    = Import_Controller::post_row_actions( array(), get_post( $this->play_id ) );
		$catalog_actions = Import_Controller::post_row_actions( array(), get_post( $this->catalog_id ) );

		$this->assertArrayHasKey( 'swi_import', $play_actions );
		$this->assertArrayNotHasKey( 'swi_import', $catalog_actions );
	}
}
