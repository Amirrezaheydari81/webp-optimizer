<?php
/**
 * Admin AJAX endpoints.
 *
 * @package WebPOptimizer
 */

namespace WebPOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Every endpoint checks the nonce and the manage_options capability.
 */
final class Ajax_Handler {

	const NONCE = 'webpo_admin';

	const ACTIONS = array(
		'status',
		'scan',
		'start',
		'pause',
		'resume',
		'stop',
		'run',
		'retry',
		'regenerate',
		'delete_all',
		'clear_cache',
		'diagnostics',
		'failures',
		'list_files',
		'log',
		'clear_log',
	);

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
	 * Diagnostics.
	 *
	 * @var Diagnostics
	 */
	private $diagnostics;

	/**
	 * Constructor.
	 *
	 * @param Batch_Processor $processor   Processor.
	 * @param Repository      $repository  Repository.
	 * @param Diagnostics     $diagnostics Diagnostics.
	 */
	public function __construct( Batch_Processor $processor, Repository $repository, Diagnostics $diagnostics ) {
		$this->processor   = $processor;
		$this->repository  = $repository;
		$this->diagnostics = $diagnostics;
	}

	/**
	 * Registers wp_ajax_* hooks (logged-in only).
	 */
	public function register() {
		foreach ( self::ACTIONS as $action ) {
			add_action( 'wp_ajax_webpo_' . $action, array( $this, 'dispatch' ) );
		}
	}

