<?php
/**
 * CSS background image rewriting.
 *
 * @package WebPOptimizer
 */

namespace WebPOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Rewrites url() references in inline CSS and, optionally, in local stylesheets.
 *
 * Stylesheets are never modified: a rewritten copy is written to
 * uploads/webp-optimizer/css/ and only WebP capable browsers are pointed to it.
 * Only files inside wp-content are read; external stylesheets are left alone.
 */
final class Css_Optimizer {

	const MAX_FILE_SIZE = 2097152;

	/**
	 * Per-request memo: href => result.
	 *
	 * @var array<string,string>
	 */
	private $memo = array();

	/**
	 * Rewrites url() values pointing to local images that have a WebP version.
	 *
	 * @param string $css      CSS.
	 * @param string $base_url Stylesheet URL used to absolutize relative references (copies only).
	 * @param int    $replaced Number of replaced image URLs (output).
	 * @return string
	 */
	public static function rewrite_css( $css, $base_url = '', &$replaced = 0 ) {
		$replaced = 0;
		if ( false === stripos( $css, 'url(' ) && ( '' === $base_url || false === stripos( $css, '@import' ) ) ) {
			return $css;
		}

		$count = 0;
		$css   = preg_replace_callback(
			'/url\(\s*([\'"]?)(.*?)\1\s*\)/is',
			static function ( $m ) use ( $base_url, &$count ) {
				$url = trim( $m[2] );
				if ( '' === $url || 0 === strncasecmp( $url, 'data:', 5 ) ) {
					return $m[0];
				}

				$resolved  = '' !== $base_url ? self::absolutize( $url, $base_url ) : $url;
				$converted = Url_Rewriter::convert( $resolved );
				if ( $converted !== $resolved ) {
					++$count;
				}

				return $converted === $url ? $m[0] : 'url(' . $m[1] . $converted . $m[1] . ')';
			},
			$css
		);

		if ( '' !== $base_url && null !== $css ) {
			$css = preg_replace_callback(
				'/@import\s+([\'"])([^\'"]+)\1/i',
				static function ( $m ) use ( $base_url ) {
					return '@import ' . $m[1] . self::absolutize( $m[2], $base_url ) . $m[1];
				},
				$css
			);
		}

		$replaced = $count;
		return (string) $css;
	}

	/**
	 * Returns the URL of a WebP-optimized copy of a local stylesheet, or the original URL.
	 *
	 * @param string $href Stylesheet URL.
	 * @return string
	 */
	public function stylesheet_url( $href ) {
		if ( isset( $this->memo[ $href ] ) ) {
			return $this->memo[ $href ];
		}
		$this->memo[ $href ] = $href;

		try {
			$this->memo[ $href ] = $this->build_copy( $href );
		} catch ( \Throwable $e ) {
			Logger::warning( 'Stylesheet optimization failed; original stylesheet served.', array( 'error' => $e->getMessage() ) );
		}

		return $this->memo[ $href ];
	}

