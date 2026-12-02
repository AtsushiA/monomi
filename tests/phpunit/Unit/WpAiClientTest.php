<?php
/**
 * Tests for Wp_Ai_Client (wp_ai_client_prompt() replaced by a recording fake builder).
 *
 * @package MT8\Monomi
 */

// phpcs:ignoreFile

use PHPUnit\Framework\TestCase;
use MT8\Monomi\Wp_Ai_Client;

/**
 * Records every builder method called on it.
 */
class Recording_Prompt_Builder {
	public function __call( $name, $args ) {
		$GLOBALS['monomi_test_ai_calls'][] = $name;
		if ( 'generate_text' === $name ) {
			if ( $GLOBALS['monomi_test_ai_response'] instanceof Throwable ) {
				throw $GLOBALS['monomi_test_ai_response'];
			}
			return $GLOBALS['monomi_test_ai_response'];
		}
		if ( 'is_supported_for_text_generation' === $name ) {
			return true;
		}
		return $this;
	}
}

if ( ! function_exists( 'wp_supports_ai' ) ) {
	function wp_supports_ai() {
		return true;
	}
}

if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
	function wp_ai_client_prompt( $prompt = null ) {
		return new Recording_Prompt_Builder();
	}
}

class WpAiClientTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['monomi_test_ai_calls']    = array();
		$GLOBALS['monomi_test_ai_response'] = '{"ok":true}';
	}

	public function test_generate_json_returns_text() {
		$client = new Wp_Ai_Client();
		$this->assertSame( '{"ok":true}', $client->generate_json( 'p', 's', array( 'type' => 'object' ) ) );
		$this->assertContains( 'using_system_instruction', $GLOBALS['monomi_test_ai_calls'] );
		$this->assertContains( 'as_json_response', $GLOBALS['monomi_test_ai_calls'] );
	}

	/**
	 * Sampling and length options are rejected by some models, so none may be sent.
	 */
	public function test_generate_json_sends_no_model_specific_options() {
		$client = new Wp_Ai_Client();
		$client->generate_json( 'p', 's', array( 'type' => 'object' ) );

		$allowed = array( 'using_system_instruction', 'as_json_response', 'generate_text', 'is_supported_for_text_generation' );
		$this->assertSame( array(), array_values( array_diff( $GLOBALS['monomi_test_ai_calls'], $allowed ) ) );
	}

	public function test_provider_error_is_passed_through() {
		$GLOBALS['monomi_test_ai_response'] = new WP_Error( 'x', 'Bad Request (400)' );
		$result                             = ( new Wp_Ai_Client() )->generate_json( 'p', 's', array() );
		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'Bad Request (400)', $result->get_error_message() );
	}

	public function test_exception_text_is_not_kept() {
		$GLOBALS['monomi_test_ai_response'] = new RuntimeException( 'POST https://example.test/v1?key=secret123 failed', 403 );
		$result                             = ( new Wp_Ai_Client() )->generate_json( 'p', 's', array() );
		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'monomi_ai_exception', $result->get_error_code() );
		$this->assertStringNotContainsString( 'secret123', $result->get_error_message() );
		$this->assertSame( array( 'status' => 403 ), $result->get_error_data() );

		$GLOBALS['monomi_test_ai_response'] = new RuntimeException( 'boom', 7 );
		$this->assertNull( ( new Wp_Ai_Client() )->generate_json( 'p', 's', array() )->get_error_data() );
	}
}
