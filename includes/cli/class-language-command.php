<?php
/**
 * WP-CLI: wp devorba language <list|hide|show> [<code>].
 *
 * The CLI twin of the "Hidden from visitors" switches in Settings → Languages. run() holds the
 * logic and returns data (testable without WP-CLI output); __invoke() prints.
 *
 * @package DeVorba
 */

namespace DeVorba\Cli;

use DeVorba\Core\HiddenLanguages;
use DeVorba\Core\Languages;
use DeVorba\Core\Settings;

defined( 'ABSPATH' ) || exit;

class LanguageCommand {

	/**
	 * Register the command when running under WP-CLI.
	 */
	public static function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'devorba language', __CLASS__ );
		}
	}

	/**
	 * List the active languages, or hide one from visitors, or show it again.
	 *
	 * A hidden language stays active: users who can edit see it on the site, with a label;
	 * visitors are sent to the default language, and it is left out of the language switcher,
	 * the sitemaps and hreflang. The default language cannot be hidden.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : What to do.
	 * ---
	 * options:
	 *   - list
	 *   - hide
	 *   - show
	 * ---
	 *
	 * [<code>]
	 * : Code of an active language (hide, show).
	 *
	 * [--format=<format>]
	 * : Output format of list.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp devorba language list
	 *     wp devorba language hide ru
	 *     wp devorba language show ru
	 *
	 * @param array $args       Positional arguments: the action, the language code.
	 * @param array $assoc_args Flags: format.
	 */
	public function __invoke( $args = array(), $assoc_args = array() ): void {
		$action = isset( $args[0] ) ? (string) $args[0] : 'list';
		$result = $this->run( $action, isset( $args[1] ) ? (string) $args[1] : '' );
		if ( 'error' === $result['status'] ) {
			\WP_CLI::error( $result['message'] );
			return;
		}
		if ( 'list' === $action ) {
			\WP_CLI\Utils\format_items( isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table', $result['rows'], array( 'code', 'name', 'default', 'hidden' ) );
			return;
		}
		\WP_CLI::success( $result['message'] );
	}

	/**
	 * Do $action ('list', 'hide', 'show') for the language $code. Returns [ 'status' =>
	 * 'ok'|'error', 'hidden' => hidden codes afterwards, 'message' => what to print ], and for
	 * list 'rows' => [ [ code, name, default, hidden ] ] (yes/no), one per active language.
	 * Errors (nothing changed): an unknown action, a code that is not an active language, hide
	 * on the default language.
	 */
	public function run( string $action, string $code = '' ): array {
		$settings = Settings::get();
		$code     = strtolower( trim( $code ) );
		if ( 'list' === $action ) {
			$rows = array();
			foreach ( $settings['languages'] as $lang ) {
				$rows[] = array(
					'code'    => $lang,
					'name'    => Languages::translated_name( $lang ),
					'default' => $lang === $settings['default_language'] ? 'yes' : 'no',
					'hidden'  => HiddenLanguages::is_hidden( $lang ) ? 'yes' : 'no',
				);
			}
			return array(
				'status'  => 'ok',
				'hidden'  => HiddenLanguages::codes(),
				'message' => '',
				'rows'    => $rows,
			);
		}
		if ( ! in_array( $action, array( 'hide', 'show' ), true ) ) {
			/* translators: %s: the action given on the command line */
			return self::error( sprintf( __( 'Unknown action "%s". Use list, hide or show.', 'devorba' ), $action ) );
		}
		if ( ! in_array( $code, $settings['languages'], true ) ) {
			return self::error(
				'' === $code
					? __( 'Give the code of an active language, for example: wp devorba language hide ru', 'devorba' )
					/* translators: %s: a language code */
					: sprintf( __( '"%s" is not an active language. See wp devorba language list.', 'devorba' ), $code )
			);
		}
		if ( 'hide' === $action && $code === $settings['default_language'] ) {
			return self::error( __( 'The default language cannot be hidden.', 'devorba' ) );
		}
		$hidden = array_values( array_diff( HiddenLanguages::codes(), array( $code ) ) );
		if ( 'hide' === $action ) {
			$hidden[] = $code;
		}
		$settings['hidden_languages'] = $hidden;
		Settings::update( $settings );
		$name = Languages::translated_name( $code );
		return array(
			'status'  => 'ok',
			'hidden'  => HiddenLanguages::codes(),
			'message' => 'hide' === $action
				/* translators: %s: a language name */
				? sprintf( __( '%s is hidden from visitors: they are sent to the default language. Users who can edit still see it.', 'devorba' ), $name )
				/* translators: %s: a language name */
				: sprintf( __( '%s is shown to visitors.', 'devorba' ), $name ),
		);
	}

	private static function error( string $message ): array {
		return array(
			'status'  => 'error',
			'hidden'  => HiddenLanguages::codes(),
			'message' => $message,
		);
	}
}
