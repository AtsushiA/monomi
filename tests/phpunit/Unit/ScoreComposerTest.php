<?php
/**
 * Tests for Score_Composer.
 *
 * @package MT8\Monomi
 */

use PHPUnit\Framework\TestCase;
use MT8\Monomi\Score_Composer;

class ScoreComposerTest extends TestCase {

	private $composer;

	protected function setUp(): void {
		$this->composer = new Score_Composer();
		remove_all_filters( 'monomi_level_thresholds' );
	}

	private function rule( $score, $blocker = false, $confidence = 'medium' ) {
		return array(
			'score'      => $score,
			'blocker'    => $blocker,
			'signals'    => array(),
			'confidence' => $confidence,
			'urgency'    => 'normal',
		);
	}

	private function ai( $adjustment, $confidence = 'high', $db = false ) {
		return array(
			'risk_adjustment' => $adjustment,
			'confidence'      => $confidence,
			'db_migration'    => $db,
		);
	}

	public function test_levels_at_thresholds() {
		$this->assertSame( 'low', $this->composer->level( 29 ) );
		$this->assertSame( 'medium', $this->composer->level( 30 ) );
		$this->assertSame( 'medium', $this->composer->level( 59 ) );
		$this->assertSame( 'high', $this->composer->level( 60 ) );
	}

	public function test_ai_correction_is_scaled_to_the_room_left() {
		// +30 moves 30% of the distance to 100; −20 moves 30% of the distance to 0.
		$this->assertSame( 15, Score_Composer::adjustment( 50, 30 ) );
		$this->assertSame( 6, Score_Composer::adjustment( 80, 30 ) );
		$this->assertSame( 3, Score_Composer::adjustment( 90, 30 ) );
		$this->assertSame( 5, Score_Composer::adjustment( 50, 10 ) );
		$this->assertSame( -15, Score_Composer::adjustment( 50, -20 ) );
		$this->assertSame( -6, Score_Composer::adjustment( 20, -20 ) );
		$this->assertSame( -8, Score_Composer::adjustment( 37, -15 ) );
		$this->assertSame( 0, Score_Composer::adjustment( 70, 0 ) );
		$this->assertSame( 0, Score_Composer::adjustment( 100, 30 ) );
		$this->assertSame( 0, Score_Composer::adjustment( 0, -20 ) );
	}

	public function test_final_score_never_reaches_the_ends_through_the_ai() {
		$r = $this->composer->compose( $this->rule( 90 ), $this->ai( 30 ), Score_Composer::AI_OK );
		$this->assertSame( 93, $r['score'] );
		$this->assertSame( 3, $r['ai_adjustment'] );
		$this->assertSame( 30, $r['ai_suggested'] );
		$this->assertSame( 90, $r['rule_score'] );
		$r = $this->composer->compose( $this->rule( 5 ), $this->ai( -20 ), Score_Composer::AI_OK );
		$this->assertSame( 3, $r['score'] );
		$this->assertSame( -2, $r['ai_adjustment'] );
		$this->assertSame( MT8\Monomi\Rule_Scorer::SCORING_VERSION, $r['scoring'] );
	}

	public function test_ai_correction_is_filterable() {
		add_filter(
			'monomi_ai_adjustment',
			static function ( $points, $rule_score, $suggested ) {
				return $suggested; // Back to adding the AI's value as is.
			},
			10,
			3
		);
		$r = $this->composer->compose( $this->rule( 90 ), $this->ai( 30 ), Score_Composer::AI_OK );
		remove_all_filters( 'monomi_ai_adjustment' );
		$this->assertSame( 100, $r['score'] );
	}

	public function test_blocker_overrides_level_and_holds() {
		$r = $this->composer->compose( $this->rule( 10, true ), null, Score_Composer::AI_NOT_CONFIGURED );
		$this->assertSame( 'blocker', $r['level'] );
		$this->assertSame( Score_Composer::ACTION_HOLD, $r['recommendation'] );
	}

	public function test_ai_error_falls_back_to_rule_score() {
		$r = $this->composer->compose( $this->rule( 42 ), new WP_Error( 'x', 'timeout' ), Score_Composer::AI_OK );
		$this->assertSame( 42, $r['score'] );
		$this->assertSame( Score_Composer::AI_ERROR, $r['ai_status'] );
		$this->assertSame( 'The AI provider returned an error. (code x)', $r['ai_error'] );
		$this->assertSame( 'x', $r['ai_error_code'] );
		$this->assertNull( $r['ai_error_http'] );
		$this->assertNull( $r['ai'] );
		$this->assertSame( 'medium', $r['level'] );
	}

