<?php
/**
 * Tests for Core_Hooks and dropping hooks someone else still fires.
 *
 * @package MT8\Monomi
 */

use PHPUnit\Framework\TestCase;
use MT8\Monomi\Analyzer;
use MT8\Monomi\Evidence\Code_Differ;
use MT8\Monomi\Evidence\Core_Hooks;

class CoreHooksTest extends TestCase {

	private $root;

	protected function setUp(): void {
		$GLOBALS['monomi_test_transients'] = array();
		$this->root = sys_get_temp_dir() . '/monomi-core-' . uniqid();
		mkdir( $this->root . '/wp-includes/rest-api', 0777, true );
		mkdir( $this->root . '/wp-admin', 0777, true );
		file_put_contents( $this->root . '/wp-includes/rest-api/class-wp-rest-server.php', "<?php\n\$result = apply_filters( 'rest_authentication_errors', null );\n// elementor/old_hook is only mentioned here.\n" );
		file_put_contents( $this->root . '/wp-admin/admin.php', "<?php\ndo_action( \"admin_init\" );\n" );
		file_put_contents( $this->root . '/wp-settings.php', "<?php\ndo_action_ref_array( 'pre_get_posts', array( &\$this ) );\n" );
	}

	protected function tearDown(): void {
		foreach ( array( 'wp-includes/rest-api/class-wp-rest-server.php', 'wp-admin/admin.php', 'wp-settings.php' ) as $f ) {
			unlink( $this->root . '/' . $f );
		}
		rmdir( $this->root . '/wp-includes/rest-api' );
		rmdir( $this->root . '/wp-includes' );
		rmdir( $this->root . '/wp-admin' );
		rmdir( $this->root );
	}

	public function test_finds_hooks_core_fires_with_a_literal_name() {
		$this->assertSame(
			array( 'admin_init', 'pre_get_posts', 'rest_authentication_errors' ),
			Core_Hooks::fired( array( 'rest_authentication_errors', 'elementor/old_hook', 'admin_init', 'pre_get_posts', 'acme_missing' ), $this->root )
		);
		$this->assertSame( array(), Core_Hooks::fired( array(), $this->root ) );
	}

	public function test_fires_needs_a_firing_call() {
		$this->assertTrue( Core_Hooks::fires( "apply_filters(\n 'x_y', 1 )", 'x_y' ) );
		$this->assertTrue( Core_Hooks::fires( "do_action_deprecated( 'x_y', array(), '1.0' )", 'x_y' ) );
		$this->assertFalse( Core_Hooks::fires( "add_filter( 'x_y', 'f' )", 'x_y' ) );
		$this->assertFalse( Core_Hooks::fires( "apply_filters( 'x_y_z', 1 )", 'x_y' ) );
	}

	public function test_drop_foreign_hooks_updates_items_and_counts() {
		$diff = array(
			'items'          => array(
				array( 'kind' => Code_Differ::HOOK_REMOVED, 'name' => 'rest_authentication_errors', 'file' => 'a.php' ),
				array( 'kind' => Code_Differ::HOOK_REMOVED, 'name' => 'elementor/widgets/old', 'file' => 'b.php' ),
				array( 'kind' => Code_Differ::FUNCTION_REMOVED, 'name' => 'rest_authentication_errors', 'file' => 'c.php' ),
			),
			'counts'         => array(
				Code_Differ::HOOK_REMOVED     => 2,
				Code_Differ::FUNCTION_REMOVED => 1,
			),
			'removed_public' => 3,
		);
		$this->assertSame( array( 'rest_authentication_errors', 'elementor/widgets/old' ), Analyzer::removed_hook_names( $diff['items'] ) );
		$out = Analyzer::drop_foreign_hooks( $diff, array( 'rest_authentication_errors' ), 'core' );
		$this->assertSame( array( 'elementor/widgets/old', 'rest_authentication_errors' ), array_column( $out['items'], 'name' ) );
		$this->assertSame( 1, $out['counts'][ Code_Differ::HOOK_REMOVED ] );
		$this->assertSame( 2, $out['removed_public'] );
		$this->assertSame( array( array( 'name' => 'rest_authentication_errors', 'by' => 'core' ) ), $out['foreign_hooks'] );
		$this->assertSame( $diff, Analyzer::drop_foreign_hooks( $diff, array(), 'core' ) );
	}
}
