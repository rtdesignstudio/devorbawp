<?php
/**
 * Contact Form 7 forms follow the visitor language.
 *
 * A shortcode (or a block, which saves the same shortcode as text) names a form by hash, numeric id
 * or title. shortcode_atts_wpcf7 swaps it for the published translation in the current language.
 * The form is always resolved here, straight from the database, because CF7's own lookup by hash or
 * title is a WP_Query that DeVorba filters by language: the original of an untranslated form would
 * not be found on a translated page. The attributes carry its hash as `id` (and `hash`); an original shown for lack of a translation keeps its numeric id.
 *
 * Form fields are in translate mode and `_hash` is never copied (S5): a duplicated form gets a
 * hash of its own, generated the way CF7 does it when it saves a form.
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Cf7;

defined( 'ABSPATH' ) || exit;

class Forms {

	const POST_TYPE = 'wpcf7_contact_form';

	/**
	 * Meta keys that hold the translatable parts of a form.
	 */
	const TRANSLATE_KEYS = array( '_form', '_mail', '_mail_2', '_messages' );

	public static function init(): void {
		add_filter( 'shortcode_atts_wpcf7', array( __CLASS__, 'filter_atts' ), 10, 3 );
		add_filter( 'devorba/field_mode', array( __CLASS__, 'filter_field_mode' ), 10, 3 );
		add_action( 'devorba/duplicated', array( __CLASS__, 'on_duplicated' ), 10, 3 );
	}

	/**
	 * Replace the form named by the shortcode with its translation in the current language.
	 *
	 * @param mixed $out Attributes after shortcode_atts().
	 * @return mixed
	 */
	public static function filter_atts( $out ) {
		if ( ! is_array( $out ) ) {
			return $out;
		}
		$form = self::find( isset( $out['id'] ) ? (string) $out['id'] : '', isset( $out['title'] ) ? (string) $out['title'] : '' );
		if ( 0 === $form ) {
			return $out;
		}
		$lang = devorba_current_language();
		if ( 'all' !== $lang ) {
			$translated = devorba_get_translation( $form, $lang, 'post_' . self::POST_TYPE );
			if ( null !== $translated && 'publish' === get_post_status( $translated ) ) {
				$form = $translated;
			}
		}
		// The hash goes in `id` too: CF7's hash regex would otherwise match a long numeric id. An
		// untranslated original keeps its numeric id, as CF7's hash lookup is filtered by language.
		$hash         = substr( (string) get_post_meta( $form, '_hash', true ), 0, 7 );
		$in_language  = 'all' === $lang || devorba_get_element_language( $form, 'post_' . self::POST_TYPE ) === $lang;
		$out['id']    = ( '' !== $hash && $in_language ) ? $hash : $form;
		$out['hash']  = $hash;
		$out['title'] = (string) get_the_title( $form );
		return $out;
	}

	/**
	 * Id of the form a shortcode refers to (hash first, then numeric id, then title), or 0.
	 */
	private static function find( string $id, string $title ): int {
		global $wpdb;

		$id    = trim( $id );
		$title = trim( $title );
		if ( 1 === preg_match( '/^[0-9a-f]{7,64}$/', $id ) ) {
			$found = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
					WHERE m.meta_key = '_hash' AND m.meta_value LIKE %s AND p.post_type = %s AND p.post_status = 'publish'
					ORDER BY p.ID ASC LIMIT 1",
					$wpdb->esc_like( $id ) . '%',
					self::POST_TYPE
				)
			);
			if ( $found > 0 ) {
				return $found;
			}
		}
		if ( 1 === preg_match( '/^[0-9]+$/', $id ) && self::is_form( (int) $id ) ) {
			return (int) $id;
		}
		if ( '' !== $title ) {
			return (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts} WHERE post_title = %s AND post_type = %s AND post_status = 'publish' ORDER BY ID ASC LIMIT 1",
					$title,
					self::POST_TYPE
				)
			);
		}
		return 0;
	}

	private static function is_form( int $id ): bool {
		return $id > 0 && self::POST_TYPE === get_post_type( $id ) && 'publish' === get_post_status( $id );
	}

	/**
	 * Modes of the form meta: the form parts are translated, the hash is never copied.
	 *
	 * @param mixed $mode     Mode from another integration, or null.
	 * @param mixed $meta_key Meta key.
	 * @param mixed $post_id  Post the key belongs to (0 when unknown).
	 * @return mixed
	 */
	public static function filter_field_mode( $mode, $meta_key = '', $post_id = 0 ) {
		$meta_key = (string) $meta_key;
		$post_id  = (int) $post_id;
		if ( '_hash' !== $meta_key && ! in_array( $meta_key, self::TRANSLATE_KEYS, true ) ) {
			return $mode;
		}
		// Names like _form belong to CF7 only on its own post type.
		if ( $post_id > 0 && self::POST_TYPE !== get_post_type( $post_id ) ) {
			return $mode;
		}
		return '_hash' === $meta_key ? 'ignore' : 'translate';
	}

	/**
	 * The messages of a duplicated form that are still CF7's default in the original's locale
	 * become CF7's default in the translation's locale; edited messages stay as they are (they are
	 * for translation). Needs CF7's translations of both locales (wp-content/languages/plugins, the
	 * language pack); without them the messages stay as they are.
	 */
	private static function localize_messages( int $new_id, int $source_id, string $target_locale ): void {
		$messages = get_post_meta( $new_id, '_messages', true );
		if ( ! is_array( $messages ) || array() === $messages || ! function_exists( 'wpcf7_messages' ) ) {
			return;
		}
		$source_locale = (string) get_post_meta( $source_id, '_locale', true );
		if ( '' === $source_locale ) {
			$row           = \DeVorba\Core\Translations::row( 'post_' . self::POST_TYPE, $source_id );
			$source_lang   = $row ? \DeVorba\Core\Languages::get( (string) $row['lang'] ) : null;
			$source_locale = $source_lang ? (string) $source_lang['locale'] : 'en_US';
		}
		if ( $source_locale === $target_locale ) {
			return;
		}
		$english = self::english_defaults();
		$from    = self::defaults_in( $english, $source_locale );
		$to      = self::defaults_in( $english, $target_locale );
		if ( null === $from || null === $to ) {
			return;
		}
		$changed = false;
		foreach ( $messages as $key => $text ) {
			if ( isset( $from[ $key ], $to[ $key ] ) && is_string( $text ) && $text === $from[ $key ] && $text !== $to[ $key ] ) {
				$messages[ $key ] = $to[ $key ];
				$changed          = true;
			}
		}
		if ( $changed ) {
			update_post_meta( $new_id, '_messages', wp_slash( $messages ) );
		}
	}

	/**
	 * CF7's default messages in English: key => text (the source texts of its translations).
	 */
	private static function english_defaults(): array {
		$english = static function ( $translation, $text, $domain ) {
			return 'contact-form-7' === $domain ? $text : $translation;
		};
		add_filter( 'gettext', $english, PHP_INT_MAX, 3 );
		try {
			$out = array();
			foreach ( (array) wpcf7_messages() as $key => $message ) {
				if ( isset( $message['default'] ) && is_string( $message['default'] ) ) {
					$out[ (string) $key ] = $message['default'];
				}
			}
		} finally {
			remove_filter( 'gettext', $english, PHP_INT_MAX );
		}
		return $out;
	}

	/**
	 * CF7's default messages in $locale, from its translation file in wp-content/languages/plugins;
	 * null when the file is missing (en_US: the English texts). Loaded under a temporary domain.
	 *
	 * @param array $english Key => English default.
	 */
	private static function defaults_in( array $english, string $locale ): ?array {
		if ( 'en_US' === $locale || '' === $locale ) {
			return $english;
		}
		$base = WP_LANG_DIR . '/plugins/contact-form-7-' . $locale;
		$file = is_readable( $base . '.mo' ) ? $base . '.mo' : ( is_readable( $base . '.l10n.php' ) ? $base . '.l10n.php' : '' );
		if ( '' === $file ) {
			return null;
		}
		$domain = 'devorba-cf7-' . strtolower( $locale );
		if ( ! load_textdomain( $domain, $file, $locale ) ) {
			return null;
		}
		$out = array();
		foreach ( $english as $key => $text ) {
			$out[ $key ] = translate( $text, $domain ); // phpcs:ignore WordPress.WP.I18n
		}
		unload_textdomain( $domain );
		return $out;
	}

	/**
	 * A duplicated form gets the locale of its language and its own hash (CF7 only generates the
	 * hash when it saves a form itself).
	 *
	 * @param mixed $new_id Duplicate.
	 * @param mixed $source Source post (unused).
	 * @param mixed $lang   Target language code.
	 */
	public static function on_duplicated( $new_id, $source = 0, $lang = '' ): void {
		$new_id = (int) $new_id;
		if ( self::POST_TYPE !== get_post_type( $new_id ) ) {
			return;
		}
		$language = \DeVorba\Core\Languages::get( (string) $lang );
		if ( null !== $language ) {
			update_post_meta( $new_id, '_locale', $language['locale'] );
			self::localize_messages( $new_id, (int) $source, $language['locale'] );
		}
		if ( ! function_exists( 'wpcf7_generate_contact_form_hash' ) ) {
			return;
		}
		delete_post_meta( $new_id, '_hash' );
		add_post_meta( $new_id, '_hash', wpcf7_generate_contact_form_hash( $new_id ), true );
	}
}
