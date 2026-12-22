<?php
/**
 * PO export and import of registered strings, built on WordPress' POMO classes.
 *
 * Mapping: msgid = the original text (the string's stored value), msgctxt = the context,
 * msgstr = the translation in the chosen language. Plurals are not modelled as one string:
 * singular and plural are two separate strings (WPML parity), so export writes plain entries
 * and import reads msgstr[0] into the msgid string and msgstr[1] into the msgid_plural string.
 * Forms beyond the second are ignored.
 *
 * Import matches a PO entry against the strings of the domain by context and either
 *  - the gettext name (md5 of msgid), or
 *  - a stored value equal to msgid (strings registered under their own names, such as
 *    admin texts: `[opt]key`, `Blog Title`).
 * When both kinds exist, both are updated.
 *
 * @package DeVorba
 */

namespace DeVorba\Strings;

use DeVorba\Core\Languages;

defined( 'ABSPATH' ) || exit;

class Po {

	/**
	 * Plural-Forms headers for a few languages. Every other language gets DEFAULT_PLURALS: the
	 * plugin models two forms (singular, plural) only, so this header is informative.
	 */
	const DEFAULT_PLURALS = 'nplurals=2; plural=(n != 1);';

	/**
	 * @return string[] language code => Plural-Forms value.
	 */
	private static function plural_forms_table(): array {
		return array(
			'en' => 'nplurals=2; plural=(n != 1);',
			'ro' => 'nplurals=3; plural=(n==1 ? 0 : (n==0 || (n%100 > 0 && n%100 < 20)) ? 1 : 2);',
			'ru' => 'nplurals=3; plural=(n%10==1 && n%100!=11 ? 0 : n%10>=2 && n%10<=4 && (n%100<10 || n%100>=20) ? 1 : 2);',
		);
	}

	public static function plural_forms( string $lang ): string {
		$table = self::plural_forms_table();
		return isset( $table[ $lang ] ) ? $table[ $lang ] : self::DEFAULT_PLURALS;
	}

	/**
	 * WordPress locale of a language code (the code with '-' as '_' when the language is unknown).
	 */
	public static function locale( string $lang ): string {
		$row = Languages::get( $lang );
		return $row ? $row['locale'] : str_replace( '-', '_', $lang );
	}

	/**
	 * File name `{domain}-{locale}.po` restricted to [A-Za-z0-9._-].
	 */
	public static function filename( string $domain, string $lang ): string {
		$name = preg_replace( '/[^A-Za-z0-9._-]+/', '-', $domain . '-' . self::locale( $lang ) );
		$name = trim( (string) $name, '.-' );
		return ( '' === $name ? 'strings' : $name ) . '.po';
	}

	private static function load_pomo(): void {
		if ( ! class_exists( '\PO', false ) ) {
			require_once ABSPATH . WPINC . '/pomo/po.php';
		}
	}

