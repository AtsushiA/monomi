<?php
/**
 * Tests for Remote_Fetcher.
 *
 * @package MT8\Monomi
 */

use PHPUnit\Framework\TestCase;
use MT8\Monomi\Evidence\Remote_Fetcher;

class RemoteFetcherTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['monomi_test_http_log']   = array();
		$GLOBALS['monomi_test_transients'] = array();
	}

	private static function response( $code, $body = '', array $headers = array() ) {
		return array(
			'response' => array( 'code' => $code ),
			'headers'  => $headers,
			'body'     => $body,
		);
	}

	public function test_input_validation() {
		$this->assertTrue( Remote_Fetcher::valid_slug( 'woocommerce' ) );
		$this->assertFalse( Remote_Fetcher::valid_slug( 'Woo' ) );
		$this->assertFalse( Remote_Fetcher::valid_slug( '../x' ) );
		$this->assertTrue( Remote_Fetcher::valid_version( '11.3.1' ) );
		$this->assertTrue( Remote_Fetcher::valid_version( '10.0.0-beta.1' ) );
		$this->assertFalse( Remote_Fetcher::valid_version( '1.0/../../x' ) );
		$this->assertFalse( Remote_Fetcher::valid_version( '1..0' ) );
		$this->assertTrue( Remote_Fetcher::valid_path( 'templates/cart/cart.php' ) );
		$this->assertFalse( Remote_Fetcher::valid_path( '../wp-config.php' ) );
		$this->assertFalse( Remote_Fetcher::valid_path( '/etc/passwd' ) );
		$this->assertFalse( Remote_Fetcher::valid_path( 'a//b.php' ) );
		$this->assertFalse( Remote_Fetcher::valid_path( 'a b.php' ) );
	}

	public function test_allowed_url() {
		$this->assertTrue( Remote_Fetcher::allowed_url( 'https://downloads.wordpress.org/plugin-checksums/a/1.json' ) );
		$this->assertTrue( Remote_Fetcher::allowed_url( 'https://plugins.svn.wordpress.org/a/tags/1/x.php' ) );
		$this->assertFalse( Remote_Fetcher::allowed_url( 'http://downloads.wordpress.org/x' ), 'https only' );
		$this->assertFalse( Remote_Fetcher::allowed_url( 'https://downloads.wordpress.org.evil.example/x' ) );
		$this->assertFalse( Remote_Fetcher::allowed_url( 'https://user:pass@downloads.wordpress.org/x' ) );
		$this->assertFalse( Remote_Fetcher::allowed_url( 'https://downloads.wordpress.org:8443/x' ) );
		$this->assertFalse( Remote_Fetcher::allowed_url( 'https://example.com/x' ) );
	}

	public function test_redirects_are_checked_on_every_hop() {
		$GLOBALS['monomi_test_http'] = static function ( $url ) {
			if ( 0 === strpos( $url, 'https://downloads.wordpress.org/' ) ) {
				return RemoteFetcherTest::response_for_test( 302, '', array( 'location' => 'https://evil.example/x.json' ) );
			}
			return RemoteFetcherTest::response_for_test( 200, '{}' );
		};
		$result = ( new Remote_Fetcher() )->get( 'https://downloads.wordpress.org/x.json', 10, 1000 );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'monomi_disallowed_host', $result->get_error_code() );
		$this->assertCount( 1, $GLOBALS['monomi_test_http_log'], 'The disallowed host is never requested.' );
		$this->assertSame( 0, $GLOBALS['monomi_test_http_log'][0][1]['redirection'] );
	}

	public function test_relative_redirect_and_limit() {
		$GLOBALS['monomi_test_http'] = static function ( $url ) {
			return RemoteFetcherTest::response_for_test( 301, '', array( 'location' => '/again' ) );
		};
		$result = ( new Remote_Fetcher() )->get( 'https://wordpress.org/start', 10, 1000 );
		$this->assertSame( 'monomi_too_many_redirects', $result->get_error_code() );
		$this->assertSame( 'https://wordpress.org/again', $GLOBALS['monomi_test_http_log'][1][0] );
		$this->assertCount( Remote_Fetcher::MAX_REDIRECTS + 1, $GLOBALS['monomi_test_http_log'] );
	}

	public function test_status_and_size() {
		$GLOBALS['monomi_test_http'] = static function () {
			return RemoteFetcherTest::response_for_test( 404 );
		};
		$this->assertSame( 'monomi_http_status', ( new Remote_Fetcher() )->get( 'https://wordpress.org/x', 10, 1000 )->get_error_code() );

		$GLOBALS['monomi_test_http'] = static function () {
			return RemoteFetcherTest::response_for_test( 200, str_repeat( 'a', 11 ) );
		};
		$this->assertSame( 'monomi_too_large', ( new Remote_Fetcher() )->get( 'https://wordpress.org/x', 10, 10 )->get_error_code() );
	}

	public function test_parse_checksums_keeps_paths_and_sha256() {
		$json   = json_encode(
			array(
				'plugin'  => 'hello-dolly',
				'version' => '1.7.2',
				'source'  => array( 'https://plugins.svn.wordpress.org/hello-dolly/tags/1.7.2/', 'https://plugins.svn.wordpress.org/hello-dolly/tags/1.7.3/' ),
				'files'   => array(
					'hello.php'        => array(
						'md5'    => 'x',
						'sha256' => str_repeat( 'a', 64 ),
					),
					'readme.txt'       => array( 'sha256' => array( str_repeat( 'b', 64 ), str_repeat( 'c', 64 ) ) ),
					'../evil.php'      => array( 'sha256' => str_repeat( 'd', 64 ) ),
					'bad-hash.php'     => array( 'sha256' => 'nope' ),
				),
			)
		);
		$parsed = Remote_Fetcher::parse_checksums( $json, 'hello-dolly', '1.7.2' );
		$this->assertSame( 'https://plugins.svn.wordpress.org/hello-dolly/tags/1.7.2/', $parsed['source'] );
		$this->assertSame( array( 'hello.php', 'readme.txt' ), array_keys( $parsed['files'] ) );
		$this->assertSame( str_repeat( 'a', 64 ), $parsed['files']['hello.php'] );
		$this->assertCount( 2, $parsed['files']['readme.txt'] );

		$trunk = Remote_Fetcher::parse_checksums(
			json_encode(
				array(
					'source' => 'https://plugins.svn.wordpress.org/foo/trunk/',
					'files'  => array( 'a.php' => array( 'sha256' => str_repeat( 'a', 64 ) ) ),
				)
			),
			'foo',
			'1.0'
		);
		$this->assertSame( 'https://plugins.svn.wordpress.org/foo/trunk/', $trunk['source'] );

		$other = Remote_Fetcher::parse_checksums(
			json_encode(
				array(
					'source' => 'https://evil.example/foo/',
					'files'  => array( 'a.php' => array( 'sha256' => str_repeat( 'a', 64 ) ) ),
				)
			),
			'foo',
			'1.0'
		);
		$this->assertSame( 'https://plugins.svn.wordpress.org/foo/tags/1.0/', $other['source'], 'The SVN URL is built locally.' );

		$this->assertInstanceOf( WP_Error::class, Remote_Fetcher::parse_checksums( 'not json', 'foo', '1.0' ) );
		$this->assertInstanceOf( WP_Error::class, Remote_Fetcher::parse_checksums( '{"files":{}}', 'foo', '1.0' ) );
	}

	public function test_checksums_are_cached_and_file_is_verified() {
		$body                        = "<?php\n// @version 2.0\n";
		$GLOBALS['monomi_test_http'] = static function ( $url ) use ( $body ) {
			if ( false !== strpos( $url, 'plugin-checksums' ) ) {
				return RemoteFetcherTest::response_for_test(
					200,
					json_encode(
						array(
							'files' => array(
								'templates/a.php' => array( 'sha256' => hash( 'sha256', $body ) ),
								'templates/b.php' => array( 'sha256' => hash( 'sha256', 'other' ) ),
							),
						)
					)
				);
			}
			return RemoteFetcherTest::response_for_test( 200, $body );
		};
		$fetcher = new Remote_Fetcher();
		$sums    = $fetcher->checksums( 'foo', '2.0' );
		$this->assertSame( 'https://downloads.wordpress.org/plugin-checksums/foo/2.0.json', $GLOBALS['monomi_test_http_log'][0][0] );
		$fetcher->checksums( 'foo', '2.0' );
		$this->assertCount( 1, $GLOBALS['monomi_test_http_log'], 'Checksums are cached per version.' );

		$this->assertSame( $body, $fetcher->file( $sums, 'templates/a.php' ) );
		$this->assertSame( 'https://plugins.svn.wordpress.org/foo/tags/2.0/templates/a.php', $GLOBALS['monomi_test_http_log'][1][0] );
		$this->assertSame( 'monomi_checksum_mismatch', $fetcher->file( $sums, 'templates/b.php' )->get_error_code() );
		$this->assertSame( 'monomi_invalid_input', $fetcher->file( $sums, 'templates/c.php' )->get_error_code() );
		$this->assertSame( 'monomi_invalid_input', $fetcher->checksums( 'Foo', '2.0' )->get_error_code() );
	}

	public static function response_for_test( $code, $body = '', array $headers = array() ) {
		return self::response( $code, $body, $headers );
	}
}
