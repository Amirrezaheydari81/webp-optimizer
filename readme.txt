=== WebP Optimizer ===
Contributors: amirrezaheydari81
Author: امیررضا حیدری
Author URI: https://github.com/Amirrezaheydari81/
Tags: webp, images, performance, optimization, woocommerce
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Converts JPEG and PNG images to WebP and serves them to browsers that support WebP — without touching the originals.

== Description ==

* Converts every JPEG/PNG of the Media Library, including all registered sizes (WordPress, WooCommerce, theme sizes) and the pre-scaling original.
* Converts new uploads, edited images and regenerated thumbnails automatically.
* Uses Imagick when available, otherwise GD. Preserves PNG transparency, dimensions and EXIF orientation. Skips animated PNGs and corrupted files.
* WebP files are stored next to the originals: `photo.jpg` → `photo.jpg.webp`. Originals are never modified or deleted.
* Bulk conversion with a resumable job: scan, start, pause, resume, cancel, retry failed, regenerate missing. Progress survives reloads and server restarts. Concurrent runs are prevented with a database lock.
* Serving:
  * WordPress image API filters (`image_downsize`, `wp_get_attachment_url`, `wp_get_attachment_image`, `wp_calculate_image_srcset`, `wp_prepare_attachment_for_js`, `wp_content_img_tag`).
  * HTML optimization of the final page with the WordPress HTML API (src, srcset, data-src, data-srcset, other lazy-load attributes, link preload).
  * CSS background images in inline styles and `<style>` blocks; optional rewritten copies of local stylesheets (Elementor).
  * Optional Apache/LiteSpeed content negotiation rules in `uploads/.htaccess`.
* WebP URLs are only emitted for local images whose WebP file exists, and only to browsers that support WebP (Accept header, optional User-Agent fallback for Safari). Responses send `Vary: Accept`; LiteSpeed Cache gets a separate cache variant.
* Admin dashboard (WebP Optimizer menu), Media Library column, diagnostics and log.
* WP-CLI: `wp webp-optimizer status|scan|convert|regenerate|clear-cache`.

== Frequently Asked Questions ==

= What happens with browsers that do not support WebP? =
They receive the original JPEG/PNG URLs. The decision is made per request; page caches keep the variants apart.

= What if a WebP file is missing? =
The original URL is used. WebP URLs are only written after checking the file exists on disk.

= Does it create attachments for WebP files? =
No. WebP files are siblings of the originals and are not registered as attachments, so no duplicate media or attachment pages are created.

= Nginx? =
PHP delivery works on every server. For server-level negotiation on Nginx, see the snippet in Tools → Diagnostics.

== Changelog ==

= 1.1.0 =
* Persian (fa_IR) translation.
* Tools: delete all generated WebP files in resumable batches.
* Uninstall option now also sweeps the uploads directory for leftover WebP files.

= 1.0.0 =
* Initial release.
