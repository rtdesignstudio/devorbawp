<?php
/**
 * Term edit screen: language display and "Add translation" links, plus the admin-post action.
 *
 * @package DeVorba
 */

namespace DeVorba\Admin;

use DeVorba\Core\Duplicator;

defined( 'ABSPATH' ) || exit;

class TermForm {

	const ACTION = 'devorba_duplicate_term';

	public static function init(): void {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_duplicate' ) );
		add_action( 'current_screen', array( __CLASS__, 'on_screen' ) );
	}

	/**
	 * @param \WP_Screen $screen
	 */
	public static function on_screen( $screen ): void {
		if ( $screen instanceof \WP_Screen && 'term' === $screen->base && $screen->taxonomy && devorba_is_translatable_taxonomy( $screen->taxonomy ) ) {
			add_action( $screen->taxonomy . '_edit_form_fields', array( __CLASS__, 'render' ), 10, 2 );
		}
	}

	private static function nonce_action( int $tt_id, string $lang ): string {
		return 'devorba_duplicate_term_' . $tt_id . '_' . $lang;
	}

	public static function duplicate_url( int $tt_id, string $lang ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ACTION,
					'tt'     => $tt_id,
					'lang'   => $lang,
				),
				admin_url( 'admin-post.php' )
			),
			self::nonce_action( $tt_id, $lang )
		);
	}

	/**
	 * Whether the user may create translations of terms of a taxonomy.
	 */
	public static function can_duplicate( string $taxonomy, int $term_id = 0 ): bool {
		$tax = get_taxonomy( $taxonomy );
		if ( ! $tax || ! current_user_can( $tax->cap->manage_terms ) ) {
			return false;
		}
		// Per-object meta capability for the source term when known.
		return $term_id > 0 ? current_user_can( 'edit_term', $term_id ) : current_user_can( $tax->cap->edit_terms );
	}

	/**
	 * Table rows of the term edit form.
	 *
	 * @param \WP_Term $term
	 * @param string   $taxonomy
	 */
	public static function render( $term, $taxonomy = '' ): void {
		if ( ! $term instanceof \WP_Term || ! devorba_is_translatable_taxonomy( $term->taxonomy ) ) {
			return;
		}
		$type  = 'tax_' . $term->taxonomy;
		$tt    = (int) $term->term_taxonomy_id;
		$own   = devorba_get_element_language( $tt, $type );
		$own   = null !== $own ? $own : devorba_default_language();
		$known = devorba_get_translations( $tt, $type );
		$can   = self::can_duplicate( $term->taxonomy, (int) $term->term_id );

		echo '<tr class="form-field devorba-term-lang"><th scope="row">' . esc_html__( 'Translations', 'devorba' ) . '</th><td>';
		echo '<p>' . esc_html__( 'Language:', 'devorba' ) . ' ' . Admin::flag_html( $own ) . ' <strong>' . esc_html( Admin::language_label( $own ) ) . '</strong></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the builder.
		echo '<ul>';
		foreach ( devorba_active_languages() as $code => $language ) {
			if ( $code === $own ) {
				continue;
			}
			echo '<li>' . Admin::flag_html( $code ) . ' ' . esc_html( $language['native'] ) . ': '; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the builder.
			if ( isset( $known[ $code ] ) ) {
				$target = Duplicator::term_by_tt( (int) $known[ $code ] );
				$link   = $target ? get_edit_term_link( $target->term_id, $target->taxonomy ) : '';
				if ( $link ) {
					echo '<a href="' . esc_url( $link ) . '">' . esc_html__( 'Edit', 'devorba' ) . '</a>';
				}
			} elseif ( $can ) {
				echo '<a class="button button-small" href="' . esc_url( self::duplicate_url( $tt, $code ) ) . '">' . esc_html__( 'Add translation', 'devorba' ) . '</a>';
			}
			echo '</li>';
		}
		echo '</ul></td></tr>';
	}

	/**
	 * admin-post.php?action=devorba_duplicate_term&tt=&lang=
	 */
	public static function handle_duplicate(): void {
		$tt_id = isset( $_GET['tt'] ) ? absint( $_GET['tt'] ) : 0;
		$lang  = isset( $_GET['lang'] ) ? strtolower( sanitize_text_field( wp_unslash( $_GET['lang'] ) ) ) : '';
		$term  = $tt_id ? Duplicator::term_by_tt( $tt_id ) : null;
		if ( ! $term || ! self::can_duplicate( $term->taxonomy, (int) $term->term_id ) || ! Admin::nonce_ok( self::nonce_action( $tt_id, $lang ) ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'devorba' ), '', array( 'response' => 403 ) );
		}
		$new_tt = Duplicator::duplicate_term( $tt_id, $lang );
		if ( is_wp_error( $new_tt ) ) {
			$back = wp_get_referer() ? wp_get_referer() : (string) get_edit_term_link( $term->term_id, $term->taxonomy );
			Admin::redirect( add_query_arg( Admin::NOTICE_ARG, $new_tt->get_error_code(), remove_query_arg( Admin::NOTICE_ARG, $back ) ) );
		}
		$new  = Duplicator::term_by_tt( (int) $new_tt );
		$edit = $new ? get_edit_term_link( $new->term_id, $new->taxonomy ) : '';
		Admin::redirect( $edit ? $edit : admin_url() );
	}
}
