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

use CourtneyRDev\SocialWebmentionImporter\Abilities\Abilities;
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
	 * Public source for the end-to-end paths. An IP literal, so the fetcher
	 * runs no DNS lookup and pre_http_request serves every response.
	 */
	const IP_SOURCE = 'https://93.184.216.34/fixture-reply-9000001';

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

	/**
	 * Targets for the end-to-end paths: the play post is the control that
	 * proves each harness imports, the catalog record must be refused.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	public function data_end_to_end_targets() {
		return array(
			'play post (control)' => array( 'play', Comment_Importer::IMPORTED ),
			'catalog record'      => array( 'catalog', Comment_Importer::FAILED_VALIDATION ),
		);
	}

	/**
	 * The import ability takes a caller-supplied post ID.
	 *
	 * @dataProvider data_end_to_end_targets
	 *
	 * @param string $target   Fixture name: play or catalog.
	 * @param string $expected Expected row status.
	 */
	public function test_import_ability_refuses_a_catalog_record_target( $target, $expected ) {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			$this->markTestSkipped( 'The Abilities API (wp_get_abilities) needs WordPress 6.9 or later.' );
		}
		Abilities::init();
		wp_get_abilities();
		update_option( Abilities::OPTION_IMPORT, true );

		$post_id = $this->target_id( $target );
		$probe   = $this->http_probe( $post_id );
		add_filter( 'pre_http_request', $probe );
		try {
			$result = wp_get_ability( Abilities::CATEGORY . '/import' )->execute(
				array(
					'post_id'         => $post_id,
					'url'             => self::IP_SOURCE,
					'confirm'         => true,
					'confirm_curated' => true,
				)
			);
		} finally {
			remove_filter( 'pre_http_request', $probe );
			delete_option( Abilities::OPTION_IMPORT );
		}

		$this->assertNotWPError( $result );
		$this->assertSame( $expected, $result['status'], $result['message'] );
		if ( 'catalog' === $target ) {
			$this->assertSame( 0, $result['comment_id'] );
			$this->assertSame( array(), $this->comment_ids_on( $this->catalog_id ) );
		} else {
			$this->assertSame( $this->play_id, (int) get_comment( $result['comment_id'] )->comment_post_ID );
		}
	}

	/**
	 * The admin form: preview with the target, then import the reviewed row.
	 *
	 * @dataProvider data_end_to_end_targets
	 *
	 * @param string $target   Fixture name: play or catalog.
	 * @param string $expected Expected row status.
	 */
	public function test_admin_form_import_refuses_a_catalog_record_target( $target, $expected ) {
		$post_id = $this->target_id( $target );
		$probe   = $this->http_probe( $post_id );
		add_filter( 'pre_http_request', $probe );
		try {
			$form     = array(
				'swi_post_id' => $post_id,
				'swi_urls'    => self::IP_SOURCE,
				'_wpnonce'    => wp_create_nonce( 'swi_preview' ),
			);
			$_POST    = $form;
			$_REQUEST = $form;
			$preview  = $this->redirect_from( array( Import_Controller::class, 'handle_preview' ) );
			parse_str( (string) wp_parse_url( $preview, PHP_URL_QUERY ), $preview_args );
			$this->assertNotEmpty( $preview_args['swi_batch'], 'The preview stored a batch.' );

			$form     = array(
				'swi_batch' => $preview_args['swi_batch'],
				'rows'      => array(
					array(
						'import'          => '1',
						'confirm_curated' => '1',
					),
				),
				'_wpnonce'  => wp_create_nonce( 'swi_import' ),
			);
			$_POST    = $form;
			$_REQUEST = $form;
			$report   = $this->redirect_from( array( Import_Controller::class, 'handle_import' ) );
		} finally {
			remove_filter( 'pre_http_request', $probe );
			$_POST    = array();
			$_REQUEST = array();
		}

		parse_str( (string) wp_parse_url( $report, PHP_URL_QUERY ), $report_args );
		$this->assertNotEmpty( $report_args['swi_results'], 'The import stored a report.' );
		$data = get_transient( 'swi_batch_' . get_current_user_id() . '_' . sanitize_key( 'results_' . $report_args['swi_results'] ) );
		$this->assertIsArray( $data );
		$this->assertCount( 1, $data['results'] );
		$this->assertSame( $expected, $data['results'][0]['status'], $data['results'][0]['message'] );
		if ( 'catalog' === $target ) {
			$this->assertSame( 0, $data['results'][0]['comment_id'] );
			$this->assertSame( array(), $this->comment_ids_on( $this->catalog_id ) );
		}
	}

	/**
	 * Refresh re-imports onto the comment's own post. A reply stored on a
	 * catalog record before this guard existed must not be rewritten.
	 *
	 * @dataProvider data_end_to_end_targets
	 *
	 * @param string $target   Fixture name: play or catalog.
	 * @param string $expected Expected row status for a new import; refresh reports updated for the control.
	 */
	public function test_refresh_refuses_a_reply_stored_on_a_catalog_record( $target, $expected ) {
		$record             = $this->reply_record( Plugin::MODE_SOCIAL_LINKBACK );
		$record->source_url = self::IP_SOURCE;
		$record->provider   = 'generic';
		$record->remote_id  = '';
		$seeded             = Comment_Importer::import( $record );
		$this->assertSame( Comment_Importer::IMPORTED, $seeded['status'], $seeded['message'] );
		$comment_id = $seeded['comment_id'];
		$post_id    = $this->target_id( $target );
		wp_update_comment(
			array(
				'comment_ID'      => $comment_id,
				'comment_post_ID' => $post_id,
			)
		);
		$before = get_comment( $comment_id )->comment_content;

		$probe = $this->http_probe( $post_id, 'Rewritten by refresh.' );
		add_filter( 'pre_http_request', $probe );
		try {
			$_GET     = array( 'comment_id' => $comment_id );
			$_REQUEST = array(
				'comment_id' => $comment_id,
				'_wpnonce'   => wp_create_nonce( 'swi_refresh_' . $comment_id ),
			);
			$location = $this->redirect_from( array( Import_Controller::class, 'handle_refresh' ) );
		} finally {
			remove_filter( 'pre_http_request', $probe );
			$_GET     = array();
			$_REQUEST = array();
		}

		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $args );
		if ( 'catalog' === $target ) {
			$this->assertSame( $expected, $args['swi_refreshed'] );
			$this->assertSame( $before, get_comment( $comment_id )->comment_content, 'The refused refresh left the reply as it was.' );
		} else {
			$this->assertSame( Comment_Importer::UPDATED, $args['swi_refreshed'] );
		}
	}

	/**
	 * A post type outside the webmentions-supporting set, and outside the
	 * post/page fallback when no type supports webmentions, is refused.
	 *
	 * @return array<string,array{0:bool}>
	 */
	public function data_webmentions_support_on_posts() {
		return array(
			'posts support webmentions'      => array( true ),
			'no type supports (fallback on)' => array( false ),
		);
	}

	/**
	 * @dataProvider data_webmentions_support_on_posts
	 *
	 * @param bool $posts_support Whether any type supports webmentions.
	 */
	public function test_import_refuses_a_post_type_with_neither_support_nor_fallback( $posts_support ) {
		register_post_type( 'swi_fixture_note', array( 'public' => true ) );
		$note_id = self::factory()->post->create(
			array(
				'post_type'   => 'swi_fixture_note',
				'post_title'  => 'Fixture note',
				'post_status' => 'publish',
			)
		);

		$removed = array();
		if ( ! $posts_support ) {
			foreach ( get_post_types_by_support( 'webmentions' ) as $type ) {
				remove_post_type_support( $type, 'webmentions' );
				$removed[] = $type;
			}
		}

		try {
			$record          = $this->reply_record( Plugin::MODE_SOCIAL_LINKBACK );
			$record->post_id = $note_id;
			$refused         = Comment_Importer::import( $record );

			$control          = $this->reply_record( Plugin::MODE_SOCIAL_LINKBACK );
			$control->post_id = $this->play_id;
			$control_result   = Comment_Importer::import( $control );
		} finally {
			foreach ( $removed as $type ) {
				add_post_type_support( $type, 'webmentions' );
			}
		}

		$this->assertSame( Comment_Importer::FAILED_VALIDATION, $refused['status'], $refused['message'] );
		$this->assertSame( 0, $refused['comment_id'] );
		$this->assertSame( array(), $this->comment_ids_on( $note_id ) );
		$this->assertSame( Comment_Importer::IMPORTED, $control_result['status'], 'A post stays a target: ' . $control_result['message'] );
	}

	/**
	 * Resolve a fixture name to its post ID.
	 *
	 * @param string $target Fixture name: play or catalog.
	 * @return int
	 */
	protected function target_id( $target ) {
		return 'catalog' === $target ? $this->catalog_id : $this->play_id;
	}

	/**
	 * Serve a canned public page for every outbound request.
	 *
	 * The source URL is an IP literal, so no DNS lookup or real request runs.
	 *
	 * @param int    $post_id Post the page links to.
	 * @param string $content Response text.
	 * @return callable
	 */
	protected function http_probe( $post_id, $content = 'Good call on the storm round.' ) {
		$body = '<html><head><meta name="author" content="Fixture Replier"><meta property="og:description" content="'
			. esc_attr( $content ) . '"></head><body><a href="' . esc_url( get_permalink( $post_id ) ) . '">Target</a></body></html>';

		return static function () use ( $body ) {
			return array(
				'headers'  => array( 'content-type' => 'text/html' ),
				'body'     => $body,
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		};
	}

	/**
	 * Run an admin-post handler and return where it redirects.
	 *
	 * The handlers end in wp_safe_redirect() and exit; the redirect filter
	 * throws first, so the test process keeps running.
	 *
	 * @param callable $handler Handler to run.
	 * @return string Redirect location.
	 */
	protected function redirect_from( $handler ) {
		$stop = static function ( $location ) {
			throw new \RuntimeException( $location ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test-only control flow; never rendered.
		};
		add_filter( 'wp_redirect', $stop );
		try {
			call_user_func( $handler );
		} catch ( \RuntimeException $redirect ) {
			return $redirect->getMessage();
		} finally {
			remove_filter( 'wp_redirect', $stop );
		}
		$this->fail( 'The handler returned without redirecting.' );
	}
}
