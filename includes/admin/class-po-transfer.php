<?php
/**
 * .po files of the Strings screen: the checks on an uploaded file, the import into one language
 * of a domain and the download, behind GET/POST /strings/po (Rest). Moved from the old Strings
 * screen when it was retired; the behaviour is unchanged.
 *
 * Targets: a domain with registered strings and an active language, the default one included
 * (U7). Without `unfiltered_html`, imported translations go through SafeText (Po::import()).
 *
 * @package DeVorba
 */

namespace DeVorba\Admin;

use DeVorba\Core\Settings;
use DeVorba\Strings\Po;
use DeVorba\Strings\Store;

defined( 'ABSPATH' ) || exit;

class PoTransfer {

	/**
	 * Largest .po file accepted (bytes): 2 MB.
	 */
	const MAX_UPLOAD = 2097152;

	/**
	 * Languages strings are translated into: every active language, the default one last (its
	 * translation replaces the original text on default-language pages).
	 *
	 * @return string[]
	 */
	public static function target_languages(): array {
		$s      = Settings::get();
		$others = array_values( array_diff( $s['languages'], array( $s['default_language'] ) ) );
		return in_array( $s['default_language'], $s['languages'], true ) ? array_merge( $others, array( $s['default_language'] ) ) : $others;
	}

	/**
	 * Whether a domain with registered strings and an active language (default included) were
	 * chosen for a .po export or import.
	 */
	public static function valid_target( string $domain, string $lang ): bool {
		return '' !== $domain && in_array( $lang, self::target_languages(), true ) && in_array( $domain, Store::domains(), true );
	}

	/**
	 * The .po download for a domain and language, or null when the domain has no strings or the
	 * language is not active. Pure: sends nothing.
	 *
	 * @return array|null [ 'filename' => string, 'content_type' => string, 'body' => string ]
	 */
	public static function export_payload( string $domain, string $lang ): ?array {
		if ( ! self::valid_target( $domain, $lang ) ) {
			return null;
		}
		return array(
			'filename'     => Po::filename( $domain, $lang ),
			'content_type' => 'text/x-gettext-translation; charset=UTF-8',
			'body'         => Po::export( $domain, $lang ),
		);
	}

	/**
	 * Check an uploaded file entry and read its content. The file stays where PHP put it (never
	 * moved into uploads) and is read with a hard cap. Whether PHP uploaded it (is_uploaded_file())
	 * is checked by the caller.
	 *
	 * Checks: upload error code, size <= MAX_UPLOAD, a `.po` name, readable, and content that
	 * parses as PO. Returns [ 'content' => string ] or [ 'error' => code ] (po_missing,
	 * po_too_large, po_upload_error, po_bad_type, po_invalid).
	 *
	 * @param mixed $file An entry of $_FILES.
	 */
	public static function read_upload( $file ): array {
		if ( ! is_array( $file ) || ! isset( $file['tmp_name'], $file['error'], $file['name'] ) || ! is_string( $file['tmp_name'] ) || ! is_scalar( $file['error'] ) || ! is_string( $file['name'] ) ) {
			return array( 'error' => 'po_missing' );
		}
		$err = (int) $file['error'];
		if ( UPLOAD_ERR_NO_FILE === $err ) {
			return array( 'error' => 'po_missing' );
		}
		if ( UPLOAD_ERR_INI_SIZE === $err || UPLOAD_ERR_FORM_SIZE === $err ) {
			return array( 'error' => 'po_too_large' );
		}
		if ( UPLOAD_ERR_OK !== $err || '' === $file['tmp_name'] ) {
			return array( 'error' => 'po_upload_error' );
		}
		if ( isset( $file['size'] ) && is_scalar( $file['size'] ) && (int) $file['size'] > self::MAX_UPLOAD ) {
			return array( 'error' => 'po_too_large' );
		}
		if ( 'po' !== strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) ) ) {
			return array( 'error' => 'po_bad_type' );
		}
		if ( ! is_file( $file['tmp_name'] ) || ! is_readable( $file['tmp_name'] ) ) {
			return array( 'error' => 'po_upload_error' );
		}
		$content = file_get_contents( $file['tmp_name'], false, null, 0, self::MAX_UPLOAD + 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local temp file.
		if ( false === $content ) {
			return array( 'error' => 'po_upload_error' );
		}
		if ( strlen( $content ) > self::MAX_UPLOAD ) {
			return array( 'error' => 'po_too_large' );
		}
		if ( null === Po::parse( $content ) ) {
			return array( 'error' => 'po_invalid' );
		}
		return array( 'content' => $content );
	}

	/**
	 * Import PO content (already read and checked) into one language of a domain, for the current
	 * user: without `unfiltered_html`, translations go through SafeText (Po::import()). Returns
	 * Po::import()'s counts, or [ 'error' => code ] (po_bad_target, po_invalid).
	 */
	public static function import_content( string $content, string $domain, string $lang, bool $register_unknown ): array {
		$lang = strtolower( $lang );
		if ( ! self::valid_target( $domain, $lang ) ) {
			return array( 'error' => 'po_bad_target' );
		}
		$result = Po::import( $content, $domain, $lang, $register_unknown, ! current_user_can( 'unfiltered_html' ) );
		if ( ! empty( $result['error'] ) ) {
			return array( 'error' => 'po_invalid' );
		}
		return $result;
	}
}
