<?php
/**
 * Discovers convertible files: attachment metadata first, then a directory walk of uploads.
 *
 * @package WebPOptimizer
 */

namespace WebPOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Resumable, time-budgeted scanner. All progress lives in the job array so a scan
 * continues where it stopped after a reload, timeout or server restart.
 */
final class Media_Scanner {

	const ATTACHMENTS_PER_QUERY = 100;
	const FILES_PER_SLICE       = 500;

	/**
	 * MIME types of convertible attachments.
	 */
	const MIME_TYPES = array( 'image/jpeg', 'image/jpg', 'image/pjpeg', 'image/png' );

	/**
	 * Repository.
	 *
	 * @var Repository
	 */
	private $repository;

	/**
	 * Constructor.
	 *
	 * @param Repository $repository Repository.
	 */
	public function __construct( Repository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * Initial scan state.
	 *
	 * @return array
	 */
	public function initial_state() {
		return array(
			'phase'             => 'attachments',
			'cursor'            => 0,
			'attachments_total' => $this->count_attachments(),
			'attachments_done'  => 0,
			'dirs'              => null,
			'dirs_total'        => 0,
			'dir_index'         => 0,
			'file_offset'       => 0,
			'files_found'       => 0,
		);
	}

	/**
	 * Runs scan work until the deadline.
	 *
	 * @param array $scan     Scan state (modified).
	 * @param float $deadline microtime(true) deadline.
	 * @return bool True when the scan is complete.
	 */
	public function step( array &$scan, $deadline ) {
		while ( microtime( true ) < $deadline ) {
			if ( 'attachments' === $scan['phase'] ) {
				$this->scan_attachments( $scan );
			} elseif ( 'directories' === $scan['phase'] ) {
				$this->scan_directories( $scan );
			} else {
				return true;
			}
		}

		return 'done' === $scan['phase'];
	}

	/**
	 * Files (relative paths) of an attachment: main file, all generated sizes and the
	 * pre-scaling original. Only JPEG/PNG files are returned.
	 *
	 * @param int        $attachment_id Attachment ID.
	 * @param array|null $meta          Metadata (avoids a lookup when already known).
	 * @return array<int,array{rel:string,size:string}>
	 */
	public static function attachment_files( $attachment_id, $meta = null ) {
		$attached = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( '' === $attached ) {
			return array();
		}

		$attached = str_replace( '\\', '/', $attached );
		if ( preg_match( '#^([a-z]:)?/#i', $attached ) ) {
			$attached = (string) Paths::to_relative( $attached ); // Legacy absolute paths.
		}
		$attached = ltrim( $attached, '/' );
		if ( '' === $attached || ! Paths::is_safe_relative( $attached ) ) {
			return array();
		}

		if ( null === $meta ) {
			$meta = wp_get_attachment_metadata( $attachment_id, true );
		}

		$dir   = dirname( $attached );
		$dir   = ( '.' === $dir || '' === $dir ) ? '' : $dir . '/';
		$files = array( $attached => 'full' );

		if ( is_array( $meta ) ) {
			if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
				foreach ( $meta['sizes'] as $name => $size ) {
					if ( ! empty( $size['file'] ) && is_string( $size['file'] ) && ! isset( $files[ $dir . $size['file'] ] ) ) {
						$files[ $dir . wp_basename( $size['file'] ) ] = (string) $name;
					}
				}
			}
			if ( ! empty( $meta['original_image'] ) && is_string( $meta['original_image'] ) ) {
				$files[ $dir . wp_basename( $meta['original_image'] ) ] = 'original_image';
			}
		}

		$out = array();
		foreach ( $files as $rel => $size ) {
			if ( Paths::is_supported( $rel ) && Paths::is_safe_relative( $rel ) ) {
				$out[] = array(
					'rel'  => $rel,
					'size' => $size,
				);
			}
		}

		return $out;
	}

