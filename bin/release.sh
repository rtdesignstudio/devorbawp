#!/usr/bin/env bash
# Release DeVorbaWP: signed static manifests on devorba.rt.md, the zip on GitHub Releases of
# rtdesignstudio/devorbawp (ported from BiscuitWP's bin/release.sh).
#
#   bin/release.sh X.Y.Z [--dry-run [--skip-checks]]   build, sign, GitHub prerelease, manifest-beta.json
#   bin/release.sh --promote X.Y.Z [--dry-run]         beta X.Y.Z -> manifest-stable.json, GitHub "latest"
#   bin/release.sh --revoke X.Y.Z [--dry-run]          add X.Y.Z to `revoked` in both manifests, re-sign
#   bin/release.sh --resign [--dry-run]                re-sign both manifests (new issued/expires, +60 days)
#
# Keys (bin/keygen.sh): ~/.config/devorba-release/signing.key (zips) and manifest.key (manifests);
#   the rescue key stays offline. Secret keys are never printed and never written elsewhere.
# --dry-run: no gh, no git tag/push/commit, nothing uploaded; everything goes to dist/. The keys
#   come from DEVORBA_SIGNING_KEY / DEVORBA_MANIFEST_KEY (required: a dry run never signs with the
#   real keys) and the self-checks use the public keys derived from them. The state goes to
#   DEVORBA_RELEASE_STATE, or to dist/state, reseeded from release/ on every run. The public pages
#   go to dist/site. DEVORBA_CHANGELOG replaces README.md as the source of the release notes.
#   --skip-checks (only with --dry-run, only for X.Y.Z) skips the version match and the tests.
# Real path (maintainer only, on main, clean tree): refuses unless the three public keys in
#   includes/class-updater.php are real (base64 of 32 bytes, pairwise distinct), and unless
#   DEVORBA_SERVER_HOST is set; runs bash bin/test.sh; checks every manifest and the zip with the
#   keys baked into the plugin (so a key mismatch never ships); then tags vX.Y.Z, pushes, creates
#   the GitHub (pre)release, commits the new release/ state and release/site ("chore(release):
#   ..."), pushes, and PRINTS the scp command that uploads release/site (pages + manifests) to
#   SERVER_DIR. Nothing is uploaded by this script.
#   DEVORBA_RELEASE_PREFLIGHT_ONLY=1 stops right after the key preflight (tests; only then are
#   DEVORBA_TEST_{MANIFEST,SIGN,RESCUE}_PUB used instead of the baked keys).
# Release notes: the README.md "## Changelog" entries ("### X.Y.Z (YYYY-MM-DD, ...)"), up to and
#   including X.Y.Z, newest first, the last 5; each "- " line and each paragraph is one note.
#
# Recovery: if `gh release create` failed after the tag was pushed, fix the cause (gh auth,
#   network) and rerun the same `bin/release.sh X.Y.Z`: the tag is reused when it points at HEAD
#   (release/ is committed only at the end, so the tree is still clean). If gh left a half-made
#   release, delete it first (`gh release delete vX.Y.Z --repo rtdesignstudio/devorbawp`, keep the
#   tag). A tag pointing elsewhere stops the script; never move a published tag.
#   If `gh release create` succeeded but the chore(release) commit/push failed, do not rerun the
#   release: the new state is already in release/; commit and push it by hand, then upload as
#   printed:  git add release && git commit -m "chore(release): vX.Y.Z (beta)" && git push
set -euo pipefail

REPO="rtdesignstudio/devorbawp"
SLUG="devorbawp"
# Asset of every release, the `package` of the manifests: one devorbawp/ folder inside.
ASSET="devorbawp.zip"
MAIN_FILE="devorbawp.php"
PACKAGE_BASE="https://github.com/rtdesignstudio/devorbawp/releases/download"
TESTED_WP="7.2"
REQUIRES_WP="6.5"
REQUIRES_PHP="7.4"
# Where the printed scp command uploads (the document root of https://devorba.rt.md/). The default
# stays quoted, so ~ is the server's home.
SERVER_DIR="${DEVORBA_SERVER_DIR:-~/domains/devorba.rt.md/public_html}"

