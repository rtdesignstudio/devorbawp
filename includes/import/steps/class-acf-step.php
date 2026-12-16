<?php
/**
 * Import step "acf" (V3): the WPML preference (wpml_cf_preferences) of ACF/SCF fields stored in
 * the database becomes their DeVorba "Translation" setting (devorba_translate), when the field
 * has none. Fields defined locally (acf-json, PHP) are not modified: they stay on the
 * compatibility fallback and are only counted. Runs only while ACF/SCF is active, in batches of
 * field post IDs.
 *
 * The stored settings (serialized post_content) are rewritten directly, with only the new key
 * added, then the post and ACF caches are flushed. acf_update_field() is not used: it saves
 * through wp_update_post(), whose content_save_pre (kses for a user without unfiltered_html,
 * e.g. WP-CLI's user 0) rewrites "&", "<" and tags inside the serialized string and breaks it,
 * and it unslashes the field, which drops literal backslashes.
 *
 * @package DeVorba
 */

namespace DeVorba\Import\Steps;

use DeVorba\Compat\Wpml\AcfPreferences;
use DeVorba\Core\Settings;
use DeVorba\Import\Engine;
use DeVorba\Import\Source;
use DeVorba\Integrations\Acf\Fields;

defined( 'ABSPATH' ) || exit;

class AcfStep {

	/**
	 * Field setting written by the step.
	 */
	const SETTING = 'devorba_translate';

	/**
	 * Field setting read by the step.
	 */
	const PREFERENCE = 'wpml_cf_preferences';

	/**
	 * Most fields per batch (each update writes one post and flushes its caches).
	 */
	const MAX_BATCH = 200;

	public static function register(): void {
		Engine::register_step( 'acf', array( __CLASS__, 'run' ) );
	}

	public static function active(): bool {
		return function_exists( 'acf_get_field' ) && function_exists( 'acf_flush_field_cache' );
	}

