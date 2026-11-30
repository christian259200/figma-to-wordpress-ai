<?php
/**
 * Global sections: a header, footer or any block shared by many pages, stored once as an Elementor template.
 * Editing it in Elementor changes it everywhere. Themes print it with pageport_global( 'header' ).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PagePort_Globals {

	const META   = '_pageport_global';
	const OPTION = 'pageport_globals';

	public static function init() {
		add_shortcode( 'pageport_global', array( __CLASS__, 'shortcode' ) );
	}

	/** @return array<string,int> Key => template id. */
	public static function all() {
		$map = get_option( self::OPTION, array() );
		return is_array( $map ) ? array_map( 'intval', $map ) : array();
	}

	public static function in_use() {
		return (bool) self::all();
	}

	public static function find( $key ) {
		$map = self::all();
		$id  = isset( $map[ $key ] ) ? $map[ $key ] : 0;
		return $id && 'publish' === get_post_status( $id ) ? $id : 0;
	}

	/**
	 * Creates or replaces a global section from HTML.
	 *
	 * @return int|WP_Error Template id.
	 */
	public static function upsert( $key, $title, $html ) {
		if ( ! PagePort_Elementor::available() ) {
			return new WP_Error( 'pageport_global', __( 'Elementor no está activo.', 'vibe2wp' ) );
		}
		$key = sanitize_key( $key );
		$id  = self::find( $key );
		if ( ! $id ) {
			$id = wp_insert_post(
				array(
					'post_type'   => 'elementor_library',
					'post_status' => 'publish',
					'post_title'  => $title,
				),
				true
			);
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			wp_set_object_terms( $id, 'section', 'elementor_library_type' );
			update_post_meta( $id, '_elementor_template_type', 'section' );
			update_post_meta( $id, self::META, $key );
		}
		$widgets  = 0;
		$scripts  = '';
		$elements = PagePort_Elementor::elements_from_html( $html, $widgets, $scripts );
		$document = \Elementor\Plugin::$instance->documents->get( $id, false );
		if ( ! $document || ! $elements ) {
			return new WP_Error( 'pageport_global', __( 'No se ha podido crear la sección global.', 'vibe2wp' ) );
		}
		if ( false === $document->save( array( 'elements' => $elements ) ) ) {
			return new WP_Error( 'pageport_global', __( 'Elementor no ha podido guardar la sección global.', 'vibe2wp' ) );
		}
		update_post_meta( $id, '_elementor_edit_mode', 'builder' );
		update_post_meta( $id, PagePort::META_MODE, PagePort_Elementor::MODE_THEME );
		$map         = self::all();
		$map[ $key ] = (int) $id;
		update_option( self::OPTION, $map, true );
		return (int) $id;
	}

	public static function delete( $key ) {
		$map = self::all();
		unset( $map[ sanitize_key( $key ) ] );
		update_option( self::OPTION, $map, true );
	}

	/** Rendered HTML of a global section, or '' when it does not exist. */
	public static function render( $key ) {
		$id = self::find( sanitize_key( $key ) );
		if ( ! $id || ! PagePort_Elementor::available() ) {
			return '';
		}
		return (string) \Elementor\Plugin::$instance->frontend->get_builder_content_for_display( $id, true );
	}

	public static function shortcode( $atts ) {
		$atts = shortcode_atts( array( 'key' => '' ), $atts, 'pageport_global' );
		return self::render( $atts['key'] );
	}
}

/** For themes: print a global section created with PagePort, e.g. echo pageport_global( 'header-en' ). */
function pageport_global( $key ) {
	return PagePort_Globals::render( $key );
}

function pageport_has_global( $key ) {
	return (bool) PagePort_Globals::find( sanitize_key( $key ) );
}
