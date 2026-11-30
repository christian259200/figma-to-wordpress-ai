<?php
/**
 * Visual editor: click a text, image or link on the imported page and change it. Saves into the HTML file.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PagePort_Editor {

	const QUERY = 'pageport_edit';

	public static function init() {
		add_action( 'wp_ajax_pageport_save', array( __CLASS__, 'ajax_save' ) );
		add_action( 'wp_ajax_pageport_upload', array( __CLASS__, 'ajax_upload' ) );
	}

	public static function url( $post_id ) {
		return add_query_arg( self::QUERY, '1', get_permalink( $post_id ) );
	}

	public static function is_request( $post_id ) {
		return isset( $_GET[ self::QUERY ] ) && current_user_can( 'edit_page', $post_id );
	}

	/** Builds the editable version of the page from its source HTML. */
	public static function view( $post_id, $source ) {
		$html = PagePort::rewrite_page( $post_id, PagePort_Fields::annotate( $source ) );
		$html = str_replace( PagePort::CLICK_SCRIPT, '', $html );

		$config = array(
			'ajax'   => admin_url( 'admin-ajax.php' ),
			'post'   => (int) $post_id,
			'nonce'  => wp_create_nonce( 'pageport_edit_' . $post_id ),
			'hash'   => md5( $source ),
			'exit'   => get_permalink( $post_id ),
			'upload' => current_user_can( 'upload_files' ),
		);
		$inject = '<script>window.PagePortEdit=' . wp_json_encode( $config ) . ';</script>'
			. '<script src="' . esc_url( plugins_url( 'assets/editor.js', PagePort::FILE ) . '?v=' . PagePort::VERSION ) . '"></script>'; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript

		$pos = strripos( $html, '</body>' );
		return false === $pos ? $html . $inject : substr_replace( $html, $inject, $pos, 0 );
	}

	public static function ajax_save() {
		$post_id = isset( $_POST['post'] ) ? (int) $_POST['post'] : 0;
		check_ajax_referer( 'pageport_edit_' . $post_id, 'nonce' );
		if ( ! current_user_can( 'edit_page', $post_id ) ) {
			wp_send_json_error( __( 'No tienes permisos para editar esta página.', 'vibe2wp' ), 403 );
		}
		$path = PagePort::page_path( $post_id );
		if ( ! $path ) {
			wp_send_json_error( __( 'Página no encontrada.', 'vibe2wp' ), 404 );
		}
		$source = (string) file_get_contents( $path );
		$hash   = isset( $_POST['hash'] ) ? sanitize_key( $_POST['hash'] ) : '';
		if ( md5( $source ) !== $hash ) {
			wp_send_json_error( __( 'La página ha cambiado desde que la abriste. Recarga y vuelve a intentarlo.', 'vibe2wp' ), 409 );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value is escaped in PagePort_Fields::apply().
		$changes = json_decode( isset( $_POST['changes'] ) ? wp_unslash( $_POST['changes'] ) : '', true );
		if ( ! is_array( $changes ) ) {
			wp_send_json_error( __( 'Datos no válidos.', 'vibe2wp' ), 400 );
		}
		$values = array();
		foreach ( $changes as $id => $value ) {
			if ( preg_match( '~^[tia]\d+$~', (string) $id ) && is_string( $value ) ) {
				$values[ $id ] = wp_check_invalid_utf8( $value );
			}
		}

		$updated = PagePort_Fields::apply( $source, $values );
		if ( false === file_put_contents( $path, $updated ) ) {
			wp_send_json_error( __( 'No se pudo guardar el archivo.', 'vibe2wp' ), 500 );
		}
		clean_post_cache( $post_id );
		do_action( 'litespeed_purge_post', $post_id );

		wp_send_json_success( array( 'hash' => md5( $updated ) ) );
	}

	public static function ajax_upload() {
		$post_id = isset( $_POST['post'] ) ? (int) $_POST['post'] : 0;
		check_ajax_referer( 'pageport_edit_' . $post_id, 'nonce' );
		if ( ! current_user_can( 'edit_page', $post_id ) || ! current_user_can( 'upload_files' ) ) {
			wp_send_json_error( __( 'No tienes permisos para subir archivos.', 'vibe2wp' ), 403 );
		}
		if ( empty( $_FILES['file']['name'] ) ) {
			wp_send_json_error( __( 'No se recibió ninguna imagen.', 'vibe2wp' ), 400 );
		}
		$type = wp_check_filetype( sanitize_file_name( wp_unslash( $_FILES['file']['name'] ) ) );
		if ( empty( $type['type'] ) || 0 !== strpos( $type['type'], 'image/' ) ) {
			wp_send_json_error( __( 'El archivo tiene que ser una imagen.', 'vibe2wp' ), 400 );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		$attachment = media_handle_upload( 'file', $post_id );
		if ( is_wp_error( $attachment ) ) {
			wp_send_json_error( $attachment->get_error_message(), 400 );
		}
		wp_send_json_success( array( 'url' => wp_get_attachment_url( $attachment ) ) );
	}
}
