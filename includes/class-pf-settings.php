<?php
/**
 * Plugin settings. API keys live in wp_options (not autoloaded) and are never sent back to the browser.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PF_Settings {

	const OPTION = 'pf_settings';

	public static function defaults() {
		return array(
			'anthropic_key'    => '',
			'claude_model'     => 'claude-opus-5-5',
			'claude_effort'    => 'high',
			'claude_fallbacks' => 1,
			'gemini_key'       => '',
			'gemini_model'     => 'gemini-3-pro-image',
			'gemini_endpoint'  => 'interactions',
			'image_size'       => '2K',
			'aspect_ratio'     => '2:3',
			'max_refs'         => 8,
			'github_token'     => '',
			'auto_update'      => 1,
			'page_path'        => 'forge',
		);
	}

	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/** Safe view for the browser: no keys, only whether they are set and their last 4 characters. */
	public static function public_view() {
		$s = self::all();
		$out = $s;
		foreach ( array( 'anthropic_key', 'gemini_key', 'github_token' ) as $k ) {
			$out[ $k ] = '';
			$out[ $k . '_set' ] = '' !== $s[ $k ];
			$out[ $k . '_hint' ] = '' !== $s[ $k ] ? '…' . substr( $s[ $k ], -4 ) : '';
		}
		return $out;
	}

	public static function save( array $in ) {
		$s = self::all();
		// Keys: only replace when a new value is typed; "-" clears.
		foreach ( array( 'anthropic_key', 'gemini_key', 'github_token' ) as $k ) {
			if ( isset( $in[ $k ] ) && '' !== trim( (string) $in[ $k ] ) ) {
				$v = trim( (string) $in[ $k ] );
				$s[ $k ] = ( '-' === $v ) ? '' : sanitize_text_field( $v );
			}
		}
		$text = array( 'claude_model', 'gemini_model' );
		foreach ( $text as $k ) {
			if ( isset( $in[ $k ] ) && '' !== trim( (string) $in[ $k ] ) ) {
				$s[ $k ] = preg_replace( '/[^a-zA-Z0-9._\-]/', '', (string) $in[ $k ] );
			}
		}
		if ( isset( $in['claude_effort'] ) && in_array( $in['claude_effort'], array( 'low', 'medium', 'high', 'xhigh', 'max' ), true ) ) {
			$s['claude_effort'] = $in['claude_effort'];
		}
		if ( isset( $in['page_path'] ) ) {
			$p = trim( preg_replace( '#[^a-zA-Z0-9\-_/]#', '', (string) $in['page_path'] ), '/' );
			if ( '' !== $p && ! in_array( strtolower( $p ), array( 'wp-admin', 'wp-login.php', 'wp-json' ), true ) ) {
				$s['page_path'] = $p;
			}
		}
		if ( isset( $in['auto_update'] ) ) {
			$s['auto_update'] = $in['auto_update'] ? 1 : 0;
		}
		if ( isset( $in['github_token'] ) && '' !== trim( (string) $in['github_token'] ) ) {
			PF_Updater::flush();
		}
		if ( isset( $in['claude_fallbacks'] ) ) {
			$s['claude_fallbacks'] = $in['claude_fallbacks'] ? 1 : 0;
		}
		if ( isset( $in['gemini_endpoint'] ) && in_array( $in['gemini_endpoint'], array( 'interactions', 'generateContent' ), true ) ) {
			$s['gemini_endpoint'] = $in['gemini_endpoint'];
		}
		if ( isset( $in['image_size'] ) && in_array( $in['image_size'], array( '1K', '2K', '4K' ), true ) ) {
			$s['image_size'] = $in['image_size'];
		}
		if ( isset( $in['aspect_ratio'] ) && in_array( $in['aspect_ratio'], self::aspect_ratios(), true ) ) {
			$s['aspect_ratio'] = $in['aspect_ratio'];
		}
		if ( isset( $in['max_refs'] ) ) {
			$s['max_refs'] = max( 0, min( 14, (int) $in['max_refs'] ) );
		}
		update_option( self::OPTION, $s, false );
		return self::public_view();
	}

	public static function aspect_ratios() {
		return array( '1:1', '2:3', '3:2', '3:4', '4:3', '4:5', '5:4', '9:16', '16:9', '21:9' );
	}
}
