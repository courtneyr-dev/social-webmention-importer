<?php
/**
 * Pins the ability surface: exact schemas, the role matrix on the PHP and
 * REST channels, the confirm guard, and that no stored secret leaks.
 *
 * Regenerate the snapshot after an intended schema change with
 * SWI_UPDATE_SURFACE_SNAPSHOT=1 composer test, then review the diff.
 *
 * @package CourtneyRDev\SocialWebmentionImporter
 */

namespace CourtneyRDev\SocialWebmentionImporter\Tests\Integration;

use CourtneyRDev\SocialWebmentionImporter\Abilities\Abilities;
use CourtneyRDev\SocialWebmentionImporter\Import\Identity_Store;
use WP_Application_Passwords;
use WP_REST_Request;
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

		Abilities::init();
		wp_get_abilities();
	}

	public function set_up() {
		parent::set_up();
		if ( ! function_exists( 'wp_register_ability' ) ) {
			$this->markTestSkipped( 'The Abilities API needs WordPress 6.9 or later.' );
		}

		update_option( Abilities::OPTION_PREVIEW, true );
		update_option( Abilities::OPTION_IMPORT, true );
		$this->http_calls = 0;
		add_filter( 'pre_http_request', array( $this, 'preempt_http' ) );

		global $wp_rest_server;
		$wp_rest_server = null;
		rest_get_server();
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

					// An allowed write is not executed: confirm=false passes core's input
					// checks and the permission check, then the callback refuses it.
					$input            = $this->input( $name, $post_id );
					$input['confirm'] = false;
					$response         = $this->run_rest( $name, $input );
					$this->assertSame( 400, $response->get_status(), $label );
					$this->assertSame( 'swi_confirm_required', $response->as_error()->get_error_code(), $label );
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

	public function test_import_confirm_guard_holds_on_php_and_rest() {
		wp_set_current_user( self::$users['administrator'] );
		$ability          = wp_get_ability( self::IMPORT );
		$input            = $this->input( self::IMPORT, self::$posts['publish'] );
		$input['confirm'] = false;
		$comments         = $this->comment_count();

		// Core input checks do not enforce const, so confirm=false reaches the callback.
		$this->assertNotWPError( $this->prepared( $ability, $input ), 'Core accepts confirm=false; only the callback guards it.' );

		$php = $ability->execute( $input );
		$this->assertWPError( $php );
		$this->assertSame( 'swi_confirm_required', $php->get_error_code() );

		$rest = $this->run_rest( self::IMPORT, $input );
		$this->assertSame( 400, $rest->get_status() );
		$this->assertSame( 'swi_confirm_required', $rest->as_error()->get_error_code() );

		$this->assertSame( $comments, $this->comment_count() );
		$this->assertSame( 0, $this->http_calls );
	}

	public function test_no_seeded_secret_appears_in_any_ability_output() {
		$canaries = $this->seed_canaries();
		$outputs  = array();

		foreach ( array_keys( self::MATRIX ) as $name ) {
			$ability                          = wp_get_ability( $name );
			$outputs[ "{$name} label" ]       = $ability->get_label();
			$outputs[ "{$name} description" ] = $ability->get_description();
			$outputs[ "{$name} schemas" ]     = $this->encode( array( $ability->get_input_schema(), $ability->get_output_schema() ) );
			$outputs[ "{$name} meta" ]        = $this->encode( $ability->get_meta() );
		}

		foreach ( self::ROLES as $role ) {
			wp_set_current_user( self::$users[ $role ] );
			$outputs[ "REST list as {$role}" ] = $this->encode( rest_do_request( new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities' ) )->get_data() );

			foreach ( array_keys( self::MATRIX ) as $name ) {
				$ability                                  = wp_get_ability( $name );
				$outputs[ "REST get {$name} as {$role}" ] = $this->encode( rest_do_request( new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/' . $name ) )->get_data() );

				if ( empty( $ability->get_meta()['annotations']['readonly'] ) ) {
					continue;
				}

				foreach ( self::$posts as $status => $post_id ) {
					$input = $this->input( $name, $post_id );
					$outputs[ "PHP {$name} as {$role} on {$status}" ]  = $this->encode( $this->flatten( $ability->execute( $input ) ) );
					$outputs[ "REST {$name} as {$role} on {$status}" ] = $this->encode( $this->run_rest( $name, $input )->get_data() );
				}
			}
		}

		foreach ( $canaries as $label => $value ) {
			foreach ( $outputs as $where => $output ) {
				// assertFalse keeps the canary value out of the failure message.
				$this->assertFalse( str_contains( (string) $output, $value ), "Canary {$label} leaked in {$where}." );
			}
		}
		$this->assertGreaterThan( 0, $this->http_calls, 'The administrator previews ran.' );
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
		foreach ( self::$posts as $post_id ) {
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
		$values = array(
			'identity-handle' => strtolower( $canary() ),
			'identity-name'   => $canary(),
			'identity-url'    => 'https://example.com/' . $canary(),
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
		$values['session-token']        = WP_Session_Tokens::get_instance( $admin )->create( time() + HOUR_IN_SECONDS );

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
		if ( is_wp_error( $result ) ) {
			return array(
				'code'    => $result->get_error_code(),
				'message' => $result->get_error_message(),
				'data'    => $result->get_error_data(),
			);
		}

		return $result;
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
