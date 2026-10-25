<?php
/**
 * Lightweight error log stored in a non-autoloaded option.
 *
 * @package WebPOptimizer
 */

namespace WebPOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Buffers log entries during a request and persists them once at shutdown.
 * Messages only contain paths relative to the uploads directory.
 */
final class Logger {

	const OPTION      = 'webpo_log';
	const MAX_ENTRIES = 200;

	/**
	 * Entries collected during this request.
	 *
	 * @var array
	 */
	private static $buffer = array();

	/**
	 * Whether the shutdown flush is registered.
	 *
	 * @var bool
	 */
	private static $hooked = false;

	/**
	 * Logs an error.
	 *
	 * @param string $message Message.
	 * @param array  $context Extra data (relative paths, IDs).
	 */
	public static function error( $message, array $context = array() ) {
		self::add( 'error', $message, $context );
	}

	/**
	 * Logs a warning.
	 *
	 * @param string $message Message.
	 * @param array  $context Extra data.
	 */
	public static function warning( $message, array $context = array() ) {
		self::add( 'warning', $message, $context );
	}

	/**
	 * Logs an informational message.
	 *
	 * @param string $message Message.
	 * @param array  $context Extra data.
	 */
	public static function info( $message, array $context = array() ) {
		self::add( 'info', $message, $context );
	}

	/**
	 * Persists buffered entries.
	 */
	public static function flush() {
		if ( empty( self::$buffer ) ) {
			return;
		}

		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$stored = array_slice( array_merge( $stored, self::$buffer ), -self::MAX_ENTRIES );

		self::$buffer = array();
		update_option( self::OPTION, $stored, false );
	}

	/**
	 * Latest entries, newest first.
	 *
	 * @param int $limit Max entries.
	 * @return array
	 */
	public static function entries( $limit = 50 ) {
		self::flush();
		$stored = get_option( self::OPTION, array() );
		return array_slice( array_reverse( is_array( $stored ) ? $stored : array() ), 0, $limit );
	}

	/**
	 * Deletes all entries.
	 */
	public static function clear() {
		self::$buffer = array();
		delete_option( self::OPTION );
	}

	/**
	 * Adds an entry to the buffer.
	 *
	 * @param string $level   Level.
	 * @param string $message Message.
	 * @param array  $context Context.
	 */
	private static function add( $level, $message, array $context ) {
		self::$buffer[] = array(
			'time'    => time(),
			'level'   => $level,
			'message' => (string) $message,
			'context' => $context,
		);

		if ( ! self::$hooked ) {
			self::$hooked = true;
			add_action( 'shutdown', array( __CLASS__, 'flush' ), 1 );
		}

		if ( count( self::$buffer ) >= 50 ) {
			self::flush();
		}

		if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG && 'info' !== $level ) {
			error_log( sprintf( '[WebP Optimizer] %s: %s %s', $level, $message, $context ? wp_json_encode( $context ) : '' ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}
}
