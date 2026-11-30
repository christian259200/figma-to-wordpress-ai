<?php
/**
 * Turns a Figma node tree (REST API JSON) into Elementor data made of native elements:
 * flexbox containers, Heading, Text Editor, Image, Button and Divider widgets.
 *
 * Two passes over the same deterministic classification: assets() lists the image fills and the
 * nodes Figma has to render as PNG (icons, logos, vector art), convert() builds the elements once
 * those assets are in the media library.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PagePort_Figma_Converter {

	const VECTOR_TYPES = array( 'VECTOR', 'BOOLEAN_OPERATION', 'STAR', 'POLYGON', 'REGULAR_POLYGON' );
	const FRAME_TYPES  = array( 'FRAME', 'GROUP', 'COMPONENT', 'COMPONENT_SET', 'INSTANCE', 'SECTION' );
	const MAX_NODES    = 5000;

	private $root;
	private $fills   = array();
	private $renders = array();
	private $stats   = array(
		'container'   => 0,
		'heading'     => 0,
		'text-editor' => 0,
		'image'       => 0,
		'button'      => 0,
		'divider'     => 0,
	);
	private $missing   = 0;
	private $nodes     = 0;
	private $max_font  = 0;
	private $h1_done   = false;
	private $page_bg   = '';
	private $collect   = false;
	private $collected = array(
		'fills'   => array(),
		'renders' => array(),
	);

	public function __construct( array $root ) {
		$this->root     = $root;
		$this->max_font = $this->largest_font( $root );
	}

	/**
	 * @return array{fills:string[],renders:string[]} Figma image refs and node ids the page needs.
	 */
	public function assets() {
		$this->collect = true;
		$this->build_document();
		$this->collect = false;
		return array(
			'fills'   => array_values( array_unique( $this->collected['fills'] ) ),
			'renders' => array_values( array_unique( $this->collected['renders'] ) ),
		);
	}

	/**
	 * @param array $fills   Image ref => array{id:int,url:string}.
	 * @param array $renders Node id => array{id:int,url:string}.
	 * @return array{elements:array,settings:array}
	 */
	public function convert( array $fills, array $renders ) {
		$this->fills   = $fills;
		$this->renders = $renders;
		$this->h1_done = false;
		$this->nodes   = 0;
		foreach ( $this->stats as $k => $v ) {
			$this->stats[ $k ] = 0;
		}
		$this->missing = 0;
		$elements      = $this->build_document();
		$settings      = array();
		if ( '' !== $this->page_bg ) {
			$settings['background_background'] = 'classic';
			$settings['background_color']      = $this->page_bg;
		}
		return array(
			'elements' => $elements,
			'settings' => $settings,
		);
	}

	public function stats() {
		return $this->stats + array( 'missing' => $this->missing );
	}

	/* ---------- Document ---------- */

	private function build_document() {
		$root = $this->root;
		$this->page_bg = '';
		$solid         = $this->top_solid( isset( $root['fills'] ) ? $root['fills'] : array(), 1 );
		if ( $solid && ! $this->image_paint( $root ) ) {
			$this->page_bg = $solid;
		}

		$kids = $this->visible_kids( $root );
		if ( ! $kids ) {
			return array();
		}
		$box    = $this->bbox( $root );
		$layout = isset( $root['layoutMode'] ) ? $root['layoutMode'] : 'NONE';
		$stack  = $this->root_is_stack( $root, $kids, $layout );

		if ( ! $stack ) {
			$el = $this->container( $root, $this->ctx( null, 'column', $box['width'], false ), true );
			return $el ? array( $el ) : array();
		}

		$out = array();
		if ( 'VERTICAL' === $layout ) {
			$gap = $this->num( $root, 'itemSpacing' );
			foreach ( $kids as $i => $kid ) {
				$el = $this->top_level( $kid, $root );
				if ( $el ) {
					if ( $i > 0 && $gap > 0 ) {
						$this->set_margin_top( $el, $gap );
					}
					$out[] = $el;
				}
			}
			return $out;
		}

		$prev = null;
		foreach ( $this->rows( $kids ) as $row ) {
			$kid = $row['items'][0];
			$el  = $this->top_level( $kid, $root );
			if ( ! $el ) {
				continue;
			}
			$top = $this->bbox( $kid )['y'];
			$gap = null === $prev ? $top - $box['y'] : $top - $prev;
			if ( $gap > 1 ) {
				$this->set_margin_top( $el, $gap );
			}
			$prev  = $row['bottom'];
			$out[] = $el;
		}
		return $out;
	}

	/** A page is a vertical stack of full-width sections when every block spans the root and none sit side by side. */
	private function root_is_stack( $root, $kids, $layout ) {
		$box = $this->bbox( $root );
		if ( 'VERTICAL' === $layout ) {
			return $this->num( $root, 'paddingLeft' ) <= 1 && $this->num( $root, 'paddingRight' ) <= 1;
		}
		if ( 'NONE' !== $layout ) {
			return false;
		}
		foreach ( $this->rows( $kids ) as $row ) {
			if ( count( $row['items'] ) > 1 ) {
				return false;
			}
			$b = $this->bbox( $row['items'][0] );
			if ( $b['width'] < 0.98 * $box['width'] ) {
				return false;
			}
		}
		return true;
	}

	/** Builds a section of the page: top-level containers stretch to the viewport and keep their content width. */
	private function top_level( $node, $root ) {
		$box  = $this->bbox( $root );
		$ctx  = $this->ctx( $root, 'column', $box['width'], true );
		$kind = $this->kind( $node );
		if ( 'container' === $kind || 'box' === $kind ) {
			return $this->container( $node, $ctx, true );
		}
		$el = $this->element( $node, $ctx );
		if ( ! $el ) {
			return null;
		}
		$this->stats['container']++;
		$s = array(
			'content_width'  => 'full',
			'flex_direction' => 'column',
			'flex_gap'       => $this->gaps( 0, 0 ),
			'padding'        => $this->dims( array( 0, 0, 0, 0 ) ),
		);
		return $this->wrap( array( $el ), $s, false, (string) $node['name'] );
	}

	/* ---------- Classification ---------- */

	private function kind( $node, $is_root = false ) {
		if ( isset( $node['visible'] ) && false === $node['visible'] ) {
			return 'skip';
		}
		$type = isset( $node['type'] ) ? $node['type'] : '';
		if ( 'TEXT' === $type ) {
			return 'text';
		}
		if ( ! $is_root && ! empty( $node['exportSettings'] ) ) {
			return 'render';
		}
		if ( in_array( $type, self::VECTOR_TYPES, true ) ) {
			return 'render';
		}
		if ( 'LINE' === $type ) {
			return 'divider';
		}
		if ( 'RECTANGLE' === $type || 'ELLIPSE' === $type ) {
			if ( $this->image_paint( $node ) ) {
				return 'image';
			}
			$b = $this->bbox( $node );
			if ( 'RECTANGLE' === $type && $b['height'] <= 3 && $b['width'] >= 16 ) {
				return 'divider';
			}
			return 'box';
		}
		if ( in_array( $type, self::FRAME_TYPES, true ) ) {
			if ( ! $this->visible_kids( $node ) ) {
				return $this->image_paint( $node ) ? 'image' : 'box';
			}
			if ( ! $is_root && $this->is_vector_art( $node ) ) {
				return 'render';
			}
			if ( ! $is_root && $this->is_button( $node ) ) {
				return 'button';
			}
			return 'container';
		}
		return 'skip';
	}

	/** Icons, logos and illustrations: groups made only of shapes, or masked groups without text. */
	private function is_vector_art( $node ) {
		$has_vector = false;
		$has_mask   = false;
		$walk       = function ( $n ) use ( &$walk, &$has_vector, &$has_mask ) {
			foreach ( $this->visible_kids( $n ) as $kid ) {
				$type = isset( $kid['type'] ) ? $kid['type'] : '';
				if ( 'TEXT' === $type ) {
					return false;
				}
				if ( ! empty( $kid['isMask'] ) ) {
					$has_mask = true;
				}
				if ( in_array( $type, self::VECTOR_TYPES, true ) || 'LINE' === $type ) {
					$has_vector = true;
				} elseif ( in_array( $type, array( 'RECTANGLE', 'ELLIPSE' ), true ) ) {
					if ( $this->image_paint( $kid ) && ! $has_mask ) {
						return false;
					}
				} elseif ( in_array( $type, self::FRAME_TYPES, true ) ) {
					if ( false === $walk( $kid ) ) {
						return false;
					}
				} else {
					return false;
				}
			}
			return true;
		};
		return false !== $walk( $node ) && ( $has_vector || $has_mask );
	}

	private function is_button( $node ) {
		$name = isset( $node['name'] ) ? (string) $node['name'] : '';
		if ( preg_match( '~\b(tag|badge|chip|pill|label|etiqueta)\b~iu', $name ) ) {
			return false;
		}
		$texts = $this->descendants( $node, 'TEXT' );
		if ( 1 !== count( $texts ) ) {
			return false;
		}
		$b = $this->bbox( $node );
		if ( $b['height'] > 96 || $b['width'] > 480 ) {
			return false;
		}
		$label = trim( isset( $texts[0]['characters'] ) ? (string) $texts[0]['characters'] : '' );
		if ( '' === $label || false !== strpos( $label, "\n" ) || mb_strlen( $label ) > 40 ) {
			return false;
		}
		if ( preg_match( '~\b(button|btn|cta|bot[oó]n)\b~iu', $name ) ) {
			return true;
		}
		$painted = $this->top_paint( isset( $node['fills'] ) ? $node['fills'] : array() ) || $this->top_paint( isset( $node['strokes'] ) ? $node['strokes'] : array() );
		$padded  = isset( $node['layoutMode'] ) && 'NONE' !== $node['layoutMode'];
		return $painted && $padded && count( $this->descendants( $node ) ) <= 4;
	}

	/* ---------- Elements ---------- */

	private function element( $node, $ctx ) {
		if ( ++$this->nodes > self::MAX_NODES ) {
			return null;
		}
		switch ( $this->kind( $node ) ) {
			case 'text':
				return $this->text( $node, $ctx );
			case 'button':
				return $this->button( $node, $ctx );
			case 'image':
				return $this->image( $node, $ctx, $this->fill_asset( $node ) );
			case 'render':
				return $this->image( $node, $ctx, $this->render_asset( $node ) );
			case 'divider':
				return $this->divider( $node, $ctx );
			case 'box':
			case 'container':
				return $this->container( $node, $ctx, false );
		}
		return null;
	}

	private function ctx( $parent, $axis, $content_w, $auto, $extra = array() ) {
		return array_merge(
			array(
				'parent'    => $parent,
				'axis'      => $axis,
				'content_w' => max( 1, (float) $content_w ),
				'auto'      => $auto,
				'left'      => $parent ? $this->bbox( $parent )['x'] : 0,
				'stack'     => true,
			),
			$extra
		);
	}

	private function container( $node, $ctx, $top ) {
		$b      = $this->bbox( $node );
		$kids   = $this->visible_kids( $node );
		$layout = isset( $node['layoutMode'] ) ? $node['layoutMode'] : 'NONE';
		if ( 'GRID' === $layout ) {
			$layout = 'NONE';
		}
		$s = array( 'content_width' => 'full' );

		$fills = isset( $node['fills'] ) ? $node['fills'] : array();
		if ( 'NONE' === $layout && $kids ) {
			list( $bg, $kids ) = $this->split_background( $node, $kids );
			if ( $bg ) {
				$fills = array_merge( $fills, isset( $bg['fills'] ) ? $bg['fills'] : array() );
				if ( ! $this->radius( $node ) && $this->radius( $bg ) ) {
					$node['cornerRadius']         = isset( $bg['cornerRadius'] ) ? $bg['cornerRadius'] : 0;
					$node['rectangleCornerRadii'] = isset( $bg['rectangleCornerRadii'] ) ? $bg['rectangleCornerRadii'] : null;
				}
			}
		}
		$this->background( $s, $fills, 'background', $node );
		$this->decorate( $s, $node, '' );

		$children = array();
		if ( 'HORIZONTAL' === $layout || 'VERTICAL' === $layout ) {
			$row  = 'HORIZONTAL' === $layout;
			$pad  = array(
				'top'    => $this->num( $node, 'paddingTop' ),
				'right'  => $this->num( $node, 'paddingRight' ),
				'bottom' => $this->num( $node, 'paddingBottom' ),
				'left'   => $this->num( $node, 'paddingLeft' ),
			);
			$gap  = $this->num( $node, 'itemSpacing' );
			$cgap = isset( $node['counterAxisSpacing'] ) ? (float) $node['counterAxisSpacing'] : $gap;
			$s['flex_direction'] = $row ? 'row' : 'column';
			$s['flex_justify_content'] = $this->map( isset( $node['primaryAxisAlignItems'] ) ? $node['primaryAxisAlignItems'] : 'MIN', array( 'MIN' => 'flex-start', 'CENTER' => 'center', 'MAX' => 'flex-end', 'SPACE_BETWEEN' => 'space-between' ) );
			$s['flex_align_items'] = $this->map( isset( $node['counterAxisAlignItems'] ) ? $node['counterAxisAlignItems'] : 'MIN', array( 'MIN' => 'flex-start', 'CENTER' => 'center', 'MAX' => 'flex-end', 'BASELINE' => 'flex-start' ) );
			$s['flex_wrap'] = ( isset( $node['layoutWrap'] ) && 'WRAP' === $node['layoutWrap'] ) ? 'wrap' : 'nowrap';
			$s['flex_gap']  = $this->gaps( $row ? $gap : $cgap, $row ? $cgap : $gap, 'SPACE_BETWEEN' === $s['flex_justify_content'] );
			$content_w      = $b['width'] - $pad['left'] - $pad['right'];
			$flow           = array();
			foreach ( $kids as $kid ) {
				if ( isset( $kid['layoutPositioning'] ) && 'ABSOLUTE' === $kid['layoutPositioning'] ) {
					continue;
				}
				$flow[] = $kid;
			}
			$widths = array();
			foreach ( $flow as $kid ) {
				$widths[] = $this->bbox( $kid )['width'];
			}
			$stack = $row && $this->stacks_on_mobile( $widths, $content_w );
			$cctx  = $this->ctx( $node, $row ? 'row' : 'column', $content_w, true, array( 'stack' => $stack ) );
			foreach ( $flow as $kid ) {
				$el = $this->element( $kid, $cctx );
				if ( $el ) {
					$children[] = $el;
				}
			}
			foreach ( $kids as $kid ) {
				if ( isset( $kid['layoutPositioning'] ) && 'ABSOLUTE' === $kid['layoutPositioning'] ) {
					$el = $this->absolute( $kid, $node );
					if ( $el ) {
						$children[] = $el;
					}
				}
			}
			if ( $row ) {
				$this->mobile_row( $s, $stack, $gap );
			}
			$sizing_v = $this->sizing( $node, 'vertical', null );
			if ( 'FIXED' === $sizing_v && ( ! $row || $top ) ) {
				$s['min_height'] = $this->px( $b['height'] );
			}
		} else {
			$pad = $this->inferred_padding( $b, $kids );
			// Empty space beside left-aligned content is not padding: keep the sides even so text gets room on smaller screens.
			$side          = min( $pad['left'], $pad['right'] );
			$pad['left']   = $side;
			$pad['right']  = $side;
			$children      = $this->inferred_children( $node, $kids, $pad );
			$s['flex_direction'] = 'column';
			$s['flex_gap']       = $this->gaps( 0, 0 );
			if ( ! $kids ) {
				$s['min_height'] = $this->px( $b['height'] );
			}
		}

		$this->padding( $s, $pad, 'padding', $top );
		if ( $top ) {
			$this->top_width( $s, $b, $pad );
		} elseif ( $ctx['parent'] ) {
			$this->child_size( $s, $node, $ctx, 'container' );
		}
		$this->stats['container']++;
		return $this->wrap( $children, $s, ! $top, (string) $node['name'] );
	}

	private function wrap( $children, $settings, $inner, $title ) {
		if ( '' !== $title ) {
			$settings['_title'] = sanitize_text_field( $title );
		}
		return array(
			'id'       => $this->id(),
			'elType'   => 'container',
			'isInner'  => (bool) $inner,
			'settings' => $settings,
			'elements' => $children,
		);
	}

	private function widget( $type, $settings, $node ) {
		$this->stats[ $type ]++;
		$settings['_title'] = sanitize_text_field( (string) $node['name'] );
		return array(
			'id'         => $this->id(),
			'elType'     => 'widget',
			'widgetType' => $type,
			'settings'   => $settings,
			'elements'   => array(),
		);
	}

	private function text( $node, $ctx ) {
		$chars = isset( $node['characters'] ) ? (string) $node['characters'] : '';
		if ( '' === trim( $chars ) ) {
			return null;
		}
		$style   = isset( $node['style'] ) ? $node['style'] : array();
		$size    = isset( $style['fontSize'] ) ? (float) $style['fontSize'] : 16;
		$weight  = isset( $style['fontWeight'] ) ? (int) $style['fontWeight'] : 400;
		$opacity = $this->opacity( $node );
		$color   = $this->top_solid( isset( $node['fills'] ) ? $node['fills'] : array(), $opacity );
		$align   = $this->map( isset( $style['textAlignHorizontal'] ) ? $style['textAlignHorizontal'] : 'LEFT', array( 'LEFT' => 'start', 'CENTER' => 'center', 'RIGHT' => 'end', 'JUSTIFIED' => 'justify' ) );
		$link    = $this->link( $style );
		$single  = false === strpos( trim( $chars ), "\n" );
		$len     = mb_strlen( trim( $chars ) );
		$heading = ! $this->has_lists( $node ) && (
			( $size >= 28 && $len <= 200 )
			|| ( $size >= 20 && ( $weight >= 500 || $len <= 60 ) )
			|| ( $weight >= 600 && $single && $len <= 60 )
		);

		if ( $heading ) {
			$s = array(
				'title'       => nl2br( $this->esc_text( trim( $chars ) ), false ),
				'header_size' => $this->heading_tag( $size ),
				'align'       => $align,
			);
			if ( $color ) {
				$s['title_color'] = $color;
			}
			if ( $link ) {
				$s['link'] = $this->link_setting( $link );
			}
			$s += $this->typography( $style, 'typography' );
			$type = 'heading';
		} else {
			$s = array(
				'editor' => $this->rich_text( $node, $style ),
				'align'  => $align,
			);
			if ( $color ) {
				$s['text_color'] = $color;
				$s['link_color'] = $color;
			}
			$s['paragraph_spacing'] = $this->px( isset( $style['paragraphSpacing'] ) ? $style['paragraphSpacing'] : 0 );
			$s                     += $this->typography( $style, 'typography' );
			$type                   = 'text-editor';
		}
		$hug = isset( $node['style']['textAutoResize'] ) ? $node['style']['textAutoResize'] : ( isset( $node['textAutoResize'] ) ? $node['textAutoResize'] : '' );
		$this->child_size( $s, $node, $ctx, 'WIDTH_AND_HEIGHT' === $hug ? 'hug' : 'widget' );
		return $this->widget( $type, $s, $node );
	}

	private function heading_tag( $size ) {
		if ( ! $this->h1_done && $size >= 28 && $size >= $this->max_font - 0.5 ) {
			$this->h1_done = true;
			return 'h1';
		}
		if ( $size >= 32 ) {
			return 'h2';
		}
		if ( $size >= 24 ) {
			return 'h3';
		}
		if ( $size >= 20 ) {
			return 'h4';
		}
		return 'p';
	}

	private function button( $node, $ctx ) {
		$texts = $this->descendants( $node, 'TEXT' );
		$label = $texts[0];
		$style = isset( $label['style'] ) ? $label['style'] : array();
		$b     = $this->bbox( $node );
		$lb    = $this->bbox( $label );
		$link  = $this->link( $style );

		$s = array(
			'text' => $this->esc_text( trim( (string) $label['characters'] ) ),
			'link' => $this->link_setting( $link ? $link : '#' ),
			'size' => 'sm',
		);
		$color = $this->top_solid( isset( $label['fills'] ) ? $label['fills'] : array(), $this->opacity( $label ) );
		if ( $color ) {
			$s['button_text_color'] = $color;
		}
		$s += $this->typography( $style, 'typography' );

		$fills = isset( $node['fills'] ) ? $node['fills'] : array();
		if ( ! $this->background( $s, $fills, 'background', $node ) ) {
			$s['background_background'] = 'classic';
			$s['background_color']      = 'rgba(0,0,0,0)';
		}
		$this->border( $s, $node, 'border' );
		$radius = $this->radius( $node );
		if ( $radius ) {
			$s['border_radius'] = $this->dims( $radius );
		}
		$auto = isset( $node['layoutMode'] ) && 'NONE' !== $node['layoutMode'];
		$pad  = $auto
			? array( $this->num( $node, 'paddingTop' ), $this->num( $node, 'paddingRight' ), $this->num( $node, 'paddingBottom' ), $this->num( $node, 'paddingLeft' ) )
			: array( $lb['y'] - $b['y'], $b['x'] + $b['width'] - $lb['x'] - $lb['width'], $b['y'] + $b['height'] - $lb['y'] - $lb['height'], $lb['x'] - $b['x'] );
		if ( isset( $s['border_width'] ) && 'OUTSIDE' !== ( isset( $node['strokeAlign'] ) ? $node['strokeAlign'] : 'INSIDE' ) ) {
			// Figma draws inner strokes over the padding; CSS borders add to it.
			$w   = $s['border_width'];
			$pad = array( $pad[0] - $w['top'], $pad[1] - $w['right'], $pad[2] - $w['bottom'], $pad[3] - $w['left'] );
		}
		$s['text_padding'] = $this->dims( array_map( array( $this, 'clamp0' ), $pad ) );
		$shadow            = $this->shadow( $node );
		if ( $shadow ) {
			$s['button_box_shadow_box_shadow_type'] = 'yes';
			$s['button_box_shadow_box_shadow']      = $shadow;
		}

		$sizing = $this->sizing( $node, 'horizontal', $ctx );
		if ( 'HUG' !== $sizing ) {
			$s['align'] = 'justify';
		}
		$this->child_size( $s, $node, $ctx, 'HUG' === $sizing ? 'hug' : 'widget' );
		return $this->widget( 'button', $s, $node );
	}

	private function image( $node, $ctx, $asset ) {
		if ( $this->collect ) {
			return null;
		}
		if ( ! $asset ) {
			$this->missing++;
			return null;
		}
		$b = $this->bbox( $node );
		$s = array(
			'image'      => array(
				'id'  => (int) $asset['id'],
				'url' => (string) $asset['url'],
			),
			'image_size' => 'full',
		);
		if ( 'ELLIPSE' === $node['type'] ) {
			$s['image_border_radius'] = array(
				'unit'     => '%',
				'top'      => '50',
				'right'    => '50',
				'bottom'   => '50',
				'left'     => '50',
				'isLinked' => true,
			);
		} elseif ( $this->radius( $node ) ) {
			$s['image_border_radius'] = $this->dims( $this->radius( $node ) );
		}
		$paint = $this->image_paint( $node );
		if ( $paint && in_array( isset( $paint['scaleMode'] ) ? $paint['scaleMode'] : 'FILL', array( 'FILL', 'CROP' ), true ) ) {
			$s['height']     = $this->px( $b['height'] );
			$s['object-fit'] = 'cover';
		} elseif ( $paint && isset( $paint['scaleMode'] ) && 'FIT' === $paint['scaleMode'] ) {
			$s['height']     = $this->px( $b['height'] );
			$s['object-fit'] = 'contain';
		}
		$this->border( $s, $node, 'image_border' );
		$shadow = $this->shadow( $node );
		if ( $shadow ) {
			$s['image_box_shadow_box_shadow_type'] = 'yes';
			$s['image_box_shadow_box_shadow']      = $shadow;
		}

		$sizing = $this->sizing( $node, 'horizontal', $ctx );
		if ( 'row' === $ctx['axis'] ) {
			$s['width'] = array(
				'unit' => '%',
				'size' => 100,
			);
			$this->child_size( $s, $node, $ctx, 'image' );
		} else {
			if ( 'FILL' === $sizing || $b['width'] >= 0.98 * $ctx['content_w'] ) {
				$s['width'] = array(
					'unit' => '%',
					'size' => 100,
				);
			} else {
				$s['width'] = $b['width'] > 0.5 * $ctx['content_w'] ? $this->pct( $b['width'], $ctx['content_w'] ) : $this->px( $b['width'] );
				$s['space'] = array(
					'unit' => '%',
					'size' => 100,
				);
				$s['align'] = $this->position_in( $node, $ctx, array( 'start', 'center', 'end' ) );
			}
			$this->child_size( $s, $node, $ctx, 'image' );
		}
		return $this->widget( 'image', $s, $node );
	}

	private function divider( $node, $ctx ) {
		$b      = $this->bbox( $node );
		$weight = 'LINE' === $node['type'] ? ( isset( $node['strokeWeight'] ) ? (float) $node['strokeWeight'] : 1 ) : max( 1, $b['height'] );
		$paints = 'LINE' === $node['type'] ? ( isset( $node['strokes'] ) ? $node['strokes'] : array() ) : ( isset( $node['fills'] ) ? $node['fills'] : array() );
		$s      = array(
			'style'  => 'solid',
			'weight' => $this->px( $weight ),
			'gap'    => $this->px( 0 ),
			'width'  => $b['width'] >= 0.98 * $ctx['content_w'] ? array(
				'unit' => '%',
				'size' => 100,
			) : $this->pct( $b['width'], $ctx['content_w'] ),
			'align'  => 'row' === $ctx['axis'] ? 'left' : $this->position_in( $node, $ctx, array( 'left', 'center', 'right' ) ),
		);
		$color  = $this->top_solid( $paints, $this->opacity( $node ) );
		if ( $color ) {
			$s['color'] = $color;
		}
		$this->child_size( $s, $node, $ctx, 'row' === $ctx['axis'] ? 'widget' : 'divider' );
		return $this->widget( 'divider', $s, $node );
	}

	/** Children of a layer pinned with "Absolute position" inside an auto-layout frame. */
	private function absolute( $node, $parent ) {
		$pb  = $this->bbox( $parent );
		$b   = $this->bbox( $node );
		$ctx = $this->ctx( $parent, 'column', $pb['width'], true );
		$el  = $this->element( $node, $ctx );
		if ( ! $el ) {
			return null;
		}
		$is_widget = 'widget' === $el['elType'];
		$s         = &$el['settings'];
		$left      = $b['x'] - $pb['x'];
		$right     = $pb['x'] + $pb['width'] - $b['x'] - $b['width'];
		$top       = $b['y'] - $pb['y'];
		$bottom    = $pb['y'] + $pb['height'] - $b['y'] - $b['height'];
		// Pinned to the nearest edges, so a badge in a corner stays there when the parent gets narrower.
		$s[ $is_widget ? '_position' : 'position' ] = 'absolute';
		$s['_offset_orientation_h']                 = $right < $left ? 'end' : 'start';
		$s[ $right < $left ? '_offset_x_end' : '_offset_x' ] = $this->px( min( $left, $right ) );
		$s['_offset_orientation_v']                 = $bottom < $top ? 'end' : 'start';
		$s[ $bottom < $top ? '_offset_y_end' : '_offset_y' ] = $this->px( min( $top, $bottom ) );
		unset( $s['_margin'], $s['margin'], $s['_flex_align_self'] );
		if ( $is_widget ) {
			$s['_element_width']        = 'initial';
			$s['_element_custom_width'] = $this->px( $b['width'] );
		} else {
			$s['width']        = $this->px( $b['width'] );
			$s['width_mobile'] = $this->px( $b['width'] );
		}
		return $el;
	}

	/* ---------- Layout inference for frames without auto layout ---------- */

	/** The bottom-most rectangle covering the frame is its background, not content. */
	private function split_background( $node, $kids ) {
		$first = $kids[0];
		$type  = isset( $first['type'] ) ? $first['type'] : '';
		if ( count( $kids ) < 2 || ! in_array( $type, array( 'RECTANGLE', 'FRAME' ), true ) || ( 'FRAME' === $type && $this->visible_kids( $first ) ) ) {
			return array( null, $kids );
		}
		$b  = $this->bbox( $node );
		$fb = $this->bbox( $first );
		$x1 = max( $b['x'], $fb['x'] );
		$y1 = max( $b['y'], $fb['y'] );
		$x2 = min( $b['x'] + $b['width'], $fb['x'] + $fb['width'] );
		$y2 = min( $b['y'] + $b['height'], $fb['y'] + $fb['height'] );
		$area = max( 0, $x2 - $x1 ) * max( 0, $y2 - $y1 );
		if ( $b['width'] * $b['height'] <= 0 || $area < 0.9 * $b['width'] * $b['height'] ) {
			return array( null, $kids );
		}
		$first['fills'] = isset( $first['fills'] ) ? $first['fills'] : array();
		$opacity        = $this->opacity( $first );
		if ( $opacity < 1 ) {
			foreach ( $first['fills'] as $k => $paint ) {
				$first['fills'][ $k ]['opacity'] = ( isset( $paint['opacity'] ) ? (float) $paint['opacity'] : 1 ) * $opacity;
			}
		}
		return array( $first, array_slice( $kids, 1 ) );
	}

	private function inferred_padding( $b, $kids ) {
		if ( ! $kids ) {
			return array(
				'top'    => 0,
				'right'  => 0,
				'bottom' => 0,
				'left'   => 0,
			);
		}
		$l = INF;
		$t = INF;
		$r = -INF;
		$d = -INF;
		foreach ( $kids as $kid ) {
			$k = $this->bbox( $kid );
			$l = min( $l, $k['x'] );
			$t = min( $t, $k['y'] );
			$r = max( $r, $k['x'] + $k['width'] );
			$d = max( $d, $k['y'] + $k['height'] );
		}
		return array(
			'top'    => $this->clamp0( $t - $b['y'] ),
			'right'  => $this->clamp0( $b['x'] + $b['width'] - $r ),
			'bottom' => $this->clamp0( $b['y'] + $b['height'] - $d ),
			'left'   => $this->clamp0( $l - $b['x'] ),
		);
	}

	/** Groups children into rows by vertical overlap, top to bottom. */
	private function rows( $kids ) {
		usort(
			$kids,
			function ( $a, $b ) {
				$ba = $this->bbox( $a );
				$bb = $this->bbox( $b );
				return $ba['y'] === $bb['y'] ? $ba['x'] <=> $bb['x'] : $ba['y'] <=> $bb['y'];
			}
		);
		$rows = array();
		foreach ( $kids as $kid ) {
			$k    = $this->bbox( $kid );
			$last = count( $rows ) - 1;
			if ( $last >= 0 && $k['y'] < $rows[ $last ]['bottom'] - 1 ) {
				$rows[ $last ]['items'][] = $kid;
				$rows[ $last ]['bottom']  = max( $rows[ $last ]['bottom'], $k['y'] + $k['height'] );
				continue;
			}
			$rows[] = array(
				'top'    => $k['y'],
				'bottom' => $k['y'] + $k['height'],
				'items'  => array( $kid ),
			);
		}
		foreach ( $rows as $i => $row ) {
			usort(
				$rows[ $i ]['items'],
				function ( $a, $b ) {
					return $this->bbox( $a )['x'] <=> $this->bbox( $b )['x'];
				}
			);
		}
		return $rows;
	}

	private function inferred_children( $node, $kids, $pad ) {
		$b    = $this->bbox( $node );
		$late = array();
		$out  = $this->stack( $node, $kids, $b['x'] + $pad['left'], $b['width'] - $pad['left'] - $pad['right'], $b['y'] + $pad['top'], $late, 0 );
		foreach ( $late as $item ) {
			$el = $this->absolute( $item, $node );
			if ( $el ) {
				$out[] = $el;
			}
		}
		return $out;
	}

	/** Vertical flow of rows; each row splits into columns, and columns with several layers stack again. */
	private function stack( $node, $items, $left, $width, $top, &$late, $depth ) {
		$out  = array();
		$prev = $top;
		foreach ( $this->rows( $items ) as $row ) {
			$gap  = $row['top'] - $prev;
			$prev = $row['bottom'];
			$el   = $this->row_element( $node, $row['items'], $left, $width, $late, $depth );
			if ( $el ) {
				if ( $gap > 1 ) {
					$this->set_margin_top( $el, $gap );
				}
				$out[] = $el;
			}
		}
		return $out;
	}

	private function row_element( $node, $items, $left, $width, &$late, $depth ) {
		$ctx = $this->ctx( $node, 'column', $width, false, array( 'left' => $left ) );
		if ( 1 === count( $items ) ) {
			return $this->element( $items[0], $ctx );
		}
		$cols = $this->columns( $items );
		if ( 1 === count( $cols ) || $depth > 6 ) {
			// Layers on top of each other: the biggest stays in the flow, the others are pinned over it.
			usort(
				$items,
				function ( $a, $b ) {
					$ba = $this->bbox( $a );
					$bb = $this->bbox( $b );
					return $bb['width'] * $bb['height'] <=> $ba['width'] * $ba['height'];
				}
			);
			$main = array_shift( $items );
			foreach ( $items as $item ) {
				$late[] = $item;
			}
			return $this->element( $main, $ctx );
		}
		return $this->inferred_row( $node, $cols, $left, $width, $late, $depth );
	}

	/** Groups the layers of a row into columns by horizontal overlap, left to right. */
	private function columns( $items ) {
		usort(
			$items,
			function ( $a, $b ) {
				return $this->bbox( $a )['x'] <=> $this->bbox( $b )['x'];
			}
		);
		$cols = array();
		foreach ( $items as $item ) {
			$k    = $this->bbox( $item );
			$last = count( $cols ) - 1;
			if ( $last >= 0 && $k['x'] < $cols[ $last ]['right'] - 1 ) {
				$cols[ $last ]['items'][] = $item;
				$cols[ $last ]['right']   = max( $cols[ $last ]['right'], $k['x'] + $k['width'] );
				$cols[ $last ]['top']     = min( $cols[ $last ]['top'], $k['y'] );
				$cols[ $last ]['bottom']  = max( $cols[ $last ]['bottom'], $k['y'] + $k['height'] );
				continue;
			}
			$cols[] = array(
				'left'   => $k['x'],
				'right'  => $k['x'] + $k['width'],
				'top'    => $k['y'],
				'bottom' => $k['y'] + $k['height'],
				'items'  => array( $item ),
			);
		}
		return $cols;
	}

	private function inferred_row( $node, $cols, $left, $content_w, &$late, $depth ) {
		$boxes = array();
		foreach ( $cols as $col ) {
			$boxes[] = array(
				'x'      => $col['left'],
				'y'      => $col['top'],
				'width'  => $col['right'] - $col['left'],
				'height' => $col['bottom'] - $col['top'],
			);
		}
		$gaps = array();
		for ( $i = 1, $n = count( $boxes ); $i < $n; $i++ ) {
			$gaps[] = $this->clamp0( $boxes[ $i ]['x'] - $boxes[ $i - 1 ]['x'] - $boxes[ $i - 1 ]['width'] );
		}
		$gap     = $gaps ? min( $gaps ) : 0;
		$centers = array();
		$tops    = array();
		foreach ( $boxes as $bx ) {
			$centers[] = $bx['y'] + $bx['height'] / 2;
			$tops[]    = $bx['y'];
		}
		$align = ( max( $centers ) - min( $centers ) <= 3 ) ? 'center' : 'flex-start';

		$s     = array(
			'content_width'        => 'full',
			'flex_direction'       => 'row',
			'flex_justify_content' => 'flex-start',
			'flex_align_items'     => $align,
			'flex_wrap'            => 'nowrap',
			'flex_gap'             => $this->gaps( $gap, $gap ),
			'padding'              => $this->dims( array( 0, 0, 0, 0 ) ),
		);
		$stack = $this->stacks_on_mobile( array_column( $boxes, 'width' ), $content_w );
		$ctx   = $this->ctx( $node, 'row', $content_w, false, array( 'stack' => $stack ) );
		$kids  = array();
		foreach ( $cols as $i => $col ) {
			if ( 1 === count( $col['items'] ) ) {
				$el = $this->element( $col['items'][0], $ctx );
			} else {
				$inner = $this->stack( $node, $col['items'], $col['left'], $boxes[ $i ]['width'], $col['top'], $late, $depth + 1 );
				$el    = null;
				if ( $inner ) {
					$pct = $this->pct( $boxes[ $i ]['width'], $content_w );
					$cs  = array(
						'content_width'  => 'full',
						'flex_direction' => 'column',
						'flex_gap'       => $this->gaps( 0, 0 ),
						'padding'        => $this->dims( array( 0, 0, 0, 0 ) ),
						'width'          => $pct,
						'_flex_size'     => 'custom',
						'_flex_grow'     => 0,
						'_flex_shrink'   => 1,
					);
					if ( ! $stack ) {
						$cs['width_mobile'] = $pct;
					}
					$this->stats['container']++;
					$el = $this->wrap( $inner, $cs, true, '' );
				}
			}
			if ( ! $el ) {
				continue;
			}
			$offset = $i > 0 ? $gaps[ $i - 1 ] - $gap : $boxes[0]['x'] - $left;
			if ( $offset > 1 ) {
				$this->set_margin( $el, 'left', $offset );
			}
			if ( 'flex-start' === $align && $boxes[ $i ]['y'] - min( $tops ) > 1 ) {
				$this->set_margin( $el, 'top', $boxes[ $i ]['y'] - min( $tops ) );
			}
			$kids[] = $el;
		}
		if ( ! $kids ) {
			return null;
		}
		$this->mobile_row( $s, $stack, $gap );
		$this->stats['container']++;
		return $this->wrap( $kids, $s, true, '' );
	}

	/* ---------- Sizing ---------- */

	/** FIXED, HUG or FILL along one axis, from the REST fields that the file version provides. */
	private function sizing( $node, $axis, $ctx ) {
		$key = 'horizontal' === $axis ? 'layoutSizingHorizontal' : 'layoutSizingVertical';
		if ( ! empty( $node[ $key ] ) ) {
			return $node[ $key ];
		}
		if ( 'TEXT' === ( isset( $node['type'] ) ? $node['type'] : '' ) ) {
			$auto = isset( $node['style']['textAutoResize'] ) ? $node['style']['textAutoResize'] : '';
			if ( 'WIDTH_AND_HEIGHT' === $auto ) {
				return 'HUG';
			}
		}
		if ( $ctx && $ctx['auto'] ) {
			$main = ( 'row' === $ctx['axis'] ) === ( 'horizontal' === $axis );
			if ( $main && ! empty( $node['layoutGrow'] ) ) {
				return 'FILL';
			}
			if ( ! $main && isset( $node['layoutAlign'] ) && 'STRETCH' === $node['layoutAlign'] ) {
				return 'FILL';
			}
		}
		$own = isset( $node['layoutMode'] ) ? $node['layoutMode'] : 'NONE';
		if ( 'NONE' !== $own ) {
			$primary = ( 'HORIZONTAL' === $own ) === ( 'horizontal' === $axis );
			$mode    = $primary ? ( isset( $node['primaryAxisSizingMode'] ) ? $node['primaryAxisSizingMode'] : 'AUTO' ) : ( isset( $node['counterAxisSizingMode'] ) ? $node['counterAxisSizingMode'] : 'FIXED' );
			if ( 'AUTO' === $mode ) {
				return 'HUG';
			}
		}
		if ( $ctx && 'horizontal' === $axis && $this->bbox( $node )['width'] >= 0.98 * $ctx['content_w'] ) {
			return 'FILL';
		}
		return 'FIXED';
	}

	/**
	 * Width of an element inside its parent. Rows use percentages so they scale with the screen;
	 * on phones, wide rows stack and their children go full width.
	 *
	 * @param string $what container, widget, hug, image or divider.
	 */
	private function child_size( &$s, $node, $ctx, $what ) {
		if ( ! $ctx || ! $ctx['parent'] ) {
			return;
		}
		$b         = $this->bbox( $node );
		$pw        = $ctx['content_w'];
		$sizing    = 'hug' === $what ? 'HUG' : $this->sizing( $node, 'horizontal', $ctx );
		$container = 'container' === $what;

		if ( 'row' === $ctx['axis'] ) {
			$pct = $this->pct( $b['width'], $pw );
			if ( $container ) {
				$s['width']          = $pct;
				$s['_flex_size']     = 'custom';
				$s['_flex_grow']     = 'FILL' === $sizing ? 1 : 0;
				$s['_flex_shrink']   = 1;
				if ( ! $ctx['stack'] ) {
					$s['width_mobile'] = $pct;
				}
				return;
			}
			if ( 'HUG' === $sizing ) {
				$s['_element_width'] = 'auto';
				$s['_flex_size']     = 'none';
			} elseif ( 'FILL' === $sizing ) {
				$s['_flex_size']   = 'custom';
				$s['_flex_grow']   = 1;
				$s['_flex_shrink'] = 1;
			} else {
				$s['_element_width']        = 'initial';
				$s['_element_custom_width'] = $pct;
				$s['_flex_size']            = 'shrink';
			}
			if ( $ctx['stack'] && 'HUG' !== $sizing ) {
				if ( 'image' === $what && $b['width'] <= 320 ) {
					// Logos and icons keep their size when the row stacks.
					$s['_element_width_mobile']        = 'initial';
					$s['_element_custom_width_mobile'] = $this->px( $b['width'] );
				} else {
					$s['_element_width_mobile'] = 'inherit';
				}
			}
			return;
		}

		$full = 'FILL' === $sizing || $b['width'] >= 0.98 * $pw;
		if ( ! $full && 'image' !== $what && 'divider' !== $what ) {
			if ( $container ) {
				$s['width'] = $b['width'] > 0.5 * $pw ? $this->pct( $b['width'], $pw ) : $this->px( $b['width'] );
			} elseif ( 'HUG' === $sizing ) {
				$s['_element_width'] = 'auto';
			} else {
				// Text keeps the design's line length; it goes full width once the screen is narrower than that.
				$full_width                 = array(
					'unit' => '%',
					'size' => 100,
				);
				$s['_element_width']        = 'initial';
				$s['_element_custom_width'] = $this->px( $b['width'] );
				if ( $b['width'] > 640 ) {
					$s['_element_custom_width_tablet'] = $full_width;
				}
				if ( $b['width'] > 280 ) {
					$s['_element_custom_width_mobile'] = $full_width;
				}
			}
		}
		if ( ! $full && ! $ctx['auto'] && 'image' !== $what && 'divider' !== $what ) {
			$pos = $this->position_in( $node, $ctx, array( 'flex-start', 'center', 'flex-end' ) );
			if ( 'flex-start' !== $pos ) {
				$s['_flex_align_self'] = $pos;
			} elseif ( $b['x'] - $ctx['left'] > 2 ) {
				$this->margin_setting( $s, $container ? 'margin' : '_margin', 'left', $b['x'] - $ctx['left'] );
			}
		}
	}

	/** Where a block sits horizontally inside its parent's content box. */
	private function position_in( $node, $ctx, $choices ) {
		$b = $this->bbox( $node );
		if ( $ctx['auto'] && $ctx['parent'] ) {
			$align = isset( $ctx['parent']['counterAxisAlignItems'] ) ? $ctx['parent']['counterAxisAlignItems'] : 'MIN';
			return 'CENTER' === $align ? $choices[1] : ( 'MAX' === $align ? $choices[2] : $choices[0] );
		}
		$left   = $b['x'] - $ctx['left'];
		$right  = $ctx['content_w'] - $left - $b['width'];
		if ( abs( $left - $right ) <= 4 && $left > 4 ) {
			return $choices[1];
		}
		if ( $right <= 2 && $left > 4 ) {
			return $choices[2];
		}
		return $choices[0];
	}

	/** Wide rows of big blocks (cards, text beside image) stack on phones; rows of small items stay in line. */
	private function stacks_on_mobile( $widths, $content_w ) {
		if ( count( $widths ) < 2 || $content_w < 560 ) {
			return false;
		}
		return min( $widths ) >= 140;
	}

	private function mobile_row( &$s, $stack, $gap ) {
		if ( $stack ) {
			$s['flex_direction_mobile'] = 'column';
			$g                          = min( max( $gap, 16 ), 32 );
			$s['flex_gap_mobile']       = $this->gaps( $g, $g );
			$justify                    = isset( $s['flex_justify_content'] ) ? $s['flex_justify_content'] : 'flex-start';
			$s['flex_align_items_mobile'] = in_array( $justify, array( 'center', 'flex-end' ), true ) ? $justify : 'flex-start';
			$s['flex_justify_content_mobile'] = 'flex-start';
		} else {
			$s['flex_wrap_mobile'] = 'nowrap';
		}
	}

	/** Sections keep the design's content width centred and get phone-friendly side padding. */
	private function top_width( &$s, $b, $pad ) {
		if ( $pad['left'] >= 40 && $pad['right'] >= 40 && abs( $pad['left'] - $pad['right'] ) <= 8 ) {
			$s['content_width'] = 'boxed';
			$s['boxed_width']   = $this->px( $b['width'] - $pad['left'] - $pad['right'] );
			$side               = 20;
			$s['padding']       = $this->dims( array( $pad['top'], $side, $pad['bottom'], $side ) );
		}
	}

	/* ---------- Styles ---------- */

	private function padding( &$s, $pad, $key, $top ) {
		$s[ $key ] = $this->dims( array( $pad['top'], $pad['right'], $pad['bottom'], $pad['left'] ) );
		$big       = max( $pad['top'], $pad['right'], $pad['bottom'], $pad['left'] );
		if ( max( $pad['left'], $pad['right'] ) > 48 ) {
			$s[ $key . '_tablet' ] = $this->dims( array( $pad['top'], min( $pad['right'], 40 ), $pad['bottom'], min( $pad['left'], 40 ) ) );
		}
		if ( $big > 24 ) {
			$s[ $key . '_mobile' ] = $this->dims(
				array(
					min( $pad['top'], 48 ),
					min( $pad['right'], $top ? 20 : 24 ),
					min( $pad['bottom'], 48 ),
					min( $pad['left'], $top ? 20 : 24 ),
				)
			);
		}
	}

	/**
	 * Applies the visible paints of a layer to an Elementor background group (container or button).
	 *
	 * @return bool Whether a background was set.
	 */
	private function background( &$s, $paints, $prefix, $node ) {
		$paints  = $this->visible_paints( $paints );
		$opacity = $this->opacity( $node );
		if ( ! $paints ) {
			return false;
		}
		$image = null;
		$above = array();
		$below = array();
		foreach ( $paints as $paint ) {
			if ( 'IMAGE' === $paint['type'] && ! empty( $paint['imageRef'] ) ) {
				$image = $paint;
				$above = array();
				continue;
			}
			if ( $image ) {
				$above[] = $paint;
			} else {
				$below[] = $paint;
			}
		}

		if ( $image ) {
			$asset = $this->asset_for_ref( $image['imageRef'] );
			if ( $asset ) {
				$s[ $prefix . '_background' ] = 'classic';
				$s[ $prefix . '_image' ]      = array(
					'id'  => (int) $asset['id'],
					'url' => (string) $asset['url'],
				);
				$mode                           = isset( $image['scaleMode'] ) ? $image['scaleMode'] : 'FILL';
				$s[ $prefix . '_size' ]       = 'FIT' === $mode ? 'contain' : ( 'TILE' === $mode ? 'auto' : 'cover' );
				$s[ $prefix . '_position' ]   = 'center center';
				$s[ $prefix . '_repeat' ]     = 'TILE' === $mode ? 'repeat' : 'no-repeat';
				$base                           = $below ? $this->paint_color( end( $below ), $opacity ) : '';
				if ( $base ) {
					$s[ $prefix . '_color' ] = $base;
				}
				$overlay = $above ? end( $above ) : null;
				if ( $overlay && 'background' === $prefix ) {
					if ( 'SOLID' === $overlay['type'] ) {
						$s['background_overlay_background'] = 'classic';
						$s['background_overlay_color']      = $this->paint_color( $overlay, $opacity );
					} elseif ( 0 === strpos( $overlay['type'], 'GRADIENT_' ) ) {
						$this->gradient( $s, $overlay, 'background_overlay', $opacity );
					}
					$s['background_overlay_opacity'] = array(
						'unit' => 'px',
						'size' => 1,
					);
				}
			} elseif ( $this->collect ) {
				$this->collected['fills'][] = $image['imageRef'];
			} else {
				$this->missing++;
			}
			return true;
		}

		$top = end( $below );
		if ( 'SOLID' === $top['type'] ) {
			$s[ $prefix . '_background' ] = 'classic';
			$s[ $prefix . '_color' ]      = $this->paint_color( $top, $opacity );
			return true;
		}
		if ( 0 === strpos( $top['type'], 'GRADIENT_' ) ) {
			$this->gradient( $s, $top, $prefix, $opacity );
			return true;
		}
		return false;
	}

	private function gradient( &$s, $paint, $prefix, $opacity ) {
		$stops = isset( $paint['gradientStops'] ) ? $paint['gradientStops'] : array();
		if ( count( $stops ) < 2 ) {
			return;
		}
		$first = $stops[0];
		$last  = end( $stops );
		$alpha = ( isset( $paint['opacity'] ) ? (float) $paint['opacity'] : 1 ) * $opacity;
		$s[ $prefix . '_background' ]    = 'gradient';
		$s[ $prefix . '_color' ]         = $this->rgba( $first['color'], $alpha );
		$s[ $prefix . '_color_stop' ]    = array(
			'unit' => '%',
			'size' => round( $first['position'] * 100 ),
		);
		$s[ $prefix . '_color_b' ]       = $this->rgba( $last['color'], $alpha );
		$s[ $prefix . '_color_b_stop' ]  = array(
			'unit' => '%',
			'size' => round( $last['position'] * 100 ),
		);
		if ( 'GRADIENT_LINEAR' === $paint['type'] ) {
			$s[ $prefix . '_gradient_type' ] = 'linear';
			$handles                          = isset( $paint['gradientHandlePositions'] ) ? $paint['gradientHandlePositions'] : array();
			$angle                            = 180;
			if ( count( $handles ) >= 2 ) {
				$dx    = $handles[1]['x'] - $handles[0]['x'];
				$dy    = $handles[1]['y'] - $handles[0]['y'];
				$angle = fmod( rad2deg( atan2( $dx, -$dy ) ) + 360, 360 );
			}
			$s[ $prefix . '_gradient_angle' ] = array(
				'unit' => 'deg',
				'size' => round( $angle ),
			);
		} else {
			$s[ $prefix . '_gradient_type' ]     = 'radial';
			$s[ $prefix . '_gradient_position' ] = 'center center';
		}
	}

	/** Corner radius, border and shadow of a container. */
	private function decorate( &$s, $node, $p ) {
		$radius = $this->radius( $node );
		if ( $radius ) {
			$s[ $p . 'border_radius' ] = $this->dims( $radius );
		}
		$this->border( $s, $node, $p . 'border' );
		$shadow = $this->shadow( $node );
		if ( $shadow ) {
			$s[ $p . 'box_shadow_box_shadow_type' ] = 'yes';
			$s[ $p . 'box_shadow_box_shadow' ]      = $shadow;
		}
		if ( ! empty( $node['clipsContent'] ) && $radius ) {
			$s['overflow'] = 'hidden';
		}
	}

	private function border( &$s, $node, $prefix ) {
		$color = $this->top_solid( isset( $node['strokes'] ) ? $node['strokes'] : array(), $this->opacity( $node ) );
		if ( ! $color ) {
			return;
		}
		$w = isset( $node['strokeWeight'] ) ? (float) $node['strokeWeight'] : 1;
		if ( $w <= 0 ) {
			return;
		}
		$sides = isset( $node['individualStrokeWeights'] ) ? $node['individualStrokeWeights'] : null;
		$s[ $prefix . '_border' ] = 'solid';
		$s[ $prefix . '_width' ]  = $this->dims(
			$sides
				? array( $sides['top'], $sides['right'], $sides['bottom'], $sides['left'] )
				: array( $w, $w, $w, $w )
		);
		$s[ $prefix . '_color' ]  = $color;
	}

	private function shadow( $node ) {
		foreach ( isset( $node['effects'] ) ? $node['effects'] : array() as $effect ) {
			if ( 'DROP_SHADOW' !== ( isset( $effect['type'] ) ? $effect['type'] : '' ) || ( isset( $effect['visible'] ) && false === $effect['visible'] ) ) {
				continue;
			}
			return array(
				'horizontal' => round( isset( $effect['offset']['x'] ) ? $effect['offset']['x'] : 0, 1 ),
				'vertical'   => round( isset( $effect['offset']['y'] ) ? $effect['offset']['y'] : 0, 1 ),
				'blur'       => round( isset( $effect['radius'] ) ? $effect['radius'] : 0, 1 ),
				'spread'     => round( isset( $effect['spread'] ) ? $effect['spread'] : 0, 1 ),
				'color'      => $this->rgba( isset( $effect['color'] ) ? $effect['color'] : array(), 1 ),
			);
		}
		return null;
	}

	/** @return float[]|null Top-left, top-right, bottom-right, bottom-left. */
	private function radius( $node ) {
		if ( ! empty( $node['rectangleCornerRadii'] ) && is_array( $node['rectangleCornerRadii'] ) ) {
			$r = array_map( 'floatval', array_values( $node['rectangleCornerRadii'] ) );
			return max( $r ) > 0 ? $r : null;
		}
		if ( ! empty( $node['cornerRadius'] ) ) {
			$r = (float) $node['cornerRadius'];
			return array( $r, $r, $r, $r );
		}
		return null;
	}

	private function typography( $style, $p ) {
		$out  = array( $p . '_typography' => 'custom' );
		$size = isset( $style['fontSize'] ) ? (float) $style['fontSize'] : 0;
		if ( ! empty( $style['fontFamily'] ) ) {
			$out[ $p . '_font_family' ] = trim( preg_replace( '~[^\p{L}\p{N} _\-]~u', '', (string) $style['fontFamily'] ) );
		}
		if ( $size > 0 ) {
			$out[ $p . '_font_size' ] = $this->px( $size );
			if ( $size >= 28 ) {
				$out[ $p . '_font_size_tablet' ] = $this->px( round( $size * 0.85 ) );
				$out[ $p . '_font_size_mobile' ] = $this->px( max( 24, round( $size * 0.62 ) ) );
			}
		}
		if ( ! empty( $style['fontWeight'] ) ) {
			$out[ $p . '_font_weight' ] = (string) ( (int) round( $style['fontWeight'] / 100 ) * 100 );
		}
		$unit = isset( $style['lineHeightUnit'] ) ? $style['lineHeightUnit'] : '';
		if ( $size > 0 && ! empty( $style['lineHeightPx'] ) && 'INTRINSIC_%' !== $unit ) {
			$out[ $p . '_line_height' ] = array(
				'unit' => 'em',
				'size' => round( $style['lineHeightPx'] / $size, 3 ),
			);
		}
		if ( ! empty( $style['letterSpacing'] ) ) {
			$out[ $p . '_letter_spacing' ] = array(
				'unit' => 'px',
				'size' => round( $style['letterSpacing'], 2 ),
			);
		}
		$case = isset( $style['textCase'] ) ? $style['textCase'] : '';
		if ( in_array( $case, array( 'UPPER', 'LOWER', 'TITLE' ), true ) ) {
			$out[ $p . '_text_transform' ] = $this->map( $case, array( 'UPPER' => 'uppercase', 'LOWER' => 'lowercase', 'TITLE' => 'capitalize' ) );
		}
		if ( ! empty( $style['italic'] ) ) {
			$out[ $p . '_font_style' ] = 'italic';
		}
		$deco = isset( $style['textDecoration'] ) ? $style['textDecoration'] : '';
		if ( 'UNDERLINE' === $deco || 'STRIKETHROUGH' === $deco ) {
			$out[ $p . '_text_decoration' ] = 'UNDERLINE' === $deco ? 'underline' : 'line-through';
		}
		return $out;
	}

	/** Paragraphs, bullet lists and inline bold, italic, colour and links of a text layer, as safe HTML. */
	private function rich_text( $node, $base ) {
		$chars = (string) $node['characters'];
		$list  = preg_split( '//u', $chars, -1, PREG_SPLIT_NO_EMPTY );
		$ov    = isset( $node['characterStyleOverrides'] ) ? $node['characterStyleOverrides'] : array();
		$table = isset( $node['styleOverrideTable'] ) ? $node['styleOverrideTable'] : array();
		$color = $this->top_solid( isset( $node['fills'] ) ? $node['fills'] : array(), 1 );

		$lines   = array( '' );
		$current = null;
		$buffer  = '';
		$flush   = function ( $style_id ) use ( &$buffer, &$lines, $table, $base, $color ) {
			if ( '' === $buffer ) {
				return;
			}
			$style = ( $style_id && isset( $table[ $style_id ] ) ) ? $table[ $style_id ] : array();
			$lines[ count( $lines ) - 1 ] .= $this->styled_run( $buffer, $style, $base, $color );
			$buffer = '';
		};
		foreach ( $list as $i => $char ) {
			$id = isset( $ov[ $i ] ) ? (string) $ov[ $i ] : '0';
			if ( "\n" === $char ) {
				$flush( $current );
				$lines[] = '';
				continue;
			}
			if ( $id !== $current ) {
				$flush( $current );
				$current = $id;
			}
			$buffer .= $char;
		}
		$flush( $current );

		$types = isset( $node['lineTypes'] ) ? $node['lineTypes'] : array();
		$para  = ! empty( $base['paragraphSpacing'] );
		$html  = '';
		$open  = '';
		$block = array();
		$close = function () use ( &$html, &$open, &$block, $para ) {
			if ( ! $block ) {
				return;
			}
			if ( 'ul' === $open || 'ol' === $open ) {
				$html .= '<' . $open . '><li>' . implode( '</li><li>', $block ) . '</li></' . $open . '>';
			} else {
				$html .= $para ? '<p>' . implode( '</p><p>', $block ) . '</p>' : '<p>' . implode( '<br>', $block ) . '</p>';
			}
			$block = array();
		};
		foreach ( $lines as $i => $line ) {
			$type = isset( $types[ $i ] ) ? $types[ $i ] : 'NONE';
			$kind = 'UNORDERED' === $type ? 'ul' : ( 'ORDERED' === $type ? 'ol' : 'p' );
			if ( '' === trim( $line ) ) {
				$close();
				$open = '';
				continue;
			}
			if ( $kind !== $open ) {
				$close();
				$open = $kind;
			}
			$block[] = $line;
		}
		$close();
		return $html;
	}

	private function styled_run( $text, $style, $base, $color ) {
		$out    = $this->esc_text( $text );
		$weight = isset( $style['fontWeight'] ) ? (int) $style['fontWeight'] : 0;
		$bw     = isset( $base['fontWeight'] ) ? (int) $base['fontWeight'] : 400;
		if ( $weight >= 600 && $bw < 600 ) {
			$out = '<strong>' . $out . '</strong>';
		}
		if ( ! empty( $style['italic'] ) && empty( $base['italic'] ) ) {
			$out = '<em>' . $out . '</em>';
		}
		if ( ! empty( $style['fills'] ) ) {
			$c = $this->top_solid( $style['fills'], 1 );
			if ( $c && $c !== $color ) {
				$out = '<span style="color:' . esc_attr( $c ) . '">' . $out . '</span>';
			}
		}
		$link = $this->link( $style );
		$link = $link ? $link : $this->link( $base );
		if ( $link ) {
			$out = '<a href="' . esc_url( $link ) . '">' . $out . '</a>';
		}
		return $out;
	}

	private function has_lists( $node ) {
		foreach ( isset( $node['lineTypes'] ) ? $node['lineTypes'] : array() as $t ) {
			if ( 'NONE' !== $t ) {
				return true;
			}
		}
		return false;
	}

	private function link( $style ) {
		if ( isset( $style['hyperlink']['type'] ) && 'URL' === $style['hyperlink']['type'] && ! empty( $style['hyperlink']['url'] ) ) {
			$url = esc_url_raw( (string) $style['hyperlink']['url'] );
			return '' !== $url ? $url : null;
		}
		return null;
	}

	private function link_setting( $url ) {
		$external = '#' !== $url && 0 !== strpos( $url, home_url() ) && preg_match( '~^https?://~i', $url );
		return array(
			'url'         => '#' === $url ? '#' : esc_url_raw( $url ),
			'is_external' => $external ? 'on' : '',
			'nofollow'    => '',
		);
	}

	/* ---------- Assets ---------- */

	private function fill_asset( $node ) {
		$paint = $this->image_paint( $node );
		return $paint ? $this->asset_for_ref( $paint['imageRef'] ) : null;
	}

	private function asset_for_ref( $ref ) {
		if ( $this->collect ) {
			$this->collected['fills'][] = $ref;
			return null;
		}
		return isset( $this->fills[ $ref ] ) ? $this->fills[ $ref ] : null;
	}

	private function render_asset( $node ) {
		if ( $this->collect ) {
			$this->collected['renders'][] = (string) $node['id'];
			return null;
		}
		return isset( $this->renders[ $node['id'] ] ) ? $this->renders[ $node['id'] ] : null;
	}

	private function image_paint( $node ) {
		foreach ( array_reverse( $this->visible_paints( isset( $node['fills'] ) ? $node['fills'] : array() ) ) as $paint ) {
			if ( 'IMAGE' === $paint['type'] && ! empty( $paint['imageRef'] ) ) {
				return $paint;
			}
		}
		return null;
	}

	/* ---------- Helpers ---------- */

	private function visible_kids( $node ) {
		$out = array();
		foreach ( isset( $node['children'] ) && is_array( $node['children'] ) ? $node['children'] : array() as $kid ) {
			if ( is_array( $kid ) && ( ! isset( $kid['visible'] ) || false !== $kid['visible'] ) && ! empty( $kid['absoluteBoundingBox'] ) ) {
				$out[] = $kid;
			}
		}
		return $out;
	}

	private function descendants( $node, $type = null ) {
		$out = array();
		foreach ( $this->visible_kids( $node ) as $kid ) {
			if ( null === $type || $type === $kid['type'] ) {
				$out[] = $kid;
			}
			$out = array_merge( $out, $this->descendants( $kid, $type ) );
		}
		return $out;
	}

	private function largest_font( $node ) {
		$max = 'TEXT' === ( isset( $node['type'] ) ? $node['type'] : '' ) && isset( $node['style']['fontSize'] ) ? (float) $node['style']['fontSize'] : 0;
		foreach ( $this->visible_kids( $node ) as $kid ) {
			$max = max( $max, $this->largest_font( $kid ) );
		}
		return $max;
	}

	private function bbox( $node ) {
		$b = isset( $node['absoluteBoundingBox'] ) && is_array( $node['absoluteBoundingBox'] ) ? $node['absoluteBoundingBox'] : array();
		return array(
			'x'      => isset( $b['x'] ) ? (float) $b['x'] : 0,
			'y'      => isset( $b['y'] ) ? (float) $b['y'] : 0,
			'width'  => isset( $b['width'] ) ? (float) $b['width'] : 0,
			'height' => isset( $b['height'] ) ? (float) $b['height'] : 0,
		);
	}

	private function visible_paints( $paints ) {
		$out = array();
		foreach ( is_array( $paints ) ? $paints : array() as $paint ) {
			if ( is_array( $paint ) && isset( $paint['type'] ) && ( ! isset( $paint['visible'] ) || false !== $paint['visible'] ) && ( ! isset( $paint['opacity'] ) || $paint['opacity'] > 0 ) ) {
				$out[] = $paint;
			}
		}
		return $out;
	}

	private function top_paint( $paints ) {
		$paints = $this->visible_paints( $paints );
		return $paints ? end( $paints ) : null;
	}

	private function top_solid( $paints, $opacity ) {
		foreach ( array_reverse( $this->visible_paints( $paints ) ) as $paint ) {
			if ( 'SOLID' === $paint['type'] ) {
				return $this->paint_color( $paint, $opacity );
			}
			if ( 0 === strpos( $paint['type'], 'GRADIENT_' ) && ! empty( $paint['gradientStops'][0]['color'] ) ) {
				return $this->rgba( $paint['gradientStops'][0]['color'], $opacity );
			}
		}
		return '';
	}

	private function paint_color( $paint, $opacity ) {
		if ( empty( $paint['color'] ) ) {
			return '';
		}
		return $this->rgba( $paint['color'], ( isset( $paint['opacity'] ) ? (float) $paint['opacity'] : 1 ) * $opacity );
	}

	private function rgba( $c, $alpha ) {
		$r = (int) round( ( isset( $c['r'] ) ? $c['r'] : 0 ) * 255 );
		$g = (int) round( ( isset( $c['g'] ) ? $c['g'] : 0 ) * 255 );
		$b = (int) round( ( isset( $c['b'] ) ? $c['b'] : 0 ) * 255 );
		$a = round( ( isset( $c['a'] ) ? (float) $c['a'] : 1 ) * $alpha, 3 );
		if ( $a >= 0.999 ) {
			return sprintf( '#%02X%02X%02X', $r, $g, $b );
		}
		return sprintf( 'rgba(%d,%d,%d,%s)', $r, $g, $b, rtrim( rtrim( number_format( max( 0, $a ), 3, '.', '' ), '0' ), '.' ) );
	}

	private function opacity( $node ) {
		return isset( $node['opacity'] ) ? max( 0, min( 1, (float) $node['opacity'] ) ) : 1;
	}

	private function num( $node, $key ) {
		return isset( $node[ $key ] ) ? (float) $node[ $key ] : 0;
	}

	private function map( $value, $map ) {
		return isset( $map[ $value ] ) ? $map[ $value ] : reset( $map );
	}

	private function px( $value ) {
		return array(
			'unit' => 'px',
			'size' => round( (float) $value, 1 ),
		);
	}

	private function pct( $value, $of ) {
		return array(
			'unit' => '%',
			'size' => $of > 0 ? min( 100, max( 1, round( $value / $of * 100, 2 ) ) ) : 100,
		);
	}

	private function dims( $values ) {
		$v = array_map(
			function ( $n ) {
				return (string) round( (float) $n, 1 );
			},
			array_values( $values )
		);
		return array(
			'unit'     => 'px',
			'top'      => $v[0],
			'right'    => $v[1],
			'bottom'   => $v[2],
			'left'     => $v[3],
			'isLinked' => 1 === count( array_unique( $v ) ),
		);
	}

	private function gaps( $column, $row, $auto = false ) {
		$column = $auto ? 0 : $column;
		return array(
			'unit'     => 'px',
			'size'     => round( $column, 1 ),
			'column'   => (string) round( $column, 1 ),
			'row'      => (string) round( $row, 1 ),
			'isLinked' => round( $column, 1 ) === round( $row, 1 ),
		);
	}

	private function clamp0( $n ) {
		return max( 0, round( (float) $n, 1 ) );
	}

	private function set_margin_top( &$el, $value ) {
		$this->set_margin( $el, 'top', $value );
	}

	private function set_margin( &$el, $side, $value ) {
		$key = 'widget' === $el['elType'] ? '_margin' : 'margin';
		$this->margin_setting( $el['settings'], $key, $side, $value );
	}

	private function margin_setting( &$s, $key, $side, $value ) {
		$m          = isset( $s[ $key ] ) ? $s[ $key ] : array(
			'unit'     => 'px',
			'top'      => '0',
			'right'    => '0',
			'bottom'   => '0',
			'left'     => '0',
			'isLinked' => false,
		);
		$m[ $side ]     = (string) round( (float) $value, 1 );
		$m['isLinked']  = false;
		$s[ $key ]      = $m;
		if ( 'top' === $side && $value > 40 ) {
			$mobile          = $m;
			$mobile['top']   = '40';
			$s[ $key . '_mobile' ] = $mobile;
		}
	}

	private function esc_text( $text ) {
		return str_replace( array( '&', '<', '>' ), array( '&amp;', '&lt;', '&gt;' ), (string) $text );
	}

	private function id() {
		return substr( md5( uniqid( '', true ) . wp_rand() ), 0, 7 );
	}
}
