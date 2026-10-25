<?php
/**
 * GD WebP engine.
 *
 * @package WebPOptimizer
 */

namespace WebPOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Converts with the GD extension (fallback when Imagick is unavailable).
 */
final class Engine_Gd implements Engine_Interface {

	/**
	 * {@inheritDoc}
	 */
	public static function is_available() {
		if ( ! function_exists( 'imagewebp' ) || ! function_exists( 'gd_info' ) ) {
			return false;
		}
		$info = gd_info();
		return ! empty( $info['WebP Support'] );
	}

	/**
	 * {@inheritDoc}
	 */
	public function name() {
		return 'GD';
	}

	/**
	 * {@inheritDoc}
	 */
	public function uses_php_memory() {
		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @throws Conversion_Exception On failure.
	 */
	public function convert( $source, $destination, array $info, array $options ) {
		$type = (int) $info[2];

		// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- GD emits warnings for corrupt files; we report them ourselves.
		if ( IMAGETYPE_JPEG === $type ) {
			$image = @imagecreatefromjpeg( $source );
		} elseif ( IMAGETYPE_PNG === $type ) {
			$image = @imagecreatefrompng( $source );
		} else {
			throw new Conversion_Exception( 'Unsupported image type for GD.', true );
		}

		if ( ! $image ) {
			throw new Conversion_Exception( 'GD could not decode the image (corrupted or truncated file).', true );
		}

		try {
			if ( ! imageistruecolor( $image ) ) {
				// Palette PNGs: WebP needs truecolor; transparency index becomes an alpha channel.
				imagepalettetotruecolor( $image );
			}

			if ( IMAGETYPE_PNG === $type ) {
				imagealphablending( $image, false );
				imagesavealpha( $image, true );
			}

			if ( IMAGETYPE_JPEG === $type ) {
				$image = $this->apply_exif_orientation( $image, $source );
			}

			$quality = ( ! empty( $options['lossless'] ) && IMAGETYPE_PNG === $type && defined( 'IMG_WEBP_LOSSLESS' ) )
				? IMG_WEBP_LOSSLESS
				: (int) $options['quality'];

			if ( ! @imagewebp( $image, $destination, $quality ) ) {
				throw new Conversion_Exception( 'GD failed to encode WebP.' );
			}
		} finally {
			imagedestroy( $image );
		}
		// phpcs:enable
	}

	/**
	 * Rotates/flips according to the EXIF Orientation tag, because WebP output carries no EXIF
	 * and browsers would otherwise show the image differently from the original JPEG.
	 *
	 * @param \GdImage|resource $image  Image.
	 * @param string            $source Source path.
	 * @return \GdImage|resource
	 */
	private function apply_exif_orientation( $image, $source ) {
		if ( ! function_exists( 'exif_read_data' ) ) {
			return $image;
		}

		$exif        = @exif_read_data( $source ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Many files have malformed EXIF.
		$orientation = ( is_array( $exif ) && ! empty( $exif['Orientation'] ) ) ? (int) $exif['Orientation'] : 1;

		if ( $orientation < 2 || $orientation > 8 ) {
			return $image;
		}

		if ( in_array( $orientation, array( 2, 4, 5, 7 ), true ) ) {
			imageflip( $image, IMG_FLIP_HORIZONTAL );
		}

		// Counter-clockwise angles applied after the optional horizontal flip.
		$angles = array(
			3 => 180,
			4 => 180,
			5 => 90,
			6 => 270,
			7 => 270,
			8 => 90,
		);

		if ( isset( $angles[ $orientation ] ) ) {
			$rotated = imagerotate( $image, $angles[ $orientation ], 0 );
			if ( $rotated ) {
				imagedestroy( $image );
				$image = $rotated;
			}
		}

		return $image;
	}
}
