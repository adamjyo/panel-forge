<?php
/**
 * Claude (Anthropic Messages API) client over the WordPress HTTP API.
 *
 * Requests stream (stream: true) so long answers such as a 22-page issue plan don't hit
 * server-side timeouts; the SSE body is parsed once the request completes.
 * JSON answers use structured outputs (output_config.format = json_schema).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PF_Claude {

	const ENDPOINT    = 'https://api.anthropic.com/v1/messages';
	const API_VERSION = '2026-10-21';

	/**
	 * @param string     $system   System prompt.
	 * @param array      $content  User message content blocks (text and image blocks).
	 * @param array|null $schema   JSON schema for structured output, or null for plain text.
	 * @param array      $opts     effort, max_tokens.
	 * @return array|string|WP_Error Decoded JSON (when $schema) or text.
	 */
	/**
	 * The system prompt, plus the series bible and prompt kit as a cached block. The bible is the
	 * largest and most repeated part of every request, so caching it means later calls on the same
	 * series (within 5 minutes of the last one) read it at a tenth of the normal input price.
	 */
	public static function system_blocks( $system, $context ) {
		$blocks = array( array( 'type' => 'text', 'text' => $system ) );
		if ( '' !== trim( (string) $context ) ) {
			$blocks[] = array( 'type' => 'text', 'text' => $context, 'cache_control' => array( 'type' => 'ephemeral' ) );
		} else {
			$blocks[0]['cache_control'] = array( 'type' => 'ephemeral' );
		}
		return $blocks;
	}

	public static function ask( $system, array $content, $schema = null, array $opts = array() ) {
		$key = PF_Settings::get( 'anthropic_key' );
		if ( ! $key ) {
			return new WP_Error( 'pf_no_key', 'Add your Anthropic API key in Panel Forge → Settings.', array( 'status' => 400 ) );
		}
		$effort = isset( $opts['effort'] ) ? $opts['effort'] : PF_Settings::get( 'claude_effort' );

		$body = array(
			'model'         => PF_Settings::get( 'claude_model' ),
			'max_tokens'    => isset( $opts['max_tokens'] ) ? (int) $opts['max_tokens'] : 64000,
			'stream'        => true,
			'system'        => self::system_blocks( $system, isset( $opts['context'] ) ? $opts['context'] : '' ),
			'messages'      => array(
				array( 'role' => 'user', 'content' => $content ),
			),
			'output_config' => array( 'effort' => $effort ),
		);
		if ( $schema ) {
			$body['output_config']['format'] = array(
				'type'   => 'json_schema',
				'schema' => $schema,
			);
		}
		$headers = array(
			'content-type'      => 'application/json',
			'x-api-key'         => $key,
			'anthropic-version' => self::API_VERSION,
		);
		if ( PF_Settings::get( 'claude_fallbacks' ) ) {
			// If a safety classifier declines, the API re-runs the request on a fallback model in the same call.
			$headers['anthropic-beta'] = 'server-side-fallback-2026-07-01';
			$body['fallbacks']         = 'default';
		}

		self::extend_time();
		$res = wp_remote_post( self::ENDPOINT, array(
			'timeout' => 600,
			'headers' => $headers,
			'body'    => wp_json_encode( $body ),
		) );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'pf_claude_http', 'Could not reach Claude: ' . $res->get_error_message(), array( 'status' => 502 ) );
		}
		$code = wp_remote_retrieve_response_code( $res );
		$raw  = wp_remote_retrieve_body( $res );
		if ( 200 !== $code ) {
			$err = json_decode( $raw, true );
			$msg = isset( $err['error']['message'] ) ? $err['error']['message'] : substr( $raw, 0, 500 );
			return new WP_Error( 'pf_claude_api', 'Claude API error (' . $code . '): ' . $msg, array( 'status' => 502 ) );
		}

		$parsed = self::parse_sse( $raw );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}
		if ( 'refusal' === $parsed['stop_reason'] ) {
			return new WP_Error( 'pf_claude_refusal', 'Claude declined this request. Try rewording the instruction.', array( 'status' => 422 ) );
		}
		if ( 'max_tokens' === $parsed['stop_reason'] ) {
			return new WP_Error( 'pf_claude_length', 'Claude ran out of room before finishing. Try fewer pages per request.', array( 'status' => 422 ) );
		}
		$text = trim( $parsed['text'] );
		if ( ! $schema ) {
			return $text;
		}
		$json = json_decode( $text, true );
		if ( ! is_array( $json ) ) {
			return new WP_Error( 'pf_claude_json', 'Claude returned an answer that was not valid JSON.', array( 'status' => 502 ) );
		}
		return $json;
	}

	/** Parse a Messages API SSE stream into final text and stop reason. */
	public static function parse_sse( $raw ) {
		$blocks      = array();
		$stop_reason = '';
		foreach ( preg_split( "/\r\n|\n|\r/", $raw ) as $line ) {
			if ( 0 !== strpos( $line, 'data:' ) ) {
				continue;
			}
			$ev = json_decode( trim( substr( $line, 5 ) ), true );
			if ( ! is_array( $ev ) || empty( $ev['type'] ) ) {
				continue;
			}
			switch ( $ev['type'] ) {
				case 'content_block_start':
					$cb = isset( $ev['content_block'] ) ? $ev['content_block'] : array();
					$type = isset( $cb['type'] ) ? $cb['type'] : '';
					if ( 'fallback' === $type ) {
						// A declined model handed over; the fallback model's answer starts fresh.
						$blocks = array();
						break;
					}
					$blocks[ $ev['index'] ] = array(
						'type' => $type,
						'text' => isset( $cb['text'] ) ? $cb['text'] : '',
					);
					break;
				case 'content_block_delta':
					$d = isset( $ev['delta'] ) ? $ev['delta'] : array();
					if ( isset( $d['type'] ) && 'text_delta' === $d['type'] && isset( $blocks[ $ev['index'] ] ) ) {
						$blocks[ $ev['index'] ]['text'] .= $d['text'];
					}
					break;
				case 'message_delta':
					if ( ! empty( $ev['delta']['stop_reason'] ) ) {
						$stop_reason = $ev['delta']['stop_reason'];
					}
					break;
				case 'error':
					$msg = isset( $ev['error']['message'] ) ? $ev['error']['message'] : 'unknown error';
					return new WP_Error( 'pf_claude_stream', 'Claude stream error: ' . $msg, array( 'status' => 502 ) );
			}
		}
		ksort( $blocks );
		$text = '';
		foreach ( $blocks as $b ) {
			if ( 'text' === $b['type'] ) {
				$text .= $b['text'];
			}
		}
		return array( 'text' => $text, 'stop_reason' => $stop_reason );
	}

	public static function text_block( $text ) {
		return array( 'type' => 'text', 'text' => (string) $text );
	}

	public static function image_block( $attachment_id ) {
		$img = PF_Images::load_b64( $attachment_id, 1568 );
		if ( is_wp_error( $img ) ) {
			return null;
		}
		return array(
			'type'   => 'image',
			'source' => array( 'type' => 'base64', 'media_type' => $img[0], 'data' => $img[1] ),
		);
	}

	public static function extend_time() {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 900 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		ignore_user_abort( true );
	}

	/** Cheap connectivity check. */
	public static function test() {
		$r = self::ask( 'Reply with the single word OK.', array( self::text_block( 'ping' ) ), null, array( 'effort' => 'low', 'max_tokens' => 2000 ) );
		return is_wp_error( $r ) ? $r : true;
	}
}
