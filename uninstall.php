<?php
/**
 * Uninstall: removes settings, the status table, server rules and the CSS cache.
 * When "Delete generated WebP files" is enabled, every WebP file created by the plugin
 * is removed as well. Original images are never touched.
 *
 * @package WebPOptimizer
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/class-cleanup.php';

use WebPOptimizer\Cleanup;

/**
 * Cleans up one site.
 */
function webpo_uninstall_site() {
	global $wpdb;

	$table    = $wpdb->prefix . 'webpo_files';
	$settings = get_option( 'webpo_settings', array() );
	$uploads  = wp_get_upload_dir();
	$basedir  = untrailingslashit( wp_normalize_path( $uploads['basedir'] ) );

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
	$table_exists = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );

	if ( is_array( $settings ) && ! empty( $settings['delete_on_uninstall'] ) ) {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		ignore_user_abort( true );

		// 1. Every file tracked in the status table (also covers WebP files whose original was removed).
		if ( $table_exists ) {
			$after = 0;
			do {
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, rel_path FROM {$table} WHERE id > %d ORDER BY id LIMIT 1000", $after ) );
				foreach ( $rows as $row ) {
					$after    = (int) $row->id;
					$relative = (string) $row->rel_path;
					if ( '' === $relative || false !== strpos( $relative, "\0" ) || preg_match( '#(^|/)\.\.(/|$)#', $relative ) ) {
						continue;
					}
					Cleanup::delete_for_source( $basedir . '/' . $relative );
				}
			} while ( $rows );
		}

		// 2. Safety net: anything with the plugin's naming scheme left in uploads.
		Cleanup::sweep( $basedir, array( 'webp-optimizer' ) );
	}

	$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	// phpcs:enable

	foreach ( array( 'webpo_settings', 'webpo_job', 'webpo_log', 'webpo_db_version', 'webpo_cache_version', 'webpo_upload_queue', 'webpo_excluded_paths' ) as $option ) {
		delete_option( $option );
	}
	delete_transient( 'webpo_diagnostics' );

	wp_clear_scheduled_hook( 'webpo_cron_tick' );
	wp_clear_scheduled_hook( 'webpo_process_uploads' );

	// CSS copies and self-test leftovers.
	Cleanup::remove_directory( $basedir . '/webp-optimizer' );

	// Server rules (normally removed on deactivation already).
	$htaccess = $basedir . '/.htaccess';
	if ( is_file( $htaccess ) && wp_is_writable( $htaccess ) ) {
		$contents = (string) file_get_contents( $htaccess ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false !== strpos( $contents, '# BEGIN WebP Optimizer' ) ) {
			$contents = preg_replace( '/\r?\n?# BEGIN WebP Optimizer.*?# END WebP Optimizer\r?\n?/s', "\n", $contents );
			file_put_contents( $htaccess, ltrim( (string) $contents ), LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $webpo_site_id ) {
		switch_to_blog( (int) $webpo_site_id );
		webpo_uninstall_site();
		restore_current_blog();
	}
} else {
	webpo_uninstall_site();
}

// Cached pages must not reference the removed files.
do_action( 'litespeed_purge_all' );
if ( function_exists( 'rocket_clean_domain' ) ) {
	rocket_clean_domain();
}
if ( function_exists( 'w3tc_flush_all' ) ) {
	w3tc_flush_all();
}
if ( function_exists( 'wp_cache_clear_cache' ) ) {
	wp_cache_clear_cache();
}
