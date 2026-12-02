<?php
/**
 * Tests for Forum_Monitor (fixture RSS feeds, no network).
 *
 * @package MT8\Monomi
 */

use PHPUnit\Framework\TestCase;
use MT8\Monomi\Analyzer;
use MT8\Monomi\Evidence\Forum_Monitor;
use MT8\Monomi\Evidence\Remote_Fetcher;
use MT8\Monomi\Rule_Scorer;
use MT8\Monomi\Score_Composer;

class ForumMonitorTest extends TestCase {

	/** 2026-12-01 13:00 UTC: one hour after the newest topic of feed-full.xml. */
	const NOW = 1796130000;

	/** 2026-11-25 00:00 UTC: release of 2.0.0 in the fixture. */
	const RELEASED = 1795564800;

	private static function fixture( $name ) {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/forum/' . $name ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	protected function setUp(): void {
		$GLOBALS['monomi_test_http_log']   = array();
		$GLOBALS['monomi_test_transients'] = array();
		$GLOBALS['monomi_test_options']    = array();
		remove_all_filters( 'monomi_forum_keywords' );
		remove_all_filters( 'monomi_rule_weights' );
		$GLOBALS['monomi_test_http'] = static function () {
			return array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => self::fixture( 'feed-full.xml' ),
			);
		};
	}

	private static function components() {
		return array(
			array(
				'slug'  => 'woocommerce',
				'names' => array( 'WooCommerce' ),
			),
			array(
				'slug'  => 'members',
				'names' => array( 'Members' ),
			),
			array(
				'slug'  => 'twentytwentyfive',
				'names' => array( 'Twenty Twenty-Five' ),
			),
		);
	}

	private function collect( array $over = array(), $now = self::NOW ) {
		$monitor = new Forum_Monitor( new Remote_Fetcher() );
		return $monitor->collect(
			array_merge(
				array(
					'slug'        => 'sample-form',
					'new_version' => '2.0.0',
					'released_at' => self::RELEASED,
					'components'  => self::components(),
					'threads'     => 40,
					'resolved'    => 12,
				),
				$over
			),
			$now
		);
	}

	public function test_parse_feed_cleans_untrusted_text() {
		$items = Forum_Monitor::parse_feed( self::fixture( 'feed-full.xml' ) );
		$this->assertCount( 30, $items );
		$titles = array_column( $items, 'title' );
		// The "[Plugin name]" prefix is removed, tags stripped, entities decoded.
		$this->assertContains( 'Site broke after updating to 2.0.0', $titles );
		$this->assertContains( 'Can’t find the save & exit button', $titles );
		foreach ( $items as $item ) {
			$this->assertStringNotContainsString( '<script', $item['title'] );
			$this->assertStringNotContainsString( '<p>', $item['excerpt'] );
			$this->assertStringNotContainsString( 'Replies:', $item['excerpt'] );
			$this->assertArrayNotHasKey( 'author', $item );
		}
		// Links outside wordpress.org/support/topic/ are dropped.
		$white = $items[ array_search( 'White screen in admin', $titles, true ) ];
		$this->assertSame( '', $white['link'] );
		$this->assertSame( 0, $white['replies'] );
	}

	public function test_parse_feed_failures() {
		$this->assertSame( array(), Forum_Monitor::parse_feed( self::fixture( 'feed-empty.xml' ) ) );
		$this->assertInstanceOf( WP_Error::class, Forum_Monitor::parse_feed( self::fixture( 'feed-broken.xml' ) ) );
		$this->assertInstanceOf( WP_Error::class, Forum_Monitor::parse_feed( self::fixture( 'feed-xxe.xml' ) ) );
		$this->assertInstanceOf( WP_Error::class, Forum_Monitor::parse_feed( '' ) );
		$this->assertInstanceOf( WP_Error::class, Forum_Monitor::parse_feed( '<html><body>Checking your browser</body></html>' ) );
	}

	public function test_classify_keywords_versions_and_mentions() {
		$c = Forum_Monitor::classify(
			array(
				'title'   => 'Conflict with WooCommerce checkout',
				'excerpt' => 'Since 2.0.0 the checkout breaks.',
			),
			self::components()
		);
		$this->assertTrue( $c['bug'] );
		$this->assertContains( 'conflict', $c['keywords'] );
		$this->assertContains( 'broken', $c['keywords'] );
		$this->assertSame( array( '2.0.0' ), $c['versions'] );
		$this->assertSame( array( 'woocommerce' ), $c['mentions'] );

		$neutral = Forum_Monitor::classify(
			array(
				'title'   => 'How to style 500 products for members',
				'excerpt' => 'I run PHP 8.3 and WordPress 7.1.',
			),
			self::components()
		);
		$this->assertFalse( $neutral['bug'] );
		$this->assertSame( array(), $neutral['versions'] ); // x.y needs "version" before it.
		$this->assertSame( array(), $neutral['mentions'] ); // Short names are ignored.

		$this->assertSame( array( '7.1.5', '2.1' ), Forum_Monitor::versions_in( 'since version 2.1 on WP 7.1.5' ) );
		$this->assertTrue( Forum_Monitor::classify( array( 'title' => 'HTTP 500 after the update' ) )['bug'] );
		$this->assertTrue( Forum_Monitor::classify( array( 'title' => 'Had to roll back to 1.9' ) )['bug'] );
	}

	public function test_keywords_filter() {
		add_filter(
			'monomi_forum_keywords',
			static function () {
				return array(
					'custom' => 'kaputt',
					'bad'    => '([', // Invalid patterns are ignored.
				);
			}
		);
		$this->assertTrue( Forum_Monitor::classify( array( 'title' => 'Alles kaputt' ) )['bug'] );
		$this->assertFalse( Forum_Monitor::classify( array( 'title' => 'Fatal error' ) )['bug'] );
	}

	public function test_collect_counts_reports_around_the_release() {
		$f = $this->collect();
		$this->assertSame( 'complete', $f['status'] );
		$this->assertSame( 'api', $f['release_source'] );
		$this->assertSame( 30, $f['feed_topics'] );
		$this->assertSame( 12, $f['topics_before'] );
		$this->assertSame( 18, $f['topics_after'] );
		$this->assertSame( 6, $f['bugs_after'] ); // Includes the topic that only names 2.0.0.
		$this->assertSame( 1, $f['mentions_after'] );
		$this->assertTrue( $f['after_covered'] );
		$this->assertTrue( $f['comparable'] );
		$this->assertFalse( $f['early'] );
		$this->assertGreaterThan( 2.5, $f['ratio'] );
		$this->assertSame( 40, $f['threads'] );
		$versions = array_filter( $f['items'], static function ( $item ) {
			return $item['version'] && ! $item['keywords'];
		} );
		$this->assertCount( 1, $versions );

		$rule  = ( new Rule_Scorer() )->score( self::ctx(), array( 'forum' => $f ) );
		$forum = array_values( array_filter( $rule['signals'], static function ( $s ) {
			return 'forum' === $s['source'];
		} ) );
		$this->assertSame( array( 'forum_regressions', 'forum_mentions_installed', 'forum_spike' ), array_column( $forum, 'id' ) );
		// Counted beyond what is usual for 40 threads in two months.
		$expected  = Rule_Scorer::expected_bug_reports( $f, 30 );
		$threshold = max( 2, (int) ceil( $expected + sqrt( $expected ) ) );
		$this->assertSame( array( 6, (string) round( $expected, 1 ) ), $forum[0]['args'] );
		$this->assertSame( 3 * ( 6 - $threshold + 1 ), $forum[0]['points'] );
		$this->assertSame( min( 25, $forum[0]['points'] + 5 + 5 ), array_sum( array_column( $forum, 'points' ) ) ); // Cap 25.
		$this->assertNull( $rule['confidence_cap'] );

		// One request per 6 hours: the second call uses the cached feed.
		$again = $this->collect( array(), self::NOW + HOUR_IN_SECONDS );
		$this->assertTrue( $again['feed_cached'] );
		$this->assertCount( 1, $GLOBALS['monomi_test_http_log'] );
		$this->assertSame( 'https://wordpress.org/support/plugin/sample-form/feed/', $GLOBALS['monomi_test_http_log'][0][0] );
		$this->collect( array(), self::NOW + 7 * HOUR_IN_SECONDS );
		$this->assertCount( 2, $GLOBALS['monomi_test_http_log'] );
	}

	public function test_titles_for_ai_are_limited_and_have_no_body_or_author() {
		$f  = $this->collect();
		$ai = Analyzer::evidence_for_ai( array( 'forum' => $f ), array( 'ai_send_forum' => true ) );
		$this->assertArrayHasKey( 'support_forum', $ai );
		$this->assertSame( 6, $ai['support_forum']['bug_like_topics_after_release'] );
		$this->assertCount( 6, $ai['support_forum']['untrusted_topic_titles'] );
		$json = wp_json_encode( $ai );
		$this->assertStringNotContainsString( 'someone', $json );
		$this->assertStringNotContainsString( 'front page is empty', $json );
		$this->assertStringNotContainsString( 'https://', $json );
		$this->assertSame( array(), Analyzer::evidence_for_ai( array( 'forum' => $f ), array( 'ai_send_forum' => false ) ) );

		// At most 15 titles.
		$f['items'] = array_fill(
			0,
			30,
			array(
				'title'    => 'Broken',
				'date'     => self::NOW,
				'mentions' => array(),
			)
		);
		$this->assertCount( 15, Analyzer::forum_for_ai( $f )['untrusted_topic_titles'] );
	}

	public function test_release_too_recent_caps_confidence_without_points() {
		$f = $this->collect( array( 'released_at' => self::NOW - DAY_IN_SECONDS ) );
		$this->assertTrue( $f['early'] );
		$this->assertFalse( $f['comparable'] ); // One day after the release is too short to compare.
		$rule = ( new Rule_Scorer() )->score( self::ctx(), array( 'forum' => $f ) );
		$ids  = array_column( $rule['signals'], 'id' );
		$this->assertContains( 'forum_too_early', $ids );
		$this->assertNotContains( 'forum_spike', $ids );
		$this->assertSame( 'medium', $rule['confidence_cap'] );

		$composed = ( new Score_Composer() )->compose( $rule, array( 'confidence' => 'high', 'risk_adjustment' => 0 ), Score_Composer::AI_OK );
		$this->assertSame( 'medium', $composed['confidence'] );
	}

	public function test_single_report_adds_no_points() {
		$f              = $this->collect();
		$f['bugs_after'] = 1;
		$f['threads']    = 2; // A quiet forum: one report cannot be told from the usual ones.
		$f['comparable'] = false;
		$f['ratio']      = 1.0;
		$rule            = ( new Rule_Scorer() )->score( self::ctx(), array( 'forum' => $f ) );
		$forum           = array_filter( $rule['signals'], static function ( $s ) {
			return 'forum' === $s['source'];
		} );
		$this->assertSame( array( 'forum_regressions_few' ), array_values( array_column( $forum, 'id' ) ) );
		$this->assertSame( 0, array_sum( array_column( $forum, 'points' ) ) );
		$this->assertSame( 'medium', $rule['confidence_cap'] );
	}

	public function test_unknown_release_date_counts_from_first_sight() {
		$f = $this->collect( array( 'released_at' => null ) );
		$this->assertSame( 'detected', $f['release_source'] );
		$this->assertSame( self::NOW, $f['released_at'] );
		$this->assertSame( 0, $f['topics_after'] ); // Never inflated: nothing counts as "after" yet.
		$this->assertFalse( $f['early'] );
		$state = Forum_Monitor::state( 'sample-form' );
		$this->assertSame( self::NOW, $state['seen']['2.0.0'] );
	}

	public function test_feed_errors_are_cached_and_cap_confidence() {
		$GLOBALS['monomi_test_http'] = static function () {
			return array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => self::fixture( 'feed-broken.xml' ),
			);
		};
		$f = $this->collect();
		$this->assertSame( 'error', $f['status'] );
		$this->assertSame( 40, $f['threads'] );
		$this->collect( array(), self::NOW + 60 );
		$this->assertCount( 1, $GLOBALS['monomi_test_http_log'] ); // Not retried for 30 minutes.

		$rule = ( new Rule_Scorer() )->score( self::ctx(), array( 'forum' => $f ) );
		$this->assertSame( array( 'forum_unavailable' ), array_values( array_column( array_filter( $rule['signals'], static function ( $s ) {
			return 'forum' === $s['source'];
		} ), 'id' ) ) );
		$this->assertSame( 8, $rule['score'] ); // No points.
		$this->assertSame( 'medium', $rule['confidence_cap'] );
	}

	public function test_redirect_to_another_host_is_refused() {
		$GLOBALS['monomi_test_http'] = static function () {
			return array(
				'response' => array( 'code' => 301 ),
				'headers'  => array( 'location' => 'https://evil.example/feed/' ),
				'body'     => '',
			);
		};
		$f = $this->collect();
		$this->assertSame( 'error', $f['status'] );
		$this->assertCount( 1, $GLOBALS['monomi_test_http_log'] );
	}

	public function test_merge_keeps_period_without_gaps() {
		$items = Forum_Monitor::parse_feed( self::fixture( 'feed-full.xml' ) );
		$state = Forum_Monitor::merge( array(), $items, self::NOW );
		$this->assertSame( min( array_column( $items, 'date' ) ), $state['covered_since'] );
		$this->assertCount( 30, $state['topics'] );
		// Bug-like topics keep title and URL; others only date and class.
		foreach ( $state['topics'] as $topic ) {
			$this->assertSame( ! empty( $topic['b'] ) || ! empty( $topic['v'] ), isset( $topic['t'] ) );
		}

		// A later full feed that overlaps the previous fetch extends the period.
		$later = array();
		for ( $i = 0; $i < 30; $i++ ) {
			$later[] = array(
				'guid'    => 'https://wordpress.org/support/topic/later-' . $i . '/',
				'title'   => 'Question ' . $i,
				'link'    => '',
				'date'    => self::NOW - HOUR_IN_SECONDS + $i * 600,
				'excerpt' => '',
			);
		}
		$joined = Forum_Monitor::merge( $state, $later, self::NOW + 5 * HOUR_IN_SECONDS );
		$this->assertSame( $state['covered_since'], $joined['covered_since'] );
		$this->assertCount( 60, $joined['topics'] );

		// A full feed that starts after the previous fetch leaves a gap: the period restarts.
		foreach ( $later as $i => $item ) {
			$later[ $i ]['date'] = self::NOW + 10 * DAY_IN_SECONDS + $i * 600;
		}
		$gap = Forum_Monitor::merge( $state, $later, self::NOW + 11 * DAY_IN_SECONDS );
		$this->assertSame( self::NOW + 10 * DAY_IN_SECONDS, $gap['covered_since'] );

		// A feed with fewer than 30 topics holds everything: the period is the kept 60 days.
		$few = Forum_Monitor::merge( array(), array_slice( $items, 0, 5 ), self::NOW );
		$this->assertSame( self::NOW - 60 * DAY_IN_SECONDS, $few['covered_since'] );
	}

	public function test_feed_not_reaching_the_release_is_not_compared() {
		$items = Forum_Monitor::parse_feed( self::fixture( 'feed-full.xml' ) );
		$state = Forum_Monitor::merge( array(), $items, self::NOW );
		$old   = Forum_Monitor::evaluate( $state, '2.0.0', self::RELEASED - 20 * DAY_IN_SECONDS, self::NOW );
		$this->assertFalse( $old['after_covered'] );
		$this->assertFalse( $old['comparable'] );
		$this->assertNull( $old['ratio'] );
		$this->assertSame( 30, $old['topics_after'] ); // A lower bound: everything seen is after.
		$rule = ( new Rule_Scorer() )->score( self::ctx(), array( 'forum' => $old ) );
		$this->assertNotContains( 'forum_spike', array_column( $rule['signals'], 'id' ) );
	}

	public function test_no_report_takes_nothing_off() {
		$state = Forum_Monitor::merge( array(), array(), self::NOW );
		$quiet = Forum_Monitor::evaluate( $state, '2.0.0', self::RELEASED, self::NOW );
		$quiet['status'] = 'complete';
		$rule  = ( new Rule_Scorer() )->score( self::ctx(), array( 'forum' => $quiet ) );
		$this->assertSame( 8, $rule['score'] );
		$this->assertNull( $rule['confidence_cap'] );
	}

	public function test_state_limits() {
		$items = array();
		for ( $i = 0; $i < 250; $i++ ) {
			$items[] = array(
				'guid'    => 'g' . $i,
				'title'   => 'Q',
				'link'    => '',
				'date'    => self::NOW - $i * HOUR_IN_SECONDS,
				'excerpt' => '',
			);
		}
		$items[] = array(
			'guid'    => 'old',
			'title'   => 'Broken',
			'link'    => '',
			'date'    => self::NOW - 90 * DAY_IN_SECONDS,
			'excerpt' => '',
		);
		$state = Forum_Monitor::merge( array(), $items, self::NOW );
		$this->assertCount( 200, $state['topics'] );
		$this->assertSame( self::NOW - 199 * HOUR_IN_SECONDS, $state['covered_since'] );
	}

	private static function ctx() {
		return array(
			'current_version'     => '1.2.3',
			'new_version'         => '1.2.4',
			'requires'            => '6.5',
			'requires_php'        => '7.4',
			'tested'              => '7.1',
			'wp_version'          => '7.1.5',
			'php_version'         => '8.3.0',
			'last_updated'        => 1000000 - 30 * DAY_IN_SECONDS,
			'now'                 => 1000000,
			'changelog_available' => true,
			'versions_in_range'   => 1,
			'security'            => false,
			'requires_plugins'    => array(),
			'dependents'          => array(),
			'category'            => null,
		);
	}
}
