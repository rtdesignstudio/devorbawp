<?php
/**
 * "Translations" metabox of the post editor (classic editor, and a panel in the block editor).
 *
 * @package DeVorba
 */

namespace DeVorba\Admin;

use DeVorba\Core\Translations;

defined( 'ABSPATH' ) || exit;

class Metabox {

	const ID           = 'devorba_translations';
	const NONCE_ACTION = 'devorba_metabox';
	const NONCE_FIELD  = 'devorba_metabox_nonce';

	public static function init(): void {
		add_action( 'add_meta_boxes', array( __CLASS__, 'add' ), 10, 2 );
		add_action( 'save_post', array( __CLASS__, 'save' ), 20, 2 );
	}

	/**
	 * @param string         $post_type
	 * @param \WP_Post|mixed $post
	 */
	public static function add( $post_type, $post = null ): void {
		if ( ! is_string( $post_type ) || ! devorba_is_translatable_post_type( $post_type ) ) {
			return;
		}
		add_meta_box( self::ID, __( 'Translations', 'devorba' ), array( __CLASS__, 'render' ), $post_type, 'side', 'default', array( '__back_compat_meta_box' => false ) );
	}

	/**
	 * Language of a post: its row, or the default language for untagged ones.
	 */
	private static function language_of( \WP_Post $post ): string {
		$lang = devorba_get_element_language( $post->ID, 'post_' . $post->post_type );
		return null !== $lang ? $lang : devorba_default_language();
	}

	/**
	 * The language can change only while the element is alone in its group.
	 */
	private static function is_alone( \WP_Post $post ): bool {
		$row = Translations::row( 'post_' . $post->post_type, $post->ID );
		return ! $row || count( Translations::group( (int) $row['group_id'] ) ) <= 1;
	}

	/**
	 * @param \WP_Post $post
	 */
	public static function render( $post ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$type      = 'post_' . $post->post_type;
		$own       = self::language_of( $post );
		$languages = devorba_active_languages();
		$alone     = self::is_alone( $post );
		$known     = devorba_get_translations( $post->ID, $type );

		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		echo '<p><label for="devorba_lang"><strong>' . esc_html__( 'Language of this item', 'devorba' ) . '</strong></label></p>';
		echo '<select name="devorba_lang" id="devorba_lang"' . ( $alone ? '' : ' disabled="disabled"' ) . '>';
		foreach ( $languages as $code => $language ) {
			echo '<option value="' . esc_attr( $code ) . '"' . selected( $own, $code, false ) . '>' . esc_html( $language['native'] ) . '</option>';
		}
		echo '</select>';
		if ( ! $alone ) {
			echo '<p class="description">' . esc_html__( 'The language cannot be changed while the item has translations.', 'devorba' ) . '</p>';
		}

		echo '<ul class="devorba-metabox-list">';
		foreach ( $languages as $code => $language ) {
			if ( $code === $own ) {
				continue;
			}
			echo '<li>' . Admin::flag_html( $code ) . ' <strong>' . esc_html( $language['native'] ) . '</strong> '; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the builder.
			if ( isset( $known[ $code ] ) ) {
				$link = get_edit_post_link( (int) $known[ $code ] );
				if ( $link ) {
					echo '<a href="' . esc_url( $link ) . '">' . esc_html__( 'Edit', 'devorba' ) . '</a>';
				}
			} elseif ( 'auto-draft' === $post->post_status ) {
				echo '<span class="description">' . esc_html__( 'Save first', 'devorba' ) . '</span>';
			} elseif ( Admin::can_duplicate( $post->ID ) ) {
				/* translators: %s: language name */
				$label = sprintf( __( 'Duplicate to %s', 'devorba' ), $language['native'] );
				echo '<a class="button button-small" href="' . esc_url( Admin::duplicate_url( $post->ID, $code ) ) . '">' . esc_html( $label ) . '</a>';
			}
			echo '</li>';
		}
		echo '</ul>';
	}

	/**
	 * @param int      $post_id
	 * @param \WP_Post $post
	 */
	public static function save( $post_id, $post = null ): void {
		$post_id = (int) $post_id;
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		$nonce = isset( $_POST[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ! devorba_is_translatable_post_type( $post->post_type ) || ! isset( $_POST['devorba_lang'] ) ) {
			return;
		}
		$lang = strtolower( sanitize_text_field( wp_unslash( $_POST['devorba_lang'] ) ) );
		if ( ! array_key_exists( $lang, devorba_active_languages() ) || ! self::is_alone( $post ) || $lang === self::language_of( $post ) ) {
			return;
		}
		Translations::set( 'post_' . $post->post_type, $post->ID, $lang );
	}
}