	/**
	 * Builds a table row for a file from its current state on disk.
	 *
	 * @param string $relative      Relative path.
	 * @param int    $attachment_id Attachment ID or 0.
	 * @param string $size_name     Registered size name.
	 * @return array|null Null when the file does not exist.
	 */
	public static function build_row( $relative, $attachment_id, $size_name ) {
		$absolute = Paths::to_absolute( $relative );
		if ( null === $absolute || ! is_file( $absolute ) ) {
			return null;
		}

		$row = array(
			'rel'           => $relative,
			'attachment_id' => (int) $attachment_id,
			'size_name'     => (string) $size_name,
			'status'        => Repository::PENDING,
			'original_size' => (int) @filesize( $absolute ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			'webp_size'     => 0,
			'message'       => '',
		);

		if ( Paths::is_excluded( $relative, (int) $attachment_id ) ) {
			$row['status']  = Repository::EXCLUDED;
			$row['message'] = 'Excluded by settings';
		} elseif ( Cache::check_filesystem( $absolute ) ) {
			$row['status']    = Repository::CONVERTED;
			$row['webp_size'] = (int) @filesize( Paths::webp_path( $absolute ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$row['message']   = 'Existing WebP detected.';
		}

		return $row;
	}

	/**
	 * Rows for all files of an attachment.
	 *
	 * @param int        $attachment_id Attachment ID.
	 * @param array|null $meta          Metadata.
	 * @return array[]
	 */
	public static function attachment_rows( $attachment_id, $meta = null ) {
		$rows = array();
		foreach ( self::attachment_files( $attachment_id, $meta ) as $file ) {
			$row = self::build_row( $file['rel'], $attachment_id, $file['size'] );
			if ( $row ) {
				$rows[] = $row;
			}
		}
		return $rows;
	}

	/**
	 * Number of convertible attachments.
	 *
	 * @return int
	 */
	private function count_attachments() {
		global $wpdb;
		$in = "'" . implode( "','", self::MIME_TYPES ) . "'";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Constant list.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type IN ({$in})" );
	}

	/**
	 * One batch of attachments.
	 *
	 * @param array $scan Scan state.
	 */
	private function scan_attachments( array &$scan ) {
		global $wpdb;

		$in  = "'" . implode( "','", self::MIME_TYPES ) . "'";
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type IN ({$in}) AND ID > %d ORDER BY ID ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $scan['cursor'],
				self::ATTACHMENTS_PER_QUERY
			)
		);

		if ( empty( $ids ) ) {
			$scan['phase'] = 'directories';
			return;
		}

		$ids = array_map( 'intval', $ids );
		update_meta_cache( 'post', $ids );

		$rows = array();
		foreach ( $ids as $id ) {
			foreach ( self::attachment_rows( $id ) as $row ) {
				$rows[] = $row;
			}
		}

		if ( $rows ) {
			$this->repository->upsert( $rows, 'link' );
		}

		$scan['cursor']            = end( $ids );
		$scan['attachments_done'] += count( $ids );
		$scan['files_found']      += count( $rows );

		// Release object cache memory on long runs without a persistent cache.
		foreach ( $ids as $id ) {
			wp_cache_delete( $id, 'post_meta' );
		}
	}

	/**
	 * One slice of the current directory.
	 *
	 * @param array $scan Scan state.
	 */
	private function scan_directories( array &$scan ) {
		if ( null === $scan['dirs'] ) {
			$scan['dirs']        = $this->collect_directories();
			$scan['dirs_total']  = count( $scan['dirs'] );
			$scan['dir_index']   = 0;
			$scan['file_offset'] = 0;
		}

		if ( $scan['dir_index'] >= count( $scan['dirs'] ) ) {
			$scan['phase'] = 'done';
			$scan['dirs']  = array(); // Keep the stored job small.
			return;
		}

		$relative_dir = $scan['dirs'][ $scan['dir_index'] ];
		$absolute_dir = '' === $relative_dir ? Paths::uploads()['basedir'] : Paths::to_absolute( $relative_dir );
		$entries      = ( $absolute_dir && is_dir( $absolute_dir ) ) ? @scandir( $absolute_dir ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		$candidates = array();
		if ( is_array( $entries ) ) {
			foreach ( $entries as $name ) {
				if ( '.' !== $name[0] && Paths::is_supported( $name ) ) {
					$candidates[] = $name;
				}
			}
		}

		$slice = array_slice( $candidates, (int) $scan['file_offset'], self::FILES_PER_SLICE );
		if ( $slice ) {
			$prefix    = '' === $relative_dir ? '' : $relative_dir . '/';
			$relatives = array();
			foreach ( $slice as $name ) {
				$relatives[] = $prefix . $name;
			}

			$known = $this->known_hashes( $relatives );
			$rows  = array();
			foreach ( $relatives as $relative ) {
				if ( isset( $known[ md5( $relative ) ] ) ) {
					continue;
				}
				$row = self::build_row( $relative, 0, '' );
				if ( $row ) {
					$rows[] = $row;
				}
			}

			if ( $rows ) {
				$this->repository->upsert( $rows, 'ignore' );
			}
			$scan['files_found'] += count( $rows );
		}

		if ( count( $slice ) < self::FILES_PER_SLICE ) {
			++$scan['dir_index'];
			$scan['file_offset'] = 0;
		} else {
			$scan['file_offset'] += self::FILES_PER_SLICE;
		}
	}

	/**
	 * Path hashes already present in the table.
	 *
	 * @param string[] $relatives Relative paths.
	 * @return array<string,bool>
	 */
	private function known_hashes( array $relatives ) {
		global $wpdb;

		$hashes       = array_map( 'md5', $relatives );
		$placeholders = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		$table        = Installer::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$found = $wpdb->get_col( $wpdb->prepare( "SELECT path_hash FROM {$table} WHERE path_hash IN ({$placeholders})", $hashes ) );

		return array_fill_keys( (array) $found, true );
	}

	/**
	 * All sub-directories of uploads (relative), skipping excluded, hidden and symlinked ones.
	 *
	 * @return string[]
	 */
	private function collect_directories() {
		$base     = Paths::uploads()['basedir'];
		$excluded = Settings::excluded_dirs();
		$dirs     = array( '' );
		$stack    = array( '' );
		$limit    = 20000;

		while ( $stack && count( $dirs ) < $limit ) {
			$relative = array_pop( $stack );
			$absolute = '' === $relative ? $base : $base . '/' . $relative;
			$entries  = @scandir( $absolute ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( ! is_array( $entries ) ) {
				continue;
			}

			foreach ( $entries as $name ) {
				if ( '.' === $name[0] ) {
					continue;
				}
				$child_rel = '' === $relative ? $name : $relative . '/' . $name;
				$child_abs = $base . '/' . $child_rel;
				if ( ! is_dir( $child_abs ) || is_link( $child_abs ) || $this->is_excluded_dir( $child_rel, $excluded ) ) {
					continue;
				}
				$dirs[]  = $child_rel;
				$stack[] = $child_rel;
			}
		}

		sort( $dirs, SORT_STRING );
		return $dirs;
	}

	/**
	 * Whether a directory is excluded.
	 *
	 * @param string   $relative Relative dir.
	 * @param string[] $excluded Excluded dirs.
	 * @return bool
	 */
	private function is_excluded_dir( $relative, array $excluded ) {
		foreach ( $excluded as $dir ) {
			if ( $relative === $dir || 0 === strncmp( $relative, $dir . '/', strlen( $dir ) + 1 ) ) {
				return true;
			}
		}
		return false;
	}
}
