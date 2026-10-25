<?php
/**
 * Job state machine, batch execution, locking, upload queue and WP-Cron continuation.
 *
 * @package WebPOptimizer
 */

namespace WebPOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * States: idle -> scanning -> converting -> idle, with paused/verifying in between.
 * Every unit of work runs inside a MySQL named lock so that two browser tabs, WP-Cron
 * and WP-CLI never process at the same time. The lock is released automatically if
 * PHP dies, which makes the job resumable after crashes.
 */
final class Batch_Processor {

	const JOB_OPTION    = 'webpo_job';
	const QUEUE_OPTION  = 'webpo_upload_queue';
	const CRON_HOOK     = 'webpo_cron_tick';
	const UPLOAD_HOOK   = 'webpo_process_uploads';
	const CRON_SCHEDULE = 'webpo_minutely';
	const MAX_ATTEMPTS  = 3;

	const STATE_IDLE       = 'idle';
	const STATE_SCANNING   = 'scanning';
	const STATE_CONVERTING = 'converting';
	const STATE_VERIFYING  = 'verifying';
	const STATE_DELETING   = 'deleting';
	const STATE_PAUSED     = 'paused';

	/**
	 * Repository.
	 *
	 * @var Repository
	 */
	private $repository;

	/**
	 * Scanner.
	 *
	 * @var Media_Scanner
	 */
	private $scanner;

	/**
	 * Converter.
	 *
	 * @var Converter
	 */
	private $converter;

	/**
	 * Whether this request holds the lock.
	 *
	 * @var bool
	 */
	private $locked = false;

	/**
	 * Constructor.
	 *
	 * @param Repository    $repository Repository.
	 * @param Media_Scanner $scanner    Scanner.
	 * @param Converter     $converter  Converter.
	 */
	public function __construct( Repository $repository, Media_Scanner $scanner, Converter $converter ) {
		$this->repository = $repository;
		$this->scanner    = $scanner;
		$this->converter  = $converter;
	}

	/**
	 * Default job structure.
	 *
	 * @return array
	 */
	public static function default_job() {
		return array(
			'state'        => self::STATE_IDLE,
			'resume_state' => '',
			'then_convert' => false,
			'scan'         => null,
			'verify'       => null,
			'purge'        => null,
			'run'          => array(
				'processed' => 0,
				'converted' => 0,
				'failed'    => 0,
				'skipped'   => 0,
			),
			'started_at'   => 0,
			'updated_at'   => 0,
			'finished_at'    => 0,
			'scanned_at'     => 0,
			'interactive_at' => 0,
		);
	}

