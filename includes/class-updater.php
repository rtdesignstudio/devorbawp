<?php
/**
 * Signed updates from static manifests on devorba.rt.md, ported from BiscuitWP's updater.
 *
 * No application server, no token, nothing that identifies the site: the plugin downloads
 * manifest-<channel>.json and its detached Ed25519 signature (.json.sig), uses the manifest only
 * if the signature verifies with a key baked in below, and installs a package only if it is the
 * exact URL of that manifest (under PACKAGE_PREFIX, GitHub Releases of rtdesignstudio/devorbawp)
 * and both its sha256 and its own Ed25519 signature match the manifest. The native WordPress
 * update flow does the rest (the Update URI header routes the check to
 * update_plugins_devorba.rt.md); wordpress.org is never asked about the plugin.
 *
 * Until the maintainer has generated the release keys (bin/keygen.sh) and pasted the public keys
 * below, the keys are empty placeholders: keys_configured() is false, nothing is fetched and no
 * update is ever offered, and bin/release.sh refuses to publish.
 *
 * The file also loads without WordPress (bin/release.sh requires it to check what it signed with
 * the plugin's own code): the pure methods use no WordPress function.
 *
 * @package DeVorba
 */

namespace DeVorba;

defined( 'ABSPATH' ) || exit;

class Updater {

	const SLUG = 'devorbawp';

	/** Static manifest host (manifest-<channel>.json + .json.sig). */
	const BASE = 'https://devorba.rt.md/';
	/** Every package URL in a manifest must start with this (byte-exact). */
	const PACKAGE_PREFIX = 'https://github.com/rtdesignstudio/devorbawp/releases/download/';

	/**
	 * Ed25519 public key of the update packages (bin/release.sh signs the zip with the matching
	 * secret key, ~/.config/devorba-release/signing.key). Placeholder until set.
	 */
	const SIGN_PUBLIC_KEY = 'JqCb6D4ce1LvyRTdwHNQEDnHpH1CZ/GUOSmMa4TH1ww=';
	/**
	 * Ed25519 public key of the manifests (~/.config/devorba-release/manifest.key). Placeholder
	 * until set.
	 */
	const MANIFEST_PUBLIC_KEY = 'Rb5bqST7prPRKDxF+7qA2t4uycYLvmhpT2PAIuSyzT0=';
	/** Offline emergency key: may sign packages or manifests. Placeholder until set. */
	const RESCUE_PUBLIC_KEY = 'iar2Ex3AMaPUSgd5GrOv0paKjYemBVAYSx+hddMrVYs=';

	/** A manifest is valid for at most this many days after `issued`. */
	const EXPIRY_DAYS = 60;
	/** Manifests (and signatures) this large or larger are rejected unread. */
	const MAX_MANIFEST = 65536;
	/** Defensive cap on the update package size: 25 MB. */
	const MAX_DOWNLOAD = 26214400;
	/** Manifest request timeout, seconds. */
	const MANIFEST_TIMEOUT = 15;
	/** Cache lifetimes: 6 hours after a usable manifest, 1 hour after a failure. */
	const CACHE_TTL_OK   = 21600;
	const CACHE_TTL_FAIL = 3600;

	/**
	 * Prefix of the site transient holding the raw manifest + signature, or a failure; cache_key()
	 * appends the md5 of the manifest URL, so another channel or DEVORBA_UPDATE_BASE never reads it.
	 */
	const CACHE_KEY = 'devorba_update_manifest';
	/** Site option: highest `issued` timestamp seen per channel (anti-rollback). */
	const ISSUED_OPTION = 'devorba_manifest_issued';
	/** Site option: the state behind the admin notices (expired, revoked_installed, no_sodium). */
	const STATE_OPTION = 'devorba_update_state';
	/** Public page explaining how updates are signed and verified. */
	const SECURITY_URL = 'https://devorba.rt.md/securitate/';

	/** Why a check found nothing usable (fetch_manifest()'s `reason`). */
	const REASONS = array( 'keys', 'sodium', 'network', 'invalid', 'expired' );

	/**
	 * Test seam, @internal: manifest_keys / package_keys (arrays), sodium (bool), now (int),
	 * version (string, the installed version), file (string, the plugin basename). Honoured only
	 * while the test runner's DEVORBA_TESTING constant is true; there is no filter or option.
	 *
	 * @internal
	 * @var array
	 */
	public static $test_seam = array();

