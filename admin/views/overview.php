<?php
/**
 * Overview tab.
 *
 * @package WebPOptimizer
 *
 * @var array                                $settings Settings.
 * @var \WebPOptimizer\Engine_Interface|null $engine   Engine.
 */

defined( 'ABSPATH' ) || exit;

$webpo_status_cards = array(
	'total'     => array(
		'label'   => __( 'Total images', 'webp-optimizer' ),
		'hint'    => __( 'All tracked files', 'webp-optimizer' ),
		'listable'=> false,
	),
	'converted' => array(
		'label'   => __( 'Converted', 'webp-optimizer' ),
		'hint'    => __( 'View list', 'webp-optimizer' ),
		'listable'=> true,
	),
	'pending'   => array(
		'label'   => __( 'Pending', 'webp-optimizer' ),
		'hint'    => __( 'View list', 'webp-optimizer' ),
		'listable'=> true,
	),
	'failed'    => array(
		'label'   => __( 'Failed', 'webp-optimizer' ),
		'hint'    => __( 'View list', 'webp-optimizer' ),
		'listable'=> true,
	),
	'skipped'   => array(
		'label'   => __( 'Skipped', 'webp-optimizer' ),
		'hint'    => __( 'View list', 'webp-optimizer' ),
		'listable'=> true,
	),
	'excluded'  => array(
		'label'   => __( 'Excluded', 'webp-optimizer' ),
		'hint'    => __( 'View list', 'webp-optimizer' ),
		'listable'=> true,
	),
);
?>
<section class="webpo-hero" aria-labelledby="webpo-hero-title">
	<div class="webpo-hero-main">
		<p class="webpo-hero-eyebrow"><?php esc_html_e( 'Library overview', 'webp-optimizer' ); ?></p>
		<h2 id="webpo-hero-title" class="webpo-hero-title"><?php esc_html_e( 'Conversion progress', 'webp-optimizer' ); ?></h2>
		<p class="webpo-hero-meta"><strong data-stat="progress">0</strong>% · <span data-job-detail></span></p>
		<div class="webpo-progress webpo-progress-hero" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" data-progress>
			<div class="webpo-progress-bar" data-progress-bar></div>
		</div>
		<p class="webpo-muted" data-job-run></p>
		<p class="webpo-muted" data-queue hidden></p>
	</div>
	<div class="webpo-hero-side">
		<span class="webpo-badge" data-job-state><?php esc_html_e( 'Idle', 'webp-optimizer' ); ?></span>
		<div class="webpo-hero-saved">
			<span class="webpo-hero-saved-label"><?php esc_html_e( 'Storage saved', 'webp-optimizer' ); ?></span>
			<span class="webpo-hero-saved-value" data-stat="saved">0 B</span>
			<span class="webpo-hero-saved-sub" data-stat="saved_percent_label"></span>
		</div>
		<div class="webpo-actions webpo-hero-actions">
			<button type="button" class="button button-primary" data-action="start"><?php esc_html_e( 'Start conversion', 'webp-optimizer' ); ?></button>
			<button type="button" class="button" data-action="pause"><?php esc_html_e( 'Pause', 'webp-optimizer' ); ?></button>
			<button type="button" class="button" data-action="resume"><?php esc_html_e( 'Resume', 'webp-optimizer' ); ?></button>
			<button type="button" class="button-link webpo-link-danger" data-action="stop"><?php esc_html_e( 'Cancel job', 'webp-optimizer' ); ?></button>
		</div>
	</div>
</section>

