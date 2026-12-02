<?php
// New version 2.0.0: mfl_old_api, mfl_guarded, mfl_callback, MFL_LEGACY, the mfl_before hook,
// the mfl_box shortcode, the MFL_Cart class and the mfl/box block are removed;
// mfl_total needs a second argument; mfl_moved moved to moved.php. MONOMI_CODE_MARKER.

function mfl_total( $amount, $currency ) {
	return $amount . $currency;
}

function mfl_render() {
	do_action( 'mfl_kept' );
	return apply_filters( 'mfl_dynamic_' . 'x', '' );
}
