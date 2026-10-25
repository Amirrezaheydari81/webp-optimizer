<?php
/**
 * Compatibility diagnostics.
 *
 * @package WebPOptimizer
 */

namespace WebPOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Checks the environment, runs a real conversion self-test and verifies frontend
 * delivery over HTTP (WebP and non-WebP clients).
 */
final class Diagnostics {

	const TRANSIENT = 'webpo_diagnostics';

	/**
	 * Known plugins that convert or serve WebP/next-gen images.
	 */
	const OPTIMIZERS = array(
		'pdev-image-optimizer/pdev-image-optimizer.php'          => 'PDEV Image Optimizer',
		'webp-express/webp-express.php'                          => 'WebP Express',
		'ewww-image-optimizer/ewww-image-optimizer.php'          => 'EWWW Image Optimizer',
		'wp-smushit/wp-smush.php'                                => 'Smush',
		'imagify/imagify.php'                                    => 'Imagify',
		'shortpixel-image-optimiser/wp-shortpixel.php'           => 'ShortPixel',
		'webp-converter-for-media/webp-converter-for-media.php'  => 'Converter for Media',
		'optimole-wp/optimole-wp.php'                            => 'Optimole',
		'performance-lab/load.php'                               => 'Performance Lab (Modern Image Formats)',
	);

	/**
	 * Known page cache plugins.
	 */
	const PAGE_CACHES = array(
		'litespeed-cache/litespeed-cache.php'   => 'LiteSpeed Cache',
		'wp-rocket/wp-rocket.php'               => 'WP Rocket',
		'w3-total-cache/w3-total-cache.php'     => 'W3 Total Cache',
		'wp-super-cache/wp-cache.php'           => 'WP Super Cache',
		'wp-fastest-cache/wpFastestCache.php'   => 'WP Fastest Cache',
		'sg-cachepress/sg-cachepress.php'       => 'SiteGround Optimizer',
	);

	/**
	 * Repository.
	 *
	 * @var Repository
	 */
	private $repository;

	/**
	 * Converter.
	 *
	 * @var Converter
	 */
	private $converter;

	/**
	 * Constructor.
	 *
	 * @param Repository $repository Repository.
	 * @param Converter  $converter  Converter.
	 */
	public function __construct( Repository $repository, Converter $converter ) {
		$this->repository = $repository;
		$this->converter  = $converter;
	}

	/**
	 * Runs all checks.
	 *
	 * @return array<int,array{group:string,label:string,status:string,value:string,help:string}>
	 */
	public function run() {
		$checks = array_merge(
			$this->environment(),
			$this->engines(),
			$this->filesystem(),
			$this->self_test(),
			$this->conflicts(),
			$this->delivery()
		);

		set_transient( self::TRANSIENT, array( 'time' => time(), 'checks' => $checks ), DAY_IN_SECONDS );
		return $checks;
	}

	/**
	 * Last stored result.
	 *
	 * @return array|null
	 */
	public static function last() {
		$last = get_transient( self::TRANSIENT );
		return is_array( $last ) ? $last : null;
	}