	/**
	 * Process the database fields after the cursor (field post ID).
	 *
	 * @param array $state Engine state.
	 */
	public static function run( array $state, int $batch = self::MAX_BATCH ): array {
		global $wpdb;
		$state['report'] = isset( $state['report'] ) && is_array( $state['report'] ) ? $state['report'] : array();
		$report          = array_replace(
			array(
				'updated' => 0,
				'kept'    => 0,
				'local'   => 0,
			),
			isset( $state['report']['acf'] ) && is_array( $state['report']['acf'] ) ? $state['report']['acf'] : array()
		);
		if ( ! self::active() ) {
			$state['report']['acf'] = $report;
			$state                  = Engine::log( $state, __( 'ACF is not active: field translation modes were not imported.', 'devorba' ) );
			$state['step_complete'] = true;
			return $state;
		}

		$batch  = min( max( 1, $batch ), self::MAX_BATCH );
		$cursor = isset( $state['cursor'] ) ? (int) $state['cursor'] : 0;
		$posts  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_name, post_excerpt, post_parent, post_content FROM {$wpdb->posts} WHERE post_type = 'acf-field' AND ID > %d AND post_content LIKE %s ORDER BY ID LIMIT %d",
				$cursor,
				'%' . $wpdb->esc_like( self::PREFERENCE ) . '%',
				$batch
			),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( $wpdb->last_error );
		}
		$posts = (array) $posts;
		foreach ( $posts as $post ) {
			$settings = Source::unserialize( (string) $post['post_content'] );
			$action   = self::action( $post, $settings );
			if ( 'kept' === $action ) {
				$report['kept']++;
			}
			if ( 'update' !== $action ) {
				continue;
			}
			$settings[ self::SETTING ] = self::preference_mode( $settings );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- the format ACF stores.
			$written = $wpdb->update( $wpdb->posts, array( 'post_content' => serialize( $settings ) ), array( 'ID' => (int) $post['ID'] ), array( '%s' ), array( '%d' ) );
			if ( false === $written ) {
				throw new \RuntimeException( '' !== $wpdb->last_error ? $wpdb->last_error : 'Could not update ACF field ' . (int) $post['ID'] . '.' );
			}
			clean_post_cache( (int) $post['ID'] );
			acf_flush_field_cache(
				array(
					'key'    => (string) $post['post_name'],
					'name'   => (string) $post['post_excerpt'],
					'parent' => (int) $post['post_parent'],
				)
			);
			$report['updated']++;
		}
		if ( $posts ) {
			Fields::flush();
			$cursor = (int) end( $posts )['ID'];
		}
		$state['cursor'] = $cursor;

		if ( count( $posts ) < $batch ) {
			$report['local']        = self::local_fields();
			$state['report']['acf'] = $report;
			$state                  = Engine::log(
				$state,
				sprintf(
					/* translators: 1: updated fields, 2: fields that kept their mode, 3: local fields. */
					__( 'ACF field modes imported: %1$d fields updated, %2$d kept their own mode, %3$d local fields left on the compatibility fallback.', 'devorba' ),
					$report['updated'],
					$report['kept'],
					$report['local']
				)
			);
			$state['step_complete'] = true;
			return $state;
		}
		$state['report']['acf'] = $report;
		return $state;
	}

	/**
	 * What the step does with a database field: 'update' (a valid WPML preference and no mode of
	 * its own), 'kept' (it has a mode), '' (no valid preference, or also defined locally: ACF uses
	 * the local definition, counted by local_fields()).
	 *
	 * @param array $post     ID, post_name.
	 * @param mixed $settings Unserialized post_content.
	 */
	private static function action( array $post, $settings ): string {
		if ( ! is_array( $settings ) || '' === self::preference_mode( $settings ) || self::is_local( (string) $post['post_name'] ) ) {
			return '';
		}
		return self::has_mode( $settings ) ? 'kept' : 'update';
	}

	/**
	 * What the step would do, without writing (the dry run, Analysis): the same counts as its
	 * report (updated, kept, local), and whether ACF/SCF is active (without it the step does
	 * nothing and every count is 0).
	 *
	 * @return array active, updated, kept, local.
	 */
	public static function preview(): array {
		global $wpdb;
		$out = array(
			'active'  => self::active(),
			'updated' => 0,
			'kept'    => 0,
			'local'   => 0,
		);
		if ( ! $out['active'] ) {
			return $out;
		}
		$cursor = 0;
		do {
			$posts = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_name, post_content FROM {$wpdb->posts} WHERE post_type = 'acf-field' AND ID > %d AND post_content LIKE %s ORDER BY ID LIMIT %d",
					$cursor,
					'%' . $wpdb->esc_like( self::PREFERENCE ) . '%',
					self::MAX_BATCH
				),
				ARRAY_A
			);
			foreach ( $posts as $post ) {
				$action = self::action( $post, Source::unserialize( (string) $post['post_content'] ) );
				if ( 'update' === $action ) {
					$out['updated']++;
				} elseif ( 'kept' === $action ) {
					$out['kept']++;
				}
				$cursor = (int) $post['ID'];
			}
		} while ( count( $posts ) === self::MAX_BATCH );
		$out['local'] = self::local_fields();
		return $out;
	}

	/**
	 * Local fields (acf-json, PHP) with a valid preference and no mode of their own: they are
	 * not modified and keep using the preference through the compatibility fallback.
	 */
	public static function local_fields(): int {
		if ( ! function_exists( 'acf_get_local_fields' ) ) {
			return 0;
		}
		$count = 0;
		foreach ( (array) acf_get_local_fields() as $field ) {
			if ( is_array( $field ) && '' !== self::preference_mode( $field ) && ! self::has_mode( $field ) ) {
				$count++;
			}
		}
		return $count;
	}

	/**
	 * DeVorba mode mapped from the field's WPML preference, or '' when it has no valid one.
	 */
	private static function preference_mode( array $field ): string {
		$pref = isset( $field[ self::PREFERENCE ] ) ? $field[ self::PREFERENCE ] : null;
		return is_numeric( $pref ) && isset( AcfPreferences::MAP[ (int) $pref ] ) ? AcfPreferences::MAP[ (int) $pref ] : '';
	}

	private static function has_mode( array $field ): bool {
		return isset( $field[ self::SETTING ] ) && is_string( $field[ self::SETTING ] ) && in_array( $field[ self::SETTING ], Settings::FIELD_MODES, true );
	}

	/**
	 * A database field that is also defined locally (acf-json): ACF uses the local definition.
	 */
	private static function is_local( string $key ): bool {
		return '' !== $key && function_exists( 'acf_is_local_field' ) && acf_is_local_field( $key );
	}
}