	public static function register(): void {
		add_filter( 'update_plugins_devorba.rt.md', array( __CLASS__, 'update_check' ), 10, 4 );
		add_filter( 'upgrader_pre_download', array( __CLASS__, 'verified_download' ), 10, 4 );
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'fix_source_dir' ), 10, 4 );
	}

	private static function seam( string $key ) {
		if ( isset( self::$test_seam[ $key ] ) && defined( 'DEVORBA_TESTING' ) && DEVORBA_TESTING ) {
			return self::$test_seam[ $key ];
		}
		return null;
	}

	/** The plugin's basename as WordPress loaded it (devorbawp/devorbawp.php on most sites). */
	public static function file(): string {
		$seam = self::seam( 'file' );
		if ( null !== $seam ) {
			return (string) $seam;
		}
		return plugin_basename( DEVORBA_FILE );
	}

	/** Is $plugin_file this plugin? */
	public static function owns( $plugin_file ): bool {
		return is_string( $plugin_file ) && '' !== $plugin_file && self::file() === $plugin_file;
	}

	/** The installed version (the plugin header, DEVORBA_VERSION). */
	public static function installed_version(): string {
		$seam = self::seam( 'version' );
		if ( null !== $seam ) {
			return (string) $seam;
		}
		return defined( 'DEVORBA_VERSION' ) ? (string) DEVORBA_VERSION : '';
	}

	/**
	 * Pure: does $url start with PACKAGE_PREFIX (byte-exact, case-sensitive)? Refused first:
	 * percent-escapes (WordPress's HTTP layer decodes %2e%2e and removes dot segments), "..",
	 * query, fragment, backslash, whitespace and control characters. Asset URLs never have them.
	 */
	public static function is_package_url( $url ): bool {
		if ( ! is_string( $url ) || preg_match( '/[?#%\\\\\s\x00-\x1f\x7f]/', $url ) || false !== strpos( $url, '..' ) ) {
			return false;
		}
		return 0 === strpos( $url, self::PACKAGE_PREFIX );
	}

	/** Pure: 'beta' only for exactly 'beta'; anything else is 'stable'. */
	public static function channel_from( $value ): string {
		return ( 'beta' === $value ) ? 'beta' : 'stable';
	}

	/** The update channel: DEVORBA_UPDATE_CHANNEL ('beta'), stable otherwise. */
	public static function channel(): string {
		return self::channel_from( defined( 'DEVORBA_UPDATE_CHANNEL' ) ? DEVORBA_UPDATE_CHANNEL : null );
	}

	/** The site transient of the current manifest URL (host and channel). */
	public static function cache_key(): string {
		return self::CACHE_KEY . '_' . md5( self::manifest_url( self::channel() ) );
	}

	/** The manifest URL of a channel (unknown channels map to stable). */
	public static function manifest_url( string $channel ): string {
		return self::base( defined( 'DEVORBA_UPDATE_BASE' ) ? DEVORBA_UPDATE_BASE : null ) . 'manifest-' . self::channel_from( $channel ) . '.json';
	}

	/**
	 * Pure: the manifest host. An override (DEVORBA_UPDATE_BASE, for staging) counts only when it
	 * is a non-empty https:// URL; it never changes the keys or PACKAGE_PREFIX, so a staging host
	 * still has to serve manifests signed with the real keys.
	 */
	public static function base( $override ): string {
		if ( is_string( $override ) && '' !== trim( $override ) && 0 === stripos( trim( $override ), 'https://' ) ) {
			return rtrim( trim( $override ), '/' ) . '/';
		}
		return self::BASE;
	}

	/**
	 * Arguments of every update request: an anonymous user-agent (WordPress's default one carries
	 * the site URL), no extra headers, unsafe URLs rejected.
	 */
	public static function request_args( int $timeout ): array {
		return array(
			'timeout'            => $timeout,
			'redirection'        => 5,
			'user-agent'         => 'DeVorbaWP/' . ( defined( 'DEVORBA_VERSION' ) ? DEVORBA_VERSION : '0' ),
			'headers'            => array(),
			'reject_unsafe_urls' => true,
		);
	}

	/** Pure: the 32-byte keys among $keys_b64 (placeholders and junk dropped). */
	private static function usable_keys( array $keys_b64 ): array {
		$out = array();
		foreach ( $keys_b64 as $key_b64 ) {
			if ( ! is_string( $key_b64 ) || '' === $key_b64 ) {
				continue;
			}
			$pk = base64_decode( $key_b64, true );
			if ( false !== $pk && 32 === strlen( $pk ) ) {
				$out[] = $pk;
			}
		}
		return $out;
	}

	/**
	 * Pure: is $data signed (detached Ed25519, base64 $sig_b64) by any of $keys_b64? Keys that are
	 * not base64 of 32 bytes (the placeholders) are skipped. Never throws.
	 */
	public static function verify_detached( $data, $sig_b64, array $keys_b64 ): bool {
		if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) || ! is_string( $data ) || ! is_string( $sig_b64 ) ) {
			return false;
		}
		$sig = base64_decode( trim( $sig_b64 ), true );
		if ( false === $sig || 64 !== strlen( $sig ) ) {
			return false;
		}
		foreach ( self::usable_keys( $keys_b64 ) as $pk ) {
			try {
				if ( sodium_crypto_sign_verify_detached( $sig, $data, $pk ) ) {
					return true;
				}
			} catch ( \Throwable $e ) {
				continue;
			}
		}
		return false;
	}

	/** Pure: strict ISO 8601 UTC ("YYYY-MM-DDTHH:MM:SSZ") to a timestamp; false when unreadable. */
	private static function parse_time( $value ) {
		if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $value ) ) {
			return false;
		}
		$ts = strtotime( $value );
		if ( false === $ts ) {
			return false;
		}
		// Round trip: rejects dates PHP silently normalises (2027-02-30, 24:00:00).
		return ( gmdate( 'Y-m-d\TH:i:s\Z', (int) $ts ) === $value ) ? (int) $ts : false;
	}

	private static function result( string $status, string $reason ): array {
		return array(
			'status'            => $status,
			'reason'            => $reason,
			'manifest'          => null,
			'offer'             => false,
			'revoked_installed' => false,
			'issued'            => 0,
		);
	}

	/**
	 * Pure: verify and evaluate a manifest.
	 *
	 * @param string     $json    Exact bytes of manifest-<channel>.json.
	 * @param string     $sig_b64 Contents of the .json.sig file.
	 * @param string     $channel The channel that was requested.
	 * @param array      $env     version, php, wp, now (int), issued_seen (int, this channel only).
	 * @param array|null $keys    Manifest keys; null = MANIFEST_PUBLIC_KEY + RESCUE_PUBLIC_KEY.
	 * @return array status ('invalid'|'expired'|'ok'), reason ('' when ok), manifest (array|null),
	 *               offer (bool), revoked_installed (bool), issued (int, 0 when invalid).
	 */
	public static function evaluate_manifest( $json, $sig_b64, $channel, array $env, ?array $keys = null ): array {
		$invalid = self::result( 'invalid', 'invalid' );
		if ( null === $keys ) {
			$keys = array( self::MANIFEST_PUBLIC_KEY, self::RESCUE_PUBLIC_KEY );
		}
		if ( ! is_string( $json ) || strlen( $json ) >= self::MAX_MANIFEST ) {
			return $invalid;
		}
		if ( ! self::verify_detached( $json, (string) $sig_b64, $keys ) ) {
			return $invalid;
		}
		$m = json_decode( $json, true );
		if ( ! is_array( $m ) ) {
			return $invalid;
		}
		if ( ! isset( $m['format'] ) || 1 !== $m['format'] ) {
			return $invalid;
		}
		if ( ! isset( $m['slug'] ) || self::SLUG !== $m['slug'] ) {
			return $invalid;
		}
		if ( ! isset( $m['channel'] ) || ! is_string( $channel ) || $channel !== $m['channel'] ) {
			return $invalid;
		}
		if ( ! isset( $m['package'] ) || ! self::is_package_url( $m['package'] ) ) {
			return $invalid;
		}
		if ( ! isset( $m['version'] ) || ! is_string( $m['version'] ) || ! preg_match( '/^[0-9A-Za-z.+-]+$/', $m['version'] ) ) {
			return $invalid;
		}
		// The package is the release of this very version (…/download/v<version>/devorbawp.zip).
		if ( false === strpos( $m['package'], '/v' . $m['version'] . '/' ) ) {
			return $invalid;
		}
		foreach ( array( 'requires_wp', 'requires_php', 'tested_wp' ) as $field ) {
			if ( isset( $m[ $field ] ) && ( ! is_string( $m[ $field ] ) || ! preg_match( '/^\d+(\.\d+){0,2}$/', $m[ $field ] ) ) ) {
				return $invalid;
			}
		}
		if ( ! isset( $m['sha256'] ) || ! is_string( $m['sha256'] ) || ! preg_match( '/^[0-9a-fA-F]{64}$/', $m['sha256'] ) ) {
			return $invalid;
		}
		if ( ! isset( $m['signature'] ) || ! is_string( $m['signature'] ) || '' === $m['signature'] ) {
			return $invalid;
		}
		$revoked = isset( $m['revoked'] ) ? $m['revoked'] : array();
		if ( ! is_array( $revoked ) ) {
			return $invalid;
		}
		$revoked = array_values( array_filter( $revoked, 'is_string' ) );

		$issued  = self::parse_time( isset( $m['issued'] ) ? $m['issued'] : null );
		$expires = self::parse_time( isset( $m['expires'] ) ? $m['expires'] : null );
		if ( false === $issued || false === $expires ) {
			return $invalid;
		}
		$now = isset( $env['now'] ) ? (int) $env['now'] : time();
		if ( $expires - $issued > self::EXPIRY_DAYS * 86400 ) {
			return $invalid; // Never valid for longer than EXPIRY_DAYS.
		}
		if ( $issued > $now + 300 ) {
			return $invalid; // Issued in the future (beyond 5 minutes of clock skew).
		}
		$seen = isset( $env['issued_seen'] ) ? (int) $env['issued_seen'] : 0;
		if ( $issued < $seen ) {
			return $invalid; // Anti-rollback: older than a manifest already seen on this channel.
		}

		$installed                   = isset( $env['version'] ) ? (string) $env['version'] : '';
		$result                      = self::result( 'ok', '' );
		$result['manifest']          = $m;
		$result['issued']            = $issued;
		$result['revoked_installed'] = ( '' !== $installed && in_array( $installed, $revoked, true ) );

		// An expired manifest offers nothing, but its (signed) revoked list still applies.
		if ( $expires < $now ) {
			$result['status'] = 'expired';
			$result['reason'] = 'expired';
			return $result;
		}

		$result['offer'] = ( '' !== $installed )
			&& version_compare( $m['version'], $installed, '>' )
			&& ! in_array( $m['version'], $revoked, true )
			&& self::requirement_met( isset( $m['requires_php'] ) ? $m['requires_php'] : null, isset( $env['php'] ) ? $env['php'] : '' )
			&& self::requirement_met( isset( $m['requires_wp'] ) ? $m['requires_wp'] : null, isset( $env['wp'] ) ? $env['wp'] : '' );
		return $result;
	}

	/** Pure: is a minimum version met? Missing requirement or unknown environment = met. */
	private static function requirement_met( $required, $actual ): bool {
		if ( ! is_string( $required ) && ! is_int( $required ) && ! is_float( $required ) ) {
			return null === $required;
		}
		$required = (string) $required;
		$actual   = (string) $actual;
		if ( '' === $required || '' === $actual ) {
			return true;
		}
		return version_compare( $actual, $required, '>=' );
	}

	/**
	 * Pure: does $file match the manifest's sha256, and is the manifest's `signature` a valid
	 * signature of it? $keys null = SIGN_PUBLIC_KEY + RESCUE_PUBLIC_KEY.
	 */
	public static function verify_package( $file, array $manifest, ?array $keys = null ): bool {
		if ( null === $keys ) {
			$keys = array( self::SIGN_PUBLIC_KEY, self::RESCUE_PUBLIC_KEY );
		}
		if ( ! is_string( $file ) || ! is_file( $file ) || ! is_readable( $file ) ) {
			return false;
		}
		if ( empty( $manifest['sha256'] ) || ! is_string( $manifest['sha256'] ) || ! preg_match( '/^[0-9a-fA-F]{64}$/', $manifest['sha256'] ) ) {
			return false;
		}
		if ( empty( $manifest['signature'] ) || ! is_string( $manifest['signature'] ) ) {
			return false;
		}
		$data = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local temp file.
		if ( false === $data ) {
			return false;
		}
		if ( ! hash_equals( strtolower( $manifest['sha256'] ), hash( 'sha256', $data ) ) ) {
			return false;
		}
		return self::verify_detached( $data, $manifest['signature'], $keys );
	}

	private static function manifest_keys(): array {
		$seam = self::seam( 'manifest_keys' );
		return null !== $seam ? (array) $seam : array( self::MANIFEST_PUBLIC_KEY, self::RESCUE_PUBLIC_KEY );
	}

	private static function package_keys(): array {
		$seam = self::seam( 'package_keys' );
		return null !== $seam ? (array) $seam : array( self::SIGN_PUBLIC_KEY, self::RESCUE_PUBLIC_KEY );
	}

	/**
	 * Are there keys to verify with (at least one usable manifest key and one package key)? False
	 * with the placeholders: then nothing is fetched and no update is offered.
	 */
	public static function keys_configured(): bool {
		return array() !== self::usable_keys( self::manifest_keys() ) && array() !== self::usable_keys( self::package_keys() );
	}

	private static function has_sodium(): bool {
		$seam = self::seam( 'sodium' );
		return null !== $seam ? (bool) $seam : function_exists( 'sodium_crypto_sign_verify_detached' );
	}

	private static function now(): int {
		$seam = self::seam( 'now' );
		return null !== $seam ? (int) $seam : time();
	}

	/**
	 * The saved notice state, normalised to three booleans. Network-wide (site option), like the
	 * counter and the cache: plugin updates are network-wide on multisite.
	 */
	public static function state(): array {
		$saved = get_site_option( self::STATE_OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		return array(
			'expired'           => ! empty( $saved['expired'] ),
			'revoked_installed' => ! empty( $saved['revoked_installed'] ),
			'no_sodium'         => ! empty( $saved['no_sodium'] ),
		);
	}

	private static function save_state( array $state ): void {
		if ( get_site_option( self::STATE_OPTION, null ) !== $state ) {
			update_site_option( self::STATE_OPTION, $state );
		}
	}

	/**
	 * GET a small file (manifest or .sig): the body, or false on any failure. A body at the
	 * MAX_MANIFEST cap was cut by limit_response_size: unusable.
	 */
	private static function get_small( string $url ) {
		$args                        = self::request_args( self::MANIFEST_TIMEOUT );
		$args['limit_response_size'] = self::MAX_MANIFEST;
		$response                    = wp_safe_remote_get( $url, $args );
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}
		$body = (string) wp_remote_retrieve_body( $response );
		return ( strlen( $body ) >= self::MAX_MANIFEST ) ? false : $body;
	}

	/**
	 * The current channel's manifest, verified and evaluated (evaluate_manifest()'s result, with
	 * `reason` 'keys', 'sodium' or 'network' when nothing could be checked). The raw bytes and
	 * signature are cached (6 h; failures 1 h, with their reason) and evaluated again on every
	 * call, so the cache never skips the signature, expiry or anti-rollback checks.
	 *
	 * Side effects: raises devorba_manifest_issued[channel] after any validly signed manifest
	 * (expired included) and recomputes devorba_update_state. An unavailable manifest keeps the
	 * saved state, except that `expired` turns on once the newest manifest ever verified on this
	 * channel is older than EXPIRY_DAYS (see unavailable()). Without keys nothing happens at all.
	 *
	 * @param bool $force Ignore the cache.
	 */
	public static function fetch_manifest( bool $force = false ): array {
		if ( ! self::keys_configured() ) {
			return self::result( 'invalid', 'keys' );
		}
		if ( ! self::has_sodium() ) {
			// Nothing can be verified: flag it, keep the last verified expired/revoked flags.
			$state              = self::state();
			$state['no_sodium'] = true;
			self::save_state( $state );
			return self::result( 'invalid', 'sodium' );
		}

		$channel    = self::channel();
		$issued_all = get_site_option( self::ISSUED_OPTION, array() );
		$issued_all = is_array( $issued_all ) ? $issued_all : array();
		$seen       = isset( $issued_all[ $channel ] ) ? (int) $issued_all[ $channel ] : 0;

		$cached = $force ? false : get_site_transient( self::cache_key() );
		if ( is_array( $cached ) && isset( $cached['channel'] ) && $channel === $cached['channel'] ) {
			if ( ! empty( $cached['fail'] ) || ! isset( $cached['json'], $cached['sig'] ) ) {
				$reason = ( isset( $cached['reason'] ) && 'invalid' === $cached['reason'] ) ? 'invalid' : 'network';
				return self::unavailable( self::result( 'invalid', $reason ), $seen );
			}
			$json    = (string) $cached['json'];
			$sig     = (string) $cached['sig'];
			$fetched = false;
		} else {
			$url     = self::manifest_url( $channel );
			$json    = self::get_small( $url );
			$sig     = ( false === $json ) ? false : self::get_small( $url . '.sig' );
			$fetched = true;
			if ( false === $json || false === $sig ) {
				self::cache_failure( $channel, 'network' );
				return self::unavailable( self::result( 'invalid', 'network' ), $seen );
			}
		}

		$result = self::evaluate_manifest(
			$json,
			$sig,
			$channel,
			array(
				'version'     => self::installed_version(),
				'php'         => PHP_VERSION,
				'wp'          => isset( $GLOBALS['wp_version'] ) ? (string) $GLOBALS['wp_version'] : '',
				'now'         => self::now(),
				'issued_seen' => $seen,
			),
			self::manifest_keys()
		);

		if ( $fetched ) {
			if ( 'invalid' === $result['status'] ) {
				self::cache_failure( $channel, 'invalid' );
			} else {
				set_site_transient(
					self::cache_key(),
					array(
						'channel' => $channel,
						'json'    => $json,
						'sig'     => $sig,
					),
					self::CACHE_TTL_OK
				);
			}
		}
		if ( 'invalid' === $result['status'] ) {
			return self::unavailable( $result, $seen );
		}

		if ( $result['issued'] > $seen ) {
			$issued_all[ $channel ] = (int) $result['issued'];
			update_site_option( self::ISSUED_OPTION, $issued_all );
		}
		self::save_state(
			array(
				'expired'           => ( 'expired' === $result['status'] ),
				'revoked_installed' => (bool) $result['revoked_installed'],
				'no_sodium'         => false,
			)
		);
		return $result;
	}

	private static function cache_failure( string $channel, string $reason ): void {
		set_site_transient(
			self::cache_key(),
			array(
				'channel' => $channel,
				'fail'    => true,
				'reason'  => $reason,
			),
			self::CACHE_TTL_FAIL
		);
	}

	/**
	 * An unavailable outcome (network error, non-200, truncated body, invalid signature or fields,
	 * rollback, cached failure). The saved flags are kept, but if the newest manifest ever
	 * verified on this channel has outlived EXPIRY_DAYS, `expired` turns on: serving errors must
	 * not freeze a site silently.
	 */
	private static function unavailable( array $result, int $seen ): array {
		if ( $seen > 0 && self::now() - $seen > self::EXPIRY_DAYS * 86400 ) {
			$state            = self::state();
			$state['expired'] = true;
			self::save_state( $state );
		}
		return $result;
	}

	/**
	 * Pure: what "Check for updates" reports: the offered version, 'latest' (verified manifest,
	 * nothing newer to install) or 'error-<reason>' (keys, sodium, network, invalid, expired).
	 */
	public static function check_result( array $r ): string {
		if ( isset( $r['status'] ) && 'ok' === $r['status'] ) {
			if ( ! empty( $r['offer'] ) && isset( $r['manifest']['version'] ) && is_string( $r['manifest']['version'] ) ) {
				return $r['manifest']['version'];
			}
			return 'latest';
		}
		$reason = ( isset( $r['reason'] ) && in_array( $r['reason'], self::REASONS, true ) ) ? $r['reason'] : 'invalid';
		return 'error-' . $reason;
	}

	/**
	 * Filter update_plugins_devorba.rt.md (the Update URI header). Other plugin files are returned
	 * untouched.
	 *
	 * wp_update_plugins() files the entry under `response` when its version is newer than the
	 * installed one and under `no_update` otherwise (which shows the auto-update toggle). So a
	 * valid manifest without an offer returns the installed version and an empty package: a
	 * revoked or incompatible version never reaches `response`. Invalid, expired or unavailable
	 * manifest: false (nothing recorded).
	 */
	public static function update_check( $update, $plugin_data, $plugin_file, $locales ) {
		if ( ! self::owns( $plugin_file ) ) {
			return $update;
		}
		$r = self::fetch_manifest();
		if ( 'ok' !== $r['status'] || ! is_array( $r['manifest'] ) ) {
			return false;
		}
		$m     = $r['manifest'];
		$offer = ! empty( $r['offer'] );
		return array(
			'id'           => 'devorba.rt.md/' . self::SLUG,
			'slug'         => self::SLUG,
			'version'      => $offer ? $m['version'] : self::installed_version(),
			'url'          => self::BASE,
			'package'      => $offer ? $m['package'] : '',
			'tested'       => self::str_field( $m, 'tested_wp' ),
			'requires_php' => self::str_field( $m, 'requires_php' ),
			'requires'     => self::str_field( $m, 'requires_wp' ),
		);
	}

	private static function str_field( array $m, string $key ): string {
		return ( isset( $m[ $key ] ) && is_scalar( $m[ $key ] ) ) ? (string) $m[ $key ] : '';
	}

	/**
	 * The plugin-information window's data from the signed manifest (Admin\PluginRow::details()
	 * merges it over the bundled data): version, released (date and time), requires, requires_php, tested
	 * and changelog (the manifest notes as PluginRow::parse_changelog() entries). Only non-empty
	 * values. Null unless a valid, unexpired manifest offers its version to this site (newer, not
	 * withdrawn, requirements met): the window then describes the update WordPress would install.
	 *
	 * @return array|null
	 */
	public static function manifest_details(): ?array {
		$r = self::fetch_manifest();
		if ( 'ok' !== $r['status'] || empty( $r['offer'] ) || ! is_array( $r['manifest'] ) ) {
			return null;
		}
		$m        = $r['manifest'];
		$released = self::str_field( $m, 'released' );
		$details  = array(
			'version'      => (string) $m['version'],
			'released'     => self::released_for_window( $released ),
			'requires'     => self::str_field( $m, 'requires_wp' ),
			'requires_php' => self::str_field( $m, 'requires_php' ),
			'tested'       => self::str_field( $m, 'tested_wp' ),
			'changelog'    => self::notes_entries( isset( $m['notes'] ) && is_array( $m['notes'] ) ? $m['notes'] : array() ),
		);
		return array_filter(
			$details,
			static function ( $v ) {
				return '' !== $v && array() !== $v;
			}
		);
	}

	/**
	 * Pure: the manifest's released time as the window's last_updated: "Y-m-d H:i:s GMT", which
	 * core's plugin-information window reads with strtotime() for "… ago". A value that is not a
	 * strict ISO time keeps only its date, '' when it has none.
	 */
	public static function released_for_window( string $released ): string {
		$ts = self::parse_time( $released );
		if ( false !== $ts ) {
			return gmdate( 'Y-m-d H:i:s', $ts ) . ' GMT';
		}
		return preg_match( '/^(\d{4}-\d{2}-\d{2})/', $released, $d ) ? $d[1] : '';
	}

	/**
	 * Pure: manifest notes ({version, date, items[]}) as changelog entries ({version, date, lines}),
	 * each item a "- " line. Malformed notes and non-string items are dropped. The text stays as
	 * signed; PluginRow::changelog_html() escapes it.
	 */
	public static function notes_entries( array $notes ): array {
		$entries = array();
		foreach ( $notes as $note ) {
			if ( ! is_array( $note ) || ! isset( $note['version'] ) || ! is_scalar( $note['version'] ) ) {
				continue;
			}
			$lines = array();
			foreach ( ( isset( $note['items'] ) && is_array( $note['items'] ) ) ? $note['items'] : array() as $item ) {
				if ( is_string( $item ) && '' !== trim( $item ) ) {
					$lines[] = '- ' . $item;
				}
			}
			$entries[] = array(
				'version' => (string) $note['version'],
				'date'    => ( isset( $note['date'] ) && is_scalar( $note['date'] ) ) ? (string) $note['date'] : '',
				'lines'   => $lines,
			);
		}
		return $entries;
	}

	/**
	 * Pure: the admin notices (HTML) for a saved state on a screen. The caller checks
	 * update_plugins. Revoked: every screen; expired: Plugins and the DeVorbaWP screens; no sodium:
	 * Plugins.
	 *
	 * @param array  $state       state().
	 * @param string $hook        The screen's hook suffix.
	 * @param string $updates_url Link to the updates screen.
	 * @return string[]
	 */
	public static function notices( array $state, string $hook, string $updates_url ): array {
		$on_plugins = ( 'plugins.php' === $hook || 'plugins-network' === $hook );
		$on_ours    = ( false !== strpos( $hook, 'devorba' ) );
		$security   = '<a href="' . esc_url( self::SECURITY_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'How updates are protected', 'devorba' ) . '</a>';
		$prefix     = '<strong>' . esc_html__( 'DeVorbaWP:', 'devorba' ) . '</strong> ';
		$out        = array();

		if ( ! empty( $state['revoked_installed'] ) ) {
			$out[] = '<div class="notice notice-error"><p>' . $prefix . esc_html(
				sprintf(
					/* translators: %s: installed plugin version */
					__( 'Version %s was withdrawn for safety reasons and must be updated.', 'devorba' ),
					self::installed_version()
				)
			) . ' <a href="' . esc_url( $updates_url ) . '">' . esc_html__( 'Update now', 'devorba' ) . '</a> · ' . $security . '</p></div>';
		}
		if ( ! empty( $state['expired'] ) && ( $on_plugins || $on_ours ) ) {
			$out[] = '<div class="notice notice-warning"><p>' . $prefix
				. esc_html__( 'Updates cannot be verified right now. If this message stays for a few days, let us know.', 'devorba' )
				. ' ' . $security . '</p></div>';
		}
		if ( ! empty( $state['no_sodium'] ) && $on_plugins ) {
			$out[] = '<div class="notice notice-warning"><p>' . $prefix
				. esc_html__( 'Updates cannot be verified on this server: the PHP sodium extension is missing.', 'devorba' )
				. ' ' . $security . '</p></div>';
		}
		return $out;
	}

	/**
	 * Filter upgrader_pre_download. Fail closed: a package aimed at this plugin (by hook_extra or by
	 * URL prefix) is installed only if it is exactly the `package` of the currently verified
	 * manifest that offers it, and only after verify_package() passes; anything else is a
	 * WP_Error. Packages of other plugins pass through untouched.
	 */
	public static function verified_download( $reply, $package, $upgrader = null, $hook_extra = array() ) {
		$by_hook = is_array( $hook_extra ) && isset( $hook_extra['plugin'] ) && self::owns( $hook_extra['plugin'] );
		$by_url  = self::is_package_url( $package );
		if ( ! $by_hook && ! $by_url ) {
			return $reply;
		}
		// Language_Pack_Upgrader::bulk_upgrade() removes every upgrader_source_selection filter, and
		// translations may be updated earlier in the same request: the folder fix is added again
		// for the package it applies to (add_filter() keeps a single copy).
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'fix_source_dir' ), 10, 4 );

		$r = self::fetch_manifest();
		if ( 'ok' !== $r['status'] || ! $r['offer'] || ! is_array( $r['manifest'] ) || ! is_string( $package ) || $package !== $r['manifest']['package'] ) {
			return new \WP_Error( 'devorba_package_refused', __( 'The update package does not match the signed manifest and was refused. Click “Check for updates” on the DeVorbaWP row and try again.', 'devorba' ) );
		}

		$tmp = self::download_to_temp( $package );
		if ( is_wp_error( $tmp ) ) {
			return $tmp;
		}
		if ( ! self::verify_package( $tmp, $r['manifest'], self::package_keys() ) ) {
			wp_delete_file( $tmp );
			return new \WP_Error( 'devorba_package_unverified', __( 'The update package failed the check (sha256 or signature) and was deleted.', 'devorba' ) );
		}
		return $tmp;
	}

	/** Stream a URL to a temp file (redirects followed), capped at MAX_DOWNLOAD while streaming. */
	private static function download_to_temp( string $url ) {
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$tmp                         = wp_tempnam( 'devorba-update' );
		$args                        = self::request_args( 300 );
		$args['stream']              = true;
		$args['filename']            = $tmp;
		$args['limit_response_size'] = self::MAX_DOWNLOAD;
		$response                    = wp_safe_remote_get( $url, $args );
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			wp_delete_file( $tmp );
			return new \WP_Error( 'devorba_download_failed', __( 'The update package could not be downloaded.', 'devorba' ) );
		}
		clearstatcache( true, $tmp );
		if ( ! is_file( $tmp ) || filesize( $tmp ) >= self::MAX_DOWNLOAD ) { // At the cap = truncated by limit_response_size.
			wp_delete_file( $tmp );
			return new \WP_Error( 'devorba_download_too_large', __( 'The update package is larger than allowed.', 'devorba' ) );
		}
		return $tmp;
	}

	/**
	 * Pure: the "Version:" header of a plugin file (first 8 KB, as get_file_data() reads), '' when
	 * the file or the header is missing.
	 */
	public static function header_version( string $file ): string {
		if ( ! is_file( $file ) || ! is_readable( $file ) ) {
			return '';
		}
		$head = (string) file_get_contents( $file, false, null, 0, 8192 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local extracted file.
		return preg_match( '/^[ \t\/*#@]*Version:[ \t]*([^\r\n]*?)[ \t]*$/mi', $head, $m ) ? trim( $m[1] ) : '';
	}

	/**
	 * Filter upgrader_source_selection: the zip holds devorbawp/; a site may have the plugin in a
	 * folder with another name. The extracted folder is renamed to the installed folder, so
	 * WordPress replaces the plugin in place. Other plugins are untouched.
	 *
	 * First the version is bound to the package: the extracted devorbawp.php must declare exactly
	 * the version the verified manifest offers (a validly signed zip of another version is refused,
	 * the extracted folder left as it is).
	 */
	public static function fix_source_dir( $source, $remote_source, $upgrader, $hook_extra ) {
		if ( ! is_string( $source ) ) {
			return $source;
		}
		$plugin = ( is_array( $hook_extra ) && isset( $hook_extra['plugin'] ) ) ? $hook_extra['plugin'] : '';
		if ( ! self::owns( $plugin ) ) {
			return $source;
		}
		$r       = self::fetch_manifest();
		$offered = ( 'ok' === $r['status'] && ! empty( $r['offer'] ) && is_array( $r['manifest'] ) ) ? (string) $r['manifest']['version'] : '';
		$found   = self::header_version( trailingslashit( $source ) . 'devorbawp.php' );
		if ( '' === $offered || $found !== $offered ) {
			return new \WP_Error(
				'devorba_package_version',
				sprintf(
					/* translators: 1: version in the package, 2: version of the signed manifest */
					__( 'The DeVorbaWP update was stopped: the package holds version %1$s, but the signed manifest offers %2$s. The installed plugin was not touched.', 'devorba' ),
					'' !== $found ? $found : '?',
					'' !== $offered ? $offered : '?'
				)
			);
		}
		global $wp_filesystem;
		$target   = basename( dirname( $plugin ) );
		$basename = basename( untrailingslashit( $source ) );
		if ( '.' === $target || $target === $basename ) {
			return $source;
		}
		$new_source = trailingslashit( dirname( untrailingslashit( $source ) ) ) . $target . '/';
		if ( $wp_filesystem && $wp_filesystem->exists( untrailingslashit( $new_source ) ) ) {
			$wp_filesystem->delete( untrailingslashit( $new_source ), true );
		}
		if ( $wp_filesystem && $wp_filesystem->move( untrailingslashit( $source ), untrailingslashit( $new_source ) ) ) {
			return $new_source;
		}
		// Returning the source unrenamed would make core remove the installed folder and install
		// into another one. An error makes core stop before it touches the installed plugin.
		return new \WP_Error( 'devorba_source_dir', __( 'The DeVorbaWP update was stopped: the folder of the package could not be renamed to the folder of the installed plugin. The installed plugin was not touched. Try again.', 'devorba' ) );
	}
}