	/**
	 * Routes the request after security checks.
	 */
	public function dispatch() {
		check_ajax_referer( self::NONCE, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'webp-optimizer' ) ), 403 );
		}

		$action = substr( current_action(), strlen( 'wp_ajax_webpo_' ) );
		if ( ! in_array( $action, self::ACTIONS, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown action.', 'webp-optimizer' ) ), 400 );
		}

		try {
			$data = call_user_func( array( $this, 'action_' . $action ) );
		} catch ( \Throwable $e ) {
			Logger::error( 'Admin action failed.', array( 'action' => $action, 'error' => $e->getMessage() ) );
			wp_send_json_error( array( 'message' => __( 'The action failed. See the log on the Tools tab.', 'webp-optimizer' ) ), 500 );
		}

		wp_send_json_success( $data );
	}

	/**
	 * Status payload shared by most actions.
	 *
	 * @param array|null $job  Job.
	 * @param bool       $busy Another request holds the lock.
	 * @return array
	 */
	public function payload( $job = null, $busy = false ) {
		$job   = null === $job ? $this->processor->job() : $job;
		$scan  = is_array( $job['scan'] ) ? $job['scan'] : array();
		$queue = $this->processor->queue();

		return array(
			'job'   => array(
				'state'       => $job['state'],
				'resumeState' => $job['resume_state'],
				'active'      => $this->processor->is_active( $job ),
				'thenConvert' => (bool) $job['then_convert'],
				'scan'        => $scan ? array(
					'phase'            => $scan['phase'],
					'attachmentsDone'  => (int) $scan['attachments_done'],
					'attachmentsTotal' => (int) $scan['attachments_total'],
					'dirIndex'         => (int) $scan['dir_index'],
					'dirsTotal'        => isset( $scan['dirs_total'] ) ? (int) $scan['dirs_total'] : 0,
					'filesFound'       => (int) $scan['files_found'],
				) : null,
				'verify'      => $job['verify'],
				'purge'       => $job['purge'],
				'run'         => $job['run'],
				'startedAt'   => (int) $job['started_at'],
				'updatedAt'   => (int) $job['updated_at'],
				'finishedAt'  => (int) $job['finished_at'],
				'scannedAt'   => (int) $job['scanned_at'],
			),
			'stats' => $this->repository->stats(),
			'queue' => count( $queue ),
			'busy'  => (bool) $busy,
		);
	}

	/**
	 * Status.
	 *
	 * @return array
	 */
	private function action_status() {
		return $this->payload();
	}

	/**
	 * Starts a scan.
	 *
	 * @return array
	 */
	private function action_scan() {
		return $this->payload( $this->processor->start_scan( false ) );
	}

	/**
	 * Starts conversion.
	 *
	 * @return array
	 */
	private function action_start() {
		return $this->payload( $this->processor->start_conversion() );
	}

	/**
	 * Pauses.
	 *
	 * @return array
	 */
	private function action_pause() {
		return $this->payload( $this->processor->pause() );
	}

	/**
	 * Resumes.
	 *
	 * @return array
	 */
	private function action_resume() {
		return $this->payload( $this->processor->resume() );
	}

	/**
	 * Cancels.
	 *
	 * @return array
	 */
	private function action_stop() {
		return $this->payload( $this->processor->stop() );
	}

	/**
	 * Runs one time-budgeted batch.
	 *
	 * @return array
	 */
	private function action_run() {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		wp_raise_memory_limit( 'image' );

		$result = $this->processor->run( Batch_Processor::time_budget( 8 ), true );
		return $this->payload( $result['job'], $result['busy'] );
	}

	/**
	 * Retries failed files.
	 *
	 * @return array
	 */
	private function action_retry() {
		$result            = $this->processor->retry_failed();
		$payload           = $this->payload( $result['job'] );
		$payload['notice'] = sprintf( /* translators: %d: count */ _n( '%d failed image queued for retry.', '%d failed images queued for retry.', $result['reset'], 'webp-optimizer' ), $result['reset'] );
		return $payload;
	}

	/**
	 * Verifies and regenerates missing WebP files.
	 *
	 * @return array
	 */
	private function action_regenerate() {
		return $this->payload( $this->processor->regenerate_missing() );
	}

	/**
	 * Deletes all generated WebP files in batches.
	 *
	 * @return array
	 */
	private function action_delete_all() {
		return $this->payload( $this->processor->delete_all_webp() );
	}

	/**
	 * Clears caches.
	 *
	 * @return array
	 */
	private function action_clear_cache() {
		Cache::clear_all();
		$payload           = $this->payload();
		$payload['notice'] = __( 'Plugin cache cleared and page caches purged.', 'webp-optimizer' );
		return $payload;
	}

	/**
	 * Runs diagnostics.
	 *
	 * @return array
	 */
	private function action_diagnostics() {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		return array(
			'checks' => $this->diagnostics->run(),
			'time'   => time(),
		);
	}

	/**
	 * Failed files.
	 *
	 * @return array
	 */
	private function action_failures() {
		$rows = array();
		foreach ( $this->repository->recent_failures( 100 ) as $row ) {
			$rows[] = array(
				'file'       => $row->rel_path,
				'attachment' => (int) $row->attachment_id,
				'message'    => Messages::translate( $row->message ),
				'attempts'   => (int) $row->attempts,
				'updated'    => $row->updated_at,
			);
		}
		return array( 'failures' => $rows );
	}

	/**
	 * Paginated list of files for a status (Overview browser).
	 *
	 * @return array
	 */
	private function action_list_files() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in dispatch().
		$status   = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : Repository::PENDING;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$page     = isset( $_POST['page'] ) ? absint( $_POST['page'] ) : 1;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$per_page = isset( $_POST['per_page'] ) ? absint( $_POST['per_page'] ) : 50;

		$result = $this->repository->list_by_status( $status, $page, $per_page );
		$rows   = array();

		foreach ( $result['rows'] as $row ) {
			$rows[] = array(
				'id'         => (int) $row->id,
				'file'       => $row->rel_path,
				'attachment' => (int) $row->attachment_id,
				'size'       => $row->size_name,
				'status'     => $row->status,
				'attempts'   => (int) $row->attempts,
				'original'   => (int) $row->original_size,
				'webp'       => (int) $row->webp_size,
				'message'    => Messages::translate( $row->message ),
				'updated'    => $row->updated_at,
				'editUrl'    => $row->attachment_id ? get_edit_post_link( (int) $row->attachment_id, 'raw' ) : '',
			);
		}

		return array(
			'status'  => $status,
			'rows'    => $rows,
			'total'   => $result['total'],
			'page'    => $result['page'],
			'perPage' => $result['per_page'],
			'pages'   => $result['pages'],
		);
	}

	/**
	 * Log entries.
	 *
	 * @return array
	 */
	private function action_log() {
		$entries = array();
		foreach ( Logger::entries( 100 ) as $entry ) {
			$entries[] = array(
				'time'    => wp_date( 'Y-m-d H:i:s', (int) $entry['time'] ),
				'level'   => Messages::level( $entry['level'] ),
				'message' => Messages::translate( $entry['message'] ),
				'context' => $entry['context'] ? wp_json_encode( $entry['context'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : '',
			);
		}
		return array( 'entries' => $entries );
	}

	/**
	 * Clears the log.
	 *
	 * @return array
	 */
	private function action_clear_log() {
		Logger::clear();
		return array( 'entries' => array() );
	}
}
