<?php
/**
 * Plugin settings: defaults, access and sanitization.
 *
 * @package WebPOptimizer
 */

namespace WebPOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Stores all user-configurable options in a single autoloaded option.
 */
final class Settings {

	const OPTION = 'webpo_settings';

	/**
	 * Source extensions the conversion engine understands.
	 */
	const SUPPORTED_EXTENSIONS = array( 'jpg', 'jpeg', 'png' );

	/**
	 * Per-request cache of the merged settings.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * Default values.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'auto_convert'          => true,
			'quality'               => 82,
			'png_lossless'          => false,
			'preserve_originals'    => true,
			'url_replacement'       => true,
			'responsive'            => true,
			'html_optimization'     => true,
			'css_optimization'      => true,
			'css_files'             => false,
			'detection'             => 'accept_ua',
			'background_processing' => true,
			'server_rewrite'        => false,
			'discard_larger'        => false,
			'delete_on_uninstall'   => false,
			'batch_size'            => 10,
			'exclude_dirs'          => "woocommerce_uploads\nwc-logs\nwpforms\nwpmc-trash\nreceipt_upload\nshetab-orders\nsmush\nwpo",
			'exclude_ids'           => '',
			'exclude_urls'          => '',
			'exclude_extensions'    => array(),
		);
	}

	/**
	 * All settings merged with defaults.
	 *
	 * @return array
	 */
	public static function get() {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION, array() );
			self::$cache = array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
			// Originals are the fallback for non-WebP browsers and the source for regeneration.
			self::$cache['preserve_originals'] = true;
		}

		return self::$cache;
	}

	/**
	 * Single setting value.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function value( $key ) {
		$settings = self::get();
		return isset( $settings[ $key ] ) ? $settings[ $key ] : null;
	}

	/**
	 * Drops the per-request cache (after an update).
	 */
	public static function flush() {
		self::$cache = null;
	}

	/**
	 * Sanitize callback for register_setting().
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input    = is_array( $input ) ? wp_unslash( $input ) : array();
		$defaults = self::defaults();
		$clean    = array();

		$booleans = array(
			'auto_convert',
			'png_lossless',
			'url_replacement',
			'responsive',
			'html_optimization',
			'css_optimization',
			'css_files',
			'background_processing',
			'server_rewrite',
			'discard_larger',
			'delete_on_uninstall',
		);
		foreach ( $booleans as $key ) {
			$clean[ $key ] = ! empty( $input[ $key ] );
		}

		$clean['preserve_originals'] = true;
		$clean['quality']            = isset( $input['quality'] ) ? min( 100, max( 1, absint( $input['quality'] ) ) ) : $defaults['quality'];
		$clean['batch_size']         = isset( $input['batch_size'] ) ? min( 50, max( 1, absint( $input['batch_size'] ) ) ) : $defaults['batch_size'];
		$clean['detection']          = ( isset( $input['detection'] ) && in_array( $input['detection'], array( 'accept', 'accept_ua' ), true ) ) ? $input['detection'] : $defaults['detection'];

		$clean['exclude_dirs'] = implode( "\n", self::sanitize_dir_list( isset( $input['exclude_dirs'] ) ? (string) $input['exclude_dirs'] : '' ) );
		$clean['exclude_ids']  = implode( ', ', self::parse_id_list( isset( $input['exclude_ids'] ) ? (string) $input['exclude_ids'] : '' ) );
		$clean['exclude_urls'] = implode( "\n", self::sanitize_url_patterns( isset( $input['exclude_urls'] ) ? (string) $input['exclude_urls'] : '' ) );

		$extensions = isset( $input['exclude_extensions'] ) ? (array) $input['exclude_extensions'] : array();
		$clean['exclude_extensions'] = array_values( array_intersect( self::SUPPORTED_EXTENSIONS, array_map( 'strtolower', array_map( 'strval', $extensions ) ) ) );

		return $clean;
	}

	/**
	 * Excluded directories relative to the uploads directory, without slashes at either end.
	 *
	 * @return string[]
	 */
	public static function excluded_dirs() {
		$dirs   = self::sanitize_dir_list( (string) self::value( 'exclude_dirs' ) );
		$dirs[] = Paths::CACHE_DIR;
		return array_values( array_unique( $dirs ) );
	}

	/**
	 * Excluded attachment IDs.
	 *
	 * @return int[]
	 */
	public static function excluded_ids() {
		return self::parse_id_list( (string) self::value( 'exclude_ids' ) );
	}

	/**
	 * Excluded URL/path patterns (wildcard "*" allowed).
	 *
	 * @return string[]
	 */
	public static function excluded_url_patterns() {
		return self::sanitize_url_patterns( (string) self::value( 'exclude_urls' ) );
	}

	/**
	 * Source extensions that may be converted and served.
	 *
	 * @return string[]
	 */
	public static function allowed_extensions() {
		$excluded = (array) self::value( 'exclude_extensions' );
		return array_values( array_diff( self::SUPPORTED_EXTENSIONS, $excluded ) );
	}

	/**
	 * Whether any frontend delivery feature is enabled.
	 *
	 * @return bool
	 */
	public static function delivery_enabled() {
		$s = self::get();
		return $s['url_replacement'] || $s['html_optimization'] || $s['css_optimization'];
	}

	/**
	 * Normalizes a newline/comma separated list of directories.
	 *
	 * @param string $raw Raw list.
	 * @return string[]
	 */
	private static function sanitize_dir_list( $raw ) {
		$out = array();
		foreach ( preg_split( '/[\r\n,]+/', $raw ) as $dir ) {
			$dir = trim( str_replace( '\\', '/', sanitize_text_field( $dir ) ), " /\t" );
			if ( '' === $dir || ! Paths::is_safe_relative( $dir ) ) {
				continue;
			}
			$out[] = $dir;
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Parses a comma/space separated list of IDs.
	 *
	 * @param string $raw Raw list.
	 * @return int[]
	 */
	private static function parse_id_list( $raw ) {
		$ids = array_filter( array_map( 'absint', preg_split( '/[\s,]+/', $raw ) ) );
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Normalizes URL exclusion patterns.
	 *
	 * @param string $raw Raw list.
	 * @return string[]
	 */
	private static function sanitize_url_patterns( $raw ) {
		$out = array();
		foreach ( preg_split( '/[\r\n]+/', $raw ) as $pattern ) {
			$pattern = trim( sanitize_text_field( $pattern ) );
			if ( '' !== $pattern ) {
				$out[] = $pattern;
			}
		}
		return array_values( array_unique( $out ) );
	}
}
