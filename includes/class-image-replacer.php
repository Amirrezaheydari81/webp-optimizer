<?php
/**
 * WordPress image pipeline integration.
 *
 * @package WebPOptimizer
 */

namespace WebPOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Rewrites URLs returned by WordPress image APIs during frontend requests from WebP
 * capable browsers. Attachment metadata, stored content and admin screens are never
 * changed; only the URLs handed to the page are.
 */
final class Image_Replacer {

	/**
	 * Recursion guard for image_downsize().
	 *
	 * @var bool
	 */
	private $in_downsize = false;

	/**
	 * Repository (Media Library status data).
	 *
	 * @var Repository
	 */
	private $repository;

	/**
	 * Markup rewriter.
	 *
	 * @var Html_Optimizer
	 */
	private $html;

	/**
	 * Constructor.
	 *
	 * @param Repository     $repository Repository.
	 * @param Html_Optimizer $html       Markup rewriter.
	 */
	public function __construct( Repository $repository, Html_Optimizer $html ) {
		$this->repository = $repository;
		$this->html       = $html;
	}

	/**
	 * Registers hooks.
	 */
	public function register() {
		add_filter( 'wp_prepare_attachment_for_js', array( $this, 'filter_attachment_for_js' ), 20, 3 );

		if ( ! Settings::value( 'url_replacement' ) ) {
			return;
		}

		add_filter( 'wp_get_attachment_url', array( $this, 'filter_attachment_url' ), 99, 2 );
		add_filter( 'image_downsize', array( $this, 'filter_image_downsize' ), 99, 3 );
		add_filter( 'wp_get_attachment_image_src', array( $this, 'filter_image_src' ), 99, 2 );
		add_filter( 'wp_get_attachment_image', array( $this, 'filter_attachment_image' ), 99, 2 );
		add_filter( 'wp_content_img_tag', array( $this, 'filter_content_img_tag' ), 99, 3 );

		if ( Settings::value( 'responsive' ) ) {
			add_filter( 'wp_calculate_image_srcset', array( $this, 'filter_srcset' ), 99, 5 );
		}
	}

	/**
	 * Whether URLs should be rewritten in this request.
	 *
	 * @return bool
	 */
	public static function should_serve() {
		return Context::is_frontend() && Browser_Support::supports_webp();
	}

	/**
	 * Filter: wp_get_attachment_url.
	 *
	 * @param string $url           URL.
	 * @param int    $attachment_id Attachment ID.
	 * @return string
	 */
	public function filter_attachment_url( $url, $attachment_id ) {
		if ( ! self::should_serve() ) {
			return $url;
		}
		return Url_Rewriter::convert( $url, (int) $attachment_id );
	}

	/**
	 * Filter: image_downsize. Runs core's downsize (guarded against recursion) and
	 * returns the WebP URL of the resolved size so width/height stay correct.
	 *
	 * @param array|false  $downsize      Short-circuit value.
	 * @param int          $attachment_id Attachment ID.
	 * @param string|int[] $size          Size.
	 * @return array|false
	 */
	public function filter_image_downsize( $downsize, $attachment_id, $size ) {
		if ( false !== $downsize || $this->in_downsize || ! self::should_serve() ) {
			return $downsize;
		}

		$this->in_downsize = true;
		try {
			$image = image_downsize( $attachment_id, $size );
		} finally {
			$this->in_downsize = false;
		}

		if ( ! is_array( $image ) || empty( $image[0] ) ) {
			return false;
		}

		$image[0] = Url_Rewriter::convert( $image[0], (int) $attachment_id );
		return $image;
	}

	/**
	 * Filter: wp_get_attachment_image_src. Catches plugins that short-circuit image_downsize.
	 *
	 * @param array|false $image         Image data.
	 * @param int         $attachment_id Attachment ID.
	 * @return array|false
	 */
	public function filter_image_src( $image, $attachment_id ) {
		if ( is_array( $image ) && ! empty( $image[0] ) && self::should_serve() ) {
			$image[0] = Url_Rewriter::convert( $image[0], (int) $attachment_id );
		}
		return $image;
	}

	/**
	 * Filter: wp_calculate_image_srcset.
	 *
	 * @param array  $sources       Sources keyed by width.
	 * @param array  $size_array    Size.
	 * @param string $image_src     Src.
	 * @param array  $image_meta    Meta.
	 * @param int    $attachment_id Attachment ID.
	 * @return array
	 */
	public function filter_srcset( $sources, $size_array, $image_src, $image_meta, $attachment_id ) {
		if ( ! is_array( $sources ) || ! self::should_serve() ) {
			return $sources;
		}
		foreach ( $sources as $width => $source ) {
			if ( ! empty( $source['url'] ) ) {
				$sources[ $width ]['url'] = Url_Rewriter::convert( $source['url'], (int) $attachment_id );
			}
		}
		return $sources;
	}

	/**
	 * Filter: wp_get_attachment_image. Covers attributes added after the pipeline
	 * (lazy-loading plugins moving src into data-src, etc.).
	 *
	 * @param string $html          Image HTML.
	 * @param int    $attachment_id Attachment ID.
	 * @return string
	 */
	public function filter_attachment_image( $html, $attachment_id ) {
		if ( ! is_string( $html ) || '' === $html || ! self::should_serve() ) {
			return $html;
		}
		return $this->html->rewrite( $html, false, (int) $attachment_id );
	}

	/**
	 * Filter: wp_content_img_tag (images inside post content).
	 *
	 * @param string $image         Img tag.
	 * @param string $context       Context.
	 * @param int    $attachment_id Attachment ID.
	 * @return string
	 */
	public function filter_content_img_tag( $image, $context, $attachment_id ) {
		if ( ! is_string( $image ) || '' === $image || ! self::should_serve() ) {
			return $image;
		}
		return $this->html->rewrite( $image, false, (int) $attachment_id );
	}

	/**
	 * Filter: wp_prepare_attachment_for_js. Adds WebP status for the Media Library;
	 * URLs are only rewritten for frontend media frames.
	 *
	 * @param array    $response   Attachment data.
	 * @param \WP_Post $attachment Attachment.
	 * @param array    $meta       Metadata.
	 * @return array
	 */
	public function filter_attachment_for_js( $response, $attachment, $meta ) {
		if ( ! is_array( $response ) || empty( $response['id'] ) || 'image' !== ( isset( $response['type'] ) ? $response['type'] : '' ) ) {
			return $response;
		}

		$id = (int) $response['id'];

		if ( Settings::value( 'url_replacement' ) && self::should_serve() ) {
			if ( ! empty( $response['url'] ) ) {
				$response['url'] = Url_Rewriter::convert( $response['url'], $id );
			}
			if ( ! empty( $response['sizes'] ) && is_array( $response['sizes'] ) ) {
				foreach ( $response['sizes'] as $name => $size ) {
					if ( ! empty( $size['url'] ) ) {
						$response['sizes'][ $name ]['url'] = Url_Rewriter::convert( $size['url'], $id );
					}
				}
			}
			return $response;
		}

		if ( is_admin() || wp_doing_ajax() ) {
			$summary = $this->repository->attachment_summaries( array( $id ) );
			$data    = isset( $summary[ $id ] ) ? $summary[ $id ] : null;

			$response['webpOptimizer'] = $data ? array(
				'total'     => $data['total'],
				'converted' => $data['converted'],
				'failed'    => $data['failed'],
				'pending'   => $data['pending'],
				'savedBytes' => max( 0, $data['original_bytes'] - $data['webp_bytes'] ),
			) : null;
		}

		return $response;
	}
}
