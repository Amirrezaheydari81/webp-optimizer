<?php
/**
 * Display-time translation of stored status and log messages.
 *
 * @package WebPOptimizer
 */

namespace WebPOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Messages are stored in English (language independent) and translated when shown.
 */
final class Messages {

	/**
	 * Translates a stored message; unknown messages are returned unchanged.
	 *
	 * @param string $message Stored message.
	 * @return string
	 */
	public static function translate( $message ) {
		$message = (string) $message;
		if ( '' === $message ) {
			return $message;
		}

		$exact = self::exact();
		if ( isset( $exact[ $message ] ) ) {
			return $exact[ $message ];
		}

		foreach ( self::patterns() as $pattern => $format ) {
			if ( preg_match( $pattern, $message, $m ) ) {
				array_shift( $m );
				return vsprintf( $format, $m );
			}
		}

		return $message;
	}

	/**
	 * Translated log level.
	 *
	 * @param string $level Level.
	 * @return string
	 */
	public static function level( $level ) {
		$levels = array(
			'error'   => __( 'Error', 'webp-optimizer' ),
			'warning' => __( 'Warning', 'webp-optimizer' ),
			'info'    => __( 'Info', 'webp-optimizer' ),
		);
		return isset( $levels[ $level ] ) ? $levels[ $level ] : $level;
	}

	/**
	 * Fixed messages.
	 *
	 * @return array<string,string>
	 */
	private static function exact() {
		return array(
			'Source file is missing.'                                           => __( 'Source file is missing.', 'webp-optimizer' ),
			'File is outside the uploads directory.'                            => __( 'File is outside the uploads directory.', 'webp-optimizer' ),
			'Source file is not readable (check permissions).'                  => __( 'Source file is not readable (check permissions).', 'webp-optimizer' ),
			'Source file is empty.'                                             => __( 'Source file is empty.', 'webp-optimizer' ),
			'Existing WebP reused.'                                             => __( 'Existing WebP reused.', 'webp-optimizer' ),
			'Existing WebP detected.'                                           => __( 'Existing WebP detected.', 'webp-optimizer' ),
			'Not a valid image (corrupted or unsupported file).'                => __( 'Not a valid image (corrupted or unsupported file).', 'webp-optimizer' ),
			'Image exceeds the WebP maximum of 16383 pixels per side.'          => __( 'Image exceeds the WebP maximum of 16383 pixels per side.', 'webp-optimizer' ),
			'Animated PNG is not converted (animation would be lost).'          => __( 'Animated PNG is not converted (animation would be lost).', 'webp-optimizer' ),
			'No image engine with WebP support (GD or Imagick) is available.'   => __( 'No image engine with WebP support (GD or Imagick) is available.', 'webp-optimizer' ),
			'Directory is not writable (check permissions).'                    => __( 'Directory is not writable (check permissions).', 'webp-optimizer' ),
			'Encoder produced an empty file.'                                   => __( 'Encoder produced an empty file.', 'webp-optimizer' ),
			'Encoded WebP failed validation.'                                   => __( 'Encoded WebP failed validation.', 'webp-optimizer' ),
			'WebP was not smaller than the original; original is served.'       => __( 'WebP was not smaller than the original; original is served.', 'webp-optimizer' ),
			'Could not move the WebP file into place (check permissions).'      => __( 'Could not move the WebP file into place (check permissions).', 'webp-optimizer' ),
			'Unsupported image type for GD.'                                    => __( 'Unsupported image type for GD.', 'webp-optimizer' ),
			'GD could not decode the image (corrupted or truncated file).'      => __( 'GD could not decode the image (corrupted or truncated file).', 'webp-optimizer' ),
			'GD failed to encode WebP.'                                         => __( 'GD failed to encode WebP.', 'webp-optimizer' ),
			'Imagick could not decode the image (corrupted or unsupported file).' => __( 'Imagick could not decode the image (corrupted or unsupported file).', 'webp-optimizer' ),
			'Imagick failed to write WebP.'                                     => __( 'Imagick failed to write WebP.', 'webp-optimizer' ),
			'Conversion was interrupted repeatedly (likely a memory or time limit).' => __( 'Conversion was interrupted repeatedly (likely a memory or time limit).', 'webp-optimizer' ),
			'Unsafe path.'                                                      => __( 'Unsafe path.', 'webp-optimizer' ),
			'Excluded by settings'                                              => __( 'Excluded by settings', 'webp-optimizer' ),
			'WebP missing, queued for regeneration'                             => __( 'WebP missing, queued for regeneration', 'webp-optimizer' ),
			'Plugin activated.'                                                 => __( 'Plugin activated.', 'webp-optimizer' ),
			'Plugin cache cleared.'                                             => __( 'Plugin cache cleared.', 'webp-optimizer' ),
			'Database insert failed.'                                           => __( 'Database insert failed.', 'webp-optimizer' ),
			'Media scan started.'                                               => __( 'Media scan started.', 'webp-optimizer' ),
			'Conversion started.'                                               => __( 'Conversion started.', 'webp-optimizer' ),
			'Job paused.'                                                       => __( 'Job paused.', 'webp-optimizer' ),
			'Job resumed.'                                                      => __( 'Job resumed.', 'webp-optimizer' ),
			'Verification of existing WebP files started.'                      => __( 'Verification of existing WebP files started.', 'webp-optimizer' ),
			'Deletion of generated WebP files started.'                         => __( 'Deletion of generated WebP files started.', 'webp-optimizer' ),
			'uploads/.htaccess is not writable; server rewrite rules not installed.' => __( 'uploads/.htaccess is not writable; server rewrite rules not installed.', 'webp-optimizer' ),
			'HTML optimization failed; original markup served.'                 => __( 'HTML optimization failed; original markup served.', 'webp-optimizer' ),
			'Stylesheet optimization failed; original stylesheet served.'       => __( 'Stylesheet optimization failed; original stylesheet served.', 'webp-optimizer' ),
			'Admin action failed.'                                              => __( 'Admin action failed.', 'webp-optimizer' ),
		);
	}

