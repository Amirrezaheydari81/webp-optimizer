<?php
/**
 * Plugin bootstrap.
 *
 * @package WebPOptimizer
 */

namespace WebPOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Wires services to WordPress hooks.
 */
final class Plugin {

	/**
	 * Singleton.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Processor.
	 *
	 * @var Batch_Processor
	 */
	private $processor;

	/**
	 * Returns (and boots) the plugin.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->boot();
		}
		return self::$instance;
	}

	/**
	 * Processor accessor (CLI, tests).
	 *
	 * @return Batch_Processor
	 */
	public function processor() {
		return $this->processor;
	}

	/**
	 * Registers everything.
	 */
	private function boot() {
		Installer::maybe_upgrade();

		$repository      = new Repository();
		$converter       = new Converter();
		$scanner         = new Media_Scanner( $repository );
		$this->processor = new Batch_Processor( $repository, $scanner, $converter );
		$css             = new Css_Optimizer();
		$html            = new Html_Optimizer( $css );

		add_action( 'init', array( $this, 'load_textdomain' ), 0 );
		add_filter( 'cron_schedules', array( Batch_Processor::class, 'add_cron_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- Only scheduled while a job runs.
		add_action( Batch_Processor::CRON_HOOK, array( $this->processor, 'cron_tick' ) );
		add_action( Batch_Processor::UPLOAD_HOOK, array( $this->processor, 'cron_uploads' ) );
		add_action( 'switch_blog', array( Paths::class, 'reset' ) );

		( new Upload_Handler( $this->processor, $repository ) )->register();
		( new Image_Replacer( $repository, $html ) )->register();
		( new Integrations() )->register();
		$html->register();

		add_filter( 'litespeed_vary', array( $this, 'litespeed_vary' ) );
		add_filter( 'rest_post_dispatch', array( $this, 'rest_vary' ) );

		if ( is_admin() ) {
			$ajax = new Ajax_Handler( $this->processor, $repository, new Diagnostics( $repository, $converter ) );
			$ajax->register();
			( new Admin( $repository, $this->processor, $ajax ) )->register();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'webp-optimizer', new Cli( $this->processor, $repository ) );
		}
	}

	/**
	 * Loads translations.
	 */
	public function load_textdomain() {
		load_plugin_textdomain( 'webp-optimizer', false, dirname( plugin_basename( WEBPO_FILE ) ) . '/languages' );
	}

	/**
	 * Public REST responses that may contain WebP URLs (WooCommerce Store API) vary like pages do.
	 *
	 * @param mixed $response REST response.
	 * @return mixed
	 */
	public function rest_vary( $response ) {
		if ( $response instanceof \WP_REST_Response && Settings::value( 'url_replacement' ) && Context::is_frontend() ) {
			$response->header( 'Vary', implode( ', ', Browser_Support::vary_headers() ), false );
		}
		return $response;
	}

	/**
	 * LiteSpeed Cache: store a separate cache variant for WebP capable browsers.
	 * Non-WebP browsers keep the default variant, so they can never receive WebP markup.
	 *
	 * @param array $vary Vary values.
	 * @return array
	 */
	public function litespeed_vary( $vary ) {
		if ( is_array( $vary ) && Settings::delivery_enabled() && Context::is_frontend() && Browser_Support::supports_webp() ) {
			$vary['webpo_webp'] = 1;
		}
		return $vary;
	}
}
