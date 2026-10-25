<?php
/**
 * Automatic conversion of new uploads and cleanup on deletion.
 *
 * @package WebPOptimizer
 */

namespace WebPOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks into attachment metadata updates (uploads, image edits, thumbnail regeneration
 * by WordPress or WooCommerce) and queues the files. Conversion happens at the end of
 * admin/REST upload requests or in WP-Cron, never during frontend page rendering.
 */
final class Upload_Handler {

	/**
	 * Processor.
	 *
	 * @var Batch_Processor
	 */
	private $processor;

	/**
	 * Repository.
	 *
	 * @var Repository
	 */
	private $repository;

	/**
	 * Attachment IDs queued during this request.
	 *
	 * @var array<int,bool>
	 */
	private $queued = array();

	/**
	 * Constructor.
	 *
	 * @param Batch_Processor $processor  Processor.
	 * @param Repository      $repository Repository.
	 */
	public function __construct( Batch_Processor $processor, Repository $repository ) {
		$this->processor  = $processor;
		$this->repository = $repository;
	}

	/**
	 * Registers hooks.
	 */
	public function register() {
		if ( Settings::value( 'auto_convert' ) ) {
			add_filter( 'wp_generate_attachment_metadata', array( $this, 'on_metadata' ), 99, 2 );
			add_filter( 'wp_update_attachment_metadata', array( $this, 'on_metadata' ), 99, 2 );
			add_action( 'shutdown', array( $this, 'on_shutdown' ), 5 );
		}

		add_filter( 'wp_delete_file', array( $this, 'on_delete_file' ), 10 );
	}

	/**
	 * Queues an attachment whenever its metadata (sizes) changes.
	 *
	 * @param mixed $meta          Metadata.
	 * @param int   $attachment_id Attachment ID.
	 * @return mixed Unchanged metadata.
	 */
	public function on_metadata( $meta, $attachment_id ) {
		$attachment_id = (int) $attachment_id;

		if ( ! $attachment_id || ! is_array( $meta ) || empty( $meta['file'] ) ) {
			return $meta;
		}
		if ( ! in_array( get_post_mime_type( $attachment_id ), Media_Scanner::MIME_TYPES, true ) ) {
			return $meta;
		}

		$this->queued[ $attachment_id ] = true;
		$this->processor->enqueue_attachment( $attachment_id, $meta );

		return $meta;
	}

	/**
	 * Converts this request's uploads right away in admin/REST/CLI contexts, otherwise
	 * hands them to WP-Cron.
	 */
	public function on_shutdown() {
		if ( ! $this->queued ) {
			return;
		}

		if ( $this->may_convert_now() ) {
			if ( function_exists( 'fastcgi_finish_request' ) && ! headers_sent() ) {
				fastcgi_finish_request();
			}
			$this->processor->process_upload_queue( Batch_Processor::time_budget( 20 ) );
		}

		if ( $this->processor->queue() ) {
			$this->processor->schedule_upload_processing( 10 );
		}
	}

	/**
	 * Removes the WebP sibling and status row when WordPress deletes an image file.
	 *
	 * @param string $file Absolute path being deleted.
	 * @return string Unchanged path.
	 */
	public function on_delete_file( $file ) {
		if ( ! is_string( $file ) || ! Paths::is_supported( $file ) ) {
			return $file;
		}

		$relative = Paths::to_relative( $file );
		if ( null === $relative ) {
			return $file;
		}

		$absolute = (string) Paths::to_absolute( $relative );
		$webp     = Paths::webp_path( $absolute );
		if ( is_file( $webp ) ) {
			@unlink( $webp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Our own generated sibling.
			Cache::bump(); // Stylesheet copies may reference the removed WebP.
		}

		Cache::forget( $absolute );
		$this->repository->delete_by_path( $relative );

		return $file;
	}

	/**
	 * Whether synchronous conversion is acceptable for this request.
	 *
	 * @return bool
	 */
	private function may_convert_now() {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return true;
		}
		if ( wp_doing_cron() ) {
			return true;
		}
		if ( Context::is_frontend() ) {
			return false;
		}
		return is_admin() || Context::is_rest_request();
	}
}
