<?php
/**
 * Optional server-level content negotiation for Apache/LiteSpeed.
 *
 * @package WebPOptimizer
 */

namespace WebPOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Writes rewrite rules into uploads/.htaccess that serve photo.jpg.webp for photo.jpg
 * when the browser sends "Accept: image/webp". This is an additional layer for image
 * URLs that never pass through PHP (e.g. hard-coded in external CSS); the primary
 * mechanism is URL rewriting in PHP.
 */
final class Htaccess {

	const MARKER = 'WebP Optimizer';

	/**
	 * Path of uploads/.htaccess.
	 *
	 * @return string
	 */
	public static function file() {
		return Paths::uploads()['basedir'] . '/.htaccess';
	}

	/**
	 * Whether the server reads .htaccess files.
	 *
	 * @return bool
	 */
	public static function server_supported() {
		global $is_apache;
		return ! empty( $is_apache );
	}

	/**
	 * Adds or removes the rules according to settings.
	 *
	 * @return bool Success.
	 */
	public static function sync() {
		if ( Settings::value( 'server_rewrite' ) ) {
			return self::write();
		}
		self::remove();
		return true;
	}

	/**
	 * Rule lines.
	 *
	 * @return string[]
	 */
	public static function rules() {
		return array(
			'<IfModule mod_rewrite.c>',
			'  RewriteEngine On',
			'  RewriteCond %{HTTP_ACCEPT} image/webp',
			'  RewriteCond %{REQUEST_FILENAME} -f',
			'  RewriteCond %{REQUEST_FILENAME}.webp -f',
			'  RewriteRule ^(.+)\.(jpe?g|png)$ $1.$2.webp [NC,T=image/webp,E=WEBPO_WEBP:1,L]',
			'</IfModule>',
			'<IfModule mod_headers.c>',
			'  <FilesMatch "(?i)\.(jpe?g|png)$">',
			'    Header merge Vary Accept',
			'  </FilesMatch>',
			'  Header merge Vary Accept env=REDIRECT_WEBPO_WEBP',
			'</IfModule>',
			'<IfModule mod_mime.c>',
			'  AddType image/webp .webp',
			'</IfModule>',
		);
	}

	/**
	 * Nginx equivalent shown in diagnostics.
	 *
	 * @return string
	 */
	public static function nginx_rules() {
		$path = Paths::uploads()['base_path'];
		return "location ~* ^{$path}/.+\\.(jpe?g|png)$ {\n"
			. "    add_header Vary Accept;\n"
			. "    if (\$http_accept ~* \"image/webp\") { set \$webp_suffix \".webp\"; }\n"
			. "    try_files \$uri\$webp_suffix \$uri =404;\n"
			. "}\n";
	}

	/**
	 * Writes the rules.
	 *
	 * @return bool
	 */
	public static function write() {
		if ( ! self::server_supported() ) {
			return false;
		}

		$file = self::file();
		if ( ( is_file( $file ) && ! wp_is_writable( $file ) ) || ( ! is_file( $file ) && ! wp_is_writable( dirname( $file ) ) ) ) {
			Logger::warning( 'uploads/.htaccess is not writable; server rewrite rules not installed.' );
			return false;
		}

		require_once ABSPATH . 'wp-admin/includes/misc.php';
		return (bool) insert_with_markers( $file, self::MARKER, self::rules() );
	}

	/**
	 * Removes the rules block completely.
	 */
	public static function remove() {
		$file = self::file();
		if ( ! is_file( $file ) || ! wp_is_writable( $file ) ) {
			return;
		}

		$contents = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === strpos( $contents, '# BEGIN ' . self::MARKER ) ) {
			return;
		}

		$pattern  = '/\r?\n?# BEGIN ' . preg_quote( self::MARKER, '/' ) . '.*?# END ' . preg_quote( self::MARKER, '/' ) . '\r?\n?/s';
		$contents = preg_replace( $pattern, "\n", $contents );
		file_put_contents( $file, ltrim( (string) $contents ), LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Whether the rules are installed.
	 *
	 * @return bool
	 */
	public static function is_installed() {
		$file = self::file();
		if ( ! is_file( $file ) ) {
			return false;
		}
		$contents = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return false !== strpos( $contents, '# BEGIN ' . self::MARKER ) && false !== strpos( $contents, '.webp [NC,T=image/webp' );
	}
}
