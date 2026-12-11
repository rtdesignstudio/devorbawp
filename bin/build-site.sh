#!/usr/bin/env bash
# Build the static pages of devorba.rt.md from site/ (a small port of BiscuitWP's build-site.sh).
#
#   bin/build-site.sh [--out <dir>]      default: release/site
#
# Copies site/ to <dir> and fills in:
#   securitate/index.html  <!-- KEYS -->: the three public keys of includes/class-updater.php with
#                          their SHA-256 fingerprints ("încă nesetată" for a placeholder);
#                          {{SIGN_PUBLIC_KEY}}: the release key, for the manual check command;
#                          <!-- REVOKED -->: the `revoked` list of the stable manifest;
#   index.html, en/index.html, ru/index.html
#                          <!-- DOWNLOAD_URL --> and <!-- DOWNLOAD_VERSION -->: the latest stable
#                          zip (releases/latest/download/devorbawp.zip) when a stable manifest
#                          exists, else the beta's release page, else the releases page;
#   manifest-{stable,beta}.json(.sig)  copied from the release state, so one upload of <dir>
#                          publishes the pages and the signed manifests together.
# Everything else in site/ (style.css, assets/, fonts/, favicon.ico, site.webmanifest, .htaccess)
# is copied as it is.
# The release state is DEVORBA_RELEASE_STATE (bin/release.sh --dry-run) or release/.
# <dir> is replaced as a whole; a non-empty <dir> that does not look like a previous build is
# refused, so a wrong --out never deletes anything else. Needs bash and PHP 7.4+.
set -euo pipefail

die() { echo "ERROR: $*" >&2; exit 1; }
usage() { echo "Usage: bin/build-site.sh [--out <dir>]" >&2; exit 1; }

OUT=""
while [ $# -gt 0 ]; do
	case "$1" in
		--out)
			[ $# -ge 2 ] && [ -n "$2" ] || die "--out needs a directory"
			OUT="$2"; shift 2 ;;
		-h|--help) usage ;;
		*) echo "ERROR: unknown argument '$1'" >&2; usage ;;
	esac
done