	/**
	 * Deletes all cached stylesheet copies.
	 */
	public static function clear_cache() {
		$dir = Paths::cache_dir() . '/css';
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$files = array_merge( (array) glob( $dir . '/*.css' ), (array) glob( $dir . '/*.none' ), (array) glob( $dir . '/*.tmp' ) );
		foreach ( $files as $file ) {
			if ( is_string( $file ) && is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * Creates (or reuses) the optimized copy.
	 *
	 * @param string $href Stylesheet URL.
	 * @return string
	 */
	private function build_copy( $href ) {
		$cut      = strcspn( $href, '?#' );
		$url_path = substr( $href, 0, $cut );
		$query    = substr( $href, $cut );

		if ( 'css' !== Paths::extension( $url_path ) ) {
			return $href;
		}

		$relative = $this->content_relative( $url_path );
		if ( null === $relative || 0 === strpos( $relative, $this->cache_relative_prefix() ) ) {
			return $href;
		}

		$source = wp_normalize_path( WP_CONTENT_DIR ) . '/' . $relative;
		$size   = is_file( $source ) ? (int) filesize( $source ) : 0;
		if ( $size <= 0 || $size > self::MAX_FILE_SIZE ) {
			return $href;
		}

		$key     = md5( $relative );
		$variant = substr( md5( filemtime( $source ) . '|' . $size . '|' . Cache::version() ), 0, 12 );
		$dir     = Paths::cache_dir() . '/css';
		$name    = $key . '-' . $variant;

		if ( is_file( $dir . '/' . $name . '.css' ) ) {
			return $this->copy_url( $name, $query );
		}
		if ( is_file( $dir . '/' . $name . '.none' ) ) {
			return $href;
		}

		if ( ! wp_mkdir_p( $dir ) ) {
			return $href;
		}
		$this->protect_directory();

		$css = file_get_contents( $source ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file inside wp-content.
		if ( false === $css ) {
			return $href;
		}

		$replaced  = 0;
		$optimized = self::rewrite_css( $css, $this->absolute_url( $url_path ), $replaced );

		// Superseded copies may still be referenced by cached pages; keep them for a week.
		foreach ( (array) glob( $dir . '/' . $key . '-*' ) as $old ) {
			if ( is_string( $old ) && is_file( $old ) && filemtime( $old ) < time() - WEEK_IN_SECONDS ) {
				wp_delete_file( $old );
			}
		}

		if ( 0 === $replaced ) {
			file_put_contents( $dir . '/' . $name . '.none', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return $href;
		}

		$temp = $dir . '/' . $name . '.' . wp_generate_password( 6, false, false ) . '.tmp';
		if ( false === file_put_contents( $temp, $optimized ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return $href;
		}
		if ( ! @rename( $temp, $dir . '/' . $name . '.css' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
			wp_delete_file( $temp );
			return $href;
		}

		return $this->copy_url( $name, $query );
	}

	/**
	 * Public URL of a stylesheet copy using the scheme of the current request.
	 *
	 * @param string $name  File name without extension.
	 * @param string $query Original query string.
	 * @return string
	 */
	private function copy_url( $name, $query ) {
		return set_url_scheme( Paths::cache_url() . '/css/' . $name . '.css' ) . $query;
	}

	/**
	 * Path relative to wp-content for a local URL, or null.
	 *
	 * @param string $url URL without query.
	 * @return string|null
	 */
	private function content_relative( $url ) {
		$content_path = (string) wp_parse_url( content_url(), PHP_URL_PATH );
		$content_path = untrailingslashit( $content_path ) . '/';

		if ( preg_match( '#^(?:https?:)?//([^/]+)(/.*)?$#i', $url, $m ) ) {
			if ( ! in_array( strtolower( $m[1] ), Paths::uploads()['hosts'], true ) ) {
				return null;
			}
			$path = isset( $m[2] ) ? $m[2] : '';
		} elseif ( '' !== $url && '/' === $url[0] ) {
			$path = $url;
		} else {
			return null;
		}

		if ( 0 !== strpos( $path, $content_path ) ) {
			return null;
		}

		$relative = rawurldecode( substr( $path, strlen( $content_path ) ) );
		return Paths::is_safe_relative( $relative ) ? $relative : null;
	}

	/**
	 * Relative (to wp-content) prefix of the plugin cache dir.
	 *
	 * @return string
	 */
	private function cache_relative_prefix() {
		$content = trailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );
		$cache   = wp_normalize_path( Paths::cache_dir() );
		return 0 === strpos( $cache, $content ) ? substr( $cache, strlen( $content ) ) . '/' : "\0";
	}

	/**
	 * Absolute URL (with scheme and host) for a local URL.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private function absolute_url( $url ) {
		if ( 0 === strpos( $url, '//' ) ) {
			return ( is_ssl() ? 'https:' : 'http:' ) . $url;
		}
		if ( '/' === $url[0] ) {
			return untrailingslashit( home_url( '', is_ssl() ? 'https' : 'http' ) ) . $url;
		}
		return $url;
	}

	/**
	 * Resolves a reference relative to a stylesheet URL.
	 *
	 * @param string $reference Reference from the CSS.
	 * @param string $base      Absolute stylesheet URL.
	 * @return string
	 */
	public static function absolutize( $reference, $base ) {
		if ( preg_match( '#^(?:[a-z][a-z0-9+.\-]*:|//|/|\#)#i', $reference ) ) {
			return $reference;
		}
		if ( ! preg_match( '#^((?:https?:)?//[^/]+)(/[^?\#]*)?#i', $base, $m ) ) {
			return $reference;
		}

		$origin   = $m[1];
		$base_dir = isset( $m[2] ) ? substr( $m[2], 0, strrpos( $m[2], '/' ) + 1 ) : '/';
		$cut      = strcspn( $reference, '?#' );
		$suffix   = substr( $reference, $cut );
		$segments = array();

		foreach ( explode( '/', $base_dir . substr( $reference, 0, $cut ) ) as $segment ) {
			if ( '..' === $segment ) {
				array_pop( $segments );
			} elseif ( '.' !== $segment && '' !== $segment ) {
				$segments[] = $segment;
			}
		}

		return $origin . '/' . implode( '/', $segments ) . $suffix;
	}

	/**
	 * Adds an index.php to the cache directory to prevent listings.
	 */
	private function protect_directory() {
		$index = Paths::cache_dir() . '/index.php';
		if ( ! is_file( $index ) ) {
			file_put_contents( $index, "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		$css_index = Paths::cache_dir() . '/css/index.php';
		if ( ! is_file( $css_index ) ) {
			file_put_contents( $css_index, "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}
}
