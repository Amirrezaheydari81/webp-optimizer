<?php
/**
 * Dashboard wrapper.
 *
 * @package WebPOptimizer
 *
 * @var array                              $tabs      Tabs.
 * @var string                             $tab       Current tab.
 * @var array                              $settings  Settings.
 * @var \WebPOptimizer\Engine_Interface|null $engine  Engine.
 * @var string[]                           $conflicts Conflicting plugins.
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap webpo-wrap">
	<h1 class="webpo-title">
		<span class="dashicons dashicons-format-image" aria-hidden="true"></span>
		<?php esc_html_e( 'WebP Optimizer', 'webp-optimizer' ); ?>
		<span class="webpo-version"><?php echo esc_html( WEBPO_VERSION ); ?></span>
	</h1>

	<?php if ( ! $engine ) : ?>
		<div class="notice notice-error"><p><?php esc_html_e( 'No image engine with WebP support is available. Ask your host to enable the Imagick or GD PHP extension with WebP support.', 'webp-optimizer' ); ?></p></div>
	<?php endif; ?>

	<?php if ( $conflicts ) : ?>
		<div class="notice notice-warning">
			<p>
				<?php
				printf(
					/* translators: %s: plugin names */
					esc_html__( 'Other image optimizers are active: %s. WebP Optimizer uses its own file names and works alongside them, but disabling their WebP conversion avoids duplicate CPU work and disk usage.', 'webp-optimizer' ),
					'<strong>' . esc_html( implode( ', ', $conflicts ) ) . '</strong>'
				);
				?>
			</p>
		</div>
	<?php endif; ?>

	<?php settings_errors(); ?>

	<nav class="nav-tab-wrapper webpo-tabs" aria-label="<?php esc_attr_e( 'WebP Optimizer sections', 'webp-optimizer' ); ?>">
		<?php foreach ( $tabs as $slug => $label ) : ?>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . \WebPOptimizer\Admin::SLUG . '&tab=' . $slug ) ); ?>" class="nav-tab <?php echo $tab === $slug ? 'nav-tab-active' : ''; ?>"<?php echo $tab === $slug ? ' aria-current="page"' : ''; ?>>
				<?php echo esc_html( $label ); ?>
			</a>
		<?php endforeach; ?>
	</nav>

	<div class="webpo-notice" role="status" aria-live="polite" hidden></div>

	<?php require WEBPO_DIR . 'admin/views/' . $tab . '.php'; ?>

	<p class="webpo-credit">
		<?php
		printf(
			/* translators: %s: author name linked to GitHub */
			esc_html__( 'Developed by %s', 'webp-optimizer' ),
			'<a href="https://github.com/Amirrezaheydari81/" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Amirreza Heydari', 'webp-optimizer' ) . '</a>'
		);
		?>
	</p>
</div>
