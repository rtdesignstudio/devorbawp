<?php
/**
 * Release tooling (bin/keygen.sh, bin/release.sh, bin/build-site.sh): the guards, and the manifest
 * operations end to end in --dry-run with throwaway keys made here (never the real ones in
 * ~/.config/devorba-release). The release of a zip itself (bin/package.sh, the tests) is not run
 * here; bin/release.sh X.Y.Z --dry-run does it by hand.
 */

/**
 * Run a command in the repository with extra environment variables; returns array( exit, output ).
 */
function devorba_rel_run( string $cmd, array $env = array() ): array {
	$prefix = '';
	foreach ( $env as $k => $v ) {
		$prefix .= $k . '=' . escapeshellarg( (string) $v ) . ' ';
	}
	$out  = array();
	$code = 0;
	// The release variables of a calling bin/release.sh run (its tests run this file) never leak in.
	$clear = '';
	foreach ( array( 'DEVORBA_SIGNING_KEY', 'DEVORBA_MANIFEST_KEY', 'DEVORBA_RELEASE_STATE', 'DEVORBA_CHANGELOG', 'DEVORBA_SERVER_HOST', 'DEVORBA_SERVER_DIR', 'DEVORBA_RELEASE_PREFLIGHT_ONLY', 'DEVORBA_TEST_MANIFEST_PUB', 'DEVORBA_TEST_SIGN_PUB', 'DEVORBA_TEST_RESCUE_PUB' ) as $k ) {
		$clear .= '-u ' . $k . ' ';
	}
	exec( 'cd ' . escapeshellarg( DEVORBA_TEST_ROOT ) . ' && env ' . $clear . $prefix . $cmd . ' 2>&1', $out, $code );
	return array( $code, implode( "\n", $out ) );
}

function devorba_rel_tmp(): string {
	$dir = sys_get_temp_dir() . '/devorba-rel-' . getmypid() . '-' . mt_rand();
	mkdir( $dir, 0700, true );
	return $dir;
}

function devorba_rel_rm( string $dir ): void {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $it as $f ) {
		$f->isDir() ? rmdir( $f->getPathname() ) : unlink( $f->getPathname() );
	}
	rmdir( $dir );
}

$rel_tmp = devorba_rel_tmp();
$rel_env = array( 'HOME' => $rel_tmp . '/home' ); // Nothing may touch the real ~/.config.

// keygen.sh.
list( $code, $out ) = devorba_rel_run( 'bash bin/keygen.sh signing --out ' . escapeshellarg( $rel_tmp . '/s.key' ), $rel_env );
devorba_assert_eq( $code, 0, 'keygen: signing key written' );
devorba_assert( false !== strpos( $out, 'SIGN_PUBLIC_KEY' ) && 1 === preg_match( '/^[A-Za-z0-9+\/]{43}=$/m', $out ), 'keygen: prints the public key and its constant' );
$rel_sk = base64_decode( trim( (string) file_get_contents( $rel_tmp . '/s.key' ) ), true );
devorba_assert( false !== $rel_sk && 64 === strlen( $rel_sk ), 'keygen: the file holds a 64-byte secret key' );
devorba_assert_eq( fileperms( $rel_tmp . '/s.key' ) & 0777, 0600, 'keygen: chmod 600' );
devorba_assert( false === strpos( $out, base64_encode( (string) $rel_sk ) ), 'keygen: the secret key is never printed' );
list( $code, $out ) = devorba_rel_run( 'bash bin/keygen.sh signing --out ' . escapeshellarg( $rel_tmp . '/s.key' ), $rel_env );
devorba_assert( 0 !== $code && false !== strpos( $out, 'refusing to overwrite' ), 'keygen: never overwrites a key' );
list( $code, $out ) = devorba_rel_run( 'bash bin/keygen.sh rescue', $rel_env );
devorba_assert( 0 !== $code && false !== strpos( $out, '--out' ), 'keygen: the rescue key needs --out (offline)' );
devorba_assert( ! file_exists( $rel_tmp . '/home/.config/devorba-release/rescue.key' ), 'keygen: no rescue key next to the others' );
list( $code, $out ) = devorba_rel_run( 'bash bin/keygen.sh manifest', $rel_env );
devorba_assert( 0 === $code && is_file( $rel_tmp . '/home/.config/devorba-release/manifest.key' ), 'keygen: manifest key in ~/.config/devorba-release by default' );
devorba_assert( false !== strpos( $out, 'MANIFEST_PUBLIC_KEY' ), 'keygen: manifest key goes into MANIFEST_PUBLIC_KEY' );
list( $code ) = devorba_rel_run( 'bash bin/keygen.sh other', $rel_env );
devorba_assert( 0 !== $code, 'keygen: unknown type refused' );
devorba_assert( false === strpos( (string) file_get_contents( DEVORBA_TEST_ROOT . '/bin/keygen.sh' ), 'cmp-release' ), 'keygen: never BiscuitWP\'s key folder' );

