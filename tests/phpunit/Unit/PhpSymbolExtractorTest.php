<?php
/**
 * Tests for Php_Symbol_Extractor.
 *
 * @package MT8\Monomi
 */

use PHPUnit\Framework\TestCase;
use MT8\Monomi\Evidence\Php_Symbol_Extractor as X;

class PhpSymbolExtractorTest extends TestCase {

	private function extract( $code ) {
		return X::extract( "<?php\n" . $code );
	}

	public function test_functions_with_namespace_and_required_parameters() {
		$s = $this->extract( "namespace Acme\\Shop;\nfunction total( \$a, \$b = 1, ...\$c ) {}\nfunction pick( \$a = null, \$b ) {}\n\$f = function ( \$x ) {};\nfunction &ref() {}" );
		$this->assertSame( 'Acme\\Shop\\total', $s['function:acme\\shop\\total']['n'] );
		$this->assertSame( 1, $s['function:acme\\shop\\total']['r'] );
		$this->assertSame( 3, $s['function:acme\\shop\\total']['l'] );
		$this->assertSame( 2, $s['function:acme\\shop\\pick']['r'], 'Counted up to the last required parameter, as Reflection does.' );
		$this->assertArrayHasKey( 'function:acme\\shop\\ref', $s );
		$this->assertCount( 3, $s, 'Closures are not symbols.' );
	}

	public function test_classes_methods_visibility_and_internal() {
		$s = $this->extract(
			"class Cart extends Base implements Countable {\n" .
			"\tpublic function total( \$a, \$b ) {}\n" .
			"\tprivate function secret() {}\n" .
			"\tprotected static function make( array \$x ) {}\n" .
			"\t/** @internal */\n\tpublic function hidden() {}\n" .
			"\tpublic function list() {}\n" .
			"}\n" .
			"interface Thing { public function run(); }\n" .
			"/** @internal */\nclass Hidden { public function x() {} }\n" .
			"\$a = new class { public function anon() {} };\n" .
			"echo Cart::class;\n" .
			"function after() {}"
		);
		$this->assertArrayHasKey( 'class:cart', $s );
		$this->assertSame( 2, $s['method:cart::total']['r'] );
		$this->assertArrayNotHasKey( 'method:cart::secret', $s );
		$this->assertSame( 1, $s['method:cart::make']['s'] );
		$this->assertArrayNotHasKey( 'method:cart::hidden', $s );
		$this->assertArrayHasKey( 'method:cart::list', $s, 'Reserved words are valid method names.' );
		$this->assertArrayHasKey( 'method:thing::run', $s );
		$this->assertArrayNotHasKey( 'class:hidden', $s );
		$this->assertArrayNotHasKey( 'method:hidden::x', $s );
		foreach ( array_keys( $s ) as $key ) {
			$this->assertStringNotContainsString( 'anon', $key );
		}
		$this->assertArrayHasKey( 'function:after', $s, 'Class bodies end where they should.' );
	}

	public function test_deprecated_functions_and_methods() {
		$s = $this->extract( "function old() { _deprecated_function( __FUNCTION__, '2.0' ); }\nclass A { public function m() { wc_deprecated_function( 'A::m', '3.0' ); } public function n() {} }" );
		$this->assertSame( 1, $s['function:old']['d'] );
		$this->assertSame( 1, $s['method:a::m']['d'] );
		$this->assertSame( 0, $s['method:a::n']['d'] );
	}

	public function test_hooks_literal_dynamic_and_deprecated() {
		$s = $this->extract( "do_action( 'a_hook', 1 );\napply_filters( \"b_hook\", 1 );\ndo_action( 'pre_' . \$x );\napply_filters( \"dyn_{\$x}_end\", 1 );\ndo_action_deprecated( 'old_hook', array(), '2.0' );\ndo_action( \$var );\ndo_action_deprecated( 'both', array(), '1' );\ndo_action( 'both' );" );
		$this->assertSame( 0, $s['hook:a_hook']['d'] );
		$this->assertArrayHasKey( 'hook:b_hook', $s );
		$this->assertArrayHasKey( 'hook_prefix:pre_', $s );
		$this->assertArrayHasKey( 'hook_prefix:dyn_', $s );
		$this->assertSame( 1, $s['hook:old_hook']['d'] );
		$this->assertSame( 0, $s['hook:both']['d'], 'Fired normally somewhere: not deprecated.' );
	}

	public function test_shortcodes_handles_routes_blocks_constants() {
		$s = $this->extract( "add_shortcode( 'box', 'f' );\nwp_register_script( 'reg', 'a.js' );\nwp_enqueue_style( 'only-enqueue' );\nwp_enqueue_style( 'with-src', 'b.css' );\nregister_rest_route( 'acme/v1', '/items/(?P<id>\\d+)', array() );\nregister_block_type( 'acme/box' );\nregister_block_type( __DIR__ . '/build' );\ndefine( 'ACME_X', 1 );\n\$o->add_shortcode( 'not_this', 'f' );" );
		$this->assertArrayHasKey( 'shortcode:box', $s );
		$this->assertArrayHasKey( 'handle:reg', $s );
		$this->assertArrayNotHasKey( 'handle:only-enqueue', $s );
		$this->assertArrayHasKey( 'handle:with-src', $s );
		$this->assertArrayHasKey( 'rest_route:acme/v1/items/(?P<id>\\d+)', $s );
		$this->assertArrayHasKey( 'block:acme/box', $s );
		$this->assertArrayHasKey( 'constant:ACME_X', $s );
		$this->assertArrayNotHasKey( 'shortcode:not_this', $s, 'Method calls are not the WordPress function.' );
		$this->assertCount( 6, $s );
	}

	public function test_block_json_and_manifest() {
		$s = X::extract_block_json( '{"name":"acme/box","attributes":{"size":{},"color":{}}}' );
		$this->assertArrayHasKey( 'block:acme/box', $s );
		$this->assertArrayHasKey( 'block_attr:acme/box.size', $s );
		$this->assertArrayHasKey( 'block_attr:acme/box.color', $s );
		$this->assertSame( array(), X::extract_block_json( '{broken' ) );

		$manifest = "<?php\nreturn array(\n\t'box' => array(\n\t\t'\$schema' => 'https://schemas.wp.org/trunk/block.json',\n\t\t'apiVersion' => 3,\n\t\t'name' => 'acme/box',\n\t),\n);";
		$s        = X::extract( $manifest );
		$this->assertSame( 6, $s['block:acme/box']['l'] );
	}

	public function test_names_from_third_party_code_are_cleaned() {
		$s = $this->extract( "do_action( \"bad\\x01name\" );\nadd_shortcode( '" . str_repeat( 'a', 300 ) . "', 'f' );" );
		$this->assertArrayHasKey( 'hook:badname', $s );
		$this->assertArrayHasKey( 'shortcode:' . str_repeat( 'a', 200 ), $s );
	}

	public function test_broken_code_does_not_throw() {
		$s = $this->extract( "function ok() {}\nclass { function ( \n do_action( " );
		$this->assertArrayHasKey( 'function:ok', $s );
	}
}
