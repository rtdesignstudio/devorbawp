<?php
/**
 * Signed updates (DeVorba\Updater), ported from BiscuitWP's updater: the Ed25519-signed manifest
 * (signature, fields, expiry, anti-rollback, revoked versions, requirements), the package check
 * (prefix, sha256, signature), the WordPress filters (update_plugins_devorba.rt.md,
 * upgrader_pre_download, upgrader_source_selection), the cache and the saved state, the notices,
 * the channel and base constants and the placeholder-key guard. Every HTTP request is answered
 * by a pre_http_request filter: nothing leaves the machine. The keys are generated here and
 * reach the updater only through its @internal test seam (DEVORBA_TESTING).
 */

use DeVorba\Updater;

const DEVORBA_UPD_NOW = 1800000000;

/**
 * Throwaway key pairs: m (manifest), r (rescue), p (package), x (foreign). Secrets stay here.
 */
function devorba_upd_keys(): array {
	static $keys = null;
	if ( null === $keys ) {
		$keys = array();
		foreach ( array( 'm', 'r', 'p', 'x' ) as $k ) {
			$keys[ $k ] = sodium_crypto_sign_keypair();
		}
	}
	return $keys;
}

function devorba_upd_pk( string $which ): string {
	return base64_encode( sodium_crypto_sign_publickey( devorba_upd_keys()[ $which ] ) );
}

function devorba_upd_sign( string $data, string $which = 'm' ): string {
	return base64_encode( sodium_crypto_sign_detached( $data, sodium_crypto_sign_secretkey( devorba_upd_keys()[ $which ] ) ) );
}

function devorba_upd_iso( int $ts ): string {
	return gmdate( 'Y-m-d\TH:i:s\Z', $ts );
}

/**
 * A manifest (JSON) with the given fields replaced (null removes a field).
 */
