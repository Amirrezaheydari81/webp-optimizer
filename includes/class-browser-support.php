<?php
/**
 * Browser WebP capability detection and cache variance headers.
 *
 * @package WebPOptimizer
 */

namespace WebPOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Primary signal: "image/webp" in the Accept header (Chrome, Edge, Firefox, Opera, Samsung).
 * Safari supports WebP but does not advertise it on document requests, so an optional
 * conservative User-Agent fallback recognizes Safari 16+ and iOS 14+. Unknown clients
 * never receive WebP.
 */
final class Browser_Support {

	/**
	 * Cached decision.
	 *
	 * @var bool|null
	 */
	private static $supports = null;

	/**
	 * Whether the User-Agent was consulted (response then also varies by User-Agent).
	 *
	 * @var bool
	 */
	private static $used_user_agent = false;

	/**
	 * Whether the current client can display WebP.
	 *
	 * @return bool
	 */
	public static function supports_webp() {
		if ( null !== self::$supports ) {
			return self::$supports;
		}

		$accept     = isset( $_SERVER['HTTP_ACCEPT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT'] ) ) : '';
		$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';

		if ( self::accept_has_webp( $accept ) ) {
			$supports = true;
		} elseif ( 'accept_ua' === Settings::value( 'detection' ) ) {
			self::$used_user_agent = true;
			$supports              = self::user_agent_supports_webp( $user_agent );
		} else {
			$supports = false;
		}

		/**
		 * Filters WebP support detection for the current request.
		 *
		 * @param bool   $supports   Detected support.
		 * @param string $accept     Accept header.
		 * @param string $user_agent User-Agent header.
		 */
		self::$supports = (bool) apply_filters( 'webp_optimizer_browser_supports_webp', $supports, $accept, $user_agent );

		return self::$supports;
	}

	/**
	 * Whether the Accept header lists image/webp (and not with q=0).
	 *
	 * @param string $accept Accept header.
	 * @return bool
	 */
	public static function accept_has_webp( $accept ) {
		foreach ( explode( ',', strtolower( $accept ) ) as $part ) {
			$part = trim( $part );
			if ( 0 === strpos( $part, 'image/webp' ) ) {
				return ! preg_match( '/;\s*q=0(\.0+)?\s*$/', $part );
			}
		}
		return false;
	}

	/**
	 * Conservative User-Agent based detection.
	 *
	 * @param string $ua User-Agent.
	 * @return bool
	 */
	public static function user_agent_supports_webp( $ua ) {
		if ( '' === $ua || preg_match( '/MSIE |Trident\/|Opera Mini/i', $ua ) ) {
			return false;
		}

		// Every iOS browser uses WebKit: WebP since iOS 14.
		if ( preg_match( '/(?:iPhone|iPad|iPod)[^)]*? OS (\d+)_/i', $ua, $m ) ) {
			return (int) $m[1] >= 14;
		}
		if ( preg_match( '/Edge\/(\d+)/', $ua, $m ) ) {
			return (int) $m[1] >= 18;
		}
		if ( preg_match( '/Firefox\/(\d+)/', $ua, $m ) ) {
			return (int) $m[1] >= 65;
		}
		if ( preg_match( '/(?:Chrome|Chromium|CriOS)\/(\d+)/', $ua, $m ) ) {
			return (int) $m[1] >= 32;
		}
		// Desktop Safari: full WebP support from 16 (14/15 only on macOS 11+, which the UA cannot reveal).
		if ( false !== strpos( $ua, 'Macintosh' ) && preg_match( '/Version\/(\d+)[\d.]* .*Safari\//', $ua, $m ) ) {
			return (int) $m[1] >= 16;
		}

		return false;
	}

	/**
	 * Header names the response varies on.
	 *
	 * @return string[]
	 */
	public static function vary_headers() {
		self::supports_webp();
		return self::$used_user_agent ? array( 'Accept', 'User-Agent' ) : array( 'Accept' );
	}

	/**
	 * Sends Vary headers so shared caches/proxies keep WebP and non-WebP variants apart.
	 */
	public static function send_vary_headers() {
		if ( headers_sent() ) {
			return;
		}
		header( 'Vary: ' . implode( ', ', self::vary_headers() ), false );
	}

	/**
	 * Resets cached detection (tests and diagnostics).
	 */
	public static function reset() {
		self::$supports        = null;
		self::$used_user_agent = false;
	}
}
