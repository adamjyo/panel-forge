<?php
/**
 * REST API used by the studio screen. Namespace: panel-forge/v1.
 * Every route needs a logged-in user with a Forge class (PF_Users): studio routes need Creator or up,
 * people routes Manager or up, settings Owner;
 * plus the standard wp_rest nonce.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PF_Rest {

	const NS = 'panel-forge/v1';

	public static function can_edit() {
		return PF_Users::can( 'studio' );
	}

	public static function can_upload() {
		return PF_Users::can( 'studio' );
	}

	public static function can_members() {
		return PF_Users::can( 'members' );
	}

	public static function can_manage() {
		return PF_Users::can( 'settings' );
	}

	public static function register_routes() {
		$edit   = array( __CLASS__, 'can_edit' );
		$manage  = array( __CLASS__, 'can_manage' );
		$members = array( __CLASS__, 'can_members' );
		$id     = '(?P<id>\d+)';
		$uid    = '(?P<uid>[a-zA-Z0-9\-]+)';

		$routes = array(
			array( '/settings', 'GET', 'settings_get', $manage ),
			array( '/settings', 'POST', 'settings_save', $manage ),
			array( '/settings/test', 'POST', 'settings_test', $manage ),
			array( '/settings/update-check', 'POST', 'settings_update_check', $manage ),
			array( '/settings/update-install', 'POST', 'settings_update_install', $manage ),

			array( '/series', 'GET', 'series_list', $edit ),
			array( '/series', 'POST', 'series_create', $edit ),
			array( '/series/' . $id, 'GET', 'series_get', $edit ),
			array( '/series/' . $id, 'POST', 'series_save', $edit ),
			array( '/series/' . $id, 'DELETE', 'series_delete', $edit ),
			array( '/series/' . $id . '/assist', 'POST', 'series_assist', $edit ),
			array( '/series/' . $id . '/model-sheet', 'POST', 'series_model_sheet', $edit ),
			array( '/series/sample', 'POST', 'series_sample', $edit ),
			array( '/series/' . $id . '/sample-issue', 'POST', 'series_sample_issue', $edit ),
			array( '/series/' . $id . '/import-characters', 'POST', 'series_import_characters', $edit ),
			array( '/series/' . $id . '/entry-prompt', 'POST', 'series_entry_prompt', $edit ),
			array( '/series/' . $id . '/preview', 'POST', 'series_preview', $edit ),
			array( '/series/' . $id . '/sketch', 'POST', 'series_sketch', $edit ),

			array( '/issues', 'GET', 'issues_list', $edit ),
			array( '/issues', 'POST', 'issue_create', $edit ),
			array( '/issues/' . $id, 'GET', 'issue_get', $edit ),
			array( '/issues/' . $id, 'POST', 'issue_save', $edit ),
			array( '/issues/' . $id, 'DELETE', 'issue_delete', $edit ),
			array( '/issues/' . $id . '/plan', 'POST', 'issue_plan', $edit ),
			array( '/issues/' . $id . '/story', 'POST', 'issue_story', $edit ),
			array( '/issues/' . $id . '/pdf', 'POST', 'issue_pdf', $edit ),
			array( '/issues/' . $id . '/pages/' . $uid . '/prompt', 'GET', 'page_prompt', $edit ),
			array( '/issues/' . $id . '/pages/' . $uid . '/refine', 'POST', 'page_refine', $edit ),
			array( '/issues/' . $id . '/pages/' . $uid . '/draw', 'POST', 'page_draw', $edit ),
			array( '/issues/' . $id . '/pages/' . $uid . '/edit', 'POST', 'page_edit', $edit ),
			array( '/issues/' . $id . '/pages/' . $uid . '/review', 'POST', 'page_review', $edit ),
			array( '/issues/' . $id . '/pages/' . $uid . '/idea', 'POST', 'page_idea', $edit ),
			array( '/issues/' . $id . '/pages/' . $uid . '/attach', 'POST', 'page_attach', $edit ),
			array( '/issues/' . $id . '/starter-default', 'POST', 'issue_starter_default', $edit ),

			array( '/users', 'GET', array( 'PF_Users', 'rest_list' ), $members ),
			array( '/users', 'POST', array( 'PF_Users', 'rest_create' ), $members ),
			array( '/users/' . $id, 'POST', array( 'PF_Users', 'rest_update' ), $members ),
			array( '/users/' . $id . '/password', 'POST', array( 'PF_Users', 'rest_password' ), $members ),
			array( '/users/' . $id . '/link', 'POST', array( 'PF_Users', 'rest_link' ), $members ),

			array( '/media', 'GET', 'media_info', $edit ),
			array( '/media/library', 'GET', 'media_library', $edit ),
			array( '/media/upload', 'POST', 'media_upload', array( __CLASS__, 'can_upload' ) ),
		);
		foreach ( $routes as $r ) {
			register_rest_route( self::NS, $r[0], array(
				'methods'             => $r[1],
				'callback'            => is_array( $r[2] ) ? $r[2] : array( __CLASS__, $r[2] ),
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
		return $s;
	}

	private static function issue_or_error( $id ) {
		$i = PF_Store::get_issue( (int) $id );
		if ( ! $i ) {
			return new WP_Error( 'pf_not_found', 'Issue not found.', array( 'status' => 404 ) );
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
			$ids[] = $p['sketch'];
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
		$ids   = array_merge( $ids, $series['kit']['style_previews'], array( $series['kit']['style_sketch'] ) );
		foreach ( $series['kit']['characters'] as $c ) {
			$ids = array_merge( $ids, $c['refs'], $c['previews'], array( $c['sketch'] ) );
		}
		$ids = array_filter( $ids );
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
		$out           = PF_Settings::public_view();
		$out['update'] = PF_Updater::status();
		return rest_ensure_response( $out );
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

	public static function settings_update_install() {
		$r = PF_Updater::install_now();
		if ( is_wp_error( $r ) ) {
			return new WP_Error( $r->get_error_code(), $r->get_error_message(), array( 'status' => 500 ) );
		}
		return rest_ensure_response( $r );
	}

	/* ---------- series ---------- */

	public static function series_list() {
		return rest_ensure_response( PF_Store::list_series() );
	}

	public static function series_create( WP_REST_Request $r ) {
		$p = (array) $r->get_json_params();
		$s = PF_Store::save_series( 0, array(
			'title' => isset( $p['title'] ) ? $p['title'] : 'New series',
			'bible' => isset( $p['bible'] ) ? $p['bible'] : '',
			'kit'   => PF_Store::empty_kit(),
		) );
		if ( ! is_wp_error( $s ) && ! empty( $p['import'] ) && is_array( $p['import'] ) ) {
			$s = self::import_characters( $s, $p['import'] );
		}
		return self::series_out( $s );
	}

	public static function series_sample() {
		$bible = file_get_contents( PF_DIR . 'samples/otternauts-bible.md' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$kit   = json_decode( file_get_contents( PF_DIR . 'samples/otternauts-kit.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$series = PF_Store::save_series( 0, array(
			'title' => 'The Otternauts',
			'bible' => $bible,
			'kit'   => is_array( $kit ) ? $kit : PF_Store::empty_kit(),
		) );
		if ( ! is_wp_error( $series ) ) {
			self::import_issue_one( $series );
		}
		return self::series_out( $series );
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
		$in = array_merge( $s, array_intersect_key( $p, array_flip( array( 'title', 'bible', 'kit' ) ) ) );
		$in['kit'] = PF_Store::clean_kit( (array) $in['kit'] );
		// Renames, found by each entry's permanent code: carry the new name (and short names) everywhere.
		$pairs = self::rename_pairs( $s['kit'], $in['kit'] );
		if ( $pairs ) {
			$in['bible'] = self::replace_names( $in['bible'], $pairs );
			foreach ( array( 'style_block', 'scene_template', 'avoid_block', 'style_idea' ) as $k ) {
				$in['kit'][ $k ] = self::replace_names( $in['kit'][ $k ], $pairs );
			}
			foreach ( $in['kit']['extra_blocks'] as $i => $b ) {
				$in['kit']['extra_blocks'][ $i ]['text'] = self::replace_names( $b['text'], $pairs );
			}
			foreach ( $in['kit']['characters'] as $i => $c ) {
				foreach ( array( 'block', 'idea' ) as $k ) {
					$in['kit']['characters'][ $i ][ $k ] = self::replace_names( $c[ $k ], $pairs );
				}
			}
		}
		$out = PF_Store::save_series( $s['id'], $in );
		if ( ! is_wp_error( $out ) ) {
			self::update_issues_for( $s['id'], $s['kit'], $out['kit'], $pairs );
		}
		return self::series_out( $out );
	}

	/** Old => new text for every entry whose name or short names changed. */
	private static function rename_pairs( array $old_kit, array $new_kit ) {
		$old = array();
		foreach ( $old_kit['characters'] as $c ) {
			if ( $c['id'] ) {
				$old[ $c['id'] ] = $c;
			}
		}
		$pairs = array();
		foreach ( $new_kit['characters'] as $c ) {
			if ( ! $c['id'] || ! isset( $old[ $c['id'] ] ) ) {
				continue;
			}
			$o = $old[ $c['id'] ];
			if ( $o['name'] !== $c['name'] && '' !== $o['name'] && '' !== $c['name'] ) {
				$pairs[ $o['name'] ] = $c['name'];
			}
			$oa = PF_Store::aliases( $o );
			$na = PF_Store::aliases( $c );
			foreach ( $oa as $n => $alias ) {
				if ( isset( $na[ $n ] ) && $na[ $n ] !== $alias ) {
					$pairs[ $alias ] = $na[ $n ];
				}
			}
		}
		return $pairs;
	}

	/** Replace whole-word names, as written and in capitals ("Pip" and "PIP"), in one pass. */
	public static function replace_names( $text, array $pairs ) {
		if ( ! $pairs || '' === (string) $text ) {
			return $text;
		}
		$map = array();
		foreach ( $pairs as $from => $to ) {
			$from = (string) $from;
			$map[ $from ] = $to;
			$map[ mb_strtoupper( $from ) ] = mb_strtoupper( $to );
		}
		$keys = array_keys( $map );
		usort( $keys, function ( $a, $b ) {
			return strlen( (string) $b ) - strlen( (string) $a );
		} );
		$re  = '/(?<![\p{L}\p{N}_])(' . implode( '|', array_map( function ( $k ) {
			return preg_quote( (string) $k, '/' );
		}, $keys ) ) . ')(?![\p{L}\p{N}_])/u';
		$res = preg_replace_callback( $re, function ( $m ) use ( $map ) {
			return $map[ $m[1] ];
		}, (string) $text );
		return null === $res ? $text : $res;
	}

	/** After a bible save: page tags become codes, and renamed names are replaced in every issue's text. */
	private static function update_issues_for( $series_id, array $old_kit, array $new_kit, array $pairs ) {
		foreach ( PF_Store::list_issues( $series_id ) as $li ) {
			$issue  = PF_Store::get_issue( $li['id'] );
			$before = wp_json_encode( $issue );
			foreach ( array( 'plot', 'synopsis', 'lesson', 'starter', 'notes' ) as $k ) {
				$issue[ $k ] = self::replace_names( $issue[ $k ], $pairs );
			}
			foreach ( $issue['pages'] as $i => $pg ) {
				// Tags from before codes existed are names: resolve them against the old kit first.
				$tags = PF_Store::tag_ids( $old_kit, $pg['characters'] );
				$issue['pages'][ $i ]['characters'] = PF_Store::tag_ids( $new_kit, $tags );
				foreach ( array( 'label', 'summary', 'script', 'prompt_override' ) as $k ) {
					$issue['pages'][ $i ][ $k ] = self::replace_names( $pg[ $k ], $pairs );
				}
			}
			if ( wp_json_encode( $issue ) !== $before ) {
				PF_Store::save_issue( $issue['id'], $issue );
			}
		}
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
			$by_name[ strtolower( $c['name'] ) ] = $c;
		}
		$chars = array();
		foreach ( (array) $res['characters'] as $c ) {
			$key  = strtolower( $c['name'] );
			$old  = isset( $by_name[ $key ] ) ? $by_name[ $key ] : array( 'refs' => array(), 'idea' => '', 'sketch' => 0, 'previews' => array() );
			$chars[] = array_merge( $old, array( 'name' => $c['name'], 'block' => $c['block'] ) );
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
				'style_idea'     => $s['kit']['style_idea'],
				'style_sketch'   => $s['kit']['style_sketch'],
				'style_previews' => $s['kit']['style_previews'],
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
		$data = array(
			'title'     => isset( $p['title'] ) && '' !== trim( $p['title'] ) ? $p['title'] : 'New issue',
			'series_id' => $s['id'],
			'number'    => isset( $p['number'] ) ? (int) $p['number'] : 1,
			'synopsis'  => isset( $p['synopsis'] ) ? $p['synopsis'] : '',
			'plot'      => isset( $p['plot'] ) ? $p['plot'] : '',
		);
		// Build it out the same way as the latest issue with a session starter (Issue 1 for the Otternauts).
		$prev = null;
		foreach ( array_reverse( PF_Store::list_issues( $s['id'] ) ) as $li ) {
			if ( $li['starter'] ) {
				$prev = PF_Store::get_issue( $li['id'] );
				break;
			}
		}
		if ( $prev ) {
			foreach ( array( 'starter', 'prompt_mode', 'aspect_ratio', 'image_size', 'lettering', 'continuity' ) as $k ) {
				$data[ $k ] = $prev[ $k ];
			}
			$data['notes'] = 'Built the same way as #' . $prev['number'] . ' ' . $prev['title'] . ': every page sends the session starter prompt, then the page prompt.';
		} else {
			$data['starter'] = PF_Prompts::default_starter( $s, PF_Store::clean_issue( array() ) );
			$data['notes']   = 'Every page sends the session starter prompt (built from the bible\'s prompt kit), then the page prompt.';
		}
		if ( ! empty( $p['page_count'] ) ) {
			$data['pages'] = array( PF_Store::new_page( array( 'label' => 'Cover', 'kind' => 'cover' ) ) );
			for ( $n = 1; $n <= min( 48, (int) $p['page_count'] ); $n++ ) {
				$data['pages'][] = PF_Store::new_page( array( 'label' => 'Page ' . $n ) );
			}
		}
		return self::issue_out( PF_Store::save_issue( 0, $data ) );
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
		foreach ( array( 'title', 'number', 'synopsis', 'lesson', 'aspect_ratio', 'image_size', 'lettering', 'continuity', 'prompt_mode', 'starter', 'notes', 'plot' ) as $k ) {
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
				foreach ( array( 'label', 'kind', 'summary', 'script', 'characters', 'extras', 'prompt_override', 'approved', 'sketch' ) as $k ) {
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
			$series = PF_Store::get_series( $issue['series_id'] );
			if ( $series ) {
				foreach ( $pages as $i => $pg ) {
					$pages[ $i ]['characters'] = PF_Store::tag_ids( $series['kit'], $pg['characters'] );
				}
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
				'characters' => PF_Store::tag_ids( $series['kit'], $p['characters'] ),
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
		$res['characters'] = PF_Store::tag_ids( $series['kit'], $res['characters'] );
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
		$att  = PF_Images::save_bytes( $img['bytes'], $img['mime'], $slug, $issue['title'] . ' – ' . $page['label'], $issue['id'] );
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
		$pdf    = PF_PDF::build( $ids, $title, $issue['id'] );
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
	/* ---------- Issue 1 sample, ideas, sketches, previews ---------- */

	/** Add Issue 1 (The Fish Head Nebula) to an existing series, with its prompts and finished art. */
	public static function series_sample_issue( WP_REST_Request $r ) {
		$s = self::series_or_error( $r['id'] );
		if ( is_wp_error( $s ) ) {
			return $s;
		}
		// Add the two Issue 1 characters the first bible kit did not have.
		$kit   = json_decode( file_get_contents( PF_DIR . 'samples/otternauts-kit.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$names = array_map( 'strtolower', wp_list_pluck( $s['kit']['characters'], 'name' ) );
		$added = false;
		foreach ( (array) $kit['characters'] as $c ) {
			if ( in_array( $c['name'], array( 'Tobo', 'Space Fish' ), true ) && ! in_array( strtolower( $c['name'] ), $names, true ) ) {
				$s['kit']['characters'][] = $c;
				$added = true;
			}
		}
		if ( $added ) {
			$s = PF_Store::save_series( $s['id'], $s );
		}
		return self::issue_out( self::import_issue_one( $s ) );
	}

	private static function import_issue_one( array $series ) {
		PF_Claude::extend_time();
		$data = json_decode( file_get_contents( PF_DIR . 'samples/otternauts-issue-1.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'pf_sample', 'The Issue 1 sample file is missing.', array( 'status' => 500 ) );
		}
		$pages = $data['pages'];
		$data['pages']     = array();
		$data['series_id'] = $series['id'];
		$issue = PF_Store::save_issue( 0, $data );
		if ( is_wp_error( $issue ) ) {
			return $issue;
		}
		foreach ( $pages as $p ) {
			$art  = isset( $p['art'] ) ? $p['art'] : '';
			unset( $p['art'] );
			$p['characters'] = PF_Store::tag_ids( $series['kit'], $p['characters'] );
			$page = PF_Store::new_page( $p );
			$file = PF_DIR . 'samples/issue-1/' . basename( $art );
			if ( $art && file_exists( $file ) ) {
				$att = PF_Images::save_bytes( file_get_contents( $file ), 'image/jpeg', sanitize_title( 'otternauts-1-' . $page['label'] ), $issue['title'] . ' – ' . $page['label'], $issue['id'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				if ( ! is_wp_error( $att ) ) {
					$page['versions'][] = array(
						'id'     => $att,
						'at'     => current_time( 'mysql' ),
						'prompt' => PF_Prompts::page_prompt( $series, $issue, $page ),
						'note'   => 'Issue 1 original (Gemini app)',
					);
					$page['current']  = $att;
					$page['approved'] = true;
				}
			}
			$issue['pages'][] = $page;
		}
		return PF_Store::save_issue( $issue['id'], $issue );
	}

	/** Idea box -> prompt box: Claude writes the page prompt from the idea and the sketch. */
	public static function page_idea( WP_REST_Request $r ) {
		$issue = self::issue_or_error( $r['id'] );
		if ( is_wp_error( $issue ) ) {
			return $issue;
		}
		$series = self::series_or_error( $issue['series_id'] );
		if ( is_wp_error( $series ) ) {
			return $series;
		}
		list( $idx, $page ) = PF_Store::find_page( $issue, $r['uid'] );
		if ( ! $page ) {
			return new WP_Error( 'pf_not_found', 'Page not found.', array( 'status' => 404 ) );
		}
		$n = 0;
		for ( $i = 0; $i <= $idx; $i++ ) {
			if ( 'page' === $issue['pages'][ $i ]['kind'] ) {
				$n++;
			}
		}
		if ( preg_match( '/^Page\s+(\d+)/i', $page['label'], $m ) ) {
			$n = (int) $m[1];
		}
		$res = PF_Prompts::idea_to_prompt( $series, $issue, $page, $n );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$res['characters'] = PF_Store::tag_ids( $series['kit'], $res['characters'] );
		return self::issue_out( PF_Store::update_page( $issue['id'], $page['uid'], function ( $p ) use ( $res ) {
			foreach ( array( 'script', 'characters', 'extras' ) as $k ) {
				$p[ $k ] = $res[ $k ];
			}
			if ( '' === trim( $p['summary'] ) ) {
				$p['summary'] = $res['summary'];
			}
			if ( '' === trim( $p['label'] ) || preg_match( '/^(Page\s+\d+|Cover)$/i', trim( $p['label'] ) ) ) {
				$p['label'] = $res['label'];
			}
			$p['prompt_override'] = '';
			return $p;
		} ) );
	}

	/** Upload art (a new version) or a sketch for one page. Multipart: file, role = art|sketch. */
	public static function page_attach( WP_REST_Request $r ) {
		$issue = self::issue_or_error( $r['id'] );
		if ( is_wp_error( $issue ) ) {
			return $issue;
		}
		list( , $page ) = PF_Store::find_page( $issue, $r['uid'] );
		if ( ! $page ) {
			return new WP_Error( 'pf_not_found', 'Page not found.', array( 'status' => 404 ) );
		}
		$files = $r->get_file_params();
		if ( empty( $files['file'] ) ) {
			return new WP_Error( 'pf_upload', 'No file received.', array( 'status' => 400 ) );
		}
		$role = 'sketch' === $r->get_param( 'role' ) ? 'sketch' : 'art';
		$att  = PF_Images::save_upload( $files['file'], $issue['title'] . ' – ' . $page['label'] . ( 'sketch' === $role ? ' (sketch)' : '' ), $issue['id'] );
		if ( is_wp_error( $att ) ) {
			return $att;
		}
		return self::issue_out( PF_Store::update_page( $issue['id'], $page['uid'], function ( $p ) use ( $att, $role ) {
			if ( 'sketch' === $role ) {
				$p['sketch'] = $att;
				return $p;
			}
			$p['versions'][] = array( 'id' => $att, 'at' => current_time( 'mysql' ), 'prompt' => '', 'note' => 'uploaded' );
			$p['current']    = $att;
			$p['review']     = null;
			$p['approved']   = false;
			return $p;
		} ) );
	}

	/** Rebuild the issue's session starter from the series prompt kit. */
	public static function issue_starter_default( WP_REST_Request $r ) {
		$issue = self::issue_or_error( $r['id'] );
		if ( is_wp_error( $issue ) ) {
			return $issue;
		}
		$series = self::series_or_error( $issue['series_id'] );
		if ( is_wp_error( $series ) ) {
			return $series;
		}
		return rest_ensure_response( array( 'starter' => PF_Prompts::default_starter( $series, $issue ) ) );
	}

	private static function entry_target( WP_REST_Request $r, array $s ) {
		$target = 'style' === $r->get_param( 'target' ) ? 'style' : 'char';
		$index  = (int) $r->get_param( 'index' );
		if ( 'char' === $target && ! isset( $s['kit']['characters'][ $index ] ) ) {
			return new WP_Error( 'pf_bad', 'Character not found. Save the bible first.', array( 'status' => 400 ) );
		}
		return array( $target, $index );
	}

	/** Bible idea box -> prompt block. Returns the proposed block; the page puts it in the prompt box. */
	public static function series_entry_prompt( WP_REST_Request $r ) {
		$s = self::series_or_error( $r['id'] );
		if ( is_wp_error( $s ) ) {
			return $s;
		}
		$t = self::entry_target( $r, $s );
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		$res = PF_Prompts::entry_prompt( $s, $t[0], $t[1] );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return rest_ensure_response( array( 'block' => $res['block'] ) );
	}

	/** Generate a preview (character model sheet or style sample) with Nano Banana and keep it on the entry. */
	public static function series_preview( WP_REST_Request $r ) {
		$s = self::series_or_error( $r['id'] );
		if ( is_wp_error( $s ) ) {
			return $s;
		}
		$t = self::entry_target( $r, $s );
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		list( $target, $index ) = $t;
		$kit = $s['kit'];
		if ( 'style' === $target ) {
			$refs  = array_merge( $kit['style_sketch'] ? array( $kit['style_sketch'] ) : array(), array_slice( $kit['style_refs'], 0, 3 ) );
			$name  = 'style';
			$ratio = '3:2';
		} else {
			$c     = $kit['characters'][ $index ];
			$refs  = array_merge( $c['sketch'] ? array( $c['sketch'] ) : array(), array_slice( $c['refs'], 0, 2 ), array_slice( $kit['style_refs'], 0, 2 ) );
			$name  = $c['name'];
			$ratio = '16:9';
		}
		$img = PF_Gemini::generate( PF_Prompts::preview_prompt( $kit, $target, $index ), $refs, array( 'aspect_ratio' => $ratio ) );
		if ( is_wp_error( $img ) ) {
			return $img;
		}
		$att = PF_Images::save_bytes( $img['bytes'], $img['mime'], sanitize_title( $s['title'] . '-' . $name . '-preview' ), $name . ' preview', $s['id'] );
		if ( is_wp_error( $att ) ) {
			return $att;
		}
		$fresh = PF_Store::get_series( $s['id'] );
		if ( 'style' === $target ) {
			$fresh['kit']['style_previews'][] = $att;
		} elseif ( isset( $fresh['kit']['characters'][ $index ] ) ) {
			$fresh['kit']['characters'][ $index ]['previews'][] = $att;
		}
		return self::series_out( PF_Store::save_series( $s['id'], $fresh ) );
	}

	/** Upload a sketch for a bible entry. Multipart: file, target = style|char, index. */
	public static function series_sketch( WP_REST_Request $r ) {
		$s = self::series_or_error( $r['id'] );
		if ( is_wp_error( $s ) ) {
			return $s;
		}
		$t = self::entry_target( $r, $s );
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		$files = $r->get_file_params();
		if ( empty( $files['file'] ) ) {
			return new WP_Error( 'pf_upload', 'No file received.', array( 'status' => 400 ) );
		}
		$label = 'style' === $t[0] ? 'Style' : $s['kit']['characters'][ $t[1] ]['name'];
		$att   = PF_Images::save_upload( $files['file'], $label . ' sketch', $s['id'] );
		if ( is_wp_error( $att ) ) {
			return $att;
		}
		return rest_ensure_response( array( 'attachment' => PF_Images::info( $att ) ) );
	}

	/** Plotting box -> full story, plus one idea per page in the idea boxes of pages that have no art yet. */
	public static function issue_story( WP_REST_Request $r ) {
		$issue = self::issue_or_error( $r['id'] );
		if ( is_wp_error( $issue ) ) {
			return $issue;
		}
		$series = self::series_or_error( $issue['series_id'] );
		if ( is_wp_error( $series ) ) {
			return $series;
		}
		$count = max( 1, min( 48, (int) $r->get_param( 'page_count' ) ) );
		$res   = PF_Prompts::write_story( $series, $issue, $count );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$fresh = PF_Store::get_issue( $issue['id'] );
		$fresh['synopsis'] = $res['story'];
		$fresh['lesson']   = $res['lesson'];
		if ( ! empty( $res['title'] ) && ( '' === $fresh['title'] || 'New issue' === $fresh['title'] ) ) {
			$fresh['title'] = $res['title'];
		}
		// Fill idea boxes in order: cover first, then story pages. Pages with art keep their ideas.
		$ideas = array_merge( array( array( 'label' => 'Cover', 'kind' => 'cover', 'idea' => $res['cover_idea'] ) ), array_map( function ( $pi, $n ) {
			return array( 'label' => 'Page ' . ( $n + 1 ) . ': ' . $pi['title'], 'kind' => 'page', 'idea' => $pi['idea'] );
		}, $res['pages'], array_keys( $res['pages'] ) ) );
		$pages = array();
		$old   = $fresh['pages'];
		foreach ( $ideas as $i => $idea ) {
			$p = isset( $old[ $i ] ) ? $old[ $i ] : PF_Store::new_page( array( 'kind' => $idea['kind'] ) );
			if ( ! $p['versions'] ) {
				$p['summary'] = $idea['idea'];
				$p['label']   = $idea['label'];
				$p['kind']    = $idea['kind'];
			}
			$pages[] = $p;
		}
		foreach ( array_slice( $old, count( $ideas ) ) as $p ) {
			if ( $p['versions'] || '' !== trim( $p['script'] ) ) {
				$pages[] = $p; // Never drop art or written prompts.
			}
		}
		$fresh['pages'] = $pages;
		return self::issue_out( PF_Store::save_issue( $issue['id'], $fresh ) );
	}

	/**
	 * Copy characters, ships or creatures from other series into this one. Body: import =
	 * [ { from: series id, ids: [ entry codes ] } ]. Each copy gets its own new code, so later edits
	 * in one series don't change the other; prompt block, short names, idea, sketch, previews and
	 * reference art come along (the images are shared, not duplicated). Names already in this
	 * series are skipped.
	 */
	public static function series_import_characters( WP_REST_Request $r ) {
		$s = self::series_or_error( $r['id'] );
		if ( is_wp_error( $s ) ) {
			return $s;
		}
		$res = self::import_characters( $s, (array) $r->get_param( 'import' ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$out = self::series_out( $res );
		$out->header( 'X-PF-Skipped', (string) count( self::$skipped ) );
		$data            = $out->get_data();
		$data['skipped'] = self::$skipped;
		$out->set_data( $data );
		return $out;
	}

	private static $skipped = array();

	private static function import_characters( array $s, array $import ) {
		self::$skipped = array();
		$have = array_map( 'strtolower', wp_list_pluck( $s['kit']['characters'], 'name' ) );
		foreach ( $import as $set ) {
			$from = PF_Store::get_series( isset( $set['from'] ) ? (int) $set['from'] : 0 );
			if ( ! $from || (int) $from['id'] === (int) $s['id'] ) {
				continue;
			}
			$want = array_map( 'strval', (array) ( isset( $set['ids'] ) ? $set['ids'] : array() ) );
			foreach ( $from['kit']['characters'] as $c ) {
				if ( ! in_array( $c['id'], $want, true ) ) {
					continue;
				}
				if ( in_array( strtolower( $c['name'] ), $have, true ) ) {
					self::$skipped[] = $c['name'];
					continue;
				}
				$c['id']                  = ''; // A new code is given on save.
				$s['kit']['characters'][] = $c;
				$have[]                   = strtolower( $c['name'] );
			}
		}
		return PF_Store::save_series( $s['id'], $s );
	}

}
