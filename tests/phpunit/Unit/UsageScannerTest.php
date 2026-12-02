<?php
/**
 * Tests for Usage_Scanner (token analysis of the code that may use a plugin).
 *
 * @package MT8\Monomi
 */

use PHPUnit\Framework\TestCase;
use MT8\Monomi\Evidence\Usage_Scanner as U;

class UsageScannerTest extends TestCase {

	private $items;
	private $targets;

	protected function setUp(): void {
		$item        = static function ( $kind, $symbol, $key, $name, $extra = array() ) {
			return array_merge(
				array(
					'kind'   => $kind,
					'symbol' => $symbol,
					'key'    => $symbol . ':' . $key,
					'name'   => $name,
					'file'   => 'x.php',
					'line'   => 1,
				),
				$extra
			);
		};
		$this->items = array(
			$item( 'function_removed', 'function', 'acme_old', 'acme_old' ),
			$item( 'function_removed', 'function', 'acme\\lib\\helper', 'Acme\\Lib\\helper' ),
			$item( 'class_removed', 'class', 'acme\\shop\\cart', 'Acme\\Shop\\Cart' ),
			$item( 'method_removed', 'method', 'acme\\shop\\api::fetch_items_now', 'Acme\\Shop\\Api::fetch_items_now' ),
			$item( 'hook_removed', 'hook', 'acme_before_cart', 'acme_before_cart' ),
			$item( 'signature_tightened', 'function', 'acme_total', 'acme_total', array( 'required_old' => 1, 'required_new' => 2 ) ),
			$item( 'block_removed', 'block', 'acme/cart', 'acme/cart' ),
			$item( 'shortcode_removed', 'shortcode', 'acme_cart', 'acme_cart' ),
			$item( 'constant_removed', 'constant', 'ACME_VER', 'ACME_VER' ),
			$item( 'handle_removed', 'handle', 'acme-js', 'acme-js' ),
			$item( 'deprecated_added', 'function', 'acme_soon', 'acme_soon' ),
			$item( 'block_attribute_removed', 'block_attr', 'acme/grid.columns', 'acme/grid columns' ),
			$item( 'rest_route_removed', 'rest_route', 'acme/v1/items', 'acme/v1/items' ),
			$item( 'method_removed', 'method', 'acme\\shop\\api::save', 'Acme\\Shop\\Api::save' ),
		);
		$this->targets = U::targets( $this->items );
	}

	private function scan( $code, $ext = 'php' ) {
		$out = array();
		foreach ( U::scan_code( $code, $ext, $this->items, $this->targets ) as $hit ) {
			$out[] = array( $this->items[ $hit['index'] ]['name'], $hit['usage'], $hit['line'], $hit['guarded'] );
		}
		return $out;
	}

	public function test_files_without_any_name_are_not_tokenized() {
		$this->assertSame( array(), $this->scan( "<?php\necho 'nothing here';" ) );
	}

	public function test_calls_classes_and_imports() {
		$hits = $this->scan(
			"<?php\nnamespace Theme;\nuse Acme\\Shop\\Cart;\nuse Acme\\Shop\\Api as A;\nuse Acme\\Lib\\{Other, Thing};\n" .
			"acme_old();\n" .
			"\$c = new Cart();\n" .
			"class X extends \\Acme\\Shop\\Cart implements \\Countable {}\n" .
			"A::fetch_items_now( 1 );\n" .
			"if ( \$c instanceof Cart ) {}\n" .
			"\$o->acme_old();\n" .
			"function acme_old() {}\n" .
			"\\Acme\\Lib\\helper();\n" .
			"echo Cart::class;"
		);
		$this->assertSame(
			array(
				array( 'acme_old', 'call', 6, false ),
				array( 'Acme\\Shop\\Cart', 'new', 7, false ),
				array( 'Acme\\Shop\\Cart', 'extends', 8, false ),
				array( 'Acme\\Shop\\Api::fetch_items_now', 'static', 9, false ),
				array( 'Acme\\Shop\\Cart', 'instanceof', 10, false ),
				array( 'Acme\\Lib\\helper', 'call', 13, false ),
			),
			$hits
		);
	}

	public function test_namespaced_call_falls_back_to_global_function() {
		$hits = $this->scan( "<?php\nnamespace Theme;\nacme_old();\nhelper();" );
		$this->assertSame( array( array( 'acme_old', 'call', 3, false ) ), $hits, 'helper() in Theme is Theme\\helper or \\helper, not Acme\\Lib\\helper.' );
	}

	public function test_guards() {
		$hits = $this->scan(
			"<?php\nif ( function_exists( 'acme_old' ) ) { acme_old(); }\n" .
			"if ( class_exists( \\Acme\\Shop\\Cart::class ) ) { new \\Acme\\Shop\\Cart(); }\n" .
			"if ( defined( 'ACME_VER' ) ) { echo ACME_VER; }\n" .
			"if ( method_exists( \$x, 'fetch_items_now' ) ) { \\Acme\\Shop\\Api::fetch_items_now(); }"
		);
		foreach ( $hits as $hit ) {
			$this->assertTrue( $hit[3], $hit[0] . ' is guarded.' );
		}
		$this->assertCount( 4, $hits );
	}

