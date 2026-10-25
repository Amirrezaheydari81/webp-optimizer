<?php
/**
 * Third-party integrations that keep WebP URLs out of persisted data.
 *
 * @package WebPOptimizer
 */

namespace WebPOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Some plugins build data during frontend requests and store it for every visitor
 * (Elementor CSS files, Yoast SEO indexables). WebP URLs must never end up there,
 * because non-WebP browsers and social crawlers would receive them too.
 */
final class Integrations {

	/**
	 * Registers hooks.
	 */
	public function register() {
		// Elementor writes shared CSS files during enqueue.
		add_action( 'elementor/css-file/before_enqueue', array( Context::class, 'suspend' ) );
		add_action( 'elementor/css-file/after_enqueue', array( Context::class, 'resume' ) );

		// Yoast SEO stores Open Graph / Twitter images in its indexables table.
		add_filter( 'wpseo_should_save_indexable', array( $this, 'clean_yoast_indexable' ), PHP_INT_MAX, 2 );
	}

	/**
	 * Restores original image URLs on a Yoast indexable right before it is saved.
	 *
	 * @param bool   $intend_to_save Whether Yoast saves the indexable.
	 * @param object $indexable      Indexable model.
	 * @return bool Unchanged.
	 */
	public function clean_yoast_indexable( $intend_to_save, $indexable ) {
		if ( ! is_object( $indexable ) ) {
			return $intend_to_save;
		}

		foreach ( array( 'open_graph_image', 'twitter_image', 'open_graph_image_meta' ) as $field ) {
			if ( isset( $indexable->{$field} ) && is_string( $indexable->{$field} ) && '' !== $indexable->{$field} ) {
				$indexable->{$field} = Url_Rewriter::revert_in_text( $indexable->{$field} );
			}
		}

		return $intend_to_save;
	}
}
