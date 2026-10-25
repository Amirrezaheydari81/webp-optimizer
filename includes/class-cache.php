<?php
/**
 * WebP existence cache and page-cache integrations.
 *
 * @package WebPOptimizer
 */

namespace WebPOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Caches "does a fresh WebP exist for this source" lookups per request and,
 * when a persistent object cache is available, across requests.
 */
final class Cache {

	const GROUP          = 'webp_optimizer';
	const VERSION_OPTION = 'webpo_cache_version';

	/**
	 * Per-request memo: absolute source path => bool.
	 *
	 * @var array<string,bool>
	 */
	private static $memo = array();

	/**
	 * Cache generation number used as key salt; bumping it invalidates everything.
	 *
	 * @return int
	 */
	public static function version() {
		return (int) get_option( self::VERSION_OPTION, 1 );
	}

	/**
	 * Invalidates all cached lookups.
	 */
	public static function bump() {
		update_option( self::VERSION_OPTION, self::version() + 1, true );
		self::$memo = array();
	}

	/**
	 * Whether a non-empty WebP that is at least as new as the source exists.
	 *
	 * @param string $source Absolute source path.
	 * @return bool
	 */
	public static function webp_exists( $source ) {
		if ( isset( self::$memo[ $source ] ) ) {
			return self::$memo[ $source ];
		}

		$persistent = wp_using_ext_object_cache();
		$key        = self::key( $source );

		if ( $persistent ) {
			$found  = false;
			$cached = wp_cache_get( $key, self::GROUP, false, $found );
			if ( $found ) {
				self::$memo[ $source ] = (bool) $cached;
				return self::$memo[ $source ];
			}
		}

		$exists = self::check_filesystem( $source );

		if ( $persistent ) {
			wp_cache_set( $key, $exists ? 1 : 0, self::GROUP, $exists ? DAY_IN_SECONDS : 10 * MINUTE_IN_SECONDS );
		}

		self::$memo[ $source ] = $exists;
		return $exists;
	}

	/**
	 * Drops the cached lookup for one source file.
	 *
	 * @param string $source Absolute source path.
	 */
	public static function forget( $source ) {
		unset( self::$memo[ $source ] );
		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete( self::key( $source ), self::GROUP );
		}
	}

	/**
	 * Whether a fresh WebP sibling exists on disk.
	 *
	 * @param string $source Absolute source path.
	 * @return bool
	 */
	public static function check_filesystem( $source ) {
		$webp       = Paths::webp_path( $source );
		$webp_mtime = @filemtime( $webp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing file is an expected state.
		if ( false === $webp_mtime ) {
			return false;
		}

		$source_mtime = @filemtime( $source ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false !== $source_mtime && $source_mtime > $webp_mtime ) {
			return false; // Source replaced after conversion (e.g. thumbnail regeneration).
		}

		return @filesize( $webp ) > 0; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/**
	 * Clears plugin caches and purges known page caches.
	 */
	public static function clear_all() {
		self::bump();
		Css_Optimizer::clear_cache();
		delete_transient( Diagnostics::TRANSIENT );
		self::purge_page_caches();
		Logger::info( 'Plugin cache cleared.' );
	}

	/**
	 * Purges full-page caches of common caching plugins so that new WebP markup is served.
	 */
	public static function purge_page_caches() {
		do_action( 'litespeed_purge_all' );

		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
		}
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
		}
		if ( function_exists( 'wpfc_clear_all_cache' ) ) {
			wpfc_clear_all_cache( true );
		}
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache();
		}

		/**
		 * Fires when WebP Optimizer asks page caches to purge (settings change, cache clear).
		 */
		do_action( 'webp_optimizer_purge_page_caches' );
	}

	/**
	 * Object cache key for a source path.
	 *
	 * @param string $source Absolute source path.
	 * @return string
	 */
	private static function key( $source ) {
		return 'e' . self::version() . '_' . md5( $source );
	}
}
