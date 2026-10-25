<?php
/**
 * Request context detection.
 *
 * @package WebPOptimizer
 */

namespace WebPOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Decides whether the current request renders public output that may receive WebP URLs.
 * Admin screens, the editor, REST (except the WooCommerce Store API), cron, CLI and feeds
 * always keep the original URLs so that stored content and attachment data never change.
 */
final class Context {

	/**
	 * Cached decision (only after the main query ran).
	 *
	 * @var bool|null
	 */
	private static $frontend = null;

	/**
	 * Suspension depth (e.g. while Elementor generates CSS files that are shared by all browsers).
	 *
	 * @var int
	 */
	private static $suspended = 0;

	/**
	 * Whether WebP delivery may happen in this request.
	 *
	 * @return bool
	 */
	public static function is_frontend() {
		if ( self::$suspended > 0 ) {
			return false;
		}
		if ( null !== self::$frontend ) {
			return self::$frontend;
		}

		$result = self::compute();

		/**
		 * Filters whether the current request is a frontend context for WebP delivery.
		 *
		 * @param bool $result Decision.
		 */
		$result = (bool) apply_filters( 'webp_optimizer_is_frontend_context', $result );

		if ( did_action( 'wp' ) ) {
			self::$frontend = $result;
		}

		return $result;
	}

	/**
	 * Temporarily disables delivery (nested calls allowed).
	 */
	public static function suspend() {
		++self::$suspended;
	}

	/**
	 * Re-enables delivery after suspend().
	 */
	public static function resume() {
		self::$suspended = max( 0, self::$suspended - 1 );
	}

	/**
	 * Whether this is a REST API request.
	 *
	 * @return bool
	 */
	public static function is_rest_request() {
		if ( function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() ) {
			return true;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return true;
		}
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$prefix = '/' . trim( rest_get_url_prefix(), '/' ) . '/';
		return false !== strpos( $uri, $prefix ) || isset( $_GET['rest_route'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Computes the decision.
	 *
	 * @return bool
	 */
	private static function compute() {
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return false;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return false;
		}

		if ( wp_doing_ajax() ) {
			return self::is_frontend_ajax();
		}

		if ( is_admin() ) {
			return false;
		}

		if ( self::is_rest_request() ) {
			return self::is_public_rest_route();
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only detection of builder previews and sitemaps.
		foreach ( array( 'elementor-preview', 'et_fb', 'fl_builder', 'vc_editable', 'bricks', 'ct_builder', 'sitemap', 'sitemap-subtype', 'sitemap-stylesheet', 'yoast-sitemap-xsl' ) as $param ) {
			if ( isset( $_GET[ $param ] ) ) {
				return false;
			}
		}
		// phpcs:enable

		// XML sitemaps list canonical image URLs for crawlers and are often cached.
		$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '';
		if ( preg_match( '/\.(xml|xsl)$/i', $path ) ) {
			return false;
		}
		if ( did_action( 'parse_request' ) && ( get_query_var( 'sitemap' ) || get_query_var( 'sitemap-stylesheet' ) ) ) {
			return false;
		}

		if ( did_action( 'parse_query' ) ) {
			if ( is_feed() || is_robots() || is_trackback() || is_favicon() ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * AJAX requests count as frontend when not triggered from wp-admin (cart fragments,
	 * quick view, infinite scroll...).
	 *
	 * @return bool
	 */
	private static function is_frontend_ajax() {
		$referer = wp_get_raw_referer();
		if ( ! $referer ) {
			return false;
		}
		$strip = static function ( $url ) {
			return preg_replace( '#^https?:#i', '', (string) $url );
		};
		return 0 !== strpos( $strip( $referer ), $strip( admin_url() ) );
	}

	/**
	 * Public REST routes whose image URLs end up in rendered pages (WooCommerce blocks).
	 *
	 * @return bool
	 */
	private static function is_public_rest_route() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? rawurldecode( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) ) : '';
		if ( isset( $_GET['rest_route'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$uri = sanitize_text_field( wp_unslash( $_GET['rest_route'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}

		/**
		 * Filters REST route fragments that may receive WebP URLs.
		 *
		 * @param string[] $routes Route fragments.
		 */
		$routes = (array) apply_filters( 'webp_optimizer_public_rest_routes', array( '/wc/store/' ) );
		foreach ( $routes as $route ) {
			if ( '' !== $route && false !== strpos( $uri, $route ) ) {
				return true;
			}
		}
		return false;
	}
}
