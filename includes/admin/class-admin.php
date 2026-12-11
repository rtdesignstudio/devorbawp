<?php
/**
 * Admin working language (admin bar switcher), the duplicate action, notices and assets.
 *
 * @package DeVorba
 */

namespace DeVorba\Admin;

use DeVorba\Core\Context;
use DeVorba\Core\Duplicator;
use DeVorba\Core\Switcher;

defined( 'ABSPATH' ) || exit;

class Admin {

	const LANG_ACTION      = 'devorba_admin_lang';
	const DUPLICATE_ACTION = 'devorba_duplicate';
	const NOTICE_ARG       = 'devorba_notice';

	public static function init(): void {
		add_action( 'admin_post_' . self::LANG_ACTION, array( __CLASS__, 'handle_admin_lang' ) );
		add_action( 'admin_post_' . self::DUPLICATE_ACTION, array( __CLASS__, 'handle_duplicate' ) );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 100 );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notices' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'enqueue_editor_lang' ) );
	}

	/**
	 * Block editor: send the edited content's language with every REST request (apiFetch middleware).
	 * On post.php the request language is already the edited post's (Context).
	 */
	public static function enqueue_editor_lang(): void {
		$lang = Context::current();
		if ( Context::ALL === $lang ) {
			return;
		}
		wp_enqueue_script( 'devorba-editor-lang', DEVORBA_URL . 'assets/editor-lang.js', array( 'wp-api-fetch' ), DEVORBA_VERSION, false );
		wp_add_inline_script(
			'devorba-editor-lang',
			'window.devorbaEditorLang = ' . wp_json_encode(
				array(
					'lang'   => $lang,
					'header' => Context::HEADER,
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Display name of a language ("All languages" for the admin "all" value).
	 */
	public static function language_label( string $code ): string {
		if ( Context::ALL === $code ) {
			return __( 'All languages', 'devorba' );
		}
		$language = devorba_get_language( $code );
		return $language ? $language['native'] : $code;
	}

	/**
	 * Small flag image, or the language code when there is no flag file.
	 */
	public static function flag_html( string $code ): string {
		$url = Switcher::flag_url( $code );
		if ( '' === $url ) {
			return '<span class="devorba-code">' . esc_html( $code ) . '</span>';
		}
		return '<img class="devorba-flag-img" src="' . esc_url( $url ) . '" alt="" width="16" height="12" style="width:16px;height:12px" />';
	}

	/**
	 * Nonce URL that sets the admin working language ('all' or an active code).
	 */
	public static function lang_url( string $lang ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::LANG_ACTION,
					'lang'   => $lang,
				),
				admin_url( 'admin-post.php' )
			),
			self::LANG_ACTION
		);
	}

	/**
	 * Nonce URL that duplicates a post into $lang.
	 */
	public static function duplicate_url( int $post_id, string $lang ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::DUPLICATE_ACTION,
					'post'   => $post_id,
					'lang'   => $lang,
				),
				admin_url( 'admin-post.php' )
			),
			self::duplicate_nonce_action( $post_id, $lang )
		);
	}

	private static function duplicate_nonce_action( int $post_id, string $lang ): string {
		return 'devorba_duplicate_' . $post_id . '_' . $lang;
	}

	/**
	 * Whether the current user may duplicate a post (edit the source, create posts of its type).
	 */
	public static function can_duplicate( int $post_id ): bool {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return false;
		}
		$type = get_post_type_object( $post->post_type );
		return $type && current_user_can( $type->cap->create_posts );
	}

	/**
	 * admin-post.php?action=devorba_admin_lang
	 */
	public static function handle_admin_lang(): void {
		$lang = isset( $_GET['lang'] ) ? sanitize_text_field( wp_unslash( $_GET['lang'] ) ) : '';
		$lang = strtolower( $lang );
		if ( ! current_user_can( 'edit_posts' ) || ! self::nonce_ok( self::LANG_ACTION ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'devorba' ), '', array( 'response' => 403 ) );
		}
		if ( Context::ALL === $lang || array_key_exists( $lang, devorba_active_languages() ) ) {
			update_user_meta( get_current_user_id(), 'devorba_admin_lang', $lang );
			Context::reset();
		}
		self::redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
	}

	/**
	 * admin-post.php?action=devorba_duplicate&post=&lang=
	 */
	public static function handle_duplicate(): void {
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
		$lang    = isset( $_GET['lang'] ) ? strtolower( sanitize_text_field( wp_unslash( $_GET['lang'] ) ) ) : '';
		if ( ! self::can_duplicate( $post_id ) || ! self::nonce_ok( self::duplicate_nonce_action( $post_id, $lang ) ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'devorba' ), '', array( 'response' => 403 ) );
		}
		$new_id = Duplicator::duplicate( $post_id, $lang );
		if ( is_wp_error( $new_id ) ) {
			$back = wp_get_referer() ? wp_get_referer() : admin_url( 'edit.php?post_type=' . rawurlencode( (string) get_post_type( $post_id ) ) );
			self::redirect( add_query_arg( self::NOTICE_ARG, $new_id->get_error_code(), remove_query_arg( self::NOTICE_ARG, $back ) ) );
		}
		self::redirect( (string) get_edit_post_link( $new_id, 'raw' ) );
	}

	/**
	 * Verify the _wpnonce request argument for an action.
	 */
	public static function nonce_ok( string $action ): bool {
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		return '' !== $nonce && false !== wp_verify_nonce( $nonce, $action );
	}

	/**
	 * Safe redirect and stop (the only place that exits).
	 */
	public static function redirect( string $url ): void {
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Admin bar: working language switcher (admin screens only).
	 *
	 * @param \WP_Admin_Bar $bar
	 */
	public static function admin_bar( $bar ): void {
		if ( ! $bar instanceof \WP_Admin_Bar || ! is_admin() || ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		$current = Context::current();
		$bar->add_node(
			array(
				'id'    => 'devorba-lang',
				'title' => self::admin_bar_title( $current ),
				'href'  => false,
			)
		);
		$bar->add_node(
			array(
				'id'     => 'devorba-lang-all',
				'parent' => 'devorba-lang',
				'title'  => esc_html( self::language_label( Context::ALL ) ),
				'href'   => self::lang_url( Context::ALL ),
				'meta'   => array( 'class' => Context::ALL === $current ? 'devorba-current' : '' ),
			)
		);
		foreach ( devorba_active_languages() as $code => $language ) {
			$bar->add_node(
				array(
					'id'     => 'devorba-lang-' . $code,
					'parent' => 'devorba-lang',
					'title'  => self::flag_html( $code ) . ' ' . esc_html( $language['native'] ),
					'href'   => self::lang_url( $code ),
					'meta'   => array( 'class' => $code === $current ? 'devorba-current' : '' ),
				)
			);
		}
	}

	private static function admin_bar_title( string $current ): string {
		if ( Context::ALL === $current ) {
			return '<span class="ab-label">' . esc_html( self::language_label( Context::ALL ) ) . '</span>';
		}
		/* translators: %s: language name */
		$text = sprintf( __( 'Language: %s', 'devorba' ), self::language_label( $current ) );
		return self::flag_html( $current ) . ' <span class="ab-label">' . esc_html( $text ) . '</span>';
	}

	/**
	 * Warning on plain permalinks; error notice after a failed admin action (the code comes from the redirect).
	 */
	public static function admin_notices(): void {
		if ( '' === (string) get_option( 'permalink_structure' ) && current_user_can( 'manage_options' ) ) {
			echo '<div class="notice notice-warning"><p>'
				. esc_html__( 'DeVorbaWP needs pretty permalinks: with plain permalinks only the default language can be reached.', 'devorba' )
				. ' <a href="' . esc_url( admin_url( 'options-permalink.php' ) ) . '">' . esc_html__( 'Permalink settings', 'devorba' ) . '</a></p></div>';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only, maps a known code to a fixed text.
		$code = isset( $_GET[ self::NOTICE_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::NOTICE_ARG ] ) ) : '';
		if ( '' === $code ) {
			return;
		}
		$messages = array(
			'devorba_exists'           => __( 'A translation in this language already exists.', 'devorba' ),
			'devorba_not_translatable' => __( 'This content cannot be translated.', 'devorba' ),
			'devorba_bad_lang'         => __( 'The language is not active.', 'devorba' ),
		);
		$message  = $messages[ $code ] ?? __( 'The translation could not be created.', 'devorba' );
		echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
	}

	/**
	 * Load admin.css on the screens that carry DeVorba UI.
	 */
	public static function enqueue(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && in_array( $screen->base, array( 'edit', 'edit-tags', 'post', 'term' ), true ) ) {
			wp_enqueue_style( 'devorba-admin', DEVORBA_URL . 'assets/admin.css', array(), DEVORBA_VERSION );
		}
	}
}
