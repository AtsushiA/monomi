<?php
/**
 * Integration: update notice → analyze (fake AI) → stored result → REST / abilities.
 *
 * @package MT8\Monomi
 */

use MT8\Monomi\Ai_Client;
use MT8\Monomi\Plugin;

class Monomi_Fake_Client implements Ai_Client {
	public $response    = '';
	public $calls       = 0;
	public $last_prompt = '';
	public function is_available() {
		return true;
	}
	public function generate_json( $prompt, $system_instruction, array $schema ) {
		++$this->calls;
		$this->last_prompt = $prompt;
		return $this->response;
	}
}

class AnalyzeFlowTest extends WP_UnitTestCase {

	private $client;
	private $file = 'hello.php';

	public function set_up() {
		parent::set_up();
		$this->client           = new Monomi_Fake_Client();
		$this->client->response = wp_json_encode(
			array(
				'breaking_changes'         => array(),
				'affected_areas'           => array( 'admin' ),
				'conflicts_with_installed' => array(),
				'db_migration'             => false,
				'risk_adjustment'          => 10,
				'confidence'               => 'medium',
				'recommendation'           => 'Back up first.',
				'summary'                  => 'Minor changes.',
			)
		);
		$client = $this->client;
		add_filter(
			'monomi_ai_client',
			static function () use ( $client ) {
				return $client;
			}
		);
		Plugin::reset();

		// Avoid network: plugins_api returns an error (treated as "no info").
		add_filter(
			'plugins_api',
			static function () {
				return new WP_Error( 'offline', 'offline' );
			}
		);

		$plugins = get_plugins();
		$this->assertArrayHasKey( $this->file, $plugins, 'Hello Dolly must be installed in the test site.' );
		set_site_transient(
			'update_plugins',
			(object) array(
				'last_checked' => time(),
				'response'     => array(
					$this->file => (object) array(
						'slug'         => 'hello-dolly',
						'plugin'       => $this->file,
						'new_version'  => '99.0',
						'requires_php' => '5.6',
					),
				),
			)
		);
	}

	public function tear_down() {
		delete_site_transient( 'update_plugins' );
		delete_option( 'monomi_scores' );
		Plugin::reset();
		parent::tear_down();
	}

	public function test_analyze_stores_and_caches() {
		$analyzer = Plugin::analyzer();
		$result   = $analyzer->analyze( 'hello-dolly' );
		$this->assertIsArray( $result );
		$this->assertSame( 'ok', $result['ai_status'] );
		$this->assertSame( 10, $result['ai_suggested'] );
		// 0.5.0: +10 of +30 moves a third of 30% of the distance to 100.
		$this->assertSame( (int) round( ( 100 - $result['rule_score'] ) * 0.1 ), $result['ai_adjustment'] );
		$this->assertSame( $result['rule_score'] + $result['ai_adjustment'], $result['score'] );
		$this->assertSame( 'low', $result['confidence'] ); // No changelog (offline).
		$this->assertSame( 1, $this->client->calls );

		$again = $analyzer->analyze( 'hello-dolly' );
		$this->assertTrue( $again['cached'] );
		$this->assertSame( 1, $this->client->calls );

		global $wpdb;
		$autoload = $wpdb->get_var( "SELECT autoload FROM {$wpdb->options} WHERE option_name = 'monomi_scores'" );
		$this->assertContains( $autoload, array( 'off', 'no', 'auto-off' ) );
	}

	public function test_rest_requires_update_plugins() {
		do_action( 'rest_api_init' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, rest_do_request( new WP_REST_Request( 'GET', '/monomi/v1/scores' ) )->get_status() );

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/monomi/v1/scores' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'hello-dolly', $response->get_data()['items'][0]['slug'] );

		$request = new WP_REST_Request( 'POST', '/monomi/v1/analyze' );
		$request->set_param( 'slug', 'hello-dolly' );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
	}

	public function test_ai_error_falls_back() {
		$this->client->response = new WP_Error( 'timeout', 'Timed out' );
		$result                 = Plugin::analyzer()->analyze( 'hello-dolly', array( 'force' => true ) );
		$this->assertSame( 'error', $result['ai_status'] );
		$this->assertSame( $result['rule_score'], $result['score'] );
	}

	public function test_abilities_registered() {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'Abilities API not available.' );
		}
		$this->assertNotNull( wp_get_ability( 'monomi/get-scores' ) );
		$this->assertNotNull( wp_get_ability( 'monomi/analyze' ) );
	}
}