	public function test_ai_error_keeps_only_a_fixed_message_code_and_status() {
		$error = new WP_Error( 'Provider_Error <b>', 'Request to https://example.test/v1?key=abc123 failed: {"detail":"x"}', array( 'status' => 401 ) );
		$r     = $this->composer->compose( $this->rule( 42 ), $error, Score_Composer::AI_OK );
		$this->assertSame( 'The AI provider returned an error. (code provider_errorb, HTTP 401)', $r['ai_error'] );
		$this->assertSame( 'provider_errorb', $r['ai_error_code'] );
		$this->assertSame( 401, $r['ai_error_http'] );
		$this->assertStringNotContainsString( 'abc123', serialize( $r ) );

		// Monomi's own errors keep their fixed message; a status outside 100–599 is dropped.
		$r = $this->composer->compose( $this->rule( 42 ), new WP_Error( 'monomi_ai_invalid_json', 'anything', array( 'status' => 9999 ) ), Score_Composer::AI_OK );
		$this->assertSame( 'The AI response was not valid JSON. (code monomi_ai_invalid_json)', $r['ai_error'] );
		$this->assertNull( $r['ai_error_http'] );

		$this->assertSame( 'unknown', Score_Composer::ai_error_text( '' )['code'] );
	}

	private function evidence_rule( $score, $source, $points = 10 ) {
		$rule            = $this->rule( $score );
		$rule['signals'] = array(
			array(
				'id'     => 'some_signal',
				'points' => $points,
				'source' => $source,
			),
		);
		return $rule;
	}

	public function test_ai_does_not_lower_a_result_with_site_evidence() {
		foreach ( array( 'templates', 'code' ) as $source ) {
			$r = $this->composer->compose( $this->evidence_rule( 50, $source ), $this->ai( -20 ), Score_Composer::AI_OK );
			$this->assertSame( 0, $r['ai_adjustment'], $source );
			$this->assertSame( -20, $r['ai_suggested'], $source );
			$this->assertTrue( $r['ai_held'], $source );
			$this->assertSame( 50, $r['score'], $source );
		}
	}

	public function test_ai_can_still_raise_a_result_with_site_evidence() {
		$r = $this->composer->compose( $this->evidence_rule( 50, 'code' ), $this->ai( 30 ), Score_Composer::AI_OK );
		$this->assertSame( 15, $r['ai_adjustment'] );
		$this->assertFalse( $r['ai_held'] );
	}

	public function test_ai_lowers_as_before_without_site_evidence() {
		// No evidence signal, a forum signal, an update signal, or evidence that added no points.
		$rules = array(
			$this->rule( 50 ),
			$this->evidence_rule( 50, 'forum' ),
			$this->evidence_rule( 50, 'update' ),
			$this->evidence_rule( 50, 'code', 0 ),
			$this->evidence_rule( 50, 'templates', -5 ),
		);
		foreach ( $rules as $i => $rule ) {
			$r = $this->composer->compose( $rule, $this->ai( -20 ), Score_Composer::AI_OK );
			$this->assertSame( -15, $r['ai_adjustment'], (string) $i );
			$this->assertFalse( $r['ai_held'], (string) $i );
		}
	}

	public function test_confidence_never_above_low_without_changelog() {
		$r = $this->composer->compose( $this->rule( 10, false, 'low' ), $this->ai( 0, 'high' ), Score_Composer::AI_OK );
		$this->assertSame( 'low', $r['confidence'] );
		$r = $this->composer->compose( $this->rule( 10 ), $this->ai( 0, 'high' ), Score_Composer::AI_OK );
		$this->assertSame( 'high', $r['confidence'] );
	}

	public function test_recommendations() {
		$this->assertSame( Score_Composer::ACTION_UPDATE, $this->composer->recommendation( 'low', 'high', false ) );
		$this->assertSame( Score_Composer::ACTION_BACKUP, $this->composer->recommendation( 'low', 'low', false ) );
		$this->assertSame( Score_Composer::ACTION_BACKUP, $this->composer->recommendation( 'low', 'high', true ) );
		$this->assertSame( Score_Composer::ACTION_BACKUP, $this->composer->recommendation( 'medium', 'high', false ) );
		$this->assertSame( Score_Composer::ACTION_STAGING, $this->composer->recommendation( 'high', 'high', false ) );
	}

	public function test_thresholds_are_filterable() {
		add_filter(
			'monomi_level_thresholds',
			static function () {
				return array( 'medium' => 10, 'high' => 20 );
			}
		);
		$this->assertSame( 'high', $this->composer->level( 25 ) );
	}

	public function test_removed_code_in_use_means_staging_and_floor_applies() {
		$rule                     = $this->rule( 10 );
		$rule['signals']          = array( array( 'id' => 'code_removed_used', 'points' => 25 ) );
		$rule['confidence_floor'] = 'high';
		$r                        = $this->composer->compose( $rule, $this->ai( 0, 'low' ), Score_Composer::AI_OK );
		$this->assertSame( 'low', $r['level'] );
		$this->assertSame( Score_Composer::ACTION_STAGING, $r['recommendation'] );
		$this->assertSame( 'high', $r['confidence'], 'The AI cannot lower confidence below the code diff floor.' );

		$rule['signals'] = array();
		$r               = $this->composer->compose( $rule, $this->ai( 0, 'low' ), Score_Composer::AI_OK );
		$this->assertSame( Score_Composer::ACTION_UPDATE, $r['recommendation'] );
	}
}

