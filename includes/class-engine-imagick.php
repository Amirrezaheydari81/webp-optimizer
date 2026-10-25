<?php
/**
 * Imagick WebP engine.
 *
 * @package WebPOptimizer
 */

namespace WebPOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Converts with Imagick (preferred: better quality, keeps ICC profiles, own memory management).
 */
final class Engine_Imagick implements Engine_Interface {

	/**
	 * {@inheritDoc}
	 */
	public static function is_available() {
		if ( ! extension_loaded( 'imagick' ) || ! class_exists( '\Imagick' ) ) {
			return false;
		}
		try {
			return in_array( 'WEBP', \Imagick::queryFormats( 'WEBP' ), true );
		} catch ( \Exception $e ) {
			return false;
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function name() {
		return 'Imagick';
	}

	/**
	 * {@inheritDoc}
	 */
	public function uses_php_memory() {
		return false;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @throws Conversion_Exception On failure.
	 */
	public function convert( $source, $destination, array $info, array $options ) {
		$is_png = IMAGETYPE_PNG === (int) $info[2];

		try {
			$image = new \Imagick();
			$image->readImage( $source );
		} catch ( \Exception $e ) {
			throw new Conversion_Exception( 'Imagick could not decode the image (corrupted or unsupported file).', true );
		}

		try {
			if ( $image->getNumberImages() > 1 ) {
				$image->setIteratorIndex( 0 );
			}

			if ( ! $is_png ) {
				$this->apply_orientation( $image );
			}

			$profiles = $image->getImageProfiles( 'icc', true );
			$image->stripImage();
			if ( ! empty( $profiles['icc'] ) ) {
				$image->profileImage( 'icc', $profiles['icc'] );
			}

			$image->setImageFormat( 'webp' );
			$image->setOption( 'webp:method', '4' );

			if ( $is_png ) {
				$image->setOption( 'webp:alpha-quality', '100' );
				if ( ! empty( $options['lossless'] ) ) {
					$image->setOption( 'webp:lossless', 'true' );
				}
			}

			$image->setImageCompressionQuality( (int) $options['quality'] );

			if ( ! $image->writeImage( 'webp:' . $destination ) ) {
				throw new Conversion_Exception( 'Imagick failed to write WebP.' );
			}
		} catch ( Conversion_Exception $e ) {
			throw $e;
		} catch ( \Exception $e ) {
			throw new Conversion_Exception( 'Imagick failed to encode WebP: ' . $e->getMessage() );
		} finally {
			$image->clear();
			$image->destroy();
		}
	}

	/**
	 * Applies the EXIF orientation and resets the tag.
	 *
	 * @param \Imagick $image Image.
	 */
	private function apply_orientation( \Imagick $image ) {
		$orientation = $image->getImageOrientation();

		switch ( $orientation ) {
			case \Imagick::ORIENTATION_TOPRIGHT:
				$image->flopImage();
				break;
			case \Imagick::ORIENTATION_BOTTOMRIGHT:
				$image->rotateImage( '#000', 180 );
				break;
			case \Imagick::ORIENTATION_BOTTOMLEFT:
				$image->flopImage();
				$image->rotateImage( '#000', 180 );
				break;
			case \Imagick::ORIENTATION_LEFTTOP:
				$image->flopImage();
				$image->rotateImage( '#000', -90 );
				break;
			case \Imagick::ORIENTATION_RIGHTTOP:
				$image->rotateImage( '#000', 90 );
				break;
			case \Imagick::ORIENTATION_RIGHTBOTTOM:
				$image->flopImage();
				$image->rotateImage( '#000', 90 );
				break;
			case \Imagick::ORIENTATION_LEFTBOTTOM:
				$image->rotateImage( '#000', -90 );
				break;
			default:
				return;
		}

		$image->setImageOrientation( \Imagick::ORIENTATION_TOPLEFT );
	}
}
