#!/usr/bin/env bash
# Generate an Ed25519 key pair for DeVorbaWP updates (ported from BiscuitWP; new keys, never
# BiscuitWP's).
#   bin/keygen.sh manifest            -> ~/.config/devorba-release/manifest.key (signs the manifests)
#   bin/keygen.sh signing             -> ~/.config/devorba-release/signing.key  (signs the zips)
#   bin/keygen.sh rescue --out <path> -> <path>, kept offline (may sign either, if a key must be replaced)
# --out <path> writes another file (any type). Writes the base64 SECRET key (64 bytes, sodium
# format) with chmod 600, refuses to overwrite an existing file and prints only the PUBLIC key,
# with the constant of includes/class-updater.php it goes into.
set -euo pipefail

usage() { echo "Usage: bin/keygen.sh <manifest|signing> [--out <path>]  |  bin/keygen.sh rescue --out <path>" >&2; exit 1; }

TYPE="${1:-}"
case "$TYPE" in
	manifest|signing|rescue) ;;
	*) usage ;;
esac
shift

OUT=""
while [ $# -gt 0 ]; do
	case "$1" in
		--out) [ $# -ge 2 ] && [ -n "$2" ] || usage; OUT="$2"; shift 2 ;;
		*) usage ;;
	esac
done
if [ -z "$OUT" ]; then
	# The rescue key never lives next to the other two: it is kept offline.
	[ "$TYPE" != "rescue" ] || { echo "ERROR: the rescue key needs --out <path> on offline storage (not ~/.config/devorba-release)." >&2; exit 1; }
	OUT="$HOME/.config/devorba-release/$TYPE.key"
fi

if [ -e "$OUT" ]; then
	echo "ERROR: $OUT already exists; refusing to overwrite a key." >&2; exit 1
fi

DIR="$(dirname "$OUT")"
if [ ! -d "$DIR" ]; then
	( umask 077 && mkdir -p "$DIR" )
fi

umask 077
PUB="$(php -r '
	if ( ! function_exists( "sodium_crypto_sign_keypair" ) ) { fwrite( STDERR, "ERROR: PHP sodium extension missing\n" ); exit( 1 ); }
	$kp = sodium_crypto_sign_keypair();
	$fh = fopen( $argv[1], "x" );
	if ( false === $fh ) { fwrite( STDERR, "ERROR: cannot create " . $argv[1] . "\n" ); exit( 1 ); }
	fwrite( $fh, base64_encode( sodium_crypto_sign_secretkey( $kp ) ) . "\n" );
	fclose( $fh );
	chmod( $argv[1], 0600 );
	echo base64_encode( sodium_crypto_sign_publickey( $kp ) ), "\n";
' "$OUT")"

case "$TYPE" in
	manifest) CONST="MANIFEST_PUBLIC_KEY" ;;
	signing) CONST="SIGN_PUBLIC_KEY" ;;
	rescue) CONST="RESCUE_PUBLIC_KEY" ;;
esac
echo "Secret key written to $OUT (chmod 600). Back it up in the password manager; never commit it."
echo "Public key (DeVorba\\Updater::$CONST in includes/class-updater.php):"
echo "$PUB"
