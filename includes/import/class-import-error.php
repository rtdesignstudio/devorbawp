<?php
/**
 * Refusal or failure of an import operation, with a machine-readable reason.
 *
 * Reasons: locked, running, migrated, not_started, finished, confirm, step_failed.
 *
 * @package DeVorba
 */

namespace DeVorba\Import;

defined( 'ABSPATH' ) || exit;

class ImportError extends \RuntimeException {

	/**
	 * @var string
	 */
	private $reason;

	public function __construct( string $reason, string $message, ?\Throwable $previous = null ) {
		parent::__construct( $message, 0, $previous );
		$this->reason = $reason;
	}

	public function reason(): string {
		return $this->reason;
	}
}
