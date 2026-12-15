<?php
/**
 * One-time notices about changes of an update. Options fallback (0.5.1): on a site upgraded from
 * 0.5.0 that stores ACF/SCF option values per language, the new fallback stays off
 * (Plugin::keep_previous_defaults()); administrators are told once, on the DeVorbaWP Settings
 * screen and on the options pages, where to turn it on.
 *
 * @package DeVorba
 */

namespace DeVorba\Admin;

use DeVorba\Installer;
use DeVorba\Plugin;

defined( 'ABSPATH' ) || exit;

class UpgradeNotices {

	const DISMISS_ACTION = 'devorba_dismiss_options_fallback';

	public static function init(): void {
		add_action( 'admin_notices', array( __CLASS__, 'options_fallback' ) );
		add_action( 'admin_post_' . self::DISMISS_ACTION, array( __CLASS__, 'dismiss_options_fallback' ) );
		add_action( 'admin_notices', array( __CLASS__, 'rescan' ) );
		add_action( 'admin_notices', array( __CLASS__, 'collation' ) );
		add_action( 'admin_post_' . self::ALIGN_ACTION, array( __CLASS__, 'align_collation' ) );
	}

	const ALIGN_ACTION = 'devorba_align_collation';

	/**
	 * Who may see the collation notice and convert the table: on multisite the database is
	 * shared, so only a super admin.
	 */
	public static function can_align(): bool {
		return is_multisite() ? is_super_admin() : current_user_can( 'manage_options' );
	}

	/**
	 * The stored collation check (Installer::collation_state()). Fine: probed again only when it
	 * is older than Installer::COLLATION_TTL (or never ran), so an ordinary admin screen reads the
	 * autoloaded state, with no query and no write.
	 */
	public static function collation_state(): array {
		$state = Installer::collation_state();
		if ( 'ok' !== $state['kind'] ) {
			// While there is a problem, every screen probes the joins again (two queries that read
			// no rows), so the notice goes as soon as it is fixed; the full check, and a write, only
			// when the result changed.
			return Installer::collation_problem() === $state['problem'] ? $state : Installer::check_collation();
		}
		if ( $state['checked'] > time() - Installer::COLLATION_TTL ) {
			return $state;
		}
		return Installer::check_collation();
	}

