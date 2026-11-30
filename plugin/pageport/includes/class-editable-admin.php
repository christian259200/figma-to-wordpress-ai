<?php
/**
 * "Hacer editable" screen: lists the site's pages and turns the ones built with code or AI
 * into pages a client can edit in Elementor, in bulk, plus the global sections.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PagePort_Editable_Admin {

	const PAGE     = 'pageport-editable';
	const PER_PAGE = 50;

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_post_pageport_bulk_editable', array( __CLASS__, 'handle_bulk' ) );
		add_action( 'admin_post_pageport_global_create', array( __CLASS__, 'handle_global_create' ) );
	}

	public static function menu() {
		add_submenu_page( PagePort::SLUG, __( 'Hacer editable en Elementor', 'vibe2wp' ), __( 'Hacer editable', 'vibe2wp' ), 'manage_options', self::PAGE, array( __CLASS__, 'screen' ) );
	}

	private static function url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'admin.php' ) );
	}

	private static function back( $type, $message ) {
		set_transient( 'pageport_notice_' . get_current_user_id(), array( $type, $message ), 60 );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : self::url() );
		exit;
	}

	public static function handle_bulk() {
		if ( ! PagePort::can_manage() ) {
			wp_die( esc_html__( 'No tienes permisos.', 'vibe2wp' ) );
		}
		check_admin_referer( 'pageport_bulk_editable' );
		$ids = isset( $_POST['ids'] ) ? array_map( 'intval', (array) wp_unslash( $_POST['ids'] ) ) : array();
		if ( ! $ids ) {
			self::back( 'warning', __( 'Marca al menos una página.', 'vibe2wp' ) );
		}
		@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$done   = 0;
		$errors = array();
		foreach ( $ids as $id ) {
			if ( ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			$result = PagePort_Elementor::make_editable( $id );
			if ( is_wp_error( $result ) ) {
				$errors[] = get_the_title( $id ) . ': ' . $result->get_error_message();
			} else {
				$done++;
			}
		}
		/* translators: %d: number of pages */
		$message = sprintf( _n( '%d página ya es editable en Elementor.', '%d páginas ya son editables en Elementor.', $done, 'vibe2wp' ), $done );
		if ( $errors ) {
			$message .= ' ' . __( 'No se pudieron convertir:', 'vibe2wp' ) . ' ' . implode( ' | ', array_slice( $errors, 0, 5 ) );
		}
		self::back( $errors ? 'warning' : 'success', $message );
	}

	public static function handle_global_create() {
		if ( ! PagePort::can_manage() ) {
			wp_die( esc_html__( 'No tienes permisos.', 'vibe2wp' ) );
		}
		check_admin_referer( 'pageport_global_create' );
		$key   = isset( $_POST['key'] ) ? sanitize_key( wp_unslash( $_POST['key'] ) ) : '';
		$title = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
		$html  = isset( $_POST['html'] ) ? (string) wp_unslash( $_POST['html'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- administrator HTML (unfiltered_html checked in can_manage).
		if ( '' === $key || '' === trim( $html ) ) {
			self::back( 'error', __( 'Pon un nombre interno y el HTML de la sección.', 'vibe2wp' ) );
		}
		$id = PagePort_Globals::upsert( $key, '' !== $title ? $title : $key, $html );
		if ( is_wp_error( $id ) ) {
			self::back( 'error', $id->get_error_message() );
		}
		wp_safe_redirect( PagePort_Elementor::edit_url( $id ) );
		exit;
	}

	private static function state( $post ) {
		$mode = get_post_meta( $post->ID, PagePort::META_MODE, true );
		if ( PagePort_Elementor::MODE_THEME === $mode || 'elementor' === $mode ) {
			return array( 'editable', __( 'Editable en Elementor', 'vibe2wp' ) );
		}
		if ( 'builder' === get_post_meta( $post->ID, '_elementor_edit_mode', true ) ) {
			return array( 'native', __( 'Hecha con Elementor', 'vibe2wp' ) );
		}
		if ( get_post_meta( $post->ID, PagePort::META_SITE, true ) ) {
			return array( 'zip', __( 'Importada en ZIP', 'vibe2wp' ) );
		}
		if ( '' === trim( (string) $post->post_content ) ) {
			return array( 'empty', __( 'Vacía', 'vibe2wp' ) );
		}
		return array( 'fixed', __( 'Diseño fijo', 'vibe2wp' ) );
	}

	public static function screen() {
		if ( ! PagePort::can_manage() ) {
			echo '<div class="wrap"><p>' . esc_html__( 'Tu usuario necesita permisos de administrador para usar esta pantalla.', 'vibe2wp' ) . '</p></div>';
			return;
		}
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$filter = isset( $_GET['state'] ) ? sanitize_key( $_GET['state'] ) : '';
		$paged  = max( 1, isset( $_GET['paged'] ) ? (int) $_GET['paged'] : 1 );
		$query  = new WP_Query(
			array(
				'post_type'      => array( 'page', 'post' ),
				'post_status'    => array( 'publish', 'draft', 'private', 'pending' ),
				'posts_per_page' => self::PER_PAGE,
				'paged'          => $paged,
				's'              => $search,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'meta_query'     => 'editable' === $filter ? array( array( 'key' => PagePort::META_MODE, 'compare' => 'EXISTS' ) ) : ( 'fixed' === $filter ? array( array( 'key' => PagePort::META_MODE, 'compare' => 'NOT EXISTS' ) ) : array() ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			)
		);
		echo '<div class="wrap pageport-editable">';
		echo '<h1>' . esc_html__( 'Hacer editable en Elementor', 'vibe2wp' ) . '</h1>';
		PagePort_Elementor::list_notice();
		if ( ! PagePort_Elementor::available() ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Activa Elementor para usar esta pantalla.', 'vibe2wp' ) . '</p></div></div>';
			return;
		}
		?>
		<style>
			.pageport-editable .pp-intro{max-width:760px;font-size:14px;line-height:1.6}
			.pageport-editable .pp-steps{display:flex;gap:12px;flex-wrap:wrap;margin:16px 0 20px}
			.pageport-editable .pp-step{background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:12px 14px;flex:1 1 200px;max-width:260px}
			.pageport-editable .pp-step b{display:block;margin-bottom:4px}
			.pageport-editable .pp-badge{display:inline-block;padding:2px 10px;border-radius:999px;font-size:12px;font-weight:600}
			.pageport-editable .pp-editable{background:#e7f6ec;color:#116329}
			.pageport-editable .pp-fixed{background:#f0f0f1;color:#3c434a}
			.pageport-editable .pp-native{background:#e8f0fe;color:#1a4fb0}
			.pageport-editable .pp-empty{background:#fcf0f1;color:#8a2424}
			.pageport-editable .pp-zip{background:#fff4e5;color:#7a4b00}
			.pageport-editable .pp-actions a{margin-right:10px}
			.pageport-editable .pp-toolbar{display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:10px 0}
			.pageport-editable .pp-globals{margin-top:32px;max-width:960px}
		</style>
		<p class="pp-intro"><?php esc_html_e( 'Convierte páginas hechas con código o con IA en páginas que tú o tu cliente podéis editar en Elementor. El diseño queda idéntico: cambian los textos, las imágenes y los enlaces, no el código.', 'vibe2wp' ); ?></p>
		<div class="pp-steps">
			<div class="pp-step"><b><?php esc_html_e( '1. Marca las páginas', 'vibe2wp' ); ?></b><?php esc_html_e( 'Las que tengan "Diseño fijo".', 'vibe2wp' ); ?></div>
			<div class="pp-step"><b><?php esc_html_e( '2. Hazlas editables', 'vibe2wp' ); ?></b><?php esc_html_e( 'Cada sección pasa a ser un bloque de Elementor.', 'vibe2wp' ); ?></div>
			<div class="pp-step"><b><?php esc_html_e( '3. Edita en la página', 'vibe2wp' ); ?></b><?php esc_html_e( 'Clic en un texto para cambiarlo. Imágenes y enlaces en el panel.', 'vibe2wp' ); ?></div>
			<div class="pp-step"><b><?php esc_html_e( '4. Crea más con el mismo diseño', 'vibe2wp' ); ?></b><?php esc_html_e( '"Nueva página con este diseño" para un blog o un servicio nuevo.', 'vibe2wp' ); ?></div>
		</div>

		<form method="get" class="pp-toolbar">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
			<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Buscar páginas', 'vibe2wp' ); ?>">
			<select name="state">
				<option value=""><?php esc_html_e( 'Todas', 'vibe2wp' ); ?></option>
				<option value="fixed" <?php selected( $filter, 'fixed' ); ?>><?php esc_html_e( 'Sin convertir', 'vibe2wp' ); ?></option>
				<option value="editable" <?php selected( $filter, 'editable' ); ?>><?php esc_html_e( 'Editables', 'vibe2wp' ); ?></option>
			</select>
			<button class="button"><?php esc_html_e( 'Filtrar', 'vibe2wp' ); ?></button>
		</form>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="pageport_bulk_editable">
			<?php wp_nonce_field( 'pageport_bulk_editable' ); ?>
			<table class="widefat striped">
				<thead><tr>
					<td class="check-column"><input type="checkbox" onclick="document.querySelectorAll('.pp-check').forEach(function(c){c.checked=this.checked}.bind(this))"></td>
					<th><?php esc_html_e( 'Página', 'vibe2wp' ); ?></th>
					<th><?php esc_html_e( 'Estado', 'vibe2wp' ); ?></th>
					<th><?php esc_html_e( 'Acciones', 'vibe2wp' ); ?></th>
				</tr></thead>
				<tbody>
				<?php
				foreach ( $query->posts as $post ) {
					list( $state, $label ) = self::state( $post );
					echo '<tr><th class="check-column">';
					if ( 'fixed' === $state ) {
						echo '<input type="checkbox" class="pp-check" name="ids[]" value="' . (int) $post->ID . '">';
					}
					echo '</th><td><strong>' . esc_html( get_the_title( $post ) ) . '</strong><br><code>' . esc_html( wp_make_link_relative( get_permalink( $post ) ) ) . '</code></td>';
					echo '<td><span class="pp-badge pp-' . esc_attr( $state ) . '">' . esc_html( $label ) . '</span></td><td class="pp-actions">';
					if ( 'fixed' === $state ) {
						echo '<a class="button button-primary" href="' . esc_url( PagePort_Elementor::action_url( 'pageport_make_editable', $post->ID ) ) . '">' . esc_html__( 'Hacer editable', 'vibe2wp' ) . '</a>';
					}
					if ( 'zip' === $state ) {
						echo '<a class="button button-primary" href="' . esc_url( PagePort_Elementor::action_url( 'pageport_convert', $post->ID ) ) . '">' . esc_html__( 'Convertir a Elementor', 'vibe2wp' ) . '</a>';
					}
					if ( 'editable' === $state || 'native' === $state ) {
						echo '<a class="button button-primary" href="' . esc_url( PagePort_Elementor::edit_url( $post->ID ) ) . '">' . esc_html__( 'Editar con Elementor', 'vibe2wp' ) . '</a>';
					}
					if ( 'editable' === $state ) {
						echo '<a href="' . esc_url( PagePort_Elementor::action_url( 'pageport_duplicate', $post->ID ) ) . '">' . esc_html__( 'Nueva con este diseño', 'vibe2wp' ) . '</a>';
						if ( PagePort_Elementor::MODE_THEME === get_post_meta( $post->ID, PagePort::META_MODE, true ) ) {
							echo '<a href="' . esc_url( PagePort_Elementor::action_url( 'pageport_restore', $post->ID ) ) . '" onclick="return confirm(&quot;' . esc_attr( esc_js( __( '¿Volver al contenido original? Se descartan los cambios hechos en Elementor.', 'vibe2wp' ) ) ) . '&quot;)">' . esc_html__( 'Volver al original', 'vibe2wp' ) . '</a>';
						}
					}
					echo '<a href="' . esc_url( get_permalink( $post ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Ver', 'vibe2wp' ) . '</a></td></tr>';
				}
				if ( ! $query->posts ) {
					echo '<tr><td colspan="4">' . esc_html__( 'No hay páginas con este filtro.', 'vibe2wp' ) . '</td></tr>';
				}
				?>
				</tbody>
			</table>
			<p class="pp-toolbar">
				<button class="button button-primary"><?php esc_html_e( 'Hacer editables las marcadas', 'vibe2wp' ); ?></button>
				<?php
				echo wp_kses_post(
					paginate_links(
						array(
							'base'    => add_query_arg( 'paged', '%#%' ),
							'current' => $paged,
							'total'   => max( 1, (int) $query->max_num_pages ),
						)
					) ?: ''
				);
				?>
			</p>
		</form>

		<div class="pp-globals">
			<h2><?php esc_html_e( 'Secciones globales', 'vibe2wp' ); ?></h2>
			<p><?php esc_html_e( 'Cabecera, pie o cualquier bloque que se repite en muchas páginas. Se edita una vez y cambia en todas. El tema las muestra con pageport_global( "nombre" ) o el shortcode [pageport_global key="nombre"].', 'vibe2wp' ); ?></p>
			<?php
			$globals = PagePort_Globals::all();
			if ( $globals ) {
				echo '<table class="widefat striped" style="max-width:720px"><tbody>';
				foreach ( $globals as $key => $id ) {
					echo '<tr><td><code>' . esc_html( $key ) . '</code></td><td>' . esc_html( get_the_title( $id ) ) . '</td><td><a class="button" href="' . esc_url( PagePort_Elementor::edit_url( $id ) ) . '">' . esc_html__( 'Editar con Elementor', 'vibe2wp' ) . '</a></td></tr>';
				}
				echo '</tbody></table>';
			}
			?>
			<details style="margin-top:12px">
				<summary><strong><?php esc_html_e( 'Crear una sección global a partir de HTML', 'vibe2wp' ); ?></strong></summary>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="pageport_global_create">
					<?php wp_nonce_field( 'pageport_global_create' ); ?>
					<p><label><?php esc_html_e( 'Nombre interno (por ejemplo header-es)', 'vibe2wp' ); ?><br><input type="text" name="key" class="regular-text" required></label></p>
					<p><label><?php esc_html_e( 'Título', 'vibe2wp' ); ?><br><input type="text" name="title" class="regular-text"></label></p>
					<p><label><?php esc_html_e( 'HTML', 'vibe2wp' ); ?><br><textarea name="html" rows="8" class="large-text code" required></textarea></label></p>
					<p><button class="button button-primary"><?php esc_html_e( 'Crear y abrir en Elementor', 'vibe2wp' ); ?></button></p>
				</form>
			</details>
		</div>
		<?php
		echo '</div>';
	}
}