abs() {
	case "$1" in
		/*) printf '%s\n' "$1" ;;
		*) printf '%s/%s\n' "$(pwd -P)" "$1" ;;
	esac
}
[ -z "$OUT" ] || OUT="$(abs "$OUT")"
[ -z "${DEVORBA_RELEASE_STATE:-}" ] || STATE="$(abs "$DEVORBA_RELEASE_STATE")"

cd "$(dirname "$0")/.."
ROOT="$(pwd -P)"
[ -n "$OUT" ] || OUT="$ROOT/release/site"
[ -n "${DEVORBA_RELEASE_STATE:-}" ] || STATE="$ROOT/release"

command -v php >/dev/null 2>&1 || die "php not found"
for f in index.html en/index.html ru/index.html securitate/index.html style.css assets/site.js site.webmanifest .htaccess; do
	[ -r "$ROOT/site/$f" ] || die "site/$f not found"
done
[ -r "$ROOT/includes/class-updater.php" ] || die "includes/class-updater.php not found"
# Manifests come only from the release state, never from site/.
[ -z "$(find "$ROOT/site" -name 'manifest-*' -print)" ] || die "site/ must not contain manifest-* files"

OUT="${OUT%/}"
[ -n "$OUT" ] || die "--out must not be /"
OUT_PARENT="$(dirname "$OUT")"
mkdir -p "$OUT_PARENT"
OUT="$(cd "$OUT_PARENT" && pwd -P)/$(basename "$OUT")"
case "$OUT" in
	"$ROOT" | "$ROOT/site" | "$ROOT/site/"* | "$ROOT/release" | "$HOME" | /) die "refusing to write the site into $OUT" ;;
esac
case "$ROOT/" in
	"$OUT/"*) die "refusing to write the site into $OUT (it contains the repository)" ;;
esac
[ ! -L "$OUT" ] || die "$OUT is a symlink; refusing to replace it"
[ ! -e "$OUT" ] || [ -d "$OUT" ] || die "$OUT exists and is not a directory"
if [ -d "$OUT" ] && [ -n "$(ls -A "$OUT")" ]; then
	for f in index.html securitate/index.html; do
		[ -f "$OUT/$f" ] || die "$OUT is not empty and does not look like a previous site build; refusing to replace it"
	done
fi

TMP="$OUT_PARENT/.$(basename "$OUT").tmp.$$"
rm -rf "$TMP"
trap 'rm -rf "$TMP"' EXIT
mkdir -p "$TMP"
cp -R "$ROOT/site/." "$TMP/"
find "$TMP" \( -name '.DS_Store' -o -name '._*' -o -name '*.swp' -o -name '*~' \) -type f -delete
for ch in stable beta; do
	if [ -f "$STATE/manifest-$ch.json" ]; then
		[ -f "$STATE/manifest-$ch.json.sig" ] || die "$STATE/manifest-$ch.json has no .sig"
		cp "$STATE/manifest-$ch.json" "$STATE/manifest-$ch.json.sig" "$TMP/"
	fi
done

read -r -d '' PHP_GEN <<'PHP' || true
function fail( $msg ) { fwrite( STDERR, "ERROR: " . $msg . "\n" ); exit( 1 ); }
function h( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8" ); }
function rd( $f ) {
	$c = @file_get_contents( $f );
	if ( false === $c ) { fail( "could not read " . $f ); }
	return $c;
}
function wr( $f, $c ) { if ( false === file_put_contents( $f, $c ) ) { fail( "could not write " . $f ); } }
function fill( $html, $marker, $with, $file ) {
	if ( 1 !== substr_count( $html, $marker ) ) { fail( $file . ": expected the marker " . $marker . " exactly once" ); }
	return str_replace( $marker, $with, $html );
}
function manifest( $f ) {
	if ( ! is_file( $f ) ) { return null; }
	$m = json_decode( rd( $f ), true );
	if ( ! is_array( $m ) || ! isset( $m["version"] ) || ! is_string( $m["version"] ) ) { fail( "unreadable manifest " . $f ); }
	return $m;
}

list( , $dir, $updater, $state ) = $argv;

// Keys, from the plugin.
$src  = rd( $updater );
$keys = array();
foreach ( array( "SIGN_PUBLIC_KEY", "MANIFEST_PUBLIC_KEY", "RESCUE_PUBLIC_KEY" ) as $c ) {
	if ( ! preg_match( "/\bconst\s+" . $c . "\s*=\s*'([^']*)'\s*;/", $src, $m ) ) { fail( $c . " not found in " . $updater ); }
	$raw        = base64_decode( $m[1], true );
	$keys[ $c ] = array( "b64" => $m[1], "fp" => ( false !== $raw && 32 === strlen( $raw ) ) ? hash( "sha256", $raw ) : null );
}
$names = array(
	"SIGN_PUBLIC_KEY"     => array( "Cheia de release", "Semnează pachetele zip." ),
	"MANIFEST_PUBLIC_KEY" => array( "Cheia de manifest", "Semnează manifestele de update." ),
	"RESCUE_PUBLIC_KEY"   => array( "Cheia de rezervă", "Păstrată offline. Poate semna și pachete, și manifeste, dacă una din celelalte chei trebuie înlocuită." ),
);
$rows = "";
foreach ( $names as $c => $t ) {
	$set   = null !== $keys[ $c ]["fp"];
	$rows .= "<tr><th scope=\"row\">" . h( $t[0] ) . "<br><small>" . h( $t[1] ) . "</small></th><td>"
		. ( $set ? "<code>" . h( $keys[ $c ]["b64"] ) . "</code><br><small>SHA-256: <code>" . h( $keys[ $c ]["fp"] ) . "</code></small>" : "<em>încă nesetată</em>" )
		. "</td></tr>\n";
}
$table = "<table>\n<thead><tr><th scope=\"col\">Cheia</th><th scope=\"col\">Cheia publică (base64) și amprenta</th></tr></thead>\n<tbody>\n" . $rows . "</tbody>\n</table>";

$stable  = manifest( $state . "/manifest-stable.json" );
$beta    = manifest( $state . "/manifest-beta.json" );
$revoked = array();
if ( $stable && isset( $stable["revoked"] ) && is_array( $stable["revoked"] ) ) {
	foreach ( $stable["revoked"] as $v ) { if ( is_string( $v ) ) { $revoked[] = "<li><code>" . h( $v ) . "</code></li>"; } }
}
$revoked_html = $revoked ? "<ul>" . implode( "", $revoked ) . "</ul>" : "<p>Momentan niciuna.</p>";

$f    = $dir . "/securitate/index.html";
$html = rd( $f );
$html = fill( $html, "<!-- KEYS -->", $table, $f );
$html = fill( $html, "<!-- REVOKED -->", $revoked_html, $f );
$html = str_replace( "{{SIGN_PUBLIC_KEY}}", null !== $keys["SIGN_PUBLIC_KEY"]["fp"] ? $keys["SIGN_PUBLIC_KEY"]["b64"] : "CHEIA_DE_RELEASE", $html );
wr( $f, $html );

$repo = "https://github.com/rtdesignstudio/devorbawp/releases";
if ( $stable ) {
	$url = $repo . "/latest/download/devorbawp.zip";
	$ver = " " . $stable["version"];
} elseif ( $beta ) {
	$url = $repo . "/tag/v" . rawurlencode( $beta["version"] );
	$ver = " " . $beta["version"] . " (beta)";
} else {
	$url = $repo;
	$ver = "";
}
foreach ( array( "index.html", "en/index.html", "ru/index.html" ) as $page ) {
	$f    = $dir . "/" . $page;
	$html = rd( $f );
	$html = fill( $html, "<!-- DOWNLOAD_URL -->", h( $url ), $f );
	$html = fill( $html, "<!-- DOWNLOAD_VERSION -->", h( $ver ), $f );
	wr( $f, $html );
}
PHP

php -r "$PHP_GEN" -- "$TMP" "$ROOT/includes/class-updater.php" "$STATE"
grep -rl -e '<!-- [A-Z_]* -->' -e '{{[A-Z_]*}}' "$TMP" --include='*.html' >/dev/null && die "a marker was left unfilled"

rm -rf "$OUT"
mv "$TMP" "$OUT"
trap - EXIT
echo "Built $OUT"
