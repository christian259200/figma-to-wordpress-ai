<?php
/**
 * Plugin Name: PagePort
 * Description: Lleva a WordPress webs hechas con IA, código o Figma con el diseño intacto, y las hace editables en Elementor para ti y tu cliente: clic en un texto para cambiarlo, artículos con editor de texto y secciones globales.
 * Version: 1.3.0
 * Requires PHP: 7.4
 * Author: Christian Monge
 * License: GPL-2.0-or-later
 * Text Domain: vibe2wp
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PagePort {

	const OPTION    = 'vibe2wp_sites';
	const META_SITE = '_vibe2wp_site';
	const META_FILE = '_vibe2wp_file';
	const META_HOOK = '_vibe2wp_hooks';
	const META_MODE = '_vibe2wp_mode';
	const SLUG      = 'vibe2wp';
	const VERSION   = '1.3.0';
	const FILE      = __FILE__;

	const CLICK_SCRIPT = '<script>window.addEventListener("click",function(e){var t=e.target;var a=t&&t.closest?t.closest("a[data-v2wp]"):null;if(a&&e.button===0){e.stopPropagation();}},true);</script>';

	const MAX_ENTRIES   = 20000;
	const MAX_BYTES     = 524288000;
	const MAX_TEXT_FILE = 8388608;

	const ALLOWED_EXT = array(
		'html', 'htm', 'css', 'js', 'mjs', 'json', 'map', 'txt', 'xml', 'webmanifest',
		'svg', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'ico', 'bmp',
		'woff', 'woff2', 'ttf', 'otf', 'eot',
		'mp4', 'webm', 'mov', 'mp3', 'wav', 'ogg', 'm4a',
		'pdf', 'glb', 'gltf', 'lottie', 'riv', 'wasm', 'vtt',
	);

	public static function init() {
		require_once __DIR__ . '/includes/class-fields.php';
		require_once __DIR__ . '/includes/class-editor.php';
		require_once __DIR__ . '/includes/class-elementor.php';
		require_once __DIR__ . '/includes/class-figma.php';
		require_once __DIR__ . '/includes/class-globals.php';
		require_once __DIR__ . '/includes/class-editable-admin.php';
		PagePort_Editor::init();
		PagePort_Elementor::init();
		PagePort_Figma::init();
		PagePort_Globals::init();
		PagePort_Editable_Admin::init();
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_assets' ) );
		add_action( 'admin_post_vibe2wp_import', array( __CLASS__, 'handle_import' ) );
		add_action( 'admin_post_vibe2wp_delete', array( __CLASS__, 'handle_delete' ) );
		add_action( 'admin_post_vibe2wp_save_html', array( __CLASS__, 'handle_save_html' ) );
		add_action( 'add_meta_boxes_page', array( __CLASS__, 'meta_box' ) );
		add_action( 'save_post_page', array( __CLASS__, 'save_meta_box' ) );
		add_filter( 'display_post_states', array( __CLASS__, 'post_state' ), 10, 2 );
		add_action( 'template_redirect', array( __CLASS__, 'render' ), 0 );
	}

	/* ---------- Paths ---------- */

	private static function base_dir() {
		$u = wp_upload_dir();
		return trailingslashit( $u['basedir'] ) . self::SLUG;
	}

	private static function site_dir( $slug ) {
		return self::base_dir() . '/' . $slug;
	}

	private static function site_url_path( $slug ) {
		$u    = wp_upload_dir();
		$path = (string) wp_parse_url( $u['baseurl'], PHP_URL_PATH );
		return rtrim( $path, '/' ) . '/' . self::SLUG . '/' . $slug;
	}

	private static function sites() {
		$sites = get_option( self::OPTION, array() );
		return is_array( $sites ) ? $sites : array();
	}

	public static function can_manage() {
		return current_user_can( 'manage_options' ) && current_user_can( 'unfiltered_html' );
	}

	private static function admin_url_page( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	public static function notice_and_back( $type, $message, $args = array() ) {
		set_transient( 'vibe2wp_notice_' . get_current_user_id(), array( $type, $message ), 60 );
		wp_safe_redirect( self::admin_url_page( $args ) );
		exit;
	}

	/* ---------- Import ---------- */

	public static function handle_import() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'No tienes permisos para importar.', 'vibe2wp' ) );
		}
		check_admin_referer( 'vibe2wp_import' );

		$file = isset( $_FILES['bundle'] ) ? $_FILES['bundle'] : null;
		if ( ! $file || UPLOAD_ERR_OK !== (int) $file['error'] || ! is_uploaded_file( $file['tmp_name'] ) ) {
			self::notice_and_back( 'error', __( 'No se pudo subir el ZIP. Revisa el tamaño máximo de subida del servidor.', 'vibe2wp' ) );
		}
		if ( 'zip' !== strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) ) ) {
			self::notice_and_back( 'error', __( 'El archivo tiene que ser un .zip.', 'vibe2wp' ) );
		}

		$name = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		if ( '' === $name ) {
			$name = pathinfo( $file['name'], PATHINFO_FILENAME );
		}
		$status = ( isset( $_POST['status'] ) && 'publish' === $_POST['status'] ) ? 'publish' : 'draft';

		$result = self::import_zip(
			$file['tmp_name'],
			$name,
			array(
				'status' => $status,
				'flat'   => ! empty( $_POST['flat'] ),
				'hooks'  => ! empty( $_POST['hooks'] ),
			)
		);

		if ( is_wp_error( $result ) ) {
			self::notice_and_back( 'error', $result->get_error_message() );
		}
		self::notice_and_back(
			'success',
			sprintf(
				/* translators: 1: pages, 2: files, 3: skipped files */
				__( 'Importado: %1$d páginas, %2$d archivos (%3$d omitidos por tipo no permitido).', 'vibe2wp' ),
				$result['pages'],
				$result['files'],
				$result['skipped']
			)
		);
	}

	public static function import_zip( $zip_path, $name, $opts ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'vibe2wp_zip', __( 'El servidor no tiene la extensión ZipArchive de PHP.', 'vibe2wp' ) );
		}
		$slug = sanitize_title( $name );
		if ( '' === $slug ) {
			return new WP_Error( 'vibe2wp_name', __( 'Nombre no válido.', 'vibe2wp' ) );
		}

		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path ) ) {
			return new WP_Error( 'vibe2wp_zip', __( 'No se pudo abrir el ZIP.', 'vibe2wp' ) );
		}
		if ( $zip->numFiles > self::MAX_ENTRIES ) {
			$zip->close();
			return new WP_Error( 'vibe2wp_zip', __( 'El ZIP tiene demasiados archivos.', 'vibe2wp' ) );
		}

		$entries = array();
		$skipped = 0;
		$total   = 0;
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$stat = $zip->statIndex( $i );
			$path = self::clean_entry_name( $stat['name'] );
			if ( null === $path ) {
				continue;
			}
			if ( false === $path ) {
				$zip->close();
				return new WP_Error( 'vibe2wp_zip', __( 'El ZIP contiene rutas no seguras.', 'vibe2wp' ) );
			}
			if ( ! in_array( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ), self::ALLOWED_EXT, true ) ) {
				$skipped++;
				continue;
			}
			$total += (int) $stat['size'];
			if ( $total > self::MAX_BYTES ) {
				$zip->close();
				return new WP_Error( 'vibe2wp_zip', __( 'El contenido del ZIP es demasiado grande.', 'vibe2wp' ) );
			}
			$entries[ $i ] = $path;
		}

		$entries = self::web_root( $entries );
		$html    = array_values( array_filter( $entries, array( __CLASS__, 'is_page_file' ) ) );
		if ( ! $html ) {
			$zip->close();
			return new WP_Error( 'vibe2wp_zip', __( 'El ZIP no contiene ningún archivo .html. Sube el build estático (carpeta out/ o dist/), no el código fuente.', 'vibe2wp' ) );
		}

		$dir = self::site_dir( $slug );
		self::rrmdir( $dir );
		if ( ! wp_mkdir_p( $dir ) ) {
			$zip->close();
			return new WP_Error( 'vibe2wp_fs', __( 'No se pudo escribir en la carpeta de subidas.', 'vibe2wp' ) );
		}
		file_put_contents( $dir . '/.htaccess', "<FilesMatch \"\\.html?$\">\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n</FilesMatch>\n" );

		foreach ( $entries as $i => $path ) {
			$target = $dir . '/' . $path;
			wp_mkdir_p( dirname( $target ) );
			$in  = $zip->getStream( $zip->getNameIndex( $i ) );
			$out = $in ? fopen( $target, 'wb' ) : false;
			if ( ! $in || ! $out ) {
				$zip->close();
				return new WP_Error( 'vibe2wp_fs', __( 'Error al extraer el ZIP.', 'vibe2wp' ) );
			}
			stream_copy_to_stream( $in, $out );
			fclose( $in );
			fclose( $out );
		}
		$zip->close();

		$roots = self::asset_roots( $entries );
		self::rewrite_asset_files( $dir, $entries, $roots, self::site_url_path( $slug ) );

		$sites    = self::sites();
		$existing = isset( $sites[ $slug ]['pages'] ) ? $sites[ $slug ]['pages'] : array();
		$pages    = self::create_pages( $slug, $name, $dir, $html, $existing, $opts );

		$sites[ $slug ] = array(
			'name'    => $name,
			'updated' => time(),
			'roots'   => $roots,
			'pages'   => $pages,
		);
		update_option( self::OPTION, $sites, false );

		return array(
			'pages'   => count( $pages ),
			'files'   => count( $entries ),
			'skipped' => $skipped,
		);
	}

	/**
	 * @return string|null|false Clean relative path, null to ignore the entry, false if unsafe.
	 */
	private static function clean_entry_name( $name ) {
		$name = str_replace( '\\', '/', $name );
		if ( '' === $name || '/' === substr( $name, -1 ) ) {
			return null;
		}
		if ( '/' === $name[0] || false !== strpos( $name, ':' ) || false !== strpos( $name, "\0" ) ) {
			return false;
		}
		$parts = explode( '/', $name );
		foreach ( $parts as $part ) {
			if ( '..' === $part ) {
				return false;
			}
			if ( '' === $part || '.' === $part || '__MACOSX' === $part || '.' === $part[0] ) {
				return null;
			}
		}
		return implode( '/', $parts );
	}

	/** Keeps only the folder that holds the shallowest index.html (the build output) and makes paths relative to it. */
	private static function web_root( $entries ) {
		$best = null;
		foreach ( $entries as $path ) {
			if ( ! self::is_page_file( $path ) ) {
				continue;
			}
			$rank = array( substr_count( $path, '/' ), preg_match( '~(^|/)index\.html?$~i', $path ) ? 0 : 1, $path );
			if ( null === $best || $rank < $best ) {
				$best = $rank;
			}
		}
		if ( null === $best || 0 === $best[0] ) {
			return $entries;
		}
		$prefix = dirname( $best[2] ) . '/';
		$len    = strlen( $prefix );
		$kept   = array();
		foreach ( $entries as $i => $path ) {
			if ( 0 === strpos( $path, $prefix ) ) {
				$kept[ $i ] = substr( $path, $len );
			}
		}
		return $kept;
	}

	private static function is_html( $path ) {
		return (bool) preg_match( '~\.html?$~i', $path );
	}

	private static function is_page_file( $path ) {
		return self::is_html( $path ) && ! preg_match( '~(^|/)(404|500|_not-found)(\.html?|/index\.html?)$~i', $path );
	}

	/** Top-level files and folders that hold assets only, used to fix root-absolute URLs like /_next/ or /assets/. */
	private static function asset_roots( $entries ) {
		$roots = array();
		foreach ( $entries as $path ) {
			$pos = strpos( $path, '/' );
			$top = false === $pos ? $path : substr( $path, 0, $pos );
			if ( ! isset( $roots[ $top ] ) ) {
				$roots[ $top ] = true;
			}
			if ( self::is_html( $path ) ) {
				$roots[ $top ] = false;
			}
		}
		return array_keys( array_filter( $roots ) );
	}

	private static function roots_regex( $roots, $before ) {
		if ( ! $roots ) {
			return '';
		}
		$names = implode( '|', array_map( static function ( $r ) {
			return preg_quote( $r, '~' );
		}, $roots ) );
		return '~(?<=' . $before . ')/(?=(?:' . $names . ')(?:[/"\'`)?\#\s,>\\\\]|$))~';
	}

	private static function rewrite_asset_files( $dir, $entries, $roots, $base ) {
		$regex = self::roots_regex( $roots, '["\'`(]' );
		if ( '' === $regex ) {
			return;
		}
		foreach ( $entries as $path ) {
			if ( ! preg_match( '~\.(js|mjs|css)$~i', $path ) ) {
				continue;
			}
			$file = $dir . '/' . $path;
			if ( filesize( $file ) > self::MAX_TEXT_FILE ) {
				continue;
			}
			$src = file_get_contents( $file );
			$new = preg_replace( $regex, $base . '/', $src );
			if ( null !== $new && $new !== $src ) {
				file_put_contents( $file, $new );
			}
		}
	}

	private static function route_of( $rel ) {
		$r = trim( $rel, '/' );
		$r = preg_replace( '~(^|/)index\.html?$~i', '', $r );
		$r = preg_replace( '~\.html?$~i', '', $r );
		return trim( $r, '/' );
	}

	private static function create_pages( $slug, $name, $dir, $html, $existing, $opts ) {
		usort( $html, static function ( $a, $b ) {
			return strlen( self::route_of( $a ) ) - strlen( self::route_of( $b ) );
		} );

		$pages  = array();
		$parent = 0;
		foreach ( $html as $file ) {
			$route = self::route_of( $file );
			$id    = isset( $existing[ $file ] ) ? (int) $existing[ $file ] : 0;
			$post  = $id ? get_post( $id ) : null;

			if ( ! $post || 'page' !== $post->post_type || 'trash' === $post->post_status ) {
				$title = self::extract_title( $dir . '/' . $file );
				if ( '' === $title ) {
					$title = '' === $route ? $name : ucwords( str_replace( array( '/', '-', '_' ), ' ', $route ) );
				}
				$id = wp_insert_post(
					array(
						'post_type'    => 'page',
						'post_status'  => $opts['status'],
						'post_title'   => $title,
						'post_name'    => '' === $route ? $slug : str_replace( '/', '-', $route ),
						'post_parent'  => ( '' === $route || $opts['flat'] ) ? 0 : $parent,
						'post_content' => '',
					),
					true
				);
				if ( is_wp_error( $id ) ) {
					continue;
				}
				update_post_meta( $id, self::META_HOOK, $opts['hooks'] ? '1' : '0' );
			}

			update_post_meta( $id, self::META_SITE, $slug );
			update_post_meta( $id, self::META_FILE, $file );
			$pages[ $file ] = (int) $id;
			if ( '' === $route ) {
				$parent = (int) $id;
			}
		}
		return $pages;
	}

	private static function extract_title( $file ) {
		$head = (string) file_get_contents( $file, false, null, 0, 65536 );
		if ( preg_match( '~<title[^>]*>(.*?)</title>~is', $head, $m ) ) {
			return trim( wp_strip_all_tags( html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' ) ) );
		}
		return '';
	}

	private static function rrmdir( $dir ) {
		$base = self::base_dir();
		if ( ! is_dir( $dir ) || 0 !== strpos( wp_normalize_path( $dir ), wp_normalize_path( $base ) . '/' ) ) {
			return;
		}
		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $it as $item ) {
			$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}
		rmdir( $dir );
	}

	/* ---------- Front-end render ---------- */

	public static function render() {
		if ( ! is_page() ) {
			return;
		}
		$id   = get_queried_object_id();
		$path = self::page_path( $id );
		if ( ! $path || post_password_required( $id ) || PagePort_Elementor::is_active_for( $id ) ) {
			return;
		}
		$source = (string) file_get_contents( $path );

		if ( PagePort_Editor::is_request( $id ) ) {
			$html = PagePort_Editor::view( $id, $source );
			nocache_headers();
		} else {
			$html = self::rewrite_page( $id, $source );
			if ( '1' === get_post_meta( $id, self::META_HOOK, true ) ) {
				$html = self::inject_wp_hooks( $html );
			}
		}

		status_header( 200 );
		header( 'Content-Type: text/html; charset=' . get_bloginfo( 'charset' ) );
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/** Absolute path of the HTML file behind an imported page, or false. */
	public static function page_path( $post_id ) {
		$slug = get_post_meta( $post_id, self::META_SITE, true );
		$file = get_post_meta( $post_id, self::META_FILE, true );
		return ( $slug && $file ) ? self::page_file_path( $slug, $file ) : false;
	}

	/** Fixes asset URLs and internal links of a page's HTML for the current site. */
	public static function rewrite_page( $post_id, $html ) {
		$slug  = get_post_meta( $post_id, self::META_SITE, true );
		$sites = self::sites();
		$site  = isset( $sites[ $slug ] ) ? $sites[ $slug ] : array();
		return self::rewrite_html(
			$html,
			self::site_url_path( $slug ),
			get_post_meta( $post_id, self::META_FILE, true ),
			isset( $site['roots'] ) ? $site['roots'] : array(),
			isset( $site['pages'] ) ? $site['pages'] : array()
		);
	}

	private static function page_file_path( $slug, $file ) {
		$dir  = realpath( self::site_dir( $slug ) );
		$path = $dir ? realpath( $dir . '/' . $file ) : false;
		if ( ! $path || 0 !== strpos( $path, $dir . DIRECTORY_SEPARATOR ) || ! self::is_html( $path ) ) {
			return false;
		}
		return $path;
	}

	public static function rewrite_html( $html, $base, $file, $roots, $pages ) {
		$regex = self::roots_regex( $roots, '["\'`(=,\s]' );
		if ( '' !== $regex ) {
			$fixed = preg_replace( $regex, $base . '/', $html );
			$html  = null === $fixed ? $html : $fixed;
		}

		$routes = array();
		foreach ( $pages as $page_file => $page_id ) {
			$routes[ self::route_of( $page_file ) ] = (int) $page_id;
		}
		$dir = trim( str_replace( '\\', '/', dirname( $file ) ), './' );

		$map = static function ( $url ) use ( $base, $dir, $routes ) {
			return self::map_url( $url, $base, $dir, $routes );
		};

		$linked = false;
		$html   = preg_replace_callback(
			'~(\s(?:src|href|xlink:href|poster|data-src|data-href)\s*=\s*)(["\'])(.*?)\2~is',
			static function ( $m ) use ( $map, &$linked ) {
				list( $url, $is_page ) = $map( $m[3] );
				if ( $is_page ) {
					$linked = true;
					return $m[1] . $m[2] . $url . $m[2] . ' data-v2wp="1"';
				}
				return $m[1] . $m[2] . $url . $m[2];
			},
			$html
		);

		$html = preg_replace_callback(
			'~(\s(?:srcset|imagesrcset)\s*=\s*)(["\'])(.*?)\2~is',
			static function ( $m ) use ( $map ) {
				$parts = preg_split( '~,\s+~', trim( $m[3] ) );
				foreach ( $parts as $k => $part ) {
					if ( preg_match( '~^(\S+)(.*)$~s', $part, $p ) ) {
						$parts[ $k ] = $map( $p[1] )[0] . $p[2];
					}
				}
				return $m[1] . $m[2] . implode( ', ', $parts ) . $m[2];
			},
			$html
		);

		$html = preg_replace_callback(
			'~url\(\s*(["\']?)([^"\')\s]+)\1\s*\)~i',
			static function ( $m ) use ( $map ) {
				return 'url(' . $m[1] . $map( $m[2] )[0] . $m[1] . ')';
			},
			$html
		);

		if ( $linked ) {
			// Lets the browser follow the rewritten link before a client-side router (Next.js, React Router) hijacks the click.
			$html = self::insert_before( $html, '</body>', self::CLICK_SCRIPT );
		}
		return $html;
	}

	/**
	 * @return array{0:string,1:bool} Rewritten URL and whether it points to an imported page.
	 */
	private static function map_url( $url, $base, $dir, $routes ) {
		$raw = trim( $url );
		if ( '' === $raw || preg_match( '~^(#|\?|[a-z][a-z0-9+.\-]*:|//|\{|\$)~i', $raw ) ) {
			return array( $url, false );
		}
		preg_match( '~^([^?#]*)(.*)$~s', $raw, $m );
		$path = $m[1];
		$tail = $m[2];

		$absolute = '/' === $path[0];
		$rel      = $absolute ? ltrim( $path, '/' ) : self::resolve( $dir, $path );
		if ( null === $rel ) {
			return array( $url, false );
		}

		$is_asset = ! $absolute && preg_match( '~\.[a-z0-9]{2,5}$~i', $rel ) && ! self::is_html( $rel );
		$route    = self::route_of( $rel );
		if ( ! $is_asset && isset( $routes[ $route ] ) ) {
			$link = get_permalink( $routes[ $route ] );
			if ( $link ) {
				return array( esc_url( $link ) . $tail, true );
			}
		}
		if ( $absolute ) {
			return array( $url, false );
		}
		return array( $base . '/' . $rel . $tail, false );
	}

	private static function resolve( $dir, $path ) {
		$out = '' === $dir ? array() : explode( '/', $dir );
		foreach ( explode( '/', $path ) as $seg ) {
			if ( '' === $seg || '.' === $seg ) {
				continue;
			}
			if ( '..' === $seg ) {
				if ( ! $out ) {
					return null;
				}
				array_pop( $out );
				continue;
			}
			$out[] = $seg;
		}
		return implode( '/', $out );
	}

	private static function insert_before( $html, $tag, $insert ) {
		$pos = strripos( $html, $tag );
		return false === $pos ? $html . $insert : substr_replace( $html, $insert, $pos, 0 );
	}

	private static function inject_wp_hooks( $html ) {
		add_filter( 'show_admin_bar', '__return_false' );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'dequeue_theme_assets' ), 9999 );

		ob_start();
		wp_head();
		$head = ob_get_clean();
		ob_start();
		wp_footer();
		$footer = ob_get_clean();

		if ( current_theme_supports( 'title-tag' ) ) {
			$html = preg_replace( '~<title[^>]*>.*?</title>~is', '', $html, 1 );
		}
		$pos  = stripos( $html, '</head>' );
		$html = false === $pos ? $head . $html : substr_replace( $html, $head, $pos, 0 );
		return self::insert_before( $html, '</body>', $footer );
	}

	public static function dequeue_theme_assets() {
		$theme_dirs = array_unique( array( get_template_directory_uri(), get_stylesheet_directory_uri() ) );
		foreach ( array( wp_styles(), wp_scripts() ) as $deps ) {
			foreach ( $deps->queue as $handle ) {
				$src = isset( $deps->registered[ $handle ] ) ? (string) $deps->registered[ $handle ]->src : '';
				foreach ( $theme_dirs as $theme_dir ) {
					if ( '' !== $src && 0 === strpos( $src, $theme_dir ) ) {
						$deps->dequeue( $handle );
					}
				}
			}
		}
		foreach ( array( 'global-styles', 'wp-block-library', 'wp-block-library-theme', 'classic-theme-styles' ) as $handle ) {
			wp_dequeue_style( $handle );
		}
	}

	/* ---------- Page editor ---------- */

	public static function post_state( $states, $post ) {
		if ( get_post_meta( $post->ID, self::META_FILE, true ) ) {
			$states['vibe2wp'] = 'PagePort';
		}
		return $states;
	}

	public static function meta_box( $post ) {
		if ( ! get_post_meta( $post->ID, self::META_FILE, true ) ) {
			return;
		}
		add_meta_box( 'vibe2wp', 'PagePort', array( __CLASS__, 'meta_box_html' ), 'page', 'side', 'high' );
	}

	public static function meta_box_html( $post ) {
		wp_nonce_field( 'vibe2wp_meta', 'vibe2wp_meta_nonce' );
		?>
		<p><?php esc_html_e( 'Esta página muestra el diseño importado. El contenido del editor no se usa.', 'vibe2wp' ); ?></p>
		<p><label>
			<input type="checkbox" name="vibe2wp_hooks" value="1" <?php checked( '1', get_post_meta( $post->ID, self::META_HOOK, true ) ); ?>>
			<?php esc_html_e( 'Cargar plugins de WordPress (SEO, analítica, cookies)', 'vibe2wp' ); ?>
		</label></p>
		<?php if ( PagePort_Elementor::is_active_for( $post->ID ) ) : ?>
			<p><a class="button button-primary" href="<?php echo esc_url( PagePort_Elementor::edit_url( $post->ID ) ); ?>"><?php esc_html_e( 'Editar con Elementor', 'vibe2wp' ); ?></a></p>
		<?php else : ?>
			<p><a class="button button-primary" target="_blank" href="<?php echo esc_url( PagePort_Editor::url( $post->ID ) ); ?>"><?php esc_html_e( 'Editar visual', 'vibe2wp' ); ?></a>
			<?php if ( self::can_manage() ) : ?>
				<a class="button" href="<?php echo esc_url( self::admin_url_page( array( 'edit' => $post->ID ) ) ); ?>"><?php esc_html_e( 'Editar HTML', 'vibe2wp' ); ?></a>
			<?php endif; ?></p>
		<?php endif; ?>
		<?php
	}

	public static function save_meta_box( $post_id ) {
		if ( ! isset( $_POST['vibe2wp_meta_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['vibe2wp_meta_nonce'] ), 'vibe2wp_meta' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_page', $post_id ) ) {
			return;
		}
		update_post_meta( $post_id, self::META_HOOK, empty( $_POST['vibe2wp_hooks'] ) ? '0' : '1' );
	}

	/* ---------- Admin screens ---------- */

	public static function menu() {
		add_menu_page( 'PagePort', 'PagePort', 'manage_options', self::SLUG, array( __CLASS__, 'screen' ), 'dashicons-upload', 21 );
	}

	public static function admin_assets( $hook ) {
		if ( 'toplevel_page_' . self::SLUG !== $hook || empty( $_GET['edit'] ) ) {
			return;
		}
		$settings = wp_enqueue_code_editor( array( 'type' => 'text/html' ) );
		if ( $settings ) {
			wp_add_inline_script( 'code-editor', sprintf( 'jQuery(function(){wp.codeEditor.initialize("vibe2wp-html",%s);});', wp_json_encode( $settings ) ) );
		}
	}

	public static function screen() {
		echo '<div class="wrap"><h1>PagePort</h1>';
		$notice = get_transient( 'vibe2wp_notice_' . get_current_user_id() );
		if ( $notice ) {
			delete_transient( 'vibe2wp_notice_' . get_current_user_id() );
			printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $notice[0] ), esc_html( $notice[1] ) );
		}
		if ( ! self::can_manage() ) {
			echo '<p>' . esc_html__( 'Tu usuario necesita el permiso unfiltered_html (administrador) para usar este plugin.', 'vibe2wp' ) . '</p></div>';
			return;
		}
		if ( ! empty( $_GET['edit'] ) ) {
			self::screen_edit( (int) $_GET['edit'] );
		} else {
			self::screen_import();
			self::screen_list();
		}
		echo '</div>';
	}

	private static function screen_import() {
		?>
		<h2><?php esc_html_e( 'Importar build', 'vibe2wp' ); ?></h2>
		<p><?php esc_html_e( 'Sube un ZIP con el build estático: la carpeta out/ de Next.js, dist/ de Vite o tu HTML con sus assets. Si usas un nombre que ya existe, se actualizan los archivos y se conservan las páginas.', 'vibe2wp' ); ?></p>
		<p><?php esc_html_e( '¿El diseño está en Figma?', 'vibe2wp' ); ?> <a href="<?php echo esc_url( admin_url( 'admin.php?page=' . PagePort_Figma::PAGE ) ); ?>"><?php esc_html_e( 'Impórtalo como página de Elementor', 'vibe2wp' ); ?></a>.</p>
		<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="vibe2wp_import">
			<?php wp_nonce_field( 'vibe2wp_import' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th><label for="vibe2wp-bundle">ZIP</label></th>
					<td>
						<input type="file" id="vibe2wp-bundle" name="bundle" accept=".zip" required>
						<p class="description"><?php echo esc_html( sprintf( /* translators: %s: size */ __( 'Tamaño máximo de subida: %s', 'vibe2wp' ), size_format( wp_max_upload_size() ) ) ); ?></p>
					</td>
				</tr>
				<tr>
					<th><label for="vibe2wp-name"><?php esc_html_e( 'Nombre', 'vibe2wp' ); ?></label></th>
					<td><input type="text" id="vibe2wp-name" name="name" class="regular-text" placeholder="landing-cliente"></td>
				</tr>
				<tr>
					<th><label for="vibe2wp-status"><?php esc_html_e( 'Estado de las páginas nuevas', 'vibe2wp' ); ?></label></th>
					<td><select id="vibe2wp-status" name="status">
						<option value="draft"><?php esc_html_e( 'Borrador', 'vibe2wp' ); ?></option>
						<option value="publish"><?php esc_html_e( 'Publicada', 'vibe2wp' ); ?></option>
					</select></td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Opciones', 'vibe2wp' ); ?></th>
					<td>
						<label><input type="checkbox" name="flat" value="1"> <?php esc_html_e( 'Crear todas las páginas en la raíz (web completa, sin página padre)', 'vibe2wp' ); ?></label><br>
						<label><input type="checkbox" name="hooks" value="1"> <?php esc_html_e( 'Cargar plugins de WordPress en estas páginas (SEO, analítica, cookies)', 'vibe2wp' ); ?></label>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Importar', 'vibe2wp' ) ); ?>
		</form>
		<?php
	}

	private static function screen_list() {
		$sites = self::sites();
		if ( ! $sites ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Importados', 'vibe2wp' ) . '</h2>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Nombre', 'vibe2wp' ) . '</th><th>' . esc_html__( 'Páginas', 'vibe2wp' ) . '</th><th>' . esc_html__( 'Actualizado', 'vibe2wp' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $sites as $slug => $site ) {
			echo '<tr><td><strong>' . esc_html( $site['name'] ) . '</strong><br><code>' . esc_html( $slug ) . '</code></td><td>';
			foreach ( $site['pages'] as $file => $id ) {
				$post = get_post( $id );
				if ( ! $post ) {
					continue;
				}
				$elementor = PagePort_Elementor::is_active_for( $id );
				$actions   = array(
					array( 'publish' === $post->post_status ? get_permalink( $id ) : get_preview_post_link( $id ), __( 'Ver', 'vibe2wp' ), true ),
					array( (string) get_edit_post_link( $id ), __( 'Ajustes', 'vibe2wp' ), false ),
				);
				if ( $elementor ) {
					$actions[] = array( PagePort_Elementor::edit_url( $id ), __( 'Editar con Elementor', 'vibe2wp' ), false );
					$actions[] = array( PagePort_Elementor::action_url( 'pageport_revert', $id ), __( 'Volver al diseño original', 'vibe2wp' ), false );
				} else {
					$actions[] = array( PagePort_Editor::url( $id ), __( 'Editar visual', 'vibe2wp' ), true );
					$actions[] = array( self::admin_url_page( array( 'edit' => $id ) ), __( 'Editar HTML', 'vibe2wp' ), false );
					if ( PagePort_Elementor::available() ) {
						$actions[] = array( PagePort_Elementor::action_url( 'pageport_convert', $id ), __( 'Convertir a Elementor', 'vibe2wp' ), false );
					}
				}
				echo esc_html( $post->post_title ) . ' <em>(' . esc_html( $post->post_status . ', ' . $file . ( $elementor ? ', Elementor' : '' ) ) . ')</em>: ';
				foreach ( $actions as $k => $action ) {
					printf( '%s<a href="%s"%s>%s</a>', $k ? ' | ' : '', esc_url( $action[0] ), $action[2] ? ' target="_blank"' : '', esc_html( $action[1] ) );
				}
				echo '<br>';
			}
			echo '</td><td>' . esc_html( wp_date( get_option( 'date_format' ) . ' H:i', $site['updated'] ) ) . '</td><td>';
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( '¿Borrar los archivos y mandar sus páginas a la papelera?', 'vibe2wp' ) ); ?>');">
				<input type="hidden" name="action" value="vibe2wp_delete">
				<input type="hidden" name="site" value="<?php echo esc_attr( $slug ); ?>">
				<?php wp_nonce_field( 'vibe2wp_delete_' . $slug ); ?>
				<button class="button button-link-delete"><?php esc_html_e( 'Borrar', 'vibe2wp' ); ?></button>
			</form>
			<?php
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function screen_edit( $id ) {
		$path = self::page_file_path( get_post_meta( $id, self::META_SITE, true ), get_post_meta( $id, self::META_FILE, true ) );
		if ( ! $path ) {
			echo '<p>' . esc_html__( 'Página no encontrada.', 'vibe2wp' ) . '</p>';
			return;
		}
		?>
		<h2><?php echo esc_html( get_the_title( $id ) ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="vibe2wp_save_html">
			<input type="hidden" name="id" value="<?php echo esc_attr( $id ); ?>">
			<?php wp_nonce_field( 'vibe2wp_save_html_' . $id ); ?>
			<textarea id="vibe2wp-html" name="html" rows="30" style="width:100%;font-family:monospace"><?php echo esc_textarea( (string) file_get_contents( $path ) ); ?></textarea>
			<p>
				<?php submit_button( __( 'Guardar HTML', 'vibe2wp' ), 'primary', 'submit', false ); ?>
				<a class="button" href="<?php echo esc_url( self::admin_url_page() ); ?>"><?php esc_html_e( 'Volver', 'vibe2wp' ); ?></a>
			</p>
		</form>
		<?php
	}

	public static function handle_save_html() {
		$id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'No tienes permisos.', 'vibe2wp' ) );
		}
		check_admin_referer( 'vibe2wp_save_html_' . $id );
		$path = self::page_file_path( get_post_meta( $id, self::META_SITE, true ), get_post_meta( $id, self::META_FILE, true ) );
		if ( ! $path || ! isset( $_POST['html'] ) ) {
			self::notice_and_back( 'error', __( 'Página no encontrada.', 'vibe2wp' ) );
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- raw HTML on purpose, gated by unfiltered_html.
		$ok = false !== file_put_contents( $path, wp_unslash( $_POST['html'] ) );
		self::notice_and_back( $ok ? 'success' : 'error', $ok ? __( 'HTML guardado.', 'vibe2wp' ) : __( 'No se pudo guardar el archivo.', 'vibe2wp' ), array( 'edit' => $id ) );
	}

	public static function handle_delete() {
		$slug = isset( $_POST['site'] ) ? sanitize_title( wp_unslash( $_POST['site'] ) ) : '';
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'No tienes permisos.', 'vibe2wp' ) );
		}
		check_admin_referer( 'vibe2wp_delete_' . $slug );
		$sites = self::sites();
		if ( isset( $sites[ $slug ] ) ) {
			foreach ( $sites[ $slug ]['pages'] as $id ) {
				wp_trash_post( $id );
			}
			self::rrmdir( self::site_dir( $slug ) );
			unset( $sites[ $slug ] );
			update_option( self::OPTION, $sites, false );
		}
		self::notice_and_back( 'success', __( 'Borrado. Las páginas están en la papelera.', 'vibe2wp' ) );
	}
}

PagePort::init();
