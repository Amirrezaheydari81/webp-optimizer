<?php
/**
 * Image engine contract.
 *
 * @package WebPOptimizer
 */

namespace WebPOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * An engine decodes one JPEG/PNG file and encodes it as WebP.
 */
interface Engine_Interface {

	/**
	 * Whether the engine can encode WebP on this server.
	 *
	 * @return bool
	 */
	public static function is_available();

	/**
	 * Engine name for diagnostics.
	 *
	 * @return string
	 */
	public function name();

	/**
	 * Whether the engine needs PHP memory for the decoded bitmap (GD) or manages its own (Imagick).
	 *
	 * @return bool
	 */
	public function uses_php_memory();

	/**
	 * Encodes $source as WebP into $destination.
	 *
	 * @param string $source      Absolute source path.
	 * @param string $destination Absolute destination path (temporary file).
	 * @param array  $info        Result of getimagesize(): 0 => width, 1 => height, 2 => IMAGETYPE_*.
	 * @param array  $options     quality (int), lossless (bool).
	 * @throws Conversion_Exception When decoding or encoding fails.
	 */
	public function convert( $source, $destination, array $info, array $options );
}
