<?php
/**
 * Elementor mode: turns an imported page into an Elementor document where each section is a widget
 * whose texts, images and links are editable from the Elementor panel.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PagePort_Elementor {

	const META_HEAD    = '_pageport_head';
	const META_SCRIPTS = '_pageport_scripts';
	const META_BODY    = '_pageport_body_class';
	const META_VARS    = '_pageport_css_vars';
	const MAX_DEPTH    = 3;
	const WRAPPER_TAGS = array( 'div', 'main', 'article', 'section' );
	const BLOCK_TAGS   = array( 'section', 'header', 'footer', 'nav', 'main', 'article', 'aside', 'div' );
	const CONTAINER_TAGS = array( 'div', 'header', 'footer', 'main', 'article', 'section', 'aside', 'nav' );

	public static function init() {
		add_action( 'elementor/widgets/register', array( __CLASS__, 'register_widget' ) );
		add_action( 'admin_post_pageport_convert', array( __CLASS__, 'handle_convert' ) );
		add_action( 'admin_post_pageport_revert', array( __CLASS__, 'handle_revert' ) );
		add_action( 'admin_post_pageport_make_editable', array( __CLASS__, 'handle_make_editable' ) );
		add_action( 'admin_post_pageport_restore', array( __CLASS__, 'handle_restore' ) );
		add_action( 'admin_post_pageport_duplicate', array( __CLASS__, 'handle_duplicate' ) );
		add_filter( 'page_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_filter( 'post_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_action( 'admin_notices', array( __CLASS__, 'list_notice' ) );
		add_action( 'wp', array( __CLASS__, 'front_hooks' ) );
	}

	public static function available() {
		return did_action( 'elementor/loaded' ) && class_exists( '\Elementor\Plugin' );
	}

	public static function is_active_for( $post_id ) {
		return self::available() && 'elementor' === get_post_meta( $post_id, PagePort::META_MODE, true );
	}

	public static function edit_url( $post_id ) {
		return add_query_arg(
			array(
				'post'   => (int) $post_id,
				'action' => 'elementor',
			),
			admin_url( 'post.php' )
		);
	}

	public static function action_url( $action, $post_id ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => $action,
					'post'   => (int) $post_id,
				),
				admin_url( 'admin-post.php' )
			),
			$action . '_' . $post_id
		);
	}

	public static function register_widget( $widgets_manager ) {
		require_once __DIR__ . '/class-section-widget.php';
		$widgets_manager->register( new PagePort_Section_Widget() );
	}

	/* ---------- Conversion ---------- */

	public static function handle_convert() {
		$post_id = isset( $_GET['post'] ) ? (int) $_GET['post'] : 0;
		if ( ! PagePort::can_manage() ) {
			wp_die( esc_html__( 'No tienes permisos.', 'vibe2wp' ) );
		}
		check_admin_referer( 'pageport_convert_' . $post_id );
		$result = self::convert( $post_id );
		if ( is_wp_error( $result ) ) {
			PagePort::notice_and_back( 'error', $result->get_error_message() );
		}
		PagePort::notice_and_back( 'success', $result );
	}

	public static function handle_revert() {
		$post_id = isset( $_GET['post'] ) ? (int) $_GET['post'] : 0;
		if ( ! PagePort::can_manage() ) {
			wp_die( esc_html__( 'No tienes permisos.', 'vibe2wp' ) );
		}
		check_admin_referer( 'pageport_revert_' . $post_id );
		delete_post_meta( $post_id, PagePort::META_MODE );
		PagePort::notice_and_back( 'success', __( 'La página vuelve a mostrar el diseño original importado. El contenido de Elementor se conserva por si quieres volver.', 'vibe2wp' ) );
	}

	public static function convert( $post_id ) {
		if ( ! self::available() ) {
			return new WP_Error( 'pageport_elementor', __( 'Elementor no está activo.', 'vibe2wp' ) );
		}
		$path = PagePort::page_path( $post_id );
		if ( ! $path ) {
			return new WP_Error( 'pageport_elementor', __( 'Página no encontrada.', 'vibe2wp' ) );
		}
		$source = (string) file_get_contents( $path );
		$html   = str_replace( PagePort::CLICK_SCRIPT, '', PagePort::rewrite_page( $post_id, $source ) );
		$doc    = PagePort_Fields::split_document( $html );
		if ( ! $doc['nodes'] ) {
			return new WP_Error( 'pageport_elementor', __( 'La página no tiene contenido HTML que convertir. Si es una app React sin prerender, no se puede editar en Elementor.', 'vibe2wp' ) );
		}

		$is_react = (bool) preg_match( '~__next_f|__NEXT_DATA__|data-reactroot|/_next/static/~', $source );
		$head     = $doc['head'];
		$scripts  = $doc['scripts'];
		if ( $is_react ) {
			// A React bundle would re-render the page and discard every edit made in Elementor.
			$scripts = '';
			$head    = preg_replace( '~<script\b.*?</script\s*>\s*|<link\b[^>]*\bas=["\']?script[^>]*>\s*|<link\b[^>]*rel=["\']?modulepreload[^>]*>\s*~is', '', $head );
		}
		if ( '' !== $doc['body_style'] ) {
			$head .= '<style>body{' . str_replace( array( '<', '}' ), '', $doc['body_style'] ) . "}</style>\n";
		}

		$use_containers = \Elementor\Plugin::$instance->experiments->is_feature_active( 'container' );
		$widgets        = 0;
		$children       = self::build( $doc['nodes'], 0, $use_containers, $widgets );
		$elements       = array( $use_containers ? self::container( 'div', '', '', $children ) : self::legacy_section( $children ) );

		$document = \Elementor\Plugin::$instance->documents->get( $post_id, false );
		if ( ! $document ) {
			return new WP_Error( 'pageport_elementor', __( 'Elementor no puede abrir esta página.', 'vibe2wp' ) );
		}
		$document->save(
			array(
				'elements' => $elements,
				'settings' => array( 'template' => 'elementor_canvas' ),
			)
		);
		if ( method_exists( $document, 'set_is_built_with_elementor' ) ) {
			$document->set_is_built_with_elementor( true );
		}
		update_post_meta( $post_id, '_wp_page_template', 'elementor_canvas' );
		update_post_meta( $post_id, self::META_HEAD, wp_slash( $head ) );
		update_post_meta( $post_id, self::META_SCRIPTS, wp_slash( $scripts ) );
		update_post_meta( $post_id, self::META_BODY, sanitize_text_field( $doc['body_class'] ) );
		update_post_meta( $post_id, self::META_VARS, self::css_vars( $html ) );
		update_post_meta( $post_id, PagePort::META_MODE, 'elementor' );
		clean_post_cache( $post_id );
		do_action( 'litespeed_purge_post', $post_id );

		$message = sprintf(
			/* translators: %d: number of sections */
			__( 'Convertida a Elementor: %d secciones editables.', 'vibe2wp' ),
			$widgets
		);
		if ( $is_react ) {
			$message .= ' ' . __( 'Es una página React o Next.js: se ha convertido sin su JavaScript, así que animaciones e interactividad no funcionan en modo Elementor.', 'vibe2wp' );
		}
		return $message;
	}

	/**
	 * Names of the CSS custom properties the imported design defines. Elementor sets its own variables
	 * (--display, --gap, --width...) on its wrappers, which would shadow same-named variables of the page.
	 */
	private static function css_vars( $html ) {
		$css     = $html;
		$uploads = wp_upload_dir();
		$base    = (string) wp_parse_url( $uploads['baseurl'], PHP_URL_PATH );
		if ( preg_match_all( '~<link\b[^>]*>~i', $html, $links ) ) {
			foreach ( $links[0] as $link ) {
				$href = (string) PagePort_Fields::get_attr( $link, 'href' );
				$href = (string) strtok( $href, '?#' );
				if ( '' === $base || 0 !== strpos( $href, $base . '/' ) || ! preg_match( '~\.css$~i', $href ) ) {
					continue;
				}
				$file = realpath( $uploads['basedir'] . substr( $href, strlen( $base ) ) );
				if ( $file && 0 === strpos( wp_normalize_path( $file ), wp_normalize_path( $uploads['basedir'] ) . '/' ) ) {
					$css .= file_get_contents( $file );
				}
			}
		}
		preg_match_all( '~(?<![\w-])(--[a-zA-Z_][\w-]*)\s*:~', $css, $m );
		return implode( ' ', array_slice( array_unique( $m[1] ), 0, 400 ) );
	}

	private static function build( $nodes, $depth, $use_containers, &$widgets ) {
		$elements = array();
		$solo     = 1 === count( $nodes );
		foreach ( $nodes as $node ) {
			$kids = ( $use_containers && $depth < self::MAX_DEPTH && in_array( $node['tag'], self::WRAPPER_TAGS, true ) )
				? PagePort_Fields::children( $node['html'] )
				: array();
			if ( self::is_wrapper( $node, $kids, $solo ) ) {
				$elements[] = self::container(
					$node['tag'],
					(string) PagePort_Fields::get_attr( $node['open'], 'class' ),
					(string) PagePort_Fields::get_attr( $node['open'], 'id' ),
					self::build( $kids, $depth + 1, $use_containers, $widgets )
				);
				continue;
			}
			$elements[] = self::widget( $node['html'] );
			$widgets++;
		}
		return $elements;
	}

	/** A wrapper only groups other blocks (main, #root, .page): it becomes a container so its children are separate sections. */
	private static function is_wrapper( $node, $kids, $solo ) {
		if ( count( $kids ) < 2 || ( 'main' !== $node['tag'] && ! $solo ) ) {
			return false;
		}
		foreach ( $kids as $kid ) {
			if ( ! in_array( $kid['tag'], self::BLOCK_TAGS, true ) ) {
				return false;
			}
		}
		return true;
	}

	private static function id() {
		return substr( md5( uniqid( '', true ) . wp_rand() ), 0, 7 );
	}

	private static function container( $tag, $class, $element_id, $children ) {
		$zero = array(
			'unit'     => 'px',
			'top'      => '0',
			'right'    => '0',
			'bottom'   => '0',
			'left'     => '0',
			'isLinked' => true,
		);
		$settings = array(
			'content_width' => 'full',
			'css_classes'   => trim( 'pageport-wrap ' . ( '' === trim( $class ) ? 'pageport-plain' : $class ) ),
			'padding'       => $zero,
			'margin'        => $zero,
			'flex_gap'      => array(
				'unit'     => 'px',
				'size'     => 0,
				'column'   => '0',
				'row'      => '0',
				'isLinked' => true,
			),
		);
		if ( in_array( $tag, self::CONTAINER_TAGS, true ) && 'div' !== $tag ) {
			$settings['html_tag'] = $tag;
		}
		if ( '' !== $element_id ) {
			$settings['_element_id'] = $element_id;
		}
		return array(
			'id'       => self::id(),
			'elType'   => 'container',
			'isInner'  => false,
			'settings' => $settings,
			'elements' => $children,
		);
	}

	private static function legacy_section( $children ) {
		return array(
			'id'       => self::id(),
			'elType'   => 'section',
			'settings' => array(
				'layout'      => 'full_width',
				'gap'         => 'no',
				'css_classes' => 'pageport-wrap',
			),
			'elements' => array(
				array(
					'id'       => self::id(),
					'elType'   => 'column',
					'settings' => array( '_column_size' => 100 ),
					'elements' => $children,
				),
			),
		);
	}

	private static function widget( $html ) {
		$items = array();
		foreach ( PagePort_Fields::widget_fields( $html ) as $field ) {
			$item = array(
				'_id'   => self::id(),
				'fid'   => $field['id'],
				'kind'  => $field['kind'],
				'label' => $field['label'],
				'role'  => isset( $field['role'] ) ? $field['role'] : '',
				'orig'  => $field['value'],
			);
			if ( 'text' === $field['kind'] ) {
				$item['text'] = $field['value'];
			} elseif ( 'rich' === $field['kind'] ) {
				$item['rich'] = $field['value'];
			} elseif ( 'image' === $field['kind'] ) {
				$item['image'] = array(
					'url' => $field['value'],
					'id'  => '',
				);
			} else {
				$item['link'] = $field['value'];
			}
			$items[] = $item;
		}
		return array(
			'id'         => self::id(),
			'elType'     => 'widget',
			'widgetType' => 'pageport-section',
			'settings'   => array(
				'_title' => PagePort_Fields::section_name( $html ),
				'html'   => $html,
				'fields' => $items,
			),
			'elements'   => array(),
		);
	}

	/* ---------- Existing pages (theme mode) ---------- */

	const MODE_THEME    = 'theme';
	const META_ORIGINAL = '_pageport_original';

	/** Prefixes of the custom properties Elementor sets on its own wrappers. */
	const ELEMENTOR_VARS = '~^--(display|flex-direction|flex-wrap|flex-grow|flex-shrink|flex-basis|justify-content|align-items|align-content|align-self|gap|row-gap|column-gap|width|min-height|height|padding-(top|right|bottom|left)|margin-(top|right|bottom|left)|border-radius|border-(top|right|bottom|left)-width|border-style|border-color|position|z-index|overflow|content-width|container-max-width|container-default-padding-(top|right|bottom|left)|container-widget-[a-z-]+|order|background-transition|overlay-[a-z-]+|e-con-[a-z-]+|widgets-spacing[a-z-]*|e-[a-z-]+)$~';

	/** Elementor elements for a fragment of HTML: wrappers become containers, blocks become section widgets. */
	public static function elements_from_html( $html, &$widgets = 0, &$scripts = '' ) {
		$doc     = PagePort_Fields::split_document( (string) $html );
		$scripts = $doc['scripts'];
		if ( ! $doc['nodes'] ) {
			return array();
		}
		$use_containers = \Elementor\Plugin::$instance->experiments->is_feature_active( 'container' );
		$children       = self::build( $doc['nodes'], 0, $use_containers, $widgets );
		return array( $use_containers ? self::container( 'div', '', '', $children ) : self::legacy_section( $children ) );
	}

	public static function is_editable( $post_id ) {
		return self::available() && in_array( get_post_meta( $post_id, PagePort::META_MODE, true ), array( self::MODE_THEME, 'elementor' ), true );
	}

	/**
	 * Makes a page that already exists in WordPress (built by hand, by a generator or pasted from an AI tool)
	 * editable in Elementor. The theme keeps its header, footer and styles; every section of the content
	 * becomes a PagePort section with its texts, article text, images and links as fields.
	 *
	 * @return int|WP_Error Number of editable sections.
	 */
	public static function make_editable( $post_id, $html = null ) {
		if ( ! self::available() ) {
			return new WP_Error( 'pageport_elementor', __( 'Elementor no está activo.', 'vibe2wp' ) );
		}
		$post = get_post( $post_id );
		if ( ! $post || ! in_array( $post->post_type, array( 'page', 'post' ), true ) ) {
			return new WP_Error( 'pageport_elementor', __( 'Página no encontrada.', 'vibe2wp' ) );
		}
		if ( self::MODE_THEME === get_post_meta( $post_id, PagePort::META_MODE, true ) && null === $html ) {
			return new WP_Error( 'pageport_elementor', __( 'Esta página ya es editable en Elementor.', 'vibe2wp' ) );
		}
		$source = null === $html ? (string) $post->post_content : (string) $html;
		if ( '' === trim( $source ) ) {
			return new WP_Error( 'pageport_elementor', __( 'La página está vacía.', 'vibe2wp' ) );
		}
		$widgets  = 0;
		$scripts  = '';
		$markup   = null === $html ? self::as_displayed( $post, $source ) : $source;
		$elements = self::elements_from_html( $markup, $widgets, $scripts );
		if ( ! $elements ) {
			return new WP_Error( 'pageport_elementor', __( 'La página no tiene HTML que convertir.', 'vibe2wp' ) );
		}
		$document = \Elementor\Plugin::$instance->documents->get( $post_id, false );
		if ( ! $document ) {
			return new WP_Error( 'pageport_elementor', __( 'Elementor no puede abrir esta página.', 'vibe2wp' ) );
		}
		if ( '' === (string) get_post_meta( $post_id, self::META_ORIGINAL, true ) ) {
			update_post_meta( $post_id, self::META_ORIGINAL, wp_slash( $source ) );
		}
		$saved = $document->save( array( 'elements' => $elements ) );
		if ( false === $saved ) {
			return new WP_Error( 'pageport_elementor', __( 'Elementor no ha podido guardar la página. Comprueba que tu usuario puede editarla.', 'vibe2wp' ) );
		}
		if ( method_exists( $document, 'set_is_built_with_elementor' ) ) {
			$document->set_is_built_with_elementor( true );
		}
		update_post_meta( $post_id, self::META_SCRIPTS, wp_slash( $scripts ) );
		update_post_meta( $post_id, self::META_VARS, self::theme_clash_vars() );
		update_post_meta( $post_id, PagePort::META_MODE, self::MODE_THEME );
		clean_post_cache( $post_id );
		do_action( 'litespeed_purge_post', $post_id );
		return $widgets;
	}

	/**
	 * The markup visitors actually got: when the site shows this page through wpautop, the paragraphs it adds are part
	 * of the design and must survive the conversion. A probe through the_content tells, for this page, whether the theme
	 * keeps or removes wpautop, without baking in what other plugins append to the content.
	 */
	private static function as_displayed( $post, $html ) {
		$priority = has_filter( 'the_content', 'wpautop' );
		if ( false === $priority || has_blocks( $html ) ) {
			return $html;
		}
		$previous        = isset( $GLOBALS['post'] ) ? $GLOBALS['post'] : null;
		$GLOBALS['post'] = $post;
		setup_postdata( $post );
		$probe = (string) apply_filters( 'the_content', "pageport-probe-a\n\npageport-probe-b" );
		$GLOBALS['post'] = $previous;
		if ( $previous ) {
			setup_postdata( $previous );
		}
		if ( false === has_filter( 'the_content', 'wpautop' ) ) {
			add_filter( 'the_content', 'wpautop', $priority );
		}
		return false !== strpos( $probe, '<p>pageport-probe-a</p>' ) ? shortcode_unautop( wpautop( $html ) ) : $html;
	}

	/** Puts back the content the page had before it was made editable. */
	public static function restore( $post_id ) {
		$original = (string) get_post_meta( $post_id, self::META_ORIGINAL, true );
		if ( '' === $original ) {
			return new WP_Error( 'pageport_elementor', __( 'No hay contenido original guardado para esta página.', 'vibe2wp' ) );
		}
		kses_remove_filters();
		$done = wp_update_post(
			wp_slash(
				array(
					'ID'           => $post_id,
					'post_content' => $original,
				)
			),
			true
		);
		kses_init_filters();
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		delete_post_meta( $post_id, '_elementor_edit_mode' );
		delete_post_meta( $post_id, PagePort::META_MODE );
		delete_post_meta( $post_id, self::META_ORIGINAL );
		clean_post_cache( $post_id );
		do_action( 'litespeed_purge_post', $post_id );
		return true;
	}

	/** New draft with the same design, so a client can write a new post or page that looks like the others. */
	public static function duplicate( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || ! self::is_editable( $post_id ) ) {
			return new WP_Error( 'pageport_elementor', __( 'Solo se pueden duplicar páginas editables con PagePort.', 'vibe2wp' ) );
		}
		$new_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => $post->post_type,
					'post_status'  => 'draft',
					/* translators: %s: original title */
					'post_title'   => sprintf( __( '%s (nueva)', 'vibe2wp' ), $post->post_title ),
					'post_parent'  => $post->post_parent,
					'post_content' => '',
					'menu_order'   => $post->menu_order,
				)
			),
			true
		);
		if ( is_wp_error( $new_id ) ) {
			return $new_id;
		}
		$keys = array( '_elementor_data', '_elementor_edit_mode', '_elementor_template_type', '_elementor_version', '_elementor_page_settings', '_wp_page_template', PagePort::META_MODE, self::META_VARS, self::META_SCRIPTS, self::META_HEAD, self::META_BODY );
		/** Lets a theme copy its own per-page settings (language, body class...) to the new page. */
		$keys = (array) apply_filters( 'pageport_duplicate_meta_keys', $keys, $post_id );
		foreach ( $keys as $key ) {
			$value = get_post_meta( $post_id, $key, true );
			if ( '' !== $value && null !== $value ) {
				update_post_meta( $new_id, $key, wp_slash( $value ) );
			}
		}
		return $new_id;
	}

	/** Custom properties of the theme's stylesheets that Elementor would shadow on its wrappers. */
	public static function theme_clash_vars() {
		$names = array();
		foreach ( array_unique( array( get_template_directory(), get_stylesheet_directory() ) ) as $dir ) {
			$files = array_merge( glob( $dir . '/*.css' ) ?: array(), glob( $dir . '/assets/*.css' ) ?: array(), glob( $dir . '/css/*.css' ) ?: array() );
			foreach ( $files as $file ) {
				if ( filesize( $file ) > 4194304 ) {
					continue;
				}
				preg_match_all( '~(?<![\w-])(--[a-zA-Z_][\w-]*)\s*:~', (string) file_get_contents( $file ), $m );
				$names = array_merge( $names, $m[1] );
			}
		}
		$names = array_filter(
			array_unique( $names ),
			static function ( $name ) {
				return (bool) preg_match( self::ELEMENTOR_VARS, $name );
			}
		);
		return implode( ' ', array_slice( $names, 0, 200 ) );
	}

	private static function post_from_request( $action ) {
		$post_id = isset( $_GET['post'] ) ? (int) $_GET['post'] : 0;
		if ( ! PagePort::can_manage() || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'No tienes permisos.', 'vibe2wp' ) );
		}
		check_admin_referer( $action . '_' . $post_id );
		return $post_id;
	}

	private static function back_to_list( $type, $message ) {
		$referer = wp_get_referer();
		if ( $referer && false !== strpos( $referer, 'edit.php' ) ) {
			set_transient( 'pageport_notice_' . get_current_user_id(), array( $type, $message ), 60 );
			wp_safe_redirect( $referer );
			exit;
		}
		PagePort::notice_and_back( $type, $message );
	}

	public static function handle_make_editable() {
		$post_id = self::post_from_request( 'pageport_make_editable' );
		$result  = self::make_editable( $post_id );
		if ( is_wp_error( $result ) ) {
			self::back_to_list( 'error', $result->get_error_message() );
		}
		wp_safe_redirect( self::edit_url( $post_id ) );
		exit;
	}

	public static function handle_restore() {
		$post_id = self::post_from_request( 'pageport_restore' );
		$result  = self::restore( $post_id );
		if ( is_wp_error( $result ) ) {
			self::back_to_list( 'error', $result->get_error_message() );
		}
		self::back_to_list( 'success', __( 'La página vuelve a su contenido original. Los cambios hechos en Elementor se han descartado.', 'vibe2wp' ) );
	}

	public static function handle_duplicate() {
		$post_id = self::post_from_request( 'pageport_duplicate' );
		$new_id  = self::duplicate( $post_id );
		if ( is_wp_error( $new_id ) ) {
			self::back_to_list( 'error', $new_id->get_error_message() );
		}
		wp_safe_redirect( self::edit_url( $new_id ) );
		exit;
	}

	public static function row_actions( $actions, $post ) {
		if ( ! self::available() || ! PagePort::can_manage() || ! current_user_can( 'edit_post', $post->ID ) ) {
			return $actions;
		}
		$mode = get_post_meta( $post->ID, PagePort::META_MODE, true );
		if ( self::is_editable( $post->ID ) ) {
			$actions['pageport_duplicate'] = sprintf( '<a href="%s">%s</a>', esc_url( self::action_url( 'pageport_duplicate', $post->ID ) ), esc_html__( 'Nueva página con este diseño', 'vibe2wp' ) );
			if ( self::MODE_THEME === $mode ) {
				$confirm                     = esc_js( __( '¿Volver al contenido original? Se descartan los cambios hechos en Elementor.', 'vibe2wp' ) );
				$actions['pageport_restore'] = sprintf( '<a href="%s" onclick="return confirm(&quot;%s&quot;)">%s</a>', esc_url( self::action_url( 'pageport_restore', $post->ID ) ), esc_attr( $confirm ), esc_html__( 'Volver al original', 'vibe2wp' ) );
			}
		} elseif ( '' === $mode && '' !== trim( (string) $post->post_content ) && 'builder' !== get_post_meta( $post->ID, '_elementor_edit_mode', true ) ) {
			$actions['pageport_make_editable'] = sprintf( '<a href="%s">%s</a>', esc_url( self::action_url( 'pageport_make_editable', $post->ID ) ), esc_html__( 'Hacer editable en Elementor', 'vibe2wp' ) );
		}
		return $actions;
	}

	public static function list_notice() {
		$notice = get_transient( 'pageport_notice_' . get_current_user_id() );
		if ( ! $notice ) {
			return;
		}
		delete_transient( 'pageport_notice_' . get_current_user_id() );
		printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $notice[0] ), esc_html( $notice[1] ) );
	}

	/* ---------- Front end, theme mode ---------- */

	public static function theme_front_hooks() {
		$id   = is_singular() ? get_queried_object_id() : 0;
		$mode = $id ? get_post_meta( $id, PagePort::META_MODE, true ) : '';
		if ( self::MODE_THEME !== $mode && ! PagePort_Globals::in_use() ) {
			return;
		}
		add_action( 'wp_head', array( __CLASS__, 'print_theme_reset' ), 999 );
		add_action( 'wp_footer', array( __CLASS__, 'print_theme_footer' ), 100 );
		if ( self::MODE_THEME === $mode ) {
			add_filter( 'body_class', array( __CLASS__, 'keep_theme_layout' ), PHP_INT_MAX );
		}
		if ( ! self::is_preview() ) {
			add_filter( 'elementor/frontend/the_content', array( __CLASS__, 'unwrap_pure_content' ), 20 );
			add_filter( 'style_loader_tag', array( __CLASS__, 'layer_elementor_css' ), 10, 3 );
			add_filter( 'style_loader_tag', array( __CLASS__, 'drop_unused_elementor_asset' ), 20, 3 );
			add_filter( 'script_loader_tag', array( __CLASS__, 'drop_unused_elementor_asset' ), 20, 3 );
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'dequeue_unused_elementor_scripts' ), PHP_INT_MAX );
			add_action( 'wp_footer', array( __CLASS__, 'dequeue_unused_elementor_scripts' ), 1 );
		}
	}

	/**
	 * Visitors get the page's own markup, without Elementor's wrappers. The wrappers only serve the editor, and themes
	 * style articles with child and sibling selectors (".entry-content > p", "h2 + p") that any wrapper breaks.
	 * Only for pure pages: a native Elementor widget anywhere keeps Elementor's normal output.
	 */
	public static function unwrap_pure_content( $content ) {
		if ( ! class_exists( 'PagePort_Section_Widget' ) || ! self::is_pure_page() || ! preg_match( '~data-elementor-id="(\d+)"~', (string) $content, $m ) ) {
			return $content;
		}
		$id  = (int) $m[1];
		$ids = array_map( 'intval', array_values( PagePort_Globals::all() ) );
		if ( is_singular() ) {
			$ids[] = (int) get_queried_object_id();
		}
		if ( ! in_array( $id, $ids, true ) ) {
			return $content;
		}
		$data = json_decode( (string) get_post_meta( $id, '_elementor_data', true ), true );
		$html = is_array( $data ) ? self::plain_markup( $data, 0 ) : null;
		return ( null === $html || '' === trim( $html ) ) ? $content : $html;
	}

	/** Section markup in document order; containers that stood for a real wrapper element (main, .page...) get it back. */
	private static function plain_markup( $elements, $depth ) {
		$html = '';
		foreach ( (array) $elements as $el ) {
			$type     = isset( $el['elType'] ) ? $el['elType'] : '';
			$settings = isset( $el['settings'] ) && is_array( $el['settings'] ) ? $el['settings'] : array();
			if ( 'widget' === $type ) {
				if ( ! isset( $el['widgetType'] ) || 'pageport-section' !== $el['widgetType'] ) {
					return null;
				}
				$html .= PagePort_Section_Widget::markup( $settings );
				continue;
			}
			$inner = self::plain_markup( isset( $el['elements'] ) ? $el['elements'] : array(), $depth + 1 );
			if ( null === $inner ) {
				return null;
			}
			if ( 'container' !== $type || 0 === $depth ) {
				$html .= $inner;
				continue;
			}
			$tag   = isset( $settings['html_tag'] ) && in_array( $settings['html_tag'], self::CONTAINER_TAGS, true ) ? $settings['html_tag'] : 'div';
			$class = trim( preg_replace( '~(^|\s)pageport-(wrap|plain)(?=\s|$)~', ' ', isset( $settings['css_classes'] ) ? (string) $settings['css_classes'] : '' ) );
			$attrs = ( '' !== $class ? ' class="' . esc_attr( $class ) . '"' : '' )
				. ( ! empty( $settings['_element_id'] ) ? ' id="' . esc_attr( $settings['_element_id'] ) . '"' : '' );
			$html .= '<' . $tag . $attrs . '>' . $inner . '</' . $tag . '>';
		}
		return $html;
	}

	/**
	 * Some themes change their layout on pages built with Elementor (Hello Elementor drops its content width).
	 * A page made editable must look exactly as before, so the theme does not learn about Elementor from the body class.
	 */
	public static function keep_theme_layout( $classes ) {
		$drop = array( 'elementor-page', 'elementor-page-' . get_queried_object_id() );
		$out  = array();
		foreach ( (array) $classes as $class ) {
			// Elementor adds "elementor-page elementor-page-ID" as one entry.
			$kept = array_diff( preg_split( '/\s+/', trim( (string) $class ) ), $drop );
			if ( $kept ) {
				$out[] = implode( ' ', $kept );
			}
		}
		return $out;
	}

	/** Dequeued rather than hidden, so the libraries they depend on (jQuery and others) are not printed either. */
	public static function dequeue_unused_elementor_scripts() {
		if ( ! self::is_pure_page() ) {
			return;
		}
		$scripts = wp_scripts();
		foreach ( (array) $scripts->queue as $handle ) {
			$src = isset( $scripts->registered[ $handle ] ) ? (string) $scripts->registered[ $handle ]->src : '';
			if ( 0 === strpos( $handle, 'elementor' ) || 0 === strpos( $handle, 'e-' ) || false !== strpos( $src, '/plugins/elementor/' ) ) {
				wp_dequeue_script( $handle );
			}
		}
	}

	/** @var array<int,bool> */
	private static $only_sections = array();

	/** True when an Elementor document holds nothing but containers and PagePort sections. */
	private static function only_sections( $post_id ) {
		if ( isset( self::$only_sections[ $post_id ] ) ) {
			return self::$only_sections[ $post_id ];
		}
		$data = json_decode( (string) get_post_meta( $post_id, '_elementor_data', true ), true );
		$ok   = is_array( $data );
		$walk = static function ( $elements ) use ( &$walk, &$ok ) {
			foreach ( (array) $elements as $el ) {
				if ( ! $ok ) {
					return;
				}
				$type = isset( $el['elType'] ) ? $el['elType'] : '';
				if ( 'widget' === $type ) {
					$ok = isset( $el['widgetType'] ) && 'pageport-section' === $el['widgetType'];
				} elseif ( ! in_array( $type, array( 'container', 'section', 'column' ), true ) ) {
					$ok = false;
				}
				if ( ! empty( $el['elements'] ) ) {
					$walk( $el['elements'] );
				}
			}
		};
		if ( $ok ) {
			$walk( $data );
		}
		return self::$only_sections[ $post_id ] = $ok;
	}

	/**
	 * PagePort sections need no Elementor CSS or JavaScript on the public site: the design's own CSS does all the work.
	 * When the page and its global sections hold only PagePort sections, Elementor's assets are not printed, so making a
	 * site editable adds no weight for visitors. A native Elementor widget anywhere on the page brings them back.
	 */
	private static function is_pure_page() {
		static $pure = null;
		if ( null !== $pure ) {
			return $pure;
		}
		$ids = array_values( PagePort_Globals::all() );
		$id  = is_singular() ? get_queried_object_id() : 0;
		if ( $id && 'builder' === get_post_meta( $id, '_elementor_edit_mode', true ) ) {
			if ( self::MODE_THEME !== get_post_meta( $id, PagePort::META_MODE, true ) ) {
				return $pure = false;
			}
			$ids[] = $id;
		}
		foreach ( $ids as $doc ) {
			if ( ! self::only_sections( (int) $doc ) ) {
				return $pure = false;
			}
		}
		return $pure = (bool) $ids;
	}

	public static function drop_unused_elementor_asset( $tag, $handle, $src ) {
		$is_elementor = 0 === strpos( (string) $handle, 'elementor' ) || 0 === strpos( (string) $handle, 'e-' ) || 0 === strpos( (string) $handle, 'swiper' )
			|| false !== strpos( (string) $src, '/plugins/elementor/' ) || false !== strpos( (string) $src, '/uploads/elementor/css/' );
		return $is_elementor && self::is_pure_page() ? '' : $tag;
	}

	/**
	 * Elementor's wrappers must not change the layout of the design. On the public site Elementor's base CSS sits in
	 * a cascade layer, this reset in a later one, and the theme's own CSS outside layers, so the design always wins.
	 */
	public static function print_theme_reset() {
		$wrap   = '.pageport-wrap.e-con,.pageport-wrap.e-con>.e-con-inner,.pageport-wrap.elementor-section,.pageport-wrap.elementor-section>.elementor-container,.pageport-wrap .elementor-column,.pageport-wrap .elementor-widget-wrap';
		$widget = '.elementor-element.elementor-widget-pageport-section';
		$layout = 'display:block;gap:0;max-width:none;width:auto;min-height:0;height:auto;padding:0;margin:0;flex:none;';
		$vars   = '';
		$id     = is_singular() ? get_queried_object_id() : 0;
		$names  = trim( ( $id ? (string) get_post_meta( $id, self::META_VARS, true ) : '' ) . ' ' . self::theme_clash_vars_cached() );
		foreach ( array_unique( preg_split( '~\s+~', $names, -1, PREG_SPLIT_NO_EMPTY ) ) as $var ) {
			if ( preg_match( '~^--[a-zA-Z_][\w-]*$~', $var ) ) {
				$vars .= $var . ':inherit!important;';
			}
		}
		if ( self::is_preview() ) {
			$css = $wrap . '{' . str_replace( ';', '!important;', $layout ) . '}' . $widget . '{margin:0!important}';
		} else {
			$css = '@layer elementor,pageport;@layer pageport{' . $wrap . '{' . $layout . '}' . $widget . ',' . $widget . '>.elementor-widget-container{display:contents;margin:0}}';
		}
		if ( '' !== $vars ) {
			$css .= '.pageport-plain.e-con,.pageport-plain.e-con>.e-con-inner,.pageport-plain.elementor-section,' . $widget . ',' . $widget . '>.elementor-widget-container{' . $vars . '}';
		}
		echo '<style id="pageport-theme">' . $css . '</style>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- selectors and validated variable names.
	}

	private static function theme_clash_vars_cached() {
		$key  = 'pageport_vars_' . md5( get_template_directory() . '|' . get_stylesheet_directory() . '|' . wp_get_theme()->get( 'Version' ) . '|' . PagePort::VERSION . '|' . self::ELEMENTOR_VARS );
		$vars = get_transient( $key );
		if ( false === $vars ) {
			$vars = self::theme_clash_vars();
			set_transient( $key, $vars, DAY_IN_SECONDS );
		}
		return (string) $vars;
	}

	public static function print_theme_footer() {
		if ( self::is_preview() ) {
			echo '<script>(function(){function show(root){root.querySelectorAll("*").forEach(function(el){if(parseFloat(getComputedStyle(el).opacity)<0.1){el.style.setProperty("opacity","1","important");el.style.setProperty("transform","none","important");}});}'
				. 'window.addEventListener("elementor/frontend/init",function(){elementorFrontend.hooks.addAction("frontend/element_ready/pageport-section.default",function(s){show(s[0]);});});})();</script>';
		}
		$id = is_singular() ? get_queried_object_id() : 0;
		if ( $id && self::MODE_THEME === get_post_meta( $id, PagePort::META_MODE, true ) ) {
			echo get_post_meta( $id, self::META_SCRIPTS, true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the page's own inline scripts, stored by an administrator.
		}
	}


	/* ---------- Front end ---------- */

	public static function front_hooks() {
		self::theme_front_hooks();
		if ( ! is_page() || ! self::is_active_for( get_queried_object_id() ) ) {
			return;
		}
		add_action( 'wp_head', array( __CLASS__, 'print_head' ), 7 );
		add_action( 'wp_head', array( __CLASS__, 'print_reset' ), 999 );
		add_action( 'wp_footer', array( __CLASS__, 'print_footer' ), 100 );
		add_filter( 'body_class', array( __CLASS__, 'body_class' ) );
		add_action( 'wp_enqueue_scripts', array( 'PagePort', 'dequeue_theme_assets' ), 9999 );
		if ( ! self::is_preview() ) {
			add_filter( 'style_loader_tag', array( __CLASS__, 'layer_elementor_css' ), 10, 3 );
		}
	}

	private static function is_preview() {
		return \Elementor\Plugin::$instance->preview->is_preview_mode();
	}

	public static function print_head() {
		$post_id = get_queried_object_id();
		// The page's own CSS and scripts, stored by an administrator at conversion time.
		echo get_post_meta( $post_id, self::META_HEAD, true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	public static function print_reset() {
		$wrap    = '.pageport-wrap.e-con,.pageport-wrap.e-con>.e-con-inner,.pageport-wrap.elementor-section,.pageport-wrap.elementor-section>.elementor-container,.pageport-wrap .elementor-column,.pageport-wrap .elementor-widget-wrap';
		$widget  = '.elementor-element.elementor-widget-pageport-section';
		$inherit = '';
		foreach ( preg_split( '~\s+~', (string) get_post_meta( get_queried_object_id(), self::META_VARS, true ), -1, PREG_SPLIT_NO_EMPTY ) as $var ) {
			if ( preg_match( '~^--[a-zA-Z_][\w-]*$~', $var ) ) {
				$inherit .= $var . ':inherit!important;';
			}
		}
		echo '<style id="pageport-elementor">'
			. $wrap . '{display:block!important;padding:0!important;margin:0!important;gap:0!important;max-width:none!important;width:auto!important;min-height:0!important;height:auto!important;'
			. 'border:0!important;border-radius:0!important;overflow:visible!important;background:none!important;box-shadow:none!important;text-align:inherit!important;z-index:auto!important}'
			. $widget . '{margin:0!important}';
		if ( '' !== $inherit ) {
			echo $wrap . ',' . $widget . ',' . $widget . '>.elementor-widget-container{' . $inherit . '}'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- validated variable names.
		}
		if ( ! self::is_preview() ) {
			echo $widget . ',' . $widget . '>.elementor-widget-container{display:contents!important}'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</style>';
	}

	public static function print_footer() {
		if ( self::is_preview() ) {
			// Sections re-render on every edit, after the page's reveal-on-scroll scripts already ran.
			echo '<script>(function(){function show(root){root.querySelectorAll("*").forEach(function(el){if(parseFloat(getComputedStyle(el).opacity)<0.1){el.style.setProperty("opacity","1","important");el.style.setProperty("transform","none","important");}});}'
				. 'window.addEventListener("elementor/frontend/init",function(){elementorFrontend.hooks.addAction("frontend/element_ready/pageport-section.default",function(s){show(s[0]);});});})();</script>';
		}
		echo get_post_meta( get_queried_object_id(), self::META_SCRIPTS, true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	public static function body_class( $classes ) {
		$extra = preg_split( '~\s+~', (string) get_post_meta( get_queried_object_id(), self::META_BODY, true ), -1, PREG_SPLIT_NO_EMPTY );
		return array_merge( $classes, array_map( 'sanitize_html_class', $extra ) );
	}

	/**
	 * Loads Elementor's base CSS inside a cascade layer so the imported design always wins over it,
	 * while styles the user sets in the Elementor panel (generated CSS, not layered) still apply.
	 */
	public static function layer_elementor_css( $tag, $handle, $href ) {
		$kit = (int) get_option( 'elementor_active_kit' );
		$is_kit = $kit && false !== strpos( $href, '/elementor/css/post-' . $kit . '.css' );
		if ( false === strpos( $href, '/plugins/elementor' ) && false === strpos( $href, '/elementor/css/base-' ) && ! $is_kit ) {
			return $tag;
		}
		return '<style id="' . esc_attr( $handle ) . '-layered">@import url("' . esc_url( $href ) . '") layer(elementor);</style>' . "\n";
	}
}
