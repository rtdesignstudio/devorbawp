<?php
// Fixture: a child theme that tests for WPML the old way.
add_action( 'init', 'fixture_init' );

function fixture_init() {
	if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
		do_action( 'fixture_multilingual' );
	}
}
