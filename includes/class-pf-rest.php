<?php
/**
 * REST API used by the studio screen. Namespace: panel-forge/v1.
 * Every route needs a logged-in user who can edit posts (settings need manage_options),
 * plus the standard wp_rest nonce.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PF_Rest {

	const NS = 'panel-forge/v1';

	public static function can_edit() {
		return current_user_can( 'edit_posts' );
	}

	public static function can_upload() {
		return current_user_can( 'upload_files' );
	}

	public static function can_manage() {
		return current_user_can( 'manage_options' );
	}

	public static function register_routes() {
		$edit   = array( __CLASS__, 'can_edit' );
		$manage = array( __CLASS__, 'can_manage' );
		$id     = '(?P<id>\d+)';
		$uid    = '(?P<uid>[a-zA-Z0-9\-]+)';

		$routes = array(
			array( '/settings', 'GET', 'settings_get', $manage ),
			array( '/settings', 'POST', 'settings_save', $manage ),
			array( '/settings/test', 'POST', 'settings_test', $manage ),
			array( '/settings/update-check', 'POST', 'settings_update_check', $manage ),

			array( '/series', 'GET', 'series_list', $edit ),
			array( '/series', 'POST', 'series_create', $edit ),
			array( '/series/' . $id, 'GET', 'series_get', $edit ),
			array( '/series/' . $id, 'POST', 'series_save', $edit ),
			array( '/series/' . $id, 'DELETE', 'series_delete', $edit ),
			array( '/series/' . $id . '/assist', 'POST', 'series_assist', $edit ),
			array( '/series/' . $id . '/model-sheet', 'POST', 'series_model_sheet', $edit ),
			array( '/series/sample', 'POST', 'series_sample', $edit ),

			array( '/issues', 'GET', 'issues_list', $edit ),
			array( '/issues', 'POST', 'issue_create', $edit ),
			array( '/issues/' . $id, 'GET', 'issue_get', $edit ),
			array( '/issues/' . $id, 'POST', 'issue_save', $edit ),
			array( '/issues/' . $id, 'DELETE', 'issue_delete', $edit ),
			array( '/issues/' . $id . '/plan', 'POST', 'issue_plan', $edit ),
			array( '/issues/' . $id . '/pdf', 'POST', 'issue_pdf', $edit ),
			array( '/issues/' . $id . '/pages/' . $uid . '/prompt', 'GET', 'page_prompt', $edit ),
			array( '/issues/' . $id . '/pages/' . $uid . '/refine', 'POST', 'page_refine', $edit ),
			array( '/issues/' . $id . '/pages/' . $uid . '/draw', 'POST', 'page_draw', $edit ),
			array( '/issues/' . $id . '/pages/' . $uid . '/edit', 'POST', 'page_edit', $edit ),
			array( '/issues/' . $id . '/pages/' . $uid . '/review', 'POST', 'page_review', $edit ),

			array( '/media', 'GET', 'media_info', $edit ),
			array( '/media/library', 'GET', 'media_library', $edit ),
			array( '/media/upload', 'POST', 'media_upload', array( __CLASS__, 'can_upload' ) ),
		);
		foreach ( $routes as $r ) {
			register_rest_route( self::NS, $r[0], array(
				'methods'             => $r[1],
				'callback'            => array( __CLASS__, $r[2] ),
				'permission_callback' => $r[3],
			) );
		}
	}

	/* ---------- helpers ---------- */

	private static function series_or_error( $id ) {
		$s = PF_Store::get_series( (int) $id );
		if ( ! $s ) {
			return new WP_Error( 'pf_not_found', 'Series not found.', array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $s['id'] ) ) {
			return new WP_Error( 'pf_forbidden', 'You cannot edit this series.', array( 'status' => 403 ) );
		}
		return $s;
	}

	private static function issue_or_error( $id ) {
		$i = PF_Store::get_issue( (int) $id );
		if ( ! $i ) {
			return new WP_Error( 'pf_not_found', 'Issue not found.', array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $i['id'] ) ) {
			return new WP_Error( 'pf_forbidden', 'You cannot edit this issue.', array( 'status' => 403 ) );
		}
		return $i;
	}

	/** Issue payload for the browser, with image URLs resolved. */
	private static function issue_out( $issue ) {
		if ( is_wp_error( $issue ) ) {
			return $issue;
		}
		$ids = array();
		foreach ( $issue['pages'] as $p ) {
			$ids[] = $p['current'];
			foreach ( $p['versions'] as $v ) {
				$ids[] = $v['id'];
			}
		}
		$issue['media'] = PF_Images::info_map( array_filter( $ids ) );
		$issue['pdf']   = $issue['pdf_id'] ? array( 'id' => $issue['pdf_id'], 'url' => wp_get_attachment_url( $issue['pdf_id'] ) ) : null;
		return rest_ensure_response( $issue );
	}

	private static function series_out( $series ) {
		if ( is_wp_error( $series ) ) {
			return $series;
		}
		$ids = $series['kit']['style_refs'];
		foreach ( $series['kit']['characters'] as $c ) {
			$ids = array_merge( $ids, $c['refs'] );
		}
		$series['media'] = PF_Images::info_map( $ids );
		return rest_ensure_response( $series );
	}

	private static function prev_image( array $issue, $uid ) {
		list( $idx ) = PF_Store::find_page( $issue, $uid );
		for ( $i = $idx - 1; $i >= 0; $i-- ) {
			if ( 'page' === $issue['pages'][ $i ]['kind'] && $issue['pages'][ $i ]['current'] ) {
				return $issue['pages'][ $i ]['current'];
			}
		}
		return 0;
	}

	/* ---------- settings ---------- */

	public static function settings_get() {
		return rest_ensure_response( PF_Settings::public_view() );
	}

	public static function settings_save( WP_REST_Request $r ) {
		return rest_ensure_response( PF_Settings::save( (array) $r->get_json_params() ) );
	}

	public static function settings_test() {
		$claude = PF_Claude::test();
		$gemini = PF_Gemini::test();
		return rest_ensure_response( array(
			'claude' => is_wp_error( $claude ) ? $claude->get_error_message() : 'ok',
			'gemini' => is_wp_error( $gemini ) ? $gemini->get_error_message() : 'ok',
		) );
	}

	public static function settings_update_check() {
		return rest_ensure_response( PF_Updater::check_now() );
	}

	/* ---------- series ---------- */

	public static function series_list() {
		return rest_ensure_response( PF_Store::list_series() );
	}

	public static function series_create( WP_REST_Request $r ) {
		$p = (array) $r->get_json_params();
		return self::series_out( PF_Store::save_series( 0, array(
			'title' => isset( $p['title'] ) ? $p['title'] : 'New series',
			'bible' => isset( $p['bible'] ) ? $p['bible'] : '',
			'kit'   => PF_Store::empty_kit(),
		) ) );
	}

	public static function series_sample() {
		$bible = file_get_contents( PF_DIR . 'samples/otternauts-bible.md' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$kit   = json_decode( file_get_contents( PF_DIR . 'samples/otternauts-kit.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return self::series_out( PF_Store::save_series( 0, array(
			'title' => 'The Otternauts',
			'bible' => $bible,
			'kit'   => is_array( $kit ) ? $kit : PF_Store::empty_kit(),
		) ) );
	}

	public static function series_get( WP_REST_Request $r ) {
		return self::series_out( self::series_or_error( $r['id'] ) );
	}

	public static function series_save( WP_REST_Request $r ) {
		$s = self::series_or_error( $r['id'] );
		if ( is_wp_error( $s ) ) {
			return $s;
		}
		$p = (array) $r->get_json_params();
		return self::series_out( PF_Store::save_series( $s['id'], array_merge( $s, array_intersect_key( $p, array_flip( array( 'title', 'bible', 'kit' ) ) ) ) ) );
	}

	public static function series_delete( WP_REST_Request $r ) {
		$s = self::series_or_error( $r['id'] );
		if ( is_wp_error( $s ) ) {
			return $s;
		}
		wp_trash_post( $s['id'] );
		return rest_ensure_response( array( 'deleted' => true ) );
	}

	/** Ask Claude to change the bible and kit; returns a proposal the user reviews before saving. */
	public static function series_assist( WP_REST_Request $r ) {
		$s = self::series_or_error( $r['id'] );
		if ( is_wp_error( $s ) ) {
			return $s;
		}
		$instruction = sanitize_textarea_field( (string) $r->get_param( 'instruction' ) );
		if ( '' === $instruction ) {
			return new WP_Error( 'pf_bad', 'Say what to change.', array( 'status' => 400 ) );
		}
		$res = PF_Prompts::assist_bible( $s, $instruction );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		// Merge character blocks by name so existing reference images stay attached.
		$by_name = array();
		foreach ( $s['kit']['characters'] as $c ) {
			$by_name[ strtolower( $c['name'] ) ] = $c['refs'];
		}
		$chars = array();
		foreach ( (array) $res['characters'] as $c ) {
			$key     = strtolower( $c['name'] );
			$chars[] = array(
				'name'  => $c['name'],
				'block' => $c['block'],
				'refs'  => isset( $by_name[ $key ] ) ? $by_name[ $key ] : array(),
			);
		}
		$proposal = array(
			'bible'          => $res['bible'],
			'kit'            => PF_Store::clean_kit( array(
				'style_block'    => $res['style_block'],
				'scene_template' => $res['scene_template'],
				'avoid_block'    => $res['avoid_block'],
				'extra_blocks'   => $res['extra_blocks'],
				'characters'     => $chars,
				'style_refs'     => $s['kit']['style_refs'],
			) ),
			'change_summary' => $res['change_summary'],
		);
		return rest_ensure_response( $proposal );
	}

	/** Draw a model sheet for one character and attach it as that character's first reference. */
	public static function series_model_sheet( WP_REST_Request $r ) {
		$s = self::series_or_error( $r['id'] );
		if ( is_wp_error( $s ) ) {
			return $s;
		}
		$name = sanitize_text_field( (string) $r->get_param( 'character' ) );
		$char = null;
		foreach ( $s['kit']['characters'] as $c ) {
			if ( 0 === strcasecmp( $c['name'], $name ) ) {
				$char = $c;
			}
		}
		if ( ! $char ) {
			return new WP_Error( 'pf_bad', 'Character not found in the prompt kit.', array( 'status' => 400 ) );
		}
		$refs = array_merge( $char['refs'], array_slice( $s['kit']['style_refs'], 0, 2 ) );
		$img  = PF_Gemini::generate( PF_Prompts::model_sheet_prompt( $s['kit'], $char ), $refs, array( 'aspect_ratio' => '16:9' ) );
		if ( is_wp_error( $img ) ) {
			return $img;
		}
		$att = PF_Images::save_bytes( $img['bytes'], $img['mime'], sanitize_title( $s['title'] . '-' . $char['name'] . '-model-sheet' ), $char['name'] . ' model sheet' );
		if ( is_wp_error( $att ) ) {
			return $att;
		}
		return rest_ensure_response( array( 'attachment' => PF_Images::info( $att ) ) );
	}

	/* ---------- issues ---------- */

	public static function issues_list( WP_REST_Request $r ) {
		return rest_ensure_response( PF_Store::list_issues( (int) $r->get_param( 'series' ) ) );
	}

	public static function issue_create( WP_REST_Request $r ) {
		$p = (array) $r->get_json_params();
		$s = self::series_or_error( isset( $p['series_id'] ) ? $p['series_id'] : 0 );
		if ( is_wp_error( $s ) ) {
			return $s;
		}
		return self::issue_out( PF_Store::save_issue( 0, array(
			'title'     => isset( $p['title'] ) ? $p['title'] : 'New issue',
			'series_id' => $s['id'],
			'number'    => isset( $p['number'] ) ? (int) $p['number'] : 1,
		) ) );
	}

	public static function issue_get( WP_REST_Request $r ) {
		return self::issue_out( self::issue_or_error( $r['id'] ) );
	}

	/** Save issue fields and page text. Generated data (versions, reviews) is kept from the stored copy. */
	public static function issue_save( WP_REST_Request $r ) {
		$issue = self::issue_or_error( $r['id'] );
		if ( is_wp_error( $issue ) ) {
			return $issue;
		}
		$p = (array) $r->get_json_params();
		foreach ( array( 'title', 'number', 'synopsis', 'lesson', 'aspect_ratio', 'image_size', 'lettering', 'continuity' ) as $k ) {
			if ( isset( $p[ $k ] ) ) {
				$issue[ $k ] = $p[ $k ];
			}
		}
		if ( isset( $p['pages'] ) && is_array( $p['pages'] ) ) {
			$stored = array();
			foreach ( $issue['pages'] as $sp ) {
				$stored[ $sp['uid'] ] = $sp;
			}
			$pages = array();
			foreach ( $p['pages'] as $in ) {
				if ( ! is_array( $in ) ) {
					continue;
				}
				$uid  = isset( $in['uid'] ) ? $in['uid'] : '';
				$base = isset( $stored[ $uid ] ) ? $stored[ $uid ] : PF_Store::new_page();
				foreach ( array( 'label', 'kind', 'summary', 'script', 'characters', 'extras', 'prompt_override', 'approved' ) as $k ) {
					if ( array_key_exists( $k, $in ) ) {
						$base[ $k ] = $in[ $k ];
					}
				}
				// The user may pick any stored version as current.
				if ( isset( $in['current'] ) ) {
					$valid = wp_list_pluck( $base['versions'], 'id' );
					if ( in_array( (int) $in['current'], array_map( 'intval', $valid ), true ) || 0 === (int) $in['current'] ) {
						$base['current'] = (int) $in['current'];
					}
				}
				$pages[] = $base;
			}
			$issue['pages'] = $pages;
		}
		return self::issue_out( PF_Store::save_issue( $issue['id'], $issue ) );
	}

	public static function issue_delete( WP_REST_Request $r ) {
		$issue = self::issue_or_error( $r['id'] );
		if ( is_wp_error( $issue ) ) {
			return $issue;
		}
		wp_trash_post( $issue['id'] );
		return rest_ensure_response( array( 'deleted' => true ) );
	}

	/** Claude writes the cover and every page script. Replaces pages that have no art yet; keeps drawn ones only if asked. */
	public static function issue_plan( WP_REST_Request $r ) {
		$issue = self::issue_or_error( $r['id'] );
		if ( is_wp_error( $issue ) ) {
			return $issue;
		}
		$series = self::series_or_error( $issue['series_id'] );
		if ( is_wp_error( $series ) ) {
			return $series;
		}
		$count = max( 1, min( 48, (int) $r->get_param( 'page_count' ) ) );
		$notes = sanitize_textarea_field( (string) $r->get_param( 'notes' ) );
		$res   = PF_Prompts::plan_issue( $series, $issue, $count, $notes );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$fresh = PF_Store::get_issue( $issue['id'] );
		$keep  = array();
		foreach ( $fresh['pages'] as $p ) {
			if ( $p['versions'] ) {
				$keep[] = $p; // Never throw away drawn art; old drawn pages stay at the end to reuse or delete.
			}
		}
		$pages = array();
		foreach ( (array) $res['pages'] as $p ) {
			$pages[] = PF_Store::new_page( array(
				'label'      => $p['label'],
				'kind'       => $p['kind'],
				'summary'    => $p['summary'],
				'script'     => $p['script'],
				'characters' => $p['characters'],
				'extras'     => $p['extras'],
			) );
		}
		foreach ( $keep as $k ) {
			$k['label'] = '(earlier) ' . preg_replace( '/^\(earlier\)\s*/', '', $k['label'] );
			$pages[]    = $k;
		}
		$fresh['pages']  = $pages;
		$fresh['lesson'] = $res['lesson'];
		if ( ! empty( $res['title'] ) && ( '' === $fresh['title'] || 'New issue' === $fresh['title'] ) ) {
			$fresh['title'] = $res['title'];
		}
		return self::issue_out( PF_Store::save_issue( $issue['id'], $fresh ) );
	}

	public static function page_prompt( WP_REST_Request $r ) {
		$issue = self::issue_or_error( $r['id'] );
		if ( is_wp_error( $issue ) ) {
			return $issue;
		}
		$series = self::series_or_error( $issue['series_id'] );
		if ( is_wp_error( $series ) ) {
			return $series;
		}
		list( , $page ) = PF_Store::find_page( $issue, $r['uid'] );
		if ( ! $page ) {
			return new WP_Error( 'pf_not_found', 'Page not found.', array( 'status' => 404 ) );
		}
		$refs = PF_Prompts::page_refs( $series, $issue, $page, self::prev_image( $issue, $page['uid'] ) );
		return rest_ensure_response( array(
			'prompt' => PF_Prompts::page_prompt( $series, $issue, $page ),
			'refs'   => array_values( PF_Images::info_map( $refs ) ),
		) );
	}

	public static function page_refine( WP_REST_Request $r ) {
		$issue = self::issue_or_error( $r['id'] );
		if ( is_wp_error( $issue ) ) {
			return $issue;
		}
		$series = self::series_or_error( $issue['series_id'] );
		if ( is_wp_error( $series ) ) {
			return $series;
		}
		list( , $page ) = PF_Store::find_page( $issue, $r['uid'] );
		if ( ! $page ) {
			return new WP_Error( 'pf_not_found', 'Page not found.', array( 'status' => 404 ) );
		}
		$res = PF_Prompts::refine_page( $series, $issue, $page, sanitize_textarea_field( (string) $r->get_param( 'instruction' ) ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return self::issue_out( PF_Store::update_page( $issue['id'], $page['uid'], function ( $p ) use ( $res ) {
			foreach ( array( 'label', 'summary', 'script', 'characters', 'extras' ) as $k ) {
				$p[ $k ] = $res[ $k ];
			}
			$p['prompt_override'] = '';
			return $p;
		} ) );
	}

	/** Draw (or redraw) a page with Nano Banana; the new image becomes a new version and the current one. */
	public static function page_draw( WP_REST_Request $r ) {
		$issue = self::issue_or_error( $r['id'] );
		if ( is_wp_error( $issue ) ) {
			return $issue;
		}
		$series = self::series_or_error( $issue['series_id'] );
		if ( is_wp_error( $series ) ) {
			return $series;
		}
		list( , $page ) = PF_Store::find_page( $issue, $r['uid'] );
		if ( ! $page ) {
			return new WP_Error( 'pf_not_found', 'Page not found.', array( 'status' => 404 ) );
		}
		$prompt = PF_Prompts::page_prompt( $series, $issue, $page );
		$refs   = PF_Prompts::page_refs( $series, $issue, $page, self::prev_image( $issue, $page['uid'] ) );
		$img    = PF_Gemini::generate( $prompt, $refs, array( 'aspect_ratio' => $issue['aspect_ratio'], 'image_size' => $issue['image_size'] ) );
		if ( is_wp_error( $img ) ) {
			return $img;
		}
		return self::store_version( $issue, $series, $page, $img, $prompt, 'drawn' );
	}

	/** Ask Nano Banana for a targeted edit of the current image. */
	public static function page_edit( WP_REST_Request $r ) {
		$issue = self::issue_or_error( $r['id'] );
		if ( is_wp_error( $issue ) ) {
			return $issue;
		}
		$series = self::series_or_error( $issue['series_id'] );
		if ( is_wp_error( $series ) ) {
			return $series;
		}
		list( , $page ) = PF_Store::find_page( $issue, $r['uid'] );
		if ( ! $page || ! $page['current'] ) {
			return new WP_Error( 'pf_bad', 'Draw the page before editing it.', array( 'status' => 400 ) );
		}
		$instruction = sanitize_textarea_field( (string) $r->get_param( 'instruction' ) );
		if ( '' === $instruction ) {
			return new WP_Error( 'pf_bad', 'Say what to change.', array( 'status' => 400 ) );
		}
		$prompt = 'Edit the first attached image, which is a finished comic book page. ' . $instruction . "\n\nChange nothing else: keep the layout, every character, colors, lettering and art style exactly as they are. The other attached images are character references to match.";
		$refs   = array_merge( array( $page['current'] ), array_slice( PF_Prompts::page_refs( $series, $issue, $page, 0 ), 0, 5 ) );
		$img    = PF_Gemini::generate( $prompt, $refs, array( 'aspect_ratio' => $issue['aspect_ratio'], 'image_size' => $issue['image_size'] ) );
		if ( is_wp_error( $img ) ) {
			return $img;
		}
		return self::store_version( $issue, $series, $page, $img, $prompt, 'edit: ' . wp_trim_words( $instruction, 12 ) );
	}

	private static function store_version( $issue, $series, $page, $img, $prompt, $note ) {
		$slug = sanitize_title( $series['title'] . '-' . $issue['number'] . '-' . ( $page['label'] ? $page['label'] : 'page' ) );
		$att  = PF_Images::save_bytes( $img['bytes'], $img['mime'], $slug, $issue['title'] . ' – ' . $page['label'] );
		if ( is_wp_error( $att ) ) {
			return $att;
		}
		return self::issue_out( PF_Store::update_page( $issue['id'], $page['uid'], function ( $p ) use ( $att, $prompt, $note ) {
			$p['versions'][] = array( 'id' => $att, 'at' => current_time( 'mysql' ), 'prompt' => $prompt, 'note' => $note );
			$p['current']    = $att;
			$p['review']     = null;
			$p['approved']   = false;
			return $p;
		} ) );
	}

	/** Claude reviews the current image against the bible, script and reference art. */
	public static function page_review( WP_REST_Request $r ) {
		$issue = self::issue_or_error( $r['id'] );
		if ( is_wp_error( $issue ) ) {
			return $issue;
		}
		$series = self::series_or_error( $issue['series_id'] );
		if ( is_wp_error( $series ) ) {
			return $series;
		}
		list( , $page ) = PF_Store::find_page( $issue, $r['uid'] );
		if ( ! $page || ! $page['current'] ) {
			return new WP_Error( 'pf_bad', 'Draw the page before reviewing it.', array( 'status' => 400 ) );
		}
		$prompt = PF_Prompts::page_prompt( $series, $issue, $page );
		foreach ( $page['versions'] as $v ) {
			if ( (int) $v['id'] === (int) $page['current'] && $v['prompt'] ) {
				$prompt = $v['prompt'];
			}
		}
		$res = PF_Prompts::review_page( $series, $issue, $page, $page['current'], $prompt );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$current = $page['current'];
		return self::issue_out( PF_Store::update_page( $issue['id'], $page['uid'], function ( $p ) use ( $res, $current ) {
			$p['review'] = array(
				'verdict'          => $res['verdict'],
				'issues'           => $res['issues'],
				'edit_instruction' => $res['edit_instruction'],
				'for'              => $current,
			);
			return $p;
		} ) );
	}

	/** Assemble the cover and pages (current versions, in order) into a PDF in the Media Library. */
	public static function issue_pdf( WP_REST_Request $r ) {
		$issue = self::issue_or_error( $r['id'] );
		if ( is_wp_error( $issue ) ) {
			return $issue;
		}
		$only_approved = (bool) $r->get_param( 'only_approved' );
		$ids = array();
		foreach ( $issue['pages'] as $p ) {
			if ( $p['current'] && ( ! $only_approved || $p['approved'] ) ) {
				$ids[] = $p['current'];
			}
		}
		PF_Claude::extend_time();
		$series = PF_Store::get_series( $issue['series_id'] );
		$title  = ( $series ? $series['title'] . ' ' . $issue['number'] . ' - ' : '' ) . $issue['title'];
		$pdf    = PF_PDF::build( $ids, $title );
		if ( is_wp_error( $pdf ) ) {
			return $pdf;
		}
		$issue['pdf_id'] = $pdf;
		return self::issue_out( PF_Store::save_issue( $issue['id'], $issue ) );
	}

	/** Images in the Media Library, newest first, for the reference picker. */
	public static function media_library( WP_REST_Request $r ) {
		$page = max( 1, (int) $r->get_param( 'page' ) );
		$q    = new WP_Query( array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_mime_type' => 'image',
			'posts_per_page' => 40,
			'paged'          => $page,
			'orderby'        => 'date',
			'order'          => 'DESC',
			'fields'         => 'ids',
			's'              => sanitize_text_field( (string) $r->get_param( 'search' ) ),
		) );
		$items = array();
		foreach ( $q->posts as $id ) {
			$i = PF_Images::info( $id );
			if ( $i ) {
				$items[] = $i;
			}
		}
		return rest_ensure_response( array( 'items' => $items, 'pages' => (int) $q->max_num_pages, 'page' => $page ) );
	}

	/** Upload one image file (multipart field "file") into the Media Library. */
	public static function media_upload( WP_REST_Request $r ) {
		$files = $r->get_file_params();
		if ( empty( $files['file'] ) ) {
			return new WP_Error( 'pf_bad', 'No file received.', array( 'status' => 400 ) );
		}
		$type = wp_check_filetype( $files['file']['name'] );
		if ( empty( $type['type'] ) || 0 !== strpos( $type['type'], 'image/' ) ) {
			return new WP_Error( 'pf_bad', 'Only image files can be uploaded here.', array( 'status' => 400 ) );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$_FILES = array( 'file' => $files['file'] ); // phpcs:ignore WordPress.Security.NonceVerification -- REST nonce already checked.
		$id = media_handle_upload( 'file', 0, array(), array( 'test_form' => false ) );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		return rest_ensure_response( PF_Images::info( $id ) );
	}

	public static function media_info( WP_REST_Request $r ) {
		$ids = array_map( 'intval', explode( ',', (string) $r->get_param( 'ids' ) ) );
		return rest_ensure_response( PF_Images::info_map( array_filter( $ids ) ) );
	}
}
