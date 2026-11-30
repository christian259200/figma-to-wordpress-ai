<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One section of an imported design. The markup stays exactly as designed; texts, article text,
 * images and links are fields: texts can be edited by clicking them on the canvas, article text
 * in a rich text editor, images and links in the panel.
 */
class PagePort_Section_Widget extends \Elementor\Widget_Base {

	public function get_name() {
		return 'pageport-section';
	}

	public function get_title() {
		return __( 'Sección PagePort', 'vibe2wp' );
	}

	public function get_icon() {
		return 'eicon-code';
	}

	public function get_categories() {
		return array( 'general' );
	}

	public function get_keywords() {
		return array( 'pageport', 'html', 'import', 'section' );
	}

	public function has_widget_inner_wrapper(): bool {
		return true;
	}

	protected function register_controls() {
		$this->start_controls_section(
			'section_fields',
			array( 'label' => __( 'Contenido de la sección', 'vibe2wp' ) )
		);

		$this->add_control(
			'pp_help',
			array(
				'type'            => \Elementor\Controls_Manager::RAW_HTML,
				'raw'             => __( 'Haz clic en cualquier texto de la página para cambiarlo ahí mismo. Aquí abajo están todos los textos, el texto de los artículos, las imágenes y los enlaces de esta sección.', 'vibe2wp' ),
				'content_classes' => 'elementor-descriptor',
			)
		);

		$repeater = new \Elementor\Repeater();
		foreach ( array( 'kind', 'fid', 'label', 'orig', 'role' ) as $hidden ) {
			$repeater->add_control( $hidden, array( 'type' => \Elementor\Controls_Manager::HIDDEN ) );
		}
		$repeater->add_control(
			'text',
			array(
				'label'       => __( 'Texto', 'vibe2wp' ),
				'type'        => \Elementor\Controls_Manager::TEXTAREA,
				'rows'        => 3,
				'label_block' => true,
				'condition'   => array( 'kind' => 'text' ),
			)
		);
		$repeater->add_control(
			'rich',
			array(
				'label'     => __( 'Texto del artículo', 'vibe2wp' ),
				'type'      => \Elementor\Controls_Manager::WYSIWYG,
				'condition' => array( 'kind' => 'rich' ),
			)
		);
		$repeater->add_control(
			'image',
			array(
				'label'     => __( 'Imagen', 'vibe2wp' ),
				'type'      => \Elementor\Controls_Manager::MEDIA,
				'condition' => array( 'kind' => 'image' ),
			)
		);
		$repeater->add_control(
			'link',
			array(
				'label'       => __( 'Dirección del enlace', 'vibe2wp' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'label_block' => true,
				'placeholder' => 'https://',
				'condition'   => array( 'kind' => 'link' ),
			)
		);

		$this->add_control(
			'fields',
			array(
				'type'          => \Elementor\Controls_Manager::REPEATER,
				'fields'        => $repeater->get_controls(),
				'title_field'   => '{{{ "text" === kind ? ( role || label ) + ": " + _.escape( ( text || "" ).replace( /<[^>]*>/g, "" ).substring( 0, 60 ) ) : _.escape( label ) }}}',
				'prevent_empty' => false,
				'item_actions'  => array(
					'add'       => false,
					'duplicate' => false,
					'remove'    => false,
					'sort'      => false,
				),
			)
		);
		$this->end_controls_section();

		$this->start_controls_section(
			'section_html',
			array(
				'label' => __( 'HTML (avanzado)', 'vibe2wp' ),
				'tab'   => \Elementor\Controls_Manager::TAB_ADVANCED,
			)
		);
		$this->add_control(
			'html',
			array(
				'type'        => \Elementor\Controls_Manager::CODE,
				'language'    => 'html',
				'rows'        => 20,
				'description' => __( 'Código original de la sección. Si lo cambias, los campos que ya no coincidan dejan de aplicarse.', 'vibe2wp' ),
			)
		);
		$this->end_controls_section();
	}

	private static function editing() {
		$plugin = \Elementor\Plugin::$instance;
		return ( $plugin->editor && $plugin->editor->is_edit_mode() ) || ( $plugin->preview && $plugin->preview->is_preview_mode() );
	}

	protected function render() {
		$settings = $this->get_settings_for_display();
		$wrap     = array();
		if ( self::editing() ) {
			$items = isset( $settings['fields'] ) && is_array( $settings['fields'] ) ? $settings['fields'] : array();
			foreach ( $items as $index => $item ) {
				if ( ! empty( $item['fid'] ) && isset( $item['kind'] ) && 'text' === $item['kind'] && isset( $item['text'] ) ) {
					$key = $this->get_repeater_setting_key( 'text', 'fields', $index );
					$this->add_inline_editing_attributes( $key, 'none' );
					$wrap[ $item['fid'] ] = $this->get_render_attribute_string( $key );
				}
			}
		}
		// Section markup comes from the imported page; only the values edited in the panel change, and those are escaped or filtered in apply().
		echo self::markup( $settings, $wrap ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/** The section's HTML with the values edited in the panel. Also used to serve visitors without Elementor's wrappers. */
	public static function markup( $settings, $wrap = array() ) {
		$values = array();
		$expect = array();
		$items  = isset( $settings['fields'] ) && is_array( $settings['fields'] ) ? $settings['fields'] : array();
		foreach ( $items as $item ) {
			if ( empty( $item['fid'] ) || empty( $item['kind'] ) ) {
				continue;
			}
			$fid = $item['fid'];
			if ( 'text' === $item['kind'] && isset( $item['text'] ) ) {
				$values[ $fid ] = $item['text'];
				$expect[ $fid ] = isset( $item['orig'] ) ? $item['orig'] : '';
			} elseif ( 'rich' === $item['kind'] && isset( $item['rich'] ) ) {
				$values[ $fid ] = $item['rich'];
				$expect[ $fid ] = isset( $item['orig'] ) ? $item['orig'] : '';
			} elseif ( 'image' === $item['kind'] && ! empty( $item['image']['url'] ) ) {
				$values[ $fid ] = $item['image']['url'];
			} elseif ( 'link' === $item['kind'] && isset( $item['link'] ) ) {
				$values[ $fid ] = $item['link'];
			}
		}
		return PagePort_Fields::apply( isset( $settings['html'] ) ? $settings['html'] : '', $values, $expect, $wrap );
	}
}
