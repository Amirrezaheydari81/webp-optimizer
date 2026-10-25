<?php
/**
 * Activation, deactivation and schema management.
 *
 * @package WebPOptimizer
 */

namespace WebPOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the status table and default options.
 */
final class Installer {

	const DB_VERSION = '1.0';
	const DB_OPTION  = 'webpo_db_version';

	/**
	 * Status table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'webpo_files';
	}

	/**
	 * Activation hook.
	 *
	 * @param bool $network_wide Network activation.
	 */
	public static function activate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::activate_site();
				restore_current_blog();
			}
			return;
		}

		self::activate_site();
	}

	/**
	 * Per-site activation.
	 */
	private static function activate_site() {
		self::create_table();
		add_option( Settings::OPTION, Settings::defaults(), '', true );
		add_option( Cache::VERSION_OPTION, 1, '', true );
		Paths::reset();
		Settings::flush();
		Htaccess::sync();
		Logger::info( 'Plugin activated.' );
		Logger::flush();
	}

	/**
	 * Deactivation hook: stops background work and removes server rules. Data is kept.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( Batch_Processor::CRON_HOOK );
		wp_clear_scheduled_hook( Batch_Processor::UPLOAD_HOOK );

		$processor = new Batch_Processor( new Repository(), new Media_Scanner( new Repository() ), new Converter() );
		$processor->pause();

		Htaccess::remove();
		// Cached pages may reference WebP URLs; rebuild them with the plugin inactive.
		Cache::purge_page_caches();
	}

	/**
	 * Creates or upgrades the schema when the stored version differs.
	 */
	public static function maybe_upgrade() {
		if ( self::DB_VERSION !== get_option( self::DB_OPTION ) ) {
			self::create_table();
		}
	}

	/**
	 * Whether the status table exists.
	 *
	 * @return bool
	 */
	public static function table_exists() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Creates the status table with dbDelta().
	 */
	public static function create_table() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$collate = $wpdb->get_charset_collate();

		// One row per source file. path_hash keeps the unique index short for long UTF-8 paths.
		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			path_hash char(32) NOT NULL,
			rel_path text NOT NULL,
			attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
			size_name varchar(64) NOT NULL DEFAULT '',
			status varchar(10) NOT NULL DEFAULT 'pending',
			attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
			original_size bigint(20) unsigned NOT NULL DEFAULT 0,
			webp_size bigint(20) unsigned NOT NULL DEFAULT 0,
			message varchar(255) NOT NULL DEFAULT '',
			updated_at datetime NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY path_hash (path_hash),
			KEY status (status),
			KEY attachment_id (attachment_id)
		) {$collate};";

		dbDelta( $sql );
		update_option( self::DB_OPTION, self::DB_VERSION, true );
	}
}