	/**
	 * Current job, read directly from the database so that concurrent requests
	 * (pause clicks during a running batch) are always seen.
	 *
	 * @return array
	 */
	public function job() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::JOB_OPTION ) );
		$job = $raw ? maybe_unserialize( $raw ) : array();
		return array_merge( self::default_job(), is_array( $job ) ? $job : array() );
	}

	/**
	 * Whether a job state means work is in progress.
	 *
	 * @param array|null $job Job (null = current).
	 * @return bool
	 */
	public function is_active( $job = null ) {
		$job = null === $job ? $this->job() : $job;
		return in_array( $job['state'], array( self::STATE_SCANNING, self::STATE_CONVERTING, self::STATE_VERIFYING, self::STATE_DELETING ), true );
	}

	/**
	 * Starts a scan.
	 *
	 * @param bool $then_convert Continue with conversion after scanning.
	 * @return array Job.
	 */
	public function start_scan( $then_convert = false ) {
		$current = $this->job();
		if ( $this->is_active( $current ) ) {
			return $current;
		}

		$job                 = self::default_job();
		$job['state']        = self::STATE_SCANNING;
		$job['then_convert'] = (bool) $then_convert;
		$job['scan']         = $this->scanner->initial_state();
		$job['started_at']   = time();
		$job['scanned_at']   = $current['scanned_at'];
		$this->save( $job );
		$this->ensure_cron();

		Logger::info( 'Media scan started.' );
		return $job;
	}

	/**
	 * Starts converting pending files (scans first if nothing was scanned yet).
	 *
	 * @return array Job.
	 */
	public function start_conversion() {
		$job = $this->job();
		if ( $this->is_active( $job ) ) {
			return $job;
		}

		if ( ! $this->repository->has_rows() ) {
			return $this->start_scan( true );
		}

		$job['state']        = self::STATE_CONVERTING;
		$job['resume_state'] = '';
		$job['run']          = self::default_job()['run'];
		$job['started_at']   = time();
		$job['finished_at']  = 0;
		$this->save( $job );
		$this->ensure_cron();

		Logger::info( 'Conversion started.' );
		return $job;
	}

	/**
	 * Pauses the active job.
	 *
	 * @return array Job.
	 */
	public function pause() {
		$job = $this->job();
		if ( $this->is_active( $job ) ) {
			$job['resume_state'] = $job['state'];
			$job['state']        = self::STATE_PAUSED;
			$this->save( $job );
			Logger::info( 'Job paused.' );
		}
		return $job;
	}

	/**
	 * Resumes a paused job.
	 *
	 * @return array Job.
	 */
	public function resume() {
		$job = $this->job();
		if ( self::STATE_PAUSED === $job['state'] ) {
			$job['state']        = $job['resume_state'] ? $job['resume_state'] : self::STATE_CONVERTING;
			$job['resume_state'] = '';
			$this->save( $job );
			$this->ensure_cron();
			Logger::info( 'Job resumed.' );
		}
		return $job;
	}

	/**
	 * Cancels the current job. Converted files and statuses are kept.
	 *
	 * @return array Job.
	 */
	public function stop() {
		$job                 = $this->job();
		$job['state']        = self::STATE_IDLE;
		$job['resume_state'] = '';
		$job['finished_at']  = time();
		$this->save( $job );
		wp_clear_scheduled_hook( self::CRON_HOOK );
		return $job;
	}

	/**
	 * Re-queues failed files and starts converting.
	 *
	 * @return array{job:array,reset:int}
	 */
	public function retry_failed() {
		$reset = $this->repository->reset_failed();
		Logger::info( sprintf( '%d failed file(s) queued for retry.', $reset ) );

		$job = $this->job();
		if ( ! $this->is_active( $job ) ) {
			$job = $this->start_conversion();
		}

		return array(
			'job'   => $job,
			'reset' => $reset,
		);
	}

	/**
	 * Verifies that every converted file still has a fresh WebP, then converts what is missing.
	 *
	 * @return array Job.
	 */
	public function regenerate_missing() {
		$job = $this->job();
		if ( $this->is_active( $job ) ) {
			return $job;
		}

		$job['state']        = self::STATE_VERIFYING;
		$job['resume_state'] = '';
		$job['then_convert'] = true;
		$job['verify']       = array(
			'cursor'  => 0,
			'checked' => 0,
			'missing' => 0,
			'removed' => 0,
		);
		$job['run']          = self::default_job()['run'];
		$job['started_at']   = time();
		$job['finished_at']  = 0;
		$this->save( $job );
		$this->ensure_cron();

		Logger::info( 'Verification of existing WebP files started.' );
		return $job;
	}

	/**
	 * Deletes every WebP file generated by the plugin (originals stay untouched) and
	 * resets the statuses so the images can be converted again later.
	 *
	 * @return array Job.
	 */
	public function delete_all_webp() {
		$job = $this->job();
		if ( $this->is_active( $job ) ) {
			return $job;
		}

		$job['state']        = self::STATE_DELETING;
		$job['resume_state'] = '';
		$job['purge']        = array(
			'cursor'  => 0,
			'checked' => 0,
			'deleted' => 0,
			'total'   => $this->repository->stats()['total'],
		);
		$job['started_at']   = time();
		$job['finished_at']  = 0;
		$this->save( $job );
		$this->ensure_cron();

		Logger::info( 'Deletion of generated WebP files started.' );
		return $job;
	}

	/**
	 * Executes job work for up to $budget seconds.
	 *
	 * @param float $budget      Seconds.
	 * @param bool  $interactive Called by the dashboard (WP-Cron then stays out of the way).
	 * @return array{busy:bool,job:array,processed:int}
	 */
	public function run( $budget, $interactive = false ) {
		$deadline = microtime( true ) + max( 1.0, (float) $budget );

		if ( ! $this->lock() ) {
			return array(
				'busy'      => true,
				'job'       => $this->job(),
				'processed' => 0,
			);
		}

		$processed = 0;

		try {
			$job = $this->job();

			while ( $this->is_active( $job ) && microtime( true ) < $deadline ) {
				switch ( $job['state'] ) {
					case self::STATE_SCANNING:
						if ( $this->scanner->step( $job['scan'], $deadline ) ) {
							$job['scanned_at'] = time();
							$job['scan']['dirs'] = array();
							Logger::info( sprintf( 'Media scan finished: %d new file(s) registered.', (int) $job['scan']['files_found'] ) );
							if ( $job['then_convert'] ) {
								$job['state'] = self::STATE_CONVERTING;
							} else {
								$job['state']       = self::STATE_IDLE;
								$job['finished_at'] = time();
							}
						}
						break;

					case self::STATE_VERIFYING:
						if ( $this->verify_step( $job, $deadline ) ) {
							Logger::info( sprintf( 'Verification finished: %d missing WebP file(s) queued.', (int) $job['verify']['missing'] ) );
							$job['state'] = self::STATE_CONVERTING;
						}
						break;

					case self::STATE_DELETING:
						if ( $this->delete_step( $job, $deadline ) ) {
							$job['state']       = self::STATE_IDLE;
							$job['finished_at'] = time();
							Css_Optimizer::clear_cache();
							Cache::bump();
							Cache::purge_page_caches();
							Logger::info( sprintf( 'Deletion finished: %d WebP file(s) deleted.', (int) $job['purge']['deleted'] ) );
						}
						break;

					case self::STATE_CONVERTING:
						$count      = $this->convert_step( $job, $deadline );
						$processed += $count;
						if ( 0 === $count && 0 === $this->repository->count_status( Repository::PENDING ) ) {
							$job['state']       = self::STATE_IDLE;
							$job['finished_at'] = time();
							Cache::bump(); // Regenerate stylesheet copies with the new WebP files.
							Logger::info( sprintf( 'Conversion finished: %d converted, %d failed, %d skipped.', $job['run']['converted'], $job['run']['failed'], $job['run']['skipped'] ) );
						}
						break;
				}

				$job = $this->merge_external_state( $job );
				if ( $this->memory_exhausted() ) {
					break;
				}
			}

			$job['updated_at'] = time();
			if ( $interactive ) {
				$job['interactive_at'] = time();
			}
			$job = $this->merge_external_state( $job );
			$this->save( $job );
		} finally {
			$this->unlock();
		}

		if ( ! $this->is_active( $job ) && ! $this->queue() ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}

		return array(
			'busy'      => false,
			'job'       => $job,
			'processed' => $processed,
		);
	}

	/**
	 * Registers an attachment's files and queues them for conversion (new uploads,
	 * edited images, regenerated thumbnails).
	 *
	 * @param int        $attachment_id Attachment ID.
	 * @param array|null $meta          Metadata.
	 */
	public function enqueue_attachment( $attachment_id, $meta = null ) {
		$rows = Media_Scanner::attachment_rows( $attachment_id, $meta );
		if ( ! $rows ) {
			return;
		}

		foreach ( $rows as $row ) {
			Cache::forget( (string) Paths::to_absolute( $row['rel'] ) );
		}
		$this->repository->upsert( $rows, 'requeue' );

		$queue                   = $this->queue();
		$queue[ $attachment_id ] = time();
		$this->save_queue( $queue );
	}

	/**
	 * Converts queued uploads until the budget is used up.
	 *
	 * @param float $budget Seconds.
	 * @return int Files processed.
	 */
	public function process_upload_queue( $budget ) {
		$queue = $this->queue();
		if ( ! $queue ) {
			return 0;
		}

		if ( ! $this->lock() ) {
			$this->schedule_upload_processing( 30 );
			return 0;
		}

		$deadline  = microtime( true ) + max( 1.0, (float) $budget );
		$processed = 0;
		$job       = $this->job();

		try {
			// Small slices keep each round cheap even when thousands of attachments are queued
			// (e.g. after a WooCommerce thumbnail regeneration).
			foreach ( array_chunk( array_map( 'intval', array_keys( $queue ) ), 25 ) as $ids ) {
				if ( microtime( true ) >= $deadline || $this->memory_exhausted() ) {
					break;
				}

				// Re-read final metadata: sizes may have been added after the first enqueue.
				foreach ( $ids as $id ) {
					$rows = Media_Scanner::attachment_rows( $id );
					if ( $rows ) {
						$this->repository->upsert( $rows, 'link' );
					}
				}

				do {
					$rows = $this->repository->pending_batch( (int) Settings::value( 'batch_size' ), $ids );
					foreach ( $rows as $row ) {
						if ( microtime( true ) >= $deadline || $this->memory_exhausted() ) {
							break 2;
						}
						$this->process_row( $row, $job );
						++$processed;
					}
				} while ( $rows && microtime( true ) < $deadline );

				if ( ! $this->repository->pending_batch( 1, $ids ) ) {
					$this->save_queue( array_diff_key( $this->queue(), array_flip( $ids ) ) );
				}
			}

			if ( $processed > 0 ) {
				Cache::bump();
			}
		} finally {
			$this->unlock();
		}

		if ( $this->queue() ) {
			$this->schedule_upload_processing( 30 );
		}

		return $processed;
	}

	/**
	 * Attachment IDs waiting for automatic conversion.
	 *
	 * @return array<int,int>
	 */
	public function queue() {
		wp_cache_delete( self::QUEUE_OPTION, 'options' );
		$queue = get_option( self::QUEUE_OPTION, array() );
		return is_array( $queue ) ? $queue : array();
	}

	/**
	 * Schedules a one-off background run for queued uploads.
	 *
	 * @param int $delay Seconds.
	 */
	public function schedule_upload_processing( $delay = 10 ) {
		if ( ! wp_next_scheduled( self::UPLOAD_HOOK ) ) {
			wp_schedule_single_event( time() + max( 1, (int) $delay ), self::UPLOAD_HOOK );
		}
	}

	/**
	 * Adds the per-minute schedule.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public static function add_cron_schedule( $schedules ) {
		$schedules[ self::CRON_SCHEDULE ] = array(
			'interval' => MINUTE_IN_SECONDS,
			'display'  => __( 'Every minute (WebP Optimizer)', 'webp-optimizer' ),
		);
		return $schedules;
	}

	/**
	 * Schedules background continuation while a job is active.
	 */
	public function ensure_cron() {
		if ( Settings::value( 'background_processing' ) && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::CRON_SCHEDULE, self::CRON_HOOK );
		}
	}

	/**
	 * WP-Cron tick: continues the bulk job in the background.
	 */
	public function cron_tick() {
		if ( ! Settings::value( 'background_processing' ) ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
			return;
		}

		$this->process_upload_queue( 10 );

		$job = $this->job();
		if ( $this->is_active( $job ) ) {
			// The dashboard is driving the job; avoid competing for the lock.
			if ( time() - (int) $job['interactive_at'] < 90 ) {
				return;
			}
			$this->run( self::cron_budget() );
		} elseif ( ! $this->queue() ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
	}

	/**
	 * Seconds of work per WP-Cron run. Kept short because some hosts do not perform
	 * WordPress' loopback cron spawn truly non-blocking.
	 *
	 * @return float
	 */
	public static function cron_budget() {
		/**
		 * Filters the seconds of conversion work per WP-Cron run.
		 *
		 * @param float $seconds Seconds.
		 */
		return self::time_budget( (float) apply_filters( 'webp_optimizer_cron_budget', 15.0 ) );
	}

	/**
	 * WP-Cron single event for uploads.
	 */
	public function cron_uploads() {
		$this->process_upload_queue( self::cron_budget() );
	}

	/**
	 * Safe time budget for the current request.
	 *
	 * @param float $preferred Preferred seconds.
	 * @return float
	 */
	public static function time_budget( $preferred ) {
		$max = (int) ini_get( 'max_execution_time' );
		if ( $max <= 0 ) {
			return (float) $preferred;
		}

		// Time already used by this request counts against the PHP limit.
		$elapsed   = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? microtime( true ) - (float) $_SERVER['REQUEST_TIME_FLOAT'] : 0.0;
		$available = $max * 0.6 - $elapsed;

		return max( 1.0, min( (float) $preferred, $available ) );
	}

	/**
	 * Converts the next pending rows.
	 *
	 * @param array $job      Job (counters updated).
	 * @param float $deadline Deadline.
	 * @return int Rows processed.
	 */
	private function convert_step( array &$job, $deadline ) {
		$rows = $this->repository->pending_batch( (int) Settings::value( 'batch_size' ) );
		$done = 0;

		foreach ( $rows as $row ) {
			if ( microtime( true ) >= $deadline || $this->memory_exhausted() ) {
				break;
			}
			$this->process_row( $row, $job );
			++$done;

			if ( self::STATE_CONVERTING !== $this->job()['state'] ) {
				break; // Paused or cancelled from another request.
			}
		}

		return $done;
	}

	/**
	 * Converts one row and records the result.
	 *
	 * @param object $row Row.
	 * @param array  $job Job (counters updated).
	 * @return array Result.
	 */
	private function process_row( $row, array &$job ) {
		$id       = (int) $row->id;
		$relative = (string) $row->rel_path;

		if ( (int) $row->attempts >= self::MAX_ATTEMPTS ) {
			$result = array(
				'status'        => Repository::FAILED,
				'original_size' => 0,
				'webp_size'     => 0,
				'message'       => 'Conversion was interrupted repeatedly (likely a memory or time limit).',
			);
			$this->repository->update_result( $id, $result );
			Logger::error( $result['message'], array( 'file' => $relative ) );
			$this->count( $job, $result['status'] );
			return $result;
		}

		$absolute = Paths::to_absolute( $relative );
		if ( null === $absolute ) {
			$this->repository->set_status( $id, Repository::SKIPPED, 'Unsafe path.' );
			$this->count( $job, Repository::SKIPPED );
			return array( 'status' => Repository::SKIPPED );
		}

		if ( Paths::is_excluded( $relative, (int) $row->attachment_id ) ) {
			$this->repository->set_status( $id, Repository::EXCLUDED, 'Excluded by settings' );
			return array( 'status' => Repository::EXCLUDED );
		}

		$this->repository->bump_attempts( $id );
		$result = $this->converter->convert_file( $absolute );
		$this->repository->update_result( $id, $result );

		if ( Repository::FAILED === $result['status'] ) {
			Logger::error( $result['message'], array( 'file' => $relative ) );
		}

		$this->count( $job, $result['status'] );
		return $result;
	}

	/**
	 * Updates run counters.
	 *
	 * @param array  $job    Job.
	 * @param string $status Result status.
	 */
	private function count( array &$job, $status ) {
		++$job['run']['processed'];
		if ( isset( $job['run'][ $status ] ) ) {
			++$job['run'][ $status ];
		}
	}

	/**
	 * Checks converted rows for missing/stale WebP files.
	 *
	 * @param array $job      Job.
	 * @param float $deadline Deadline.
	 * @return bool True when done.
	 */
	private function verify_step( array &$job, $deadline ) {
		while ( microtime( true ) < $deadline ) {
			$rows = $this->repository->converted_after( (int) $job['verify']['cursor'], 500 );
			if ( ! $rows ) {
				return true;
			}

			$missing = array();
			$gone    = array();
			foreach ( $rows as $row ) {
				$absolute = Paths::to_absolute( $row->rel_path );
				if ( null === $absolute || ! is_file( $absolute ) ) {
					$gone[] = (int) $row->id;
					if ( null !== $absolute ) {
						Cleanup::delete_for_source( $absolute ); // Orphaned WebP of a removed original.
						Cache::forget( $absolute );
					}
				} elseif ( ! Cache::check_filesystem( $absolute ) ) {
					$missing[] = (int) $row->id;
					Cache::forget( $absolute );
				}
			}

			$this->repository->mark_pending( $missing );
			$this->repository->delete_ids( $gone );

			$last                         = end( $rows );
			$job['verify']['cursor']      = (int) $last->id;
			$job['verify']['checked']    += count( $rows );
			$job['verify']['missing']    += count( $missing );
			$job['verify']['removed']    += count( $gone );
		}

		return false;
	}

	/**
	 * Deletes generated WebP files for the next rows.
	 *
	 * @param array $job      Job.
	 * @param float $deadline Deadline.
	 * @return bool True when done.
	 */
	private function delete_step( array &$job, $deadline ) {
		while ( microtime( true ) < $deadline ) {
			$rows = $this->repository->rows_after( (int) $job['purge']['cursor'], 300 );
			if ( ! $rows ) {
				return true;
			}

			$ids = array();
			foreach ( $rows as $row ) {
				$ids[]    = (int) $row->id;
				$absolute = Paths::to_absolute( $row->rel_path );
				if ( null === $absolute ) {
					continue;
				}
				if ( Cleanup::delete_for_source( $absolute ) ) {
					++$job['purge']['deleted'];
				}
				Cache::forget( $absolute );
			}

			$this->repository->reset_after_delete( $ids );

			$last                     = end( $rows );
			$job['purge']['cursor']   = (int) $last->id;
			$job['purge']['checked'] += count( $rows );

			if ( self::STATE_DELETING !== $this->job()['state'] ) {
				return false; // Paused or cancelled from another request.
			}
		}

		return false;
	}

	/**
	 * Applies a pause/cancel issued by another request while this one was working.
	 *
	 * @param array $job Local job.
	 * @return array
	 */
	private function merge_external_state( array $job ) {
		$stored = $this->job();
		if ( in_array( $stored['state'], array( self::STATE_PAUSED, self::STATE_IDLE ), true ) && $this->is_active( $job ) ) {
			$job['state']        = $stored['state'];
			$job['resume_state'] = $stored['resume_state'];
		}
		return $job;
	}

	/**
	 * Whether memory usage is above 80% of the limit.
	 *
	 * @return bool
	 */
	private function memory_exhausted() {
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		return $limit > 0 && memory_get_usage( true ) > $limit * 0.8;
	}

	/**
	 * Persists the job, bypassing a possibly stale options cache.
	 *
	 * @param array $job Job.
	 */
	private function save( array $job ) {
		wp_cache_delete( self::JOB_OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		update_option( self::JOB_OPTION, $job, false );
	}

	/**
	 * Persists the upload queue.
	 *
	 * @param array $queue Queue.
	 */
	private function save_queue( array $queue ) {
		wp_cache_delete( self::QUEUE_OPTION, 'options' );
		if ( $queue ) {
			update_option( self::QUEUE_OPTION, $queue, false );
		} else {
			delete_option( self::QUEUE_OPTION );
		}
	}

	/**
	 * Acquires the processing lock (non-blocking).
	 *
	 * @return bool
	 */
	private function lock() {
		global $wpdb;
		if ( $this->locked ) {
			return true;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$this->locked = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::lock_name() ) );
		return $this->locked;
	}

	/**
	 * Releases the processing lock.
	 */
	private function unlock() {
		global $wpdb;
		if ( $this->locked ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) );
			$this->locked = false;
		}
	}

	/**
	 * Lock name unique per site and database.
	 *
	 * @return string
	 */
	private static function lock_name() {
		global $wpdb;
		return substr( 'webpo_' . md5( DB_NAME . $wpdb->prefix ), 0, 60 );
	}
}