// release.sh guards.
$rel_pub = static function ( string $file ): string {
	$sk = base64_decode( trim( (string) file_get_contents( $file ) ), true );
	return base64_encode( sodium_crypto_sign_publickey_from_secretkey( $sk ) );
};
$rel_m = $rel_tmp . '/home/.config/devorba-release/manifest.key';
list( $code, $out ) = devorba_rel_run( 'bash bin/release.sh 9.9.9', $rel_env + array( 'DEVORBA_RELEASE_PREFLIGHT_ONLY' => '1' ) );
$rel_src = (string) file_get_contents( DEVORBA_TEST_ROOT . '/includes/class-updater.php' );
if ( false !== strpos( $rel_src, "const SIGN_PUBLIC_KEY = '';" ) ) {
	devorba_assert( 0 !== $code && false !== strpos( $out, 'placeholders' ), 'release: placeholder keys in the plugin -> refuses to publish' );
}
list( $code, $out ) = devorba_rel_run(
	'bash bin/release.sh 9.9.9',
	$rel_env + array(
		'DEVORBA_RELEASE_PREFLIGHT_ONLY' => '1',
		'DEVORBA_TEST_MANIFEST_PUB'      => $rel_pub( $rel_m ),
		'DEVORBA_TEST_SIGN_PUB'          => $rel_pub( $rel_tmp . '/s.key' ),
		'DEVORBA_TEST_RESCUE_PUB'        => '',
	)
);
devorba_assert( 0 !== $code && false !== strpos( $out, 'RESCUE_PUBLIC_KEY' ), 'release: no rescue key -> refuses' );
list( $code, $out ) = devorba_rel_run(
	'bash bin/release.sh 9.9.9',
	$rel_env + array(
		'DEVORBA_RELEASE_PREFLIGHT_ONLY' => '1',
		'DEVORBA_TEST_MANIFEST_PUB'      => $rel_pub( $rel_m ),
		'DEVORBA_TEST_SIGN_PUB'          => $rel_pub( $rel_m ),
		'DEVORBA_TEST_RESCUE_PUB'        => base64_encode( random_bytes( 32 ) ),
	)
);
devorba_assert( 0 !== $code, 'release: manifest key equal to the signing key -> refuses' );
list( $code, $out ) = devorba_rel_run(
	'bash bin/release.sh 9.9.9',
	$rel_env + array(
		'DEVORBA_RELEASE_PREFLIGHT_ONLY' => '1',
		'DEVORBA_TEST_MANIFEST_PUB'      => $rel_pub( $rel_m ),
		'DEVORBA_TEST_SIGN_PUB'          => $rel_pub( $rel_tmp . '/s.key' ),
		'DEVORBA_TEST_RESCUE_PUB'        => base64_encode( random_bytes( 32 ) ),
	)
);
devorba_assert( 0 === $code && false !== strpos( $out, 'Preflight OK' ), 'release: three distinct real keys -> preflight OK' );
list( $code, $out ) = devorba_rel_run( 'bash bin/release.sh 9.9.9 --skip-checks', $rel_env );
devorba_assert( 0 !== $code && false !== strpos( $out, 'only allowed together with --dry-run' ), 'release: --skip-checks needs --dry-run' );
list( $code, $out ) = devorba_rel_run( 'bash bin/release.sh 9.9 --dry-run', $rel_env );
devorba_assert( 0 !== $code && false !== strpos( $out, 'invalid version' ), 'release: bad version refused' );
list( $code, $out ) = devorba_rel_run( 'bash bin/release.sh --resign --dry-run', $rel_env + array( 'DEVORBA_RELEASE_STATE' => $rel_tmp . '/state' ) );
devorba_assert( 0 !== $code && false !== strpos( $out, 'DEVORBA_MANIFEST_KEY' ), 'release: a dry run never signs with the real keys' );
list( $code, $out ) = devorba_rel_run( 'bash bin/release.sh --resign --dry-run', $rel_env + array( 'DEVORBA_RELEASE_STATE' => DEVORBA_TEST_ROOT . '/release', 'DEVORBA_MANIFEST_KEY' => $rel_m ) );
devorba_assert( 0 !== $code && false !== strpos( $out, 'must not write the real release/' ), 'release: a dry run never writes release/' );
$rel_script = (string) file_get_contents( DEVORBA_TEST_ROOT . '/bin/release.sh' );
$rel_exit   = strpos( $rel_script, 'echo "DRY RUN: do not upload these files (test keys)."' );
foreach ( array( 'gh release', 'git tag "', 'git push', 'git commit' ) as $rel_cmd ) {
	$rel_at = strpos( $rel_script, $rel_cmd, (int) strpos( $rel_script, 'set -euo pipefail' ) );
	devorba_assert( false !== $rel_exit && false !== $rel_at && $rel_at > $rel_exit, "release: $rel_cmd only after the dry run has exited" );
}
devorba_assert( 0 === preg_match( '/^\s*scp /m', $rel_script ), 'release: scp is printed, never run' );

