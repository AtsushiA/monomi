<?php
/**
 * Integration: temporary files (zip, working state of the code diff) are private to the owner.
 *
 * @package MT8\Monomi
 */

use MT8\Monomi\Evidence\Code_Differ;
use MT8\Monomi\Evidence\Remote_Fetcher;

class TempFileTest extends WP_UnitTestCase {

	public function test_temp_files_are_owner_only() {
		$file = Remote_Fetcher::temp_file( 'pkg' );
		$this->assertIsString( $file );
		clearstatcache( true, $file );
		$this->assertSame( '600', substr( sprintf( '%o', fileperms( $file ) ), -3 ) );
		Remote_Fetcher::delete_temp( $file );

		$work = Code_Differ::save_work( array( 'a' => 1 ) );
		$this->assertIsString( $work );
		clearstatcache( true, $work );
		$this->assertSame( '600', substr( sprintf( '%o', fileperms( $work ) ), -3 ) );
		$this->assertSame( array( 'a' => 1 ), Code_Differ::load_work( $work ) );
		Remote_Fetcher::delete_temp( $work );
	}
}
