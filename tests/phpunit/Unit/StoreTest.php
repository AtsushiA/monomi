<?php
/**
 * Tests for Store settings.
 *
 * @package MT8\Monomi
 */

use PHPUnit\Framework\TestCase;
use MT8\Monomi\Store;

class StoreTest extends TestCase {

	public function test_new_settings_default_on() {
		$this->assertTrue( Store::DEFAULT_SETTINGS['check_templates'] );
		$this->assertTrue( Store::DEFAULT_SETTINGS['ai_send_templates'] );
		$this->assertFalse( Store::DEFAULT_SETTINGS['auto_analyze'], 'Automatic analysis stays off by default (decision 3).' );
	}

	public function test_missing_keys_keep_defaults_outside_the_form() {
		// Settings saved without the evidence keys.
		$s = Store::sanitize_settings(
			array(
				'auto_analyze'        => false,
				'auto_per_run'        => 3,
				'auto_per_day'        => 10,
				'send_active_plugins' => true,
			)
		);
		$this->assertTrue( $s['check_templates'] );
		$this->assertTrue( $s['ai_send_templates'] );
		$this->assertTrue( $s['send_active_plugins'] );
	}

	public function test_form_unchecked_boxes_are_off() {
		$s = Store::sanitize_settings(
			array(
				'_form'        => '1',
				'auto_per_run' => '50',
			)
		);
		$this->assertFalse( $s['check_templates'] );
		$this->assertFalse( $s['ai_send_templates'] );
		$this->assertFalse( $s['send_active_plugins'] );
		$this->assertSame( 20, $s['auto_per_run'] );
		$this->assertArrayNotHasKey( '_form', $s );
	}
}
