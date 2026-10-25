<?php
/**
 * Tools tab.
 *
 * @package WebPOptimizer
 */

defined( 'ABSPATH' ) || exit;
?>
<?php require WEBPO_DIR . 'admin/views/progress.php'; ?>

<section class="webpo-panel">
	<h2><?php esc_html_e( 'Tools', 'webp-optimizer' ); ?></h2>
	<div class="webpo-tools">
		<div class="webpo-tool">
			<h3><?php esc_html_e( 'Scan media library', 'webp-optimizer' ); ?></h3>
			<p><?php esc_html_e( 'Registers every JPEG/PNG of the Media Library (all sizes) and of the uploads directory, and detects existing WebP files.', 'webp-optimizer' ); ?></p>
			<p class="webpo-muted" data-last-scan></p>
			<button type="button" class="button" data-action="scan"><?php esc_html_e( 'Scan now', 'webp-optimizer' ); ?></button>
		</div>
		<div class="webpo-tool">
			<h3><?php esc_html_e( 'Retry failed images', 'webp-optimizer' ); ?></h3>
			<p><?php esc_html_e( 'Moves all failed images back to the queue and starts converting.', 'webp-optimizer' ); ?></p>
			<button type="button" class="button" data-action="retry"><?php esc_html_e( 'Retry failed', 'webp-optimizer' ); ?></button>
		</div>
		<div class="webpo-tool">
			<h3><?php esc_html_e( 'Regenerate missing WebP files', 'webp-optimizer' ); ?></h3>
			<p><?php esc_html_e( 'Checks every converted image on disk and re-creates WebP files that were deleted or are older than their source (e.g. after thumbnail regeneration).', 'webp-optimizer' ); ?></p>
			<button type="button" class="button" data-action="regenerate"><?php esc_html_e( 'Regenerate missing', 'webp-optimizer' ); ?></button>
		</div>
		<div class="webpo-tool webpo-tool-danger">
			<h3><?php esc_html_e( 'Delete all WebP files', 'webp-optimizer' ); ?></h3>
			<p><?php esc_html_e( 'Removes every WebP file created by this plugin in safe batches. Original images are not touched and the site immediately falls back to them. Images can be converted again later.', 'webp-optimizer' ); ?></p>
			<button type="button" class="button webpo-button-danger" data-action="delete_all"><?php esc_html_e( 'Delete WebP files', 'webp-optimizer' ); ?></button>
		</div>
		<div class="webpo-tool">
			<h3><?php esc_html_e( 'Clear plugin cache', 'webp-optimizer' ); ?></h3>
			<p><?php esc_html_e( 'Clears cached file checks and stylesheet copies and purges supported page caches (LiteSpeed, WP Rocket, W3TC, …).', 'webp-optimizer' ); ?></p>
			<button type="button" class="button" data-action="clear_cache"><?php esc_html_e( 'Clear cache', 'webp-optimizer' ); ?></button>
		</div>
	</div>
</section>

<section class="webpo-panel">
	<div class="webpo-panel-head">
		<h2><?php esc_html_e( 'Compatibility diagnostics', 'webp-optimizer' ); ?></h2>
		<button type="button" class="button button-secondary" data-action="diagnostics"><?php esc_html_e( 'Run diagnostics', 'webp-optimizer' ); ?></button>
	</div>
	<div data-diagnostics>
		<?php
		$webpo_last = \WebPOptimizer\Diagnostics::last();
		if ( $webpo_last ) {
			echo '<script type="application/json" data-diagnostics-initial>' . wp_json_encode( $webpo_last, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . '</script>';
		} else {
			echo '<p class="webpo-muted">' . esc_html__( 'Not run yet.', 'webp-optimizer' ) . '</p>';
		}
		?>
	</div>
</section>

<section class="webpo-panel">
	<div class="webpo-panel-head">
		<h2><?php esc_html_e( 'Failed images', 'webp-optimizer' ); ?></h2>
		<button type="button" class="button button-secondary" data-action="failures"><?php esc_html_e( 'Refresh', 'webp-optimizer' ); ?></button>
	</div>
	<div data-failures><p class="webpo-muted"><?php esc_html_e( 'Loading…', 'webp-optimizer' ); ?></p></div>
</section>

<section class="webpo-panel">
	<div class="webpo-panel-head">
		<h2><?php esc_html_e( 'Log', 'webp-optimizer' ); ?></h2>
		<span>
			<button type="button" class="button button-secondary" data-action="log"><?php esc_html_e( 'Refresh', 'webp-optimizer' ); ?></button>
			<button type="button" class="button-link webpo-link-danger" data-action="clear_log"><?php esc_html_e( 'Clear log', 'webp-optimizer' ); ?></button>
		</span>
	</div>
	<div data-log><p class="webpo-muted"><?php esc_html_e( 'Loading…', 'webp-optimizer' ); ?></p></div>
</section>
