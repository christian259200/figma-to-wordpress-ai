<?php
/**
 * Test-only must-use plugin. Never ship this file.
 *
 * Answers requests to api.figma.com and to Figma's image storage with the fixture in
 * tests/fixtures/figma, with the same response shapes as the real REST API, and rejects
 * any token other than the local test one. Every request is logged without the token.
 */

defined( 'ABSPATH' ) || exit;

define( 'PAGEPORT_TEST_FIGMA_TOKEN', 'figd_TEST_local_only_not_a_real_token_0000' );
define( 'PAGEPORT_TEST_FIGMA_KEY', 'DEMOfileKey0000000000aa' );
define( 'PAGEPORT_TEST_FIXTURES', '/tests/fixtures/figma' );
define( 'PAGEPORT_TEST_CDN', 'https://figma-alpha-api.s3.us-west-2.amazonaws.com' );

function pageport_test_reply( $code, $body, $args, $type = 'application/json' ) {
	$body = is_string( $body ) ? $body : wp_json_encode( $body );
	$file = ! empty( $args['stream'] ) && ! empty( $args['filename'] ) ? $args['filename'] : null;
	if ( $file ) {
		file_put_contents( $file, $body );
	}
	return array(
		'headers'  => array( 'content-type' => $type ),
		'body'     => $file ? '' : $body,
		'response' => array(
			'code'    => $code,
			'message' => 200 === $code ? 'OK' : 'Error',
		),
		'cookies'  => array(),
		'filename' => $file,
	);
}

function pageport_test_log( $entry ) {
	$log   = get_option( 'pageport_test_figma_log', array() );
	$log[] = $entry;
	update_option( 'pageport_test_figma_log', $log, false );
}

add_filter(
	'pre_http_request',
	function ( $pre, $args, $url ) {
		$host    = (string) wp_parse_url( $url, PHP_URL_HOST );
		$path    = (string) wp_parse_url( $url, PHP_URL_PATH );
		$headers = array_change_key_case( isset( $args['headers'] ) ? (array) $args['headers'] : array(), CASE_LOWER );

		if ( 'figma-alpha-api.s3.us-west-2.amazonaws.com' === $host ) {
			pageport_test_log(
				array(
					'host'      => $host,
					'path'      => $path,
					'has_token' => isset( $headers['x-figma-token'] ),
				)
			);
			$file = PAGEPORT_TEST_FIXTURES . '/images/' . basename( $path );
			return is_file( $file ) ? pageport_test_reply( 200, file_get_contents( $file ), $args, 'image/png' ) : pageport_test_reply( 404, 'not found', $args, 'text/plain' );
		}
		if ( 'api.figma.com' !== $host ) {
			return $pre;
		}

		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$ok = isset( $headers['x-figma-token'] ) && hash_equals( PAGEPORT_TEST_FIGMA_TOKEN, (string) $headers['x-figma-token'] );
		pageport_test_log(
			array(
				'host'     => $host,
				'path'     => $path,
				'query'    => $query,
				'token_ok' => $ok,
			)
		);
		if ( ! $ok ) {
			return pageport_test_reply(
				403,
				array(
					'status' => 403,
					'err'    => 'Invalid token',
				),
				$args
			);
		}

		$key = PAGEPORT_TEST_FIGMA_KEY;
		if ( '/v1/me' === $path ) {
			return pageport_test_reply(
				200,
				array(
					'id'      => '1',
					'handle'  => 'Demo Designer',
					'img_url' => '',
					'email'   => 'designer@example.com',
				),
				$args
			);
		}
		if ( "/v1/files/$key" === $path ) {
			return pageport_test_reply( 200, file_get_contents( PAGEPORT_TEST_FIXTURES . '/file.json' ), $args );
		}
		if ( "/v1/files/$key/nodes" === $path ) {
			$nodes = json_decode( file_get_contents( PAGEPORT_TEST_FIXTURES . '/nodes.json' ), true );
			$ids   = explode( ',', isset( $query['ids'] ) ? (string) $query['ids'] : '' );
			$out   = array();
			foreach ( $ids as $id ) {
				$out[ $id ] = isset( $nodes['nodes'][ $id ] ) ? $nodes['nodes'][ $id ] : null;
			}
			$nodes['nodes'] = $out;
			return pageport_test_reply( 200, $nodes, $args );
		}
		if ( "/v1/files/$key/images" === $path ) {
			return pageport_test_reply(
				200,
				array(
					'error'  => false,
					'status' => 200,
					'meta'   => array(
						'images' => array(
							'a1b2c3d4e5f6heroimage00000000000000001' => PAGEPORT_TEST_CDN . '/images/hero.png',
							'f6e5d4c3b2a1teamimage00000000000000002' => PAGEPORT_TEST_CDN . '/images/team.png',
						),
					),
				),
				$args
			);
		}
		if ( "/v1/images/$key" === $path ) {
			$map    = array(
				'10:1'  => 'logo.png',
				'30:11' => 'icon-1.png',
				'30:21' => 'icon-2.png',
				'30:31' => 'icon-3.png',
			);
			$images = array();
			foreach ( explode( ',', isset( $query['ids'] ) ? (string) $query['ids'] : '' ) as $id ) {
				$images[ $id ] = isset( $map[ $id ] ) ? PAGEPORT_TEST_CDN . '/render/' . $map[ $id ] : null;
			}
			return pageport_test_reply(
				200,
				array(
					'err'    => null,
					'images' => $images,
				),
				$args
			);
		}
		return pageport_test_reply(
			404,
			array(
				'status' => 404,
				'err'    => 'Not found',
			),
			$args
		);
	},
	10,
	3
);
