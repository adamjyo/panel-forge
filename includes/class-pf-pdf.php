<?php
/**
 * Minimal PDF writer: one full-page JPEG per page, no dependencies.
 * Pages are sized to the image's aspect ratio at US comic trim width (6.625 in).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PF_PDF {

	const PAGE_WIDTH_PT = 477; // 6.625 in * 72.

	/**
	 * @param int[]  $attachment_ids Images in reading order.
	 * @param string $title          Document title.
	 * @return int|WP_Error Attachment id of the PDF.
	 */
	public static function build( array $attachment_ids, $title, $parent = 0 ) {
		$jpegs = array();
		$temps = array();
		foreach ( $attachment_ids as $id ) {
			$j = self::as_jpeg( $id, $temps );
			if ( is_wp_error( $j ) ) {
				self::cleanup( $temps );
				return $j;
			}
			$jpegs[] = $j;
		}
		if ( ! $jpegs ) {
			return new WP_Error( 'pf_pdf_empty', 'No page images to put in the PDF.', array( 'status' => 400 ) );
		}

		$objects = array(); // index => string body (1-based object numbers).
		$n_pages = count( $jpegs );
		// 1 = catalog, 2 = pages, 3 = info, then 3 objects per page.
		$kids = array();
		for ( $i = 0; $i < $n_pages; $i++ ) {
			$kids[] = ( 4 + $i * 3 ) . ' 0 R';
		}
		$objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
		$objects[2] = '<< /Type /Pages /Kids [' . implode( ' ', $kids ) . '] /Count ' . $n_pages . ' >>';
		$objects[3] = '<< /Title ' . self::pdf_string( $title ) . ' /Producer (Panel Forge) /CreationDate (D:' . gmdate( 'YmdHis' ) . 'Z) >>';

		foreach ( $jpegs as $i => $j ) {
			$page_no    = 4 + $i * 3;
			$content_no = $page_no + 1;
			$image_no   = $page_no + 2;
			$w_pt       = self::PAGE_WIDTH_PT;
			$h_pt       = round( self::PAGE_WIDTH_PT * $j['h'] / $j['w'], 2 );
			$stream     = sprintf( "q %s 0 0 %s 0 0 cm /Im0 Do Q", self::num( $w_pt ), self::num( $h_pt ) );

			$objects[ $page_no ]    = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::num( $w_pt ) . ' ' . self::num( $h_pt ) . '] /Resources << /XObject << /Im0 ' . $image_no . ' 0 R >> >> /Contents ' . $content_no . ' 0 R >>';
			$objects[ $content_no ] = '<< /Length ' . strlen( $stream ) . " >>\nstream\n" . $stream . "\nendstream";
			$cs = 'DeviceRGB';
			if ( 1 === $j['channels'] ) {
				$cs = 'DeviceGray';
			} elseif ( 4 === $j['channels'] ) {
				$cs = 'DeviceCMYK';
			}
			$decode = ( 4 === $j['channels'] ) ? ' /Decode [1 0 1 0 1 0 1 0]' : '';
			$objects[ $image_no ] = array(
				'head' => '<< /Type /XObject /Subtype /Image /Width ' . $j['w'] . ' /Height ' . $j['h'] . ' /ColorSpace /' . $cs . ' /BitsPerComponent 8 /Filter /DCTDecode' . $decode . ' /Length ' . filesize( $j['path'] ) . " >>\nstream\n",
				'file' => $j['path'],
			);
		}

		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			self::cleanup( $temps );
			return new WP_Error( 'pf_pdf_upload', $uploads['error'] );
		}
		$filename = wp_unique_filename( $uploads['path'], sanitize_file_name( $title ) . '.pdf' );
		$path     = trailingslashit( $uploads['path'] ) . $filename;
		$fh       = fopen( $path, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $fh ) {
			self::cleanup( $temps );
			return new WP_Error( 'pf_pdf_write', 'Could not write the PDF file.' );
		}
		$offsets = array();
		$pos     = 0;
		$write   = function ( $s ) use ( $fh, &$pos ) {
			fwrite( $fh, $s ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$pos += strlen( $s );
		};
		$write( "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n" );
		$count = count( $objects );
		for ( $n = 1; $n <= $count; $n++ ) {
			$offsets[ $n ] = $pos;
			$write( $n . " 0 obj\n" );
			$o = $objects[ $n ];
			if ( is_array( $o ) ) {
				$write( $o['head'] );
				$in = fopen( $o['file'], 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				while ( ! feof( $in ) ) {
					$write( fread( $in, 1048576 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				}
				fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				$write( "\nendstream" );
			} else {
				$write( $o );
			}
			$write( "\nendobj\n" );
		}
		$xref = $pos;
		$write( "xref\n0 " . ( $count + 1 ) . "\n0000000000 65535 f \n" );
		for ( $n = 1; $n <= $count; $n++ ) {
			$write( sprintf( "%010d 00000 n \n", $offsets[ $n ] ) );
		}
		$write( "trailer\n<< /Size " . ( $count + 1 ) . " /Root 1 0 R /Info 3 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n" );
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		self::cleanup( $temps );

		$att_id = wp_insert_attachment( array(
			'post_mime_type' => 'application/pdf',
			'post_title'     => sanitize_text_field( $title ),
			'post_status'    => 'inherit',
		), $path, (int) $parent );
		if ( is_wp_error( $att_id ) ) {
			return $att_id;
		}
		update_post_meta( $att_id, '_pf_generated', 1 );
		return $att_id;
	}

	/** Return a baseline-JPEG file for an attachment (converting PNG/WebP), with size info. */
	private static function as_jpeg( $id, array &$temps ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$path = get_attached_file( $id );
		if ( ! $path || ! file_exists( $path ) ) {
			return new WP_Error( 'pf_pdf_image', 'Missing image file for attachment ' . (int) $id . '.' );
		}
		$info = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$is_jpeg = $info && IMAGETYPE_JPEG === $info[2];
		if ( ! $is_jpeg || ! self::is_baseline( $path ) ) {
			$editor = wp_get_image_editor( $path );
			if ( is_wp_error( $editor ) ) {
				return new WP_Error( 'pf_pdf_image', 'This server cannot convert images to JPEG (needs GD or Imagick).' );
			}
			$editor->set_quality( 92 );
			$base   = wp_tempnam( 'pf-pdf' );
			$temps[] = $base;
			$saved  = $editor->save( $base . '.jpg', 'image/jpeg' );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
			$path    = $saved['path'];
			$temps[] = $path;
			$info    = getimagesize( $path );
		}
		return array(
			'path'     => $path,
			'w'        => (int) $info[0],
			'h'        => (int) $info[1],
			'channels' => isset( $info['channels'] ) ? (int) $info['channels'] : 3,
		);
	}

	/** Progressive JPEGs are allowed in PDF 1.3+, but baseline is safest for every reader; detect SOF2. */
	private static function is_baseline( $path ) {
		$head = file_get_contents( $path, false, null, 0, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return false === strpos( (string) $head, "\xFF\xC2" );
	}

	private static function cleanup( array $temps ) {
		foreach ( $temps as $t ) {
			if ( $t && file_exists( $t ) ) {
				wp_delete_file( $t );
			}
		}
	}

	private static function num( $n ) {
		return rtrim( rtrim( number_format( (float) $n, 2, '.', '' ), '0' ), '.' );
	}

	private static function pdf_string( $s ) {
		$s = preg_replace( '/[^\x20-\x7E]/', '', (string) $s );
		return '(' . strtr( $s, array( '\\' => '\\\\', '(' => '\\(', ')' => '\\)' ) ) . ')';
	}
}
