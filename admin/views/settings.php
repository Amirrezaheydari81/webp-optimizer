<?php
/**
 * Settings tab.
 *
 * @package WebPOptimizer
 *
 * @var array $settings Settings.
 */

defined( 'ABSPATH' ) || exit;

$webpo_name = \WebPOptimizer\Settings::OPTION;

/**
 * Prints a checkbox row.
 *
 * @param string $key         Setting key.
 * @param string $label       Label.
 * @param string $description Description.
 * @param array  $settings    Settings.
 * @param bool   $disabled    Disabled.
 */
$webpo_checkbox = static function ( $key, $label, $description, array $settings, $disabled = false ) use ( $webpo_name ) {
	?>
	<label class="webpo-toggle">
		<input type="checkbox" name="<?php echo esc_attr( $webpo_name . '[' . $key . ']' ); ?>" value="1" <?php checked( ! empty( $settings[ $key ] ) ); ?> <?php disabled( $disabled ); ?>>
		<span><?php echo esc_html( $label ); ?></span>
	</label>
	<?php if ( $description ) : ?>
		<p class="description"><?php echo esc_html( $description ); ?></p>
	<?php endif; ?>
	<?php
};
?>
<form method="post" action="options.php" class="webpo-settings">
	<?php settings_fields( \WebPOptimizer\Admin::SETTINGS_GROUP ); ?>

	<section class="webpo-panel">
		<h2><?php esc_html_e( 'Conversion', 'webp-optimizer' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Automatic conversion', 'webp-optimizer' ); ?></th>
				<td><?php $webpo_checkbox( 'auto_convert', __( 'Convert new uploads automatically', 'webp-optimizer' ), __( 'Also covers edited images and regenerated thumbnails (WordPress and WooCommerce). Conversion runs at the end of the upload request or in the background, never while a visitor loads a page.', 'webp-optimizer' ), $settings ); ?></td>
			</tr>
			<tr>
				<th scope="row"><label for="webpo-quality"><?php esc_html_e( 'WebP quality', 'webp-optimizer' ); ?></label></th>
				<td>
					<input type="number" id="webpo-quality" name="<?php echo esc_attr( $webpo_name ); ?>[quality]" min="1" max="100" step="1" value="<?php echo esc_attr( (string) $settings['quality'] ); ?>" class="small-text">
					<p class="description"><?php esc_html_e( '1–100. 82 is a good balance between size and visual quality. Applies to new conversions; use “Regenerate” after deleting WebP files to re-encode existing ones.', 'webp-optimizer' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'PNG encoding', 'webp-optimizer' ); ?></th>
				<td><?php $webpo_checkbox( 'png_lossless', __( 'Use lossless WebP for PNG images', 'webp-optimizer' ), __( 'Pixel-perfect for logos and screenshots, but larger files. Transparency is preserved in both modes.', 'webp-optimizer' ), $settings ); ?></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Original files', 'webp-optimizer' ); ?></th>
				<td>
					<?php $webpo_checkbox( 'preserve_originals', __( 'Preserve original files', 'webp-optimizer' ), __( 'Always on: originals are the fallback for browsers without WebP support and the source for WordPress/WooCommerce thumbnail regeneration. WebP files are stored next to them (photo.jpg → photo.jpg.webp) and originals are never modified.', 'webp-optimizer' ), $settings, true ); ?>
					<input type="hidden" name="<?php echo esc_attr( $webpo_name ); ?>[preserve_originals]" value="1">
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Larger results', 'webp-optimizer' ); ?></th>
				<td><?php $webpo_checkbox( 'discard_larger', __( 'Discard WebP files that are not smaller than the original', 'webp-optimizer' ), __( 'Such images keep being served in their original format.', 'webp-optimizer' ), $settings ); ?></td>
			</tr>
			<tr>
				<th scope="row"><label for="webpo-batch"><?php esc_html_e( 'Batch size', 'webp-optimizer' ); ?></label></th>
				<td>
					<input type="number" id="webpo-batch" name="<?php echo esc_attr( $webpo_name ); ?>[batch_size]" min="1" max="50" step="1" value="<?php echo esc_attr( (string) $settings['batch_size'] ); ?>" class="small-text">
					<p class="description"><?php esc_html_e( 'Images per database fetch. Each request also stops after a few seconds, so this rarely needs changing.', 'webp-optimizer' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Background processing', 'webp-optimizer' ); ?></th>
				<td><?php $webpo_checkbox( 'background_processing', __( 'Continue jobs with WP-Cron when the dashboard is closed', 'webp-optimizer' ), '', $settings ); ?></td>
			</tr>
		</table>
	</section>

	<section class="webpo-panel">
		<h2><?php esc_html_e( 'Delivery', 'webp-optimizer' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'WebP URL replacement', 'webp-optimizer' ); ?></th>
				<td><?php $webpo_checkbox( 'url_replacement', __( 'Return WebP URLs from WordPress image functions', 'webp-optimizer' ), __( 'wp_get_attachment_image, image_downsize, wp_get_attachment_url and friends — covers themes, WooCommerce products, galleries, variations and cart thumbnails.', 'webp-optimizer' ), $settings ); ?></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Responsive images', 'webp-optimizer' ); ?></th>
				<td><?php $webpo_checkbox( 'responsive', __( 'Use WebP in srcset', 'webp-optimizer' ), __( 'Every srcset candidate that has a WebP version is replaced; sizes attributes are untouched.', 'webp-optimizer' ), $settings ); ?></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'HTML optimization', 'webp-optimizer' ); ?></th>
				<td><?php $webpo_checkbox( 'html_optimization', __( 'Rewrite image URLs in the final page HTML', 'webp-optimizer' ), __( 'Handles src, srcset, data-src, data-srcset and other lazy-loading attributes in markup that bypasses WordPress functions (page builders, widgets, theme options). Uses the WordPress HTML API, not regular expressions.', 'webp-optimizer' ), $settings ); ?></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'CSS background images', 'webp-optimizer' ); ?></th>
				<td>
					<?php $webpo_checkbox( 'css_optimization', __( 'Rewrite url() in inline styles and <style> blocks', 'webp-optimizer' ), '', $settings ); ?>
					<?php $webpo_checkbox( 'css_files', __( 'Also optimize local stylesheet files (recommended for Elementor backgrounds)', 'webp-optimizer' ), __( 'Original CSS files are never changed. A rewritten copy is stored in uploads/webp-optimizer/css and linked only for WebP browsers. External stylesheets are ignored.', 'webp-optimizer' ), $settings ); ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="webpo-detection"><?php esc_html_e( 'Browser detection', 'webp-optimizer' ); ?></label></th>
				<td>
					<select id="webpo-detection" name="<?php echo esc_attr( $webpo_name ); ?>[detection]">
						<option value="accept_ua" <?php selected( $settings['detection'], 'accept_ua' ); ?>><?php esc_html_e( 'Accept header + User-Agent fallback (recommended)', 'webp-optimizer' ); ?></option>
						<option value="accept" <?php selected( $settings['detection'], 'accept' ); ?>><?php esc_html_e( 'Accept header only', 'webp-optimizer' ); ?></option>
					</select>
					<p class="description"><?php esc_html_e( 'Safari supports WebP but does not announce it in the Accept header of page requests. The fallback recognizes Safari 16+, iOS 14+, Chrome, Edge and Firefox; unknown browsers always get the originals.', 'webp-optimizer' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Server rewrite (optional)', 'webp-optimizer' ); ?></th>
				<td><?php $webpo_checkbox( 'server_rewrite', __( 'Add content-negotiation rules to uploads/.htaccess (Apache/LiteSpeed)', 'webp-optimizer' ), __( 'Serves photo.jpg.webp for requests to photo.jpg when the browser accepts WebP, with "Vary: Accept". Useful for image URLs in external files; PHP delivery keeps working without it.', 'webp-optimizer' ), $settings ); ?></td>
			</tr>
		</table>
	</section>

	<section class="webpo-panel">
		<h2><?php esc_html_e( 'Exclusions', 'webp-optimizer' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="webpo-exclude-dirs"><?php esc_html_e( 'Directories', 'webp-optimizer' ); ?></label></th>
				<td>
					<textarea id="webpo-exclude-dirs" name="<?php echo esc_attr( $webpo_name ); ?>[exclude_dirs]" rows="5" class="large-text code"><?php echo esc_textarea( $settings['exclude_dirs'] ); ?></textarea>
					<p class="description"><?php esc_html_e( 'One per line, relative to the uploads folder (e.g. 2021/05 or revslider).', 'webp-optimizer' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="webpo-exclude-ids"><?php esc_html_e( 'Attachment IDs', 'webp-optimizer' ); ?></label></th>
				<td>
					<input type="text" id="webpo-exclude-ids" name="<?php echo esc_attr( $webpo_name ); ?>[exclude_ids]" value="<?php echo esc_attr( $settings['exclude_ids'] ); ?>" class="regular-text">
					<p class="description"><?php esc_html_e( 'Comma separated. All sizes of these images keep their original format.', 'webp-optimizer' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="webpo-exclude-urls"><?php esc_html_e( 'URLs or file names', 'webp-optimizer' ); ?></label></th>
				<td>
					<textarea id="webpo-exclude-urls" name="<?php echo esc_attr( $webpo_name ); ?>[exclude_urls]" rows="4" class="large-text code"><?php echo esc_textarea( $settings['exclude_urls'] ); ?></textarea>
					<p class="description"><?php esc_html_e( 'One pattern per line, matched anywhere in the URL; * is a wildcard (e.g. logo, 2024/06/banner-*.png).', 'webp-optimizer' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'File extensions', 'webp-optimizer' ); ?></th>
				<td>
					<?php foreach ( \WebPOptimizer\Settings::SUPPORTED_EXTENSIONS as $webpo_ext ) : ?>
						<label class="webpo-inline">
							<input type="checkbox" name="<?php echo esc_attr( $webpo_name ); ?>[exclude_extensions][]" value="<?php echo esc_attr( $webpo_ext ); ?>" <?php checked( in_array( $webpo_ext, (array) $settings['exclude_extensions'], true ) ); ?>>
							<?php echo esc_html( '.' . $webpo_ext ); ?>
						</label>
					<?php endforeach; ?>
					<p class="description"><?php esc_html_e( 'Checked extensions are excluded from conversion and delivery.', 'webp-optimizer' ); ?></p>
				</td>
			</tr>
		</table>
	</section>

	<section class="webpo-panel">
		<h2><?php esc_html_e( 'Uninstall', 'webp-optimizer' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Clean up', 'webp-optimizer' ); ?></th>
				<td><?php $webpo_checkbox( 'delete_on_uninstall', __( 'Delete all WebP images created by the plugin when the plugin is deleted', 'webp-optimizer' ), __( 'When the plugin is deleted from the Plugins screen, every WebP file it generated is removed from the uploads folder (including leftovers), page caches are purged and the site keeps working with the original images. Settings and the status table are always removed on uninstall. Original images are never touched. Tip: “Delete all WebP files” on the Tools tab does the same now, in batches with progress.', 'webp-optimizer' ), $settings ); ?></td>
			</tr>
		</table>
	</section>

	<?php submit_button(); ?>
</form>
