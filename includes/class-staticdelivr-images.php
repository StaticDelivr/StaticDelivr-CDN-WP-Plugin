<?php
/**
 * StaticDelivr CDN Image Optimization Handler
 *
 * Handles image optimization and CDN delivery for uploaded images.
 * Rewrites image URLs to use StaticDelivr's image optimization service.
 *
 * @package StaticDelivr
 * @since   1.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class StaticDelivr_Images
 *
 * Handles image optimization and URL rewriting for the CDN.
 *
 * @since 1.2.0
 */
class StaticDelivr_Images {

	/**
	 * Supported image extensions for optimization.
	 *
	 * @var array<int, string>
	 */
	private $image_extensions = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'tiff' );

	/**
	 * Failure tracker instance.
	 *
	 * @var StaticDelivr_Failure_Tracker
	 */
	private $failure_tracker;

	/**
	 * Singleton instance.
	 *
	 * @var StaticDelivr_Images|null
	 */
	private static $instance = null;

	/**
	 * Get singleton instance.
	 *
	 * @return StaticDelivr_Images
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 *
	 * Sets up hooks for image optimization.
	 */
	private function __construct() {
		$this->failure_tracker = StaticDelivr_Failure_Tracker::get_instance();

		/**
		 * IMAGE REWRITING ARCHITECTURE NOTE:
		 * We do NOT hook into 'wp_get_attachment_url'.
		 *
		 * Hooking into the base attachment URL causes WordPress core logic (like image_downsize)
		 * to attempt to calculate thumbnail paths by editing our complex CDN query string.
		 * This results in mangled "Malformed" URLs.
		 *
		 * By only hooking into final output filters, we ensure WordPress performs its internal
		 * "Path Math" on clean local URLs before we convert the final result to CDN format.
		 */
		add_filter( 'wp_get_attachment_image_src', array( $this, 'rewrite_attachment_image_src' ), 10, 4 );
		add_filter( 'wp_calculate_image_srcset', array( $this, 'rewrite_image_srcset' ), 10, 5 );
		add_filter( 'wp_get_attachment_image_attributes', array( $this, 'restore_attachment_srcset' ), 10, 3 );
		add_filter( 'the_content', array( $this, 'rewrite_content_images' ), 99 );
		add_filter( 'post_thumbnail_html', array( $this, 'rewrite_thumbnail_html' ), 10, 5 );
		add_filter( 'wp_get_attachment_url', array( $this, 'rewrite_attachment_url' ), 10, 2 );
	}

	/**
	 * Check if image optimization is enabled.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		/**
		 * Always disable for the admin dashboard and REST API requests.
		 * Gutenberg loads media via the REST API, which is not caught by is_admin().
		 * This prevents "Broken Image" icons and CORS issues in the post editor.
		 */
		if ( is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}

		// Stay out of the Customizer, like the editor (see StaticDelivr::is_customizer()).
		if ( StaticDelivr::is_customizer() ) {
			return false;
		}

		return (bool) get_option( STATICDELIVR_PREFIX . 'images_enabled', true );
	}

	/**
	 * Get image optimization quality setting.
	 *
	 * @return int
	 */
	public function get_image_quality() {
		return (int) get_option( STATICDELIVR_PREFIX . 'image_quality', 80 );
	}

	/**
	 * Get image optimization format setting.
	 *
	 * @return string
	 */
	public function get_image_format() {
		return get_option( STATICDELIVR_PREFIX . 'image_format', 'webp' );
	}

	/**
	 * Check if a URL is routable from the internet.
	 *
	 * Localhost and private IPs cannot be fetched by the CDN.
	 *
	 * @param string $url URL to check.
	 * @return bool True if URL is publicly accessible.
	 */
	public function is_url_routable( $url ) {
		$bypass_localhost = get_option( STATICDELIVR_PREFIX . 'bypass_localhost', false );
		if ( $bypass_localhost ) {
			$this->debug_log( 'Localhost bypass enabled - treating URL as routable: ' . $url );
			return true;
		}

		$host = wp_parse_url( $url, PHP_URL_HOST );

		if ( empty( $host ) ) {
			$this->debug_log( 'URL has no host: ' . $url );
			return false;
		}

		$localhost_patterns = array( 'localhost', '127.0.0.1', '::1', '.local', '.test', '.dev', '.localhost' );

		foreach ( $localhost_patterns as $pattern ) {
			if ( $host === $pattern || substr( $host, -strlen( $pattern ) ) === $pattern ) {
				$this->debug_log( 'URL is localhost/dev environment: ' . $url );
				return false;
			}
		}

		return true;
	}

	/**
	 * Build StaticDelivr image CDN URL.
	 *
	 * @param string   $original_url The original image URL.
	 * @param int|null $width        Optional width.
	 * @param int|null $height       Optional height.
	 * @return string The CDN URL or original if not optimizable.
	 */
	public function build_image_cdn_url( $original_url, $width = null, $height = null ) {
		if ( empty( $original_url ) ) {
			return $original_url;
		}

		$this->debug_log( '--- Processing Image URL ---' );
		$this->debug_log( 'Input URL: ' . $original_url );

		// 1. Skip if already a StaticDelivr URL
		if ( strpos( $original_url, 'cdn.staticdelivr.com' ) !== false ) {
			$this->debug_log( 'Skipped: URL already belongs to StaticDelivr domain.' );
			return $original_url;
		}

		// 2. Normalize relative/protocol-relative URLs
		if ( strpos( $original_url, '//' ) === 0 ) {
			$original_url = 'https:' . $original_url;
		} elseif ( strpos( $original_url, '/' ) === 0 ) {
			$original_url = home_url( $original_url );
		}

		// 3. Check routability (localhost check)
		if ( ! $this->is_url_routable( $original_url ) ) {
			$this->debug_log( 'Skipped: URL is not routable from the internet.' );
			return $original_url;
		}

		// 4. Check failure cache
		if ( $this->failure_tracker->is_image_blocked( $original_url ) ) {
			$this->debug_log( 'Skipped: URL is currently blocked due to previous CDN failures.' );
			return $original_url;
		}

		// 5. Validate extension
		$path = wp_parse_url( $original_url, PHP_URL_PATH );
		if ( ! $path ) {
			$this->debug_log( 'Skipped: Could not parse URL path.' );
			return $original_url;
		}

		$extension = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		if ( ! in_array( $extension, $this->image_extensions, true ) ) {
			$this->debug_log( 'Skipped: Extension not supported for optimization (' . $extension . ').' );
			return $original_url;
		}

		// 6. Build the CDN URL
		$params = array( 'url' => $original_url );

		$quality = $this->get_image_quality();
		if ( $quality < 100 ) {
			$params['q'] = $quality; }

		$format = $this->get_image_format();
		if ( 'auto' !== $format ) {
			$params['format'] = $format; }

		if ( $width ) {
			$params['w'] = (int) $width; }
		if ( $height ) {
			$params['h'] = (int) $height; }

		$cdn_url = STATICDELIVR_IMG_CDN_BASE . '?' . http_build_query( $params );
		$this->debug_log( 'Success: CDN URL created -> ' . $cdn_url );

		return $cdn_url;
	}

	/**
	 * Log debug message if debug mode is enabled.
	 *
	 * @param string $message Debug message to log.
	 */
	private function debug_log( $message ) {
		if ( ! get_option( STATICDELIVR_PREFIX . 'debug_mode', false ) ) {
			return;
		}
		error_log( '[StaticDelivr Images] ' . $message );
	}

	/**
	 * Rewrite attachment image src array.
	 *
	 * @param array  $image         The image src array.
	 * @param int    $attachment_id The attachment ID.
	 * @param string $size          The image size.
	 * @param bool   $icon          Whether this is an icon.
	 */
	public function rewrite_attachment_image_src( $image, $attachment_id, $size, $icon ) {
		if ( ! $this->is_enabled() || ! $image || ! is_array( $image ) ) {
			return $image;
		}
		$image[0] = $this->build_image_cdn_url( $image[0], $image[1] ?? null, $image[2] ?? null );
		return $image;
	}

	/**
	 * Rewrite image srcset URLs.
	 *
	 * @param array $sources     The srcset sources array.
	 * @param array $size_array  The size array.
	 * @param array $image_src   The image src array.
	 * @param array $image_meta  The image metadata.
	 * @param int   $attachment_id The attachment ID.
	 */
	public function rewrite_image_srcset( $sources, $size_array, $image_src, $image_meta, $attachment_id ) {
		if ( ! $this->is_enabled() || ! is_array( $sources ) ) {
			return $sources;
		}
		foreach ( $sources as $width => &$source ) {
			if ( isset( $source['url'] ) ) {
				$source['url'] = $this->build_image_cdn_url( $source['url'], (int) $width );
			}
		}
		return $sources;
	}

	/**
	 * Restore srcset and sizes on images output by wp_get_attachment_image().
	 *
	 * WordPress only builds a srcset when the image src contains the upload path
	 * of one of the attachment's files. By the time it checks, our
	 * wp_get_attachment_image_src filter has already turned the src into a CDN URL,
	 * where that path is URL-encoded in the query string, so the check fails and no
	 * srcset is output. Featured images and theme images then load at full size on
	 * every device. This rebuilds srcset and sizes from the local URL; the
	 * wp_calculate_image_srcset filter still points every candidate at the CDN.
	 *
	 * @since 2.5.3
	 *
	 * @param array        $attr       Attributes for the image markup.
	 * @param WP_Post|null $attachment Image attachment post.
	 * @param string|int[] $size       Requested image size.
	 * @return array
	 */
	public function restore_attachment_srcset( $attr, $attachment, $size ) {
		if ( ! $this->is_enabled() || ! is_array( $attr ) || ! empty( $attr['srcset'] ) || ! $attachment instanceof WP_Post ) {
			return $attr;
		}

		// Only images whose src we rewrote lose their srcset.
		if ( empty( $attr['src'] ) || strpos( $attr['src'], 'cdn.staticdelivr.com' ) === false ) {
			return $attr;
		}

		$image_meta = wp_get_attachment_metadata( $attachment->ID );
		$image      = image_downsize( $attachment->ID, $size ); // Not filtered by us: local URL and dimensions.

		if ( ! is_array( $image_meta ) || ! $image ) {
			return $attr;
		}

		$size_array = array( absint( $image[1] ), absint( $image[2] ) );
		$srcset     = wp_calculate_image_srcset( $size_array, $image[0], $image_meta, $attachment->ID );
		$sizes      = empty( $attr['sizes'] ) ? wp_calculate_image_sizes( $size_array, $image[0], $image_meta, $attachment->ID ) : $attr['sizes'];

		if ( ! $srcset || ! $sizes ) {
			return $attr;
		}

		$attr['srcset'] = $srcset;
		$attr['sizes']  = $sizes;

		// Like core, prefix "auto" to sizes on lazy-loaded images (WordPress 6.7+).
		if ( function_exists( 'wp_sizes_attribute_includes_valid_auto' ) && isset( $attr['loading'] ) && 'lazy' === $attr['loading'] ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter, applied as core does.
			$add_auto_sizes = apply_filters( 'wp_img_tag_add_auto_sizes', true );

			if ( $add_auto_sizes && ! wp_sizes_attribute_includes_valid_auto( $attr['sizes'] ) ) {
				$attr['sizes'] = 'auto, ' . $attr['sizes'];
			}
		}

		return $attr;
	}

	/**
	 * Pass-through for the raw attachment URL.
	 * We no longer rewrite here to prevent core Path Math corruption.
	 *
	 * @param string $url           The attachment URL.
	 * @param int    $attachment_id The attachment ID.
	 */
	public function rewrite_attachment_url( $url, $attachment_id ) {
		return $url;
	}

	/**
	 * Rewrite image URLs in post content.
	 *
	 * @param string $content The post content.
	 */
	public function rewrite_content_images( $content ) {
		if ( ! $this->is_enabled() || empty( $content ) ) {
			return $content;
		}

		// Match img tags robustly (handles > symbols inside attributes like alt text).
		$content = preg_replace_callback( '/<img\s+.*?>/is', array( $this, 'rewrite_img_tag' ), $content );

		// Match background-image in inline styles.
		$content = preg_replace_callback(
			'/background(-image)?\s*:\s*url\s*\([\'"]?([^\'")\s]+)[\'"]?\)/i',
			array( $this, 'rewrite_background_image' ),
			$content
		);

		return $content;
	}

	/**
	 * Rewrite a single img tag found in content.
	 *
	 * @param array $matches The preg_replace_callback matches.
	 */
	public function rewrite_img_tag( $matches ) {
		$img_tag = $matches[0];

		if ( strpos( $img_tag, 'cdn.staticdelivr.com' ) !== false ) {
			return $img_tag;
		}

		if ( preg_match( '/src=["\']data:/i', $img_tag ) || preg_match( '/\.svg["\'\s>]/i', $img_tag ) ) {
			return $img_tag;
		}

		$width  = preg_match( '/width=["\']?(\d+)/i', $img_tag, $w_match ) ? (int) $w_match[1] : null;
		$height = preg_match( '/height=["\']?(\d+)/i', $img_tag, $h_match ) ? (int) $h_match[1] : null;

		// Smart Attribute Injection: If dimensions are missing, try to find them via the WP ID class.
		if ( ( ! $width || ! $height )
			&& preg_match( '/wp-image-([0-9]+)/i', $img_tag, $id_match )
			&& preg_match( '/\ssrc=["\']([^"\']+)["\']/i', $img_tag, $src_match ) ) {
			$attachment_id = (int) $id_match[1];
			$meta          = wp_get_attachment_metadata( $attachment_id );

			/*
			 * Use the dimensions of the file actually in src, not the full-size image.
			 * A cropped thumbnail (e.g. photo-150x150.jpg) would otherwise get the
			 * original's dimensions and be displayed, and fetched, at full size.
			 * If src matches none of the attachment's files, leave the tag alone.
			 */
			$dimensions = is_array( $meta ) ? wp_image_src_get_dimensions( $src_match[1], $meta, $attachment_id ) : false;

			if ( $dimensions ) {
				if ( ! $width && ! empty( $dimensions[0] ) ) {
					$width   = $dimensions[0];
					$img_tag = str_replace( '<img', '<img width="' . esc_attr( $width ) . '"', $img_tag );
				}
				if ( ! $height && ! empty( $dimensions[1] ) ) {
					$height  = $dimensions[1];
					$img_tag = str_replace( '<img', '<img height="' . esc_attr( $height ) . '"', $img_tag );
				}
			}
		}

		return preg_replace_callback(
			'/src=["\']([^"\']+)["\']/i',
			function ( $src_match ) use ( $width, $height ) {
				$original_src = $src_match[1];
				$cdn_src      = $this->build_image_cdn_url( $original_src, $width, $height );

				if ( $cdn_src !== $original_src ) {
					return 'src="' . esc_attr( $cdn_src ) . '" data-original-src="' . esc_attr( $original_src ) . '"';
				}
				return $src_match[0];
			},
			$img_tag
		);
	}

	/**
	 * Rewrite background-image URL.
	 *
	 * @param array $matches The preg_replace_callback matches.
	 */
	public function rewrite_background_image( $matches ) {
		$url = $matches[2];
		if ( strpos( $url, 'cdn.staticdelivr.com' ) !== false || strpos( $url, 'data:' ) === 0 ) {
			return $matches[0];
		}
		$cdn_url = $this->build_image_cdn_url( $url );
		return str_replace( $url, $cdn_url, $matches[0] );
	}

	/**
	 * Pass-through for post thumbnails.
	 * Handled more efficiently by attachment filters.
	 *
	 * @param string $html          The thumbnail HTML.
	 * @param int    $post_id       The post ID.
	 * @param int    $thumbnail_id  The thumbnail ID.
	 * @param string $size          The image size.
	 * @param array  $attr          The image attributes.
	 */
	public function rewrite_thumbnail_html( $html, $post_id, $thumbnail_id, $size, $attr ) {
		return $html;
	}
}
