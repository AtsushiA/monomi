<?php
/**
 * Plugin Name: Monomi Fixture Addon
 * Version: 1.0.0
 * Requires Plugins: monomi-fixture-lib
 */

// Never run in tests: the file is only read by Monomi.
function mfa_setup() {
	add_action( 'admin_notices', 'mfl_callback' );
	do_action( 'mfl_shared' );
	return MFL_LEGACY;
}