usage() {
	echo "Usage: bin/release.sh X.Y.Z [--dry-run [--skip-checks]]" >&2
	echo "       bin/release.sh --promote X.Y.Z [--dry-run]" >&2
	echo "       bin/release.sh --revoke X.Y.Z [--dry-run]" >&2
	echo "       bin/release.sh --resign [--dry-run]" >&2
	exit 1
}
die() { echo "ERROR: $*" >&2; exit 1; }

# ---- Arguments -------------------------------------------------------------
CMD=""
VERSION=""
DRY=0
SKIP=0
while [ $# -gt 0 ]; do
	case "$1" in
		--promote|--revoke)
			[ -z "$CMD" ] && [ $# -ge 2 ] || usage
			CMD="${1#--}"; VERSION="$2"; shift 2 ;;
		--resign)
			[ -z "$CMD" ] || usage
			CMD="resign"; shift ;;
		--dry-run) DRY=1; shift ;;
		--skip-checks) SKIP=1; shift ;;
		-*) usage ;;
		*)
			[ -z "$CMD" ] || usage
			CMD="release"; VERSION="$1"; shift ;;
	esac
done
[ -n "$CMD" ] || usage
if [ "$CMD" != "resign" ]; then
	echo "$VERSION" | grep -Eq '^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$' || die "invalid version '$VERSION' (expected X.Y.Z or X.Y.Z-suffix)"
fi
if [ "$SKIP" = 1 ]; then
	[ "$DRY" = 1 ] || die "--skip-checks is only allowed together with --dry-run"
	[ "$CMD" = "release" ] || die "--skip-checks only applies to a release (X.Y.Z)"
fi

cd "$(dirname "$0")/.."
UPDATER="includes/class-updater.php"
PLUGIN_ROW="includes/admin/class-plugin-row.php"
# Value of a string constant of the updater ('single' or "double" quotes; '' for an empty one).
const_of() { sed -n "s/.*const $1 *= *['\"]\([^'\"]*\)['\"].*/\1/p" "$UPDATER" | head -n 1; }

SIGNING_KEY="${DEVORBA_SIGNING_KEY:-$HOME/.config/devorba-release/signing.key}"
MANIFEST_KEY="${DEVORBA_MANIFEST_KEY:-$HOME/.config/devorba-release/manifest.key}"
UPLOAD="dist/upload"

# ---- Preflight ---------------------------------------------------------------
if [ "$DRY" = 0 ]; then
	MANIFEST_CONST="$(const_of MANIFEST_PUBLIC_KEY)"
	SIGN_CONST="$(const_of SIGN_PUBLIC_KEY)"
	RESCUE_CONST="$(const_of RESCUE_PUBLIC_KEY)"
	if [ "${DEVORBA_RELEASE_PREFLIGHT_ONLY:-}" = "1" ]; then
		[ -z "${DEVORBA_TEST_MANIFEST_PUB+x}" ] || MANIFEST_CONST="$DEVORBA_TEST_MANIFEST_PUB"
		[ -z "${DEVORBA_TEST_SIGN_PUB+x}" ] || SIGN_CONST="$DEVORBA_TEST_SIGN_PUB"
		[ -z "${DEVORBA_TEST_RESCUE_PUB+x}" ] || RESCUE_CONST="$DEVORBA_TEST_RESCUE_PUB"
	fi
	# 0 = three valid 32-byte keys, pairwise distinct; 3 = manifest/sign bad; 2 = rescue bad.
	KEYCHECK=0
	php -r '
		$k = array();
		foreach ( array( 1, 2, 3 ) as $i ) {
			$d = base64_decode( (string) $argv[ $i ], true );
			$k[ $i ] = ( false !== $d && 32 === strlen( $d ) ) ? $d : null;
		}
		if ( null === $k[2] || null === $k[3] || $k[2] === $k[3] ) { exit( 3 ); }
		if ( null === $k[1] || $k[1] === $k[2] || $k[1] === $k[3] ) { exit( 2 ); }
		exit( 0 );
	' -- "$RESCUE_CONST" "$MANIFEST_CONST" "$SIGN_CONST" || KEYCHECK=$?
	[ "$KEYCHECK" != 3 ] || die "MANIFEST_PUBLIC_KEY / SIGN_PUBLIC_KEY in $UPDATER are placeholders or not two distinct 32-byte keys; refusing to publish. Generate them with bin/keygen.sh and paste the public keys in first."
	[ "$KEYCHECK" = 0 ] || die "RESCUE_PUBLIC_KEY in $UPDATER is not a usable key (placeholder, not base64 of 32 bytes, or equal to another key); refusing to publish. Put the rescue public key in first."
	if [ "${DEVORBA_RELEASE_PREFLIGHT_ONLY:-}" = "1" ]; then
		echo "Preflight OK."; exit 0
	fi
	[ -n "${DEVORBA_SERVER_HOST:-}" ] || die "DEVORBA_SERVER_HOST is not set: the SSH host of devorba.rt.md (user@host), used in the printed upload command. Example: DEVORBA_SERVER_HOST=user@host bin/release.sh $*"
	[ -z "${DEVORBA_RELEASE_STATE:-}" ] || die "DEVORBA_RELEASE_STATE is for --dry-run only; the real state lives in release/."
	[ -z "${DEVORBA_CHANGELOG:-}" ] || die "DEVORBA_CHANGELOG is for --dry-run only; a real release reads README.md."
	SERVER_HOST="$DEVORBA_SERVER_HOST"
	STATE="release"
	CHANGELOG="README.md"
	STRICT_DATE=1
