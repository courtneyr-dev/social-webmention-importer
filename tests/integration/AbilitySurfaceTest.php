<?php
/**
 * Pins the ability surface: exact schemas, the role matrix on the PHP and
 * REST channels, the confirm guard, and that no stored secret leaks.
 *
 * The abilities come from the plugin's own plugins_loaded bootstrap
 * (tests/bootstrap.php satisfies the Webmention gate); this test never calls
 * Abilities::init(), and the live registry must hold exactly the MATRIX
 * abilities.
 *
 * The secret scan serves every REST call through WP_REST_Server::serve_request()
 * and reads the status, every sent header and the echoed body. Each canary is
 * matched raw, JSON-escaped, base64 (standard and URL-safe), URL-encoded,
 * HTML-escaped and by any 16-character fragment.
 *
 * Regenerate the snapshot after an intended schema change with
 * SWI_UPDATE_SURFACE_SNAPSHOT=1 composer test, then review the diff.
 *
 * @package CourtneyRDev\SocialWebmentionImporter
 */

namespace CourtneyRDev\SocialWebmentionImporter\Tests\Integration;

use CourtneyRDev\SocialWebmentionImporter\Abilities\Abilities;
use CourtneyRDev\SocialWebmentionImporter\Import\Comment_Importer;
use CourtneyRDev\SocialWebmentionImporter\Import\Identity_Store;
use CourtneyRDev\SocialWebmentionImporter\Plugin;
use WP_Application_Passwords;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_Session_Tokens;
use WP_UnitTestCase;

/**
 * @covers \CourtneyRDev\SocialWebmentionImporter\Abilities\Abilities
 */
class AbilitySurfaceTest extends WP_UnitTestCase {

	const SNAPSHOT = __DIR__ . '/../fixtures/ability-surface.json';

	const PREVIEW = 'social-webmention-importer/preview';
	const IMPORT  = 'social-webmention-importer/import';

	/**
	 * Expected permission per ability and role, with both ability switches on
	 * and the target post owned by an author. Both abilities need
	 * manage_options, moderate_comments and edit_post on the target, so only
	 * administrators pass. Editors moderate and edit but lack manage_options.
	 */
	const MATRIX = array(
		self::PREVIEW => array(
			'anonymous'     => false,
			'subscriber'    => false,
			'author'        => false,
			'editor'        => false,
			'administrator' => true,
		),
		self::IMPORT  => array(
			'anonymous'     => false,
			'subscriber'    => false,
			'author'        => false,
			'editor'        => false,
			'administrator' => true,
		),
	);

	const ROLES = array( 'anonymous', 'subscriber', 'author', 'editor', 'administrator' );

	const SOURCE_URL = 'https://93.184.216.34/surface-response';

	/**
	 * Characters every escaping form changes; the matcher self-test puts them
	 * between runs of 8 hex digits in its control canary.
	 */
	const SPECIAL_CHARACTERS = '/+=&<>"\'';

	/**
	 * The shortest canary fragment the scan matches. Seeded canaries carry 24
	 * random characters after "swicanary", so any 16 characters of one are
	 * unambiguous.
	 */
	const FRAGMENT = 16;

	/**
	 * Canaries matched by their forms only: the identity URL starts with
	 * ordinary URL text a 16-character window would find in any permalink.
	 * Its random part is scanned by fragment under its own label.
	 */
	const FORMS_ONLY = array( 'identity-url' );

	/**
	 * User ID per role; anonymous is 0.
	 *
	 * @var array<string,int>
	 */
	protected static $users = array();

	/**
	 * Target post IDs by status, all owned by the author.
	 *
	 * @var array<string,int>
	 */
	protected static $posts = array();

	/**
	 * HTTP requests seen by the preemption probe.
	 *
	 * @var int
	 */
	protected $http_calls = 0;

	/**
	 * Extra posts the preemption fixture links to, for disposable imports.
	 *
	 * @var int[]
	 */
	protected $extra_targets = array();

	public static function wpSetUpBeforeClass( $factory ) {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		self::$users = array( 'anonymous' => 0 );
		foreach ( array_slice( self::ROLES, 1 ) as $role ) {
			self::$users[ $role ] = $factory->user->create( array( 'role' => $role ) );
		}
		foreach ( array( 'publish', 'private' ) as $status ) {
			self::$posts[ $status ] = $factory->post->create(
				array(
					'post_author' => self::$users['author'],
					'post_status' => $status,
				)
			);
		}
	}