// Manifest operations in --dry-run, from a seeded beta (signed with the throwaway manifest key).
$rel_state = $rel_tmp . '/state';
if ( ! is_dir( $rel_state ) ) {
	mkdir( $rel_state );
}
$rel_now  = time() - 3600;
$rel_beta = array(
	'format'       => 1,
	'slug'         => 'devorbawp',
	'channel'      => 'beta',
	'version'      => '9.0.0',
	'package'      => 'https://github.com/rtdesignstudio/devorbawp/releases/download/v9.0.0/devorbawp.zip',
	'sha256'       => str_repeat( 'a', 64 ),
	'signature'    => base64_encode( str_repeat( "\1", 64 ) ),
	'requires_wp'  => '6.5',
	'requires_php' => '7.4',
	'tested_wp'    => '7.1',
	'released'     => gmdate( 'Y-m-d\TH:i:s\Z', $rel_now ),
	'issued'       => gmdate( 'Y-m-d\TH:i:s\Z', $rel_now ),
	'expires'      => gmdate( 'Y-m-d\TH:i:s\Z', $rel_now + 60 * 86400 ),
	'revoked'      => array(),
	'notes'        => array(),
);
file_put_contents( $rel_state . '/manifest-beta.json', json_encode( $rel_beta, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) . "\n" );
file_put_contents( $rel_state . '/manifest-beta.json.sig', "x\n" );
// A test copy outside ~/.config/devorba-release (the dry run refuses that folder).
copy( $rel_m, $rel_tmp . '/copy.key' );
$rel_dry = $rel_env + array(
	'DEVORBA_RELEASE_STATE' => $rel_state,
	'DEVORBA_MANIFEST_KEY'  => $rel_tmp . '/copy.key',
);
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', DEVORBA_TEST_ROOT . '/' );
}
require_once DEVORBA_TEST_ROOT . '/includes/class-updater.php';
$rel_check = static function ( string $channel ) use ( $rel_state, $rel_pub, $rel_m ): array {
	$json = (string) file_get_contents( $rel_state . '/manifest-' . $channel . '.json' );
	return \DeVorba\Updater::evaluate_manifest( $json, (string) file_get_contents( $rel_state . '/manifest-' . $channel . '.json.sig' ), $channel, array( 'version' => '8.0.0', 'now' => time() ), array( $rel_pub( $rel_m ) ) );
};

