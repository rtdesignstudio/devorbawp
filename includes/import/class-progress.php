<?php
/**
 * Progress of an import, per step, for the admin screen: [ id, label, status, done, total,
 * detail ] where status is done, current or pending. A total of 0 means the size of the step
 * is not known (the screen shows an indeterminate bar).
 *
 * The steps keep a cursor, not a count: links and strings are counted up to their cursor (one
 * indexed range count), the URL checks of the verification are counted by their cursor.
 *
 * @package DeVorba
 */

namespace DeVorba\Import;

use DeVorba\Import\Steps\TranslationsStep;

defined( 'ABSPATH' ) || exit;

class Progress {

	/**
	 * Translated step labels, keyed by step id.
	 */
	public static function labels(): array {
		return array(
			'settings'     => __( 'Settings', 'devorba' ),
			'translations' => __( 'Translation links', 'devorba' ),
			'acf'          => __( 'ACF field modes', 'devorba' ),
			'strings'      => __( 'Strings', 'devorba' ),
			'verify'       => __( 'Verification', 'devorba' ),
		);
	}

	public static function label( string $step ): string {
		$labels = self::labels();
		return isset( $labels[ $step ] ) ? $labels[ $step ] : $step;
	}

	/**
	 * One entry per step of Engine::STEPS.
	 *
	 * @param array $state Engine state.
	 */
	public static function steps( array $state ): array {
		$current = (string) $state['step'];
		$index   = array_search( $current, Engine::STEPS, true );
		$all     = ! empty( $state['done'] );
		$totals  = isset( $state['totals'] ) && is_array( $state['totals'] ) ? $state['totals'] : array();
		$out     = array();
		foreach ( Engine::STEPS as $i => $step ) {
			$total = self::known_total( $step, $totals );
			$entry = array(
				'id'     => $step,
				'label'  => self::label( $step ),
				'status' => 'pending',
				'done'   => 0,
				'total'  => $total,
				'detail' => '',
			);
			if ( $all || ( false !== $index && $i < $index ) ) {
				$entry['status'] = 'done';
				$entry['total']  = max( 1, $total );
				$entry['done']   = $entry['total'];
			} elseif ( false !== $index && $i === $index ) {
				$entry = array_replace( $entry, self::current( $step, $state, $total ), array( 'status' => 'current' ) );
				if ( $entry['total'] > 0 ) {
					$entry['done'] = min( $entry['done'], $entry['total'] );
				}
			}
			$out[] = $entry;
		}
		return $out;
	}

	/**
	 * Total of a step known from the state (0 when unknown).
	 */
	private static function known_total( string $step, array $totals ): int {
		switch ( $step ) {
			case 'settings':
				return 1;
			case 'translations':
			case 'strings':
				return isset( $totals[ $step ] ) ? (int) $totals[ $step ] : 0;
			case 'verify':
				return isset( $totals['urls'] ) ? (int) $totals['urls'] : 0;
		}
		return 0;
	}

	/**
	 * done, total and detail of the step being run.
	 */
	private static function current( string $step, array $state, int $total ): array {
		$cursor = isset( $state['cursor'] ) ? (int) $state['cursor'] : 0;
		$out    = array(
			'done'   => 0,
			'total'  => $total,
			'detail' => '',
		);
		if ( 'translations' === $step ) {
			if ( isset( $state[ TranslationsStep::PHASE ] ) && 'normalize' === $state[ TranslationsStep::PHASE ] ) {
				$out['done']   = $total;
				$out['detail'] = __( 'Choosing one original per translation group.', 'devorba' );
			} elseif ( $cursor > 0 ) {
				$out['done'] = ( new Source() )->translations_count( $cursor );
			}
		} elseif ( 'strings' === $step && $cursor > 0 ) {
			$out['done'] = ( new Source() )->strings_count( $cursor );
		} elseif ( 'verify' === $step ) {
			$phase = isset( $state[ Verify::PHASE ] ) ? (string) $state[ Verify::PHASE ] : 'prepare';
			if ( 'prepare' === $phase ) {
				$out['detail'] = __( 'Comparing the numbers.', 'devorba' );
			} elseif ( 'urls' === $phase ) {
				$out['done']   = $cursor;
				$out['detail'] = __( 'Checking the URLs of the site.', 'devorba' );
			} else {
				$out['done']   = $total;
				$out['detail'] = __( 'Reading the sitemap.', 'devorba' );
			}
		}
		return $out;
	}
}