	/**
	 * Content of the .po file for a domain and language: every string of the domain, with its
	 * translation (empty msgstr when untranslated).
	 */
	public static function export( string $domain, string $lang ): string {
		global $wpdb;

		self::load_pomo();
		$lang = strtolower( $lang );
		$po   = new \PO();
		$po->set_header( 'Project-Id-Version', $domain );
		$po->set_header( 'Report-Msgid-Bugs-To', '' );
		$po->set_header( 'MIME-Version', '1.0' );
		$po->set_header( 'Content-Type', 'text/plain; charset=UTF-8' );
		$po->set_header( 'Content-Transfer-Encoding', '8bit' );
		$po->set_header( 'Language', self::locale( $lang ) );
		$po->set_header( 'Plural-Forms', self::plural_forms( $lang ) );
		$po->set_header( 'X-Generator', 'DeVorbaWP' );

		$strings = Store::strings_table();
		$trans   = Store::translations_table();
		$rows    = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT s.context, s.name, s.value, t.value AS translation FROM {$strings} s LEFT JOIN {$trans} t ON t.string_id = s.id AND t.lang = %s WHERE s.domain = %s ORDER BY s.id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$lang,
				$domain
			),
			ARRAY_A
		);
		foreach ( (array) $rows as $row ) {
			if ( '' === (string) $row['value'] ) {
				continue; // An empty msgid is the header.
			}
			$args = array(
				'singular'     => (string) $row['value'],
				'translations' => array( null === $row['translation'] ? '' : (string) $row['translation'] ),
			);
			if ( '' !== (string) $row['context'] ) {
				$args['context'] = (string) $row['context'];
			}
			// Strings registered under their own name (not md5 of the text) keep it as a hint.
			if ( ! preg_match( '/^[a-f0-9]{32}$/', (string) $row['name'] ) ) {
				$args['extracted_comments'] = str_replace( array( "\r", "\n" ), ' ', (string) $row['name'] );
			}
			$po->add_entry( new \Translation_Entry( $args ) );
		}
		return (string) $po->export();
	}

	/**
	 * Parse PO content. Null when it is not a valid PO file (or holds no entry at all).
	 */
	public static function parse( string $content ): ?\PO {
		self::load_pomo();
		if ( 0 === strncmp( $content, "\xEF\xBB\xBF", 3 ) ) {
			$content = substr( $content, 3 );
		}
		if ( '' === trim( $content ) || 1 !== preg_match( '//u', $content ) || false !== strpos( $content, "\0" ) ) {
			return null;
		}
		$f = fopen( 'php://temp', 'r+' );
		if ( ! $f ) {
			return null;
		}
		fwrite( $f, $content );
		rewind( $f );
		$po  = new \PO();
		$res = null;
		$ok  = true;
		// Same loop as PO::import_from_file(), on an in-memory stream (nothing touches the disk).
		while ( true ) {
			$res = $po->read_entry( $f, 0 );
			if ( ! $res ) {
				break;
			}
			if ( '' === $res['entry']->singular ) {
				$po->set_headers( $po->make_headers( $res['entry']->translations[0] ) );
			} else {
				$po->add_entry( $res['entry'] );
			}
		}
		$po->read_line( $f, 'clear' );
		fclose( $f );
		if ( false === $res ) {
			$ok = false;
		}
		if ( ! $po->headers && ! $po->entries ) {
			$ok = false;
		}
		return $ok ? $po : null;
	}

	/**
	 * The other form of a plural entry (null for an entry without a plural).
	 */
	private static function other_form( \Translation_Entry $entry, string $msgid ): ?string {
		if ( ! $entry->is_plural || '' === (string) $entry->plural ) {
			return null;
		}
		return (string) ( $msgid === (string) $entry->singular ? $entry->plural : $entry->singular );
	}

	/**
	 * Import translations from PO content into a language of a domain.
	 *
	 * Entries with an empty msgstr or flagged fuzzy are skipped. Entries that match no string are
	 * listed in 'unknown' (the msgids), or registered as new strings with $register_unknown.
	 * $kses (an upload by a user without unfiltered_html) filters the translations through
	 * SafeText: an entry with a quote or markup its original lacks is skipped and counted in
	 * 'unsafe' (and 'skipped'); a new original registered with $register_unknown goes through
	 * wp_kses_post() when it has markup (plain text is kept as written).
	 *
	 * @return array [ 'updated' => translations written, 'registered' => new strings,
	 *                 'skipped' => entries/forms skipped, 'unsafe' => refused by SafeText,
	 *                 'not_shown' => string[] the msgids whose translation was imported but would make
	 *                 sprintf() throw, so it is not shown (FormatGuard; a singular and its plural are
	 *                 judged together), 'fewer' => string[] those that drop an argument,
	 *                 'unknown' => string[] ]. 'error' => true
	 *                 when the content is not a PO file or the language/domain is invalid.
	 */
	public static function import( string $po_content, string $domain, string $lang, bool $register_unknown = false, bool $kses = false ): array {
		global $wpdb;

		$out  = array(
			'updated'    => 0,
			'registered' => 0,
			'skipped'    => 0,
			'unsafe'     => 0,
			'not_shown'  => array(),
			'fewer'      => array(),
			'unknown'    => array(),
		);
		$lang = strtolower( $lang );
		if ( '' === $domain || ! preg_match( '/^[a-z0-9-]{1,20}$/', $lang ) ) {
			$out['error'] = true;
			return $out;
		}
		$po = self::parse( $po_content );
		if ( null === $po ) {
			$out['error'] = true;
			return $out;
		}

		// One query: the strings of the domain, indexed for both match kinds.
		$table   = Store::strings_table();
		$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT id, context, name, value FROM {$table} WHERE domain = %s", $domain ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$by_name = array();
		$by_text = array();
		foreach ( (array) $rows as $row ) {
			$by_name[ $row['context'] ][ $row['name'] ][]  = (int) $row['id'];
			$by_text[ $row['context'] ][ $row['value'] ][] = (int) $row['id'];
		}

		foreach ( $po->entries as $entry ) {
			$context = null === $entry->context ? '' : (string) $entry->context;
			$forms   = array( (string) $entry->singular => isset( $entry->translations[0] ) ? (string) $entry->translations[0] : '' );
			if ( $entry->is_plural && '' !== (string) $entry->plural ) {
				$forms[ (string) $entry->plural ] = isset( $entry->translations[1] ) ? (string) $entry->translations[1] : '';
			}
			$fuzzy = in_array( 'fuzzy', (array) $entry->flags, true );
			foreach ( $forms as $msgid => $msgstr ) {
				$msgid  = (string) $msgid;
				$msgstr = str_replace( array( "\r\n", "\r" ), "\n", $msgstr );
				if ( $fuzzy || '' === $msgstr || '' === $msgid ) {
					++$out['skipped'];
					continue;
				}
				$original = $msgid;
				$ids      = array();
				foreach ( isset( $by_name[ $context ][ md5( $msgid ) ] ) ? $by_name[ $context ][ md5( $msgid ) ] : array() as $id ) {
					$ids[ $id ] = true;
				}
				foreach ( isset( $by_text[ $context ][ $msgid ] ) ? $by_text[ $context ][ $msgid ] : array() as $id ) {
					$ids[ $id ] = true;
				}
				if ( ! $ids ) {
					if ( ! $register_unknown ) {
						$out['unknown'][] = $msgid;
						continue;
					}
					// Untrusted uploads: a new original with markup goes through wp_kses_post();
					// plain text is kept as written (kses would turn a bare "&" into "&amp;").
					$text     = $kses && false !== strpos( $msgid, '<' ) ? wp_kses_post( $msgid ) : $msgid;
					$original = $text;
					$id       = '' === $text ? 0 : Store::register( $domain, Store::gettext_name( $text ), $text, $context );
					if ( $id <= 0 ) {
						++$out['skipped'];
						continue;
					}
					// Later duplicates of the same msgid in this file now find it.
					$by_name[ $context ][ md5( $msgid ) ][] = $id;
					$by_text[ $context ][ $msgid ][]        = $id;
					$ids                                    = array( $id => true );
					++$out['registered'];
				}
				$value = $msgstr;
				if ( $kses ) {
					// The original is the msgid (as registered: filtered for a new string).
					$value = SafeText::filter( $original, $msgstr );
					if ( null === $value ) {
						++$out['unsafe'];
					}
					if ( null === $value || '' === $value ) {
						++$out['skipped'];
						continue;
					}
				}
				$status = FormatGuard::status( $domain, $msgid, $value, self::other_form( $entry, $msgid ) );
				if ( Format::UNSAFE === $status ) {
					$out['not_shown'][] = $msgid;
				} elseif ( Format::FEWER === $status ) {
					$out['fewer'][] = $msgid;
				}
				foreach ( array_keys( $ids ) as $id ) {
					if ( Store::set_translation( (int) $id, $lang, $value ) ) {
						++$out['updated'];
					} else {
						++$out['skipped'];
					}
				}
			}
		}
		return $out;
	}
}