list( $code, $out ) = devorba_rel_run( 'bash bin/release.sh --promote 9.0.0 --dry-run', $rel_dry );
devorba_assert( 0 === $code && false !== strpos( $out, 'Verified dist/upload/manifest-stable.json' ), 'dry run --promote: stable written and verified' );
$rel_r = $rel_check( 'stable' );
devorba_assert( 'ok' === $rel_r['status'] && '9.0.0' === $rel_r['manifest']['version'] && $rel_r['offer'], 'dry run --promote: a site would accept the stable manifest and be offered 9.0.0' );
devorba_assert( false !== strpos( $out, 'DRY RUN' ) && false !== strpos( $out, 'scp -r release/site/.' ), 'dry run: says not to upload and shows the real upload command' );
devorba_assert( is_file( DEVORBA_TEST_ROOT . '/dist/site/manifest-stable.json' ) && is_file( DEVORBA_TEST_ROOT . '/dist/site/securitate/index.html' ), 'dry run: the pages and manifests in dist/site' );
list( $code, $out ) = devorba_rel_run( 'bash bin/release.sh --promote 9.0.0 --dry-run', $rel_dry );
devorba_assert( 0 !== $code && false !== strpos( $out, 'not newer than stable' ), 'dry run --promote: the same version twice refused' );
list( $code, $out ) = devorba_rel_run( 'bash bin/release.sh --revoke 9.0.0 --dry-run', $rel_dry );
devorba_assert( 0 !== $code && false !== strpos( $out, 'no newer beta' ), 'dry run --revoke: the stable version without a fix refused' );
list( $code, $out ) = devorba_rel_run( 'bash bin/release.sh --revoke 8.5.0 --dry-run', $rel_dry );
devorba_assert_eq( $code, 0, 'dry run --revoke: an older version' );
foreach ( array( 'beta', 'stable' ) as $rel_ch ) {
	$rel_r = $rel_check( $rel_ch );
	devorba_assert( 'ok' === $rel_r['status'] && array( '8.5.0' ) === $rel_r['manifest']['revoked'], "dry run --revoke: $rel_ch lists 8.5.0 as revoked, still valid" );
}
devorba_assert( false !== strpos( (string) file_get_contents( DEVORBA_TEST_ROOT . '/dist/site/securitate/index.html' ), '<code>8.5.0</code>' ), 'dry run --revoke: the security page lists it' );
$rel_before = json_decode( (string) file_get_contents( $rel_state . '/manifest-stable.json' ), true );
list( $code, $out ) = devorba_rel_run( 'bash bin/release.sh --resign --dry-run', $rel_dry );
$rel_after = json_decode( (string) file_get_contents( $rel_state . '/manifest-stable.json' ), true );
devorba_assert( 0 === $code && strtotime( $rel_after['issued'] ) > strtotime( $rel_before['issued'] ), 'dry run --resign: newer issued' );
devorba_assert( 'ok' === $rel_check( 'stable' )['status'] && 'ok' === $rel_check( 'beta' )['status'], 'dry run --resign: both manifests verify' );

