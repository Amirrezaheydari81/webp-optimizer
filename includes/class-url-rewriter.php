<?php
/**
 * Maps image URLs to WebP URLs when (and only when) the WebP file exists.
 *
 * @package WebPOptimizer
 */

namespace WebPOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Single source of truth for "may this URL be replaced". Every rewrite path
 * (WordPress filters, HTML, CSS) goes through here, so a WebP URL is only ever
 * emitted for a local, non-excluded image whose fresh WebP sibling exists on disk.
 */
final class Url_Rewriter {

	/**
	 * Per-request memo: url => rewritten url.
	 *
	 * @var array<string,string>
	 */
	private static $memo = array();

	/**
	 * Number of URLs rewritten in this request.
	 *
	 * @var int
	 */
	private static $count = 0;

	/**
	 * Returns the WebP URL for a local JPEG/PNG URL, or the URL unchanged.
	 *
	 * @param string $url           Image URL.
	 * @param int    $attachment_id Attachment ID when known.
	 * @return string
	 */
	public static function convert( $url, $attachment_id = 0 ) {
		if ( ! is_string( $url ) || '' === $url ) {
			return $url;
		}

		$memo_key = $attachment_id . '|' . $url;
		if ( isset( self::$memo[ $memo_key ] ) ) {
			return self::$memo[ $memo_key ];
		}

		$result = $url;

		if ( Paths::is_supported( $url ) ) {
			$relative = Paths::url_to_relative( $url );
			if ( null !== $relative && ! Paths::is_excluded( $relative, (int) $attachment_id, $url ) ) {
				$absolute = Paths::to_absolute( $relative );
				if ( null !== $absolute && Cache::webp_exists( $absolute ) ) {
					$result = Paths::webp_url( $url );
					++self::$count;
				}
			}
		}

		self::$memo[ $memo_key ] = $result;
		return $result;
	}

	/**
	 * Rewrites every candidate of a srcset attribute value.
	 *
	 * @param string $srcset        Srcset.
	 * @param int    $attachment_id Attachment ID when known.
	 * @return string
	 */
	public static function convert_srcset( $srcset, $attachment_id = 0 ) {
		if ( ! is_string( $srcset ) || '' === trim( $srcset ) ) {
			return $srcset;
		}

		$candidates = self::parse_srcset( $srcset );
		if ( ! $candidates ) {
			return $srcset;
		}

		$changed = false;
		$parts   = array();
		foreach ( $candidates as $candidate ) {
			$url = self::convert( $candidate['url'], $attachment_id );
			if ( $url !== $candidate['url'] ) {
				$changed = true;
			}
			$parts[] = trim( $url . ' ' . $candidate['descriptor'] );
		}

		return $changed ? implode( ', ', $parts ) : $srcset;
	}

	/**
	 * Splits a srcset value into URL/descriptor pairs following the HTML parsing rules
	 * (URLs may contain commas; descriptors are separated by whitespace).
	 *
	 * @param string $srcset Srcset.
	 * @return array<int,array{url:string,descriptor:string}>
	 */
	public static function parse_srcset( $srcset ) {
		$out    = array();
		$length = strlen( $srcset );
		$pos    = 0;

		while ( $pos < $length ) {
			$pos += strspn( $srcset, ", \t\n\r\f", $pos );
			if ( $pos >= $length ) {
				break;
			}

			$url_length = strcspn( $srcset, " \t\n\r\f", $pos );
			$url        = substr( $srcset, $pos, $url_length );
			$pos       += $url_length;
			$descriptor = '';

			if ( ',' === substr( $url, -1 ) ) {
				$url = rtrim( $url, ',' );
			} else {
				$end        = strpos( $srcset, ',', $pos );
				$end        = false === $end ? $length : $end;
				$descriptor = trim( substr( $srcset, $pos, $end - $pos ) );
				$pos        = $end + 1;
			}

			if ( '' !== $url ) {
				$out[] = array(
					'url'        => $url,
					'descriptor' => $descriptor,
				);
			}
		}

		return $out;
	}

	/**
	 * Replaces WebP URLs produced by this plugin with their original URLs in any text
	 * (plain URL, JSON...). Only suffixes whose original file exists are reverted.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function revert_in_text( $text ) {
		if ( false === stripos( $text, Paths::WEBP_SUFFIX ) ) {
			return $text;
		}

		$result = preg_replace_callback(
			'#((?:https?:)?(?:\\\\?/){2}[^\s"\'<>]+?|(?:\\\\?/)[^\s"\'<>]+?)\.(jpe?g|png)\.webp(?=$|[\s"\'<>?\#\\\\])#i',
			static function ( $m ) {
				$original = $m[1] . '.' . $m[2];
				$relative = Paths::url_to_relative( str_replace( '\/', '/', $original ) );
				$absolute = null === $relative ? null : Paths::to_absolute( $relative );
				return ( null !== $absolute && is_file( $absolute ) ) ? $original : $m[0];
			},
			$text
		);

		return null === $result ? $text : $result;
	}

	/**
	 * Number of rewritten URLs in this request.
	 *
	 * @return int
	 */
	public static function count() {
		return self::$count;
	}

	/**
	 * Clears the memo (tests, cache clear).
	 */
	public static function reset() {
		self::$memo  = array();
		self::$count = 0;
	}
}
