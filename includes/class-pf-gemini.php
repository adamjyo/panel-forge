<?php
/**
 * Google Gemini image generation ("Nano Banana") client.
 *
 * Default: the Interactions API (POST /v1beta/interactions), which Google's image-generation
 * docs use as of late 2026. The older generateContent endpoint is kept as a fallback setting.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PF_Gemini {

	const BASE = 'https://generativelanguage.googleapis.com/v1beta/';

	/**
	 * Generate one image.
	 *
	 * @param string $prompt  Text prompt.
	 * @param array  $images  Attachment ids sent as input images, in order (references, or the image to edit first).
	 * @param array  $opts    aspect_ratio, image_size.
	 * @return array|WP_Error array( 'bytes' => ..., 'mime' => ..., 'text' => ... )
	 */
	public static function generate( $prompt, array $images = array(), array $opts = array() ) {
		$key = PF_Settings::get( 'gemini_key' );
		if ( ! $key ) {
			return new WP_Error( 'pf_no_key', 'Add your Google Gemini API key in Panel Forge → Settings.', array( 'status' => 400 ) );
		}
		$model  = PF_Settings::get( 'gemini_model' );
		$aspect = isset( $opts['aspect_ratio'] ) ? $opts['aspect_ratio'] : PF_Settings::get( 'aspect_ratio' );
		$size   = isset( $opts['image_size'] ) ? $opts['image_size'] : PF_Settings::get( 'image_size' );

		$loaded = array();
		foreach ( array_slice( $images, 0, 14 ) as $id ) {
			$img = PF_Images::load_b64( $id, 1536 );
			if ( ! is_wp_error( $img ) ) {
				$loaded[] = $img;
			}
		}

		if ( 'generateContent' === PF_Settings::get( 'gemini_endpoint' ) ) {
			$parts = array( array( 'text' => $prompt ) );
			foreach ( $loaded as $img ) {
				$parts[] = array( 'inline_data' => array( 'mime_type' => $img[0], 'data' => $img[1] ) );
			}
			$url  = self::BASE . 'models/' . rawurlencode( $model ) . ':generateContent';
			$body = array(
				'contents'         => array( array( 'role' => 'user', 'parts' => $parts ) ),
				'generationConfig' => array(
					'responseModalities' => array( 'TEXT', 'IMAGE' ),
					'imageConfig'        => array( 'aspectRatio' => $aspect, 'imageSize' => $size ),
				),
			);
		} else {
			$input = array( array( 'type' => 'text', 'text' => $prompt ) );
			foreach ( $loaded as $img ) {
				$input[] = array( 'type' => 'image', 'mime_type' => $img[0], 'data' => $img[1] );
			}
			$url  = self::BASE . 'interactions';
			$body = array(
				'model'           => $model,
				'input'           => $input,
				'response_format' => array(
					'type'         => 'image',
					'aspect_ratio' => $aspect,
					'image_size'   => $size,
				),
			);
		}

		PF_Claude::extend_time();
		$res = wp_remote_post( $url, array(
			'timeout' => 600,
			'headers' => array(
				'content-type'   => 'application/json',
				'x-goog-api-key' => $key,
			),
			'body'    => wp_json_encode( $body ),
		) );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'pf_gemini_http', 'Could not reach Gemini: ' . $res->get_error_message(), array( 'status' => 502 ) );
		}
		$code = wp_remote_retrieve_response_code( $res );
		$json = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code ) {
			$msg = isset( $json['error']['message'] ) ? $json['error']['message'] : substr( wp_remote_retrieve_body( $res ), 0, 500 );
			return new WP_Error( 'pf_gemini_api', 'Gemini API error (' . $code . '): ' . $msg, array( 'status' => 502 ) );
		}
		if ( ! is_array( $json ) ) {
			return new WP_Error( 'pf_gemini_json', 'Gemini returned an unreadable answer.', array( 'status' => 502 ) );
		}

		$found = array( 'image' => null, 'text' => '' );
		self::walk( $json, $found, false );
		if ( ! $found['image'] ) {
			$why = $found['text'] ? ' Gemini said: ' . wp_trim_words( $found['text'], 60 ) : '';
			if ( isset( $json['promptFeedback']['blockReason'] ) ) {
				$why .= ' Blocked: ' . $json['promptFeedback']['blockReason'] . '.';
			}
			return new WP_Error( 'pf_gemini_noimage', 'Gemini did not return an image.' . $why, array( 'status' => 422 ) );
		}
		$bytes = base64_decode( $found['image']['data'], true );
		if ( false === $bytes ) {
			return new WP_Error( 'pf_gemini_b64', 'Gemini returned image data that could not be decoded.', array( 'status' => 502 ) );
		}
		return array(
			'bytes' => $bytes,
			'mime'  => $found['image']['mime'] ? $found['image']['mime'] : 'image/png',
			'text'  => $found['text'],
		);
	}

	/**
	 * Walk the response and keep the last non-thought image and the model's text.
	 * Handles both shapes:
	 *  - Interactions: steps[] -> { type: model_output, content: [ { type: image, data, mime_type } ] }
	 *  - generateContent: candidates[].content.parts[] -> { inlineData: { mimeType, data } }
	 */
	private static function walk( $node, array &$found, $in_thought ) {
		if ( ! is_array( $node ) ) {
			return;
		}
		if ( isset( $node['type'] ) && 'thought' === $node['type'] ) {
			$in_thought = true;
		}
		if ( ! empty( $node['thought'] ) && true === $node['thought'] ) {
			$in_thought = true;
		}
		if ( ! $in_thought ) {
			if ( isset( $node['type'] ) && 'image' === $node['type'] && ! empty( $node['data'] ) && is_string( $node['data'] ) ) {
				$found['image'] = array( 'data' => $node['data'], 'mime' => isset( $node['mime_type'] ) ? $node['mime_type'] : '' );
			}
			foreach ( array( 'inlineData', 'inline_data' ) as $k ) {
				if ( isset( $node[ $k ]['data'] ) && is_string( $node[ $k ]['data'] ) ) {
					$m = isset( $node[ $k ]['mimeType'] ) ? $node[ $k ]['mimeType'] : ( isset( $node[ $k ]['mime_type'] ) ? $node[ $k ]['mime_type'] : '' );
					$found['image'] = array( 'data' => $node[ $k ]['data'], 'mime' => $m );
				}
			}
			if ( isset( $node['text'] ) && is_string( $node['text'] ) ) {
				$found['text'] .= ( $found['text'] ? "\n" : '' ) . $node['text'];
			}
		}
		foreach ( $node as $k => $child ) {
			if ( is_array( $child ) && ! in_array( $k, array( 'inlineData', 'inline_data' ), true ) ) {
				self::walk( $child, $found, $in_thought );
			}
		}
	}

	public static function test() {
		$key = PF_Settings::get( 'gemini_key' );
		if ( ! $key ) {
			return new WP_Error( 'pf_no_key', 'No Gemini API key saved.' );
		}
		$res = wp_remote_get( self::BASE . 'models/' . rawurlencode( PF_Settings::get( 'gemini_model' ) ), array(
			'timeout' => 30,
			'headers' => array( 'x-goog-api-key' => $key ),
		) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			$json = json_decode( wp_remote_retrieve_body( $res ), true );
			$msg = isset( $json['error']['message'] ) ? $json['error']['message'] : 'HTTP ' . $code;
			return new WP_Error( 'pf_gemini_test', $msg );
		}
		return true;
	}
}
