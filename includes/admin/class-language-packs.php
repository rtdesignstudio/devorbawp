<?php
/**
 * WordPress language packs of the active languages: which locales have no WordPress translation
 * installed, and installing the WordPress, plugin and theme translations of a locale from
 * WordPress.org (as `wp language core install`, `wp language plugin install --all` and
 * `wp language theme install --all` do). Without them a language's pages show the texts of
 * WordPress, the theme and plugins in English (search titles, dates, form messages).
 *
 * Plugins and themes that are not on WordPress.org have no translations there: they are reported
 * as unavailable, which is normal.
 *
 * @package DeVorba
 */

namespace DeVorba\Admin;

defined( 'ABSPATH' ) || exit;

class LanguagePacks {

	/**
	 * Whether the current user may install translations on this site.
	 */
	public static function can_install(): bool {
		return current_user_can( 'manage_options' ) && current_user_can( 'install_languages' ) && wp_is_file_mod_allowed( 'download_language_pack' );
	}

	/**
	 * The active languages whose WordPress translation is not installed: [ [ code, locale, name ] ],
	 * in settings order. Empty for a user who cannot install translations.
	 */
	public static function missing(): array {
		if ( ! self::can_install() ) {
			return array();
		}
		$installed = get_available_languages();
		$out       = array();
		foreach ( devorba_active_languages() as $code => $language ) {
			$locale = (string) $language['locale'];
			if ( '' === $locale || 'en_US' === $locale || in_array( $locale, $installed, true ) ) {
				continue;
			}
			$out[] = array(
				'code'   => (string) $code,
				'locale' => $locale,
				'name'   => (string) $language['native'],
			);
		}
		return $out;
	}

	/**
	 * Whether $locale is the locale of an active language.
	 */
	public static function is_active_locale( string $locale ): bool {
		foreach ( devorba_active_languages() as $language ) {
			if ( $locale === $language['locale'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Install the WordPress, plugin and theme translations of $locale. Returns the names of what
	 * was installed, what WordPress.org has no translation for, and what failed.
	 *
	 * When WordPress.org cannot be reached, what could not be asked is "failed" and unreachable is
	 * true. The warnings translations_api() raises then (its HTTP fallback) are kept out of the
	 * output, which is a REST answer.
	 *
	 * @return array{installed: string[], unavailable: string[], failed: string[], unreachable: bool}
	 */
	public static function install( string $locale ): array {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- only the user warnings of translations_api().
		set_error_handler(
			static function ( $errno ) {
				return E_USER_WARNING === $errno || E_USER_NOTICE === $errno;
			}
		);
		try {
			return self::run_install( $locale );
		} finally {
			restore_error_handler();
		}
	}

	private static function run_install( string $locale ): array {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/translation-install.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		wp_mkdir_p( WP_LANG_DIR );
		$result = array(
			'installed'   => array(),
			'unavailable' => array(),
			'failed'      => array(),
			'unreachable' => false,
		);

		$core = 'WordPress';
		if ( in_array( $locale, get_available_languages(), true ) ) {
			$result['installed'][] = $core;
		} else {
			$available = wp_get_available_translations();
			if ( ! $available ) {
				// An empty list: WordPress.org did not answer.
				$result['failed'][]    = $core;
				$result['unreachable'] = true;
			} elseif ( ! self::offered( (array) $available, $locale ) ) {
				$result['unavailable'][] = $core;
			} else {
				$result[ false !== wp_download_language_pack( $locale ) ? 'installed' : 'failed' ][] = $core;
			}
		}

		$updates = array();
		$names   = array();
		$seen = array();
		foreach ( get_plugins() as $file => $data ) {
			$slug = '.' === dirname( (string) $file ) ? basename( (string) $file, '.php' ) : dirname( (string) $file );
			// A plugin folder with several main files (BiscuitWP) is one plugin for WordPress.org.
			if ( isset( $seen[ $slug ] ) ) {
				continue;
			}
			$seen[ $slug ] = true;
			$name = isset( $data['Name'] ) && '' !== $data['Name'] ? (string) $data['Name'] : $slug;
			self::collect( 'plugin', $slug, isset( $data['Version'] ) ? (string) $data['Version'] : '', $name, $locale, $updates, $names, $result );
		}
		foreach ( wp_get_themes() as $slug => $theme ) {
			$name = (string) $theme->get( 'Name' );
			self::collect( 'theme', (string) $slug, (string) $theme->get( 'Version' ), '' !== $name ? $name : (string) $slug, $locale, $updates, $names, $result );
		}
		if ( $updates ) {
			$upgrader = new \Language_Pack_Upgrader( new \Automatic_Upgrader_Skin() );
			$done     = $upgrader->bulk_upgrade( $updates, array( 'clear_update_cache' => false ) );
			foreach ( $updates as $i => $update ) {
				$ok                                       = is_array( $done ) && isset( $done[ $i ] ) && $done[ $i ] && ! is_wp_error( $done[ $i ] );
				$result[ $ok ? 'installed' : 'failed' ][] = $names[ $i ];
			}
		}
		wp_clean_update_cache();
		return $result;
	}

	/**
	 * Ask WordPress.org for the translation of one plugin or theme; queue it when there is one.
	 *
	 * @param array $updates Queued language updates (objects for Language_Pack_Upgrader).
	 * @param array $names   Their names, same keys.
	 * @param array $result  The result being built.
	 */
	private static function collect( string $type, string $slug, string $version, string $name, string $locale, array &$updates, array &$names, array &$result ): void {
		if ( self::installed( $type, $slug, $locale ) ) {
			$result['installed'][] = $name;
			return;
		}
		$api = translations_api( $type . 's', array( 'slug' => $slug, 'version' => $version ) );
		if ( is_wp_error( $api ) || ! is_array( $api ) || ! isset( $api['translations'] ) ) {
			// No answer from WordPress.org (a plugin it does not know answers with an empty list).
			$result['failed'][]    = $name;
			$result['unreachable'] = true;
			return;
		}
		$row = self::offered( (array) $api['translations'], $locale );
		if ( null === $row || empty( $row['package'] ) ) {
			$result['unavailable'][] = $name;
			return;
		}
		$updates[] = (object) array(
			'type'       => $type,
			'slug'       => $slug,
			'language'   => $locale,
			'version'    => isset( $row['version'] ) ? (string) $row['version'] : $version,
			'updated'    => isset( $row['updated'] ) ? (string) $row['updated'] : '',
			'package'    => (string) $row['package'],
			'autoupdate' => true,
		);
		$names[] = $name;
	}

	/**
	 * The entry for $locale in a translations API list, or null.
	 */
	private static function offered( array $list, string $locale ): ?array {
		foreach ( $list as $row ) {
			if ( is_array( $row ) && isset( $row['language'] ) && $locale === $row['language'] ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * Whether the translation of a plugin or theme is installed for $locale.
	 */
	private static function installed( string $type, string $slug, string $locale ): bool {
		$base = WP_LANG_DIR . '/' . $type . 's/' . $slug . '-' . $locale;
		return file_exists( $base . '.mo' ) || file_exists( $base . '.l10n.php' );
	}
}
