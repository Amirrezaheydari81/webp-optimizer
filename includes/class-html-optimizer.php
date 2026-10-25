<?php
/**
 * Frontend HTML rewriting with the WordPress HTML API.
 *
 * @package WebPOptimizer
 */

namespace WebPOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Buffers frontend HTML and rewrites image URLs that bypass the WordPress image API
 * (theme options, page builders, widgets, hard-coded markup). Uses WP_HTML_Tag_Processor,
 * a spec-compliant tokenizer, so only real attribute values are touched; text, scripts and
 * all other attributes (alt, title, class, width, height, sizes) stay byte-for-byte intact.
 */
final class Html_Optimizer {

	/**
	 * data-* attributes holding a single image URL (lazy loaders, galleries, sliders).
	 */
	const URL_ATTRIBUTES = array(
		'data-src',
		'data-lazy-src',
		'data-lazy',
		'data-lazyload',
		'data-original',
		'data-large_image',
		'data-thumb',
		'data-zoom-image',
		'data-bg',
		'data-background',
		'data-background-image',
		'data-image',
		'data-full',
		'data-full-url',
		'data-orig-file',
		'data-medium-file',
		'data-large-file',
		'data-src-retina',
		'data-hi-res',
		'data-wood-src',
	);

	/**
	 * Attributes holding srcset syntax.
	 */
	const SRCSET_ATTRIBUTES = array(
		'data-srcset',
		'data-lazy-srcset',
	);

	/**
	 * CSS optimizer.
	 *
	 * @var Css_Optimizer
	 */
	private $css;

	/**
	 * Lookup tables.
	 *
	 * @var array
	 */
	private $url_attributes;

	/**
	 * Lookup tables.
	 *
	 * @var array
	 */
	private $srcset_attributes;

	/**
	 * Constructor.
	 *
	 * @param Css_Optimizer $css CSS optimizer.
	 */
	public function __construct( Css_Optimizer $css ) {
		$this->css               = $css;
		$this->url_attributes    = array_fill_keys( self::URL_ATTRIBUTES, true );
		$this->srcset_attributes = array_fill_keys( self::SRCSET_ATTRIBUTES, true );
	}

	/**
	 * Registers hooks.
	 */
	public function register() {
		// Late priority: our buffer is nested inside page-cache buffers (LiteSpeed etc.),
		// so the cache stores the already optimized markup.
		add_action( 'template_redirect', array( $this, 'start_buffer' ), PHP_INT_MAX );
	}

	/**
	 * Sends Vary headers and starts output buffering for WebP capable browsers.
	 */
	public function start_buffer() {
		if ( ! Settings::delivery_enabled() || ! Context::is_frontend() ) {
			return;
		}

		Browser_Support::send_vary_headers();

		if ( ! Browser_Support::supports_webp() ) {
			return;
		}

		if ( ! Settings::value( 'html_optimization' ) && ! Settings::value( 'css_optimization' ) ) {
			return;
		}

		ob_start( array( $this, 'process_buffer' ) );
	}

	/**
	 * Output buffer callback.
	 *
	 * @param string $buffer Buffer.
	 * @return string
	 */
	public function process_buffer( $buffer ) {
		if ( ! is_string( $buffer ) || strlen( $buffer ) < 64 || ! $this->is_html( $buffer ) ) {
			return $buffer;
		}
		if ( ! preg_match( '/\.(?:jpe?g|png)/i', $buffer ) ) {
			return $buffer;
		}

		$start = microtime( true );

		try {
			$output = $this->rewrite( $buffer, (bool) Settings::value( 'css_optimization' ), 0, (bool) Settings::value( 'html_optimization' ) );
		} catch ( \Throwable $e ) {
			Logger::error( 'HTML optimization failed; original markup served.', array( 'error' => $e->getMessage() ) );
			return $buffer;
		}

		if ( ! is_string( $output ) || '' === $output ) {
			return $buffer;
		}

		return $output . sprintf(
			"\n<!-- WebP Optimizer: %d unique image URL(s) served as WebP, %.1f ms -->",
			Url_Rewriter::count(),
			( microtime( true ) - $start ) * 1000
		);
	}

	/**
	 * Rewrites image URLs in markup.
	 *
	 * @param string $html          Markup (full document or fragment).
	 * @param bool   $css           Also rewrite inline styles, style blocks and stylesheets.
	 * @param int    $attachment_id Attachment ID when the fragment belongs to one image.
	 * @param bool   $attributes    Rewrite URL attributes (src, srcset, data-*).
	 * @return string
	 */
	public function rewrite( $html, $css = false, $attachment_id = 0, $attributes = true ) {
		$processor = new \WP_HTML_Tag_Processor( $html );

		while ( $processor->next_tag() ) {
			$tag = $processor->get_tag();

			if ( $attributes ) {
				$this->rewrite_attributes( $processor, $tag, $attachment_id );
			}

			if ( $css ) {
				$this->rewrite_styles( $processor, $tag );
			}
		}

		return $processor->get_updated_html();
	}

