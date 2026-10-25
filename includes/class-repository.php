<?php
/**
 * Data access for the conversion status table.
 *
 * @package WebPOptimizer
 */

namespace WebPOptimizer;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table; the table name is not user input.

/**
 * All SQL against {prefix}webpo_files lives here and uses prepared statements.
 */
final class Repository {

	const PENDING   = 'pending';
	const CONVERTED = 'converted';
	const FAILED    = 'failed';
	const SKIPPED   = 'skipped';
	const EXCLUDED  = 'excluded';

	/**
	 * Table name.
	 *
	 * @var string
	 */
	private $table;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->table = Installer::table();
	}

	/**
	 * Inserts file rows.
	 *
	 * Modes:
	 * - ignore:  keep existing rows untouched (directory scan).
	 * - link:    attach attachment data, refresh status from disk but keep failed/skipped (attachment scan).
	 * - requeue: overwrite status and reset attempts (new uploads, regenerated thumbnails).
	 *
	 * @param array  $rows Rows with keys rel, attachment_id, size_name, status, original_size, webp_size, message.
	 * @param string $mode ignore|link|requeue.
	 * @return int Affected rows.
	 */
	public function upsert( array $rows, $mode = 'ignore' ) {
		global $wpdb;

		$affected = 0;
		$now      = current_time( 'mysql', true );

		foreach ( array_chunk( $rows, 200 ) as $chunk ) {
			$placeholders = array();
			$values       = array();

			foreach ( $chunk as $row ) {
				$placeholders[] = '(%s,%s,%d,%s,%s,%d,%d,%s,%s)';
				array_push(
					$values,
					md5( $row['rel'] ),
					$row['rel'],
					(int) $row['attachment_id'],
					substr( (string) $row['size_name'], 0, 64 ),
					$row['status'],
					(int) $row['original_size'],
					(int) $row['webp_size'],
					substr( (string) $row['message'], 0, 255 ),
					$now
				);
			}

			$sql = ( 'ignore' === $mode ? 'INSERT IGNORE' : 'INSERT' )
				. " INTO {$this->table} (path_hash, rel_path, attachment_id, size_name, status, original_size, webp_size, message, updated_at) VALUES "
				. implode( ',', $placeholders );

			if ( 'link' === $mode ) {
				// Column order matters: MySQL evaluates assignments left to right.
				$sql .= " ON DUPLICATE KEY UPDATE attachment_id = VALUES(attachment_id), size_name = VALUES(size_name),
					original_size = VALUES(original_size),
					webp_size = IF(VALUES(status) = 'converted', VALUES(webp_size), webp_size),
					status = IF(VALUES(status) = 'pending' AND status IN ('failed','skipped'), status, VALUES(status))";
			} elseif ( 'requeue' === $mode ) {
				$sql .= ' ON DUPLICATE KEY UPDATE attachment_id = VALUES(attachment_id), size_name = VALUES(size_name),
					original_size = VALUES(original_size), webp_size = VALUES(webp_size), status = VALUES(status),
					attempts = 0, message = VALUES(message), updated_at = VALUES(updated_at)';
			}

			$result = $wpdb->query( $wpdb->prepare( $sql, $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Placeholders built above.
			if ( false === $result ) {
				Logger::error( 'Database insert failed.', array( 'error' => $wpdb->last_error ) );
				continue;
			}
			$affected += (int) $result;
		}

		return $affected;
	}

	/**
	 * Next pending rows.
	 *
	 * @param int   $limit          Max rows.
	 * @param int[] $attachment_ids Restrict to these attachments (empty = all).
	 * @return object[]
	 */
	public function pending_batch( $limit, array $attachment_ids = array() ) {
		global $wpdb;

		if ( $attachment_ids ) {
			$ids = implode( ',', array_map( 'absint', $attachment_ids ) );
			return (array) $wpdb->get_results(
				$wpdb->prepare( "SELECT id, rel_path, attachment_id, attempts FROM {$this->table} WHERE status = %s AND attachment_id IN ({$ids}) ORDER BY id LIMIT %d", self::PENDING, $limit )
			);
		}

		return (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT id, rel_path, attachment_id, attempts FROM {$this->table} WHERE status = %s ORDER BY id LIMIT %d", self::PENDING, $limit )
		);
	}

	/**
	 * Stores a conversion result.
	 *
	 * @param int   $id     Row ID.
	 * @param array $result Keys status, original_size, webp_size, message.
	 */
	public function update_result( $id, array $result ) {
		global $wpdb;
		$wpdb->update(
			$this->table,
			array(
				'status'        => $result['status'],
				'original_size' => (int) $result['original_size'],
				'webp_size'     => (int) $result['webp_size'],
				'message'       => substr( (string) $result['message'], 0, 255 ),
				'updated_at'    => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $id ),
			array( '%s', '%d', '%d', '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Increments the attempt counter before a conversion starts (crash detection).
	 *
	 * @param int $id Row ID.
	 */
	public function bump_attempts( $id ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$this->table} SET attempts = LEAST(attempts + 1, 255) WHERE id = %d", $id ) );
	}

	/**
	 * Sets the status of one row.
	 *
	 * @param int    $id      Row ID.
	 * @param string $status  Status.
	 * @param string $message Message.
	 */
	public function set_status( $id, $status, $message = '' ) {
		global $wpdb;
		$wpdb->update(
			$this->table,
			array(
				'status'     => $status,
				'message'    => substr( $message, 0, 255 ),
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Aggregated statistics.
	 *
	 * @return array
	 */
	public function stats() {
		global $wpdb;

		$stats = array(
			'total'          => 0,
			'pending'        => 0,
			'converted'      => 0,
			'failed'         => 0,
			'skipped'        => 0,
			'excluded'       => 0,
			'original_bytes' => 0,
			'webp_bytes'     => 0,
			'saved_bytes'    => 0,
			'saved_percent'  => 0,
			'progress'       => 0,
		);

		$rows = (array) $wpdb->get_results( "SELECT status, COUNT(*) AS c, SUM(original_size) AS o, SUM(webp_size) AS w FROM {$this->table} GROUP BY status" );
		foreach ( $rows as $row ) {
			if ( isset( $stats[ $row->status ] ) ) {
				$stats[ $row->status ] = (int) $row->c;
			}
			$stats['total'] += (int) $row->c;
			if ( self::CONVERTED === $row->status ) {
				$stats['original_bytes'] = (int) $row->o;
				$stats['webp_bytes']     = (int) $row->w;
			}
		}

		$stats['saved_bytes']   = $stats['original_bytes'] - $stats['webp_bytes'];
		$stats['saved_percent'] = $stats['original_bytes'] > 0 ? round( $stats['saved_bytes'] / $stats['original_bytes'] * 100, 1 ) : 0;
		$done                   = $stats['total'] - $stats['pending'];
		$stats['progress']      = $stats['total'] > 0 ? round( $done / $stats['total'] * 100, 1 ) : 0;

		return $stats;
	}

	/**
	 * Number of rows with a status.
	 *
	 * @param string $status Status.
	 * @return int
	 */
	public function count_status( $status ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->table} WHERE status = %s", $status ) );
	}

	/**
	 * Whether any rows exist.
	 *
	 * @return bool
	 */
	public function has_rows() {
		global $wpdb;
		return (bool) $wpdb->get_var( "SELECT id FROM {$this->table} LIMIT 1" );
	}

	/**
	 * Moves failed rows back to pending.
	 *
	 * @return int Rows reset.
	 */
	public function reset_failed() {
		global $wpdb;
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$this->table} SET status = %s, attempts = 0, message = '' WHERE status = %s", self::PENDING, self::FAILED ) );
	}

	/**
	 * Converted rows after an ID (verification / uninstall).
	 *
	 * @param int $after_id Cursor.
	 * @param int $limit    Max rows.
	 * @return object[]
	 */
	public function converted_after( $after_id, $limit ) {
		global $wpdb;
		return (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT id, rel_path FROM {$this->table} WHERE id > %d AND status = %s ORDER BY id LIMIT %d", $after_id, self::CONVERTED, $limit )
		);
	}

	/**
	 * All rows after an ID regardless of status (uninstall cleanup).
	 *
	 * @param int $after_id Cursor.
	 * @param int $limit    Max rows.
	 * @return object[]
	 */
	public function rows_after( $after_id, $limit ) {
		global $wpdb;
		return (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT id, rel_path FROM {$this->table} WHERE id > %d ORDER BY id LIMIT %d", $after_id, $limit )
		);
	}

	/**
	 * Marks rows pending (verification found missing/stale WebP files).
	 *
	 * @param int[] $ids Row IDs.
	 */
	public function mark_pending( array $ids ) {
		global $wpdb;
		if ( ! $ids ) {
			return;
		}
		$ids = implode( ',', array_map( 'absint', $ids ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$this->table} SET status = %s, attempts = 0, webp_size = 0, message = %s WHERE id IN ({$ids})", self::PENDING, 'WebP missing, queued for regeneration' ) );
	}

	/**
	 * Resets rows after their WebP files were deleted. Excluded rows stay excluded.
	 *
	 * @param int[] $ids Row IDs.
	 */
	public function reset_after_delete( array $ids ) {
		global $wpdb;
		if ( ! $ids ) {
			return;
		}
		$ids = implode( ',', array_map( 'absint', $ids ) );
		// Assignment order matters: "message" must read the old status.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$this->table} SET message = IF(status = %s, message, ''), webp_size = 0, attempts = 0, status = IF(status = %s, %s, %s) WHERE id IN ({$ids})",
				self::EXCLUDED,
				self::EXCLUDED,
				self::EXCLUDED,
				self::PENDING
			)
		);
	}

	/**
	 * Deletes rows by ID.
	 *
	 * @param int[] $ids Row IDs.
	 */
	public function delete_ids( array $ids ) {
		global $wpdb;
		if ( ! $ids ) {
			return;
		}
		$ids = implode( ',', array_map( 'absint', $ids ) );
		$wpdb->query( "DELETE FROM {$this->table} WHERE id IN ({$ids})" );
	}

	/**
	 * Deletes the row of one file.
	 *
	 * @param string $relative Relative path.
	 */
	public function delete_by_path( $relative ) {
		global $wpdb;
		$wpdb->delete( $this->table, array( 'path_hash' => md5( $relative ) ), array( '%s' ) );
	}

	/**
	 * Per-attachment summaries for the Media Library.
	 *
	 * @param int[] $ids Attachment IDs.
	 * @return array<int,array>
	 */
	public function attachment_summaries( array $ids ) {
		global $wpdb;

		$ids = array_filter( array_map( 'absint', $ids ) );
		if ( ! $ids ) {
			return array();
		}

		$in   = implode( ',', $ids );
		$rows = (array) $wpdb->get_results(
			"SELECT attachment_id, status, COUNT(*) AS c, SUM(original_size) AS o, SUM(webp_size) AS w FROM {$this->table} WHERE attachment_id IN ({$in}) GROUP BY attachment_id, status"
		);

		$out = array();
		foreach ( $rows as $row ) {
			$id = (int) $row->attachment_id;
			if ( ! isset( $out[ $id ] ) ) {
				$out[ $id ] = array(
					'total'          => 0,
					'converted'      => 0,
					'pending'        => 0,
					'failed'         => 0,
					'skipped'        => 0,
					'excluded'       => 0,
					'original_bytes' => 0,
					'webp_bytes'     => 0,
				);
			}
			$out[ $id ]['total'] += (int) $row->c;
			if ( isset( $out[ $id ][ $row->status ] ) ) {
				$out[ $id ][ $row->status ] = (int) $row->c;
			}
			if ( self::CONVERTED === $row->status ) {
				$out[ $id ]['original_bytes'] = (int) $row->o;
				$out[ $id ]['webp_bytes']     = (int) $row->w;
			}
		}

		return $out;
	}

	/**
	 * Latest failed rows.
	 *
	 * @param int $limit Max rows.
	 * @return object[]
	 */
	public function recent_failures( $limit = 100 ) {
		global $wpdb;
		return (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT rel_path, attachment_id, message, attempts, updated_at FROM {$this->table} WHERE status = %s ORDER BY updated_at DESC, id DESC LIMIT %d", self::FAILED, $limit )
		);
	}

	/**
	 * Paginated file list for a status (admin UI).
	 *
	 * @param string $status   pending|converted|failed|skipped|excluded.
	 * @param int    $page     1-based page.
	 * @param int    $per_page Rows per page.
	 * @return array{rows:object[],total:int,page:int,per_page:int,pages:int}
	 */
	public function list_by_status( $status, $page = 1, $per_page = 50 ) {
		global $wpdb;

		$allowed = array( self::PENDING, self::CONVERTED, self::FAILED, self::SKIPPED, self::EXCLUDED );
		if ( ! in_array( $status, $allowed, true ) ) {
			$status = self::PENDING;
		}

		$per_page = min( 100, max( 10, absint( $per_page ) ) );
		$page     = max( 1, absint( $page ) );
		$total    = $this->count_status( $status );
		$pages    = max( 1, (int) ceil( $total / $per_page ) );
		$page     = min( $page, $pages );
		$offset   = ( $page - 1 ) * $per_page;

		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, rel_path, attachment_id, size_name, status, attempts, original_size, webp_size, message, updated_at
				FROM {$this->table}
				WHERE status = %s
				ORDER BY id ASC
				LIMIT %d OFFSET %d",
				$status,
				$per_page,
				$offset
			)
		);

		return array(
			'rows'     => $rows,
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
			'pages'    => $pages,
		);
	}

	/**
	 * Re-applies exclusion settings to all rows with SQL only.
	 */
	public function apply_exclusions() {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( "UPDATE {$this->table} SET status = %s, message = '' WHERE status = %s", self::PENDING, self::EXCLUDED ) );

		$conditions = array();
		$values     = array();

		foreach ( array_diff( Settings::SUPPORTED_EXTENSIONS, Settings::allowed_extensions() ) as $ext ) {
			$conditions[] = 'rel_path LIKE %s';
			$values[]     = '%.' . $wpdb->esc_like( $ext );
		}
		foreach ( Settings::excluded_dirs() as $dir ) {
			$conditions[] = 'rel_path LIKE %s';
			$values[]     = $wpdb->esc_like( $dir ) . '/%';
		}
		$ids = Settings::excluded_ids();
		if ( $ids ) {
			$conditions[] = 'attachment_id IN (' . implode( ',', array_map( 'absint', $ids ) ) . ')';
		}
		foreach ( Settings::excluded_url_patterns() as $pattern ) {
			$part         = Paths::pattern_relative_part( $pattern );
			$like         = implode( '%', array_map( array( $wpdb, 'esc_like' ), explode( '*', $part ) ) );
			$conditions[] = 'rel_path LIKE %s';
			$values[]     = '%' . $like . '%';
		}

		if ( ! $conditions ) {
			return;
		}

		$sql = "UPDATE {$this->table} SET status = %s, message = %s WHERE status <> %s AND (" . implode( ' OR ', $conditions ) . ')';
		array_unshift( $values, self::EXCLUDED, 'Excluded by settings', self::EXCLUDED );
		$wpdb->query( $wpdb->prepare( $sql, $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Removes all rows.
	 */
	public function truncate() {
		global $wpdb;
		$wpdb->query( "TRUNCATE TABLE {$this->table}" );
	}
}