else
	CHANGELOG="${DEVORBA_CHANGELOG:-README.md}"
	STRICT_DATE=0
	if [ -n "${DEVORBA_RELEASE_STATE:-}" ]; then
		STATE="$DEVORBA_RELEASE_STATE"
		mkdir -p "$STATE"
		case "$(cd "$STATE" && pwd -P)" in
			"$(pwd -P)/release") die "--dry-run must not write the real release/ state." ;;
		esac
	else
		# Fresh copy of the committed state on every run (never a stale dry run).
		STATE="dist/state"
		rm -rf "$STATE"
		mkdir -p "$STATE"
		cp release/manifest-*.json release/manifest-*.json.sig "$STATE/" 2>/dev/null || true
	fi
	[ -n "${DEVORBA_MANIFEST_KEY:-}" ] || die "--dry-run never signs with the real manifest key: set DEVORBA_MANIFEST_KEY to a test key (bin/keygen.sh manifest --out \$TMPDIR/m.key)."
	if [ "$CMD" = "release" ]; then
		[ -n "${DEVORBA_SIGNING_KEY:-}" ] || die "--dry-run never signs with the real release key: set DEVORBA_SIGNING_KEY to a test key (bin/keygen.sh signing --out \$TMPDIR/s.key)."
	fi
fi

[ -r "$MANIFEST_KEY" ] || die "manifest key not found at $MANIFEST_KEY"
if [ "$CMD" = "release" ]; then
	[ -r "$SIGNING_KEY" ] || die "signing key not found at $SIGNING_KEY"
fi

# ---- Manifest tool (PHP; reads/writes JSON, signs with sodium) --------------
read -r -d '' PHP_TOOL <<'PHP' || true
function fail( $msg ) { fwrite( STDERR, "ERROR: " . $msg . "\n" ); exit( 1 ); }

function secret_key( $file ) {
	$sk = base64_decode( trim( (string) @file_get_contents( $file ) ), true );
	if ( false === $sk || 64 !== strlen( $sk ) ) { fail( "invalid secret key in " . $file ); }
	return $sk;
}

function load_state( $dir, $ch ) {
	$f = $dir . "/manifest-" . $ch . ".json";
	if ( ! is_file( $f ) ) { return null; }
	$m = json_decode( (string) file_get_contents( $f ), true );
	if ( ! is_array( $m ) || ! isset( $m["version"], $m["issued"] ) ) { fail( "unreadable state file " . $f ); }
	return $m;
}

function revoked_union( array $ms ) {
	$all = array();
	foreach ( $ms as $m ) {
		if ( is_array( $m ) && isset( $m["revoked"] ) && is_array( $m["revoked"] ) ) {
			foreach ( $m["revoked"] as $v ) { if ( is_string( $v ) ) { $all[] = $v; } }
		}
	}
	$all = array_values( array_unique( $all ) );
	usort( $all, "version_compare" );
	return $all;
}