	/**
	 * Every admin screen, for administrators (super admins on multisite): the language joins
	 * fail, so translated content is not found and its pages answer 404; or the last conversion
	 * failed. A button (POST, nonce) converts the translations table when that fixes it.
	 */
	public static function collation(): void {
		if ( ! self::can_align() ) {
			return;
		}
		$state = self::collation_state();
		if ( 'ok' === $state['kind'] && '' === $state['failed'] ) {
			return;
		}
		global $wpdb;
		echo '<div class="notice notice-error devorba-collation-notice"><p>';
		if ( 'collation' === $state['kind'] ) {
			echo '<strong>' . esc_html__( 'DeVorbaWP cannot find translated content: its database tables use another collation than the WordPress tables.', 'devorba' ) . '</strong> '
				/* translators: %s: database error. */
				. esc_html( sprintf( __( 'Translated pages may answer 404 until this is fixed. Database error: %s', 'devorba' ), $state['problem'] ) );
		} elseif ( 'other' === $state['kind'] ) {
			/* translators: %s: database error. */
			echo esc_html( sprintf( __( 'A database check of DeVorbaWP failed: %s', 'devorba' ), $state['problem'] ) );
		}
		if ( '' !== $state['failed'] ) {
			/* translators: %s: database error. */
			echo ' ' . esc_html( sprintf( __( 'The conversion failed: %s', 'devorba' ), $state['failed'] ) );
		}
		echo '</p>';
		if ( $state['core_split'] ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: 1: table name, 2: collation, 3: table name, 4: collation. */
					__( '%1$s (%2$s) and %3$s (%4$s) use different collations: ask your host to convert the WordPress tables to one collation.', 'devorba' ),
					$wpdb->posts,
					$state['core'],
					$wpdb->term_taxonomy,
					$state['terms']
				)
			) . '</p>';
		} elseif ( $state['fixable'] ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><p>'
				. '<input type="hidden" name="action" value="' . esc_attr( self::ALIGN_ACTION ) . '" />';
			wp_nonce_field( self::ALIGN_ACTION );
			echo '<button type="submit" class="button button-primary">'
				/* translators: %s: collation name. */
				. esc_html( sprintf( __( 'Convert the DeVorbaWP tables to %s', 'devorba' ), $state['core'] ) )
				. '</button></p></form>';
		}
		echo '</div>';
	}

	/**
	 * admin-post (POST): convert the translations table, then go back. The result (or the
	 * failure) is in the stored state the notice shows.
	 *
	 * @param bool $redirect Redirect back (false in tests).
	 */
	public static function align_collation( $redirect = true ): void {
		if ( ! self::can_align() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'devorba' ), 403 );
		}
		if ( false !== $redirect ) {
			check_admin_referer( self::ALIGN_ACTION );
		}
		Installer::align_collation();
		if ( false !== $redirect ) {
			wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=devorba' ) );
			exit;
		}
	}

	/**
	 * Strings screen, after the schema 5 upgrade, when strings of a theme or plugin have no
	 * stored locations: a rescan classifies them (admin only or front end). Any scan hides it.
	 */
	public static function rescan(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'devorba-strings' !== $page || ! get_option( Plugin::RESCAN_NOTICE ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="notice notice-info devorba-upgrade-notice"><p><strong>' . esc_html__( 'Rescan the theme and plugins to classify admin-only strings.', 'devorba' ) . '</strong> '
			. esc_html__( 'Some strings were registered before DeVorbaWP stored where they appear in the code, so it cannot tell yet whether they are shown on the site. Use Tools → Scan for the theme and each plugin; a rescan also refines the classification made at the update, which saw only a few locations per string.', 'devorba' )
			. '</p></div>';
	}

	/**
	 * Whether this screen is the DeVorbaWP Settings screen or an ACF/SCF options page.
	 */
	private static function on_screen(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( '' === $page ) {
			return false;
		}
		if ( 'devorba-settings' === $page ) {
			return true;
		}
		if ( function_exists( 'acf_get_options_pages' ) ) {
			foreach ( (array) acf_get_options_pages() as $options_page ) {
				if ( isset( $options_page['menu_slug'] ) && sanitize_key( $options_page['menu_slug'] ) === $page ) {
					return true;
				}
			}
		}
		return false;
	}

	public static function options_fallback(): void {
		// Nothing to tell once the fallback is on (turned on in the settings or from code).
		if ( ! get_option( Plugin::OPTIONS_FALLBACK_NOTICE ) || ! empty( \DeVorba\Core\Settings::get()['acf_options_fallback'] ) || ! current_user_can( 'manage_options' ) || ! self::on_screen() ) {
			return;
		}
		$settings = admin_url( 'admin.php?page=devorba-settings&section=advanced' );
		$dismiss  = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS_ACTION ), self::DISMISS_ACTION );
		echo '<div class="notice notice-info devorba-upgrade-notice"><p>'
			. esc_html__( 'New in DeVorbaWP 0.5.1: on options pages, every field left empty in a language can show the default language value on the site. This site already has option values per language, so it stays as before: only the fields set to "Fall back to the default language" do so.', 'devorba' )
			. ' ' . sprintf(
				/* translators: %s: name of a setting, linked. */
				esc_html__( 'To use it, turn on %s in DeVorbaWP → Settings → Advanced.', 'devorba' ),
				'<a href="' . esc_url( $settings ) . '">' . esc_html__( 'Fill empty option fields from the default language', 'devorba' ) . '</a>'
			)
			. '</p><p><a class="button" href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Got it, hide this notice', 'devorba' ) . '</a></p></div>';
	}

	/**
	 * admin-post: hide the notice for good, then go back.
	 *
	 * @param bool $redirect Redirect back (false in tests).
	 */
	public static function dismiss_options_fallback( $redirect = true ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'devorba' ), 403 );
		}
		if ( false !== $redirect ) {
			check_admin_referer( self::DISMISS_ACTION );
		}
		delete_option( Plugin::OPTIONS_FALLBACK_NOTICE );
		if ( false !== $redirect ) {
			wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=devorba-settings' ) );
			exit;
		}
	}
}
