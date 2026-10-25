<?php
/**
 * Conversion failure.
 *
 * @package WebPOptimizer
 */

namespace WebPOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by engines. "Skippable" failures (corrupt or unsupported input) are not retried.
 */
class Conversion_Exception extends \RuntimeException {

	/**
	 * Whether the file should be skipped instead of marked as failed.
	 *
	 * @var bool
	 */
	private $skippable;

	/**
	 * Constructor.
	 *
	 * @param string $message   Message.
	 * @param bool   $skippable Skip instead of fail.
	 */
	public function __construct( $message, $skippable = false ) {
		parent::__construct( $message );
		$this->skippable = (bool) $skippable;
	}

	/**
	 * Whether to skip the file.
	 *
	 * @return bool
	 */
	public function is_skippable() {
		return $this->skippable;
	}
}
