<?php
/**
 * Validates a source file and produces its WebP sibling.
 *
 * @package WebPOptimizer
 */

namespace WebPOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Conversion orchestration: validation, memory guard, engine call, atomic write.
 * Original files are only ever read.
 */
final class Converter {

	/**
	 * WebP's maximum dimension.
	 */
	const WEBP_MAX_DIMENSION = 16383;

	/**
	 * Selected engine.
	 *
	 * @var Engine_Interface|null|false False = not resolved yet.
	 */
	private $engine = false;

	/**
	 * Best available engine: Imagick first, GD as fallback.
	 *
	 * @return Engine_Interface|null
	 */
	public function engine() {
		if ( false === $this->engine ) {
			$this->engine = null;
			if ( Engine_Imagick::is_available() ) {
				$this->engine = new Engine_Imagick();
			} elseif ( Engine_Gd::is_available() ) {
				$this->engine = new Engine_Gd();
			}

			/**
			 * Filters the engine used for conversion.
			 *
			 * @param Engine_Interface|null $engine Engine.
			 */
			$this->engine = apply_filters( 'webp_optimizer_engine', $this->engine );
		}

		return $this->engine instanceof Engine_Interface ? $this->engine : null;
	}

	/**
	 * Converts one file.
	 *
	 * @param string $source Absolute path of a JPEG/PNG inside uploads.
	 * @param bool   $force  Re-encode even if a fresh WebP exists.
	 * @return array{status:string,original_size:int,webp_size:int,message:string}
	 */
	public function convert_file( $source, $force = false ) {
		$result = array(
			'status'        => Repository::FAILED,
			'original_size' => 0,
			'webp_size'     => 0,
			'message'       => '',
		);

		clearstatcache( true, $source );

		if ( ! is_file( $source ) ) {
			return $this->skip( $result, 'Source file is missing.' );
		}
		if ( ! Paths::is_inside_uploads( $source ) ) {
			return $this->skip( $result, 'File is outside the uploads directory.' );
		}
		if ( ! is_readable( $source ) ) {
			$result['message'] = 'Source file is not readable (check permissions).';
			return $result;
		}

		$result['original_size'] = (int) filesize( $source );
		if ( $result['original_size'] <= 0 ) {
			return $this->skip( $result, 'Source file is empty.' );
		}

		$destination = Paths::webp_path( $source );

		if ( ! $force && Cache::check_filesystem( $source ) ) {
			$result['status']    = Repository::CONVERTED;
			$result['webp_size'] = (int) filesize( $destination );
			$result['message']   = 'Existing WebP reused.';
			return $result;
		}

		$info = @getimagesize( $source ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Corrupt files emit notices.
		if ( ! $info || empty( $info[0] ) || empty( $info[1] ) ) {
			return $this->skip( $result, 'Not a valid image (corrupted or unsupported file).' );
		}
		if ( ! in_array( (int) $info[2], array( IMAGETYPE_JPEG, IMAGETYPE_PNG ), true ) ) {
			return $this->skip( $result, sprintf( 'Unsupported image type (%s).', isset( $info['mime'] ) ? $info['mime'] : 'unknown' ) );
		}
		if ( $info[0] > self::WEBP_MAX_DIMENSION || $info[1] > self::WEBP_MAX_DIMENSION ) {
			return $this->skip( $result, 'Image exceeds the WebP maximum of 16383 pixels per side.' );
		}
		if ( IMAGETYPE_PNG === (int) $info[2] && $this->is_animated_png( $source ) ) {
			return $this->skip( $result, 'Animated PNG is not converted (animation would be lost).' );
		}

		$engine = $this->engine();
		if ( ! $engine ) {
			$result['message'] = 'No image engine with WebP support (GD or Imagick) is available.';
			return $result;
		}

		if ( $engine->uses_php_memory() && ! $this->has_memory_for( (int) $info[0], (int) $info[1] ) ) {
			return $this->skip( $result, sprintf( 'Image too large for available PHP memory (%dx%d).', $info[0], $info[1] ) );
		}

		$dir = dirname( $source );
		if ( ! wp_is_writable( $dir ) ) {
			$result['message'] = 'Directory is not writable (check permissions).';
			return $result;
		}

		// Fixed name: conversions are serialized by the batch lock, and a temp file left by a
		// killed process is overwritten when the file is retried.
		$temp = $destination . '.tmp';

		try {
			$engine->convert(
				$source,
				$temp,
				$info,
				array(
					'quality'  => (int) Settings::value( 'quality' ),
					'lossless' => (bool) Settings::value( 'png_lossless' ),
				)
			);

			clearstatcache( true, $temp );
			$webp_size = is_file( $temp ) ? (int) filesize( $temp ) : 0;
			if ( $webp_size <= 0 ) {
				throw new Conversion_Exception( 'Encoder produced an empty file.' );
			}

			$check = @getimagesize( $temp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( ! $check || 'image/webp' !== $check['mime'] || ! $this->same_dimensions( $info, $check ) ) {
				throw new Conversion_Exception( 'Encoded WebP failed validation.' );
			}

			if ( Settings::value( 'discard_larger' ) && $webp_size >= $result['original_size'] ) {
				if ( is_file( $destination ) ) {
					wp_delete_file( $destination );
				}
				Cache::forget( $source );
				return $this->skip( $result, 'WebP was not smaller than the original; original is served.' );
			}

			if ( ! $this->move( $temp, $destination ) ) {
				throw new Conversion_Exception( 'Could not move the WebP file into place (check permissions).' );
			}

			Cache::forget( $source );

			$result['status']    = Repository::CONVERTED;
			$result['webp_size'] = $webp_size;
			$result['message']   = '';
		} catch ( Conversion_Exception $e ) {
			$result['status']  = $e->is_skippable() ? Repository::SKIPPED : Repository::FAILED;
			$result['message'] = $e->getMessage();
		} catch ( \Throwable $e ) {
			$result['status']  = Repository::FAILED;
			$result['message'] = 'Unexpected error: ' . $e->getMessage();
		} finally {
			if ( is_file( $temp ) ) {
				@unlink( $temp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Temp file cleanup.
			}
		}

		return $result;
	}

	/**
	 * Marks a result as skipped.
	 *
	 * @param array  $result  Result.
	 * @param string $message Reason.
	 * @return array
	 */
	private function skip( array $result, $message ) {
		$result['status']  = Repository::SKIPPED;
		$result['message'] = $message;
		return $result;
	}

	/**
	 * Output dimensions equal input (or swapped after EXIF rotation).
	 *
	 * @param array $in  Source info.
	 * @param array $out WebP info.
	 * @return bool
	 */
	private function same_dimensions( array $in, array $out ) {
		return ( (int) $in[0] === (int) $out[0] && (int) $in[1] === (int) $out[1] )
			|| ( (int) $in[0] === (int) $out[1] && (int) $in[1] === (int) $out[0] );
	}

	/**
	 * Atomically moves the temp file into place with the directory's permissions.
	 *
	 * @param string $temp        Temp path.
	 * @param string $destination Final path.
	 * @return bool
	 */
	private function move( $temp, $destination ) {
		// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename, WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		if ( ! @rename( $temp, $destination ) ) {
			if ( ! @copy( $temp, $destination ) ) {
				return false;
			}
		}

		$stat = @stat( dirname( $destination ) );
		if ( $stat ) {
			@chmod( $destination, $stat['mode'] & 0000666 );
		}
		// phpcs:enable

		clearstatcache( true, $destination );
		return true;
	}

	/**
	 * Whether enough PHP memory is available to decode a bitmap of this size with GD.
	 *
	 * @param int $width  Width.
	 * @param int $height Height.
	 * @return bool
	 */
	private function has_memory_for( $width, $height ) {
		// Truecolor GD bitmap ~ 4-5 bytes per pixel, plus a rotation copy and encoder buffers.
		$needed = (int) ( $width * $height * 5 * 1.8 ) + 8 * MB_IN_BYTES;
		$limit  = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );

		if ( $limit <= 0 ) {
			return true; // Unlimited.
		}

		if ( $limit - memory_get_usage( true ) >= $needed ) {
			return true;
		}

		wp_raise_memory_limit( 'image' );
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );

		return $limit <= 0 || ( $limit - memory_get_usage( true ) ) >= $needed;
	}

	/**
	 * Detects APNG (acTL chunk before the first IDAT).
	 *
	 * @param string $source PNG path.
	 * @return bool
	 */
	private function is_animated_png( $source ) {
		$handle = @fopen( $source, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $handle ) {
			return false;
		}
		$head = (string) fread( $handle, 4096 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		$actl = strpos( $head, 'acTL' );
		if ( false === $actl ) {
			return false;
		}
		$idat = strpos( $head, 'IDAT' );
		return false === $idat || $actl < $idat;
	}
}
