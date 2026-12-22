<?php
/**
 * Manages the # BEGIN Slash Image / # END Slash Image block in the site's
 * root .htaccess. Apply / remove are explicit (button-driven), never automatic
 * on settings save.
 *
 * @package SlashImage
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Slash_Image_Htaccess {

	const MARKER = 'Slash Image';

	public static function rules() {
		return array(
			'<IfModule mod_rewrite.c>',
			'RewriteEngine On',
			'RewriteCond %{HTTP_ACCEPT} image/avif',
			'RewriteCond %{REQUEST_FILENAME}.avif -f',
			'RewriteRule ^(.+)\.(jpe?g|png|gif)$ $1.$2.avif [T=image/avif,E=accept:1,L]',
			'RewriteCond %{HTTP_ACCEPT} image/webp',
			'RewriteCond %{REQUEST_FILENAME}.webp -f',
			'RewriteRule ^(.+)\.(jpe?g|png|gif)$ $1.$2.webp [T=image/webp,E=accept:1,L]',
			'</IfModule>',
			'<IfModule mod_headers.c>',
			'<FilesMatch "\.(jpe?g|png|gif)$">',
			'Header append Vary Accept env=accept',
			'</FilesMatch>',
			'</IfModule>',
			'<IfModule mod_mime.c>',
			'AddType image/avif .avif',
			'AddType image/webp .webp',
			'</IfModule>',
		);
	}

	public static function is_active() {
		$path = Slash_Image_Server::htaccess_path();
		if ( ! file_exists( $path ) ) {
			return false;
		}
		$contents = @file_get_contents( $path );
		if ( false === $contents ) {
			return false;
		}
		return false !== strpos( $contents, '# BEGIN ' . self::MARKER );
	}

	public static function apply() {
		if ( ! Slash_Image_Server::supports_htaccess() ) {
			return array(
				'ok'   => false,
				'code' => 'unsupported_server',
			);
		}
		if ( ! Slash_Image_Server::htaccess_writable() ) {
			return array(
				'ok'   => false,
				'code' => 'not_writable',
			);
		}

		$path   = Slash_Image_Server::htaccess_path();
		$backup = self::write_backup( $path );

		if ( ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}

		$ok = insert_with_markers( $path, self::MARKER, self::rules() );
		if ( ! $ok ) {
			self::restore_from_backup( $path, $backup );
			return array(
				'ok'   => false,
				'code' => 'write_failed',
			);
		}

		$probe = self::probe_site();
		if ( ! $probe['ok'] ) {
			self::restore_from_backup( $path, $backup );
			return array(
				'ok'      => false,
				'code'    => 'probe_failed',
				'message' => $probe['message'],
			);
		}

		return array(
			'ok'     => true,
			'backup' => $backup,
		);
	}

	public static function remove() {
		$path = Slash_Image_Server::htaccess_path();
		if ( ! file_exists( $path ) ) {
			return array( 'ok' => true );
		}
		if ( ! is_writable( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Read-only writability probe on the site-root .htaccess before an opt-in server-rewrite edit; native check avoids a WP_Filesystem credential prompt.
			return array(
				'ok'   => false,
				'code' => 'not_writable',
			);
		}

		if ( ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}

		$ok = insert_with_markers( $path, self::MARKER, array() );
		if ( ! $ok ) {
			return array(
				'ok'   => false,
				'code' => 'write_failed',
			);
		}
		return array( 'ok' => true );
	}

	/**
	 * Does the server actually hand out WebP/AVIF for an original image URL?
	 *
	 * In Server rewrite mode the <picture> rewriter is off, so when the rules are
	 * missing or never reached (nginx without the manual config, nginx serving
	 * static files in front of Apache) visitors get only the original format.
	 * SERVER_SOFTWARE can't tell, so request one of our own optimized images with
	 * a browser's Accept header and look at what comes back.
	 *
	 * @return string 'working' | 'not_working' | 'unknown' (nothing to test with,
	 *                or no clear answer).
	 */
	public static function check_delivery() {
		$url = self::sample_image_url();
		if ( '' === $url ) {
			return 'unknown';
		}

		$response = wp_remote_head(
			$url,
			array(
				'timeout'     => 10,
				'sslverify'   => false,
				'redirection' => 2,
				'headers'     => array( 'Accept' => 'image/avif,image/webp,*/*' ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return 'unknown';
		}

		$type = strtolower( trim( strtok( (string) wp_remote_retrieve_header( $response, 'content-type' ), ';' ) ) );
		if ( in_array( $type, array( 'image/avif', 'image/webp' ), true ) ) {
			return 'working';
		}
		return 0 === strpos( $type, 'image/' ) ? 'not_working' : 'unknown';
	}

	/**
	 * URL of a recently optimized JPEG or PNG that has a WebP or AVIF sibling we
	 * wrote, or '' when there is none. Not GIF: the documented nginx rules leave it
	 * out, so it would look broken on a working site.
	 *
	 * @return string
	 */
	private static function sample_image_url() {
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => 10,
				'orderby'        => 'ID',
				'order'          => 'DESC',
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_key'       => Slash_Image_Media_Handler::META_SAVED_BYTES_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Indexed key, 10 rows, settings screen only.
			)
		);

		$uploads = wp_get_upload_dir();
		$base    = trailingslashit( wp_normalize_path( $uploads['basedir'] ) );
		foreach ( $ids as $id ) {
			$file = wp_normalize_path( (string) get_attached_file( $id ) );
			$data = get_post_meta( $id, Slash_Image_Media_Handler::META_DATA_KEY, true );
			if ( 0 !== strpos( $file, $base ) || ! preg_match( '/\.(jpe?g|png)$/i', $file ) ) {
				continue;
			}
			foreach ( array( 'avif', 'webp' ) as $variant ) {
				if ( ! empty( $data['per_size'][ Slash_Image_Media_Handler::FULL_SIZE_KEY ]['wrote'][ $variant ] ) && file_exists( $file . '.' . $variant ) ) {
					$rel = implode( '/', array_map( 'rawurlencode', explode( '/', substr( $file, strlen( $base ) ) ) ) );
					return trailingslashit( $uploads['baseurl'] ) . $rel;
				}
			}
		}
		return '';
	}

	private static function write_backup( $path ) {
		if ( ! file_exists( $path ) ) {
			return '';
		}
		$backup = $path . '.slash-image-backup-' . time();
		if ( @copy( $path, $backup ) ) {
			return $backup;
		}
		return '';
	}

	private static function restore_from_backup( $path, $backup ) {
		if ( '' === $backup || ! file_exists( $backup ) ) {
			return;
		}
		@copy( $backup, $path );
	}

	private static function probe_site() {
		$url      = home_url( '/?slash_image_htaccess_probe=1' );
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 10,
				'sslverify'   => false,
				'redirection' => 2,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'ok'      => false,
				'message' => $response->get_error_message(),
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status >= 200 && $status < 400 ) {
			return array( 'ok' => true );
		}

		return array(
			'ok'      => false,
			'message' => sprintf(
				/* translators: %d: HTTP status code */
				__( 'Site returned HTTP %d after applying rules.', 'slashimage-image-optimizer' ),
				$status
			),
		);
	}
}
