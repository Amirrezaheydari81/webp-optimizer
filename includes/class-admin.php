<?php
/**
 * Admin dashboard, settings registration and Media Library integration.
 *
 * @package WebPOptimizer
 */

namespace WebPOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Admin UI.
 */
final class Admin {

	const SLUG           = 'webp-optimizer';
	const SETTINGS_GROUP = 'webpo_settings_group';

	/**
	 * Repository.
	 *
	 * @var Repository
	 */
	private $repository;

	/**
	 * Processor.
	 *
	 * @var Batch_Processor
	 */
	private $processor;

	/**
	 * AJAX handler (initial payload).
	 *
	 * @var Ajax_Handler
	 */
	private $ajax;

	/**
	 * Media list summaries for the current screen.
	 *
	 * @var array|null
	 */
	private $summaries = null;

	/**
	 * Constructor.
	 *
	 * @param Repository      $repository Repository.
	 * @param Batch_Processor $processor  Processor.
	 * @param Ajax_Handler    $ajax       AJAX handler.
	 */
	public function __construct( Repository $repository, Batch_Processor $processor, Ajax_Handler $ajax ) {
		$this->repository = $repository;
		$this->processor  = $processor;
		$this->ajax       = $ajax;
	}

	/**
	 * Registers hooks.
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'update_option_' . Settings::OPTION, array( $this, 'on_settings_updated' ), 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( WEBPO_FILE ), array( $this, 'action_links' ) );
		add_filter( 'manage_media_columns', array( $this, 'media_column' ) );
		add_action( 'manage_media_custom_column', array( $this, 'media_column_content' ), 10, 2 );
		add_filter( 'attachment_fields_to_edit', array( $this, 'attachment_field' ), 10, 2 );
	}

	/**
	 * Adds the menu page.
	 */
	public function menu() {
		add_menu_page(
			__( 'WebP Optimizer', 'webp-optimizer' ),
			__( 'WebP Optimizer', 'webp-optimizer' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render' ),
			'dashicons-format-image',
			81
		);
	}

	/**
	 * Registers the settings option.
	 */
	public function register_settings() {
		register_setting(
			self::SETTINGS_GROUP,
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( Settings::class, 'sanitize' ),
				'default'           => Settings::defaults(),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Applies side effects of changed settings.
	 *
	 * @param mixed $old_value Old value.
	 * @param mixed $new_value New value.
	 */
	public function on_settings_updated( $old_value, $new_value ) {
		Settings::flush();
		Paths::reset();
		Paths::rebuild_excluded_paths();
		$this->repository->apply_exclusions();
		Htaccess::sync();
		Cache::clear_all();

		if ( ! Settings::value( 'background_processing' ) ) {
			wp_clear_scheduled_hook( Batch_Processor::CRON_HOOK );
		} elseif ( $this->processor->is_active() ) {
			$this->processor->ensure_cron();
		}

		$old_quality = is_array( $old_value ) && isset( $old_value['quality'] ) ? (int) $old_value['quality'] : 0;
		if ( is_array( $new_value ) && $old_quality && $old_quality !== (int) $new_value['quality'] ) {
			Logger::info( sprintf( 'Quality changed from %d to %d. Existing WebP files keep their quality; new conversions use the new value.', $old_quality, (int) $new_value['quality'] ) );
		}
	}

	/**
	 * Enqueues assets on the plugin page.
	 *
	 * @param string $hook Screen hook.
	 */
	public function assets( $hook ) {
		if ( 'toplevel_page_' . self::SLUG !== $hook ) {
			return;
		}

		wp_enqueue_style( 'webpo-admin', WEBPO_URL . 'admin/css/admin.css', array(), WEBPO_VERSION );
		wp_enqueue_script( 'webpo-admin', WEBPO_URL . 'admin/js/admin.js', array(), WEBPO_VERSION, true );
		wp_localize_script(
			'webpo-admin',
			'webpoAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( Ajax_Handler::NONCE ),
				'initial' => $this->ajax->payload(),
				'i18n'    => array(
					'idle'            => __( 'Idle', 'webp-optimizer' ),
					'scanning'        => __( 'Scanning media library…', 'webp-optimizer' ),
					'converting'      => __( 'Converting images…', 'webp-optimizer' ),
					'verifying'       => __( 'Checking existing WebP files…', 'webp-optimizer' ),
					'deleting'        => __( 'Deleting WebP files…', 'webp-optimizer' ),
					'deleteSummary'   => __( '%1$s of %2$s checked, %3$s WebP files deleted', 'webp-optimizer' ),
					'confirmDelete'   => __( 'Delete ALL WebP files created by this plugin? Original images stay untouched and the site will serve them instead. You can convert again later.', 'webp-optimizer' ),
					'sizeCompareDetail' => __( 'Before: %1$s → After: %2$s — saved %3$s (%4$s%% smaller).', 'webp-optimizer' ),
					'sizeCompareEmpty'  => __( 'No converted images yet. Start conversion to see the size difference.', 'webp-optimizer' ),
					'listLoading'       => __( 'Loading list…', 'webp-optimizer' ),
					'listEmpty'         => __( 'No images in this status.', 'webp-optimizer' ),
					'listSummary'       => __( '%1$s — %2$s images', 'webp-optimizer' ),
					'listPage'          => __( 'Page %1$s of %2$s', 'webp-optimizer' ),
					'listStatuses'      => array(
						'pending'   => __( 'Pending', 'webp-optimizer' ),
						'failed'    => __( 'Failed', 'webp-optimizer' ),
						'skipped'   => __( 'Skipped', 'webp-optimizer' ),
						'excluded'  => __( 'Excluded', 'webp-optimizer' ),
						'converted' => __( 'Converted', 'webp-optimizer' ),
					),
					'columns'         => array(
						'file'     => __( 'File', 'webp-optimizer' ),
						'id'       => __( 'ID', 'webp-optimizer' ),
						'size'     => __( 'Size name', 'webp-optimizer' ),
						'original' => __( 'Original', 'webp-optimizer' ),
						'webp'     => __( 'WebP', 'webp-optimizer' ),
						'reason'   => __( 'Reason', 'webp-optimizer' ),
						'attempts' => __( 'Attempts', 'webp-optimizer' ),
						'updated'  => __( 'Updated (UTC)', 'webp-optimizer' ),
						'time'     => __( 'Time', 'webp-optimizer' ),
						'level'    => __( 'Level', 'webp-optimizer' ),
						'message'  => __( 'Message', 'webp-optimizer' ),
						'details'  => __( 'Details', 'webp-optimizer' ),
					),
					'paused'          => __( 'Paused', 'webp-optimizer' ),
					'busy'            => __( 'Another process is working (background task or another tab); waiting…', 'webp-optimizer' ),
					'networkError'    => __( 'Connection problem — retrying…', 'webp-optimizer' ),
					'stoppedOnErrors' => __( 'Stopped after repeated errors. The job is saved; click Resume to continue.', 'webp-optimizer' ),
					'scanPhaseAtt'    => __( 'Attachments: %1$s / %2$s', 'webp-optimizer' ),
					'scanPhaseDirs'   => __( 'Directories: %1$s / %2$s', 'webp-optimizer' ),
					'filesFound'      => __( '%s new files found', 'webp-optimizer' ),
					'runSummary'      => __( 'This run: %1$s processed, %2$s converted, %3$s failed, %4$s skipped', 'webp-optimizer' ),
					'verifySummary'   => __( '%1$s checked, %2$s missing', 'webp-optimizer' ),
					'queue'           => __( '%s new upload(s) waiting for automatic conversion', 'webp-optimizer' ),
					'lastScan'        => __( 'Last scan: %s', 'webp-optimizer' ),
					'never'           => __( 'never', 'webp-optimizer' ),
					'running'         => __( 'Running diagnostics (this performs real HTTP requests)…', 'webp-optimizer' ),
					'noFailures'      => __( 'No failed images.', 'webp-optimizer' ),
					'noLog'           => __( 'The log is empty.', 'webp-optimizer' ),
					'confirmStop'     => __( 'Cancel the current job? Progress is kept and can be continued with “Start conversion”.', 'webp-optimizer' ),
					'statusLabels'    => array(
						'ok'      => __( 'OK', 'webp-optimizer' ),
						'warning' => __( 'Warning', 'webp-optimizer' ),
						'error'   => __( 'Error', 'webp-optimizer' ),
						'info'    => __( 'Info', 'webp-optimizer' ),
					),
				),
			)
		);
	}

	/**
	 * Renders the dashboard.
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'webp-optimizer' ) );
		}

		$tabs = array(
			'overview' => __( 'Overview', 'webp-optimizer' ),
			'settings' => __( 'Settings', 'webp-optimizer' ),
			'tools'    => __( 'Tools', 'webp-optimizer' ),
		);
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'overview';

		$settings  = Settings::get();
		$engine    = ( new Converter() )->engine();
		$conflicts = $this->active_conflicts();

		include WEBPO_DIR . 'admin/views/page.php';
	}

	/**
	 * Active plugins that also produce WebP files.
	 *
	 * @return string[]
	 */
	private function active_conflicts() {
		$active = (array) get_option( 'active_plugins', array() );
		$found  = array();
		foreach ( Diagnostics::OPTIMIZERS as $file => $name ) {
			if ( in_array( $file, $active, true ) ) {
				$found[] = $name;
			}
		}
		return $found;
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Dashboard', 'webp-optimizer' ) . '</a>' );
		return $links;
	}

	/**
	 * Adds the WebP column to the Media Library list view.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public function media_column( $columns ) {
		$columns['webpo'] = __( 'WebP', 'webp-optimizer' );
		return $columns;
	}

	/**
	 * Renders the WebP column.
	 *
	 * @param string $column        Column.
	 * @param int    $attachment_id Attachment ID.
	 */
	public function media_column_content( $column, $attachment_id ) {
		if ( 'webpo' !== $column ) {
			return;
		}

		if ( null === $this->summaries ) {
			global $wp_query;
			$ids             = ( $wp_query && ! empty( $wp_query->posts ) ) ? wp_list_pluck( $wp_query->posts, 'ID' ) : array( $attachment_id );
			$this->summaries = $this->repository->attachment_summaries( $ids );
		}

		echo wp_kses_post( $this->summary_html( (int) $attachment_id, isset( $this->summaries[ $attachment_id ] ) ? $this->summaries[ $attachment_id ] : null ) );
	}

	/**
	 * Read-only WebP status in the attachment details modal and edit screen.
	 *
	 * @param array    $fields Fields.
	 * @param \WP_Post $post   Attachment.
	 * @return array
	 */
	public function attachment_field( $fields, $post ) {
		if ( ! $post || ! in_array( get_post_mime_type( $post ), Media_Scanner::MIME_TYPES, true ) ) {
			return $fields;
		}

		$summary = $this->repository->attachment_summaries( array( $post->ID ) );

		$fields['webpo_status'] = array(
			'label'         => __( 'WebP', 'webp-optimizer' ),
			'input'         => 'html',
			'html'          => $this->summary_html( (int) $post->ID, isset( $summary[ $post->ID ] ) ? $summary[ $post->ID ] : null ),
			'show_in_edit'  => true,
			'show_in_modal' => true,
		);

		return $fields;
	}

	/**
	 * Status HTML for an attachment.
	 *
	 * @param int        $attachment_id Attachment ID.
	 * @param array|null $summary       Summary.
	 * @return string
	 */
	private function summary_html( $attachment_id, $summary ) {
		if ( ! in_array( get_post_mime_type( $attachment_id ), Media_Scanner::MIME_TYPES, true ) ) {
			return '<span class="webpo-muted">—</span>';
		}
		if ( ! $summary ) {
			return '<span class="webpo-muted">' . esc_html__( 'Not scanned', 'webp-optimizer' ) . '</span>';
		}

		$parts = array(
			sprintf(
				/* translators: 1: converted files, 2: total files */
				esc_html__( '%1$d / %2$d sizes', 'webp-optimizer' ),
				$summary['converted'],
				$summary['total'] - $summary['excluded']
			),
		);

		if ( $summary['original_bytes'] > 0 ) {
			$saved   = $summary['original_bytes'] - $summary['webp_bytes'];
			$parts[] = sprintf(
				/* translators: %s: percentage */
				esc_html__( '%s%% smaller', 'webp-optimizer' ),
				esc_html( number_format_i18n( $saved / $summary['original_bytes'] * 100, 0 ) )
			);
		}
		if ( $summary['failed'] ) {
			/* translators: %d: count */
			$parts[] = '<span style="color:#b32d2e">' . sprintf( esc_html__( '%d failed', 'webp-optimizer' ), $summary['failed'] ) . '</span>';
		}
		if ( $summary['excluded'] ) {
			$parts[] = esc_html__( 'excluded', 'webp-optimizer' );
		}

		return implode( '<br>', $parts );
	}
}
