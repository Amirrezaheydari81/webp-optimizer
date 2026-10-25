<?php
/**
 * Job progress panel with controls (shared by Overview and Tools).
 *
 * @package WebPOptimizer
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="webpo-panel webpo-progress-panel" aria-labelledby="webpo-progress-title">
	<div class="webpo-panel-head">
		<h2 id="webpo-progress-title"><?php esc_html_e( 'Conversion progress', 'webp-optimizer' ); ?></h2>
		<span class="webpo-badge" data-job-state><?php esc_html_e( 'Idle', 'webp-optimizer' ); ?></span>
	</div>

	<div class="webpo-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" data-progress>
		<div class="webpo-progress-bar" data-progress-bar></div>
	</div>
	<p class="webpo-progress-text"><strong data-stat="progress">0</strong>% &middot; <span data-job-detail></span></p>
	<p class="webpo-muted" data-job-run></p>
	<p class="webpo-muted" data-queue hidden></p>

	<div class="webpo-actions">
		<button type="button" class="button button-primary" data-action="start"><?php esc_html_e( 'Start conversion', 'webp-optimizer' ); ?></button>
		<button type="button" class="button" data-action="pause"><?php esc_html_e( 'Pause', 'webp-optimizer' ); ?></button>
		<button type="button" class="button" data-action="resume"><?php esc_html_e( 'Resume', 'webp-optimizer' ); ?></button>
		<button type="button" class="button-link webpo-link-danger" data-action="stop"><?php esc_html_e( 'Cancel job', 'webp-optimizer' ); ?></button>
	</div>
	<p class="description"><?php esc_html_e( 'Images are processed in small batches. Keep this page open for the fastest progress; with background processing enabled the job also continues via WP-Cron and resumes automatically after reloads or interruptions.', 'webp-optimizer' ); ?></p>
</section>