<div class="webpo-grid webpo-cards">
	<?php foreach ( $webpo_status_cards as $webpo_key => $webpo_card ) : ?>
		<?php if ( $webpo_card['listable'] ) : ?>
			<button type="button" class="webpo-card webpo-card-<?php echo esc_attr( $webpo_key ); ?> webpo-card-action" data-list-status="<?php echo esc_attr( $webpo_key ); ?>">
				<span class="webpo-card-label"><?php echo esc_html( $webpo_card['label'] ); ?></span>
				<span class="webpo-card-value" data-stat="<?php echo esc_attr( $webpo_key ); ?>">0</span>
				<span class="webpo-card-hint"><?php echo esc_html( $webpo_card['hint'] ); ?></span>
			</button>
		<?php else : ?>
			<div class="webpo-card webpo-card-<?php echo esc_attr( $webpo_key ); ?>">
				<span class="webpo-card-label"><?php echo esc_html( $webpo_card['label'] ); ?></span>
				<span class="webpo-card-value" data-stat="<?php echo esc_attr( $webpo_key ); ?>">0</span>
				<span class="webpo-card-hint"><?php echo esc_html( $webpo_card['hint'] ); ?></span>
			</div>
		<?php endif; ?>
	<?php endforeach; ?>
</div>

<section class="webpo-panel webpo-size-compare" aria-labelledby="webpo-size-title">
	<div class="webpo-panel-head">
		<h2 id="webpo-size-title"><?php esc_html_e( 'Size before and after', 'webp-optimizer' ); ?></h2>
	</div>
	<p class="description"><?php esc_html_e( 'Total size of converted images: original files versus their WebP versions (originals are kept on disk).', 'webp-optimizer' ); ?></p>
	<div class="webpo-size-grid">
		<div class="webpo-size-box webpo-size-before">
			<span class="webpo-size-label"><?php esc_html_e( 'Before (original)', 'webp-optimizer' ); ?></span>
			<span class="webpo-size-value" data-stat="original_size">0 B</span>
		</div>
		<div class="webpo-size-arrow" aria-hidden="true">→</div>
		<div class="webpo-size-box webpo-size-after">
			<span class="webpo-size-label"><?php esc_html_e( 'After (WebP)', 'webp-optimizer' ); ?></span>
			<span class="webpo-size-value" data-stat="webp_size">0 B</span>
		</div>
		<div class="webpo-size-box webpo-size-diff">
			<span class="webpo-size-label"><?php esc_html_e( 'Difference', 'webp-optimizer' ); ?></span>
			<span class="webpo-size-value" data-stat="saved">0 B</span>
			<span class="webpo-size-sub" data-stat="saved_percent_label"></span>
		</div>
	</div>
	<div class="webpo-size-bar" role="img" aria-label="<?php esc_attr_e( 'Relative size of WebP versus original', 'webp-optimizer' ); ?>">
		<div class="webpo-size-bar-fill" data-size-bar></div>
	</div>
	<p class="webpo-muted" data-stat="saved_detail"></p>
</section>

<section class="webpo-panel webpo-file-browser" aria-labelledby="webpo-files-title" data-file-browser>
	<div class="webpo-panel-head">
		<div>
			<h2 id="webpo-files-title"><?php esc_html_e( 'Image lists', 'webp-optimizer' ); ?></h2>
			<p class="description webpo-inline-desc"><?php esc_html_e( 'Browse pending, failed, skipped or excluded images. Click a status card above to jump here.', 'webp-optimizer' ); ?></p>
		</div>
		<button type="button" class="button button-secondary" data-list-refresh><?php esc_html_e( 'Refresh', 'webp-optimizer' ); ?></button>
	</div>

	<div class="webpo-seg" role="tablist" aria-label="<?php esc_attr_e( 'Image status', 'webp-optimizer' ); ?>">
		<button type="button" class="webpo-seg-btn is-active" role="tab" aria-selected="true" data-list-tab="pending"><?php esc_html_e( 'Pending', 'webp-optimizer' ); ?> <span data-stat="pending">0</span></button>
		<button type="button" class="webpo-seg-btn" role="tab" aria-selected="false" data-list-tab="failed"><?php esc_html_e( 'Failed', 'webp-optimizer' ); ?> <span data-stat="failed">0</span></button>
		<button type="button" class="webpo-seg-btn" role="tab" aria-selected="false" data-list-tab="skipped"><?php esc_html_e( 'Skipped', 'webp-optimizer' ); ?> <span data-stat="skipped">0</span></button>
		<button type="button" class="webpo-seg-btn" role="tab" aria-selected="false" data-list-tab="excluded"><?php esc_html_e( 'Excluded', 'webp-optimizer' ); ?> <span data-stat="excluded">0</span></button>
		<button type="button" class="webpo-seg-btn" role="tab" aria-selected="false" data-list-tab="converted"><?php esc_html_e( 'Converted', 'webp-optimizer' ); ?> <span data-stat="converted">0</span></button>
	</div>

	<div class="webpo-list-meta">
		<span data-list-summary></span>
		<span class="webpo-list-pager" data-list-pager hidden>
			<button type="button" class="button button-small" data-list-page="prev"><?php esc_html_e( 'Previous', 'webp-optimizer' ); ?></button>
			<span data-list-page-label></span>
			<button type="button" class="button button-small" data-list-page="next"><?php esc_html_e( 'Next', 'webp-optimizer' ); ?></button>
		</span>
	</div>

	<div class="webpo-list-body" data-list-body>
		<p class="webpo-muted"><?php esc_html_e( 'Select a status to load the list.', 'webp-optimizer' ); ?></p>
	</div>