/** issued: now, but always strictly after every manifest already written. */
function next_issued( array $ms ) {
	$t = time();
	foreach ( $ms as $m ) {
		if ( is_array( $m ) ) {
			$prev = strtotime( (string) $m["issued"] );
			if ( false !== $prev && $prev >= $t ) { $t = $prev + 1; }
		}
	}
	return $t;
}

/** Plain text of a Markdown line: links become their text, ** __ ` dropped, spaces folded. */
function plain( $s ) {
	$s = preg_replace( "/\[([^\]]*)\]\([^)]*\)/u", "$1", $s );
	$s = str_replace( array( "**", "__", "`" ), "", $s );
	return trim( preg_replace( "/\s+/u", " ", $s ) );
}

/** The plugin's own README changelog parser (DeVorba\Admin\PluginRow::parse_changelog()). */
function load_plugin_code( $root ) {
	if ( ! defined( "ABSPATH" ) ) { define( "ABSPATH", $root . "/" ); }
	require_once $root . "/includes/admin/class-plugin-row.php";
	require_once $root . "/includes/class-updater.php";
}

/** Notes of the last 5 changelog entries up to and including $version, newest first. */
function notes( $root, $file, $version, $strict ) {
	if ( ! is_readable( $file ) ) { fail( "changelog not found at " . $file ); }
	load_plugin_code( $root );
	$entries = DeVorba\Admin\PluginRow::parse_changelog( (string) file_get_contents( $file ) );
	$found   = null;
	$list    = array();
	foreach ( $entries as $e ) {
		$items = array();
		$para  = "";
		foreach ( array_merge( $e["lines"], array( "" ) ) as $line ) {
			$t = trim( $line );
			if ( "" === $t || 0 === strpos( $t, "- " ) ) {
				if ( "" !== $para ) { $items[] = plain( $para ); $para = ""; }
				if ( "" !== $t ) { $items[] = plain( substr( $t, 2 ) ); }
				continue;
			}
			$para .= " " . $t;
		}
		$items = array_values( array_filter( $items, "strlen" ) );
		$note  = array( "version" => $e["version"], "date" => $e["date"], "items" => $items );
		if ( $e["version"] === $version ) { $found = $note; }
		if ( version_compare( $e["version"], $version, "<=" ) ) { $list[] = $note; }
	}
	if ( null === $found ) {
		fail( "the README.md changelog has no entry \"### " . $version . " (YYYY-MM-DD, ...)\" (" . $file . "); add it before releasing." );
	}
	if ( $strict && ! ( preg_match( "/^(\d{4})-(\d{2})-(\d{2})$/", $found["date"], $dm ) && checkdate( (int) $dm[2], (int) $dm[3], (int) $dm[1] ) ) ) {
		fail( "the changelog entry " . $version . " has no release date (YYYY-MM-DD) in its heading; set it first." );
	}
	if ( ! $found["items"] ) { fail( "the changelog entry " . $version . " has no items." ); }
	usort( $list, function ( $a, $b ) { return version_compare( $b["version"], $a["version"] ); } );
	return array_slice( $list, 0, 5 );
}

