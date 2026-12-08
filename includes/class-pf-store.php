<?php
/**
 * Storage: series and issues are private custom post types; their working data is JSON-like post meta.
 *
 * Series meta  pf_bible  (markdown string): the full series bible.
 *              pf_kit    (array): the prompt kit copied word for word into every image prompt:
 *                        style_block, extra_blocks[{name,text}], scene_template, avoid_block,
 *                        characters[{name, block, refs[attachment ids]}], style_refs[attachment ids].
 * Issue meta   pf_issue  (array): series_id, number, synopsis, lesson, aspect_ratio, image_size,
 *                        lettering, continuity, pages[], pdf_id.
 *              page:     uid, label, kind (cover|page), summary, script, characters[], extras[],
 *                        prompt_override, versions[{id, at, prompt, note}], current, review, approved.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PF_Store {

	public static function register_post_types() {
		$common = array(
			'public'       => false,
			'show_ui'      => false,
			'show_in_rest' => false,
			'supports'     => array( 'title' ),
			'map_meta_cap' => true,
		);
		register_post_type( 'pf_series', array_merge( $common, array( 'label' => __( 'Comic series', 'panel-forge' ) ) ) );
		register_post_type( 'pf_issue', array_merge( $common, array( 'label' => __( 'Comic issues', 'panel-forge' ) ) ) );
	}

	/* ---------- Series ---------- */

	public static function empty_kit() {
		return array(
			'style_block'    => '',
			'extra_blocks'   => array(),
			'scene_template' => '',
			'avoid_block'    => '',
			'characters'     => array(),
			'style_refs'     => array(),
		);
	}

	public static function get_series( $id ) {
		$post = get_post( $id );
		if ( ! $post || 'pf_series' !== $post->post_type ) {
			return null;
		}
		$kit = get_post_meta( $id, 'pf_kit', true );
		return array(
			'id'    => (int) $id,
			'title' => $post->post_title,
			'bible' => (string) get_post_meta( $id, 'pf_bible', true ),
			'kit'   => self::kit_with_ids( (int) $id, $kit ),
		);
	}

	/** Clean a stored kit, giving any entry without a code its permanent code (and saving it). */
	private static function kit_with_ids( $id, $kit ) {
		$clean = self::clean_kit( is_array( $kit ) ? $kit : array() );
		if ( self::ensure_ids( $clean ) ) {
			update_post_meta( $id, 'pf_kit', wp_slash( $clean ) );
		}
		return $clean;
	}

	/**
	 * Every character, ship or creature has a permanent code (e.g. pf-k3x9qa). Pages tag entries by
	 * code, so renaming an entry never leaves a page behind. Returns true if any code was added.
	 */
	public static function ensure_ids( array &$kit ) {
		$added = false;
		$used  = array();
		foreach ( $kit['characters'] as $i => $c ) {
			if ( '' === $c['id'] || isset( $used[ $c['id'] ] ) ) {
				$kit['characters'][ $i ]['id'] = 'pf-' . strtolower( wp_generate_password( 6, false, false ) );
				$added = true;
			}
			$used[ $kit['characters'][ $i ]['id'] ] = true;
		}
		return $added;
	}

	/** The short names of an entry (comma separated in the kit), e.g. "Chowder". */
	public static function aliases( array $c ) {
		return array_values( array_filter( array_map( 'trim', explode( ',', (string) $c['short'] ) ) ) );
	}

	/** Find the kit entry a tag refers to: by code, full name or short name (any case). */
	public static function find_entry( array $kit, $tag ) {
		$t = strtolower( trim( (string) $tag ) );
		if ( '' === $t ) {
			return null;
		}
		foreach ( $kit['characters'] as $c ) {
			if ( $t === strtolower( $c['id'] ) || $t === strtolower( $c['name'] ) ) {
				return $c;
			}
		}
		foreach ( $kit['characters'] as $c ) {
			foreach ( self::aliases( $c ) as $a ) {
				if ( $t === strtolower( $a ) ) {
					return $c;
				}
			}
		}
		return null;
	}

	/** Turn a page's character tags into codes; names not in the kit stay as written. */
	public static function tag_ids( array $kit, $tags ) {
		$out = array();
		foreach ( (array) $tags as $t ) {
			$c   = self::find_entry( $kit, $t );
			$val = $c && $c['id'] ? $c['id'] : sanitize_text_field( $t );
			if ( '' !== $val && ! in_array( $val, $out, true ) ) {
				$out[] = $val;
			}
		}
		return $out;
	}

	public static function list_series() {
		$posts = get_posts( array( 'post_type' => 'pf_series', 'numberposts' => -1, 'post_status' => 'any', 'orderby' => 'title', 'order' => 'ASC' ) );
		$out = array();
		foreach ( $posts as $p ) {
			$out[] = array( 'id' => $p->ID, 'title' => $p->post_title );
		}
		return $out;
	}

	public static function save_series( $id, array $data ) {
		$postarr = array(
			'post_type'   => 'pf_series',
			'post_status' => 'publish',
			'post_title'  => sanitize_text_field( isset( $data['title'] ) ? $data['title'] : 'Untitled series' ),
		);
		if ( $id ) {
			$postarr['ID'] = (int) $id;
			$id = wp_update_post( $postarr, true );
		} else {
			$id = wp_insert_post( $postarr, true );
		}
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		if ( isset( $data['bible'] ) ) {
			update_post_meta( $id, 'pf_bible', wp_slash( self::clean_long_text( $data['bible'] ) ) );
		}
		if ( isset( $data['kit'] ) && is_array( $data['kit'] ) ) {
			$kit = self::clean_kit( $data['kit'] );
			self::ensure_ids( $kit );
			update_post_meta( $id, 'pf_kit', wp_slash( $kit ) );
		}
		return self::get_series( $id );
	}

	public static function clean_long_text( $s ) {
		$s = (string) $s;
		$s = wp_check_invalid_utf8( $s );
		return str_replace( "\0", '', $s );
	}

	public static function clean_ids( $ids ) {
		$out = array();
		foreach ( (array) $ids as $i ) {
			$i = (int) $i;
			if ( $i > 0 && ! in_array( $i, $out, true ) ) {
				$out[] = $i;
			}
		}
		return $out;
	}

	public static function clean_kit( array $kit ) {
		$kit = wp_parse_args( $kit, self::empty_kit() );
		$out = array(
			'style_block'    => self::clean_long_text( $kit['style_block'] ),
			'scene_template' => self::clean_long_text( $kit['scene_template'] ),
			'avoid_block'    => self::clean_long_text( $kit['avoid_block'] ),
			'style_refs'     => self::clean_ids( $kit['style_refs'] ),
			'extra_blocks'   => array(),
			'characters'     => array(),
			'style_idea'     => self::clean_long_text( isset( $kit['style_idea'] ) ? $kit['style_idea'] : '' ),
			'style_sketch'   => isset( $kit['style_sketch'] ) ? (int) $kit['style_sketch'] : 0,
			'style_previews' => self::clean_ids( isset( $kit['style_previews'] ) ? $kit['style_previews'] : array() ),
		);
		foreach ( (array) $kit['extra_blocks'] as $b ) {
			if ( ! is_array( $b ) || empty( $b['name'] ) ) {
				continue;
			}
			$out['extra_blocks'][] = array(
				'name' => sanitize_text_field( $b['name'] ),
				'text' => self::clean_long_text( isset( $b['text'] ) ? $b['text'] : '' ),
			);
		}
		foreach ( (array) $kit['characters'] as $c ) {
			if ( ! is_array( $c ) || empty( $c['name'] ) ) {
				continue;
			}
			$out['characters'][] = array(
				'id'       => isset( $c['id'] ) ? preg_replace( '/[^a-z0-9\-]/', '', strtolower( (string) $c['id'] ) ) : '',
				'short'    => sanitize_text_field( isset( $c['short'] ) ? $c['short'] : '' ),
				'name'  => sanitize_text_field( $c['name'] ),
				'block' => self::clean_long_text( isset( $c['block'] ) ? $c['block'] : '' ),
				'refs'     => self::clean_ids( isset( $c['refs'] ) ? $c['refs'] : array() ),
				'idea'     => self::clean_long_text( isset( $c['idea'] ) ? $c['idea'] : '' ),
				'sketch'   => isset( $c['sketch'] ) ? (int) $c['sketch'] : 0,
				'previews' => self::clean_ids( isset( $c['previews'] ) ? $c['previews'] : array() ),
			);
		}
		return $out;
	}

	/* ---------- Issues ---------- */

	public static function new_page( array $p = array() ) {
		$page = wp_parse_args( $p, array(
			'uid'             => wp_generate_uuid4(),
			'label'           => '',
			'kind'            => 'page',
			'summary'         => '',
			'script'          => '',
			'characters'      => array(),
			'extras'          => array(),
			'prompt_override' => '',
			'sketch'          => 0,
			'versions'        => array(),
			'current'         => 0,
			'review'          => null,
			'approved'        => false,
		) );
		return self::clean_page( $page );
	}

	public static function clean_page( array $p ) {
		$versions = array();
		foreach ( (array) ( isset( $p['versions'] ) ? $p['versions'] : array() ) as $v ) {
			if ( is_array( $v ) && ! empty( $v['id'] ) ) {
				$versions[] = array(
					'id'     => (int) $v['id'],
					'at'     => isset( $v['at'] ) ? sanitize_text_field( $v['at'] ) : '',
					'prompt' => isset( $v['prompt'] ) ? self::clean_long_text( $v['prompt'] ) : '',
					'note'   => isset( $v['note'] ) ? sanitize_text_field( $v['note'] ) : '',
				);
			}
		}
		$review = null;
		if ( isset( $p['review'] ) && is_array( $p['review'] ) ) {
			$review = array(
				'verdict'          => sanitize_key( isset( $p['review']['verdict'] ) ? $p['review']['verdict'] : '' ),
				'issues'           => array_values( array_map( 'sanitize_text_field', (array) ( isset( $p['review']['issues'] ) ? $p['review']['issues'] : array() ) ) ),
				'edit_instruction' => self::clean_long_text( isset( $p['review']['edit_instruction'] ) ? $p['review']['edit_instruction'] : '' ),
				'for'              => isset( $p['review']['for'] ) ? (int) $p['review']['for'] : 0,
			);
		}
		$uid = isset( $p['uid'] ) ? preg_replace( '/[^a-zA-Z0-9\-]/', '', (string) $p['uid'] ) : '';
		return array(
			'uid'             => $uid ? $uid : wp_generate_uuid4(),
			'label'           => sanitize_text_field( isset( $p['label'] ) ? $p['label'] : '' ),
			'kind'            => ( isset( $p['kind'] ) && 'cover' === $p['kind'] ) ? 'cover' : 'page',
			'summary'         => self::clean_long_text( isset( $p['summary'] ) ? $p['summary'] : '' ),
			'script'          => self::clean_long_text( isset( $p['script'] ) ? $p['script'] : '' ),
			'characters'      => array_values( array_map( 'sanitize_text_field', (array) ( isset( $p['characters'] ) ? $p['characters'] : array() ) ) ),
			'extras'          => array_values( array_map( 'sanitize_text_field', (array) ( isset( $p['extras'] ) ? $p['extras'] : array() ) ) ),
			'prompt_override' => self::clean_long_text( isset( $p['prompt_override'] ) ? $p['prompt_override'] : '' ),
			'sketch'          => isset( $p['sketch'] ) ? (int) $p['sketch'] : 0,
			'versions'        => $versions,
			'current'         => isset( $p['current'] ) ? (int) $p['current'] : 0,
			'review'          => $review,
			'approved'        => ! empty( $p['approved'] ),
		);
	}

	public static function get_issue( $id ) {
		$post = get_post( $id );
		if ( ! $post || 'pf_issue' !== $post->post_type ) {
			return null;
		}
		$data = get_post_meta( $id, 'pf_issue', true );
		$data = is_array( $data ) ? $data : array();
		$issue = self::clean_issue( $data );
		$issue['id'] = (int) $id;
		$issue['title'] = $post->post_title;
		return $issue;
	}

	public static function clean_issue( array $d ) {
		$d = wp_parse_args( $d, array(
			'series_id'    => 0,
			'number'       => 1,
			'synopsis'     => '',
			'lesson'       => '',
			'aspect_ratio' => PF_Settings::get( 'aspect_ratio' ),
			'image_size'   => PF_Settings::get( 'image_size' ),
			'lettering'    => 'in_image',
			'continuity'   => 1,
			'pages'        => array(),
			'pdf_id'       => 0,
			'prompt_mode'  => 'starter',
			'starter'      => '',
			'notes'        => '',
			'plot'         => '',
		) );
		$pages = array();
		foreach ( (array) $d['pages'] as $p ) {
			if ( is_array( $p ) ) {
				$pages[] = self::clean_page( $p );
			}
		}
		return array(
			'series_id'    => (int) $d['series_id'],
			'number'       => max( 0, (int) $d['number'] ),
			'synopsis'     => self::clean_long_text( $d['synopsis'] ),
			'lesson'       => sanitize_text_field( $d['lesson'] ),
			'aspect_ratio' => in_array( $d['aspect_ratio'], PF_Settings::aspect_ratios(), true ) ? $d['aspect_ratio'] : '2:3',
			'image_size'   => in_array( $d['image_size'], array( '1K', '2K', '4K' ), true ) ? $d['image_size'] : '2K',
			'lettering'    => in_array( $d['lettering'], array( 'in_image', 'blank_balloons', 'none' ), true ) ? $d['lettering'] : 'in_image',
			'continuity'   => $d['continuity'] ? 1 : 0,
			'pages'        => $pages,
			'pdf_id'       => (int) $d['pdf_id'],
			'prompt_mode'  => 'kit' === $d['prompt_mode'] ? 'kit' : 'starter',
			'starter'      => self::clean_long_text( $d['starter'] ),
			'notes'        => self::clean_long_text( $d['notes'] ),
			'plot'         => self::clean_long_text( $d['plot'] ),
		);
	}

	public static function list_issues( $series_id = 0 ) {
		$posts = get_posts( array( 'post_type' => 'pf_issue', 'numberposts' => -1, 'post_status' => 'any', 'orderby' => 'date', 'order' => 'ASC' ) );
		$out = array();
		foreach ( $posts as $p ) {
			$data = get_post_meta( $p->ID, 'pf_issue', true );
			$sid = is_array( $data ) && isset( $data['series_id'] ) ? (int) $data['series_id'] : 0;
			if ( $series_id && $sid !== (int) $series_id ) {
				continue;
			}
			$out[] = array(
				'id'        => $p->ID,
				'title'     => $p->post_title,
				'series_id' => $sid,
				'number'    => is_array( $data ) && isset( $data['number'] ) ? (int) $data['number'] : 0,
				'pages'     => is_array( $data ) && isset( $data['pages'] ) ? count( (array) $data['pages'] ) : 0,
				'starter'   => is_array( $data ) && ! empty( $data['starter'] ),
				'cover'     => self::cover_thumb( $data ),
				'drawn'     => is_array( $data ) && isset( $data['pages'] ) ? count( array_filter( wp_list_pluck( (array) $data['pages'], 'current' ) ) ) : 0,
			);
		}
		return $out;
	}

	/** Thumbnail of an issue's first drawn page (the cover, when it has art), for the studio home. */
	private static function cover_thumb( $data ) {
		if ( ! is_array( $data ) || empty( $data['pages'] ) ) {
			return '';
		}
		foreach ( (array) $data['pages'] as $p ) {
			if ( ! empty( $p['current'] ) ) {
				$src = wp_get_attachment_image_src( (int) $p['current'], 'medium' );
				return $src ? $src[0] : '';
			}
		}
		return '';
	}

	public static function save_issue( $id, array $data ) {
		$title = sanitize_text_field( isset( $data['title'] ) ? $data['title'] : '' );
		$postarr = array(
			'post_type'   => 'pf_issue',
			'post_status' => 'publish',
			'post_title'  => $title ? $title : 'Untitled issue',
		);
		if ( $id ) {
			$postarr['ID'] = (int) $id;
			$id = wp_update_post( $postarr, true );
		} else {
			$id = wp_insert_post( $postarr, true );
		}
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$clean = self::clean_issue( $data );
		update_post_meta( $id, 'pf_issue', wp_slash( $clean ) );
		return self::get_issue( $id );
	}

	/**
	 * Update one page after a long API call. Re-reads the issue first, so edits made to other
	 * pages during the call are kept.
	 */
	public static function update_page( $issue_id, $uid, callable $fn ) {
		$issue = self::get_issue( $issue_id );
		if ( ! $issue ) {
			return new WP_Error( 'pf_not_found', 'Issue not found.', array( 'status' => 404 ) );
		}
		$found = false;
		foreach ( $issue['pages'] as $i => $p ) {
			if ( $p['uid'] === $uid ) {
				$issue['pages'][ $i ] = self::clean_page( $fn( $p ) );
				$found = true;
				break;
			}
		}
		if ( ! $found ) {
			return new WP_Error( 'pf_not_found', 'Page not found.', array( 'status' => 404 ) );
		}
		return self::save_issue( $issue_id, $issue );
	}

	public static function find_page( array $issue, $uid ) {
		foreach ( $issue['pages'] as $i => $p ) {
			if ( $p['uid'] === $uid ) {
				return array( $i, $p );
			}
		}
		return array( -1, null );
	}
}