</section>

<section class="webpo-panel webpo-delivery">
	<div class="webpo-panel-head">
		<h2><?php esc_html_e( 'Delivery status', 'webp-optimizer' ); ?></h2>
	</div>
	<div class="webpo-chips">
		<span class="webpo-chip <?php echo $engine ? 'is-on' : 'is-off'; ?>">
			<span class="webpo-dot <?php echo $engine ? 'is-ok' : 'is-error'; ?>"></span>
			<?php esc_html_e( 'Image engine:', 'webp-optimizer' ); ?>
			<strong><?php echo esc_html( $engine ? $engine->name() : __( 'none', 'webp-optimizer' ) ); ?></strong>
		</span>
		<span class="webpo-chip <?php echo $settings['auto_convert'] ? 'is-on' : 'is-off'; ?>">
			<span class="webpo-dot <?php echo $settings['auto_convert'] ? 'is-ok' : 'is-off'; ?>"></span>
			<?php esc_html_e( 'Automatic conversion of new uploads', 'webp-optimizer' ); ?>
		</span>
		<span class="webpo-chip <?php echo $settings['url_replacement'] ? 'is-on' : 'is-off'; ?>">
			<span class="webpo-dot <?php echo $settings['url_replacement'] ? 'is-ok' : 'is-off'; ?>"></span>
			<?php esc_html_e( 'WordPress image URL replacement', 'webp-optimizer' ); ?>
		</span>
		<span class="webpo-chip <?php echo $settings['responsive'] ? 'is-on' : 'is-off'; ?>">
			<span class="webpo-dot <?php echo $settings['responsive'] ? 'is-ok' : 'is-off'; ?>"></span>
			<?php esc_html_e( 'Responsive srcset optimization', 'webp-optimizer' ); ?>
		</span>
		<span class="webpo-chip <?php echo $settings['html_optimization'] ? 'is-on' : 'is-off'; ?>">
			<span class="webpo-dot <?php echo $settings['html_optimization'] ? 'is-ok' : 'is-off'; ?>"></span>
			<?php esc_html_e( 'HTML optimization (lazy-load attributes, hard-coded images)', 'webp-optimizer' ); ?>
		</span>
		<span class="webpo-chip <?php echo $settings['css_optimization'] ? 'is-on' : 'is-off'; ?>">
			<span class="webpo-dot <?php echo $settings['css_optimization'] ? 'is-ok' : 'is-off'; ?>"></span>
			<?php esc_html_e( 'CSS background images', 'webp-optimizer' ); ?>
			<?php echo $settings['css_files'] ? ' ' . esc_html__( '(including local stylesheet files)', 'webp-optimizer' ) : ''; ?>
		</span>
	</div>
	<p class="description"><?php esc_html_e( 'WebP URLs are only sent to browsers that support WebP, and only for images whose WebP file exists. All other visitors receive the original JPEG/PNG files, which are never modified.', 'webp-optimizer' ); ?></p>
</section>
