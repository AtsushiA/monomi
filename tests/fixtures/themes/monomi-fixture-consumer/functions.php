<?php
// Uses the fixture library. Wrapped in a function that is never called: Monomi only reads it.
function monomi_consumer_demo() {
	$value = mfl_old_api( 'MONOMI_CODE_MARKER' );
	$cart  = MFL_Cart::make();
	if ( function_exists( 'mfl_guarded' ) ) {
		mfl_guarded();
	}
	add_action( 'mfl_before', 'monomi_consumer_demo' );
	mfl_total( 1 );
	mfl_total( 1, 'JPY' );
	mfl_moved();
	mfl_unchanged();
	do_action( 'mfl_kept' );
	add_filter( 'the_title', 'monomi_consumer_demo' );
	add_action( 'mfl_shared', 'monomi_consumer_demo' );
	return array( $value, $cart, MFL_Cart::class );
}
