<?php
/**
 * Figma import: reads a file or frame through the Figma REST API with the site owner's personal
 * access token and creates a page built with native Elementor elements.
 *
 * The token is stored encrypted, only used in server-side requests and never printed back.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PagePort_Figma {

	const OPTION_TOKEN   = 'pageport_figma_token';
	const OPTION_ACCOUNT = 'pageport_figma_account';
	const META           = '_pageport_figma';
	const ASSET_META     = '_pageport_figma_asset';
	const PAGE           = 'pageport-figma';
	const API            = 'https://api.figma.com';
	const MAX_IMAGES     = 120;
	const FRAME_TYPES    = array( 'FRAME', 'COMPONENT', 'COMPONENT_SET', 'INSTANCE', 'SECTION', 'GROUP' );

	public static function init() {
		require_once __DIR__ . '/class-figma-converter.php';
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_post_pageport_figma_token', array( __CLASS__, 'handle_token' ) );
		add_action( 'admin_post_pageport_figma_import', array( __CLASS__, 'handle_import' ) );
		add_filter( 'display_post_states', array( __CLASS__, 'post_state' ), 10, 2 );
	}

	public static function menu() {
		add_submenu_page( PagePort::SLUG, __( 'Importar desde Figma', 'vibe2wp' ), 'Figma', 'manage_options', self::PAGE, array( __CLASS__, 'screen' ) );
	}

	private static function page_url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'admin.php' ) );
	}

	private static function back( $type, $message ) {
		set_transient( 'vibe2wp_notice_' . get_current_user_id(), array( $type, $message ), 60 );
		wp_safe_redirect( self::page_url() );
		exit;
	}

	public static function post_state( $states, $post ) {
		if ( get_post_meta( $post->ID, self::META, true ) ) {
			$states['pageport_figma'] = 'Figma';
		}
		return $states;
	}

	/* ---------- Token ---------- */

	public static function token_source() {
		if ( defined( 'PAGEPORT_FIGMA_TOKEN' ) && '' !== (string) PAGEPORT_FIGMA_TOKEN ) {
			return 'constant';
		}
		return '' !== self::token() ? 'option' : '';
	}

	/** Never print this value: it is only for the X-Figma-Token header of server-side requests. */
	private static function token() {
		if ( defined( 'PAGEPORT_FIGMA_TOKEN' ) && '' !== (string) PAGEPORT_FIGMA_TOKEN ) {
			return (string) PAGEPORT_FIGMA_TOKEN;
		}
		$stored = (string) get_option( self::OPTION_TOKEN, '' );
		return '' === $stored ? '' : self::decrypt( $stored );
	}

	private static function cipher_key() {
		return hash( 'sha256', wp_salt( 'auth' ) . '|pageport-figma', true );
	}

	private static function encrypt( $plain ) {
		if ( function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ) ) {
			$iv     = random_bytes( 12 );
			$tag    = '';
			$cipher = openssl_encrypt( $plain, 'aes-256-gcm', self::cipher_key(), OPENSSL_RAW_DATA, $iv, $tag );
			if ( false !== $cipher ) {
				return 'pp1:' . base64_encode( $iv . $tag . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			}
		}
		return 'pp0:' . base64_encode( $plain ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	private static function decrypt( $stored ) {
		$raw = base64_decode( substr( $stored, 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw ) {
			return '';
		}
		if ( 0 === strpos( $stored, 'pp0:' ) ) {
			return $raw;
		}
		if ( 0 !== strpos( $stored, 'pp1:' ) || strlen( $raw ) < 29 || ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}
		$plain = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', self::cipher_key(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
		return false === $plain ? '' : $plain;
	}

	public static function handle_token() {
		if ( ! PagePort::can_manage() ) {
			wp_die( esc_html__( 'No tienes permisos.', 'vibe2wp' ) );
		}
		check_admin_referer( 'pageport_figma_token' );

		if ( ! empty( $_POST['delete'] ) ) {
			delete_option( self::OPTION_TOKEN );
			delete_option( self::OPTION_ACCOUNT );
			self::back( 'success', __( 'Token borrado de esta web.', 'vibe2wp' ) );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a token is an opaque string, validated below.
		$token = isset( $_POST['token'] ) ? trim( (string) wp_unslash( $_POST['token'] ) ) : '';
		if ( '' === $token ) {
			self::back( 'error', __( 'Pega tu token personal de Figma antes de guardar.', 'vibe2wp' ) );
		}
		if ( ! preg_match( '~^[\x21-\x7E]{20,256}$~', $token ) ) {
			self::back( 'error', __( 'Eso no parece un token de Figma. Cópialo entero, sin espacios.', 'vibe2wp' ) );
		}

		update_option( self::OPTION_TOKEN, self::encrypt( $token ), false );
		$me = self::request( '/v1/me', array(), $token );
		if ( is_wp_error( $me ) ) {
			delete_option( self::OPTION_ACCOUNT );
			self::back( 'warning', __( 'Token guardado, pero Figma no ha devuelto tu perfil. Es normal si el token solo tiene permiso de lectura de archivos; si al importar da error, crea un token nuevo con el permiso "File content: read".', 'vibe2wp' ) );
		}
		$handle = isset( $me['handle'] ) ? sanitize_text_field( (string) $me['handle'] ) : '';
		update_option( self::OPTION_ACCOUNT, $handle, false );
		/* translators: %s: Figma user name */
		self::back( 'success', sprintf( __( 'Token guardado. Conectado a Figma como %s.', 'vibe2wp' ), $handle ) );
	}

	/* ---------- Figma API ---------- */

	/**
	 * @return array|WP_Error Decoded JSON body.
	 */
	private static function request( $path, $query = array(), $token = null ) {
		$token = null === $token ? self::token() : $token;
		if ( '' === $token ) {
			return new WP_Error( 'pageport_figma_token', __( 'Primero guarda tu token personal de Figma en esta pantalla.', 'vibe2wp' ) );
		}
		$url = self::API . $path . ( $query ? '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ) : '' );
		$res = wp_remote_get(
			$url,
			array(
				'timeout'    => 60,
				'user-agent' => 'PagePort/' . PagePort::VERSION . '; WordPress',
				'headers'    => array(
					'X-Figma-Token' => $token,
					'Accept'        => 'application/json',
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			/* translators: %s: connection error */
			return new WP_Error( 'pageport_figma_http', sprintf( __( 'No se pudo conectar con Figma: %s', 'vibe2wp' ), $res->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code ) {
			$messages = array(
				400 => __( 'Figma no entiende la petición. Copia de nuevo el enlace del archivo o del frame.', 'vibe2wp' ),
				403 => __( 'Figma rechaza el token o no te deja abrir este archivo. Comprueba que el token es correcto, que tiene el permiso "File content: read" y que tu cuenta puede ver el archivo.', 'vibe2wp' ),
				404 => __( 'Figma no encuentra el archivo o el frame. Copia de nuevo el enlace desde Figma.', 'vibe2wp' ),
				429 => __( 'Figma ha limitado las peticiones de tu cuenta. Espera un minuto y vuelve a intentarlo.', 'vibe2wp' ),
			);
			/* translators: %d: HTTP status */
			$message = isset( $messages[ $code ] ) ? $messages[ $code ] : sprintf( __( 'Figma ha respondido con un error %d. Inténtalo de nuevo en unos minutos.', 'vibe2wp' ), $code );
			return new WP_Error( 'pageport_figma_api', $message );
		}
		if ( ! is_array( $body ) ) {
			return new WP_Error( 'pageport_figma_api', __( 'Figma ha devuelto una respuesta que no se puede leer.', 'vibe2wp' ) );
		}
		return $body;
	}

	/**
	 * Accepts figma.com/design|file|proto links (with or without node-id, branches included) or a bare file key.
	 *
	 * @return array{key:string,node:string}|null
	 */
	public static function parse_link( $input ) {
		$input = trim( (string) $input );
		$key   = '';
		if ( preg_match( '~^https?://(?:www\.)?figma\.com/(?:file|design|proto)/([A-Za-z0-9]{10,64})(?:/branch/([A-Za-z0-9]{10,64}))?(?:[/?#]|$)~i', $input, $m ) ) {
			$key = ! empty( $m[2] ) ? $m[2] : $m[1];
		} elseif ( preg_match( '~^[A-Za-z0-9]{10,64}$~', $input ) ) {
			$key = $input;
		}
		if ( '' === $key ) {
			return null;
		}
		$node = '';
		if ( preg_match( '~[?&#]node-id=([^&#]+)~', $input, $n ) ) {
			$node = str_replace( '-', ':', rawurldecode( $n[1] ) );
			if ( ! preg_match( '~^I?\d+:\d+(?:;\d+:\d+)*$~', $node ) ) {
				$node = '';
			}
		}
		return array(
			'key'  => $key,
			'node' => $node,
		);
	}

	/* ---------- Import ---------- */

	public static function handle_import() {
		if ( ! PagePort::can_manage() ) {
			wp_die( esc_html__( 'No tienes permisos.', 'vibe2wp' ) );
		}
		check_admin_referer( 'pageport_figma_import' );
		$url    = isset( $_POST['figma_url'] ) ? esc_url_raw( trim( (string) wp_unslash( $_POST['figma_url'] ) ) ) : '';
		$result = self::import(
			$url,
			array(
				'title'    => isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '',
				'status'   => ( isset( $_POST['status'] ) && 'publish' === $_POST['status'] ) ? 'publish' : 'draft',
				'template' => ( isset( $_POST['template'] ) && 'elementor_header_footer' === $_POST['template'] ) ? 'elementor_header_footer' : 'elementor_canvas',
				'post_id'  => isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0,
			)
		);
		if ( is_wp_error( $result ) ) {
			self::back( 'error', $result->get_error_message() );
		}
		self::back( 'success', $result['message'] );
	}

	/**
	 * @param string $link Figma file or frame link.
	 * @param array  $opts title, status, template, post_id (re-import into an existing page).
	 * @return array{post_id:int,message:string,stats:array}|WP_Error
	 */
	public static function import( $link, $opts ) {
		if ( ! PagePort_Elementor::available() ) {
			return new WP_Error( 'pageport_figma', __( 'Instala y activa Elementor para importar diseños de Figma.', 'vibe2wp' ) );
		}
		if ( ! \Elementor\Plugin::$instance->experiments->is_feature_active( 'container' ) ) {
			return new WP_Error( 'pageport_figma', __( 'Activa los contenedores Flexbox de Elementor (Elementor, Ajustes, Funciones) para importar desde Figma.', 'vibe2wp' ) );
		}
		$parsed = self::parse_link( $link );
		if ( ! $parsed ) {
			return new WP_Error( 'pageport_figma', __( 'Pega el enlace de un archivo o de un frame de Figma (figma.com/design/...).', 'vibe2wp' ) );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$key   = $parsed['key'];
		$node  = $parsed['node'];
		$other = 0;
		if ( '' === $node ) {
			$file = self::request( '/v1/files/' . rawurlencode( $key ), array( 'depth' => 2 ) );
			if ( is_wp_error( $file ) ) {
				return $file;
			}
			$frames = self::top_frames( isset( $file['document'] ) ? $file['document'] : array() );
			if ( ! $frames ) {
				return new WP_Error( 'pageport_figma', __( 'La primera página del archivo no tiene frames. Copia el enlace de un frame concreto.', 'vibe2wp' ) );
			}
			$node  = (string) $frames[0]['id'];
			$other = count( $frames ) - 1;
		}

		$res = self::request(
			'/v1/files/' . rawurlencode( $key ) . '/nodes',
			array( 'ids' => $node )
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$doc = isset( $res['nodes'][ $node ]['document'] ) ? $res['nodes'][ $node ]['document'] : null;
		if ( ! is_array( $doc ) ) {
			return new WP_Error( 'pageport_figma', __( 'Figma no encuentra ese frame. Copia el enlace con clic derecho en el frame, "Copy link to selection".', 'vibe2wp' ) );
		}
		if ( 'CANVAS' === $doc['type'] || 'DOCUMENT' === $doc['type'] ) {
			$frames = self::top_frames( 'CANVAS' === $doc['type'] ? array( 'children' => array( $doc ) ) : $doc );
			if ( ! $frames ) {
				return new WP_Error( 'pageport_figma', __( 'Esa página de Figma no tiene frames que importar.', 'vibe2wp' ) );
			}
			$other = count( $frames ) - 1;
			$doc   = $frames[0];
		}
		if ( ! in_array( $doc['type'], self::FRAME_TYPES, true ) ) {
			return new WP_Error( 'pageport_figma', __( 'El enlace apunta a una capa suelta. Selecciona el frame de la página entera y copia su enlace.', 'vibe2wp' ) );
		}

		$converter = new PagePort_Figma_Converter( $doc );
		$needs     = $converter->assets();
		$version   = isset( $res['lastModified'] ) ? (string) $res['lastModified'] : '';
		$assets    = self::fetch_assets( $key, $needs, $version );
		if ( is_wp_error( $assets ) ) {
			return $assets;
		}
		$built = $converter->convert( $assets['fills'], $assets['renders'] );
		if ( ! $built['elements'] ) {
			return new WP_Error( 'pageport_figma', __( 'El frame está vacío o solo tiene capas ocultas.', 'vibe2wp' ) );
		}

		$post_id = (int) $opts['post_id'];
		$title   = '' !== $opts['title'] ? $opts['title'] : sanitize_text_field( (string) $doc['name'] );
		if ( $post_id ) {
			$meta = get_post_meta( $post_id, self::META, true );
			if ( ! $meta || 'page' !== get_post_type( $post_id ) || ! current_user_can( 'edit_page', $post_id ) ) {
				return new WP_Error( 'pageport_figma', __( 'Esa página no se importó desde Figma.', 'vibe2wp' ) );
			}
		} else {
			$post_id = wp_insert_post(
				array(
					'post_type'    => 'page',
					'post_status'  => $opts['status'],
					'post_title'   => $title,
					'post_content' => '',
				),
				true
			);
			if ( is_wp_error( $post_id ) ) {
				return $post_id;
			}
		}

		$document = \Elementor\Plugin::$instance->documents->get( $post_id, false );
		if ( ! $document ) {
			return new WP_Error( 'pageport_figma', __( 'Elementor no puede abrir la página creada.', 'vibe2wp' ) );
		}
		$saved = $document->save(
			array(
				'elements' => $built['elements'],
				'settings' => array_merge( array( 'template' => $opts['template'] ), $built['settings'] ),
			)
		);
		if ( false === $saved ) {
			return new WP_Error( 'pageport_figma', __( 'Elementor no ha podido guardar la página.', 'vibe2wp' ) );
		}
		if ( method_exists( $document, 'set_is_built_with_elementor' ) ) {
			$document->set_is_built_with_elementor( true );
		}
		update_post_meta( $post_id, '_wp_page_template', $opts['template'] );
		update_post_meta(
			$post_id,
			self::META,
			array(
				'key'      => $key,
				'node'     => (string) $doc['id'],
				'name'     => sanitize_text_field( (string) $doc['name'] ),
				'link'     => esc_url_raw( $link ),
				'version'  => sanitize_text_field( $version ),
				'imported' => time(),
				'template' => $opts['template'],
			)
		);
		clean_post_cache( $post_id );
		do_action( 'litespeed_purge_post', $post_id );

		$stats   = $converter->stats();
		$message = sprintf(
			/* translators: 1: frame name, 2: containers, 3: headings, 4: texts, 5: images, 6: buttons */
			__( 'Página creada desde "%1$s": %2$d contenedores, %3$d títulos, %4$d textos, %5$d imágenes y %6$d botones, todos editables en Elementor.', 'vibe2wp' ),
			sanitize_text_field( (string) $doc['name'] ),
			$stats['container'],
			$stats['heading'],
			$stats['text-editor'],
			$stats['image'],
			$stats['button']
		);
		if ( $stats['missing'] || $assets['failed'] ) {
			/* translators: %d: number of images */
			$message .= ' ' . sprintf( __( '%d imágenes no se pudieron descargar de Figma.', 'vibe2wp' ), max( $stats['missing'], $assets['failed'] ) );
		}
		if ( $other > 0 ) {
			/* translators: %d: number of frames */
			$message .= ' ' . sprintf( __( 'El archivo tiene %d frames más: para importar otro, copia el enlace de ese frame.', 'vibe2wp' ), $other );
		}
		return array(
			'post_id' => (int) $post_id,
			'message' => $message,
			'stats'   => $stats,
		);
	}

	/** Top-level frames of the first page of a document (or of a page). */
	private static function top_frames( $document ) {
		$pages = isset( $document['children'] ) && is_array( $document['children'] ) ? $document['children'] : array();
		foreach ( $pages as $page ) {
			$frames = array();
			foreach ( isset( $page['children'] ) && is_array( $page['children'] ) ? $page['children'] : array() as $child ) {
				if ( isset( $child['type'] ) && in_array( $child['type'], self::FRAME_TYPES, true ) && ( ! isset( $child['visible'] ) || false !== $child['visible'] ) ) {
					$frames[] = $child;
				}
			}
			if ( $frames ) {
				return $frames;
			}
		}
		return array();
	}

	/**
	 * Downloads image fills and rendered layers into the media library, reusing earlier imports.
	 *
	 * @return array{fills:array,renders:array,failed:int}|WP_Error
	 */
	private static function fetch_assets( $key, $needs, $version ) {
		$out   = array(
			'fills'   => array(),
			'renders' => array(),
			'failed'  => 0,
		);
		$fills   = array_slice( $needs['fills'], 0, self::MAX_IMAGES );
		$renders = array_slice( $needs['renders'], 0, max( 0, self::MAX_IMAGES - count( $fills ) ) );
		$out['failed'] += count( $needs['fills'] ) + count( $needs['renders'] ) - count( $fills ) - count( $renders );

		if ( $fills ) {
			$todo = array();
			foreach ( $fills as $ref ) {
				$found = self::existing_asset( 'fill:' . $ref );
				if ( $found ) {
					$out['fills'][ $ref ] = $found;
				} else {
					$todo[] = $ref;
				}
			}
			if ( $todo ) {
				$res = self::request( '/v1/files/' . rawurlencode( $key ) . '/images' );
				if ( is_wp_error( $res ) ) {
					return $res;
				}
				$urls = isset( $res['meta']['images'] ) && is_array( $res['meta']['images'] ) ? $res['meta']['images'] : array();
				foreach ( $todo as $ref ) {
					$asset = empty( $urls[ $ref ] ) ? null : self::sideload( (string) $urls[ $ref ], 'figma-' . substr( preg_replace( '~[^a-z0-9]~i', '', $ref ), 0, 12 ), 'fill:' . $ref );
					if ( $asset ) {
						$out['fills'][ $ref ] = $asset;
					} else {
						$out['failed']++;
					}
				}
			}
		}

		$todo = array();
		foreach ( $renders as $id ) {
			$found = self::existing_asset( 'render:' . $key . ':' . $id . ':' . $version );
			if ( $found ) {
				$out['renders'][ $id ] = $found;
			} else {
				$todo[] = $id;
			}
		}
		foreach ( array_chunk( $todo, 50 ) as $chunk ) {
			$res = self::request(
				'/v1/images/' . rawurlencode( $key ),
				array(
					'ids'    => implode( ',', $chunk ),
					'format' => 'png',
					'scale'  => 2,
				)
			);
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$urls = isset( $res['images'] ) && is_array( $res['images'] ) ? $res['images'] : array();
			foreach ( $chunk as $id ) {
				$name  = 'figma-' . preg_replace( '~[^0-9a-z]+~i', '-', $id );
				$asset = empty( $urls[ $id ] ) ? null : self::sideload( (string) $urls[ $id ], $name, 'render:' . $key . ':' . $id . ':' . $version );
				if ( $asset ) {
					$out['renders'][ $id ] = $asset;
				} else {
					$out['failed']++;
				}
			}
		}
		return $out;
	}

	private static function existing_asset( $asset_key ) {
		$ids = get_posts(
			array(
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'meta_key'    => self::ASSET_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'  => $asset_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'fields'      => 'ids',
				'numberposts' => 1,
			)
		);
		if ( ! $ids ) {
			return null;
		}
		$url = wp_get_attachment_url( $ids[0] );
		return $url ? array(
			'id'  => (int) $ids[0],
			'url' => $url,
		) : null;
	}

	/** Image URLs from Figma are temporary: the file is copied into the media library. */
	private static function sideload( $url, $name, $asset_key ) {
		if ( ! wp_http_validate_url( $url ) || 0 !== strpos( $url, 'https://' ) ) {
			return null;
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$tmp = download_url( $url, 60 );
		if ( is_wp_error( $tmp ) ) {
			return null;
		}
		$types = array(
			'image/png'  => 'png',
			'image/jpeg' => 'jpg',
			'image/gif'  => 'gif',
			'image/webp' => 'webp',
		);
		$mime  = wp_get_image_mime( $tmp );
		if ( ! $mime || ! isset( $types[ $mime ] ) ) {
			wp_delete_file( $tmp );
			return null;
		}
		$id = media_handle_sideload(
			array(
				'name'     => sanitize_file_name( $name . '.' . $types[ $mime ] ),
				'tmp_name' => $tmp,
			),
			0,
			$name
		);
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $tmp );
			return null;
		}
		update_post_meta( $id, self::ASSET_META, $asset_key );
		return array(
			'id'  => (int) $id,
			'url' => (string) wp_get_attachment_url( $id ),
		);
	}

	/* ---------- Admin screen ---------- */

	public static function screen() {
		echo '<div class="wrap"><h1>' . esc_html__( 'Importar desde Figma', 'vibe2wp' ) . '</h1>';
		$notice = get_transient( 'vibe2wp_notice_' . get_current_user_id() );
		if ( $notice ) {
			delete_transient( 'vibe2wp_notice_' . get_current_user_id() );
			printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $notice[0] ), esc_html( $notice[1] ) );
		}
		if ( ! PagePort::can_manage() ) {
			echo '<p>' . esc_html__( 'Tu usuario necesita el permiso unfiltered_html (administrador) para usar este plugin.', 'vibe2wp' ) . '</p></div>';
			return;
		}
		if ( ! PagePort_Elementor::available() ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Elementor no está activo. Instálalo y actívalo: las páginas de Figma se crean con sus widgets.', 'vibe2wp' ) . '</p></div>';
		}
		self::screen_token();
		self::screen_import();
		self::screen_list();
		echo '</div>';
	}

	private static function screen_token() {
		$source  = self::token_source();
		$account = (string) get_option( self::OPTION_ACCOUNT, '' );
		?>
		<h2><?php esc_html_e( '1. Token de Figma', 'vibe2wp' ); ?></h2>
		<p><?php esc_html_e( 'En Figma: menú de tu cuenta, Settings, Security, Personal access tokens, Generate new token. Dale el permiso "File content: read" y pégalo aquí. Se guarda cifrado, solo lo usa el servidor y no se vuelve a mostrar.', 'vibe2wp' ); ?></p>
		<?php if ( 'constant' === $source ) : ?>
			<p><strong><?php esc_html_e( 'Token definido en wp-config.php (PAGEPORT_FIGMA_TOKEN).', 'vibe2wp' ); ?></strong></p>
		<?php else : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="pageport_figma_token">
				<?php wp_nonce_field( 'pageport_figma_token' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th><label for="pageport-figma-token"><?php esc_html_e( 'Token personal', 'vibe2wp' ); ?></label></th>
						<td>
							<input type="password" id="pageport-figma-token" name="token" class="regular-text" value="" autocomplete="new-password" spellcheck="false" placeholder="<?php echo esc_attr( 'option' === $source ? __( 'Guardado. Pega otro para cambiarlo', 'vibe2wp' ) : 'figd_...' ); ?>">
							<p class="description">
								<?php
								if ( 'option' === $source ) {
									echo esc_html( '' !== $account ? sprintf( /* translators: %s: Figma user name */ __( 'Estado: token guardado, conectado como %s.', 'vibe2wp' ), $account ) : __( 'Estado: token guardado.', 'vibe2wp' ) );
								} else {
									esc_html_e( 'Estado: sin token.', 'vibe2wp' );
								}
								?>
							</p>
						</td>
					</tr>
				</table>
				<p>
					<?php submit_button( __( 'Guardar token', 'vibe2wp' ), 'primary', 'save', false ); ?>
					<?php if ( 'option' === $source ) : ?>
						<button type="submit" name="delete" value="1" class="button button-link-delete" onclick="return confirm('<?php echo esc_js( __( '¿Borrar el token de esta web?', 'vibe2wp' ) ); ?>');"><?php esc_html_e( 'Borrar token', 'vibe2wp' ); ?></button>
					<?php endif; ?>
				</p>
			</form>
		<?php endif; ?>
		<?php
	}

	private static function screen_import() {
		$ready = '' !== self::token_source();
		?>
		<h2><?php esc_html_e( '2. Importar un diseño', 'vibe2wp' ); ?></h2>
		<p><?php esc_html_e( 'En Figma, clic derecho en el frame de la página, Copy link to selection. También vale el enlace del archivo: se importa su primer frame.', 'vibe2wp' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="pageport_figma_import">
			<?php wp_nonce_field( 'pageport_figma_import' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th><label for="pageport-figma-url"><?php esc_html_e( 'Enlace de Figma', 'vibe2wp' ); ?></label></th>
					<td><input type="url" id="pageport-figma-url" name="figma_url" class="large-text" required placeholder="https://www.figma.com/design/XXXXXXXXXXXX/Landing?node-id=1-2"></td>
				</tr>
				<tr>
					<th><label for="pageport-figma-title"><?php esc_html_e( 'Título de la página', 'vibe2wp' ); ?></label></th>
					<td><input type="text" id="pageport-figma-title" name="title" class="regular-text" placeholder="<?php esc_attr_e( 'Por defecto, el nombre del frame', 'vibe2wp' ); ?>"></td>
				</tr>
				<tr>
					<th><label for="pageport-figma-template"><?php esc_html_e( 'Plantilla', 'vibe2wp' ); ?></label></th>
					<td><select id="pageport-figma-template" name="template">
						<option value="elementor_canvas"><?php esc_html_e( 'Lienzo de Elementor: solo el diseño', 'vibe2wp' ); ?></option>
						<option value="elementor_header_footer"><?php esc_html_e( 'Ancho completo con la cabecera y el pie del tema', 'vibe2wp' ); ?></option>
					</select></td>
				</tr>
				<tr>
					<th><label for="pageport-figma-status"><?php esc_html_e( 'Estado', 'vibe2wp' ); ?></label></th>
					<td><select id="pageport-figma-status" name="status">
						<option value="draft"><?php esc_html_e( 'Borrador', 'vibe2wp' ); ?></option>
						<option value="publish"><?php esc_html_e( 'Publicada', 'vibe2wp' ); ?></option>
					</select></td>
				</tr>
			</table>
			<?php submit_button( __( 'Importar desde Figma', 'vibe2wp' ), 'primary', 'submit', true, $ready ? array() : array( 'disabled' => 'disabled' ) ); ?>
		</form>
		<?php
	}

	private static function screen_list() {
		$pages = get_posts(
			array(
				'post_type'   => 'page',
				'post_status' => array( 'publish', 'draft', 'pending', 'private' ),
				'meta_key'    => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'numberposts' => 100,
			)
		);
		if ( ! $pages ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Páginas importadas desde Figma', 'vibe2wp' ) . '</h2>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Página', 'vibe2wp' ) . '</th><th>' . esc_html__( 'Frame de Figma', 'vibe2wp' ) . '</th><th>' . esc_html__( 'Importada', 'vibe2wp' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $pages as $post ) {
			$meta = (array) get_post_meta( $post->ID, self::META, true );
			$view = 'publish' === $post->post_status ? get_permalink( $post ) : get_preview_post_link( $post );
			$link = empty( $meta['key'] ) ? '' : 'https://www.figma.com/design/' . rawurlencode( $meta['key'] ) . '/frame?node-id=' . rawurlencode( str_replace( ':', '-', isset( $meta['node'] ) ? $meta['node'] : '' ) );
			echo '<tr><td><strong>' . esc_html( $post->post_title ) . '</strong> <em>(' . esc_html( $post->post_status ) . ')</em><br>';
			printf(
				'<a href="%s" target="_blank">%s</a> | <a href="%s">%s</a>',
				esc_url( $view ),
				esc_html__( 'Ver', 'vibe2wp' ),
				esc_url( PagePort_Elementor::edit_url( $post->ID ) ),
				esc_html__( 'Editar con Elementor', 'vibe2wp' )
			);
			echo '</td><td>' . esc_html( isset( $meta['name'] ) ? $meta['name'] : '' ) . '</td><td>' . esc_html( isset( $meta['imported'] ) ? wp_date( get_option( 'date_format' ) . ' H:i', (int) $meta['imported'] ) : '' ) . '</td><td>';
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Se sustituye el contenido de Elementor de esta página por el diseño actual de Figma. Los cambios hechos en Elementor se pierden. ¿Seguir?', 'vibe2wp' ) ); ?>');">
				<input type="hidden" name="action" value="pageport_figma_import">
				<input type="hidden" name="post_id" value="<?php echo esc_attr( $post->ID ); ?>">
				<input type="hidden" name="figma_url" value="<?php echo esc_attr( $link ); ?>">
				<input type="hidden" name="template" value="<?php echo esc_attr( isset( $meta['template'] ) ? $meta['template'] : 'elementor_canvas' ); ?>">
				<?php wp_nonce_field( 'pageport_figma_import' ); ?>
				<button class="button"><?php esc_html_e( 'Volver a importar', 'vibe2wp' ); ?></button>
			</form>
			<?php
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}
}
