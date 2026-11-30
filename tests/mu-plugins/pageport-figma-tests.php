<?php
/**
 * Test-only must-use plugin. Never ship this file.
 *
 * GET /wp-json/pageport-test/v1/figma runs the Figma import end to end against the mock in
 * pageport-figma-mock.php and returns one line per check.
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'pageport-test/v1',
			'/figma',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => 'pageport_figma_tests',
			)
		);
		register_rest_route(
			'pageport-test/v1',
			'/log',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => function () {
					$file = WP_CONTENT_DIR . '/debug.log';
					return new WP_REST_Response( is_file( $file ) ? substr( (string) file_get_contents( $file ), -6000 ) : 'no log' );
				},
			)
		);
	}
);

function pageport_test_walk( $elements, &$out ) {
	foreach ( $elements as $el ) {
		$out[] = $el;
		if ( ! empty( $el['elements'] ) ) {
			pageport_test_walk( $el['elements'], $out );
		}
	}
}

function pageport_test_store_token( $token ) {
	$m = new ReflectionMethod( 'PagePort_Figma', 'encrypt' );
	$m->setAccessible( true );
	update_option( PagePort_Figma::OPTION_TOKEN, $m->invoke( null, $token ), false );
}

function pageport_figma_tests() {
	wp_set_current_user( 1 );
	$lines = array();
	$fails = 0;
	$check = function ( $name, $ok, $detail = '' ) use ( &$lines, &$fails ) {
		if ( ! $ok ) {
			$fails++;
		}
		$lines[] = ( $ok ? 'ok   ' : 'FAIL ' ) . $name . ( $ok || '' === $detail ? '' : ' :: ' . ( is_string( $detail ) ? $detail : wp_json_encode( $detail ) ) );
	};
	$key   = PAGEPORT_TEST_FIGMA_KEY;
	$link  = 'https://www.figma.com/design/' . $key . '/Estudio-Demo?node-id=1-2&t=AbC123';
	$token = PAGEPORT_TEST_FIGMA_TOKEN;
	$opts  = array(
		'title'    => 'Landing desde Figma',
		'status'   => 'publish',
		'template' => 'elementor_canvas',
		'post_id'  => 0,
	);
	delete_option( 'pageport_test_figma_log' );
	delete_option( PagePort_Figma::OPTION_TOKEN );
	foreach ( get_posts( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'meta_key' => PagePort_Figma::ASSET_META, 'fields' => 'ids', 'numberposts' => -1 ) ) as $old ) {
		wp_delete_attachment( $old, true );
	}
	foreach ( get_posts( array( 'post_type' => 'page', 'post_status' => 'any', 'meta_key' => PagePort_Figma::META, 'fields' => 'ids', 'numberposts' => -1 ) ) as $old ) {
		wp_delete_post( $old, true );
	}

	// Links.
	$p = PagePort_Figma::parse_link( 'https://www.figma.com/design/ABCdef1234567890XYZabc/Landing?node-id=12-345&t=x' );
	$check( 'link: design URL with node-id', $p && 'ABCdef1234567890XYZabc' === $p['key'] && '12:345' === $p['node'], $p );
	$p = PagePort_Figma::parse_link( 'https://www.figma.com/file/ABCdef1234567890XYZabc/Landing?type=design&node-id=12%3A345' );
	$check( 'link: legacy file URL with encoded node-id', $p && '12:345' === $p['node'], $p );
	$p = PagePort_Figma::parse_link( 'https://www.figma.com/design/ABCdef1234567890XYZabc/branch/BRANCHkey1234567890ab/Landing' );
	$check( 'link: branch URL uses the branch key', $p && 'BRANCHkey1234567890ab' === $p['key'] && '' === $p['node'], $p );
	$p = PagePort_Figma::parse_link( 'ABCdef1234567890XYZabc' );
	$check( 'link: bare file key', $p && '' === $p['node'], $p );
	$check( 'link: other hosts rejected', null === PagePort_Figma::parse_link( 'https://figma.com.evil.example/design/ABCdef1234567890XYZabc/x' ) );
	$p = PagePort_Figma::parse_link( 'https://www.figma.com/design/ABCdef1234567890XYZabc/x?node-id=1-2%26ids%3D9' );
	$check( 'link: injected node-id dropped', $p && '' === $p['node'], $p );

	// Token storage.
	$r = PagePort_Figma::import( $link, $opts );
	$check( 'import without token asks for it', is_wp_error( $r ) && 'pageport_figma_token' === $r->get_error_code(), is_wp_error( $r ) ? $r->get_error_code() : 'no error' );
	pageport_test_store_token( 'figd_wrong_token_value_000000000000000' );
	$r = PagePort_Figma::import( $link, $opts );
	$check( 'wrong token reported in plain words', is_wp_error( $r ) && false !== strpos( $r->get_error_message(), 'rechaza el token' ), is_wp_error( $r ) ? $r->get_error_message() : 'imported' );
	pageport_test_store_token( $token );
	$raw = (string) get_option( PagePort_Figma::OPTION_TOKEN );
	$check( 'token stored encrypted', 0 === strpos( $raw, 'pp1:' ) && false === strpos( $raw, $token ) && false === strpos( base64_decode( substr( $raw, 4 ) ), $token ), substr( $raw, 0, 4 ) );
	$check( 'token option not autoloaded', 'no' === $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT autoload FROM {$GLOBALS['wpdb']->options} WHERE option_name = %s", PagePort_Figma::OPTION_TOKEN ) ) || 'off' === $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT autoload FROM {$GLOBALS['wpdb']->options} WHERE option_name = %s", PagePort_Figma::OPTION_TOKEN ) ) );

	// Import.
	delete_option( 'pageport_test_figma_log' );
	$r = PagePort_Figma::import( $link, $opts );
	$check( 'import succeeds', ! is_wp_error( $r ), is_wp_error( $r ) ? $r->get_error_message() : '' );
	if ( is_wp_error( $r ) ) {
		return rest_ensure_response( array( 'fails' => $fails, 'lines' => $lines ) );
	}
	$post_id = $r['post_id'];
	$check( 'page published with Elementor canvas', 'publish' === get_post_status( $post_id ) && 'elementor_canvas' === get_post_meta( $post_id, '_wp_page_template', true ) );
	$check( 'page marked as built with Elementor', 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true ) );

	$data = json_decode( (string) get_post_meta( $post_id, '_elementor_data', true ), true );
	$all  = array();
	pageport_test_walk( is_array( $data ) ? $data : array(), $all );
	$types = array();
	foreach ( $all as $el ) {
		$t           = 'widget' === $el['elType'] ? $el['widgetType'] : $el['elType'];
		$types[ $t ] = isset( $types[ $t ] ) ? $types[ $t ] + 1 : 1;
	}
	$check( 'seven top-level sections', 7 === count( $data ), count( $data ) );
	$check( 'top level made of containers', count( array_filter( $data, function ( $e ) { return 'container' === $e['elType'] && empty( $e['isInner'] ); } ) ) === count( $data ) );
	$check( 'only native widgets', ! array_diff( array_keys( $types ), array( 'container', 'heading', 'text-editor', 'image', 'button', 'divider' ) ), $types );
	$check( '9 headings', isset( $types['heading'] ) && 9 === $types['heading'], $types );
	$check( '12 text blocks', isset( $types['text-editor'] ) && 12 === $types['text-editor'], $types );
	$check( '5 buttons', isset( $types['button'] ) && 5 === $types['button'], $types );
	$check( '5 images (logo, 3 icons, photo)', isset( $types['image'] ) && 5 === $types['image'], $types );
	$check( '1 divider', isset( $types['divider'] ) && 1 === $types['divider'], $types );

	$find = function ( $fn ) use ( $all ) {
		foreach ( $all as $el ) {
			if ( $fn( $el ) ) {
				return $el;
			}
		}
		return null;
	};
	$by_title = function ( $title ) use ( $find ) {
		return $find(
			function ( $el ) use ( $title ) {
				return isset( $el['settings']['_title'] ) && $title === $el['settings']['_title'];
			}
		);
	};
	$h1 = array_filter( $all, function ( $e ) { return isset( $e['widgetType'] ) && 'heading' === $e['widgetType'] && 'h1' === $e['settings']['header_size']; } );
	$check( 'exactly one h1, the hero title', 1 === count( $h1 ) && 0 === strpos( reset( $h1 )['settings']['title'], 'Diseños de Figma' ) );
	$h = reset( $h1 );
	$check( 'h1 typography from Figma', 'DM Sans' === $h['settings']['typography_font_family'] && 56.0 === (float) $h['settings']['typography_font_size']['size'] && '700' === $h['settings']['typography_font_weight'] && '#FFFFFF' === $h['settings']['title_color'], $h['settings'] );
	$check( 'h1 smaller on phones', isset( $h['settings']['typography_font_size_mobile']['size'] ) && $h['settings']['typography_font_size_mobile']['size'] < 56 );

	$hero = $by_title( 'Hero' );
	$check( 'hero photo becomes the section background', $hero && 'classic' === $hero['settings']['background_background'] && ! empty( $hero['settings']['background_image']['id'] ) && 'cover' === $hero['settings']['background_size'], $hero ? $hero['settings'] : null );
	$check( 'hero dark overlay kept', $hero && 'rgba(11,21,48,0.55)' === $hero['settings']['background_overlay_color'], $hero ? $hero['settings'] : null );
	$hero_buttons = $hero ? array_filter( $hero['elements'], function ( $e ) { return 'container' === $e['elType'] && 'row' === $e['settings']['flex_direction']; } ) : array();
	$check( 'hero buttons side by side in a row', 1 === count( $hero_buttons ) && 2 === count( reset( $hero_buttons )['elements'] ) );

	$services = $by_title( 'Services' );
	$check( 'section keeps its 1200px content width', $services && 'boxed' === $services['settings']['content_width'] && 1200.0 === (float) $services['settings']['boxed_width']['size'], $services ? $services['settings'] : null );
	$cards = $by_title( 'Cards' );
	$check( 'cards in a row that stacks on phones', $cards && 'row' === $cards['settings']['flex_direction'] && 'column' === $cards['settings']['flex_direction_mobile'] && 3 === count( $cards['elements'] ), $cards ? $cards['settings'] : null );
	$card = $cards ? $cards['elements'][0] : null;
	$check( 'card style: fill, radius, border, shadow', $card && '#F7F7F0' === $card['settings']['background_color'] && '16' === $card['settings']['border_radius']['top'] && 'solid' === $card['settings']['border_border'] && 'yes' === $card['settings']['box_shadow_box_shadow_type'], $card ? $card['settings'] : null );
	$check( 'card width as a share of the row', $card && '%' === $card['settings']['width']['unit'] && abs( $card['settings']['width']['size'] - 32 ) < 0.1, $card ? $card['settings']['width'] : null );
	$badge = $by_title( 'Badge' );
	$check( 'pinned badge stays in the top-right corner', $badge && 'absolute' === $badge['settings']['position'] && 'end' === $badge['settings']['_offset_orientation_h'] && 24.0 === (float) $badge['settings']['_offset_x_end']['size'] && 'start' === $badge['settings']['_offset_orientation_v'] && 24.0 === (float) $badge['settings']['_offset_y']['size'] && 64.0 === (float) $badge['settings']['width_mobile']['size'], $badge ? $badge['settings'] : null );
	$logo_row = $by_title( 'Nav' );
	$check( 'logo keeps its size on phones', $logo_row && 'column' === $logo_row['settings']['flex_direction_mobile'] && 140.0 === (float) $by_title( 'Logo' )['settings']['_element_custom_width_mobile']['size'], $logo_row ? $logo_row['settings'] : null );
	$body = $by_title( 'Card body' );
	$check( 'bold words inside a paragraph', $body && false !== strpos( $body['settings']['editor'], '<strong>detectamos</strong>' ), $body ? $body['settings']['editor'] : null );
	$steps = $by_title( 'Steps' );
	$check( 'bullet list as a real list', $steps && 0 === strpos( $steps['settings']['editor'], '<ul><li>Brief y diseño en Figma</li>' ), $steps ? $steps['settings']['editor'] : null );
	$case = $by_title( 'Case link' );
	$check( 'text link kept', $case && false !== strpos( $case['settings']['editor'], 'href="https://example.com/caso"' ) );
	$check( 'hidden layers skipped', false === strpos( wp_json_encode( $data ), 'Nota interna' ) );

	$book = $find( function ( $e ) { return isset( $e['widgetType'] ) && 'button' === $e['widgetType'] && 'Reservar llamada' === $e['settings']['text']; } );
	$check( 'button text, link and colours', $book && 'https://example.com/reservar' === $book['settings']['link']['url'] && '#1455C8' === $book['settings']['background_color'] && '#FFFFFF' === $book['settings']['button_text_color'], $book ? $book['settings'] : null );
	$ghost = $find( function ( $e ) { return isset( $e['widgetType'] ) && 'button' === $e['widgetType'] && 'Hablar con nosotros' === $e['settings']['text']; } );
	$check( 'outline button: transparent with border', $ghost && 'rgba(0,0,0,0)' === $ghost['settings']['background_color'] && 'solid' === $ghost['settings']['border_border'], $ghost ? $ghost['settings'] : null );

	$cta = $by_title( 'CTA' );
	$check( 'brand gradient on the call to action', $cta && 'gradient' === $cta['settings']['background_background'] && '#1455C8' === $cta['settings']['background_color'] && '#E9F13A' === $cta['settings']['background_color_b'] && 90.0 === (float) $cta['settings']['background_gradient_angle']['size'], $cta ? $cta['settings'] : null );
	$photo = $by_title( 'Team photo' );
	$check( 'photo is an Image widget from the media library', $photo && wp_attachment_is_image( $photo['settings']['image']['id'] ) && 'cover' === $photo['settings']['object-fit'] && '24' === $photo['settings']['image_border_radius']['top'], $photo ? $photo['settings'] : null );
	$logo = $by_title( 'Logo' );
	$check( 'vector logo rendered as an image', $logo && 'image' === $logo['widgetType'] && wp_attachment_is_image( $logo['settings']['image']['id'] ) );

	$page_settings = get_post_meta( $post_id, '_elementor_page_settings', true );
	$check( 'page background from the frame fill', is_array( $page_settings ) && isset( $page_settings['background_color'] ) && '#F7F7F0' === $page_settings['background_color'], $page_settings );

	$assets = get_posts( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'meta_key' => PagePort_Figma::ASSET_META, 'fields' => 'ids', 'numberposts' => -1 ) );
	$check( 'six images in the media library', 6 === count( $assets ), count( $assets ) );

	$log      = get_option( 'pageport_test_figma_log', array() );
	$api      = array_filter( $log, function ( $e ) { return 'api.figma.com' === $e['host']; } );
	$cdn      = array_filter( $log, function ( $e ) { return 'api.figma.com' !== $e['host']; } );
	$check( 'every Figma API call carried the token', $api && ! array_filter( $api, function ( $e ) { return ! $e['token_ok']; } ) );
	$check( 'token never sent to the image storage', $cdn && ! array_filter( $cdn, function ( $e ) { return $e['has_token']; } ), count( $cdn ) );
	$check( 'renders asked as 2x PNG', (bool) array_filter( $api, function ( $e ) { return '/v1/images/' . PAGEPORT_TEST_FIGMA_KEY === $e['path'] && 'png' === $e['query']['format'] && '2' === (string) $e['query']['scale']; } ) );

	// The token must not leak anywhere the plugin writes or prints.
	$haystack = wp_json_encode( get_post_meta( $post_id ) );
	foreach ( $assets as $id ) {
		$haystack .= wp_json_encode( get_post_meta( $id ) ) . get_post_field( 'post_content', $id ) . get_post_field( 'guid', $id );
	}
	$check( 'token absent from page and media data', false === strpos( $haystack, $token ) );
	ob_start();
	PagePort_Figma::screen();
	$screen = ob_get_clean();
	$check( 'settings screen never prints the token', false === strpos( $screen, $token ) && false !== strpos( $screen, 'token guardado' ) && false !== strpos( $screen, 'value=""' ) );
	$check( 'settings screen lists the imported page', false !== strpos( $screen, 'Landing desde Figma' ) );

	// Re-import into the same page reuses the media.
	delete_option( 'pageport_test_figma_log' );
	$again = PagePort_Figma::import( $link, array_merge( $opts, array( 'post_id' => $post_id ) ) );
	$check( 're-import updates the same page', ! is_wp_error( $again ) && $again['post_id'] === $post_id, is_wp_error( $again ) ? $again->get_error_message() : $again['post_id'] );
	$assets2 = get_posts( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'meta_key' => PagePort_Figma::ASSET_META, 'fields' => 'ids', 'numberposts' => -1 ) );
	$cdn2    = array_filter( get_option( 'pageport_test_figma_log', array() ), function ( $e ) { return 'api.figma.com' !== $e['host']; } );
	$check( 're-import downloads no image twice', count( $assets2 ) === count( $assets ) && ! $cdn2, array( count( $assets2 ), count( $cdn2 ) ) );

	// Other links.
	$first = PagePort_Figma::import( 'https://www.figma.com/design/' . $key . '/Estudio-Demo', array_merge( $opts, array( 'title' => 'Sin node-id', 'status' => 'draft' ) ) );
	$check( 'file link imports its first frame', ! is_wp_error( $first ) && false !== strpos( $first['message'], '1 frames más' ), is_wp_error( $first ) ? $first->get_error_message() : $first['message'] );
	$none = PagePort_Figma::import( 'https://www.figma.com/design/' . $key . '/x?node-id=99-99', $opts );
	$check( 'unknown frame explained', is_wp_error( $none ) && false !== strpos( $none->get_error_message(), 'no encuentra ese frame' ), is_wp_error( $none ) ? $none->get_error_message() : 'imported' );
	if ( ! is_wp_error( $first ) ) {
		wp_delete_post( $first['post_id'], true );
	}

	update_option( 'pageport_test_last_page', $post_id, false );
	return rest_ensure_response(
		array(
			'fails'   => $fails,
			'post_id' => $post_id,
			'url'     => get_permalink( $post_id ),
			'message' => $r['message'],
			'lines'   => $lines,
		)
	);
}

// Local test sites only: /?pageport-test-login signs in as the first administrator for the browser walkthrough.
add_action(
	'init',
	function () {
		if ( ! isset( $_GET['pageport-test-login'] ) || ! defined( 'PAGEPORT_TEST_FIGMA_TOKEN' ) ) {
			return;
		}
		wp_set_current_user( 1 );
		wp_set_auth_cookie( 1 );
		wp_safe_redirect( admin_url( 'admin.php?page=pageport-figma' ) );
		exit;
	}
);