	public function set_up() {
		parent::set_up();
		if ( ! function_exists( 'wp_register_ability' ) ) {
			$this->markTestSkipped( 'The Abilities API needs WordPress 6.9 or later.' );
		}

		update_option( Abilities::OPTION_PREVIEW, true );
		update_option( Abilities::OPTION_IMPORT, true );
		$this->http_calls    = 0;
		$this->extra_targets = array();
		add_filter( 'pre_http_request', array( $this, 'preempt_http' ) );

		global $wp_rest_server;
		// A server that records what serve_request() sends instead of sending it.
		$wp_rest_server = new class() extends WP_REST_Server {
			/**
			 * Headers serve_request() sent.
			 *
			 * @var array<string,string>
			 */
			public $sent_headers = array();

			/**
			 * Status serve_request() set.
			 *
			 * @var int
			 */
			public $sent_status = 0;

			// phpcs:disable Squiz.Commenting.FunctionComment.Missing
			public function send_header( $key, $value ) {
				$this->sent_headers[ $key ] = $value;
			}

			public function remove_header( $key ) {
				unset( $this->sent_headers[ $key ] );
			}

			protected function set_status( $code ) {
				$this->sent_status = (int) $code;
			}
			// phpcs:enable
		};
		do_action( 'rest_api_init', $wp_rest_server );
		wp_set_current_user( 0 );
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'preempt_http' ) );
		delete_option( Abilities::OPTION_PREVIEW );
		delete_option( Abilities::OPTION_IMPORT );
		delete_option( Identity_Store::OPTION );
		global $wp_rest_server;
		$wp_rest_server = null;
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	public function test_schema_snapshot_matches_registered_abilities_byte_for_byte() {
		$actual = $this->encode( $this->surface() ) . "\n";

		if ( getenv( 'SWI_UPDATE_SURFACE_SNAPSHOT' ) ) {
			file_put_contents( self::SNAPSHOT, $actual ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		$this->assertFileExists( self::SNAPSHOT );
		$this->assertSame(
			file_get_contents( self::SNAPSHOT ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$actual,
			'The ability surface changed. If intended, regenerate tests/fixtures/ability-surface.json and review the diff.'
		);
	}

	public function test_plugin_bootstrap_registers_exactly_the_matrix_abilities() {
		$this->assertTrue( Plugin::dependency_active(), 'The Webmention gate must be satisfied, or the bootstrap registers nothing.' );
		$this->assertNotFalse( has_action( 'wp_abilities_api_init', array( Abilities::class, 'register_abilities' ) ), 'Plugin::init() must hook the abilities.' );

		$names = array();
		foreach ( wp_get_abilities() as $ability ) {
			if ( str_starts_with( $ability->get_name(), Abilities::CATEGORY . '/' ) ) {
				$names[] = $ability->get_name();
			}
		}
		sort( $names );
		$expected = array_keys( self::MATRIX );
		sort( $expected );
		$this->assertSame( $expected, $names, 'The live registry must hold exactly the MATRIX abilities.' );
	}

	public function test_rest_lists_the_same_schemas_as_php() {
		wp_set_current_user( self::$users['administrator'] );

		foreach ( array_keys( self::MATRIX ) as $name ) {
			$ability  = wp_get_ability( $name );
			$response = rest_do_request( new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/' . $name ) );
			$this->assertSame( 200, $response->get_status(), $name . ' is listed over REST.' );
			$data = $response->get_data();

			$php_input = $ability->get_input_schema();
			$rest_in   = $data['input_schema'];
			if ( self::IMPORT === $name ) {
				// Documented exception: core's wp_prepare_json_schema_for_client() drops
				// "const", which is not in rest_get_allowed_schema_keywords(). The PHP
				// schema keeps const:true and execute_import() enforces confirm === true
				// itself (see test_import_confirm_guard_holds_on_php_and_rest).
				$this->assertTrue( $php_input['properties']['confirm']['const'] );
				unset( $php_input['properties']['confirm']['const'], $rest_in['properties']['confirm']['const'] );
			}

			$this->assertSame( $this->encode( $php_input ), $this->encode( $rest_in ), $name . ' input schema differs between PHP and REST.' );
			$this->assertSame( $this->encode( $ability->get_output_schema() ), $this->encode( $data['output_schema'] ), $name . ' output schema differs between PHP and REST.' );
		}
	}

	public function test_php_permission_matrix() {
		foreach ( self::$posts as $status => $post_id ) {
			foreach ( self::MATRIX as $name => $roles ) {
				$ability = wp_get_ability( $name );
				foreach ( $roles as $role => $expected ) {
					wp_set_current_user( self::$users[ $role ] );
					$result = $ability->check_permissions( $this->prepared( $ability, $this->input( $name, $post_id ) ) );
					$this->assertSame( $expected, true === $result, "PHP {$name} as {$role} on a {$status} post." );
				}
			}
		}
	}

	public function test_rest_permission_matrix_without_mutation() {
		$comments = $this->comment_count();

		foreach ( self::$posts as $status => $post_id ) {
			foreach ( self::MATRIX as $name => $roles ) {
				foreach ( $roles as $role => $expected ) {
					wp_set_current_user( self::$users[ $role ] );
					$label = "REST {$name} as {$role} on a {$status} post";

					if ( ! $expected ) {
						$response = $this->run_rest( $name, $this->input( $name, $post_id ) );
						$this->assertSame( 0 === self::$users[ $role ] ? 401 : 403, $response->get_status(), $label );
						$this->assertSame( 'rest_ability_cannot_execute', $response->as_error()->get_error_code(), $label );
						continue;
					}

					if ( self::PREVIEW === $name ) {
						$response = $this->run_rest( $name, $this->input( $name, $post_id ) );
						$this->assertSame( 200, $response->get_status(), $label );
						$this->assertSame( self::SOURCE_URL, $response->get_data()['source_url'], $label );
						continue;
					}

					// An allowed write is not executed: confirm=false is refused, by
					// core's input checks or by the callback.
					$input            = $this->input( $name, $post_id );
					$input['confirm'] = false;
					$response         = $this->run_rest( $name, $input );
					$this->assertSame( 400, $response->get_status(), $label );
					$this->assertContains( $response->as_error()->get_error_code(), array( 'swi_confirm_required', 'ability_invalid_input', 'rest_invalid_param' ), $label );
				}
			}
		}

		$this->assertSame( $comments, $this->comment_count(), 'The REST matrix wrote no comment.' );
		$this->assertSame( 2, $this->http_calls, 'Only the two administrator previews fetched.' );
	}

	public function test_switches_off_deny_every_role_on_both_channels() {
		delete_option( Abilities::OPTION_PREVIEW );
		delete_option( Abilities::OPTION_IMPORT );

		foreach ( array_keys( self::MATRIX ) as $name ) {
			$ability = wp_get_ability( $name );
			foreach ( self::ROLES as $role ) {
				wp_set_current_user( self::$users[ $role ] );
				$input = $this->input( $name, self::$posts['publish'] );

				$result = $ability->check_permissions( $this->prepared( $ability, $input ) );
				$this->assertWPError( $result, "PHP {$name} as {$role} with the switch off." );
				$this->assertSame( 'swi_ability_disabled', $result->get_error_code() );

				$response = $this->run_rest( $name, $input );
				$this->assertSame( 0 === self::$users[ $role ] ? 401 : 403, $response->get_status(), "REST {$name} as {$role} with the switch off." );
			}
		}

		$this->assertSame( 0, $this->http_calls );
	}

	public function test_import_confirm_false_is_refused_without_fetch_or_write() {
		wp_set_current_user( self::$users['administrator'] );
		$ability          = wp_get_ability( self::IMPORT );
		$input            = $this->input( self::IMPORT, self::$posts['publish'] );
		$input['confirm'] = false;
		$comments         = $this->comment_count();
		$meta             = get_post_meta( self::$posts['publish'] );

		// Core may refuse confirm=false itself (const) or pass it to the
		// callback; either way it is refused before anything is fetched.
		$php = $ability->execute( $input );
		$this->assertWPError( $php );
		$this->assertContains( $php->get_error_code(), array( 'swi_confirm_required', 'ability_invalid_input' ) );

		$rest = $this->run_rest( self::IMPORT, $input );
		$this->assertSame( 400, $rest->get_status() );
		$this->assertContains( $rest->as_error()->get_error_code(), array( 'swi_confirm_required', 'ability_invalid_input', 'rest_invalid_param' ) );

		$this->assertSame( $comments, $this->comment_count() );
		$this->assertSame( $meta, get_post_meta( self::$posts['publish'] ) );
		$this->assertSame( 0, $this->http_calls );
	}

	public function test_import_callback_accepts_only_boolean_true_confirm() {
		wp_set_current_user( self::$users['administrator'] );
		$this->assertSame( array( Abilities::class, 'execute_import' ), $this->execute_callback( self::IMPORT ), 'The import ability must run Abilities::execute_import().' );
		$comments = $this->comment_count();

		// Called directly, so core's input handling (which may cast "true" to
		// true) can't hide a loose check in the callback.
		$refused = array(
			'missing' => null,
			'false'   => false,
			'"true"'  => 'true',
			'"1"'     => '1',
			'1'       => 1,
			'"yes"'   => 'yes',
		);
		foreach ( $refused as $label => $confirm ) {
			$input = $this->input( self::IMPORT, self::$posts['publish'] );
			unset( $input['confirm'] );
			if ( null !== $confirm ) {
				$input['confirm'] = $confirm;
			}
			$result = Abilities::execute_import( $input );
			$this->assertWPError( $result, "confirm {$label}" );
			$this->assertSame( 'swi_confirm_required', $result->get_error_code(), "confirm {$label}" );
			$this->assertSame( array( 'status' => 400 ), $result->get_error_data(), "confirm {$label}" );
		}
		$this->assertSame( 0, $this->http_calls, 'A refused confirm fetches nothing.' );
		$this->assertSame( $comments, $this->comment_count(), 'A refused confirm writes nothing.' );

		$result = Abilities::execute_import( $this->input( self::IMPORT, self::$posts['publish'] ) );
		$this->assertIsArray( $result, 'confirm true proceeds.' );
		$this->assertSame( 1, $this->http_calls, 'confirm true fetches the source.' );
	}

	public function test_no_seeded_secret_appears_in_any_ability_output() {
		$canaries = $this->seed_canaries();
		$outputs  = array();

		foreach ( array_keys( self::MATRIX ) as $name ) {
			$ability                          = wp_get_ability( $name );
			$outputs[ "{$name} label" ]       = $ability->get_label();
			$outputs[ "{$name} description" ] = $ability->get_description();
			$outputs[ "{$name} schemas" ]     = array( $ability->get_input_schema(), $ability->get_output_schema() );
			$outputs[ "{$name} meta" ]        = $ability->get_meta();
		}

		// Core reports a permission WP_Error through _doing_it_wrong(); scan those too.
		$notices = array();
		$capture = static function ( $function_name, $message ) use ( &$notices ) {
			$notices[] = $function_name . ' ' . $message;
		};
		add_action( 'doing_it_wrong_run', $capture, 10, 2 );
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );

		// Safe cases in both switch states: everything refused while off; while
		// on, refusals for every role but the administrator, the administrator's
		// previews, and an import with confirm=false. Every REST call goes through
		// serve_request(), so headers a rest_pre_serve_request callback sends and
		// the body after rest_pre_echo_response are scanned.
		foreach ( array(
			'off' => false,
			'on'  => true,
		) as $state => $enabled ) {
			update_option( Abilities::OPTION_PREVIEW, $enabled );
			update_option( Abilities::OPTION_IMPORT, $enabled );
			foreach ( self::ROLES as $role ) {
				wp_set_current_user( self::$users[ $role ] );
				$outputs[ "REST list as {$role} switch={$state}" ] = $this->serve_http( 'GET', '/wp-abilities/v1/abilities' );

				foreach ( array_keys( self::MATRIX ) as $name ) {
					$ability                        = wp_get_ability( $name );
					$where                          = "{$name} as {$role} switch={$state}";
					$outputs[ "REST get {$where}" ] = $this->serve_http( 'GET', '/wp-abilities/v1/abilities/' . $name );

					foreach ( self::$posts as $status => $post_id ) {
						$input = $this->input( $name, $post_id );
						if ( self::IMPORT === $name ) {
							$input['confirm'] = false;
						}
						$outputs[ "PHP {$where} on {$status}" ]  = $this->flatten( $ability->execute( $input ) );
						$outputs[ "REST {$where} on {$status}" ] = $this->serve_run( $name, $input );
					}
				}
			}
		}

		// A confirmed import per channel, each into its own disposable post,
		// rolled back with the test.
		wp_set_current_user( self::$users['administrator'] );
		$comments = $this->comment_count();
		foreach ( array( 'PHP', 'REST' ) as $channel ) {
			$target                = self::factory()->post->create( array( 'post_author' => self::$users['author'] ) );
			$this->extra_targets[] = $target;
			$input                 = $this->input( self::IMPORT, $target ) + array( 'confirm_curated' => true );
			if ( 'PHP' === $channel ) {
				$result = wp_get_ability( self::IMPORT )->execute( $input );
				$this->assertIsArray( $result, 'The PHP import ran.' );
				$outputs['PHP confirmed import'] = $result;
			} else {
				$served = $this->serve_run( self::IMPORT, $input );
				$this->assertSame( 200, $served['status'], 'The REST import ran.' );
				$result                           = json_decode( $served['body'], true );
				$outputs['REST confirmed import'] = $served;
			}
			$this->assertSame( Comment_Importer::IMPORTED, $result['status'], "The {$channel} import created a comment." );
			$this->assertGreaterThan( 0, $result['comment_id'] );
		}
		$this->assertSame( $comments + 2, $this->comment_count(), 'Each confirmed import wrote one comment.' );

		remove_action( 'doing_it_wrong_run', $capture, 10 );
		$outputs['_doing_it_wrong notices'] = $notices;
		$this->assertNotEmpty( $notices, 'The switched-off runs raised notices to scan.' );

		// Hits name the label and where, never the value.
		$this->assertSame( array(), $this->canary_hits( $outputs, $canaries ), 'Seeded secrets reached ability output.' );
		$this->assertGreaterThan( 0, $this->http_calls, 'The administrator previews ran.' );
	}

	/**
	 * The matcher finds a canary in each form it claims to, inside a REST
	 * body, a header and a JSON string, a fragment at any offset including
	 * the first, and nothing in clean output. The forms are encoded here, not
	 * read from forms(), and the control puts the characters every escaping
	 * form changes after each 8 hex digits, so no encoded copy holds a raw
	 * 16-character window and each form is found only by its own entry.
	 */
	public function test_canary_matcher_finds_every_form() {
		$value = '';
		for ( $i = 0; $i < 4; $i++ ) {
			$value .= bin2hex( random_bytes( 4 ) ) . self::SPECIAL_CHARACTERS;
		}
		// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The encodings under test.
		$base64  = base64_encode( $value );
		$encoded = array(
			'raw'                => $value,
			'base64'             => $base64,
			'base64 unpadded'    => rtrim( $base64, '=' ),
			'base64url'          => strtr( $base64, '+/', '-_' ),
			'base64url unpadded' => rtrim( strtr( $base64, '+/', '-_' ), '=' ),
			'rawurlencode'       => rawurlencode( $value ),
			'urlencode'          => urlencode( $value ),
			'html'               => htmlspecialchars( $value, ENT_QUOTES ),
			'html5'              => htmlspecialchars( $value, ENT_QUOTES | ENT_HTML5 ),
			'json'               => substr( (string) json_encode( $value ), 1, -1 ),
			'json hex'           => substr( (string) json_encode( $value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ), 1, -1 ),
			'json u00XX'         => implode( '', array_map( static fn( string $byte ): string => sprintf( '\\u%04x', ord( $byte ) ), str_split( $value ) ) ),
		);
		// phpcs:enable
		$outputs = array();
		foreach ( $encoded as $form => $text ) {
			$outputs[ "{$form} in a header" ] = array(
				'status'  => 200,
				'headers' => array( 'X-Form' => 'prefix ' . $text . ' suffix' ),
				'body'    => '',
			);
			$outputs[ "{$form} in a body" ]   = array(
				'status'  => 200,
				'headers' => array(),
				'body'    => (string) wp_json_encode( array( 'nested' => wp_json_encode( array( 'value' => $text ) ) ) ),
			);
		}
		$outputs['fragment']       = array( 'error' => 'seen ' . substr( $value, 7, self::FRAGMENT ) . ' here' );
		$outputs['first fragment'] = array( 'error' => 'seen ' . substr( $value, 0, self::FRAGMENT ) . ' here' );
		$outputs['clean']          = array( 'error' => 'swicanary' . str_repeat( '0', 40 ) );

		$hits = $this->canary_hits( $outputs, array( 'control' => $value ) );
		foreach ( array_keys( $outputs ) as $where ) {
			$this->assertSame( 'clean' !== $where, in_array( "canary \"control\" in {$where}", $hits, true ), "Matcher result for {$where}." );
		}

		// A forms-only canary is found whole but not by a 16-character window of it.
		$url    = 'https://example.com/' . bin2hex( random_bytes( 16 ) );
		$window = array( 'error' => 'seen ' . substr( $url, 0, self::FRAGMENT ) . ' here' );
		$this->assertSame( array(), $this->canary_hits( array( 'window' => $window ), array( 'identity-url' => $url ) ), 'A forms-only canary matched by fragment.' );
		$this->assertSame( array( 'canary "identity-url" in whole' ), $this->canary_hits( array( 'whole' => array( 'error' => $url ) ), array( 'identity-url' => $url ) ) );
	}

	/**
	 * Preempt every outbound request with a fixture page that links to the target.
	 *
	 * @param false|array $preempt Preemption value.
	 * @param array       $args    Request arguments.
	 * @param string      $url     Request URL.
	 * @return array
	 */
	public function preempt_http( $preempt, $args = array(), $url = '' ) {
		++$this->http_calls;
		$links = '';
		foreach ( array_merge( array_values( self::$posts ), $this->extra_targets ) as $post_id ) {
			$links .= '<a href="' . esc_url( get_permalink( $post_id ) ) . '">Target</a>';
		}

		return array(
			'headers'  => array( 'content-type' => 'text/html' ),
			'body'     => '<html><head><meta name="author" content="Surface Fixture"><meta property="og:description" content="A surface fixture."></head><body>' . $links . '</body></html>',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Seed a random canary into every secret-like store this plugin or core keeps
	 * for a user. Values are generated per run and never printed.
	 *
	 * @return array<string,string> Canary value by label.
	 */
	protected function seed_canaries() {
		$canary = static fn() => 'swicanary' . wp_generate_password( 24, false );
		$admin  = self::$users['administrator'];
		$url    = $canary();
		$values = array(
			'identity-handle' => strtolower( $canary() ),
			'identity-name'   => $canary(),
			'identity-url'    => 'https://example.com/' . $url,
			'identity-url id' => $url,
			'batch-token'     => strtolower( $canary() ),
			'batch-content'   => $canary(),
		);

		update_option(
			Identity_Store::OPTION,
			array(
				'x:' . $values['identity-handle'] => array(
					'name'          => $values['identity-name'],
					'url'           => $values['identity-url'],
					'avatar'        => '',
					'handle'        => $values['identity-handle'],
					'confirmed_gmt' => '2026-11-28 00:00:00',
				),
			)
		);

		foreach ( self::$users as $user_id ) {
			set_transient(
				'swi_batch_' . $user_id . '_' . $values['batch-token'],
				array(
					'post_id' => self::$posts['publish'],
					'records' => array( array( 'content' => $values['batch-content'] ) ),
				),
				HOUR_IN_SECONDS
			);
		}

		$app_password                   = WP_Application_Passwords::create_new_application_password( $admin, array( 'name' => 'surface-canary' ) );
		$values['application-password'] = $app_password[0];
		// The hash as stored in user meta (_application_passwords).
		$values['application-password-hash'] = WP_Application_Passwords::get_user_application_password( $admin, $app_password[1]['uuid'] )['password'];
		$values['session-token']             = WP_Session_Tokens::get_instance( $admin )->create( time() + HOUR_IN_SECONDS );
		// Core stores the session under hash( 'sha256', $token ), class-wp-session-tokens.php.
		$values['session-verifier'] = hash( 'sha256', $values['session-token'] );
		$this->assertArrayHasKey( $values['session-verifier'], (array) get_user_meta( $admin, 'session_tokens', true ), 'The session verifier is the stored key.' );

		foreach ( $values as $label => $value ) {
			$this->assertIsString( $value, "Canary {$label} was seeded." );
			$this->assertGreaterThan( 20, strlen( $value ), "Canary {$label} was seeded." );
		}

		return $values;
	}

	/**
	 * The snapshot fields for every ability in this plugin's namespace.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	protected function surface() {
		$surface = array();
		foreach ( wp_get_abilities() as $ability ) {
			if ( ! str_starts_with( $ability->get_name(), Abilities::CATEGORY . '/' ) ) {
				continue;
			}
			$meta                            = $ability->get_meta();
			$surface[ $ability->get_name() ] = array(
				'input_schema'  => $ability->get_input_schema(),
				'output_schema' => $ability->get_output_schema(),
				'readonly'      => $meta['annotations']['readonly'] ?? null,
				'show_in_rest'  => $meta['show_in_rest'] ?? null,
				'mcp_public'    => $meta['mcp']['public'] ?? null,
			);
		}
		ksort( $surface );

		return $surface;
	}

	/**
	 * Schema-valid input for an ability.
	 *
	 * @param string $name    Ability name.
	 * @param int    $post_id Target post.
	 * @return array<string,mixed>
	 */
	protected function input( $name, $post_id ) {
		$input = array(
			'post_id' => $post_id,
			'url'     => self::SOURCE_URL,
		);
		if ( self::IMPORT === $name ) {
			$input['confirm'] = true;
		}

		return $input;
	}

	/**
	 * Run input through core's preparation when this core has it.
	 *
	 * @param \WP_Ability         $ability Ability.
	 * @param array<string,mixed> $input   Raw input.
	 * @return mixed
	 */
	protected function prepared( $ability, $input ) {
		if ( method_exists( $ability, 'prepare_input' ) ) {
			return $ability->prepare_input( $input );
		}
		$valid = $ability->validate_input( $input );

		return is_wp_error( $valid ) ? $valid : $input;
	}

	/**
	 * Dispatch an ability run over REST with the method its annotations require.
	 *
	 * @param string              $name  Ability name.
	 * @param array<string,mixed> $input Input.
	 * @return \WP_REST_Response
	 */
	protected function run_rest( $name, $input ) {
		$readonly = ! empty( wp_get_ability( $name )->get_meta()['annotations']['readonly'] );
		$request  = new WP_REST_Request( $readonly ? 'GET' : 'POST', '/wp-abilities/v1/abilities/' . $name . '/run' );
		if ( $readonly ) {
			$request->set_query_params( array( 'input' => $input ) );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( wp_json_encode( array( 'input' => $input ) ) );
		}

		return rest_do_request( $request );
	}

	/**
	 * Turn a WP_Error into plain data so its message and data are scanned too.
	 *
	 * @param mixed $result Ability result.
	 * @return mixed
	 */
	protected function flatten( $result ) {
		if ( $result instanceof WP_Error ) {
			$errors = array();
			foreach ( $result->get_error_codes() as $code ) {
				$errors[] = array(
					'code'     => $code,
					'messages' => $result->get_error_messages( $code ),
					'data'     => $result->get_all_error_data( $code ),
				);
			}
			return $errors;
		}

		return $result;
	}

	/**
	 * Run an ability over REST through serve_http(), with the method and
	 * input run_rest() sends.
	 *
	 * @param string              $name  Ability name.
	 * @param array<string,mixed> $input Input.
	 * @return array{status: int, headers: array<string,string>, body: string}
	 */
	protected function serve_run( $name, $input ) {
		$readonly = ! empty( wp_get_ability( $name )->get_meta()['annotations']['readonly'] );

		return $this->serve_http( $readonly ? 'GET' : 'POST', '/wp-abilities/v1/abilities/' . $name . '/run', $input );
	}

	/**
	 * Serve a request through WP_REST_Server::serve_request(), the path an
	 * HTTP client gets, and return what it sends: the status, every header
	 * (including those a rest_pre_serve_request callback sends) and the echoed
	 * body (after rest_pre_echo_response).
	 *
	 * @param string $method HTTP method.
	 * @param string $route  REST route.
	 * @param mixed  $input  Run input: the query for GET, a JSON body otherwise.
	 * @return array{status: int, headers: array<string,string>, body: string}
	 */
	protected function serve_http( $method, $route, $input = null ) {
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.WP.GlobalVariablesOverride, PHPCompatibility.Variables.RemovedPredefinedGlobalVariables
		global $HTTP_RAW_POST_DATA; // serve_request() reads the body from here.
		$saved_raw            = $HTTP_RAW_POST_DATA;
		$server               = rest_get_server();
		$server->sent_headers = array();
		$server->sent_status  = 0;
		$saved                = array( $_GET, $_SERVER );

		$_GET                      = array();
		$_SERVER['REQUEST_METHOD'] = $method;
		unset( $_SERVER['CONTENT_TYPE'] );
		$HTTP_RAW_POST_DATA = '';
		if ( null !== $input && 'GET' === $method ) {
			$_GET['input'] = wp_slash( $input );
		} elseif ( null !== $input ) {
			$_SERVER['CONTENT_TYPE'] = 'application/json';
			$HTTP_RAW_POST_DATA      = (string) wp_json_encode( array( 'input' => $input ) );
		}

		$level = ob_get_level();
		ob_start();
		try {
			$server->serve_request( $route );
		} finally {
			// A callback may leave its own buffer open: flush it into ours so its bytes are read.
			while ( ob_get_level() > $level + 1 ) {
				ob_end_flush();
			}
			$body                   = ob_get_level() > $level ? (string) ob_get_clean() : '';
			list( $_GET, $_SERVER ) = $saved;
			$HTTP_RAW_POST_DATA     = $saved_raw;
		}
		// phpcs:enable
		return array(
			'status'  => $server->sent_status,
			'headers' => $server->sent_headers,
			'body'    => $body,
		);
	}

	/**
	 * Where any canary shows up in the outputs. Each canary is compared in a
	 * bounded set of forms (forms()) and, unless FORMS_ONLY lists it, by every
	 * 16-character fragment of its raw value. Each output is read as its JSON
	 * encoding plus every key and string in it, with strings that hold JSON
	 * decoded the same way, so a REST body or a header carrying JSON is read
	 * raw too. A lookup keyed by each form's first 16 characters keeps the
	 * scan to one pass per output.
	 *
	 * @param array<string,mixed>  $outputs  Where => output.
	 * @param array<string,string> $canaries Label => value.
	 * @return string[] One line per canary and output, naming the label, never the value.
	 */
	protected function canary_hits( array $outputs, array $canaries ) {
		$index = array();
		foreach ( array_unique( $canaries ) as $label => $value ) {
			$this->assertGreaterThanOrEqual( self::FRAGMENT, strlen( $value ), "Canary \"{$label}\" is too short to match by fragment." );
			foreach ( $this->forms( $value ) as $form ) {
				$index[ substr( $form, 0, self::FRAGMENT ) ][] = array( $label, $form );
			}
			if ( in_array( $label, self::FORMS_ONLY, true ) ) {
				continue;
			}
			$length = strlen( $value );
			for ( $i = 0; $i + self::FRAGMENT <= $length; $i++ ) {
				$fragment             = substr( $value, $i, self::FRAGMENT );
				$index[ $fragment ][] = array( $label, $fragment );
			}
		}

		$hits = array();
		foreach ( $outputs as $where => $output ) {
			$text = $this->scan_text( $output );
			$last = strlen( $text ) - self::FRAGMENT;
			for ( $i = 0; $i <= $last; $i++ ) {
				foreach ( $index[ substr( $text, $i, self::FRAGMENT ) ] ?? array() as list( $label, $form ) ) {
					if ( 0 === substr_compare( $text, $form, $i, strlen( $form ) ) ) {
						$hits[ "{$label}\n{$where}" ] = "canary \"{$label}\" in {$where}";
					}
				}
			}
		}
		return array_values( $hits );
	}

	/**
	 * The forms of a canary the scan compares: raw; JSON-escaped by
	 * json_encode() with and without escaped slashes and unicode, with the
	 * JSON_HEX_* flags, and with every byte as \u00XX; base64, standard and
	 * URL-safe, with and without padding; URL-encoded (RFC 3986 and form);
	 * HTML-escaped (HTML 4 and HTML5 quote entities).
	 *
	 * @param string $value Canary.
	 * @return string[]
	 */
	protected function forms( $value ) {
		$base64 = base64_encode( $value ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- A form the scan matches.
		$forms  = array(
			$value,
			$base64,
			rtrim( $base64, '=' ),
			strtr( $base64, '+/', '-_' ),
			rtrim( strtr( $base64, '+/', '-_' ), '=' ),
			rawurlencode( $value ),
			urlencode( $value ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.urlencode_urlencode -- Form encoding is a form the scan matches.
			htmlspecialchars( $value, ENT_QUOTES ),
			htmlspecialchars( $value, ENT_QUOTES | ENT_HTML5 ),
		);
		foreach ( array( 0, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) as $flags ) {
			$forms[] = substr( (string) json_encode( $value, $flags ), 1, -1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Each flag set is a form.
		}
		foreach ( array( '\\u%04x', '\\u%04X' ) as $format ) {
			$forms[] = implode( '', array_map( static fn( string $byte ): string => sprintf( $format, ord( $byte ) ), str_split( $value ) ) );
		}
		return array_values( array_unique( $forms ) );
	}

	/**
	 * One output as text to scan.
	 *
	 * @param mixed $output Output.
	 * @return string
	 */
	protected function scan_text( $output ) {
		$json = wp_json_encode( $output );
		if ( false === $json ) {
			$this->fail( 'An output could not be encoded for the canary scan.' );
		}
		$strings = array();
		$this->collect_strings( json_decode( $json, true ), $strings );
		return $json . "\n" . implode( "\n", $strings );
	}

	/**
	 * Every key and string in a decoded value, decoding strings that hold JSON.
	 *
	 * @param mixed    $value   Decoded value.
	 * @param string[] $strings Collected strings.
	 */
	protected function collect_strings( $value, array &$strings ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				$strings[] = (string) $key;
				$this->collect_strings( $item, $strings );
			}
			return;
		}
		if ( ! is_string( $value ) ) {
			return;
		}
		$strings[] = $value;
		if ( in_array( substr( ltrim( $value ), 0, 1 ), array( '{', '[', '"' ), true ) ) {
			$decoded = json_decode( $value, true );
			if ( null !== $decoded && $decoded !== $value ) {
				$this->collect_strings( $decoded, $strings );
			}
		}
	}

	/**
	 * The execute callback an ability was registered with.
	 *
	 * @param string $name Ability name.
	 * @return mixed
	 */
	protected function execute_callback( $name ) {
		$property = new \ReflectionProperty( \WP_Ability::class, 'execute_callback' );
		$property->setAccessible( true );

		return $property->getValue( wp_get_ability( $name ) );
	}

	/**
	 * Stable JSON encoding used for byte comparisons.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	protected function encode( $value ) {
		return (string) wp_json_encode( $value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * Count all comments.
	 *
	 * @return int
	 */
	protected function comment_count() {
		return (int) get_comments(
			array(
				'count'  => true,
				'status' => 'all',
			)
		);
	}
}
