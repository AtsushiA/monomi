<?php
/**
 * Integration: reports in the WordPress.org support forum as evidence (fixture RSS feed with
 * its dates moved to now; wordpress.org is mocked).
 *
 * @package MT8\Monomi
 */

use MT8\Monomi\Evidence\Forum_Monitor;
use MT8\Monomi\Evidence\Job_Runner;
use MT8\Monomi\Plugin;

class ForumEvidenceTest extends WP_UnitTestCase {

	const SLUG  = 'monomi-fixture-generic';
	const FILE  = 'monomi-fixture-generic/monomi-fixture-generic.php';
	const ADDON = 'monomi-fixture-addon/monomi-fixture-addon.php';

	/** Fixture times (see ForumMonitorTest): fetch time and release of 2.0.0. */
	const FIXTURE_NOW      = 1796130000;
	const FIXTURE_RELEASED = 1795564800;

	private $client;
	private $requests = array();
	private $fixtures;
	private $plugin_dir;
	private $addon_dir;
	private $offset;
	private $on_wporg = true;
	private $feed     = 'feed-full.xml';
	private $status   = 200;
	private $settings = array();

	public function set_up() {
		parent::set_up();
		$this->fixtures   = dirname( __DIR__, 2 ) . '/fixtures';
		$this->plugin_dir = WP_PLUGIN_DIR . '/' . self::SLUG;
		$this->addon_dir  = WP_PLUGIN_DIR . '/monomi-fixture-addon';
		self::copy_dir( $this->fixtures . '/plugins/' . self::SLUG, $this->plugin_dir );
		self::copy_dir( $this->fixtures . '/plugins/monomi-fixture-addon', $this->addon_dir );
		wp_clean_plugins_cache( false );
		update_option( 'active_plugins', array( self::FILE, self::ADDON ) );
		$this->offset = time() - self::FIXTURE_NOW;

		$this->client           = new Monomi_Fake_Client();
		$this->client->response = wp_json_encode(
			array(
				'breaking_changes'         => array(),
				'affected_areas'           => array( 'forms' ),
				'conflicts_with_installed' => array(),
				'db_migration'             => false,
				'risk_adjustment'          => 5,
				'confidence'               => 'high',
				'recommendation'           => 'Wait for a fix.',
				'summary'                  => 'Reports of broken forms.',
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

		// Only the forum: templates and the code diff have their own tests.
		$settings = &$this->settings;
		$filter   = static function ( $value ) use ( &$settings ) {
			return array_merge(
				is_array( $value ) ? $value : array(),
				array(
					'check_templates' => false,
					'check_code'      => false,
				),
				$settings
			);
		};
		add_filter( 'option_monomi_settings', $filter );
		add_filter( 'default_option_monomi_settings', $filter );

		add_filter( 'plugins_api', array( $this, 'plugins_api' ), 10, 3 );
		add_filter( 'pre_http_request', array( $this, 'http' ), 10, 3 );

		set_site_transient(
			'update_plugins',
			(object) array(
				'last_checked' => time(),
				'response'     => array(
					self::FILE => (object) array(
						'slug'        => self::SLUG,
						'plugin'      => self::FILE,
						'new_version' => '2.0.0',
						'package'     => 'https://evil.example/package.zip',
					),
				),
			)
		);
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'http' ), 10 );
		remove_filter( 'plugins_api', array( $this, 'plugins_api' ), 10 );
		delete_site_transient( 'update_plugins' );
		foreach ( array( 'monomi_scores', 'monomi_jobs', 'monomi_settings', Forum_Monitor::OPTION ) as $option ) {
			delete_option( $option );
		}
		\MT8\Monomi\Store::delete_caches();
		wp_unschedule_hook( Job_Runner::CRON_HOOK );
		self::remove_dir( $this->plugin_dir );
		self::remove_dir( $this->addon_dir );
		update_option( 'active_plugins', array() );
		wp_clean_plugins_cache( false );
		Plugin::reset();
		parent::tear_down();
	}