	/**
	 * Messages with variable parts: regex => translated sprintf format.
	 *
	 * @return array<string,string>
	 */
	private static function patterns() {
		return array(
			'/^Unsupported image type \((.*)\)\.$/'                                              => __( 'Unsupported image type (%s).', 'webp-optimizer' ),
			'/^Image too large for available PHP memory \((\d+)x(\d+)\)\.$/'                     => __( 'Image too large for available PHP memory (%1$dx%2$d).', 'webp-optimizer' ),
			'/^Unexpected error: (.*)$/s'                                                        => __( 'Unexpected error: %s', 'webp-optimizer' ),
			'/^Imagick failed to encode WebP: (.*)$/s'                                           => __( 'Imagick failed to encode WebP: %s', 'webp-optimizer' ),
			'/^(\d+) failed file\(s\) queued for retry\.$/'                                      => __( '%d failed file(s) queued for retry.', 'webp-optimizer' ),
			'/^Media scan finished: (\d+) new file\(s\) registered\.$/'                          => __( 'Media scan finished: %d new file(s) registered.', 'webp-optimizer' ),
			'/^Verification finished: (\d+) missing WebP file\(s\) queued\.$/'                   => __( 'Verification finished: %d missing WebP file(s) queued.', 'webp-optimizer' ),
			'/^Conversion finished: (\d+) converted, (\d+) failed, (\d+) skipped\.$/'            => __( 'Conversion finished: %1$d converted, %2$d failed, %3$d skipped.', 'webp-optimizer' ),
			'/^Deletion finished: (\d+) WebP file\(s\) deleted\.$/'                              => __( 'Deletion finished: %d WebP file(s) deleted.', 'webp-optimizer' ),
			'/^Quality changed from (\d+) to (\d+)\./'                                           => __( 'Quality changed from %1$d to %2$d. Existing WebP files keep their quality; new conversions use the new value.', 'webp-optimizer' ),
		);
	}
}
