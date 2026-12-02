<?php
// Installed version 1.0.0 of the fixture library.
define( 'MFL_LEGACY', 1 );

function mfl_old_api( $value ) {
	return $value;
}

function mfl_total( $amount ) {
	return $amount;
}

function mfl_guarded() {
	return 1;
}

function mfl_callback() {
	return 1;
}

function mfl_moved() {
	return 1;
}

function mfl_render() {
	do_action( 'mfl_before' );
	do_action( 'mfl_kept' );
	// Fired here in 1.0.0 only, but not this plugin's own hooks: core fires the_title, the add-on fires mfl_shared.
	apply_filters( 'the_title', 'x', 0 );
	do_action( 'mfl_shared' );
	return apply_filters( 'mfl_dynamic_' . 'x', '' );
}

add_shortcode( 'mfl_box', 'mfl_render' );
