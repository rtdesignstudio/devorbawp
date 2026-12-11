<?php
/**
 * Titles of classic widgets: translated on the front end through `widget_title`, registered
 * when a widget instance is saved. Domain `Widgets`, name `widget title - {md5( title )}`
 * (the WPML naming, so a later import is a straight copy).
 *
 * @package DeVorba
 */

namespace DeVorba\Strings;

defined( 'ABSPATH' ) || exit;

class Widgets {

	const DOMAIN = 'Widgets';

	public static function init(): void {
		add_filter( 'widget_title', array( __CLASS__, 'filter_title' ), 10, 1 );
		add_filter( 'widget_update_callback', array( __CLASS__, 'on_update' ), 10, 1 );
	}

	public static function name( string $title ): string {
		return 'widget title - ' . md5( $title );
	}

	/**
	 * @param mixed $title
	 * @return mixed
	 */
	public static function filter_title( $title ) {
		if ( ! is_string( $title ) || '' === $title ) {
			return $title;
		}
		$map = Gettext::current_map();
		if ( ! isset( $map[ self::DOMAIN ][''] ) ) {
			return $title;
		}
		$name = self::name( $title );
		return isset( $map[ self::DOMAIN ][''][ $name ] ) ? $map[ self::DOMAIN ][''][ $name ] : $title;
	}

	/**
	 * Register the title of the instance being saved; the instance is returned unchanged.
	 *
	 * @param mixed $instance
	 * @return mixed
	 */
	public static function on_update( $instance ) {
		if ( is_array( $instance ) && isset( $instance['title'] ) && is_string( $instance['title'] ) && '' !== $instance['title'] ) {
			Store::register_many(
				array(
					array(
						'domain'  => self::DOMAIN,
						'context' => '',
						'name'    => self::name( $instance['title'] ),
						'value'   => $instance['title'],
					),
				)
			);
		}
		return $instance;
	}

	/**
	 * Register the titles of the classic widgets already placed in sidebars (activation and
	 * upgrade). Widgets are found through sidebars_widgets ("{id_base}-{number}"), so nothing
	 * depends on widgets_init having run; inactive widgets and block widgets are skipped.
	 */
	public static function register_all(): void {
		$rows = array();
		foreach ( (array) get_option( 'sidebars_widgets', array() ) as $sidebar => $ids ) {
			if ( 'wp_inactive_widgets' === $sidebar || ! is_array( $ids ) ) {
				continue;
			}
			foreach ( $ids as $widget_id ) {
				if ( ! is_string( $widget_id ) || ! preg_match( '/^(.+)-(\d+)$/', $widget_id, $m ) ) {
					continue;
				}
				$instances = get_option( 'widget_' . $m[1], array() );
				$instance  = is_array( $instances ) && isset( $instances[ (int) $m[2] ] ) ? $instances[ (int) $m[2] ] : null;
				if ( is_array( $instance ) && isset( $instance['title'] ) && is_string( $instance['title'] ) && '' !== $instance['title'] ) {
					$rows[] = array(
						'domain'  => self::DOMAIN,
						'context' => '',
						'name'    => self::name( $instance['title'] ),
						'value'   => $instance['title'],
					);
				}
			}
		}
		if ( array() !== $rows ) {
			Store::register_many( $rows );
		}
	}
}
