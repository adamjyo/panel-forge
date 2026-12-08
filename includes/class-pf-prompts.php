<?php
/**
 * Everything that turns the bible into model requests: Claude system prompts and schemas,
 * and the image prompt that is assembled word for word from the series prompt kit.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PF_Prompts {

	/* ======================= Image prompt assembly ======================= */

	/**
	 * Build the image prompt for a page: reference note + Style block + extra blocks +
	 * character blocks + page description + lettering + Avoid block. Blocks are copied verbatim,
	 * which is what keeps characters from drifting.
	 */
	public static function page_prompt( array $series, array $issue, array $page ) {
		if ( '' !== trim( $page['prompt_override'] ) ) {
			$prompt = $page['prompt_override'];
		} elseif ( 'starter' === $issue['prompt_mode'] && '' !== trim( $issue['starter'] ) ) {
			$prompt = self::starter_page_prompt( $issue, $page );
		} else {
			$prompt = self::kit_page_prompt( $series, $issue, $page );
		}
		if ( ! empty( $page['sketch'] ) ) {
			$prompt = 'The FIRST attached image is a rough sketch of this page by the creator. Follow its panel layout, composition, camera angles and character positions, but draw everything finished, in the art style described below. Do not copy the sketch\'s rough lines, paper or handwriting.' . "\n\n" . $prompt;
		}
		return $prompt;
	}

	/**
	 * The Issue 1 method: the session starter prompt (style, every character, lettering, never list)
	 * followed by the page prompt, exactly as it was pasted into the Gemini app. API calls have no chat
	 * memory, so the starter goes with every page.
	 */
	public static function starter_page_prompt( array $issue, array $page ) {
		$script = trim( $page['script'] );
		// A self-contained prompt (like the Issue 1 cover, which carries its own style) is sent alone.
		if ( false !== strpos( $script, 'ART STYLE:' ) ) {
			return $script;
		}
		return self::starter_for_api( $issue['starter'], $issue['lettering'] ) . "\n\n" . $script;
	}

	/** The starter as sent to the API: the chat-only last line removed and the chosen lettering option kept. */
	public static function starter_for_api( $starter, $lettering ) {
		$lines = preg_split( '/\r?\n/', trim( $starter ) );
		$out   = array();
		foreach ( $lines as $l ) {
			if ( preg_match( '/^\s*Reply\s+"?Ready"?/i', $l ) ) {
				continue;
			}
			if ( preg_match( '/^\s*LETTERING,\s*OPTION\s+([AB])\s*:\s*(.*)$/i', $l, $m ) ) {
				$want = 'in_image' === $lettering ? 'A' : ( 'blank_balloons' === $lettering ? 'B' : '' );
				if ( strtoupper( $m[1] ) === $want ) {
					$out[] = 'LETTERING: ' . $m[2];
				} elseif ( '' === $want && 'A' === strtoupper( $m[1] ) ) {
					$out[] = 'LETTERING: no speech bubbles, captions or text of any kind; leave clear space at the top of panels for lettering to be added later.';
				}
				continue;
			}
			$out[] = $l;
		}
		return trim( preg_replace( "/\n{3,}/", "\n\n", implode( "\n", $out ) ) );
	}

	/** A session starter prompt in the Issue 1 format, built from the series prompt kit. */
	public static function default_starter( array $series, array $issue ) {
		$kit   = $series['kit'];
		$shape = 'portrait';
		list( $w, $h ) = array_map( 'intval', explode( ':', $issue['aspect_ratio'] . ':1' ) );
		if ( $w > $h ) {
			$shape = 'landscape';
		} elseif ( $w === $h ) {
			$shape = 'square';
		}
		$t  = 'We are making pages for an original comic book series called ' . $series['title'] . '. I will send one page at a time. For every page, follow these rules exactly and keep every character identical from page to page. Use any uploaded images as the exact character designs and art style.' . "\n\n";
		$t .= 'PAGE FORMAT: one full comic book page (' . $issue['aspect_ratio'] . ' ' . $shape . '), with clean white gutters between panels, panel borders in black ink, laid out exactly as I describe.' . "\n\n";
		$style = trim( $kit['style_block'] );
		foreach ( $kit['extra_blocks'] as $b ) {
			$style .= ' ' . trim( $b['text'] );
		}
		$t .= 'ART STYLE: ' . $style . "\n\n";
		if ( $kit['characters'] ) {
			$t .= "CHARACTERS:\n";
			foreach ( $kit['characters'] as $c ) {
				$t .= '- ' . trim( $c['block'] ) . "\n";
			}
			$t .= "\n";
		}
		$t .= "LETTERING, OPTION A: draw speech bubbles and caption boxes with the exact words I give, in clean all-caps comic lettering, spelled exactly as written, with each bubble's tail pointing to the right speaker.\n";
		$t .= "LETTERING, OPTION B: draw empty white speech bubbles and caption boxes where I mark dialogue, with tails pointing to the right speaker, and no text anywhere.\n\n";
		$avoid = trim( preg_replace( '/^\s*Avoid:\s*/i', '', $kit['avoid_block'] ) );
		$avoid = trim( preg_replace( '/,?\s*text or lettering in the image/i', '', $avoid ) );
		if ( $avoid ) {
			$t .= 'NEVER: ' . $avoid . "\n\n";
		}
		$t .= 'Reply "Ready" and wait for page 1.';
		return $t;
	}

	/** Prompt assembled block by block from the prompt kit (the original Panel Forge method). */
	public static function kit_page_prompt( array $series, array $issue, array $page ) {
		$kit   = $series['kit'];
		$parts = array();

		$parts[] = 'Use the attached reference images as the exact character designs and art style. Keep faces, fur and feather colors, uniforms, armor, accent colors and badges exactly the same as in the references.';

		if ( $kit['style_block'] ) {
			$parts[] = trim( $kit['style_block'] );
		}
		foreach ( $kit['extra_blocks'] as $b ) {
			if ( in_array( $b['name'], $page['extras'], true ) ) {
				$parts[] = trim( $b['text'] );
			}
		}
		foreach ( self::page_characters( $kit, $page ) as $c ) {
			$parts[] = trim( $c['block'] );
		}

		$aspect = $issue['aspect_ratio'];
		if ( 'cover' === $page['kind'] ) {
			$format = 'Format: a single full-bleed comic book COVER illustration, aspect ratio ' . $aspect . ', one dramatic image, no panel borders.';
		} else {
			$format = 'Format: one full comic book page, aspect ratio ' . $aspect . ', laid out as the panels described below with clean white gutters between panels.';
		}
		$parts[] = $format;
		$parts[] = trim( $page['script'] );
		$parts[] = self::lettering_line( $issue['lettering'], $page['kind'] );

		$avoid = trim( $kit['avoid_block'] );
		if ( $avoid && 'in_image' === $issue['lettering'] ) {
			// The bible's Avoid block bans all text; when lettering is drawn in, only stray text is banned.
			$avoid = preg_replace( '/,?\s*text or lettering in the image/i', '', $avoid );
			$avoid = rtrim( $avoid, '. ' ) . ', any text other than the lettering written above, misspelled words.';
		}
		if ( $avoid ) {
			$parts[] = $avoid;
		}
		return implode( "\n\n", array_filter( $parts ) );
	}

	public static function lettering_line( $mode, $kind ) {
		if ( 'cover' === $kind ) {
			return 'Lettering: only the series title logo and the issue title, spelled exactly as written above, in bold hand-drawn comic lettering. No other text.';
		}
		switch ( $mode ) {
			case 'in_image':
				return 'Lettering: draw the dialogue and captions exactly as written above, in white speech balloons and yellow caption boxes, ALL CAPS hand-lettered comic font, spelled exactly as written. Sound effects as bold hand-drawn letters.';
			case 'blank_balloons':
				return 'Lettering: draw empty white speech balloons and caption boxes where the dialogue goes, with NO words inside them, so lettering can be added later.';
			default:
				return 'Lettering: no balloons, captions or text of any kind; leave clear space at the top of panels for lettering to be added later.';
		}
	}

	/** Kit characters named on the page (case-insensitive, also matching the first word). */
	public static function page_characters( array $kit, array $page ) {
		$out = array();
		foreach ( $page['characters'] as $want ) {
			$c = PF_Store::find_entry( $kit, $want );
			if ( $c ) {
				$out[ $c['id'] ? $c['id'] : $c['name'] ] = $c;
			}
		}
		return array_values( $out );
	}

	/**
	 * Reference images for a page, most important first: one per character, then style refs,
	 * then the previous page for continuity, then further character refs; capped by settings.
	 */
	public static function page_refs( array $series, array $issue, array $page, $prev_image = 0 ) {
		$max   = (int) PF_Settings::get( 'max_refs' );
		$kit   = $series['kit'];
		$chars = self::page_characters( $kit, $page );
		$refs  = array();
		foreach ( $chars as $c ) {
			if ( ! empty( $c['refs'] ) ) {
				$refs[] = $c['refs'][0];
			}
		}
		foreach ( array_slice( $kit['style_refs'], 0, 2 ) as $r ) {
			$refs[] = $r;
		}
		if ( $prev_image && $issue['continuity'] ) {
			$refs[] = $prev_image;
		}
		foreach ( $chars as $c ) {
			foreach ( array_slice( $c['refs'], 1 ) as $r ) {
				$refs[] = $r;
			}
		}
		if ( ! empty( $page['sketch'] ) ) {
			array_unshift( $refs, (int) $page['sketch'] ); // The prompt says the first image is the sketch.
		}
		$refs = array_values( array_unique( array_map( 'intval', $refs ) ) );
		return array_slice( $refs, 0, max( 1, min( 14, $max ) ) );
	}

	public static function model_sheet_prompt( array $kit, array $character ) {
		$parts = array_filter( array(
			trim( $kit['style_block'] ),
			trim( $character['block'] ),
			'Draw a character model sheet of ' . $character['name'] . ': full-body front, side and back views plus two facial expressions, on a plain white background, evenly lit, no text.',
			trim( $kit['avoid_block'] ),
		) );
		return implode( "\n\n", $parts );
	}

	/* ======================= Claude: shared context ======================= */

	public static function bible_context( array $series ) {
		$kit   = $series['kit'];
		$names = array_map( function ( $c ) {
			$a = PF_Store::aliases( $c );
			return $c['name'] . ( $a ? ' (also called ' . implode( ', ', $a ) . ')' : '' );
		}, $kit['characters'] );
		$extra = wp_list_pluck( $kit['extra_blocks'], 'name' );
		$ctx   = "<series_bible title=\"" . esc_attr( $series['title'] ) . "\">\n" . $series['bible'] . "\n</series_bible>\n\n";
		$ctx  .= "<prompt_kit>\n";
		$ctx  .= 'Characters with locked prompt blocks and reference art (use these exact names): ' . ( $names ? implode( '; ', $names ) : '(none yet)' ) . "\n";
		$ctx  .= 'Optional scene blocks (use these exact names): ' . ( $extra ? implode( '; ', $extra ) : '(none)' ) . "\n";
		if ( $kit['scene_template'] ) {
			$ctx .= 'Scene line template: ' . $kit['scene_template'] . "\n";
		}
		$ctx .= "</prompt_kit>";
		return $ctx;
	}

	private static function writer_rules() {
		return <<<TXT
You are the writer and art director of a comic book series. The series bible is the source of truth for characters, world, tone, style and rules: never contradict it, and keep every character in character.

How the page art is made: an image model draws each whole page from a prompt. The software builds that prompt by pasting the locked Style block, the locked prompt block of every character you list, and any optional scene blocks you list, then your page script, then an Avoid block. So:
- In "characters", list every kit character who appears on the page, using the exact kit names. Characters not in the kit can appear, but describe their look fully in the script.
- In "extras", list optional scene blocks that apply (for example a spacewalk block when characters are outside in suits).
- Do not restate the style or a kit character's look in the script; the blocks already do that. Do describe poses, expressions, camera, setting, action, lighting and props.
- Keep each page to 3 to 6 panels, and at most 3 kit characters in one panel when you can.

Write each page script ("page prompt") in exactly this shape, the format the creator used for Issue 1:
Page 7. Three wide horizontal panels stacked.
Panel 1: what we see, who is where, what they are doing, camera and lighting.
Shelby: "Captain... is it getting darker?"
Panel 2 (wide): ...
Reeda (over radio): "..."
Sound effect: "KA-CHUNK!"
Caption: "..."
The first line names the page number and the panel layout. Speakers use the short names readers know (Chowder, Shelby, Pip). A cover is one self-contained prompt with no panels.

Dialogue is short, punchy comic dialogue: at most about 20 words per balloon and 3 balloons per panel, so an image model can letter it cleanly. Spell names consistently.
TXT;
	}

	/* ======================= Claude: tasks ======================= */

	public static function page_schema_props() {
		return array(
			'label'      => array( 'type' => 'string', 'description' => 'Short page title, e.g. "Page 3: Into the nebula" or "Cover".' ),
			'kind'       => array( 'type' => 'string', 'enum' => array( 'cover', 'page' ) ),
			'summary'    => array( 'type' => 'string', 'description' => 'One or two sentences on what happens on this page.' ),
			'script'     => array( 'type' => 'string', 'description' => 'Panel-by-panel visual description with dialogue, captions and SFX.' ),
			'characters' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
			'extras'     => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
		);
	}

	public static function page_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => self::page_schema_props(),
			'required'             => array( 'label', 'kind', 'summary', 'script', 'characters', 'extras' ),
			'additionalProperties' => false,
		);
	}

	/** Plan a whole issue: cover + N pages. */
	public static function plan_issue( array $series, array $issue, $page_count, $notes ) {
		$system = self::writer_rules();
		$schema = array(
			'type'                 => 'object',
			'properties'           => array(
				'title'  => array( 'type' => 'string' ),
				'lesson' => array( 'type' => 'string', 'description' => 'The moral of the issue, in one sentence.' ),
				'pages'  => array( 'type' => 'array', 'items' => self::page_schema() ),
			),
			'required'             => array( 'title', 'lesson', 'pages' ),
			'additionalProperties' => false,
		);
		$ask  = '';
		$ask .= '<issue number="' . (int) $issue['number'] . '">' . "\n";
		$ask .= 'Working title: ' . $issue['title'] . "\n";
		if ( '' !== trim( $issue['plot'] ) ) {
			$ask .= "Plotting notes from the creator:\n" . $issue['plot'] . "\n";
		}
		$ask .= "The story:\n" . $issue['synopsis'] . "\n";
		$ideas = array();
		foreach ( $issue['pages'] as $p ) {
			if ( '' !== trim( $p['summary'] ) ) {
				$ideas[] = '- ' . $p['label'] . ': ' . $p['summary'];
			}
		}
		if ( $ideas ) {
			$ask .= "\nThe creator's page ideas, in order (follow them):\n" . implode( "\n", $ideas ) . "\n";
		}
		if ( $notes ) {
			$ask .= "\nExtra instructions for this plan:\n" . $notes . "\n";
		}
		$ask .= "</issue>\n\n";
		$ask .= 'Write the full issue: first a cover (kind "cover"; its script describes one dramatic cover image and the title text), then exactly ' . (int) $page_count . ' story pages (kind "page"), numbered in their labels. Follow the bible\'s format and series rules, including how the lesson is shown and how each issue ends. Keep any scenes, lines or beats the creator wrote, word for word.';
		return PF_Claude::ask( $system, array( PF_Claude::text_block( $ask ) ), $schema, array( 'context' => self::bible_context( $series ) ) );
	}

	/** Rewrite one page following an instruction. */
	public static function refine_page( array $series, array $issue, array $page, $instruction ) {
		$system = self::writer_rules();
		$ctx    = self::issue_outline( $issue, $page['uid'] );
		$ask    = $ctx . "\n\n";
		$ask   .= "<page_to_revise>\n" . wp_json_encode( array(
			'label'      => $page['label'],
			'kind'       => $page['kind'],
			'summary'    => $page['summary'],
			'script'     => $page['script'],
			'characters' => $page['characters'],
			'extras'     => $page['extras'],
		), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) . "\n</page_to_revise>\n\n";
		if ( ! empty( $page['review']['issues'] ) ) {
			$ask .= "Problems found in the last drawing of this page:\n- " . implode( "\n- ", $page['review']['issues'] ) . "\n\n";
		}
		$ask .= "Revise this page. Creator's instruction: " . ( $instruction ? $instruction : 'Tighten the script so the art reads clearly and matches the bible.' ) . "\nChange only what the instruction needs; keep everything else as it is.";
		return PF_Claude::ask( $system, array( PF_Claude::text_block( $ask ) ), self::page_schema(), array( 'context' => self::bible_context( $series ) ) );
	}

	private static function issue_outline( array $issue, $current_uid ) {
		$lines = array();
		foreach ( $issue['pages'] as $p ) {
			$mark    = ( $p['uid'] === $current_uid ) ? ' <-- this page' : '';
			$lines[] = '- ' . $p['label'] . ': ' . $p['summary'] . $mark;
		}
		return "<issue_outline title=\"" . esc_attr( $issue['title'] ) . "\" lesson=\"" . esc_attr( $issue['lesson'] ) . "\">\n" . implode( "\n", $lines ) . "\n</issue_outline>";
	}

	/** Check a drawn page against the bible, the script and the reference art. */
	public static function review_page( array $series, array $issue, array $page, $image_id, $prompt ) {
		$system = 'You are the art director of a comic series. You check finished page art against the series bible, the page script and the approved character reference art, and decide whether the page can go in the book. Be specific and practical: the creator fixes problems either by asking the image model for a small edit of this image, or by redrawing the page.';
		$schema = array(
			'type'                 => 'object',
			'properties'           => array(
				'verdict'          => array( 'type' => 'string', 'enum' => array( 'approve', 'edit', 'redraw' ), 'description' => 'approve = ready; edit = small fixable problems; redraw = wrong in ways an edit cannot fix.' ),
				'issues'           => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'Each problem in one short sentence: off-model characters, wrong colors or badges, garbled or misspelled lettering, missing story beats, style drift, anatomy errors.' ),
				'edit_instruction' => array( 'type' => 'string', 'description' => 'If verdict is edit: one precise instruction for the image model, naming what to change and saying to change nothing else. Otherwise empty.' ),
			),
			'required'             => array( 'verdict', 'issues', 'edit_instruction' ),
			'additionalProperties' => false,
		);
		$content   = array();
		// The bible goes in the cached system context (see PF_Claude::ask).
		$kit       = $series['kit'];
		foreach ( self::page_characters( $kit, $page ) as $c ) {
			if ( ! empty( $c['refs'] ) ) {
				$block = PF_Claude::image_block( $c['refs'][0] );
				if ( $block ) {
					$content[] = PF_Claude::text_block( 'Approved reference art for ' . $c['name'] . ':' );
					$content[] = $block;
				}
			}
		}
		$page_img = PF_Claude::image_block( $image_id );
		if ( ! $page_img ) {
			return new WP_Error( 'pf_image', 'Could not load the page image.', array( 'status' => 400 ) );
		}
		$content[] = PF_Claude::text_block( "The prompt the image model was given for this page:\n<prompt>\n" . $prompt . "\n</prompt>\n\nThe drawn page:" );
		$content[] = $page_img;
		$content[] = PF_Claude::text_block( 'Review the drawn page. Read every balloon and caption and flag any misspelled or garbled words. Compare every character with their reference art and prompt block. Check that each scripted panel and beat is there.' );
		return PF_Claude::ask( $system, $content, $schema, array( 'effort' => 'medium', 'context' => self::bible_context( $series ) ) );
	}

	/** Update the bible and prompt kit following an instruction (also used to extract a kit from an imported bible). */
	public static function assist_bible( array $series, $instruction ) {
		$system = 'You maintain the series bible and image prompt kit for a comic series. The bible is a markdown document. The prompt kit is what gets pasted word for word into every image prompt: a Style block (art style, plus the shared look of the main species and uniforms), optional extra scene blocks (e.g. spacewalk gear), a Scene line template, an Avoid block, and one locked prompt block per recurring character or vehicle that describes only their fixed look in one dense sentence starting with their name in capitals. Keep the creator\'s decisions; change only what the instruction asks. Return the complete bible, not a diff.';
		$char_schema = array(
			'type'                 => 'object',
			'properties'           => array(
				'name'  => array( 'type' => 'string' ),
				'block' => array( 'type' => 'string' ),
			),
			'required'             => array( 'name', 'block' ),
			'additionalProperties' => false,
		);
		$schema = array(
			'type'                 => 'object',
			'properties'           => array(
				'bible'          => array( 'type' => 'string', 'description' => 'The complete updated bible in markdown.' ),
				'style_block'    => array( 'type' => 'string' ),
				'scene_template' => array( 'type' => 'string' ),
				'avoid_block'    => array( 'type' => 'string' ),
				'extra_blocks'   => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'properties'           => array( 'name' => array( 'type' => 'string' ), 'text' => array( 'type' => 'string' ) ),
						'required'             => array( 'name', 'text' ),
						'additionalProperties' => false,
					),
				),
				'characters'     => array( 'type' => 'array', 'items' => $char_schema ),
				'change_summary' => array( 'type' => 'string', 'description' => 'Two or three sentences on what changed.' ),
			),
			'required'             => array( 'bible', 'style_block', 'scene_template', 'avoid_block', 'extra_blocks', 'characters', 'change_summary' ),
			'additionalProperties' => false,
		);
		$kit = $series['kit'];
		$current_kit = array(
			'style_block'    => $kit['style_block'],
			'scene_template' => $kit['scene_template'],
			'avoid_block'    => $kit['avoid_block'],
			'extra_blocks'   => $kit['extra_blocks'],
			'characters'     => array_map( function ( $c ) {
				return array( 'name' => $c['name'], 'block' => $c['block'] );
			}, $kit['characters'] ),
		);
		$ask  = "<series_bible title=\"" . esc_attr( $series['title'] ) . "\">\n" . $series['bible'] . "\n</series_bible>\n\n";
		$ask .= "<current_prompt_kit>\n" . wp_json_encode( $current_kit, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) . "\n</current_prompt_kit>\n\n";
		$ask .= "Creator's instruction: " . $instruction . "\n\nKeep the prompt kit in step with the bible: if the bible already contains prompt blocks, copy them exactly into the kit. Keep existing character names unchanged unless asked, so their reference images stay linked.";
		return PF_Claude::ask( $system, array( PF_Claude::text_block( $ask ) ), $schema );
	}
	/* ======================= Idea box -> prompt box ======================= */

	/** Turn a page's idea (and the creator's sketch, if any) into the page prompt. */
	public static function idea_to_prompt( array $series, array $issue, array $page, $page_number ) {
		$system  = self::writer_rules();
		$content = array();
		$ask     = self::issue_outline( $issue, $page['uid'] ) . "\n\n";
		if ( 'starter' === $issue['prompt_mode'] && '' !== trim( $issue['starter'] ) ) {
			$ask .= "<session_starter>\nThis is sent to the image model before your page prompt, so it already covers the art style and every character's look:\n" . $issue['starter'] . "\n</session_starter>\n\n";
		}
		$neighbours = self::neighbour_scripts( $issue, $page['uid'] );
		if ( $neighbours ) {
			$ask .= "<nearby_pages>\n" . $neighbours . "\n</nearby_pages>\n\n";
		}
		$content[] = PF_Claude::text_block( $ask );
		if ( ! empty( $page['sketch'] ) ) {
			$img = PF_Claude::image_block( $page['sketch'] );
			if ( $img ) {
				$content[] = PF_Claude::text_block( "The creator's rough sketch of this page. Follow its panel layout, who is where, and any notes written on it:" );
				$content[] = $img;
			}
		}
		$what = 'cover' === $page['kind'] ? 'the cover (one self-contained prompt, no panels; it may carry its own style and character notes)' : 'page ' . (int) $page_number;
		$tell = "Write the prompt for " . $what . " from the creator's idea" . ( ! empty( $page['sketch'] ) ? ' and sketch' : '' ) . ".\n<idea>\n" . ( '' !== trim( $page['summary'] ) ? $page['summary'] : '(no idea written yet: continue the story from the outline)' ) . "\n</idea>\n";
		if ( '' !== trim( $page['script'] ) ) {
			$tell .= "\nThe current prompt, to improve rather than start over where it still fits:\n<current_prompt>\n" . $page['script'] . "\n</current_prompt>\n";
		}
		$tell     .= "\nKeep any lines or beats in the idea word for word. Put the creator's idea, tidied, in summary.";
		$content[] = PF_Claude::text_block( $tell );
		return PF_Claude::ask( $system, $content, self::page_schema(), array( 'context' => self::bible_context( $series ) ) );
	}

	private static function neighbour_scripts( array $issue, $uid ) {
		list( $idx ) = PF_Store::find_page( $issue, $uid );
		$out = array();
		foreach ( array( $idx - 1, $idx + 1 ) as $i ) {
			if ( $i >= 0 && isset( $issue['pages'][ $i ] ) && '' !== trim( $issue['pages'][ $i ]['script'] ) ) {
				$out[] = ( $i < $idx ? 'Page before: ' : 'Page after: ' ) . $issue['pages'][ $i ]['label'] . "\n" . $issue['pages'][ $i ]['script'];
			}
		}
		return implode( "\n\n", $out );
	}

	/** Turn a bible entry's idea and sketch into its locked prompt block (a character, or the style). */
	public static function entry_prompt( array $series, $target, $index ) {
		$kit = $series['kit'];
		if ( 'style' === $target ) {
			$idea   = $kit['style_idea'];
			$sketch = $kit['style_sketch'];
			$cur    = $kit['style_block'];
			$what   = 'the Style block: the art style plus the shared look of the main species, uniforms, ships and settings, in a few dense sentences';
		} else {
			$c      = $kit['characters'][ $index ];
			$idea   = $c['idea'];
			$sketch = $c['sketch'];
			$cur    = $c['block'];
			$what   = 'the locked prompt block for ' . $c['name'] . ': only their fixed look (body shape, colors, face, clothing or armor, accent color, props), one dense sentence or two, starting with the name in capitals and a colon';
		}
		$system  = 'You maintain the image prompt kit of a comic series. Prompt blocks are pasted word for word into every image prompt, so they must be concrete, visual and stable: no story, no personality beyond a pose habit, no words that could change from page to page. Never contradict the series bible.';
		$content = array( PF_Claude::text_block( "Current style block:\n" . $kit['style_block'] ) );
		if ( $sketch ) {
			$img = PF_Claude::image_block( $sketch );
			if ( $img ) {
				$content[] = PF_Claude::text_block( "The creator's sketch for this entry:" );
				$content[] = $img;
			}
		}
		$content[] = PF_Claude::text_block( 'Write ' . $what . ".\n<idea>\n" . ( '' !== trim( $idea ) ? $idea : '(no idea written: tighten the current block)' ) . "\n</idea>\n<current_block>\n" . $cur . "\n</current_block>\nKeep the creator's decisions. If a sketch is attached, describe what it shows." );
		$schema = array(
			'type'                 => 'object',
			'properties'           => array( 'block' => array( 'type' => 'string' ) ),
			'required'             => array( 'block' ),
			'additionalProperties' => false,
		);
		return PF_Claude::ask( $system, $content, $schema, array( 'effort' => 'medium', 'context' => self::bible_context( $series ) ) );
	}

	/** Image prompt for a bible preview: a model sheet for a character, a sample illustration for the style. */
	public static function preview_prompt( array $kit, $target, $index ) {
		$sketch_note = 'The FIRST attached image is the creator\'s rough sketch: follow its design, shapes and proportions, but draw it finished in the art style below.';
		if ( 'style' === $target ) {
			$parts = array(
				$kit['style_sketch'] ? $sketch_note : '',
				trim( $kit['style_block'] ),
				'Draw one sample comic panel that shows off this art style' . ( '' !== trim( $kit['style_idea'] ) ? ': ' . trim( $kit['style_idea'] ) : ', with the main characters in a typical scene' ) . '. No text.',
				trim( $kit['avoid_block'] ),
			);
		} else {
			$c     = $kit['characters'][ $index ];
			$parts = array(
				$c['sketch'] ? $sketch_note : '',
				self::model_sheet_prompt( $kit, $c ),
			);
		}
		return implode( "\n\n", array_filter( $parts ) );
	}

	/** Plotting box -> a full story and a page-by-page breakdown of ideas. */
	public static function write_story( array $series, array $issue, $page_count ) {
		$system = 'You are the writer of a comic book series. The series bible is the source of truth for characters, world, tone, format and rules: never contradict it, and keep every character in character. You turn the creator\'s loose plotting notes into a complete issue story, then break it into pages.';
		$schema = array(
			'type'                 => 'object',
			'properties'           => array(
				'title'      => array( 'type' => 'string' ),
				'lesson'     => array( 'type' => 'string', 'description' => 'The moral of the issue in one sentence, if the bible calls for one.' ),
				'story'      => array( 'type' => 'string', 'description' => 'The full story in prose, beginning to end, in a few paragraphs, with the key lines of dialogue.' ),
				'cover_idea' => array( 'type' => 'string', 'description' => 'One or two sentences on the cover image.' ),
				'pages'      => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'properties'           => array(
							'title' => array( 'type' => 'string', 'description' => 'Short page title.' ),
							'idea'  => array( 'type' => 'string', 'description' => 'What happens on this page, beat by beat, with any key lines, in two to five sentences.' ),
						),
						'required'             => array( 'title', 'idea' ),
						'additionalProperties' => false,
					),
				),
			),
			'required'             => array( 'title', 'lesson', 'story', 'cover_idea', 'pages' ),
			'additionalProperties' => false,
		);
		$ask  = '';
		$ask .= '<issue number="' . (int) $issue['number'] . '">' . "\nWorking title: " . $issue['title'] . "\n";
		$ask .= "<plotting_notes>\n" . ( '' !== trim( $issue['plot'] ) ? $issue['plot'] : '(none: invent a story that fits the bible)' ) . "\n</plotting_notes>\n";
		if ( '' !== trim( $issue['synopsis'] ) ) {
			$ask .= "<current_story>\n" . $issue['synopsis'] . "\n</current_story>\n";
		}
		$ask .= "</issue>\n\n";
		$ask .= 'Write the full story of this issue from the plotting notes, then break it into exactly ' . (int) $page_count . ' story pages. Keep every idea, scene and line in the notes, word for word where the creator wrote lines. Follow the bible\'s format, including how the lesson is shown and how an issue ends.';
		return PF_Claude::ask( $system, array( PF_Claude::text_block( $ask ) ), $schema, array( 'context' => self::bible_context( $series ) ) );
	}

}
