<?php
/**
 * Tests for Package_Reader (reading a zip without extracting it).
 *
 * @package MT8\Monomi
 */

use PHPUnit\Framework\TestCase;
use MT8\Monomi\Evidence\Package_Reader;

class PackageReaderTest extends TestCase {

	private $file;

	protected function setUp(): void {
		if ( ! class_exists( 'ZipArchive' ) ) {
			$this->markTestSkipped( 'ZipArchive is not available.' );
		}
		$this->file = tempnam( sys_get_temp_dir(), 'monomi-test' );
	}

	protected function tearDown(): void {
		remove_all_filters( 'monomi_package_limits' );
		if ( $this->file && file_exists( $this->file ) ) {
			unlink( $this->file );
		}
	}

	private function make( array $entries ) {
		$zip = new ZipArchive();
		$zip->open( $this->file, ZipArchive::OVERWRITE );
		foreach ( $entries as $name => $data ) {
			if ( null === $data ) {
				$zip->addEmptyDir( $name );
			} else {
				$zip->addFromString( $name, $data );
			}
		}
		$zip->close();
		return $this->file;
	}

	private function limits( array $limits ) {
		add_filter(
			'monomi_package_limits',
			static function ( $defaults ) use ( $limits ) {
				return array_merge( $defaults, $limits );
			}
		);
	}

	public function test_reads_files_and_ignores_unsafe_names_and_directories() {
		$reader = new Package_Reader();
		$this->assertTrue(
			$reader->open(
				$this->make(
					array(
						'slug/'           => null,
						'slug/a.php'      => '<?php // a',
						'slug/../evil.php' => 'x',
						'/abs.php'        => 'x',
					)
				)
			)
		);
		$this->assertSame( array( 'slug/a.php' ), $reader->names() );
		$this->assertSame( '<?php // a', $reader->read( 'slug/a.php' ) );
		$this->assertSame( 'monomi_package_missing', $reader->read( 'slug/../evil.php' )->get_error_code() );
		$reader->close();
		$this->assertSame( array(), $reader->names() );
	}

	public function test_safe_name() {
		$this->assertTrue( Package_Reader::safe_name( 'slug/includes/a.php' ) );
		foreach ( array( '', '/a', '\\a', 'a\\b', "a\0b", 'C:/a', 'a/../b', './a', 'a//b' ) as $name ) {
			$this->assertFalse( Package_Reader::safe_name( $name ), $name );
		}
	}

	public function test_rejects_corrupt_and_empty_files() {
		file_put_contents( $this->file, 'not a zip' );
		$this->assertSame( 'monomi_package_corrupt', ( new Package_Reader() )->open( $this->file )->get_error_code() );
		file_put_contents( $this->file, '' );
		$this->assertSame( 'monomi_package_unreadable', ( new Package_Reader() )->open( $this->file )->get_error_code() );
	}

	public function test_limits() {
		$file = $this->make(
			array(
				'slug/a.php' => str_repeat( 'a', 5000 ),
				'slug/b.php' => '<?php',
			)
		);

		$this->limits( array( 'entries' => 1 ) );
		$this->assertSame( 'monomi_package_too_many_entries', ( new Package_Reader() )->open( $file )->get_error_code() );

		remove_all_filters( 'monomi_package_limits' );
		$this->limits( array( 'total' => 1000 ) );
		$this->assertSame( 'monomi_package_too_large', ( new Package_Reader() )->open( $file )->get_error_code() );

		remove_all_filters( 'monomi_package_limits' );
		$this->limits( array( 'ratio' => 1 ) );
		$this->assertSame( 'monomi_package_ratio', ( new Package_Reader() )->open( $file )->get_error_code(), 'Highly compressible content looks like a zip bomb.' );

		remove_all_filters( 'monomi_package_limits' );
		$this->limits( array( 'file' => 100 ) );
		$reader = new Package_Reader();
		$this->assertTrue( $reader->open( $file ) );
		$this->assertSame( 'monomi_package_file_too_large', $reader->read( 'slug/a.php' )->get_error_code() );
		$this->assertSame( '<?php', $reader->read( 'slug/b.php' ) );
	}
}
