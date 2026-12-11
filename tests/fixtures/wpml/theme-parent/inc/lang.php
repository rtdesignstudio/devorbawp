<?php
// Fixture: a parent theme that uses the WPML globals.
function fixture_lang() {
	global $sitepress;
	if ( class_exists( 'SitePress' ) ) {
		return $sitepress->get_current_language();
	}
	return 'ro';
}
// Not matched: SitePressHelper, $sitepress_settings.
