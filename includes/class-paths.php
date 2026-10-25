<?php
/**
 * Upload directory helpers: URL <-> path mapping, traversal protection and exclusions.
 *
 * @package WebPOptimizer
 */

namespace WebPOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * All file system access of the plugin is funnelled through these helpers so that
 * every path stays inside the WordPress uploads directory.
 */
final class Paths {

	/**
	 * Plugin-owned directory inside uploads (CSS cache). Never scanned.
	 */
	const CACHE_DIR = 'webp-optimizer';

	/**
	 * Option holding relative paths of files that belong to excluded attachment IDs.
	 */
	const EXCLUDED_PATHS_OPTION = 'webpo_excluded_paths';

	/**
	 * Suffix appended to the original file name: photo.jpg -> photo.jpg.webp.
	 */
	const WEBP_SUFFIX = '.webp';

	/**
	 * Cached upload dir info.
	 *
	 * @var array|null
	 */
	private static $uploads = null;

	/**
	 * Memoized exclusion data.
	 *
	 * @var array|null
	 */
	private static $exclusions = null;

	/**
	 * Upload directory information.
	 *
	 * @return array{basedir:string,baseurl:string,base_path:string,hosts:string[]}
	 */
	public static function uploads() {
		if ( null === self::$uploads ) {
			$dir     = wp_get_upload_dir();
			$baseurl = untrailingslashit( (string) $dir['baseurl'] );
			$parts   = wp_parse_url( $baseurl );
			$hosts   = array();

			foreach ( array( $baseurl, home_url(), site_url() ) as $url ) {
				$host = self::host_of( $url );
				if ( '' !== $host ) {
					$hosts[] = $host;
				}
			}

			/**
			 * Filters the host names treated as local when mapping image URLs to files.
			 *
			 * @param string[] $hosts Lower-case host names (with port when non-default).
			 */
			$hosts = (array) apply_filters( 'webp_optimizer_local_hosts', array_values( array_unique( $hosts ) ) );

			self::$uploads = array(
				'basedir'   => untrailingslashit( wp_normalize_path( (string) $dir['basedir'] ) ),
				'baseurl'   => $baseurl,
				'base_path' => isset( $parts['path'] ) ? untrailingslashit( $parts['path'] ) : '',
				'hosts'     => array_map( 'strtolower', $hosts ),
			);
		}

		return self::$uploads;
	}

	/**
	 * Resets memoized data (after settings changes or site switches).
	 */
	public static function reset() {
		self::$uploads    = null;
		self::$exclusions = null;
	}

	/**
	 * Absolute path of the plugin cache directory.
	 *
	 * @return string
	 */
	public static function cache_dir() {
		return self::uploads()['basedir'] . '/' . self::CACHE_DIR;
	}

	/**
	 * Public URL of the plugin cache directory.
	 *
	 * @return string
	 */
	public static function cache_url() {
		return self::uploads()['baseurl'] . '/' . self::CACHE_DIR;
	}