function devorba_upd_manifest( array $over = array() ): string {
	$base = array(
		'format'       => 1,
		'slug'         => 'devorbawp',
		'channel'      => 'stable',
		'version'      => '1.0.0',
		'package'      => 'https://github.com/rtdesignstudio/devorbawp/releases/download/v1.0.0/devorbawp.zip',
		'sha256'       => str_repeat( 'a', 64 ),
		'signature'    => base64_encode( str_repeat( "\0", 64 ) ),
		'requires_wp'  => '6.5',
		'requires_php' => '7.4',
		'tested_wp'    => '7.1',
		'released'     => devorba_upd_iso( DEVORBA_UPD_NOW - 86400 ),
		'issued'       => devorba_upd_iso( DEVORBA_UPD_NOW - 86400 ),
		'expires'      => devorba_upd_iso( DEVORBA_UPD_NOW + 59 * 86400 ),
		'revoked'      => array(),
		'notes'        => array(
			array(
				'version' => '1.0.0',
				'date'    => '2027-03-01',
				'items'   => array( 'First item' ),
			),
		),
	);
	foreach ( $over as $k => $v ) {
		if ( null === $v ) {
			unset( $base[ $k ] );
		} else {
			$base[ $k ] = $v;
		}
	}
	return (string) json_encode( $base, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
}

function devorba_upd_env( array $over = array() ): array {
	return array_merge(
		array(
			'version'     => '0.9.0',
			'php'         => '8.1.0',
			'wp'          => '6.8',
			'now'         => DEVORBA_UPD_NOW,
			'issued_seen' => 0,
		),
		$over
	);
}

function devorba_upd_eval( string $json, string $signer = 'm', array $env = array(), string $channel = 'stable' ): array {
	return Updater::evaluate_manifest( $json, devorba_upd_sign( $json, $signer ), $channel, devorba_upd_env( $env ), array( devorba_upd_pk( 'm' ), devorba_upd_pk( 'r' ) ) );
}

/**
 * The seam the integration tests run with: the throwaway keys and a fixed "now".
 */
function devorba_upd_seam( array $extra = array() ): array {
	return $extra + array(
		'manifest_keys' => array( devorba_upd_pk( 'm' ), devorba_upd_pk( 'r' ) ),
		'package_keys'  => array( devorba_upd_pk( 'p' ), devorba_upd_pk( 'r' ) ),
		'now'           => DEVORBA_UPD_NOW,
		'version'       => '0.9.0',
	);
}

/**
 * Run $fn with the seam set, the update state cleared and HTTP answered by $handler; the seam is
 * always reset afterwards (it is static and would leak into later tests).
 *
 * @param callable|null $handler fn( string $url, array $args ): array|WP_Error; null = offline.
 */
function devorba_upd_case( array $seam, ?callable $handler, callable $fn ): void {
	$GLOBALS['devorba_upd_calls'] = array();
	foreach ( array( Updater::ISSUED_OPTION, Updater::STATE_OPTION ) as $option ) {
		delete_site_option( $option );
	}
	delete_site_transient( Updater::cache_key() );
	$handler = $handler ?? static function () {
		return new WP_Error( 'http_request_failed', 'offline' );
	};
	$filter  = static function ( $pre, $args, $url ) use ( $handler ) {
		$GLOBALS['devorba_upd_calls'][] = array( 'url' => $url, 'args' => $args );
		return $handler( $url, $args );
	};
	add_filter( 'pre_http_request', $filter, 1, 3 );
	Updater::$test_seam = $seam;
	try {
		$fn();
	} finally {
		Updater::$test_seam = array();
		remove_filter( 'pre_http_request', $filter, 1 );
	}
}

function devorba_upd_ok( string $body ): array {
	return array(
		'headers'  => array(),
		'body'     => $body,
		'response' => array( 'code' => 200, 'message' => 'OK' ),
		'cookies'  => array(),
		'filename' => null,
	);
}

/**
 * A handler serving the given manifest (signed by $signer) for $channel; 404 for anything else.
 */
function devorba_upd_serve( string $json, string $channel = 'stable', string $signer = 'm' ): callable {
	return static function ( $url ) use ( $json, $channel, $signer ) {
		if ( 'https://devorba.rt.md/manifest-' . $channel . '.json' === $url ) {
			return devorba_upd_ok( $json );
		}
		if ( 'https://devorba.rt.md/manifest-' . $channel . '.json.sig' === $url ) {
			return devorba_upd_ok( devorba_upd_sign( $json, $signer ) . "\n" );
		}
		return array(
			'headers'  => array(),
			'body'     => '',
			'response' => array( 'code' => 404, 'message' => 'Not Found' ),
			'cookies'  => array(),
			'filename' => null,
		);
	};
}

/**
 * A signed manifest put straight into the update cache.
 */
function devorba_upd_cache( array $over = array(), string $signer = 'm', string $channel = 'stable' ): string {
	$json = devorba_upd_manifest( array_merge( array( 'channel' => $channel ), $over ) );
	set_site_transient(
		Updater::cache_key(),
		array(
			'channel' => $channel,
			'json'    => $json,
			'sig'     => devorba_upd_sign( $json, $signer ),
		),
		21600
	);
	return $json;
}

function devorba_upd_urls(): array {
	return array_column( $GLOBALS['devorba_upd_calls'], 'url' );
}

// ---------------------------------------------------------------------------
// Constants and the placeholder-key guard.
// ---------------------------------------------------------------------------

function test_updater_constants() {
	devorba_assert_eq( Updater::SLUG, 'devorbawp', 'slug' );
	devorba_assert_eq( Updater::BASE, 'https://devorba.rt.md/', 'BASE is the static manifest host' );
	devorba_assert_eq( Updater::PACKAGE_PREFIX, 'https://github.com/rtdesignstudio/devorbawp/releases/download/', 'PACKAGE_PREFIX is the public GitHub releases path' );
	devorba_assert_eq( Updater::EXPIRY_DAYS, 60, 'EXPIRY_DAYS = 60' );
	devorba_assert_eq( Updater::MAX_MANIFEST, 65536, 'MAX_MANIFEST = 64 KB' );
	devorba_assert_eq( Updater::SECURITY_URL, 'https://devorba.rt.md/securitate/', 'SECURITY_URL' );
	devorba_assert_eq( Updater::manifest_url( 'stable' ), 'https://devorba.rt.md/manifest-stable.json', 'manifest_url: stable' );
	devorba_assert_eq( Updater::manifest_url( 'beta' ), 'https://devorba.rt.md/manifest-beta.json', 'manifest_url: beta' );
	devorba_assert_eq( Updater::manifest_url( '../x' ), 'https://devorba.rt.md/manifest-stable.json', 'manifest_url: unknown channel -> stable' );
	devorba_assert_eq( Updater::cache_key(), 'devorba_update_manifest_' . md5( Updater::manifest_url( Updater::channel() ) ), 'cache key follows the manifest URL (host and channel)' );
	devorba_assert( strlen( Updater::cache_key() ) <= 167, 'cache key fits a site transient name' );
	$src = (string) file_get_contents( DEVORBA_PATH . 'includes/class-updater.php' );
	devorba_assert( false !== strpos( $src, "'update_plugins_devorba.rt.md'" ), 'register: update_plugins_devorba.rt.md filter' );
	devorba_assert( false === strpos( $src, 'wp_remote_get(' ) && substr_count( $src, 'wp_safe_remote_get(' ) >= 2, 'only wp_safe_remote_get, never wp_remote_get' );
	devorba_assert( false === strpos( $src, 'api.wordpress.org' ) && false === strpos( $src, 'downloads.wordpress.org' ), 'no wordpress.org lookup' );
	devorba_assert( false === strpos( $src, 'consent-manager-pro' ) && false === strpos( $src, 'biscuitwp' ), 'nothing of BiscuitWP left' );
	devorba_assert( has_filter( 'update_plugins_devorba.rt.md', array( Updater::class, 'update_check' ) ) !== false, 'update filter registered' );
	devorba_assert( has_filter( 'upgrader_pre_download', array( Updater::class, 'verified_download' ) ) !== false, 'download filter registered' );
	devorba_assert( false !== strpos( $src, "add_filter( 'upgrader_source_selection', array( __CLASS__, 'fix_source_dir' ), 10, 4 );" ), 'source dir filter registered' );
	// Language_Pack_Upgrader::bulk_upgrade() removes all of them; our download adds it back.
	remove_all_filters( 'upgrader_source_selection' );
	devorba_upd_case(
		devorba_upd_seam(),
		null,
		static function () {
			Updater::verified_download( false, Updater::PACKAGE_PREFIX . 'v1.0.0/devorbawp.zip', null, array() );
		}
	);
	devorba_assert( has_filter( 'upgrader_source_selection', array( Updater::class, 'fix_source_dir' ) ) !== false, 'our download puts the source dir filter back' );
	devorba_assert_eq( Updater::verified_download( 'x', 'https://example.com/x.zip', null, array() ), 'x', 'other packages: untouched' );
}

function test_updater_baked_keys_are_placeholders_until_the_release_keys_exist() {
	// The keys are generated by the maintainer (bin/keygen.sh) and pasted in before the first release.
	foreach ( array( Updater::SIGN_PUBLIC_KEY, Updater::MANIFEST_PUBLIC_KEY, Updater::RESCUE_PUBLIC_KEY ) as $key ) {
		$raw = base64_decode( $key, true );
		devorba_assert( '' === $key || ( false !== $raw && 32 === strlen( $raw ) ), 'baked key is a placeholder or a 32-byte key' );
	}
	if ( '' !== Updater::SIGN_PUBLIC_KEY ) {
		return; // Real keys: the guard is covered by the seam test below.
	}
	devorba_assert_eq( Updater::keys_configured(), false, 'placeholder keys: not configured' );
	devorba_upd_case(
		array(),
		null,
		static function () {
			$r = Updater::fetch_manifest( true );
			devorba_assert_eq( $r['status'], 'invalid', 'placeholder keys: no manifest' );
			devorba_assert_eq( $r['reason'], 'keys', 'placeholder keys: reason keys' );
			devorba_assert_eq( devorba_upd_urls(), array(), 'placeholder keys: no request at all' );
			devorba_assert_eq( Updater::update_check( false, array(), Updater::file(), array() ), false, 'placeholder keys: no update offered' );
			devorba_assert_eq( Updater::check_result( $r ), 'error-keys', 'placeholder keys: the check reports the missing keys' );
			devorba_assert_eq( get_site_option( Updater::STATE_OPTION, 'none' ), 'none', 'placeholder keys: no state saved (no notices)' );
			$signed = devorba_upd_manifest();
			devorba_assert_eq( Updater::evaluate_manifest( $signed, devorba_upd_sign( $signed ), 'stable', devorba_upd_env() )['status'], 'invalid', 'placeholder keys verify nothing' );
		}
	);
}

function test_updater_keys_configured_follows_the_keys() {
	devorba_upd_case(
		devorba_upd_seam(),
		null,
		static function () {
			devorba_assert_eq( Updater::keys_configured(), true, 'seam keys: configured' );
		}
	);
	devorba_upd_case(
		devorba_upd_seam( array( 'package_keys' => array( '', 'NOT_SET' ) ) ),
		null,
		static function () {
			devorba_assert_eq( Updater::keys_configured(), false, 'no usable package key: not configured' );
		}
	);
	devorba_upd_case(
		devorba_upd_seam( array( 'manifest_keys' => array( '' ) ) ),
		null,
		static function () {
			devorba_assert_eq( Updater::keys_configured(), false, 'no usable manifest key: not configured' );
		}
	);
}

// ---------------------------------------------------------------------------
// Manifest evaluation (pure).
// ---------------------------------------------------------------------------

function test_updater_manifest_signature() {
	$j = devorba_upd_manifest();
	$r = devorba_upd_eval( $j );
	devorba_assert_eq( $r['status'], 'ok', 'signed with M -> ok' );
	devorba_assert_eq( $r['offer'], true, '1.0.0 vs installed 0.9.0 -> offer' );
	devorba_assert( is_array( $r['manifest'] ) && '1.0.0' === $r['manifest']['version'], 'ok carries the manifest' );
	devorba_assert_eq( $r['issued'], DEVORBA_UPD_NOW - 86400, 'issued as a timestamp' );
	devorba_assert_eq( $r['revoked_installed'], false, 'installed not revoked' );
	devorba_assert_eq( $r['reason'], '', 'ok: no reason' );
	devorba_assert_eq( devorba_upd_eval( $j, 'r' )['status'], 'ok', 'signed with the rescue key -> ok' );
	$rx = devorba_upd_eval( $j, 'x' );
	devorba_assert_eq( $rx['status'], 'invalid', 'foreign key -> invalid' );
	devorba_assert_eq( $rx['reason'], 'invalid', 'foreign key -> reason invalid' );
	devorba_assert( false === $rx['offer'] && null === $rx['manifest'] && 0 === $rx['issued'] && false === $rx['revoked_installed'], 'invalid: nothing carried' );
	$keys = array( devorba_upd_pk( 'm' ) );
	devorba_assert_eq( Updater::evaluate_manifest( str_replace( '"1.0.0"', '"1.0.1"', $j ), devorba_upd_sign( $j ), 'stable', devorba_upd_env(), $keys )['status'], 'invalid', 'one byte changed -> invalid' );
	devorba_assert_eq( Updater::evaluate_manifest( $j, '', 'stable', devorba_upd_env(), $keys )['status'], 'invalid', 'missing signature -> invalid' );
	devorba_assert_eq( Updater::evaluate_manifest( $j, 'not base64 !!', 'stable', devorba_upd_env(), $keys )['status'], 'invalid', 'garbage signature -> invalid' );
	$big = devorba_upd_manifest( array( 'notes' => array( array( 'version' => '1.0.0', 'items' => array( str_repeat( 'x', 70000 ) ) ) ) ) );
	devorba_assert_eq( devorba_upd_eval( $big )['status'], 'invalid', 'over 64 KB -> invalid even if signed' );
	devorba_assert_eq( devorba_upd_eval( 'not json' )['status'], 'invalid', 'signed non-JSON -> invalid' );
}

function test_updater_manifest_fields() {
	$cases = array(
		'format 2'          => array( 'format' => 2 ),
		'no format'         => array( 'format' => null ),
		'wrong slug'        => array( 'slug' => 'other-plugin' ),
		'beta on stable'    => array( 'channel' => 'beta' ),
		'foreign package'   => array( 'package' => 'https://github.com/evil/devorbawp/releases/download/v1.0.0/devorbawp.zip' ),
		'http package'      => array( 'package' => 'http://github.com/rtdesignstudio/devorbawp/releases/download/v1.0.0/devorbawp.zip' ),
		'BiscuitWP package' => array( 'package' => 'https://github.com/rtdesignstudio/biscuitwp/releases/download/v1.0.0/devorbawp.zip' ),
		'bad sha256'        => array( 'sha256' => 'abc' ),
		'empty version'     => array( 'version' => '' ),
		'no signature'      => array( 'signature' => '' ),
		'bad issued'        => array( 'issued' => 'yesterday-ish' ),
		'bad expires'       => array( 'expires' => 'now' ),
		'revoked not list'  => array( 'revoked' => '0.9.0' ),
		'impossible date'   => array( 'issued' => '2027-02-30T00:00:00Z' ),
		'hour 24'           => array( 'expires' => '2027-01-01T24:00:00Z' ),
		'package of 0.9.0'  => array( 'package' => 'https://github.com/rtdesignstudio/devorbawp/releases/download/v0.9.0/devorbawp.zip' ),
		'package no tag'    => array( 'package' => 'https://github.com/rtdesignstudio/devorbawp/releases/download/devorbawp.zip' ),
		'tag prefix only'   => array( 'package' => 'https://github.com/rtdesignstudio/devorbawp/releases/download/v1.0.0.1/devorbawp.zip' ),
		'requires_wp text'  => array( 'requires_wp' => '6.5<b>' ),
		'requires_php long' => array( 'requires_php' => '7.4.0.1' ),
		'tested_wp array'   => array( 'tested_wp' => array( '7.1' ) ),
		'tested_wp beta'    => array( 'tested_wp' => '7.1-beta' ),
	);
	foreach ( $cases as $what => $over ) {
		devorba_assert_eq( devorba_upd_eval( devorba_upd_manifest( $over ) )['status'], 'invalid', "$what -> invalid" );
	}
	devorba_assert_eq( devorba_upd_eval( devorba_upd_manifest( array( 'channel' => 'beta' ) ), 'm', array(), 'beta' )['status'], 'ok', 'beta manifest on beta -> ok' );
	devorba_assert_eq( devorba_upd_eval( devorba_upd_manifest( array( 'tested_wp' => '7', 'requires_wp' => '6.5.1', 'requires_php' => '7.4' ) ) )['status'], 'ok', 'version fields X, X.Y, X.Y.Z -> ok' );
	devorba_assert_eq( devorba_upd_eval( devorba_upd_manifest( array( 'tested_wp' => null ) ) )['status'], 'ok', 'version fields optional' );
}

function test_updater_package_urls() {
	$pre = Updater::PACKAGE_PREFIX;
	devorba_assert( Updater::is_package_url( $pre . 'v1.1.0/devorbawp.zip' ), 'normal asset URL accepted' );
	devorba_assert_eq( devorba_upd_eval( devorba_upd_manifest( array( 'version' => '1.1.0', 'package' => $pre . 'v1.1.0/devorbawp.zip' ) ) )['status'], 'ok', 'manifest with a normal package URL -> ok' );
	$bad = array(
		'..'           => $pre . 'v1.0.0/../../x.zip',
		'?'            => $pre . 'v1.0.0/x.zip?a=1',
		'#'            => $pre . 'v1.0.0/x.zip#frag',
		'backslash'    => $pre . 'v1.0.0\\x.zip',
		'space'        => $pre . 'v1.0.0/x y.zip',
		'newline'      => $pre . "v1.0.0/x.zip\n",
		'tab'          => $pre . "v1.0.0/\tx.zip",
		'%2e%2e'       => $pre . '%2e%2e/%2e%2e/%2e%2e/%2e%2e/evil/repo/releases/download/v1/x.zip',
		'%'            => $pre . 'v1.0.0/devorbawp%20.zip',
		'NUL'          => $pre . "v1.0.0/devorbawp.zip\x00",
		'DEL'          => $pre . "v1.0.0/devorbawp.zip\x7f",
		'other repo'   => 'https://github.com/rtdesignstudio/devorbawp-fork/releases/download/v1.0.0/devorbawp.zip',
		'name prefix'  => 'https://github.com/rtdesignstudio/devorbawpx/releases/download/v1.0.0/devorbawp.zip',
		'other host'   => 'https://github.com.evil.example/rtdesignstudio/devorbawp/releases/download/v1.0.0/devorbawp.zip',
		'case variant' => 'https://GitHub.com/rtdesignstudio/devorbawp/releases/download/v1.0.0/devorbawp.zip',
		'archive'      => 'https://github.com/rtdesignstudio/devorbawp/archive/v1.0.0.zip',
		'userinfo'     => 'https://github.com@evil.example/rtdesignstudio/devorbawp/releases/download/v1.0.0/devorbawp.zip',
	);
	foreach ( $bad as $what => $url ) {
		devorba_assert( ! Updater::is_package_url( $url ), "is_package_url: $what refused" );
		devorba_assert_eq( devorba_upd_eval( devorba_upd_manifest( array( 'package' => $url ) ) )['status'], 'invalid', "package URL ($what) -> invalid" );
	}
	devorba_assert( ! Updater::is_package_url( null ), 'is_package_url: null refused' );
}

function test_updater_manifest_rollback_expiry_and_window() {
	$j   = devorba_upd_manifest();
	$iss = DEVORBA_UPD_NOW - 86400;
	devorba_assert_eq( devorba_upd_eval( $j, 'm', array( 'issued_seen' => $iss + 1 ) )['status'], 'invalid', 'issued < issued_seen -> invalid (anti-rollback)' );
	devorba_assert_eq( devorba_upd_eval( $j, 'm', array( 'issued_seen' => $iss ) )['status'], 'ok', 'issued == issued_seen -> ok' );

	$je = devorba_upd_manifest( array( 'expires' => devorba_upd_iso( DEVORBA_UPD_NOW - 1 ) ) );
	$re = devorba_upd_eval( $je );
	devorba_assert_eq( $re['status'], 'expired', 'expires < now -> expired' );
	devorba_assert_eq( $re['reason'], 'expired', 'expired -> reason expired' );
	devorba_assert_eq( $re['offer'], false, 'expired -> no offer' );
	devorba_assert_eq( $re['issued'], $iss, 'expired -> issued kept (counter update)' );
	devorba_assert_eq( devorba_upd_eval( $je, 'm', array( 'issued_seen' => $iss + 1 ) )['status'], 'invalid', 'expired and rolled back -> invalid' );

	$ok_window = devorba_upd_manifest( array( 'issued' => devorba_upd_iso( $iss ), 'expires' => devorba_upd_iso( $iss + 60 * 86400 ) ) );
	devorba_assert_eq( devorba_upd_eval( $ok_window )['status'], 'ok', 'valid for exactly 60 days -> ok' );
	$long = devorba_upd_manifest( array( 'issued' => devorba_upd_iso( $iss ), 'expires' => devorba_upd_iso( $iss + 60 * 86400 + 1 ) ) );
	devorba_assert_eq( devorba_upd_eval( $long )['status'], 'invalid', 'valid for more than 60 days -> invalid' );
	$skew = devorba_upd_manifest( array( 'issued' => devorba_upd_iso( DEVORBA_UPD_NOW + 300 ), 'expires' => devorba_upd_iso( DEVORBA_UPD_NOW + 300 + 59 * 86400 ) ) );
	devorba_assert_eq( devorba_upd_eval( $skew )['status'], 'ok', 'issued 300 s ahead (clock skew) -> ok' );
	$future = devorba_upd_manifest( array( 'issued' => devorba_upd_iso( DEVORBA_UPD_NOW + 301 ), 'expires' => devorba_upd_iso( DEVORBA_UPD_NOW + 301 + 59 * 86400 ) ) );
	devorba_assert_eq( devorba_upd_eval( $future )['status'], 'invalid', 'issued more than 300 s ahead -> invalid' );
}

function test_updater_manifest_revocation_and_requirements() {
	$rr = devorba_upd_eval( devorba_upd_manifest( array( 'revoked' => array( '0.9.0' ) ) ) );
	devorba_assert( 'ok' === $rr['status'] && true === $rr['revoked_installed'], 'installed version revoked -> revoked_installed' );
	$rre = devorba_upd_eval( devorba_upd_manifest( array( 'revoked' => array( '0.9.0' ), 'expires' => devorba_upd_iso( DEVORBA_UPD_NOW - 1 ) ) ) );
	devorba_assert( 'expired' === $rre['status'] && true === $rre['revoked_installed'], 'revoked list applies on an expired manifest too' );
	devorba_assert_eq( devorba_upd_eval( devorba_upd_manifest( array( 'revoked' => array( '1.0.0' ) ) ) )['offer'], false, 'manifest version revoked -> no offer' );
	devorba_assert_eq( devorba_upd_eval( devorba_upd_manifest( array( 'revoked' => array( '0.9.0' ) ) ), 'x' )['revoked_installed'], false, 'unsigned revoked list ignored' );

	$j = devorba_upd_manifest();
	devorba_assert_eq( devorba_upd_eval( $j, 'm', array( 'version' => '1.0.0' ) )['offer'], false, 'same version -> no offer' );
	devorba_assert_eq( devorba_upd_eval( $j, 'm', array( 'version' => '1.1.0' ) )['offer'], false, 'older manifest -> no offer' );
	devorba_assert_eq( devorba_upd_eval( $j, 'm', array( 'version' => '1.1.0' ) )['status'], 'ok', 'older manifest is still valid' );
	devorba_assert_eq( devorba_upd_eval( devorba_upd_manifest( array( 'requires_php' => '8.2' ) ) )['offer'], false, 'requires_php above the site -> no offer' );
	devorba_assert_eq( devorba_upd_eval( devorba_upd_manifest( array( 'requires_wp' => '6.9' ) ) )['offer'], false, 'requires_wp above the site -> no offer' );
	devorba_assert_eq( devorba_upd_eval( devorba_upd_manifest( array( 'requires_wp' => '6.8' ) ) )['offer'], true, 'requires_wp equal -> offer' );
	devorba_assert_eq( devorba_upd_eval( devorba_upd_manifest( array( 'requires_wp' => '9.9' ) ), 'm', array( 'wp' => '' ) )['offer'], true, 'unknown site WordPress -> requirement satisfied' );
	devorba_assert_eq( devorba_upd_eval( devorba_upd_manifest( array( 'requires_wp' => null, 'requires_php' => null ) ) )['offer'], true, 'no requirements -> offer' );
}

// ---------------------------------------------------------------------------
// Package verification (pure).
// ---------------------------------------------------------------------------

function test_updater_verify_package() {
	$file = wp_tempnam( 'devorba-pkg' );
	file_put_contents( $file, 'PK real package bytes' );
	$keys = array( devorba_upd_pk( 'p' ), devorba_upd_pk( 'r' ) );
	$m    = array(
		'sha256'    => hash( 'sha256', 'PK real package bytes' ),
		'signature' => devorba_upd_sign( 'PK real package bytes', 'p' ),
	);
	devorba_assert( Updater::verify_package( $file, $m, $keys ), 'sha256 + package signature -> true' );
	devorba_assert( Updater::verify_package( $file, array( 'sha256' => strtoupper( $m['sha256'] ) ) + $m, $keys ), 'uppercase sha256 accepted' );
	devorba_assert( ! Updater::verify_package( $file, array( 'sha256' => str_repeat( 'b', 64 ) ) + $m, $keys ), 'wrong sha256 -> false' );
	devorba_assert( ! Updater::verify_package( $file, array( 'signature' => devorba_upd_sign( 'PK real package bytes', 'x' ) ) + $m, $keys ), 'foreign signature -> false' );
	devorba_assert( ! Updater::verify_package( $file, array( 'signature' => devorba_upd_sign( 'PK real package bytes', 'm' ) ) + $m, $keys ), 'signed with the manifest key -> false (keys are not interchangeable)' );
	devorba_assert( Updater::verify_package( $file, array( 'signature' => devorba_upd_sign( 'PK real package bytes', 'r' ) ) + $m, $keys ), 'rescue signature -> true' );
	devorba_assert( ! Updater::verify_package( $file, array(), $keys ), 'empty manifest -> false' );
	devorba_assert( ! Updater::verify_package( $file . '-missing', $m, $keys ), 'missing file -> false' );
	devorba_assert( ! Updater::verify_package( $file, $m, array( '', 'NOT_SET' ) ), 'placeholder keys -> false, no exception' );
	file_put_contents( $file, 'PK real package bytes!' );
	devorba_assert( ! Updater::verify_package( $file, $m, $keys ), 'modified after signing -> false' );
	unlink( $file );

	devorba_assert_eq( Updater::verify_detached( 'data', devorba_upd_sign( 'data' ), array( 'NOT_SET', '', devorba_upd_pk( 'm' ) ) ), true, 'invalid keys skipped, a valid one verifies' );
	devorba_assert_eq( Updater::verify_detached( 'data', devorba_upd_sign( 'data' ), array() ), false, 'no keys -> false' );
}

// ---------------------------------------------------------------------------
// Channel and base.
// ---------------------------------------------------------------------------

function test_updater_channel_and_base() {
	devorba_assert_eq( Updater::channel_from( null ), 'stable', 'no constant -> stable' );
	devorba_assert_eq( Updater::channel_from( 'beta' ), 'beta', 'beta -> beta' );
	devorba_assert_eq( Updater::channel_from( 'BETA' ), 'stable', 'anything but beta -> stable' );
	devorba_assert_eq( Updater::channel_from( true ), 'stable', 'non-string -> stable' );
	devorba_assert_eq( Updater::channel(), defined( 'DEVORBA_UPDATE_CHANNEL' ) ? Updater::channel_from( DEVORBA_UPDATE_CHANNEL ) : 'stable', 'channel() reads DEVORBA_UPDATE_CHANNEL' );
	devorba_assert_eq( Updater::base( null ), 'https://devorba.rt.md/', 'no override -> BASE' );
	devorba_assert_eq( Updater::base( 'http://staging.example/' ), 'https://devorba.rt.md/', 'http override ignored' );
	devorba_assert_eq( Updater::base( '' ), 'https://devorba.rt.md/', 'empty override ignored' );
	devorba_assert_eq( Updater::base( array( 'https://x/' ) ), 'https://devorba.rt.md/', 'non-string override ignored' );
	devorba_assert_eq( Updater::base( ' https://staging.example/a// ' ), 'https://staging.example/a/', 'https override kept, one trailing slash' );
	devorba_assert_eq( Updater::base( 'HTTPS://staging.example' ), 'HTTPS://staging.example/', 'scheme case-insensitive' );
	$src = (string) file_get_contents( DEVORBA_PATH . 'includes/class-updater.php' );
	devorba_assert( false !== strpos( $src, "defined( 'DEVORBA_UPDATE_BASE' )" ) && false !== strpos( $src, "defined( 'DEVORBA_UPDATE_CHANNEL' )" ), 'constants DEVORBA_UPDATE_BASE and DEVORBA_UPDATE_CHANNEL read' );
	$args = Updater::request_args( 15 );
	devorba_assert_eq( $args['user-agent'], 'DeVorbaWP/' . DEVORBA_VERSION, 'anonymous user-agent' );
	devorba_assert_eq( $args['timeout'], 15, 'timeout passed through' );
	devorba_assert( false === strpos( serialize( $args ), (string) wp_parse_url( home_url(), PHP_URL_HOST ) ), 'nothing site-identifying in the request' );
}

// ---------------------------------------------------------------------------
// fetch_manifest: HTTP, cache, counter, state.
// ---------------------------------------------------------------------------

function test_updater_fetch_from_the_network() {
	$json = devorba_upd_manifest( array( 'revoked' => array( '0.9.0' ) ) );
	devorba_upd_case(
		devorba_upd_seam(),
		devorba_upd_serve( $json ),
		static function () {
			update_site_option( Updater::ISSUED_OPTION, array( 'beta' => 5, 'stable' => DEVORBA_UPD_NOW - 86400 - 10 ) );
			$r = Updater::fetch_manifest();
			devorba_assert_eq( $r['status'], 'ok', 'signed manifest from the network -> ok' );
			devorba_assert_eq( devorba_upd_urls(), array( 'https://devorba.rt.md/manifest-stable.json', 'https://devorba.rt.md/manifest-stable.json.sig' ), 'GET manifest + .sig, no query string' );
			foreach ( $GLOBALS['devorba_upd_calls'] as $c ) {
				devorba_assert_eq( $c['args']['limit_response_size'] ?? null, Updater::MAX_MANIFEST, 'limit_response_size on ' . basename( $c['url'] ) );
				devorba_assert_eq( $c['args']['user-agent'], 'DeVorbaWP/' . DEVORBA_VERSION, 'anonymous user-agent on ' . basename( $c['url'] ) );
				devorba_assert_eq( $c['args']['reject_unsafe_urls'] ?? null, true, 'safe request on ' . basename( $c['url'] ) );
			}
			devorba_assert_eq( get_site_option( Updater::ISSUED_OPTION ), array( 'beta' => 5, 'stable' => DEVORBA_UPD_NOW - 86400 ), 'counter raised for the channel only' );
			devorba_assert_eq( get_site_option( Updater::STATE_OPTION ), array( 'expired' => false, 'revoked_installed' => true, 'no_sodium' => false ), 'state saved (revoked_installed)' );
			$n = count( $GLOBALS['devorba_upd_calls'] );
			devorba_assert_eq( Updater::fetch_manifest()['status'], 'ok', 'second call from the cache' );
			devorba_assert_eq( count( $GLOBALS['devorba_upd_calls'] ), $n, 'cache hit -> no request' );
			Updater::fetch_manifest( true );
			devorba_assert_eq( count( $GLOBALS['devorba_upd_calls'] ), $n + 2, 'force bypasses the cache' );
			update_site_option( Updater::ISSUED_OPTION, array( 'stable' => DEVORBA_UPD_NOW ) );
			$r = Updater::fetch_manifest();
			devorba_assert_eq( $r['status'], 'invalid', 'cached manifest older than the counter -> invalid (cache never skips anti-rollback)' );
			devorba_assert_eq( get_site_option( Updater::ISSUED_OPTION ), array( 'stable' => DEVORBA_UPD_NOW ), 'rollback does not lower the counter' );
		}
	);
}

function test_updater_fetch_failures_are_cached_and_keep_the_state() {
	$flags = array( 'expired' => true, 'revoked_installed' => false, 'no_sodium' => false );
	devorba_upd_case(
		devorba_upd_seam(),
		null,
		static function () use ( $flags ) {
			update_site_option( Updater::STATE_OPTION, $flags );
			$r = Updater::fetch_manifest();
			devorba_assert_eq( $r['status'], 'invalid', 'offline -> invalid' );
			devorba_assert_eq( $r['reason'], 'network', 'offline -> reason network' );
			devorba_assert_eq( get_site_option( Updater::STATE_OPTION ), $flags, 'offline keeps the state' );
			$cached = get_site_transient( Updater::cache_key() );
			devorba_assert( is_array( $cached ) && ! empty( $cached['fail'] ), 'failure cached' );
			$n = count( $GLOBALS['devorba_upd_calls'] );
			devorba_assert_eq( Updater::fetch_manifest()['reason'], 'network', 'cached failure keeps its reason' );
			devorba_assert_eq( count( $GLOBALS['devorba_upd_calls'] ), $n, 'cached failure -> no request' );
		}
	);
	devorba_upd_case(
		devorba_upd_seam(),
		devorba_upd_serve( devorba_upd_manifest(), 'stable', 'x' ),
		static function () {
			$r = Updater::fetch_manifest();
			devorba_assert_eq( $r['reason'], 'invalid', 'foreign signature from the network -> reason invalid' );
			devorba_assert_eq( get_site_option( Updater::ISSUED_OPTION, 'none' ), 'none', 'invalid manifest leaves the counter alone' );
			devorba_assert_eq( Updater::fetch_manifest()['reason'], 'invalid', 'cached invalid keeps its reason' );
		}
	);
	devorba_upd_case(
		devorba_upd_seam(),
		static function () {
			return devorba_upd_ok( str_repeat( 'x', Updater::MAX_MANIFEST ) );
		},
		static function () {
			devorba_assert_eq( Updater::fetch_manifest()['reason'], 'network', 'body at MAX_MANIFEST (truncated) -> unavailable' );
		}
	);
	devorba_upd_case(
		devorba_upd_seam(),
		null,
		static function () {
			set_site_transient( Updater::cache_key(), array( 'channel' => 'beta', 'json' => 'x', 'sig' => 'y' ), 21600 );
			Updater::fetch_manifest();
			devorba_assert_eq( devorba_upd_urls(), array( 'https://devorba.rt.md/manifest-stable.json' ), 'cache of another channel -> refetched' );
		}
	);
}

function test_updater_fetch_expired_and_no_sodium() {
	devorba_upd_case(
		devorba_upd_seam(),
		null,
		static function () {
			devorba_upd_cache( array( 'expires' => devorba_upd_iso( DEVORBA_UPD_NOW - 1 ) ) );
			$r = Updater::fetch_manifest();
			devorba_assert_eq( $r['status'], 'expired', 'expired manifest -> expired' );
			devorba_assert_eq( get_site_option( Updater::STATE_OPTION ), array( 'expired' => true, 'revoked_installed' => false, 'no_sodium' => false ), 'state expired' );
			devorba_assert_eq( get_site_option( Updater::ISSUED_OPTION ), array( 'stable' => DEVORBA_UPD_NOW - 86400 ), 'expired but signed: counter updated' );
			devorba_assert_eq( Updater::check_result( $r ), 'error-expired', 'check reports expired' );
		}
	);
	devorba_upd_case(
		devorba_upd_seam( array( 'sodium' => false ) ),
		null,
		static function () {
			update_site_option( Updater::STATE_OPTION, array( 'expired' => true, 'revoked_installed' => true, 'no_sodium' => false ) );
			$r = Updater::fetch_manifest();
			devorba_assert_eq( $r['reason'], 'sodium', 'no sodium -> reason sodium' );
			devorba_assert_eq( get_site_option( Updater::STATE_OPTION ), array( 'expired' => true, 'revoked_installed' => true, 'no_sodium' => true ), 'no sodium saved, other flags kept' );
			devorba_assert_eq( devorba_upd_urls(), array(), 'no sodium -> no request' );
		}
	);
}

function test_updater_silent_freeze_turns_expired_on() {
	$flags = array( 'expired' => false, 'revoked_installed' => true, 'no_sodium' => false );
	$expd  = array( 'expired' => true, 'revoked_installed' => true, 'no_sodium' => false );
	foreach ( array( 61 => $expd, 10 => $flags, 60 => $flags ) as $days => $want ) {
		devorba_upd_case(
			devorba_upd_seam(),
			null,
			static function () use ( $days, $want, $flags ) {
				update_site_option( Updater::ISSUED_OPTION, array( 'stable' => DEVORBA_UPD_NOW - $days * 86400, 'beta' => DEVORBA_UPD_NOW ) );
				update_site_option( Updater::STATE_OPTION, $flags );
				Updater::fetch_manifest();
				devorba_assert_eq( get_site_option( Updater::STATE_OPTION ), $want, "freeze: last manifest $days days ago + offline" );
			}
		);
	}
	devorba_upd_case(
		devorba_upd_seam(),
		null,
		static function () use ( $expd ) {
			update_site_option( Updater::ISSUED_OPTION, array( 'stable' => DEVORBA_UPD_NOW - 61 * 86400 ) );
			update_site_option( Updater::STATE_OPTION, $expd );
			devorba_upd_cache();
			devorba_assert_eq( Updater::fetch_manifest()['status'], 'ok', 'fresh manifest -> ok' );
			devorba_assert_eq( get_site_option( Updater::STATE_OPTION ), array( 'expired' => false, 'revoked_installed' => false, 'no_sodium' => false ), 'fresh verified manifest clears expired' );
		}
	);
}

// ---------------------------------------------------------------------------
// check_result and update_check.
// ---------------------------------------------------------------------------

function test_updater_check_result() {
	devorba_assert_eq( Updater::check_result( array( 'status' => 'ok', 'offer' => true, 'manifest' => array( 'version' => '1.2.3' ) ) ), '1.2.3', 'offer -> the version' );
	devorba_assert_eq( Updater::check_result( array( 'status' => 'ok', 'offer' => false, 'manifest' => array( 'version' => '0.1' ) ) ), 'latest', 'no offer -> latest' );
	devorba_assert_eq( Updater::check_result( array( 'status' => 'expired', 'reason' => 'expired' ) ), 'error-expired', 'expired' );
	devorba_assert_eq( Updater::check_result( array( 'status' => 'invalid', 'reason' => 'network' ) ), 'error-network', 'network' );
	devorba_assert_eq( Updater::check_result( array( 'status' => 'invalid', 'reason' => 'weird"><x' ) ), 'error-invalid', 'unknown reason -> invalid' );
	devorba_assert_eq( Updater::check_result( array() ), 'error-invalid', 'malformed -> invalid' );
}

function test_updater_update_check() {
	devorba_upd_case(
		devorba_upd_seam(),
		null,
		static function () {
			devorba_upd_cache();
			$sentinel = array( 'version' => '9.9.9' );
			devorba_assert_eq( Updater::update_check( $sentinel, array(), 'other/other.php', array() ), $sentinel, 'other plugin untouched' );
			$u = Updater::update_check( false, array(), Updater::file(), array() );
			devorba_assert( is_array( $u ), 'offer -> array' );
			devorba_assert_eq( $u['version'], '1.0.0', 'version' );
			devorba_assert_eq( $u['package'], Updater::PACKAGE_PREFIX . 'v1.0.0/devorbawp.zip', 'package' );
			devorba_assert_eq( $u['slug'], 'devorbawp', 'slug' );
			devorba_assert_eq( $u['id'], 'devorba.rt.md/devorbawp', 'id' );
			devorba_assert_eq( $u['url'], 'https://devorba.rt.md/', 'url' );
			devorba_assert_eq( $u['tested'], '7.1', 'tested' );
			devorba_assert_eq( $u['requires'], '6.5', 'requires' );
			devorba_assert_eq( $u['requires_php'], '7.4', 'requires_php' );
			devorba_assert_eq( Updater::file(), plugin_basename( DEVORBA_FILE ), 'file() is the plugin basename' );
		}
	);
	foreach ( array(
		'no offer'   => array( 'version' => '0.9.0', 'package' => Updater::PACKAGE_PREFIX . 'v0.9.0/devorbawp.zip' ),
		'revoked'    => array( 'revoked' => array( '1.0.0' ) ),
		'needs PHP'  => array( 'requires_php' => '99.0' ),
	) as $what => $over ) {
		devorba_upd_case(
			devorba_upd_seam(),
			null,
			static function () use ( $what, $over ) {
				devorba_upd_cache( $over );
				$u = Updater::update_check( false, array(), Updater::file(), array() );
				devorba_assert( is_array( $u ) && '0.9.0' === $u['version'] && '' === $u['package'], "$what -> installed version, no package (no_update entry)" );
			}
		);
	}
	devorba_upd_case(
		devorba_upd_seam(),
		null,
		static function () {
			devorba_upd_cache( array(), 'x' );
			devorba_assert_eq( Updater::update_check( false, array(), Updater::file(), array() ), false, 'invalid manifest -> false' );
			devorba_upd_cache( array( 'expires' => devorba_upd_iso( DEVORBA_UPD_NOW - 1 ) ) );
			devorba_assert_eq( Updater::update_check( false, array(), Updater::file(), array() ), false, 'expired manifest -> false' );
		}
	);
}

function test_updater_wp_update_plugins_offers_the_signed_version() {
	if ( ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	$json    = devorba_upd_manifest();
	$serve   = devorba_upd_serve( $json );
	$handler = static function ( $url, $args ) use ( $serve ) {
		if ( false !== strpos( $url, 'api.wordpress.org' ) ) {
			return devorba_upd_ok( '{"plugins":[],"translations":[],"no_update":[]}' );
		}
		return $serve( $url, $args );
	};
	devorba_upd_case(
		devorba_upd_seam(),
		$handler,
		static function () {
			$saved = get_site_transient( 'update_plugins' );
			delete_site_transient( 'update_plugins' );
			wp_update_plugins();
			$t    = get_site_transient( 'update_plugins' );
			$file = plugin_basename( DEVORBA_FILE );
			devorba_assert( is_object( $t ) && isset( $t->response[ $file ] ), 'core files the update under the plugin' );
			devorba_assert_eq( $t->response[ $file ]->new_version ?? '', '1.0.0', 'new version from the manifest' );
			devorba_assert_eq( $t->response[ $file ]->package ?? '', Updater::PACKAGE_PREFIX . 'v1.0.0/devorbawp.zip', 'package from the manifest' );
			$ours = array_filter(
				devorba_upd_urls(),
				static function ( $u ) {
					return false !== strpos( $u, 'devorba.rt.md' );
				}
			);
			devorba_assert_eq( array_values( $ours ), array( 'https://devorba.rt.md/manifest-stable.json', 'https://devorba.rt.md/manifest-stable.json.sig' ), 'only the manifest and its signature asked' );
			set_site_transient( 'update_plugins', $saved );
		}
	);
}

// ---------------------------------------------------------------------------
// The download: fail closed for our package.
// ---------------------------------------------------------------------------

function test_updater_verified_download() {
	if ( ! function_exists( 'wp_tempnam' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	$bytes   = 'PK good zip';
	$handler = static function ( $url, $args ) use ( &$bytes ) {
		if ( ! empty( $args['stream'] ) && ! empty( $args['filename'] ) ) {
			file_put_contents( $args['filename'], $bytes );
		}
		return devorba_upd_ok( '' );
	};
	devorba_upd_case(
		devorba_upd_seam(),
		$handler,
		static function () use ( &$bytes ) {
			devorba_upd_cache(
				array(
					'sha256'    => hash( 'sha256', 'PK good zip' ),
					'signature' => devorba_upd_sign( 'PK good zip', 'p' ),
				)
			);
			$url = Updater::PACKAGE_PREFIX . 'v1.0.0/devorbawp.zip';
			devorba_assert_eq( Updater::verified_download( false, 'https://downloads.wordpress.org/plugin/akismet.zip', null, array( 'plugin' => 'akismet/akismet.php' ) ), false, 'other package untouched' );
			devorba_assert_eq( Updater::verified_download( '/tmp/other.zip', 'https://example.com/x.zip', null, array() ), '/tmp/other.zip', 'other reply untouched' );
			$e = Updater::verified_download( false, Updater::PACKAGE_PREFIX . 'v0.0.1/devorbawp.zip', null, array() );
			devorba_assert( is_wp_error( $e ), 'our prefix but not the manifest package -> refused' );
			devorba_assert( false !== strpos( $e->get_error_message(), 'Check for updates' ), 'refusal names Check for updates' );
			devorba_assert( is_wp_error( Updater::verified_download( false, 'https://evil.example/devorbawp.zip', null, array( 'plugin' => Updater::file() ) ) ), 'our plugin with a foreign URL -> refused' );
			devorba_assert( is_wp_error( Updater::verified_download( '/tmp/x.zip', Updater::PACKAGE_PREFIX . 'v0.0.1/x.zip', null, array() ) ), 'our prefix with a reply already set -> still refused' );
			devorba_assert_eq( devorba_upd_urls(), array(), 'refused packages are never downloaded' );

			$ok = Updater::verified_download( false, $url, null, array( 'plugin' => Updater::file() ) );
			devorba_assert( is_string( $ok ) && is_file( $ok ) && 'PK good zip' === file_get_contents( $ok ), 'verified package -> temp file' );
			$dl = end( $GLOBALS['devorba_upd_calls'] );
			devorba_assert_eq( $dl['url'], $url, 'downloads exactly the manifest package' );
			devorba_assert_eq( $dl['args']['limit_response_size'] ?? null, Updater::MAX_DOWNLOAD, 'download size capped' );
			devorba_assert( ! empty( $dl['args']['stream'] ), 'streamed to a file' );
			if ( is_string( $ok ) && is_file( $ok ) ) {
				unlink( $ok );
			}
			$bytes = 'PK tampered zip';
			$bad   = Updater::verified_download( false, $url, null, array() );
			devorba_assert( is_wp_error( $bad ), 'tampered package -> refused' );
			$dl = end( $GLOBALS['devorba_upd_calls'] );
			devorba_assert( ! file_exists( $dl['args']['filename'] ), 'tampered package deleted' );
		}
	);
	devorba_upd_case(
		devorba_upd_seam(),
		$handler,
		static function () {
			devorba_upd_cache( array( 'expires' => devorba_upd_iso( DEVORBA_UPD_NOW - 1 ) ) );
			devorba_assert( is_wp_error( Updater::verified_download( false, Updater::PACKAGE_PREFIX . 'v1.0.0/devorbawp.zip', null, array() ) ), 'expired manifest -> refused' );
		}
	);
}

// ---------------------------------------------------------------------------
// fix_source_dir: the extracted folder becomes the installed folder.
// ---------------------------------------------------------------------------

function test_updater_fix_source_dir() {
	global $wp_filesystem;
	$saved         = $wp_filesystem;
	$wp_filesystem = new class() {
		public function exists( $p ) {
			return file_exists( $p );
		}
		public function delete( $p, $r = false ) {
			return false;
		}
		public function move( $a, $b ) {
			return rename( $a, $b );
		}
	};
	// The extracted zip's devorbawp.php carries $version in its header; the cached manifest offers 1.0.0.
	$run = static function ( string $extracted, string $plugin, string $active, string $version = '1.0.0', ?string $main = null ) {
		$dir = realpath( sys_get_temp_dir() ) . '/devorba-fsd-' . getmypid() . '-' . wp_rand();
		mkdir( $dir . '/upgrade/' . $extracted, 0777, true );
		$main = $main ?? "<?php\n/**\n * Plugin Name: DeVorbaWP\n * Version: $version\n */\n";
		file_put_contents( $dir . '/upgrade/' . $extracted . '/devorbawp.php', $main );
		$ret = null;
		devorba_upd_case(
			devorba_upd_seam( array( 'file' => $active ) ),
			null,
			static function () use ( &$ret, $dir, $extracted, $plugin ) {
				devorba_upd_cache();
				$ret = Updater::fix_source_dir( $dir . '/upgrade/' . $extracted . '/', $dir . '/upgrade', null, array( 'plugin' => $plugin ) );
			}
		);
		$ret = is_string( $ret ) ? str_replace( $dir, '<dir>', $ret ) : $ret;
		$where              = array();
		foreach ( glob( $dir . '/upgrade/*/devorbawp.php' ) as $f ) {
			$where[] = basename( dirname( $f ) );
			unlink( $f );
			rmdir( dirname( $f ) );
		}
		rmdir( $dir . '/upgrade' );
		rmdir( $dir );
		return array( $ret, $where );
	};
	try {
		devorba_assert_eq( $run( 'devorbawp', 'devorbawp/devorbawp.php', 'devorbawp/devorbawp.php' ), array( '<dir>/upgrade/devorbawp/', array( 'devorbawp' ) ), 'zip folder devorbawp/ into devorbawp/: unchanged' );
		devorba_assert_eq( $run( 'devorbawp', 'devorbawp-main/devorbawp.php', 'devorbawp-main/devorbawp.php' ), array( '<dir>/upgrade/devorbawp-main/', array( 'devorbawp-main' ) ), 'installed in another folder: renamed to it, in place' );
		devorba_assert_eq( $run( 'rtdesignstudio-devorbawp-1a2b3c', 'devorbawp/devorbawp.php', 'devorbawp/devorbawp.php' ), array( '<dir>/upgrade/devorbawp/', array( 'devorbawp' ) ), 'GitHub source folder renamed to devorbawp/' );
		devorba_assert_eq( $run( 'devorbawp-x', 'akismet/akismet.php', 'devorbawp/devorbawp.php' ), array( '<dir>/upgrade/devorbawp-x/', array( 'devorbawp-x' ) ), 'another plugin untouched' );
		// The zip must be the version the signed manifest offers (its header Version).
		list( $ret, $where ) = $run( 'devorbawp', 'devorbawp-main/devorbawp.php', 'devorbawp-main/devorbawp.php', '0.9.5' );
		devorba_assert( is_wp_error( $ret ) && 'devorba_package_version' === $ret->get_error_code() && array( 'devorbawp' ) === $where, 'mislabelled zip (header 0.9.5, manifest 1.0.0) -> refused, folder untouched' );
		list( $ret, $where ) = $run( 'devorbawp', 'devorbawp/devorbawp.php', 'devorbawp/devorbawp.php', '1.0.0.1' );
		devorba_assert( is_wp_error( $ret ), 'header 1.0.0.1 is not 1.0.0 -> refused' );
		list( $ret, $where ) = $run( 'devorbawp', 'devorbawp/devorbawp.php', 'devorbawp/devorbawp.php', '', '<?php // no header' );
		devorba_assert( is_wp_error( $ret ), 'no Version header -> refused' );
		list( $ret, $where ) = $run( 'other', 'devorbawp/devorbawp.php', 'devorbawp/devorbawp.php', '', '' );
		devorba_assert( is_wp_error( $ret ), 'empty devorbawp.php -> refused' );
		list( $ret ) = $run( 'devorbawp', 'akismet/akismet.php', 'devorbawp/devorbawp.php', '0.1' );
		devorba_assert_eq( $ret, '<dir>/upgrade/devorbawp/', 'another plugin: version not checked' );
		$ret = null;
		devorba_upd_case(
			devorba_upd_seam(),
			null,
			static function () use ( &$ret ) {
				$ret = Updater::fix_source_dir( '/nonexistent/devorbawp/', '/nonexistent', null, array( 'plugin' => Updater::file() ) );
			}
		);
		devorba_assert( is_wp_error( $ret ), 'no manifest offering an update -> refused (fail closed)' );
		$wp_filesystem = new class() {
			public function exists( $p ) {
				return false;
			}
			public function delete( $p, $r = false ) {
				return false;
			}
			public function move( $a, $b ) {
				return false;
			}
		};
		list( $ret, $where ) = $run( 'devorbawp-x', 'devorbawp/devorbawp.php', 'devorbawp/devorbawp.php' );
		devorba_assert( is_wp_error( $ret ) && 'devorba_source_dir' === $ret->get_error_code() && array( 'devorbawp-x' ) === $where, 'rename fails -> WP_Error, nothing touched' );
		$wp_filesystem       = null;
		list( $ret, $where ) = $run( 'devorbawp-x', 'devorbawp/devorbawp.php', 'devorbawp/devorbawp.php' );
		devorba_assert( is_wp_error( $ret ), 'no filesystem -> WP_Error' );
	} finally {
		$wp_filesystem = $saved;
	}
}

// ---------------------------------------------------------------------------
// Notices and the details window.
// ---------------------------------------------------------------------------

function test_updater_notices() {
	$up   = 'https://site.example/wp-admin/update-core.php';
	$none = array( 'expired' => false, 'revoked_installed' => false, 'no_sodium' => false );
	devorba_assert_eq( Updater::notices( $none, 'plugins.php', $up ), array(), 'clean state -> none' );
	$n = Updater::notices( array( 'revoked_installed' => true ) + $none, 'index.php', $up );
	devorba_assert( 1 === count( $n ) && false !== strpos( $n[0], 'notice-error' ), 'revoked: error notice on every screen' );
	devorba_assert( false !== strpos( $n[0], DEVORBA_VERSION ) && false !== strpos( $n[0], 'https://devorba.rt.md/securitate/' ) && false !== strpos( $n[0], $up ), 'revoked: version, updates and security links' );
	devorba_assert_eq( Updater::notices( array( 'expired' => true ) + $none, 'index.php', $up ), array(), 'expired hidden on the dashboard' );
	devorba_assert_eq( count( Updater::notices( array( 'expired' => true ) + $none, 'plugins.php', $up ) ), 1, 'expired on Plugins' );
	devorba_assert_eq( count( Updater::notices( array( 'expired' => true ) + $none, 'toplevel_page_devorba', $up ) ), 1, 'expired on DeVorbaWP screens' );
	devorba_assert_eq( Updater::notices( array( 'no_sodium' => true ) + $none, 'toplevel_page_devorba', $up ), array(), 'no sodium only on Plugins' );
	devorba_assert( false !== strpos( implode( '', Updater::notices( array( 'no_sodium' => true ) + $none, 'plugins.php', $up ) ), 'sodium' ), 'no sodium on Plugins' );
	devorba_assert( false === strpos( implode( '', Updater::notices( array( 'revoked_installed' => true ) + $none, 'index.php', '"><x' ) ), '"><x' ), 'updates URL escaped' );
	devorba_assert_eq( Updater::notices( array( 'garbage' ), 'plugins.php', $up ), array(), 'malformed state -> none' );
}

function test_updater_manifest_details_for_the_window() {
	devorba_upd_case(
		devorba_upd_seam(),
		null,
		static function () {
			devorba_upd_cache(
				array(
					'released' => '2027-03-01T10:00:00Z',
					'notes'    => array(
						array(
							'version' => '1.0.0',
							'date'    => '2027-03-01',
							'items'   => array( 'Fix <script>alert(1)</script>', 'B & C' ),
						),
						'junk',
					),
				)
			);
			$d = Updater::manifest_details();
			devorba_assert( is_array( $d ), 'valid manifest -> details' );
			devorba_assert_eq( $d['version'], '1.0.0', 'version' );
			devorba_assert_eq( $d['released'], '2027-03-01 10:00:00 GMT', 'released with its time, in GMT' );
			devorba_assert_eq( $d['requires'], '6.5', 'requires' );
			devorba_assert_eq( $d['requires_php'], '7.4', 'requires_php' );
			devorba_assert_eq( $d['tested'], '7.1', 'tested' );
			devorba_assert_eq( $d['changelog'], array( array( 'version' => '1.0.0', 'date' => '2027-03-01', 'lines' => array( '- Fix <script>alert(1)</script>', '- B & C' ) ) ), 'notes as changelog entries' );

			$info = \DeVorba\Admin\PluginRow::plugins_api( false, 'plugin_information', (object) array( 'slug' => 'devorbawp' ) );
			devorba_assert_eq( $info->version, '1.0.0', 'window: manifest version' );
			devorba_assert_eq( $info->requires, '6.5', 'window: manifest requires' );
			devorba_assert_eq( $info->last_updated, '2027-03-01 10:00:00 GMT', 'window: manifest date and time' );
			devorba_assert_eq( strtotime( $info->last_updated ), gmmktime( 10, 0, 0, 3, 1, 2027 ), 'window: core reads the exact time (human_time_diff)' );
			devorba_assert_eq( $info->tested, \DeVorba\Admin\PluginRow::tested_for( (string) get_bloginfo( 'version' ), '7.1' ), 'window: manifest tested' );
			devorba_assert( false === strpos( $info->sections['changelog'], '<script' ) && false !== strpos( $info->sections['changelog'], '&lt;script&gt;' ), 'window: changelog escaped' );
			devorba_assert( false !== strpos( $info->sections['changelog'], '<h4>1.0.0 – 2027-03-01</h4>' ), 'window: changelog from the notes' );
			devorba_assert( false !== strpos( $info->sections['description'], 'DeVorbaWP makes' ), 'window: description still bundled' );
		}
	);
	devorba_upd_case(
		devorba_upd_seam( array( 'version' => '1.0.0' ) ),
		null,
		static function () {
			devorba_upd_cache();
			devorba_assert_eq( Updater::manifest_details(), null, 'manifest that offers nothing (same version) -> no details' );
			$info = \DeVorba\Admin\PluginRow::plugins_api( false, 'plugin_information', (object) array( 'slug' => 'devorbawp' ) );
			devorba_assert( DEVORBA_VERSION === $info->version, 'no offer -> bundled details' );
			devorba_upd_cache( array( 'revoked' => array( '1.0.0' ) ) );
			devorba_assert_eq( Updater::manifest_details(), null, 'revoked version -> no details' );
		}
	);
	devorba_upd_case(
		devorba_upd_seam(),
		null,
		static function () {
			devorba_upd_cache( array(), 'x' );
			devorba_assert_eq( Updater::manifest_details(), null, 'invalid manifest -> no details' );
			$info = \DeVorba\Admin\PluginRow::plugins_api( false, 'plugin_information', (object) array( 'slug' => 'devorbawp' ) );
			devorba_assert( is_object( $info ) && DEVORBA_VERSION === $info->version, 'invalid manifest -> bundled details, no error' );
			devorba_assert( false !== strpos( $info->sections['changelog'], '<h4>' . DEVORBA_VERSION ), 'invalid manifest -> bundled changelog' );
		}
	);
	devorba_upd_case(
		devorba_upd_seam(),
		null,
		static function () {
			$info = \DeVorba\Admin\PluginRow::plugins_api( false, 'plugin_information', (object) array( 'slug' => 'devorbawp' ) );
			devorba_assert( is_object( $info ) && DEVORBA_VERSION === $info->version, 'offline -> bundled details' );
			devorba_assert_eq( devorba_upd_urls(), array( 'https://devorba.rt.md/manifest-stable.json' ), 'offline -> only our manifest asked, never wordpress.org' );
		}
	);
}

// ---------------------------------------------------------------------------
// "Check for updates" (Admin\UpdateCheck).
// ---------------------------------------------------------------------------

require_once __DIR__ . '/test-admin.php';

use DeVorba\Admin\UpdateCheck;

function test_update_check_link_after_settings_for_who_can_update() {
	devorba_admin_user( 'administrator' );
	$links = \DeVorba\Admin\PluginRow::action_links( array( 'deactivate' => '<a href="#">Deactivate</a>' ) );
	$links = UpdateCheck::action_links( $links );
	devorba_assert_eq( array_keys( $links ), array( 'settings', 'devorba-check-updates', 'deactivate' ), 'Settings, Check for updates, then core links' );
	devorba_assert( false !== strpos( $links['devorba-check-updates'], '>Check for updates</a>' ), 'label' );
	$args = devorba_admin_args( (string) preg_replace( '/^.*href="([^"]*)".*$/s', '$1', $links['devorba-check-updates'] ) );
	devorba_assert_eq( $args['action'] ?? '', 'devorba_check_updates', 'admin-post action' );
	devorba_assert( false !== wp_verify_nonce( $args['_wpnonce'] ?? '', 'devorba_check_updates' ), 'nonce' );
	devorba_assert_eq( array_keys( UpdateCheck::action_links( array( 'deactivate' => 'x' ) ) ), array( 'devorba-check-updates', 'deactivate' ), 'no Settings link: first' );
	$file = plugin_basename( DEVORBA_FILE );
	devorba_assert( false !== has_filter( 'plugin_action_links_' . $file, array( UpdateCheck::class, 'action_links' ) ), 'filter on the plugin row' );
	devorba_assert( false !== has_filter( 'network_admin_plugin_action_links_' . $file, array( UpdateCheck::class, 'action_links' ) ), 'filter on the network plugin row' );
	devorba_assert( false !== has_action( 'admin_post_devorba_check_updates', array( UpdateCheck::class, 'handle' ) ), 'admin-post handler' );

	devorba_admin_user( 'editor' );
	devorba_assert_eq( UpdateCheck::action_links( array( 'deactivate' => 'x' ) ), array( 'deactivate' => 'x' ), 'editor: no link' );
}

function test_update_check_handler_refuses_without_capability_or_nonce() {
	devorba_admin_trap();
	devorba_admin_with_globals(
		static function () {
			devorba_admin_user( 'editor' );
			devorba_admin_request( array( '_wpnonce' => wp_create_nonce( UpdateCheck::ACTION ) ) );
			devorba_assert_eq( devorba_admin_run( array( UpdateCheck::class, 'handle' ) )['died'], true, 'editor: refused' );
			devorba_admin_user( 'administrator' );
			devorba_admin_request( array( '_wpnonce' => 'bad' ) );
			devorba_assert_eq( devorba_admin_run( array( UpdateCheck::class, 'handle' ) )['died'], true, 'bad nonce: refused' );
		}
	);
}

function test_update_check_handler_reports_and_redirects() {
	devorba_admin_trap();
	if ( '' === Updater::SIGN_PUBLIC_KEY ) {
		devorba_upd_case(
			array(),
			null,
			static function () {
				devorba_admin_with_globals(
					static function () {
						devorba_admin_user( 'administrator' );
						devorba_admin_request( array( '_wpnonce' => wp_create_nonce( UpdateCheck::ACTION ) ) );
						$run = devorba_admin_run( array( UpdateCheck::class, 'handle' ) );
						devorba_assert_eq( devorba_admin_args( (string) $run['redirect'] )[ UpdateCheck::ARG ] ?? '', 'error-keys', 'placeholder keys: reports the missing keys' );
						devorba_assert_eq( devorba_upd_urls(), array(), 'placeholder keys: no request at all' );
					}
				);
			}
		);
	}
	$serve   = devorba_upd_serve( devorba_upd_manifest() );
	$handler = static function ( $url, $args ) use ( $serve ) {
		if ( false !== strpos( $url, 'api.wordpress.org' ) ) {
			return devorba_upd_ok( '{"plugins":[],"translations":[],"no_update":[]}' );
		}
		return $serve( $url, $args );
	};
	devorba_upd_case(
		devorba_upd_seam(),
		$handler,
		static function () {
			devorba_admin_with_globals(
				static function () {
					$saved = get_site_transient( 'update_plugins' );
					devorba_admin_user( 'administrator' );
					set_site_transient( Updater::cache_key(), array( 'channel' => 'stable', 'fail' => true, 'reason' => 'network' ), 3600 );
					devorba_admin_request( array( '_wpnonce' => wp_create_nonce( UpdateCheck::ACTION ) ) );
					$run = devorba_admin_run( array( UpdateCheck::class, 'handle' ) );
					devorba_assert( 0 === strpos( (string) $run['redirect'], admin_url( 'plugins.php' ) ), 'back to Plugins' );
					devorba_assert_eq( devorba_admin_args( (string) $run['redirect'] )[ UpdateCheck::ARG ] ?? '', '1.0.0', 'reports the available version (cache cleared first)' );
					$t = get_site_transient( 'update_plugins' );
					devorba_assert( isset( $t->response[ plugin_basename( DEVORBA_FILE ) ] ), 'the Plugins row shows the update at once' );
					set_site_transient( 'update_plugins', $saved );
				}
			);
		}
	);
	devorba_upd_case(
		devorba_upd_seam(),
		static function ( $url ) {
			if ( false !== strpos( $url, 'api.wordpress.org' ) ) {
				return devorba_upd_ok( '{"plugins":[],"translations":[],"no_update":[]}' );
			}
			return new WP_Error( 'http_request_failed', 'offline' );
		},
		static function () {
			devorba_admin_user( 'administrator' );
			$saved = get_site_transient( 'update_plugins' );
			devorba_assert_eq( UpdateCheck::run(), 'error-network', 'update server down: could not check (network)' );
			set_site_transient( 'update_plugins', $saved );
		}
	);
}

function test_update_check_result_notices() {
	devorba_assert_eq( UpdateCheck::message( 'latest' ), array( 'success', 'DeVorbaWP is up to date (version ' . DEVORBA_VERSION . ').' ), 'up to date' );
	devorba_assert_eq( UpdateCheck::message( '1.2.3' ), array( 'warning', 'DeVorbaWP 1.2.3 is available. Update it from the DeVorbaWP row below.' ), 'update available' );
	foreach ( array( 'keys' => 'no update keys', 'sodium' => 'sodium', 'network' => 'could not be reached', 'invalid' => 'signature check', 'expired' => 'expired', 'junk' => 'signature check' ) as $reason => $text ) {
		$m = UpdateCheck::message( 'error-' . $reason );
		devorba_assert( 'warning' === $m[0] && 0 === strpos( $m[1], 'DeVorbaWP could not check for updates: ' ) && false !== strpos( $m[1], $text ), "could not check: $reason" );
	}
	devorba_assert_eq( UpdateCheck::message( '<script>' ), null, 'anything else: no notice' );
	devorba_admin_user( 'administrator' );
	$saved = $_GET;
	$_GET = array( UpdateCheck::ARG => array( '1.2.3' ) );
	ob_start();
	UpdateCheck::result_notice();
	devorba_assert_eq( (string) ob_get_clean(), '', 'array value: nothing printed, no warning' );
	$_GET  = array( UpdateCheck::ARG => '1.2.3"><b>' );
	ob_start();
	UpdateCheck::result_notice();
	$html = (string) ob_get_clean();
	devorba_assert_eq( $html, '', 'odd value: nothing printed' );
	$_GET = array( UpdateCheck::ARG => 'error-network' );
	ob_start();
	UpdateCheck::result_notice();
	$html = (string) ob_get_clean();
	devorba_assert( false !== strpos( $html, 'notice-warning' ) && false !== strpos( $html, 'could not be reached' ), 'notice printed' );
	devorba_admin_user( 'editor' );
	ob_start();
	UpdateCheck::result_notice();
	devorba_assert_eq( (string) ob_get_clean(), '', 'editor: nothing printed' );
	$_GET = $saved;
}

function test_updater_released_for_window_keeps_the_time() {
	devorba_assert_eq( Updater::released_for_window( '2026-12-14T12:42:39Z' ), '2026-12-14 12:42:39 GMT', 'ISO time -> GMT date and time' );
	devorba_assert_eq( strtotime( Updater::released_for_window( '2026-12-14T12:42:39Z' ) ), gmmktime( 12, 42, 39, 12, 14, 2026 ), 'strtotime reads it exactly' );
	$eight = time() - 8 * MINUTE_IN_SECONDS;
	devorba_assert_eq( human_time_diff( strtotime( Updater::released_for_window( gmdate( 'Y-m-d\TH:i:s\Z', $eight ) ) ) ), human_time_diff( $eight ), 'released 8 minutes ago reads as 8 minutes' );
	devorba_assert_eq( Updater::released_for_window( '2026-12-14' ), '2026-12-14', 'date only -> the date' );
	devorba_assert_eq( Updater::released_for_window( 'junk' ), '', 'unreadable -> empty' );
}

// ---------------------------------------------------------------------------
// wp devorba check-updates: the CLI twin of "Check for updates" (no 6 h cache).
// ---------------------------------------------------------------------------

/**
 * Run the command with WordPress's update data saved and restored around it.
 */
function devorba_upd_cli_run(): array {
	$saved = get_site_transient( 'update_plugins' );
	try {
		return ( new \DeVorba\Cli\CheckUpdatesCommand() )->run();
	} finally {
		set_site_transient( 'update_plugins', $saved );
	}
}

/**
 * The handler of a check: api.wordpress.org answers with nothing, the update server with $serve.
 */
function devorba_upd_cli_handler( callable $serve ): callable {
	return static function ( $url, $args ) use ( $serve ) {
		if ( false !== strpos( $url, 'api.wordpress.org' ) ) {
			return devorba_upd_ok( '{"plugins":[],"translations":[],"no_update":[]}' );
		}
		return $serve( $url, $args );
	};
}

function test_cli_check_updates_is_registered() {
	devorba_assert( class_exists( '\WP_CLI' ), 'the tests run under WP-CLI' );
	// Under `wp eval-file` the devorba subcommands wait among WP-CLI's deferred additions (their
	// parent command is added when a devorba command runs).
	$deferred = \WP_CLI::get_deferred_additions();
	devorba_assert_eq( $deferred['devorba check-updates']['callable'] ?? null, \DeVorba\Cli\CheckUpdatesCommand::class, 'wp devorba check-updates is registered' );
}

function test_cli_check_updates_ignores_the_cache_and_files_the_update() {
	devorba_upd_case(
		devorba_upd_seam(),
		devorba_upd_cli_handler( devorba_upd_serve( devorba_upd_manifest() ) ),
		static function () {
			// A manifest cached earlier says the installed version is the newest (the 6 h cache).
			devorba_upd_cache( array( 'version' => '0.9.0', 'package' => Updater::PACKAGE_PREFIX . 'v0.9.0/devorbawp.zip' ) );
			devorba_assert_eq( Updater::check_result( Updater::fetch_manifest() ), 'latest', 'from the cache: nothing newer' );
			set_site_transient( 'update_plugins', (object) array( 'response' => array(), 'checked' => array() ) );

			$saved = get_site_transient( 'update_plugins' );
			$out   = ( new \DeVorba\Cli\CheckUpdatesCommand() )->run();
			$t     = get_site_transient( 'update_plugins' );
			set_site_transient( 'update_plugins', $saved );
			devorba_assert_eq( array( $out['status'], $out['result'] ), array( 'available', '1.0.0' ), 'the fresh manifest offers 1.0.0' );
			devorba_assert_eq( $out['message'], 'DeVorbaWP 1.0.0 is available. Install it with: wp plugin update devorbawp', 'the message names the version and the command' );
			$file = plugin_basename( DEVORBA_FILE );
			devorba_assert_eq( isset( $t->response[ $file ] ) ? $t->response[ $file ]->new_version : null, '1.0.0', 'WordPress filed the update: wp plugin update sees it' );
			$ours = array_values(
				array_filter(
					devorba_upd_urls(),
					static function ( $u ) {
						return false !== strpos( $u, 'devorba.rt.md' );
					}
				)
			);
			devorba_assert_eq( $ours, array( 'https://devorba.rt.md/manifest-stable.json', 'https://devorba.rt.md/manifest-stable.json.sig' ), 'the manifest and its signature asked once' );
		}
	);
}

/**
 * api.wordpress.org fails: DeVorbaWP is still filed, and the pending updates of the other
 * plugins are kept (update_plugins is not deleted, wp_update_plugins() is not run).
 */
function test_cli_check_updates_keeps_other_plugins_when_wordpress_org_fails() {
	devorba_upd_case(
		devorba_upd_seam(),
		static function ( $url, $args ) {
			if ( false !== strpos( $url, 'api.wordpress.org' ) ) {
				return new WP_Error( 'http_request_failed', 'wordpress.org down' );
			}
			return devorba_upd_serve( devorba_upd_manifest() )( $url, $args );
		},
		static function () {
			$saved = get_site_transient( 'update_plugins' );
			$other = (object) array( 'plugin' => 'other/other.php', 'new_version' => '2.0.0', 'package' => 'https://example.test/other.zip' );
			set_site_transient(
				'update_plugins',
				(object) array(
					'last_checked' => time(),
					'response'     => array( 'other/other.php' => $other ),
					'no_update'    => array(),
					'checked'      => array( 'other/other.php' => '1.0.0' ),
					'translations' => array(),
				)
			);
			$out = ( new \DeVorba\Cli\CheckUpdatesCommand() )->run();
			$t   = get_site_transient( 'update_plugins' );
			set_site_transient( 'update_plugins', $saved );
			$file = plugin_basename( DEVORBA_FILE );
			devorba_assert_eq( $out['result'], '1.0.0', 'the fresh manifest offers 1.0.0' );
			devorba_assert_eq( isset( $t->response[ $file ] ) ? $t->response[ $file ]->new_version : null, '1.0.0', 'DeVorbaWP is filed under response' );
			devorba_assert_eq( isset( $t->response[ $file ] ) ? array( $t->response[ $file ]->plugin, $t->response[ $file ]->package ) : null, array( $file, Updater::PACKAGE_PREFIX . 'v1.0.0/devorbawp.zip' ), 'with its plugin file and package, as wp_update_plugins() files it' );
			devorba_assert_eq( isset( $t->response['other/other.php'] ) ? $t->response['other/other.php']->new_version : null, '2.0.0', 'the other plugin keeps its pending update' );
			$asked = array_filter(
				devorba_upd_urls(),
				static function ( $u ) {
					return false !== strpos( $u, 'api.wordpress.org' );
				}
			);
			devorba_assert_eq( array_values( $asked ), array(), 'api.wordpress.org is not asked' );
		}
	);
}

function test_cli_check_updates_without_keys_deletes_nothing() {
	devorba_upd_case(
		devorba_upd_seam( array( 'manifest_keys' => array(), 'package_keys' => array() ) ),
		null,
		static function () {
			$saved = get_site_transient( 'update_plugins' );
			$data  = (object) array( 'last_checked' => 123, 'response' => array( 'other/other.php' => (object) array( 'new_version' => '2.0.0' ) ), 'no_update' => array(), 'checked' => array(), 'translations' => array() );
			set_site_transient( 'update_plugins', $data );
			set_site_transient( Updater::cache_key(), array( 'channel' => 'stable', 'fail' => true, 'reason' => 'network' ), 3600 );
			$out = ( new \DeVorba\Cli\CheckUpdatesCommand() )->run();
			devorba_assert_eq( $out['result'], 'error-keys', 'no keys: could not check (keys)' );
			devorba_assert_eq( maybe_serialize( get_site_transient( 'update_plugins' ) ), maybe_serialize( $data ), 'update_plugins untouched' );
			devorba_assert( false !== get_site_transient( Updater::cache_key() ), 'the manifest cache untouched' );
			devorba_assert_eq( devorba_upd_urls(), array(), 'no request' );
			set_site_transient( 'update_plugins', $saved );
		}
	);
}

function test_cli_check_updates_up_to_date() {
	devorba_upd_case(
		devorba_upd_seam( array( 'version' => '1.0.0' ) ),
		devorba_upd_cli_handler( devorba_upd_serve( devorba_upd_manifest() ) ),
		static function () {
			$out = devorba_upd_cli_run();
			devorba_assert_eq( array( $out['status'], $out['result'] ), array( 'latest', 'latest' ), 'installed 1.0.0, manifest 1.0.0: up to date' );
			devorba_assert_eq( $out['message'], sprintf( 'DeVorbaWP is up to date (version %s).', DEVORBA_VERSION ), 'the up-to-date message' );
		}
	);
}

function test_cli_check_updates_could_not_check() {
	devorba_upd_case(
		devorba_upd_seam(),
		devorba_upd_cli_handler(
			static function () {
				return new WP_Error( 'http_request_failed', 'offline' );
			}
		),
		static function () {
			$out = devorba_upd_cli_run();
			devorba_assert_eq( array( $out['status'], $out['result'] ), array( 'error', 'error-network' ), 'update server down: could not check' );
			devorba_assert( 0 === strpos( $out['message'], 'DeVorbaWP could not check for updates: the update server could not be reached' ), 'the message gives the reason' );
		}
	);
	devorba_upd_case(
		devorba_upd_seam(),
		devorba_upd_cli_handler( devorba_upd_serve( devorba_upd_manifest(), 'stable', 'p' ) ),
		static function () {
			$out = devorba_upd_cli_run();
			devorba_assert_eq( $out['result'], 'error-invalid', 'a manifest signed with the wrong key: could not check (invalid)' );
		}
	);
}

/**
 * The manifest cannot be used (unreachable, bad signature): an earlier DeVorbaWP offer is taken
 * out of update_plugins (nothing moved to no_update), the other plugins' entries are kept.
 */
function test_cli_check_updates_removes_a_stale_offer() {
	$file  = plugin_basename( DEVORBA_FILE );
	$cases = array(
		'unreachable'   => static function () {
			return new WP_Error( 'http_request_failed', 'offline' );
		},
		'bad signature' => devorba_upd_serve( devorba_upd_manifest(), 'stable', 'p' ),
	);
	foreach ( $cases as $what => $handler ) {
		devorba_upd_case(
			devorba_upd_seam(),
			$handler,
			static function () use ( $file, $what ) {
				$saved = get_site_transient( 'update_plugins' );
				set_site_transient(
					'update_plugins',
					(object) array(
						'last_checked' => time(),
						'response'     => array(
							$file             => (object) array( 'plugin' => $file, 'new_version' => '1.0.0', 'package' => Updater::PACKAGE_PREFIX . 'v1.0.0/devorbawp.zip' ),
							'other/other.php' => (object) array( 'plugin' => 'other/other.php', 'new_version' => '2.0.0' ),
						),
						'no_update'    => array(),
						'checked'      => array(),
						'translations' => array(),
					)
				);
				$out = ( new \DeVorba\Cli\CheckUpdatesCommand() )->run();
				$t   = get_site_transient( 'update_plugins' );
				set_site_transient( 'update_plugins', $saved );
				devorba_assert_eq( $out['status'], 'error', $what . ': could not check' );
				devorba_assert( ! isset( $t->response[ $file ] ), $what . ': the old DeVorbaWP offer is removed' );
				devorba_assert( ! isset( $t->no_update[ $file ] ), $what . ': nothing moved to no_update' );
				devorba_assert( isset( $t->response['other/other.php'] ), $what . ': the other plugin keeps its update' );
			}
		);
	}
}
