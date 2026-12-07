<?php
/**
 * Media helpers: save generated images to the Media Library, and load attachments as
 * downsized base64 for sending to the APIs.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PF_Images {

	/** Save raw image bytes as a Media Library attachment. Returns attachment id or WP_Error. */
	public static function save_bytes( $bytes, $mime, $basename, $title = '', $parent = 0 ) {
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$ext = 'png';
		if ( 'image/jpeg' === $mime ) {
			$ext = 'jpg';
		} elseif ( 'image/webp' === $mime ) {
			$ext = 'webp';
		}
		$filename = sanitize_file_name( $basename . '-' . gmdate( 'Ymd-His' ) . '.' . $ext );
		$upload = wp_upload_bits( $filename, null, $bytes );
		if ( ! empty( $upload['error'] ) ) {
			return new WP_Error( 'pf_upload', $upload['error'] );
		}
		$check = wp_check_filetype_and_ext( $upload['file'], $filename );
		$attachment = array(
			'post_mime_type' => $check['type'] ? $check['type'] : $mime,
			'post_title'     => $title ? sanitize_text_field( $title ) : $basename,
			'post_content'   => '',
			'post_status'    => 'inherit',
		);
		$id = wp_insert_attachment( $attachment, $upload['file'], (int) $parent );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		update_post_meta( $id, '_pf_generated', 1 );
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $upload['file'] ) );
		return $id;
	}

	/**
	 * Save an uploaded file (from $_FILES) to the Media Library, filed under $parent (an issue).
	 * Only images are accepted.
	 */
	public static function save_upload( array $file, $title, $parent = 0, $basename = '' ) {
		if ( empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new WP_Error( 'pf_upload', 'No file received.', array( 'status' => 400 ) );
		}
		$check = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'] );
		if ( empty( $check['type'] ) || 0 !== strpos( $check['type'], 'image/' ) ) {
			return new WP_Error( 'pf_upload', 'Only image files can be added here.', array( 'status' => 400 ) );
		}
		$bytes = file_get_contents( $file['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$name  = $basename ? $basename : pathinfo( $file['name'], PATHINFO_FILENAME );
		return self::save_bytes( $bytes, $check['type'], $name, $title, $parent );
	}

	/**
	 * Load an attachment, downsized to fit $max px on the long edge, as array(mime, base64).
	 * Downsizing keeps requests small: Claude works best around 1568px, and Gemini needs no more
	 * than that for a reference.
	 */
	public static function load_b64( $attachment_id, $max = 1568 ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$path = get_attached_file( $attachment_id );
		if ( ! $path || ! file_exists( $path ) ) {
			return new WP_Error( 'pf_image', 'Image file not found for attachment ' . (int) $attachment_id . '.' );
		}
		$editor = wp_get_image_editor( $path );
		if ( ! is_wp_error( $editor ) ) {
			$size = $editor->get_size();
			if ( $size['width'] > $max || $size['height'] > $max ) {
				$editor->resize( $max, $max, false );
			}
			$editor->set_quality( 88 );
			$base = wp_tempnam( 'pf-img' );
			$tmp  = $base . '.jpg';
			$saved = $editor->save( $tmp, 'image/jpeg' );
			if ( ! is_wp_error( $saved ) && ! empty( $saved['path'] ) && file_exists( $saved['path'] ) ) {
				$data = file_get_contents( $saved['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				wp_delete_file( $saved['path'] );
				foreach ( array( $tmp, $base ) as $f ) {
					if ( file_exists( $f ) ) {
						wp_delete_file( $f );
					}
				}
				return array( 'image/jpeg', base64_encode( $data ) );
			}
		}
		if ( isset( $base ) && file_exists( $base ) ) {
			wp_delete_file( $base );
		}
		// No image editor available: send the original.
		$mime = wp_check_filetype( $path );
		$data = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return array( $mime['type'] ? $mime['type'] : 'image/png', base64_encode( $data ) );
	}

	/** Lightweight info for the browser. */
	public static function info( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		if ( ! $attachment_id ) {
			return null;
		}
		$full = wp_get_attachment_image_src( $attachment_id, 'full' );
		if ( ! $full ) {
			return null;
		}
		$thumb = wp_get_attachment_image_src( $attachment_id, 'medium' );
		return array(
			'id'    => $attachment_id,
			'url'   => $full[0],
			'thumb' => $thumb ? $thumb[0] : $full[0],
			'title' => get_the_title( $attachment_id ),
		);
	}

	/** Map of id => info for a list of ids. */
	public static function info_map( array $ids ) {
		$out = array();
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			$i = self::info( $id );
			if ( $i ) {
				$out[ $id ] = $i;
			}
		}
		return $out;
	}
}