	/**
	 * Rewrites URL attributes of the current tag.
	 *
	 * @param \WP_HTML_Tag_Processor $p             Processor.
	 * @param string                 $tag           Tag name.
	 * @param int                    $attachment_id Attachment ID.
	 */
	private function rewrite_attributes( \WP_HTML_Tag_Processor $p, $tag, $attachment_id ) {
		switch ( $tag ) {
			case 'IMG':
			case 'SOURCE':
				$this->rewrite_url( $p, 'src', $attachment_id );
				$this->rewrite_srcset( $p, 'srcset', $attachment_id );
				break;

			case 'A':
				$href = $p->get_attribute( 'href' );
				if ( is_string( $href ) && Paths::is_supported( $href ) ) {
					$this->rewrite_url( $p, 'href', $attachment_id );
				}
				break;

			case 'LINK':
				$rel = strtolower( (string) $p->get_attribute( 'rel' ) );
				$as  = strtolower( (string) $p->get_attribute( 'as' ) );
				if ( false !== strpos( $rel, 'preload' ) && 'image' === $as ) {
					$this->rewrite_url( $p, 'href', $attachment_id );
					$this->rewrite_srcset( $p, 'imagesrcset', $attachment_id );
				}
				break;

			case 'VIDEO':
				$this->rewrite_url( $p, 'poster', $attachment_id );
				break;
		}

		$data_attributes = $p->get_attribute_names_with_prefix( 'data-' );
		if ( ! $data_attributes ) {
			return;
		}

		foreach ( $data_attributes as $name ) {
			if ( isset( $this->url_attributes[ $name ] ) ) {
				$this->rewrite_url( $p, $name, $attachment_id );
			} elseif ( isset( $this->srcset_attributes[ $name ] ) ) {
				$this->rewrite_srcset( $p, $name, $attachment_id );
			}
		}
	}

	/**
	 * Rewrites style attributes, <style> blocks and local stylesheet links.
	 *
	 * @param \WP_HTML_Tag_Processor $p   Processor.
	 * @param string                 $tag Tag name.
	 */
	private function rewrite_styles( \WP_HTML_Tag_Processor $p, $tag ) {
		$style = $p->get_attribute( 'style' );
		if ( is_string( $style ) && false !== stripos( $style, 'url(' ) ) {
			$new = Css_Optimizer::rewrite_css( $style );
			if ( $new !== $style ) {
				$p->set_attribute( 'style', $new );
			}
		}

		if ( 'STYLE' === $tag ) {
			$text = $p->get_modifiable_text();
			if ( false !== stripos( $text, 'url(' ) ) {
				$new = Css_Optimizer::rewrite_css( $text );
				if ( $new !== $text ) {
					$p->set_modifiable_text( $new );
				}
			}
			return;
		}

		if ( 'LINK' === $tag && Settings::value( 'css_files' ) ) {
			$rel = strtolower( (string) $p->get_attribute( 'rel' ) );
			if ( preg_match( '/(^|\s)stylesheet(\s|$)/', $rel ) ) {
				$href = $p->get_attribute( 'href' );
				if ( is_string( $href ) && '' !== $href ) {
					$new = $this->css->stylesheet_url( $href );
					if ( $new !== $href ) {
						$p->set_attribute( 'href', $new );
					}
				}
			}
		}
	}

	/**
	 * Rewrites a single-URL attribute.
	 *
	 * @param \WP_HTML_Tag_Processor $p             Processor.
	 * @param string                 $name          Attribute.
	 * @param int                    $attachment_id Attachment ID.
	 */
	private function rewrite_url( \WP_HTML_Tag_Processor $p, $name, $attachment_id ) {
		$value = $p->get_attribute( $name );
		if ( ! is_string( $value ) || '' === $value ) {
			return;
		}
		$new = Url_Rewriter::convert( trim( $value ), $attachment_id );
		if ( $new !== trim( $value ) ) {
			$p->set_attribute( $name, $new );
		}
	}

	/**
	 * Rewrites a srcset attribute.
	 *
	 * @param \WP_HTML_Tag_Processor $p             Processor.
	 * @param string                 $name          Attribute.
	 * @param int                    $attachment_id Attachment ID.
	 */
	private function rewrite_srcset( \WP_HTML_Tag_Processor $p, $name, $attachment_id ) {
		$value = $p->get_attribute( $name );
		if ( ! is_string( $value ) || '' === $value ) {
			return;
		}
		$new = Url_Rewriter::convert_srcset( $value, $attachment_id );
		if ( $new !== $value ) {
			$p->set_attribute( $name, $new );
		}
	}

	/**
	 * Whether the buffer is an HTML document.
	 *
	 * @param string $buffer Buffer.
	 * @return bool
	 */
	private function is_html( $buffer ) {
		foreach ( headers_list() as $header ) {
			if ( 0 === stripos( $header, 'content-type:' ) && false === stripos( $header, 'text/html' ) ) {
				return false;
			}
		}
		$head = substr( ltrim( $buffer, "\xEF\xBB\xBF \t\n\r" ), 0, 1024 );
		return false !== stripos( $head, '<!doctype html' ) || false !== stripos( $head, '<html' );
	}
}