	public function test_hooks_callbacks_signatures_constants_handles() {
		$hits = $this->scan(
			"<?php\nadd_action( 'acme_before_cart', 'f' );\n" .
			"add_filter( 'the_content', 'acme_old' );\n" .
			"acme_total( 1 );\nacme_total( 1, 2 );\nacme_total( ...\$args );\n" .
			"echo ACME_VER;\nconst ACME_VER = 2;\n" .
			"wp_enqueue_script( 'theme', 'x.js', array( 'acme-js' ) );\n" .
			"acme_soon();"
		);
		$this->assertSame(
			array(
				array( 'acme_before_cart', 'hook', 2, false ),
				array( 'acme_old', 'callback', 3, false ),
				array( 'acme_total', 'call', 4, false ),
				array( 'ACME_VER', 'constant', 7, false ),
				array( 'acme-js', 'handle', 9, false ),
				array( 'acme_soon', 'call', 10, false ),
			),
			$hits
		);
	}

	public function test_markup_in_templates_and_php() {
		$html = "<!-- wp:group -->\n<!-- wp:acme/cart /-->\n<!-- wp:acme/cart-total /-->\n[acme_cart id=1]\n<!-- wp:acme/grid {\"columns\":3} /-->";
		$this->assertSame(
			array(
				array( 'acme/cart', 'block', 2, false ),
				array( 'acme/grid columns', 'block', 5, false ),
				array( 'acme_cart', 'shortcode', 4, false ),
			),
			$this->scan( $html, 'html' )
		);
		$php = "<?php\necho do_shortcode( '[acme_cart]' );\n?>\n<div><!-- wp:acme/cart /--></div>\n<?php \$u = rest_url( 'acme/v1/items' );";
		$this->assertSame(
			array(
				array( 'acme_cart', 'shortcode', 2, false ),
				array( 'acme/cart', 'block', 4, false ),
				array( 'acme/v1/items', 'route', 5, false ),
			),
			$this->scan( $php )
		);
		$this->assertSame( array(), $this->scan( "<!-- wp:acme/cart-total /-->\n[acme_carts]", 'html' ), 'Longer names do not match.' );
	}

	public function test_method_calls_on_objects_are_possible_only_for_distinctive_names() {
		$hits = $this->scan( "<?php\n\$api->fetch_items_now();\n\$api->save();" );
		$this->assertSame( array( array( 'Acme\\Shop\\Api::fetch_items_now', 'method_maybe', 2, false ) ), $hits );
	}

	public function test_summary_counts_distinct_names_per_signal() {
		$usages = array(
			array( 'index' => 0, 'usage' => 'call', 'guarded' => false ),
			array( 'index' => 0, 'usage' => 'call', 'guarded' => true ),
			array( 'index' => 1, 'usage' => 'call', 'guarded' => true ),
			array( 'index' => 4, 'usage' => 'hook', 'guarded' => false ),
			array( 'index' => 5, 'usage' => 'call', 'guarded' => false ),
			array( 'index' => 3, 'usage' => 'method_maybe', 'guarded' => false ),
			array( 'index' => 12, 'usage' => 'route', 'guarded' => false ),
			array( 'index' => 10, 'usage' => 'call', 'guarded' => false ),
		);
		$posts  = array( array( 'index' => 7, 'kind' => 'shortcode_removed', 'name' => 'acme_cart', 'count' => 3 ) );
		$this->assertSame(
			array(
				'removed_used'         => 1,
				'removed_used_guarded' => 1,
				'signature_used'       => 1,
				'hook_removed_used'    => 1,
				'block_removed_used'   => 1,
				'handle_removed_used'  => 0,
				'deprecated_used'      => 1,
				'possible'             => 2,
			),
			U::summarize( $this->items, $usages, $posts )
		);
	}

	public function test_a_component_firing_the_hook_itself_is_recorded_without_a_signal() {
		$hits = $this->scan( "<?php\ndo_action( 'acme_before_cart' );\napply_filters( 'the_content', '' );\nadd_action( 'acme_before_cart', 'f' );" );
		$this->assertSame(
			array(
				array( 'acme_before_cart', 'fires', 2, false ),
				array( 'acme_before_cart', 'hook', 4, false ),
			),
			$hits
		);
		$this->assertNull( U::signal_for( 'hook_removed', array( 'usage' => U::USE_FIRES ) ) );
		$this->assertSame( 'hook_removed_used', U::signal_for( 'hook_removed', array( 'usage' => U::USE_HOOK ) ) );
	}
}
