<?php
/**
 * Integration: results stored with an older scoring version are re-scored once.
 *
 * @package MT8\Monomi
 */

use MT8\Monomi\Plugin;
use MT8\Monomi\Rule_Scorer;
use MT8\Monomi\Store;

class RescoreTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Plugin::reset();
		delete_option( Store::OPTION_SCORES );
		delete_option( Store::OPTION_SCORING );
	}

	/**
	 * A result stored with an older scoring version: points added up and the AI's value added as is.
	 *
	 * @return array
	 */
	private function old_result() {
		$signal = static function ( $id, $points, $source = 'update', array $args = array() ) {
			return array(
				'id'      => $id,
				'points'  => $points,
				'args'    => $args,
				'message' => $id,
				'source'  => $source,
			);
		};
		return array(
			'slug'                => 'sample',
			'name'                => 'Sample',
			'from_version'        => '1.0.0',
			'to_version'          => '2.0.0',
			'env_hash'            => 'x',
			'cache_key'           => 'sample|1.0.0|2.0.0|x',
			'analyzed_at'         => 1000,
			'status'              => 'complete',
			'changelog_available' => true,
			'changelog_truncated' => false,
			'versions_in_range'   => 5,
			'category'            => 'ecommerce',
			'score'               => 100,
			'rule_score'          => 100,
			'ai_adjustment'       => 20,
			'level'               => 'high',
			'confidence'          => 'high',
			'urgency'             => 'normal',
			'blocker'             => false,
			'recommendation'      => 'staging',
			'rule_signals'        => array(
				$signal( 'base', 5 ),
				$signal( 'version_major', 35, 'update', array( '1.0.0', '2.0.0' ) ),
				$signal( 'versions_skipped', 15, 'update', array( 5 ) ),
				$signal( 'risky_category', 10, 'update', array( 'ecommerce' ) ),
				$signal( 'code_removed_used', 25, 'code', array( 1 ) ),
				$signal( 'forum_regressions', 15, 'forum', array( 5 ) ),
			),
			'ai'                  => array(
				'risk_adjustment' => 20,
				'confidence'      => 'high',
				'db_migration'    => false,
			),
			'ai_status'           => 'ok',
			'ai_error'            => null,
			'evidence'            => array(
				'code'  => array(
					'status'         => 'complete',
					'signals'        => array( 'removed_used' => 1 ),
					'removed_public' => 3,
				),
				'forum' => array(
					'status'         => 'complete',
					'threads'        => 125,
					'days_after'     => 12.9,
					'topics_after'   => 26,
					'bugs_after'     => 5,
					'mentions_after' => 0,
					'comparable'     => false,
					'ratio'          => null,
					'early'          => false,
				),
			),
		);
	}

	public function test_stored_results_are_rescored_once() {
		$store = Plugin::analyzer()->store();
		$store->put( 'sample', $this->old_result() );

		Plugin::maybe_rescore();

		$r = $store->get( 'sample' );
		$this->assertSame( Rule_Scorer::SCORING_VERSION, $r['scoring'] );
		$this->assertSame( Rule_Scorer::SCORING_VERSION, (int) get_option( Store::OPTION_SCORING ) );
		// Size of the update 55, this site 10, code 25; 5 bug-like topics are usual for 125 threads.
		$this->assertSame( array( 55, 10, 25, 0 ), array( $r['rule_groups']['change'], $r['rule_groups']['site'], $r['rule_groups']['code'], $r['rule_groups']['forum'] ) );
		$this->assertSame( 70, $r['rule_score'] ); // 100 × (1 − 0.45 × 0.9 × 0.75).
		$this->assertSame( 20, $r['ai_suggested'] );
		$this->assertSame( 6, $r['ai_adjustment'] ); // 30 × 20/30 = 20% of the 30 left.
		$this->assertSame( 76, $r['score'] );
		$this->assertSame( 'high', $r['level'] );
		$this->assertSame( 'staging', $r['recommendation'] );
		$this->assertContains( 'forum_regressions_usual', array_column( $r['rule_signals'], 'id' ) );
		$this->assertSame( 1000, $r['analyzed_at'] );
		$this->assertSame( 'complete', $r['status'] );

		// Not again: a result changed afterwards is left alone.
		$r['score'] = 1;
		$store->replace( 'sample', $r );
		Plugin::maybe_rescore();
		$this->assertSame( 1, $store->get( 'sample' )['score'] );
	}

	public function test_rescore_keeps_the_ai_from_lowering_a_result_with_code_evidence() {
		$old                               = $this->old_result();
		$old['ai']['risk_adjustment']      = -20;
		$old['scoring']                    = 0;
		$store                             = Plugin::analyzer()->store();
		$store->put( 'sample', $old );

		Plugin::maybe_rescore();

		$r = $store->get( 'sample' );
		$this->assertSame( -20, $r['ai_suggested'] );
		$this->assertSame( 0, $r['ai_adjustment'] );
		$this->assertTrue( $r['ai_held'] );
		$this->assertSame( $r['rule_score'], $r['score'] );
	}
}