	/**
	 * PHP/WordPress/server checks.
	 *
	 * @return array
	 */
	private function environment() {
		global $wp_version;
		$group  = __( 'Environment', 'webp-optimizer' );
		$memory = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		$time   = (int) ini_get( 'max_execution_time' );

		return array(
			$this->check( $group, __( 'PHP version', 'webp-optimizer' ), version_compare( PHP_VERSION, '7.4', '>=' ) ? 'ok' : 'error', PHP_VERSION ),
			$this->check( $group, __( 'WordPress version', 'webp-optimizer' ), version_compare( $wp_version, '6.2', '>=' ) ? 'ok' : 'error', $wp_version, __( 'WordPress 6.2+ is required for the HTML API.', 'webp-optimizer' ) ),
			$this->check( $group, __( 'Web server', 'webp-optimizer' ), 'info', isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : __( 'Unknown', 'webp-optimizer' ) ),
			$this->check( $group, __( 'PHP memory limit', 'webp-optimizer' ), ( $memory <= 0 || $memory >= 256 * MB_IN_BYTES ) ? 'ok' : 'warning', (string) ini_get( 'memory_limit' ), __( 'At least 256M is recommended for large images with GD.', 'webp-optimizer' ) ),
			$this->check( $group, __( 'Max execution time', 'webp-optimizer' ), ( 0 === $time || $time >= 30 ) ? 'ok' : 'warning', 0 === $time ? __( 'Unlimited', 'webp-optimizer' ) : $time . 's', __( 'Batches adapt to the limit automatically.', 'webp-optimizer' ) ),
			$this->check(
				$group,
				__( 'WP-Cron', 'webp-optimizer' ),
				( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ? 'warning' : 'ok',
				( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ? __( 'Disabled (DISABLE_WP_CRON)', 'webp-optimizer' ) : __( 'Enabled', 'webp-optimizer' ),
				__( 'Background conversion of uploads and bulk jobs relies on WP-Cron or a real cron calling wp-cron.php.', 'webp-optimizer' )
			),
		);
	}

	/**
	 * Engine availability.
	 *
	 * @return array
	 */
	private function engines() {
		$group  = __( 'Image engines', 'webp-optimizer' );
		$engine = $this->converter->engine();

		return array(
			$this->check( $group, 'Imagick WebP', Engine_Imagick::is_available() ? 'ok' : 'info', Engine_Imagick::is_available() ? __( 'Available', 'webp-optimizer' ) : __( 'Not available', 'webp-optimizer' ) ),
			$this->check( $group, 'GD WebP', Engine_Gd::is_available() ? 'ok' : 'info', Engine_Gd::is_available() ? __( 'Available', 'webp-optimizer' ) : __( 'Not available', 'webp-optimizer' ) ),
			$this->check( $group, __( 'Active engine', 'webp-optimizer' ), $engine ? 'ok' : 'error', $engine ? $engine->name() : __( 'None', 'webp-optimizer' ), __( 'Install the Imagick or GD extension with WebP support.', 'webp-optimizer' ) ),
			$this->check( $group, __( 'EXIF orientation support', 'webp-optimizer' ), ( function_exists( 'exif_read_data' ) || Engine_Imagick::is_available() ) ? 'ok' : 'warning', function_exists( 'exif_read_data' ) ? __( 'Available', 'webp-optimizer' ) : __( 'exif extension missing', 'webp-optimizer' ) ),
		);
	}

	/**
	 * File system checks.
	 *
	 * @return array
	 */
	private function filesystem() {
		$group    = __( 'File system and database', 'webp-optimizer' );
		$writable = wp_is_writable( Paths::uploads()['basedir'] );
		$table    = Installer::table_exists();

		return array(
			$this->check( $group, __( 'Uploads directory writable', 'webp-optimizer' ), $writable ? 'ok' : 'error', $writable ? __( 'Yes', 'webp-optimizer' ) : __( 'No', 'webp-optimizer' ) ),
			$this->check( $group, __( 'Status table', 'webp-optimizer' ), $table ? 'ok' : 'error', $table ? sprintf( /* translators: %s: number of rows */ __( 'Present (%s files tracked)', 'webp-optimizer' ), number_format_i18n( $this->repository->stats()['total'] ) ) : __( 'Missing — deactivate and reactivate the plugin', 'webp-optimizer' ) ),
			$this->check(
				$group,
				__( 'Server rewrite rules (optional)', 'webp-optimizer' ),
				Settings::value( 'server_rewrite' ) ? ( Htaccess::is_installed() ? 'ok' : 'warning' ) : 'info',
				Settings::value( 'server_rewrite' ) ? ( Htaccess::is_installed() ? __( 'Installed in uploads/.htaccess', 'webp-optimizer' ) : __( 'Enabled but not installed (server or permissions)', 'webp-optimizer' ) ) : __( 'Disabled (PHP delivery is used)', 'webp-optimizer' ),
				Htaccess::server_supported() ? '' : __( 'Nginx: add this to the server block — ', 'webp-optimizer' ) . Htaccess::nginx_rules()
			),
		);
	}

	/**
	 * Converts a generated JPEG and a transparent PNG and verifies the output.
	 *
	 * @return array
	 */
	private function self_test() {
		$group = __( 'Conversion self-test', 'webp-optimizer' );
		$dir   = Paths::cache_dir() . '/selftest';

		if ( ! function_exists( 'imagecreatetruecolor' ) ) {
			return array( $this->check( $group, __( 'Self-test', 'webp-optimizer' ), 'warning', __( 'GD functions are required to generate test images.', 'webp-optimizer' ) ) );
		}
		if ( ! wp_mkdir_p( $dir ) ) {
			return array( $this->check( $group, __( 'Self-test', 'webp-optimizer' ), 'error', __( 'Could not create a test directory in uploads.', 'webp-optimizer' ) ) );
		}

		$jpeg = $dir . '/test.jpg';
		$png  = $dir . '/test.png';

		$image = imagecreatetruecolor( 64, 48 );
		imagefilledrectangle( $image, 0, 0, 63, 47, imagecolorallocate( $image, 200, 30, 30 ) );
		imagejpeg( $image, $jpeg, 90 );
		imagedestroy( $image );

		$image = imagecreatetruecolor( 40, 40 );
		imagealphablending( $image, false );
		imagesavealpha( $image, true );
		imagefilledrectangle( $image, 0, 0, 39, 39, imagecolorallocatealpha( $image, 0, 0, 0, 127 ) );
		imagefilledrectangle( $image, 20, 20, 39, 39, imagecolorallocatealpha( $image, 0, 120, 255, 0 ) );
		imagepng( $image, $png );
		imagedestroy( $image );

		$jpeg_result = $this->converter->convert_file( $jpeg, true );
		$png_result  = $this->converter->convert_file( $png, true );

		$alpha_ok = false;
		if ( Repository::CONVERTED === $png_result['status'] && function_exists( 'imagecreatefromwebp' ) ) {
			$webp = @imagecreatefromwebp( Paths::webp_path( $png ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( $webp ) {
				$transparent = ( imagecolorat( $webp, 2, 2 ) >> 24 ) & 0x7F;
				$opaque      = ( imagecolorat( $webp, 30, 30 ) >> 24 ) & 0x7F;
				$alpha_ok    = $transparent > 120 && $opaque < 8;
				imagedestroy( $webp );
			}
		}

		foreach ( array( $jpeg, $png, Paths::webp_path( $jpeg ), Paths::webp_path( $png ) ) as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir

		return array(
			$this->check(
				$group,
				__( 'JPEG to WebP', 'webp-optimizer' ),
				Repository::CONVERTED === $jpeg_result['status'] ? 'ok' : 'error',
				Repository::CONVERTED === $jpeg_result['status'] ? sprintf( '%s → %s', size_format( $jpeg_result['original_size'] ), size_format( $jpeg_result['webp_size'] ) ) : $jpeg_result['message']
			),
			$this->check(
				$group,
				__( 'PNG transparency preserved', 'webp-optimizer' ),
				$alpha_ok ? 'ok' : 'error',
				$alpha_ok ? __( 'Yes', 'webp-optimizer' ) : ( $png_result['message'] ? $png_result['message'] : __( 'Alpha channel lost', 'webp-optimizer' ) )
			),
		);
	}

	/**
	 * Conflicting plugins and caches.
	 *
	 * @return array
	 */
	private function conflicts() {
		$group  = __( 'Compatibility', 'webp-optimizer' );
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$checks = array();

		$found = array();
		foreach ( self::OPTIMIZERS as $file => $name ) {
			if ( in_array( $file, $active, true ) ) {
				$found[] = $name;
			}
		}

		$help = __( 'Several optimizers converting the same images waste CPU and disk space. WebP Optimizer works alongside them (it uses its own file names), but disabling duplicate WebP conversion in the other plugin is recommended.', 'webp-optimizer' );
		$pdev = get_option( 'pdev_image_optimizer_settings' );
		if ( in_array( 'pdev-image-optimizer/pdev-image-optimizer.php', $active, true ) && is_array( $pdev ) && ! empty( $pdev['auto_conversion'] ) ) {
			$help .= ' ' . __( 'PDEV Image Optimizer has automatic conversion enabled.', 'webp-optimizer' );
		}

		$checks[] = $this->check( $group, __( 'Other image optimizers', 'webp-optimizer' ), $found ? 'warning' : 'ok', $found ? implode( ', ', $found ) : __( 'None detected', 'webp-optimizer' ), $found ? $help : '' );

		$caches = array();
		foreach ( self::PAGE_CACHES as $file => $name ) {
			if ( in_array( $file, $active, true ) ) {
				$caches[] = $name;
			}
		}
		$checks[] = $this->check(
			$group,
			__( 'Page cache', 'webp-optimizer' ),
			'info',
			$caches ? implode( ', ', $caches ) : __( 'None detected', 'webp-optimizer' ),
			__( 'Pages differ for WebP and non-WebP browsers. The plugin sends "Vary: Accept" and registers a LiteSpeed Cache vary. Caches that ignore Vary must be configured to keep a separate WebP cache.', 'webp-optimizer' )
		);

		$checks[] = $this->check(
			$group,
			'WooCommerce',
			class_exists( 'WooCommerce' ) ? 'ok' : 'info',
			class_exists( 'WooCommerce' ) ? __( 'Active — product, gallery, variation and cart images use the WordPress image API and are covered.', 'webp-optimizer' ) : __( 'Not active', 'webp-optimizer' )
		);

		$checks[] = $this->check(
			$group,
			'Elementor',
			defined( 'ELEMENTOR_VERSION' ) ? 'ok' : 'info',
			defined( 'ELEMENTOR_VERSION' ) ? __( 'Active — widget images are covered; enable "Optimize local stylesheet files" for background images in Elementor CSS files.', 'webp-optimizer' ) : __( 'Not active', 'webp-optimizer' )
		);

		return $checks;
	}

	/**
	 * HTTP checks of real responses.
	 *
	 * @return array
	 */
	private function delivery() {
		$group  = __( 'Frontend delivery', 'webp-optimizer' );
		$checks = array();
		$chrome = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';

		$sample = $this->repository->converted_after( 0, 1 );
		if ( $sample ) {
			$url      = set_url_scheme( Paths::uploads()['baseurl'] . '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $sample[0]->rel_path ) ) ) . Paths::WEBP_SUFFIX );
			$response = $this->request( $url, array( 'Accept' => 'image/webp,*/*' ) );
			$type     = is_wp_error( $response ) ? '' : (string) wp_remote_retrieve_header( $response, 'content-type' );
			$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$checks[] = $this->check(
				$group,
				__( 'WebP file served with correct MIME type', 'webp-optimizer' ),
				( 200 === $code && false !== stripos( $type, 'image/webp' ) ) ? 'ok' : 'warning',
				is_wp_error( $response ) ? $response->get_error_message() : sprintf( 'HTTP %d, %s', $code, $type ? $type : __( 'no content type', 'webp-optimizer' ) ),
				__( 'If the MIME type is wrong, add "AddType image/webp .webp" (Apache) or "image/webp webp;" to mime.types (Nginx).', 'webp-optimizer' )
			);
		} else {
			$checks[] = $this->check( $group, __( 'WebP file served with correct MIME type', 'webp-optimizer' ), 'info', __( 'No converted images yet.', 'webp-optimizer' ) );
		}

		if ( ! Settings::delivery_enabled() ) {
			$checks[] = $this->check( $group, __( 'Frontend HTML', 'webp-optimizer' ), 'warning', __( 'All delivery options are disabled in Settings.', 'webp-optimizer' ) );
			return $checks;
		}

		$home = home_url( '/' );
		$webp = $this->request( $home, array( 'Accept' => 'text/html,application/xhtml+xml,image/avif,image/webp,*/*;q=0.8', 'User-Agent' => $chrome ) );
		if ( is_wp_error( $webp ) ) {
			$checks[] = $this->check( $group, __( 'Homepage (WebP browser)', 'webp-optimizer' ), 'warning', $webp->get_error_message(), __( 'The site could not request itself (loopback). Check the frontend manually.', 'webp-optimizer' ) );
			return $checks;
		}

		$analysis = $this->analyze_html( (string) wp_remote_retrieve_body( $webp ) );
		$checks[] = $this->check(
			$group,
			__( 'Homepage (WebP browser)', 'webp-optimizer' ),
			$analysis['webp'] > 0 && 0 === $analysis['missing'] ? 'ok' : ( $analysis['missing'] > 0 ? 'error' : 'warning' ),
			sprintf(
				/* translators: 1: WebP URL count, 2: missing count, 3: remaining JPEG/PNG count */
				__( '%1$d WebP URLs (%2$d missing on disk), %3$d JPEG/PNG URLs left', 'webp-optimizer' ),
				$analysis['webp'],
				$analysis['missing'],
				$analysis['original']
			),
			__( 'Remaining JPEG/PNG URLs are images without a WebP version yet, excluded files or external images.', 'webp-optimizer' )
		);

		$vary     = (string) wp_remote_retrieve_header( $webp, 'vary' );
		$checks[] = $this->check( $group, __( 'Vary header on HTML', 'webp-optimizer' ), false !== stripos( $vary, 'accept' ) ? 'ok' : 'warning', $vary ? $vary : __( 'missing', 'webp-optimizer' ), __( 'A page cache or CDN in front of PHP may strip or replace it.', 'webp-optimizer' ) );

		$plain = $this->request( $home, array( 'Accept' => 'text/html', 'User-Agent' => 'Mozilla/4.0 (compatible; MSIE 8.0; Windows NT 6.1)' ) );
		if ( ! is_wp_error( $plain ) ) {
			$plain_analysis = $this->analyze_html( (string) wp_remote_retrieve_body( $plain ) );
			$checks[]       = $this->check(
				$group,
				__( 'Homepage (browser without WebP)', 'webp-optimizer' ),
				0 === $plain_analysis['webp'] ? 'ok' : 'error',
				sprintf( /* translators: %d: count */ __( '%d WebP URLs (must be 0)', 'webp-optimizer' ), $plain_analysis['webp'] ),
				__( 'If WebP URLs appear here, a page cache is serving WebP markup to every browser.', 'webp-optimizer' )
			);
		}

		return $checks;
	}

	/**
	 * Counts upload image URLs in HTML and verifies every WebP URL exists on disk.
	 *
	 * @param string $html HTML.
	 * @return array{webp:int,missing:int,original:int}
	 */
	public function analyze_html( $html ) {
		// URLs inside JSON (structured data, data attributes) use \/ and \uXXXX escapes.
		$html = str_replace( '\/', '/', $html );
		$html = (string) preg_replace_callback(
			'/\\\\u([0-9a-fA-F]{4})/',
			static function ( $m ) {
				return html_entity_decode( '&#x' . $m[1] . ';', ENT_QUOTES, 'UTF-8' );
			},
			$html
		);
		$base     = preg_quote( Paths::uploads()['base_path'] . '/', '#' );
		$result   = array(
			'webp'     => 0,
			'missing'  => 0,
			'original' => 0,
		);
		$checked  = array();

		if ( preg_match_all( '#' . $base . '[^\s"\'()<>,]+?\.(?:jpe?g|png)(\.webp)?(?=[\s"\'()<>,?]|&quot;|$)#i', $html, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				if ( empty( $match[1] ) ) {
					++$result['original'];
					continue;
				}
				++$result['webp'];
				$url = $match[0];
				if ( isset( $checked[ $url ] ) ) {
					$result['missing'] += $checked[ $url ] ? 0 : 1;
					continue;
				}
				$relative        = Paths::url_to_relative( substr( $url, 0, -strlen( Paths::WEBP_SUFFIX ) ) );
				$absolute        = null === $relative ? null : Paths::to_absolute( $relative );
				$checked[ $url ] = null !== $absolute && is_file( Paths::webp_path( $absolute ) );
				if ( ! $checked[ $url ] ) {
					++$result['missing'];
				}
			}
		}

		return $result;
	}

	/**
	 * Loopback request.
	 *
	 * @param string $url     URL.
	 * @param array  $headers Headers.
	 * @return array|\WP_Error
	 */
	private function request( $url, array $headers ) {
		return wp_remote_get(
			$url,
			array(
				'timeout'     => 25,
				'redirection' => 3,
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter.
				'headers'     => array_merge( array( 'Cache-Control' => 'no-cache' ), $headers ),
			)
		);
	}

	/**
	 * Builds a check row.
	 *
	 * @param string $group  Group.
	 * @param string $label  Label.
	 * @param string $status ok|warning|error|info.
	 * @param string $value  Value.
	 * @param string $help   Help.
	 * @return array
	 */
	private function check( $group, $label, $status, $value, $help = '' ) {
		return array(
			'group'  => $group,
			'label'  => $label,
			'status' => $status,
			'value'  => (string) $value,
			'help'   => 'ok' === $status ? '' : (string) $help,
		);
	}
}