// The dry run refuses real keys: from the real key folder, or baked into the plugin.
list( $code, $out ) = devorba_rel_run( 'bash bin/release.sh --resign --dry-run', array_merge( $rel_dry, array( 'DEVORBA_MANIFEST_KEY' => $rel_m ) ) );
devorba_assert( 0 !== $code && false !== strpos( $out, 'refuses keys from' ), 'dry run: a key from ~/.config/devorba-release refused' );
$rel_baked = $rel_tmp . '/baked-updater';
mkdir( $rel_baked . '/includes/admin', 0777, true );
foreach ( array( 'bin/release.sh', 'bin/build-site.sh', 'bin/check-zip.sh', 'includes/admin/class-plugin-row.php', 'README.md' ) as $rel_f ) {
	@mkdir( dirname( $rel_baked . '/' . $rel_f ), 0777, true );
	copy( DEVORBA_TEST_ROOT . '/' . $rel_f, $rel_baked . '/' . $rel_f );
}
mkdir( $rel_baked . '/site/securitate', 0777, true );
foreach ( array( 'site/index.html', 'site/securitate/index.html', 'site/style.css' ) as $rel_f ) {
	copy( DEVORBA_TEST_ROOT . '/' . $rel_f, $rel_baked . '/' . $rel_f );
}
file_put_contents( $rel_baked . '/includes/class-updater.php', preg_replace( "/const MANIFEST_PUBLIC_KEY = '[^']*';/", "const MANIFEST_PUBLIC_KEY = '" . $rel_pub( $rel_m ) . "';", (string) file_get_contents( DEVORBA_TEST_ROOT . '/includes/class-updater.php' ), 1 ) );
list( $code, $out ) = devorba_rel_run( 'bash ' . escapeshellarg( $rel_baked . '/bin/release.sh' ) . ' --resign --dry-run', $rel_dry + array( 'DEVORBA_MANIFEST_KEY' => $rel_tmp . '/copy.key' ) );
devorba_assert( 0 !== $code && false !== strpos( $out, 'refuses a real release key' ), 'dry run: a key whose public half is baked into the plugin refused (copied elsewhere)' );

// bin/check-zip.sh: the release zip's shape.
$rel_zip = static function ( array $files ) use ( $rel_tmp ): string {
	$dir = $rel_tmp . '/zip-' . mt_rand();
	mkdir( $dir );
	foreach ( $files as $f ) {
		@mkdir( dirname( $dir . '/' . $f ), 0777, true );
		file_put_contents( $dir . '/' . $f, 'x' );
	}
	$zip = $dir . '.zip';
	exec( 'cd ' . escapeshellarg( $dir ) . ' && zip -qr ' . escapeshellarg( $zip ) . ' . 2>&1' );
	return $zip;
};
list( $code, $out ) = devorba_rel_run( 'bash bin/check-zip.sh ' . escapeshellarg( $rel_zip( array( 'devorbawp/devorbawp.php', 'devorbawp/includes/a.php' ) ) ) );
devorba_assert( 0 === $code && false !== strpos( $out, 'Zip OK' ), 'check-zip: devorbawp/ with devorbawp.php -> OK' );
list( $code, $out ) = devorba_rel_run( 'bash bin/check-zip.sh ' . escapeshellarg( $rel_zip( array( 'devorbawp/devorbawp.php', 'evil.php' ) ) ) );
devorba_assert( 0 !== $code && false !== strpos( $out, 'outside devorbawp/' ), 'check-zip: an entry outside devorbawp/ -> refused' );
list( $code, $out ) = devorba_rel_run( 'bash bin/check-zip.sh ' . escapeshellarg( $rel_zip( array( 'devorbawp/readme.txt' ) ) ) );
devorba_assert( 0 !== $code && false !== strpos( $out, 'no devorbawp/devorbawp.php' ), 'check-zip: no main file -> refused' );
file_put_contents( $rel_tmp . '/bad.zip', 'not a zip' );
list( $code, $out ) = devorba_rel_run( 'bash bin/check-zip.sh ' . escapeshellarg( $rel_tmp . '/bad.zip' ) );
devorba_assert( 0 !== $code && false !== strpos( $out, 'could not read' ), 'check-zip: unreadable zip -> refused' );
list( $code ) = devorba_rel_run( 'bash bin/check-zip.sh ' . escapeshellarg( $rel_tmp . '/missing.zip' ) );
devorba_assert( 0 !== $code, 'check-zip: missing zip -> refused' );
devorba_assert( false !== strpos( (string) file_get_contents( DEVORBA_TEST_ROOT . '/bin/release.sh' ), 'bash bin/check-zip.sh "dist/' ), 'release: the zip is checked before it is signed' );
devorba_assert( false === strpos( (string) file_get_contents( DEVORBA_TEST_ROOT . '/bin/release.sh' ), '--tags' ), 'release: pushes only main and its own tag' );
devorba_assert( false !== strpos( (string) file_get_contents( DEVORBA_TEST_ROOT . '/.gitignore' ), "*.key" ), '.gitignore: key files are never committed' );