/** Set channel/issued/expires, encode, sign, write to $upload. */
function write_manifest( array $m, $ch, $issued, $sk, $upload ) {
	$m["channel"] = $ch;
	$m["issued"]  = gmdate( "Y-m-d\TH:i:s\Z", $issued );
	$m["expires"] = gmdate( "Y-m-d\TH:i:s\Z", $issued + 60 * 86400 );
	$order = array( "format", "slug", "channel", "version", "package", "sha256", "signature", "requires_wp", "requires_php", "tested_wp", "released", "issued", "expires", "revoked", "notes" );
	$out   = array();
	foreach ( $order as $k ) { if ( array_key_exists( $k, $m ) ) { $out[ $k ] = $m[ $k ]; } }
	$json = json_encode( $out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
	if ( false === $json ) { fail( "could not encode the " . $ch . " manifest" ); }
	$json .= "\n";
	if ( strlen( $json ) >= 65536 ) { fail( "the " . $ch . " manifest is 64 KB or more" ); }
	$f = $upload . "/manifest-" . $ch . ".json";
	if ( false === file_put_contents( $f, $json ) ) { fail( "could not write " . $f ); }
	if ( false === file_put_contents( $f . ".sig", base64_encode( sodium_crypto_sign_detached( $json, $sk ) ) . "\n" ) ) { fail( "could not write " . $f . ".sig" ); }
	echo "Wrote " . $f . " (" . $m["version"] . ", issued " . $out["issued"] . ")\n";
}

$a    = $argv;
$op   = isset( $a[1] ) ? $a[1] : "";
$root = getcwd();

if ( "pubkey" === $op ) { // pubkey <secret key file>: the matching public key.
	echo base64_encode( sodium_crypto_sign_publickey_from_secretkey( secret_key( $a[2] ) ) ), "\n";
	exit( 0 );
}
if ( "notes" === $op ) { // notes <changelog> <version> <strict>
	notes( $root, $a[2], $a[3], "1" === $a[4] );
	exit( 0 );
}
if ( "prefix" === $op ) { // prefix <package base>/: must be DeVorba\Updater::PACKAGE_PREFIX.
	load_plugin_code( $root );
	exit( $a[2] === DeVorba\Updater::PACKAGE_PREFIX ? 0 : 1 );
}
if ( "verify" === $op ) { // verify <upload> <manifest pub> <sign pub> <zip|-> <channel>...
	load_plugin_code( $root );
	foreach ( array_slice( $a, 6 ) as $ch ) {
		$f = $a[2] . "/manifest-" . $ch . ".json";
		$r = DeVorba\Updater::evaluate_manifest( (string) file_get_contents( $f ), (string) file_get_contents( $f . ".sig" ), $ch, array( "version" => "", "now" => time() ), array( $a[3] ) );
		if ( "ok" !== $r["status"] ) { fail( $f . " does not verify against the manifest public key (" . $r["status"] . ")" ); }
		if ( "-" !== $a[5] && ! DeVorba\Updater::verify_package( $a[5], $r["manifest"], array( $a[4] ) ) ) {
			fail( $a[5] . " does not match the " . $ch . " manifest (sha256 or release-key signature)" );
		}
		echo "Verified " . $f . "\n";
	}
	exit( 0 );
}

// Writing ops: <op> <state> <upload> <manifest key> ...
$state   = $a[2];
$upload  = $a[3];
$sk      = secret_key( $a[4] );
$beta    = load_state( $state, "beta" );
$stable  = load_state( $state, "stable" );
$issued  = next_issued( array( $beta, $stable ) );
$revoked = revoked_union( array( $beta, $stable ) );

if ( "release" === $op ) { // release ... <changelog> <strict> <version> <zip> <zip.sig> <package url> <req wp> <req php> <tested wp> <released>
	$version = $a[7];
	// The release time stamped in the zip (release.json); never after issued.
	if ( ! isset( $a[14] ) || ! preg_match( "/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/", $a[14] ) ) { fail( "invalid release time " . ( isset( $a[14] ) ? $a[14] : "(none)" ) ); }
	$released = min( (int) strtotime( $a[14] ), $issued );
	if ( in_array( $version, $revoked, true ) ) { fail( $version . " is revoked; release a new version number." ); }
	foreach ( array( "beta" => $beta, "stable" => $stable ) as $ch => $m ) {
		if ( $m && version_compare( $version, $m["version"], "<=" ) ) { fail( $version . " is not newer than " . $m["version"] . " in the " . $ch . " manifest." ); }
	}
	$m = array(
		"format"       => 1,
		"slug"         => "devorbawp",
		"version"      => $version,
		"package"      => $a[10],
		"sha256"       => hash_file( "sha256", $a[8] ),
		"signature"    => trim( (string) file_get_contents( $a[9] ) ),
		"requires_wp"  => $a[11],
		"requires_php" => $a[12],
		"tested_wp"    => $a[13],
		"released"     => gmdate( "Y-m-d\TH:i:s\Z", $released ),
		"revoked"      => $revoked,
		"notes"        => notes( $root, $a[5], $version, "1" === $a[6] ),
	);
	write_manifest( $m, "beta", $issued, $sk, $upload );
	exit( 0 );
}
if ( "promote" === $op ) { // promote ... <version>
	$version = $a[5];
	if ( ! $beta || $beta["version"] !== $version ) { fail( "can only promote the current beta version (" . ( $beta ? $beta["version"] : "none" ) . "), not " . $version . "." ); }
	if ( in_array( $version, $revoked, true ) ) { fail( $version . " is revoked; it cannot be promoted." ); }
	if ( $stable && version_compare( $version, $stable["version"], "<=" ) ) { fail( $version . " is not newer than stable " . $stable["version"] . "." ); }
	$m            = $beta;
	$m["revoked"] = $revoked;
	write_manifest( $m, "stable", $issued, $sk, $upload );
	exit( 0 );
}
if ( "revoke" === $op ) { // revoke ... <version>
	$version = $a[5];
	if ( ! $beta && ! $stable ) { fail( "no manifests in " . $state . "; nothing to revoke." ); }
	if ( $stable && $stable["version"] === $version ) {
		$fix = $beta && version_compare( $beta["version"], $version, ">" ) && ! in_array( $beta["version"], $revoked, true );
		if ( ! $fix ) { fail( $version . " is the stable version and there is no newer beta: release and promote the fix first." ); }
	}
	$revoked[] = $version;
	$revoked   = revoked_union( array( array( "revoked" => $revoked ) ) );
	foreach ( array( "beta" => $beta, "stable" => $stable ) as $ch => $m ) {
		if ( $m ) {
			$m["revoked"] = $revoked;
			write_manifest( $m, $ch, $issued, $sk, $upload );
		}
	}
	exit( 0 );
}
if ( "resign" === $op ) {
	if ( ! $beta && ! $stable ) { fail( "no manifests in " . $state . "; nothing to re-sign." ); }
	foreach ( array( "beta" => $beta, "stable" => $stable ) as $ch => $m ) {
		if ( $m ) {
			$m["revoked"] = $revoked;
			write_manifest( $m, $ch, $issued, $sk, $upload );
		}
	}
	exit( 0 );
}
fail( "unknown operation " . $op );
PHP
mtool() { php -r "$PHP_TOOL" -- "$@"; }

# Public keys for the self-checks: derived from the test keys in --dry-run, baked into the plugin
# on the real path (so a key mismatch never ships).
if [ "$DRY" = 1 ]; then
	MANIFEST_PUB="$(mtool pubkey "$MANIFEST_KEY")"
	SIGN_PUB=""
	[ "$CMD" != "release" ] || SIGN_PUB="$(mtool pubkey "$SIGNING_KEY")"
	# A dry run must never be signed with a real key: not from the real key folder, and no key
	# whose public half is baked into the plugin.
	REAL_DIR="$(cd "$HOME/.config/devorba-release" 2>/dev/null && pwd -P || echo "$HOME/.config/devorba-release")"
	for KEY_FILE in "$MANIFEST_KEY" "$SIGNING_KEY"; do
		[ "$KEY_FILE" != "$SIGNING_KEY" ] || [ "$CMD" = "release" ] || continue
		KEY_DIR="$(cd "$(dirname "$KEY_FILE")" && pwd -P)"
		[ "$KEY_DIR" != "$REAL_DIR" ] || die "--dry-run refuses keys from $REAL_DIR (the real release keys): use test keys elsewhere."
	done
	for BAKED in "$(const_of SIGN_PUBLIC_KEY)" "$(const_of MANIFEST_PUBLIC_KEY)" "$(const_of RESCUE_PUBLIC_KEY)"; do
		[ -n "$BAKED" ] || continue
		[ "$BAKED" != "$MANIFEST_PUB" ] && [ "$BAKED" != "$SIGN_PUB" ] || die "--dry-run refuses a real release key (its public key is in $UPDATER): use test keys."
	done
else
	MANIFEST_PUB="$MANIFEST_CONST"
	SIGN_PUB="$SIGN_CONST"
fi

# ---- Real path: branch, clean tree ------------------------------------------
if [ "$DRY" = 0 ]; then
	[ "$(git rev-parse --abbrev-ref HEAD)" = "main" ] || die "not on main (on '$(git rev-parse --abbrev-ref HEAD)'); releases are made from main only."
	[ -z "$(git status --porcelain)" ] || die "working tree not clean. Commit or stash first."
fi

# ---- Release: checks, build, sign -------------------------------------------
if [ "$CMD" = "release" ]; then
	# The manifest package URL must start with DeVorba\Updater::PACKAGE_PREFIX.
	mtool prefix "$PACKAGE_BASE/" || die "PACKAGE_BASE must be DeVorba\\Updater::PACKAGE_PREFIX in $UPDATER, got '$PACKAGE_BASE/'."
	HEADER_VERSION="$(sed -n 's/^ \* Version: *//p' "$MAIN_FILE")"
	if [ "$SKIP" = 0 ]; then
		[ "$HEADER_VERSION" = "$VERSION" ] || die "plugin header Version is '$HEADER_VERSION', expected '$VERSION'. Bump it (and DEVORBA_VERSION, package.json) first."
		grep -q "define( 'DEVORBA_VERSION', '$VERSION' );" "$MAIN_FILE" || die "DEVORBA_VERSION does not match '$VERSION'."
	fi

	# Fail early (before the tests and the build) when the changelog entry is missing.
	mtool notes "$CHANGELOG" "$VERSION" "$STRICT_DATE"

	if [ "$SKIP" = 0 ]; then
		TEST_LOG="$(mktemp -t devorba-release-tests.XXXXXX)"
		if ! bash bin/test.sh >"$TEST_LOG" 2>&1; then
			tail -20 "$TEST_LOG"
			die "tests failed (bash bin/test.sh)."
		fi
		echo "Tests passed."
	fi

	# The release zip (bin/package.sh: only the run-time files, one devorbawp/ folder), as the asset,
	# stamped with the release time (release.json, read by the details window); the manifest gets
	# the same time.
	RELEASED="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
	DEVORBA_RELEASED="$RELEASED" bash bin/package.sh
	[ -f "dist/$SLUG-$HEADER_VERSION.zip" ] || die "bin/package.sh did not write dist/$SLUG-$HEADER_VERSION.zip"
	[ "$(unzip -p "dist/$SLUG-$HEADER_VERSION.zip" devorbawp/release.json 2>/dev/null)" = "{\"version\":\"$HEADER_VERSION\",\"released\":\"$RELEASED\"}" ] || die "the release zip has no release.json stamp for $HEADER_VERSION at $RELEASED"
	bash bin/check-zip.sh "dist/$SLUG-$HEADER_VERSION.zip" || die "the release zip failed its check (bin/check-zip.sh)"
	rm -f "dist/$ASSET" "dist/$ASSET.sig"
	cp "dist/$SLUG-$HEADER_VERSION.zip" "dist/$ASSET"

	# Detached Ed25519 signature of the zip with the release key (uploaded as devorbawp.zip.sig).
	php -r '
		$sk = base64_decode( trim( file_get_contents( $argv[1] ) ), true );
		if ( false === $sk || 64 !== strlen( $sk ) ) { fwrite( STDERR, "ERROR: invalid signing key\n" ); exit( 1 ); }
		$zip = file_get_contents( $argv[2] );
		if ( false === $zip || false === file_put_contents( $argv[2] . ".sig", base64_encode( sodium_crypto_sign_detached( $zip, $sk ) ) . "\n" ) ) { fwrite( STDERR, "ERROR: could not write the signature\n" ); exit( 1 ); }
	' -- "$SIGNING_KEY" "dist/$ASSET"
	echo "Built and signed dist/$ASSET (+ .sig)"
fi

# ---- Manifests -> dist/upload, then verify with the plugin's own code -------
rm -rf "$UPLOAD"
mkdir -p "$UPLOAD"
case "$CMD" in
	release)
		mtool release "$STATE" "$UPLOAD" "$MANIFEST_KEY" "$CHANGELOG" "$STRICT_DATE" "$VERSION" \
			"dist/$ASSET" "dist/$ASSET.sig" \
			"$PACKAGE_BASE/v$VERSION/$ASSET" \
			"$REQUIRES_WP" "$REQUIRES_PHP" "$TESTED_WP" "$RELEASED"
		mtool verify "$UPLOAD" "$MANIFEST_PUB" "$SIGN_PUB" "dist/$ASSET" beta ;;
	promote)
		mtool promote "$STATE" "$UPLOAD" "$MANIFEST_KEY" "$VERSION"
		mtool verify "$UPLOAD" "$MANIFEST_PUB" "-" "-" stable ;;
	revoke|resign)
		if [ "$CMD" = "revoke" ]; then
			mtool revoke "$STATE" "$UPLOAD" "$MANIFEST_KEY" "$VERSION"
		else
			mtool resign "$STATE" "$UPLOAD" "$MANIFEST_KEY"
		fi
		CHANNELS=""
		[ ! -f "$UPLOAD/manifest-beta.json" ] || CHANNELS="beta"
		[ ! -f "$UPLOAD/manifest-stable.json" ] || CHANNELS="$CHANNELS stable"
		# shellcheck disable=SC2086
		mtool verify "$UPLOAD" "$MANIFEST_PUB" "-" "-" $CHANNELS ;;