	/**
	 * Whether a relative path is safe (no traversal, no absolute paths, no stream wrappers).
	 *
	 * @param string $relative Relative path using forward slashes.
	 * @return bool
	 */
	public static function is_safe_relative( $relative ) {
		$relative = (string) $relative;
		if ( '' === $relative || false !== strpos( $relative, "\0" ) || false !== strpos( $relative, '\\' ) || false !== strpos( $relative, ':' ) ) {
			return false;
		}
		if ( '/' === $relative[0] ) {
			return false;
		}
		foreach ( explode( '/', $relative ) as $segment ) {
			if ( '..' === $segment || '.' === $segment ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Converts a relative uploads path to an absolute path.
	 *
	 * @param string $relative Relative path.
	 * @return string|null Null when the path is unsafe.
	 */
	public static function to_absolute( $relative ) {
		$relative = ltrim( (string) $relative, '/' );
		if ( ! self::is_safe_relative( $relative ) ) {
			return null;
		}
		return self::uploads()['basedir'] . '/' . $relative;
	}

	/**
	 * Converts an absolute path to a path relative to the uploads directory.
	 *
	 * @param string $absolute Absolute path.
	 * @return string|null Null when outside the uploads directory or unsafe.
	 */
	public static function to_relative( $absolute ) {
		$absolute = wp_normalize_path( (string) $absolute );
		$base     = self::uploads()['basedir'] . '/';
		$matches  = ( '\\' === DIRECTORY_SEPARATOR )
			? 0 === strncasecmp( $absolute, $base, strlen( $base ) )
			: 0 === strncmp( $absolute, $base, strlen( $base ) );

		if ( ! $matches ) {
			return null;
		}

		$relative = substr( $absolute, strlen( $base ) );
		return self::is_safe_relative( $relative ) ? $relative : null;
	}

	/**
	 * Verifies with realpath() that an existing file lives inside the uploads directory.
	 * Used before every write/convert operation (symlink and traversal protection).
	 *
	 * @param string $absolute Absolute path to an existing file.
	 * @return bool
	 */
	public static function is_inside_uploads( $absolute ) {
		$real = realpath( $absolute );
		$base = realpath( self::uploads()['basedir'] );
		if ( false === $real || false === $base ) {
			return false;
		}
		$real = wp_normalize_path( $real );
		$base = trailingslashit( wp_normalize_path( $base ) );
		return ( '\\' === DIRECTORY_SEPARATOR )
			? 0 === strncasecmp( $real, $base, strlen( $base ) )
			: 0 === strncmp( $real, $base, strlen( $base ) );
	}

	/**
	 * Maps a URL of a file in the uploads directory to its decoded relative path.
	 * External URLs, data URIs and anything outside uploads return null.
	 *
	 * @param string $url Absolute, protocol-relative or root-relative URL.
	 * @return string|null
	 */
	public static function url_to_relative( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url || strlen( $url ) > 2048 || 0 === strncasecmp( $url, 'data:', 5 ) ) {
			return null;
		}

		$url = substr( $url, 0, strcspn( $url, '?#' ) );

		if ( preg_match( '#^(?:https?:)?//([^/]+)(/.*)?$#i', $url, $m ) ) {
			if ( ! in_array( strtolower( $m[1] ), self::uploads()['hosts'], true ) ) {
				return null;
			}
			$path = isset( $m[2] ) ? $m[2] : '';
		} elseif ( '/' === $url[0] ) {
			$path = $url;
		} else {
			return null;
		}

		$base = self::uploads()['base_path'] . '/';
		if ( 0 !== strncmp( $path, $base, strlen( $base ) ) ) {
			return null;
		}

		$relative = rawurldecode( substr( $path, strlen( $base ) ) );
		return self::is_safe_relative( $relative ) ? $relative : null;
	}

	/**
	 * WebP file path for a source file.
	 *
	 * @param string $absolute Source path.
	 * @return string
	 */
	public static function webp_path( $absolute ) {
		return $absolute . self::WEBP_SUFFIX;
	}

	/**
	 * WebP URL for a source URL, keeping query string and fragment.
	 *
	 * @param string $url Source URL.
	 * @return string
	 */
	public static function webp_url( $url ) {
		$cut = strcspn( $url, '?#' );
		return substr( $url, 0, $cut ) . self::WEBP_SUFFIX . substr( $url, $cut );
	}

	/**
	 * Lower-case file extension.
	 *
	 * @param string $path Path or URL.
	 * @return string
	 */
	public static function extension( $path ) {
		$path = substr( (string) $path, 0, strcspn( (string) $path, '?#' ) );
		$dot  = strrpos( $path, '.' );
		return false === $dot ? '' : strtolower( substr( $path, $dot + 1 ) );
	}

	/**
	 * Whether the extension is one the engine can convert (ignores user exclusions).
	 *
	 * @param string $path Path or URL.
	 * @return bool
	 */
	public static function is_supported( $path ) {
		return in_array( self::extension( $path ), Settings::SUPPORTED_EXTENSIONS, true );
	}

	/**
	 * Whether a file is excluded by the user's settings.
	 *
	 * @param string $relative      Relative uploads path.
	 * @param int    $attachment_id Attachment ID when known.
	 * @param string $url           Original URL when known.
	 * @return bool
	 */
	public static function is_excluded( $relative, $attachment_id = 0, $url = '' ) {
		$ex = self::exclusions();

		if ( ! in_array( self::extension( $relative ), $ex['extensions'], true ) ) {
			return true;
		}

		foreach ( $ex['dirs'] as $dir ) {
			if ( 0 === strncmp( $relative, $dir . '/', strlen( $dir ) + 1 ) ) {
				return true;
			}
		}

		if ( $attachment_id && isset( $ex['ids'][ $attachment_id ] ) ) {
			return true;
		}

		if ( isset( $ex['paths'][ $relative ] ) ) {
			return true;
		}

		foreach ( $ex['patterns'] as $regex ) {
			if ( preg_match( $regex, $relative ) || ( '' !== $url && preg_match( $regex, $url ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Converts a user URL pattern into the part relative to uploads (for SQL matching).
	 *
	 * @param string $pattern User pattern.
	 * @return string
	 */
	public static function pattern_relative_part( $pattern ) {
		$base = self::uploads()['base_path'] . '/';
		$pos  = strpos( $pattern, $base );
		return false === $pos ? $pattern : substr( $pattern, $pos + strlen( $base ) );
	}

	/**
	 * Rebuilds the list of relative file paths belonging to excluded attachment IDs.
	 */
	public static function rebuild_excluded_paths() {
		$paths = array();
		foreach ( Settings::excluded_ids() as $id ) {
			foreach ( Media_Scanner::attachment_files( $id ) as $file ) {
				$paths[ $file['rel'] ] = true;
			}
		}
		update_option( self::EXCLUDED_PATHS_OPTION, $paths, count( $paths ) < 500 );
		self::$exclusions = null;
	}

	/**
	 * Memoized exclusion data for fast per-URL checks.
	 *
	 * @return array
	 */
	private static function exclusions() {
		if ( null === self::$exclusions ) {
			$patterns = array();
			foreach ( Settings::excluded_url_patterns() as $pattern ) {
				$patterns[] = '#' . str_replace( '\*', '.*', preg_quote( self::pattern_relative_part( $pattern ), '#' ) ) . '#iu';
			}

			$paths = get_option( self::EXCLUDED_PATHS_OPTION, array() );

			self::$exclusions = array(
				'extensions' => Settings::allowed_extensions(),
				'dirs'       => Settings::excluded_dirs(),
				'ids'        => array_fill_keys( Settings::excluded_ids(), true ),
				'paths'      => is_array( $paths ) ? $paths : array(),
				'patterns'   => $patterns,
			);
		}

		return self::$exclusions;
	}

	/**
	 * Lower-case host (with port when present) of a URL.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function host_of( $url ) {
		$parts = wp_parse_url( $url );
		if ( empty( $parts['host'] ) ) {
			return '';
		}
		return strtolower( $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) );
	}
}