	public function plugins_api( $result, $action, $args ) {
		if ( ! $this->on_wporg || self::SLUG !== $args->slug ) {
			return new WP_Error( 'plugins_api_failed', 'Not found' );
		}
		return (object) array(
			'slug'                     => self::SLUG,
			'version'                  => '2.0.0',
			'sections'                 => array( 'changelog' => "= 2.0.0 =\n* New form engine.\n\n= 1.0.0 =\n* First." ),
			'last_updated'             => gmdate( 'Y-m-d g:ia', self::FIXTURE_RELEASED + $this->offset ) . ' GMT',
			'versions'                 => array(
				'1.0.0' => '',
				'2.0.0' => '',
			),
			'support_threads'          => 40,
			'support_threads_resolved' => 12,
		);
	}

	public function http( $pre, $args, $url ) {
		$this->requests[] = $url;
		if ( Forum_Monitor::feed_url( self::SLUG ) !== $url || 200 !== $this->status ) {
			return self::response( '', 200 === $this->status ? 404 : $this->status );
		}
		$offset = $this->offset;
		$xml    = (string) file_get_contents( $this->fixtures . '/forum/' . $this->feed ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		// Move the fixture's dates to now, and make one report name an active plugin of this site.
		$xml = preg_replace_callback(
			'#<pubDate>([^<]+)</pubDate>#',
			static function ( $m ) use ( $offset ) {
				return '<pubDate>' . gmdate( 'D, d M Y H:i:s +0000', strtotime( $m[1] ) + $offset ) . '</pubDate>';
			},
			$xml
		);
		return self::response( str_replace( 'WooCommerce', 'Monomi Fixture Addon', $xml ) );
	}

	private static function response( $body, $code = 200 ) {
		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => 200 === $code ? 'OK' : 'Error',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	private static function forum_signals( array $result ) {
		$out = array();
		foreach ( $result['rule_signals'] as $signal ) {
			if ( 'forum' === $signal['source'] ) {
				$out[ $signal['id'] ] = $signal['points'];
			}
		}
		return $out;
	}

	public function test_reports_after_the_release_add_points_and_reach_ai() {
		$result = Plugin::analyzer()->analyze( self::SLUG );
		$this->assertSame( 'complete', $result['status'] );
		$f = $result['evidence']['forum'];
		$this->assertSame( 'complete', $f['status'] );
		$this->assertSame( 'api', $f['release_source'] );
		$this->assertSame( 18, $f['topics_after'] );
		$this->assertSame( 6, $f['bugs_after'] );
		$this->assertSame( 1, $f['mentions_after'] );
		$this->assertSame( 40, $f['threads'] );
		$this->assertSame( 12, $f['resolved'] );

		$this->assertSame(
			array(
				'forum_regressions'        => 12, // 0.5.0: counted beyond what is usual for 40 threads.
				'forum_mentions_installed' => 5,
				'forum_spike'              => 5,
			),
			self::forum_signals( $result )
		);
		$this->assertSame( 'high', $result['confidence'] );

		// Only the feed URL with the slug; nothing about the site.
		$this->assertSame( array( 'https://wordpress.org/support/plugin/' . self::SLUG . '/feed/' ), $this->requests );

		// AI: titles and dates (as untrusted data), never the body, author or URLs.
		$this->assertSame( 1, $this->client->calls );
		$this->assertStringContainsString( 'support_forum', $this->client->last_prompt );
		$this->assertStringContainsString( 'Site broke after updating to 2.0.0', $this->client->last_prompt );
		$this->assertStringNotContainsString( 'front page is empty', $this->client->last_prompt );
		$this->assertStringNotContainsString( 'someone', $this->client->last_prompt );
		$this->assertStringNotContainsString( 'support/topic', $this->client->last_prompt );

		// Stored topics: hashes, dates and classes; titles only for possible reports.
		$state = Forum_Monitor::state( self::SLUG );
		$this->assertCount( 30, $state['topics'] );
		wp_cache_delete( 'alloptions', 'options' );
		$this->assertArrayNotHasKey( Forum_Monitor::OPTION, wp_load_alloptions() );
	}

	public function test_forum_is_read_again_after_six_hours_without_ai() {
		$first = Plugin::analyzer()->analyze( self::SLUG );
		$this->assertSame( 1, $this->client->calls );
		$this->assertCount( 1, $this->requests );

		// Within 6 hours the cached result is used as is.
		$again = Plugin::analyzer()->analyze( self::SLUG );
		$this->assertTrue( $again['cached'] );
		$this->assertCount( 1, $this->requests );

		// 7 hours later (the stored evidence and the feed cache are aged), the forum has a new report.
		$scores = get_option( 'monomi_scores' );
		$scores[ self::SLUG ]['latest']['evidence']['forum']['checked_at'] -= 7 * HOUR_IN_SECONDS;
		update_option( 'monomi_scores', $scores, false );
		delete_transient( Forum_Monitor::FEED_PREFIX . md5( self::SLUG ) );
		$this->feed = 'feed-empty.xml';
		$history    = count( $scores[ self::SLUG ]['history'] );

		$refreshed = Plugin::analyzer()->analyze( self::SLUG );
		$this->assertTrue( $refreshed['cached'] );
		$this->assertCount( 2, $this->requests );
		$this->assertSame( 1, $this->client->calls ); // No AI call.
		$this->assertSame( $first['ai_adjustment'], $refreshed['ai_adjustment'] );
		$this->assertSame( $first['analyzed_at'], $refreshed['analyzed_at'] );
		$this->assertArrayHasKey( 'forum_refreshed', $refreshed );
		// The empty feed adds nothing; topics seen before are kept.
		$this->assertSame( 6, $refreshed['evidence']['forum']['bugs_after'] );
		$scores = get_option( 'monomi_scores' );
		$this->assertCount( $history, $scores[ self::SLUG ]['history'] );
		$this->assertArrayHasKey( 'forum_refreshed', $scores[ self::SLUG ]['latest'] );
	}

	public function test_feed_failure_keeps_other_evidence_and_adds_no_points() {
		$this->status = 503;
		$result       = Plugin::analyzer()->analyze( self::SLUG );
		$this->assertSame( 'complete', $result['status'] );
		$this->assertSame( 'error', $result['evidence']['forum']['status'] );
		$this->assertSame( 40, $result['evidence']['forum']['threads'] );
		$this->assertSame( array( 'forum_unavailable' => 0 ), self::forum_signals( $result ) );
		$this->assertSame( 'medium', $result['confidence'] ); // AI said high; capped.
		$this->assertSame( 1, $this->client->calls );
		$this->assertStringNotContainsString( 'support_forum', $this->client->last_prompt );
	}

	public function test_broken_xml_is_an_error() {
		$this->feed = 'feed-xxe.xml';
		$result     = Plugin::analyzer()->analyze( self::SLUG );
		$this->assertSame( 'error', $result['evidence']['forum']['status'] );
	}

	public function test_automatic_analysis_reads_the_forum() {
		$this->settings = array( 'check_code' => true );
		$result         = Plugin::analyzer()->analyze( self::SLUG, array( 'auto' => true ) );
		$this->assertSame( 'complete', $result['evidence']['forum']['status'] );
		$this->assertArrayNotHasKey( 'code', $result['evidence'] );
	}

	public function test_not_on_wporg_is_skipped_without_requests() {
		$this->on_wporg = false;
		$result         = Plugin::analyzer()->analyze( self::SLUG );
		$this->assertSame( 'skipped', $result['evidence']['forum']['status'] );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( array(), self::forum_signals( $result ) );
	}

	public function test_forum_can_be_turned_off() {
		$this->settings = array( 'check_forum' => false );
		$result         = Plugin::analyzer()->analyze( self::SLUG );
		$this->assertArrayNotHasKey( 'forum', $result['evidence'] );
		$this->assertSame( array(), $this->requests );

		$this->settings = array();
		$skipped        = Plugin::analyzer()->analyze(
			self::SLUG,
			array(
				'force' => true,
				'skip'  => array( 'forum' ),
			)
		);
		$this->assertArrayNotHasKey( 'forum', $skipped['evidence'] );
		$this->assertSame( array(), $this->requests );

		$this->settings = array( 'ai_send_forum' => false );
		Plugin::analyzer()->analyze( self::SLUG, array( 'force' => true ) );
		$this->assertCount( 1, $this->requests );
		$this->assertStringNotContainsString( 'support_forum', $this->client->last_prompt );
	}

	private static function copy_dir( $from, $to ) {
		wp_mkdir_p( $to );
		$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $from, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST );
		foreach ( $iterator as $file ) {
			$target = $to . '/' . substr( $file->getPathname(), strlen( $from ) + 1 );
			if ( $file->isDir() ) {
				wp_mkdir_p( $target );
			} else {
				copy( $file->getPathname(), $target );
			}
		}
	}

	private static function remove_dir( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $iterator as $file ) {
			$file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
		}
		rmdir( $dir );
	}
}