esac

save_state() {
	mkdir -p "$STATE"
	cp "$UPLOAD"/manifest-*.json "$UPLOAD"/manifest-*.json.sig "$STATE/"
}

if [ "$DRY" = 1 ]; then
	save_state
	DEVORBA_RELEASE_STATE="$STATE" bin/build-site.sh --out dist/site >/dev/null
	echo "Built the public pages in dist/site (dry run)."
	echo "Dry run: nothing tagged, pushed, committed, published or uploaded. State in $STATE/, manifests in $UPLOAD/, pages in dist/site/."
	echo "A real run would print:  scp -r release/site/. <DEVORBA_SERVER_HOST>:$SERVER_DIR/"
	echo "DRY RUN: do not upload these files (test keys)."
	exit 0
fi

# ---- Real path: preflight site build, then GitHub, state commit --------------
# The pages are built once before anything irreversible (tag, push, gh).
PREFLIGHT_STATE="dist/state-preflight"
rm -rf "$PREFLIGHT_STATE"
mkdir -p "$PREFLIGHT_STATE"
cp release/manifest-*.json release/manifest-*.json.sig "$PREFLIGHT_STATE/" 2>/dev/null || true
cp "$UPLOAD"/manifest-*.json "$UPLOAD"/manifest-*.json.sig "$PREFLIGHT_STATE/"
DEVORBA_RELEASE_STATE="$PREFLIGHT_STATE" bin/build-site.sh --out dist/site-preflight >/dev/null || die "site build failed; nothing was published"