// bin/release-stamp.sh: the release time bundled in the zip (release.json, read by
// DeVorba\Admin\PluginRow::bundled_release() for the details window without an offer).
$rel_stamp_dir = $rel_tmp . '/stamp';
mkdir( $rel_stamp_dir );
list( $code, $out ) = devorba_rel_run( 'bash bin/release-stamp.sh ' . escapeshellarg( $rel_stamp_dir ) . ' 9.1.0 2026-12-14T13:42:11Z' );
devorba_assert_eq( $code, 0, 'release-stamp: written' );
devorba_assert_eq( json_decode( (string) @file_get_contents( $rel_stamp_dir . '/release.json' ), true ), array( 'version' => '9.1.0', 'released' => '2026-12-14T13:42:11Z' ), 'release-stamp: version and exact UTC time' );
foreach ( array( '9.1.0 2026-12-14', '9.1.0 2026-12-14T13:42:11+02:00', '9.1 2026-12-14T13:42:11Z', '9.1.0' ) as $rel_args ) {
	list( $code, $out ) = devorba_rel_run( 'bash bin/release-stamp.sh ' . escapeshellarg( $rel_stamp_dir ) . ' ' . $rel_args );
	devorba_assert( 0 !== $code, 'release-stamp: refused: ' . $rel_args );
}
$rel_package = (string) file_get_contents( DEVORBA_TEST_ROOT . '/bin/package.sh' );
devorba_assert( false !== strpos( $rel_package, 'bash bin/release-stamp.sh "$STAGE/devorbawp" "$VERSION" "$DEVORBA_RELEASED"' ), 'package: stamps the zip when DEVORBA_RELEASED is set' );
$rel_script = (string) file_get_contents( DEVORBA_TEST_ROOT . '/bin/release.sh' );
devorba_assert( false !== strpos( $rel_script, 'DEVORBA_RELEASED="$RELEASED" bash bin/package.sh' ), 'release: the zip gets the release time' );
devorba_assert( false !== strpos( $rel_script, 'unzip -p "dist/$SLUG-$HEADER_VERSION.zip" devorbawp/release.json' ), 'release: the stamp in the zip is checked' );
devorba_assert( false !== strpos( $rel_script, '"$REQUIRES_WP" "$REQUIRES_PHP" "$TESTED_WP" "$RELEASED"' ), 'release: the manifest has the same release time' );
devorba_assert( false !== strpos( (string) file_get_contents( DEVORBA_TEST_ROOT . '/.gitignore' ), '/release.json' ), '.gitignore: the stamp is never committed' );

// Uninstall: the updater's network state goes, the anti-rollback counter stays (on purpose).
$rel_un = (string) file_get_contents( DEVORBA_TEST_ROOT . '/uninstall.php' );
devorba_assert( false !== strpos( $rel_un, "delete_site_option( 'devorba_update_state' )" ) && false !== strpos( $rel_un, '{$wpdb->sitemeta}' ) && false !== strpos( $rel_un, '_site_transient_devorba_update_manifest' ), 'uninstall: multisite update state and cache removed' );
devorba_assert( false !== strpos( $rel_un, "'devorba_manifest_issued'" ) && false === strpos( $rel_un, "delete_site_option( 'devorba_manifest_issued' )" ), 'uninstall: devorba_manifest_issued kept' );

devorba_rel_rm( $rel_tmp );