case "$CMD" in
	release)
		if git rev-parse -q --verify "refs/tags/v$VERSION" >/dev/null; then
			[ "$(git rev-list -n 1 "v$VERSION")" = "$(git rev-parse HEAD)" ] || die "tag v$VERSION already exists and does not point at HEAD; never move a published tag."
			echo "Tag v$VERSION already at HEAD; reusing it."
		else
			git tag "v$VERSION"
		fi
		git push -q origin main "refs/tags/v$VERSION"
		gh release create "v$VERSION" "dist/$ASSET" "dist/$ASSET.sig" --repo "$REPO" \
			--title "v$VERSION" --generate-notes --prerelease
		MSG="chore(release): v$VERSION (beta)" ;;
	promote)
		gh release edit "v$VERSION" --repo "$REPO" --prerelease=false --latest
		MSG="chore(release): promote v$VERSION to stable" ;;
	revoke)
		MSG="chore(release): revoke v$VERSION" ;;
	resign)
		MSG="chore(release): re-sign manifests" ;;
esac

save_state
bin/build-site.sh --out release/site
git add release
git commit -q -m "$MSG"
git push -q origin main
echo "Done: $MSG"
echo
echo "Upload the pages and the signed manifests (run it yourself):"
echo "  scp -r release/site/. $SERVER_HOST:$SERVER_DIR/"
