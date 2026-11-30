<?php
/**
 * Finds the editable pieces of an HTML document (text nodes, images, links) without re-serializing it,
 * so the original markup stays byte-for-byte identical outside the edited values.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PagePort_Fields {

	const OPAQUE = array( 'script', 'style', 'textarea', 'svg', 'noscript', 'select', 'template', 'title', 'iframe', 'pre', 'code' );
	const VOID   = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr' );

	/** Odd indexes are tags or opaque blocks, even indexes are text. */
	public static function tokenize( $html ) {
		static $regex = null;
		if ( null === $regex ) {
			$parts = array( '<!--.*?-->' );
			foreach ( self::OPAQUE as $tag ) {
				$parts[] = '<' . $tag . '\b[^>]*>.*?</' . $tag . '\s*>';
			}
			$parts[] = '</?[a-zA-Z][^>"\']*(?:(?:"[^"]*"|\'[^\']*\')[^>"\']*)*>';
			$parts[] = '<![^>]*>';
			$regex   = '~(' . implode( '|', $parts ) . ')~is';
		}
		$tokens = preg_split( $regex, (string) $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		return false === $tokens ? array( (string) $html ) : $tokens;
	}

	public static function tag_name( $token ) {
		return preg_match( '~^<(/?)([a-zA-Z][a-zA-Z0-9-]*)~', $token, $m ) ? strtolower( $m[2] ) : '';
	}

	public static function get_attr( $tag, $name ) {
		if ( preg_match( '~\s' . preg_quote( $name, '~' ) . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))~i', $tag, $m ) ) {
			return html_entity_decode( isset( $m[3] ) ? $m[3] : ( isset( $m[2] ) && '' !== $m[2] ? $m[2] : $m[1] ), ENT_QUOTES, 'UTF-8' );
		}
		return null;
	}

	private static function set_attr( $tag, $name, $value ) {
		$attr  = ' ' . $name . '="' . esc_attr( $value ) . '"';
		$count = 0;
		$tag   = preg_replace_callback(
			'~\s' . preg_quote( $name, '~' ) . '\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)~i',
			static function () use ( $attr ) {
				return $attr;
			},
			$tag,
			1,
			$count
		);
		return $count ? $tag : preg_replace( '~\s*/?>$~', $attr . '>', $tag, 1 );
	}

	private static function remove_attr( $tag, $name ) {
		return preg_replace( '~\s' . preg_quote( $name, '~' ) . '\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)~i', '', $tag );
	}

	private static function text_value( $token ) {
		$text = html_entity_decode( $token, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = trim( preg_replace( '~[\s\x{00A0}]+~u', ' ', $text ) );
		return preg_match( '~[\p{L}\p{N}]~u', $text ) ? $text : '';
	}

	/** Block tags that read as article text and can be edited together in a rich text editor. */
	const RICH_TAGS = array( 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'dl', 'blockquote', 'table', 'figure', 'hr', 'pre' );

	/** Elements that may hold article text. */
	const RICH_HOLDERS = array( 'div', 'article', 'section', 'main' );

	/**
	 * One pass over the tokens: matching close tag of every element, its direct children,
	 * and the role of every text token (title, button, question...) from the tags around it.
	 *
	 * @return array{match:array<int,int>,children:array<int,int[]>,tags:array<int,array{0:string,1:string}>,roles:array<int,string>}
	 */
	private static function analyze( $tokens ) {
		$out   = array(
			'match'    => array(),
			'children' => array( -1 => array() ),
			'tags'     => array(),
			'roles'    => array(),
		);
		$stack = array();
		foreach ( $tokens as $i => $token ) {
			if ( 0 === $i % 2 ) {
				if ( '' !== self::text_value( $token ) ) {
					$out['roles'][ $i ] = self::role( $stack, $out['tags'] );
				}
				continue;
			}
			$name = self::tag_name( $token );
			if ( '' === $name ) {
				continue;
			}
			if ( '/' === $token[1] ) {
				for ( $k = count( $stack ) - 1; $k >= 0; $k-- ) {
					if ( $out['tags'][ $stack[ $k ] ][0] === $name ) {
						$out['match'][ $stack[ $k ] ] = $i;
						$stack                       = array_slice( $stack, 0, $k );
						break;
					}
				}
				continue;
			}
			$parent                          = $stack ? end( $stack ) : -1;
			$out['tags'][ $i ]               = array( $name, strtolower( (string) self::get_attr( $token, 'class' ) ) );
			$out['children'][ $parent ][]    = $i;
			$leaf                            = in_array( $name, self::VOID, true ) || in_array( $name, self::OPAQUE, true ) || '/>' === substr( $token, -2 );
			if ( $leaf ) {
				$out['match'][ $i ] = $i;
			} else {
				$stack[]                  = $i;
				$out['children'][ $i ]    = array();
			}
		}
		return $out;
	}

	/** Human name of a text from the elements that contain it. */
	private static function role( $stack, $tags ) {
		$in_details = false;
		foreach ( $stack as $open ) {
			if ( 'details' === $tags[ $open ][0] ) {
				$in_details = true;
			}
		}
		for ( $k = count( $stack ) - 1; $k >= 0; $k-- ) {
			list( $tag, $class ) = $tags[ $stack[ $k ] ];
			if ( 'h1' === $tag ) {
				return __( 'Título principal', 'vibe2wp' );
			}
			if ( 'h2' === $tag ) {
				return __( 'Título', 'vibe2wp' );
			}
			if ( in_array( $tag, array( 'h3', 'h4', 'h5', 'h6' ), true ) ) {
				return __( 'Subtítulo', 'vibe2wp' );
			}
			if ( 'summary' === $tag ) {
				return __( 'Pregunta', 'vibe2wp' );
			}
			if ( 'button' === $tag || ( 'a' === $tag && preg_match( '~(^|[\s_-])(btn|button|cta)([\s_-]|$)~', $class ) ) ) {
				return __( 'Botón', 'vibe2wp' );
			}
			if ( 'a' === $tag ) {
				return __( 'Enlace', 'vibe2wp' );
			}
			$map = array(
				'figcaption' => __( 'Pie de foto', 'vibe2wp' ),
				'th'         => __( 'Cabecera de tabla', 'vibe2wp' ),
				'td'         => __( 'Celda', 'vibe2wp' ),
				'blockquote' => __( 'Cita', 'vibe2wp' ),
				'time'       => __( 'Fecha', 'vibe2wp' ),
				'label'      => __( 'Etiqueta de formulario', 'vibe2wp' ),
				'li'         => __( 'Punto de lista', 'vibe2wp' ),
			);
			if ( isset( $map[ $tag ] ) ) {
				return $map[ $tag ];
			}
			if ( preg_match( '~(eyebrow|kicker|badge|chip|pill|tag\b|__k\b|label)~', $class ) ) {
				return __( 'Etiqueta', 'vibe2wp' );
			}
			if ( preg_match( '~(lead|__sub\b|subtitle|intro)~', $class ) ) {
				return __( 'Entradilla', 'vibe2wp' );
			}
			if ( 'p' === $tag ) {
				return $in_details ? __( 'Respuesta', 'vibe2wp' ) : __( 'Texto', 'vibe2wp' );
			}
		}
		return $in_details ? __( 'Respuesta', 'vibe2wp' ) : __( 'Texto', 'vibe2wp' );
	}

	private static function is_rich_child( $tag, $class ) {
		return in_array( $tag, self::RICH_TAGS, true ) || ( in_array( $tag, array( 'div', 'figure' ), true ) && false !== strpos( $class, 'table' ) );
	}

	/**
	 * Runs of article text (paragraphs, headings, lists, tables) inside a prose-like element,
	 * as token ranges. Cards, boxes and other components between them are left out.
	 *
	 * @return array<int,array{0:int,1:int}>
	 */
	private static function rich_runs( $info, $tokens = array() ) {
		$runs = array();
		$skip = -1;
		foreach ( $info['tags'] as $open => $tag ) {
			if ( $open <= $skip || ! in_array( $tag[0], self::RICH_HOLDERS, true ) || empty( $info['children'][ $open ] ) ) {
				continue;
			}
			$kids  = $info['children'][ $open ];
			$rich  = 0;
			$paras = 0;
			foreach ( $kids as $kid ) {
				$rich  += self::is_rich_child( $info['tags'][ $kid ][0], $info['tags'][ $kid ][1] ) ? 1 : 0;
				$paras += 'p' === $info['tags'][ $kid ][0] ? 1 : 0;
			}
			$prose = (bool) preg_match( '~(^|[\s_-])(prose|entry-content|post-content|article-body|rich-text)([\s_-]|$)~', $tag[1] );
			if ( ! $prose ) {
				// Without an article class, only long text counts: a hero or a card with a few short lines is not an article.
				$has_h1 = false;
				$words  = 0;
				foreach ( $kids as $kid ) {
					$has_h1 = $has_h1 || 'h1' === $info['tags'][ $kid ][0];
					if ( $tokens && self::is_rich_child( $info['tags'][ $kid ][0], $info['tags'][ $kid ][1] ) ) {
						$close  = isset( $info['match'][ $kid ] ) ? $info['match'][ $kid ] : $kid;
						$words += str_word_count( wp_strip_all_tags( implode( '', array_slice( $tokens, $kid, $close - $kid + 1 ) ) ) );
					}
				}
				if ( $has_h1 || count( $kids ) < 4 || $rich / count( $kids ) < 0.6 || $paras < 3 || $words < 120 ) {
					continue;
				}
			}
			$start = -1;
			$end   = -1;
			foreach ( $kids as $kid ) {
				$close = isset( $info['match'][ $kid ] ) ? $info['match'][ $kid ] : $kid;
				if ( self::is_rich_child( $info['tags'][ $kid ][0], $info['tags'][ $kid ][1] ) ) {
					$start = $start < 0 ? $kid : $start;
					$end   = $close;
					continue;
				}
				if ( $start >= 0 ) {
					$runs[] = array( $start, $end );
				}
				$start = -1;
			}
			if ( $start >= 0 ) {
				$runs[] = array( $start, $end );
			}
			$skip = isset( $info['match'][ $open ] ) ? $info['match'][ $open ] : $open;
		}
		return $runs;
	}

	private static function preview( $text, $length = 48 ) {
		$text = trim( preg_replace( '~\s+~u', ' ', wp_strip_all_tags( (string) $text ) ) );
		return mb_strlen( $text ) > $length ? rtrim( mb_substr( $text, 0, $length - 1 ) ) . '…' : $text;
	}

	/**
	 * Editable pieces for the Elementor section widget: texts named by role, images, links and,
	 * with $rich, runs of article text editable as a whole in a rich text editor.
	 *
	 * @return array<int,array{id:string,kind:string,value:string,label:string,role?:string}>
	 */
	public static function widget_fields( $html, $rich = true ) {
		$tokens = self::tokenize( $html );
		$info   = self::analyze( $tokens );
		$runs   = $rich ? self::rich_runs( $info, $tokens ) : array();
		$inrun  = static function ( $i ) use ( $runs ) {
			foreach ( $runs as $run ) {
				if ( $i >= $run[0] && $i <= $run[1] ) {
					return $run;
				}
			}
			return null;
		};
		$fields = array();
		$part   = 0;
		$done   = array();
		foreach ( self::fields( $html ) as $field ) {
			$i   = (int) substr( $field['id'], 1 );
			$run = $inrun( $i );
			if ( $run ) {
				$key = $run[0] . '_' . $run[1];
				if ( ! isset( $done[ $key ] ) ) {
					$done[ $key ] = true;
					$part++;
					$value    = implode( '', array_slice( $tokens, $run[0], $run[1] - $run[0] + 1 ) );
					$fields[] = array(
						'id'    => 'r' . $key,
						'kind'  => 'rich',
						'value' => $value,
						/* translators: %d: part number */
						'label' => sprintf( __( 'Texto del artículo, parte %d: %s', 'vibe2wp' ), $part, self::preview( $value, 40 ) ),
					);
				}
				continue;
			}
			if ( 'text' === $field['kind'] ) {
				$field['role']  = isset( $info['roles'][ $i ] ) ? $info['roles'][ $i ] : __( 'Texto', 'vibe2wp' );
				$field['label'] = $field['role'];
			} elseif ( 'link' === $field['kind'] ) {
				$text           = preg_replace( '~^[^:]+:\s*~', '', $field['label'] );
				$is_button      = isset( $info['tags'][ $i ] ) && preg_match( '~(^|[\s_-])(btn|button|cta)([\s_-]|$)~', $info['tags'][ $i ][1] );
				$field['label'] = sprintf(
					/* translators: %s: link text */
					$is_button ? __( 'Destino del botón «%s»', 'vibe2wp' ) : __( 'Destino del enlace «%s»', 'vibe2wp' ),
					self::preview( $text, 36 )
				);
			}
			$fields[] = $field;
		}
		return $fields;
	}

	/** Name of a section for the Elementor Navigator: its first heading, else its id or class. */
	public static function section_name( $html ) {
		$tokens = self::tokenize( $html );
		$first  = isset( $tokens[1] ) ? $tokens[1] : '';
		$kind   = self::tag_name( $first );
		$names  = array(
			'header' => __( 'Cabecera', 'vibe2wp' ),
			'footer' => __( 'Pie', 'vibe2wp' ),
			'nav'    => __( 'Menú', 'vibe2wp' ),
		);
		$prefix = isset( $names[ $kind ] ) ? $names[ $kind ] : __( 'Sección', 'vibe2wp' );
		$count  = count( $tokens );
		for ( $i = 1; $i < $count; $i += 2 ) {
			if ( preg_match( '~^<h[1-3]\b~i', $tokens[ $i ] ) ) {
				for ( $j = $i + 1; $j < $count && $j < $i + 12; $j++ ) {
					if ( 0 === $j % 2 && '' !== self::text_value( $tokens[ $j ] ) ) {
						return $prefix . ': ' . self::preview( self::text_value( $tokens[ $j ] ), 40 );
					}
				}
			}
		}
		$hint = (string) self::get_attr( $first, 'id' );
		if ( '' === $hint ) {
			$hint = preg_replace( '~\s.*$~', '', trim( (string) self::get_attr( $first, 'class' ) ) );
		}
		return '' !== $hint ? $prefix . ': ' . $hint : $prefix;
	}

	/**
	 * @return array<int,array{id:string,kind:string,value:string,label:string}>
	 */
	public static function fields( $html ) {
		$tokens  = self::tokenize( $html );
		$count   = count( $tokens );
		$fields  = array();
		$in_head = false;

		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			if ( 0 === $i % 2 ) {
				$value = $in_head ? '' : self::text_value( $token );
				if ( '' !== $value ) {
					$fields[] = array(
						'id'    => 't' . $i,
						'kind'  => 'text',
						'value' => $value,
						'label' => $value,
					);
				}
				continue;
			}
			$name = self::tag_name( $token );
			if ( 'head' === $name ) {
				$in_head = '/' !== $token[1];
			} elseif ( 'img' === $name && null !== self::get_attr( $token, 'src' ) ) {
				$src      = self::get_attr( $token, 'src' );
				$alt      = (string) self::get_attr( $token, 'alt' );
				$fields[] = array(
					'id'    => 'i' . $i,
					'kind'  => 'image',
					'value' => $src,
					'label' => 'Imagen: ' . ( '' !== $alt ? $alt : basename( (string) strtok( $src, '?' ) ) ),
				);
			} elseif ( 'a' === $name && '/' !== $token[1] && null !== self::get_attr( $token, 'href' ) ) {
				$text = '';
				for ( $j = $i + 1; $j < $count && $j < $i + 40 && '' === $text; $j++ ) {
					if ( 1 === $j % 2 && 'a' === self::tag_name( $tokens[ $j ] ) ) {
						break;
					}
					$text = 0 === $j % 2 ? self::text_value( $tokens[ $j ] ) : (string) self::get_attr( $tokens[ $j ], 'alt' );
				}
				$href     = self::get_attr( $token, 'href' );
				$fields[] = array(
					'id'    => 'a' . $i,
					'kind'  => 'link',
					'value' => $href,
					'label' => 'Enlace: ' . ( '' !== $text ? $text : $href ),
				);
			}
		}
		return $fields;
	}

	/**
	 * @param array<string,string> $values Field id => new value.
	 * @param array<string,string> $expect Optional field id => value the template must still hold for the change to apply.
	 */
	/**
	 * @param array<string,string> $wrap Optional field id => HTML attributes. Those texts are wrapped in a span with
	 *                                   the attributes, used by the Elementor editor for click-to-edit on the canvas.
	 */
	public static function apply( $html, $values, $expect = array(), $wrap = array() ) {
		if ( ! $values && ! $wrap ) {
			return $html;
		}
		$tokens = self::tokenize( $html );
		foreach ( $values as $id => $value ) {
			$kind = substr( (string) $id, 0, 1 );
			if ( 'r' === $kind && preg_match( '~^r(\d+)_(\d+)$~', (string) $id, $range ) ) {
				$a = (int) $range[1];
				$b = (int) $range[2];
				if ( ! isset( $tokens[ $a ], $tokens[ $b ] ) || ! is_scalar( $value ) || $b < $a ) {
					continue;
				}
				$current = implode( '', array_slice( $tokens, $a, $b - $a + 1 ) );
				if ( self::same_html( $current, (string) $value ) || ( isset( $expect[ $id ] ) && ! self::same_html( $expect[ $id ], $current ) ) ) {
					continue;
				}
				$tokens[ $a ] = wp_kses_post( (string) $value );
				for ( $k = $a + 1; $k <= $b; $k++ ) {
					$tokens[ $k ] = '';
				}
				continue;
			}
			$i = (int) substr( (string) $id, 1 );
			if ( ! isset( $tokens[ $i ] ) || ! is_scalar( $value ) ) {
				continue;
			}
			$token = $tokens[ $i ];
			$value = (string) $value;

			if ( 't' === $kind && 0 === $i % 2 ) {
				// Text typed on the canvas arrives as HTML (entities, line breaks): keep it as plain text.
				$value   = trim( preg_replace( '~[\s\x{00A0}]+~u', ' ', html_entity_decode( wp_strip_all_tags( str_ireplace( array( '<br>', '<br/>', '<br />' ), ' ', $value ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
				$current = self::text_value( $token );
				if ( '' === $current || '' === $value || ( isset( $expect[ $id ] ) && $expect[ $id ] !== $current ) || $value === $current ) {
					continue;
				}
				preg_match( '~^(\s*).*?(\s*)$~s', $token, $m );
				$tokens[ $i ] = $m[1] . esc_html( $value ) . $m[2];
			} elseif ( 'i' === $kind && 1 === $i % 2 && 'img' === self::tag_name( $token ) ) {
				if ( '' === $value || $value === self::get_attr( $token, 'src' ) ) {
					continue;
				}
				$token        = self::remove_attr( self::remove_attr( $token, 'srcset' ), 'sizes' );
				$tokens[ $i ] = self::set_attr( $token, 'src', esc_url_raw( $value ) );
			} elseif ( 'a' === $kind && 1 === $i % 2 && 'a' === self::tag_name( $token ) ) {
				if ( '' === $value || $value === self::get_attr( $token, 'href' ) ) {
					continue;
				}
				$tokens[ $i ] = self::set_attr( $token, 'href', esc_url_raw( $value ) );
			}
		}
		foreach ( $wrap as $id => $attrs ) {
			$i = (int) substr( (string) $id, 1 );
			if ( 't' !== substr( (string) $id, 0, 1 ) || 0 !== $i % 2 || ! isset( $tokens[ $i ] ) || '' === trim( $tokens[ $i ] ) ) {
				continue;
			}
			preg_match( '~^(\s*)(.*?)(\s*)$~s', $tokens[ $i ], $m );
			$tokens[ $i ] = $m[1] . '<span ' . $attrs . '>' . $m[2] . '</span>' . $m[3];
		}
		return implode( '', $tokens );
	}

	/** Two HTML fragments are the same content when they differ only in whitespace between tags. */
	private static function same_html( $a, $b ) {
		$norm = static function ( $html ) {
			return trim( preg_replace( array( '~>\s+<~', '~\s+~u' ), array( '><', ' ' ), (string) $html ) );
		};
		return $norm( $a ) === $norm( $b );
	}

	/** Marks editable pieces with data attributes for the visual editor and drops scripts. */
	public static function annotate( $html ) {
		$tokens  = self::tokenize( $html );
		$in_head = false;
		foreach ( $tokens as $i => $token ) {
			if ( 0 === $i % 2 ) {
				if ( ! $in_head && '' !== self::text_value( $token ) ) {
					preg_match( '~^(\s*)(.*?)(\s*)$~s', $token, $m );
					$tokens[ $i ] = $m[1] . '<span data-pp="t' . $i . '">' . $m[2] . '</span>' . $m[3];
				}
				continue;
			}
			$name = self::tag_name( $token );
			if ( 'head' === $name ) {
				$in_head = '/' !== $token[1];
			} elseif ( 'script' === $name ) {
				$tokens[ $i ] = '';
			} elseif ( 'img' === $name && null !== self::get_attr( $token, 'src' ) ) {
				$tokens[ $i ] = substr_replace( $token, ' data-pp="i' . $i . '"', 4, 0 );
			} elseif ( 'a' === $name && '/' !== $token[1] && null !== self::get_attr( $token, 'href' ) ) {
				$tokens[ $i ] = substr_replace( $token, ' data-pp-link="a' . $i . '"', 2, 0 );
			}
		}
		return implode( '', $tokens );
	}

	/**
	 * Splits a full document into head assets, body scripts and top-level body elements.
	 *
	 * @return array{head:string,scripts:string,body_class:string,body_style:string,nodes:array}
	 */
	public static function split_document( $html ) {
		$tokens = self::tokenize( $html );
		$out    = array(
			'head'       => '',
			'scripts'    => '',
			'body_class' => '',
			'body_style' => '',
			'nodes'      => array(),
		);

		$body    = array();
		$zone    = 'pre';
		$has_tag = (bool) preg_match( '~<body\b~i', $html );
		foreach ( $tokens as $i => $token ) {
			$name = 1 === $i % 2 ? self::tag_name( $token ) : '';
			if ( 'head' === $name ) {
				$zone = '/' === $token[1] ? 'pre' : 'head';
			} elseif ( 'body' === $name ) {
				if ( '/' === $token[1] ) {
					$zone = 'post';
				} else {
					$zone              = 'body';
					$out['body_class'] = (string) self::get_attr( $token, 'class' );
					$out['body_style'] = (string) self::get_attr( $token, 'style' );
				}
			} elseif ( 'head' === $zone || ( 'pre' === $zone && $has_tag ) ) {
				if ( in_array( $name, array( 'link', 'style', 'script' ), true ) ) {
					$out['head'] .= $token . "\n";
				}
			} elseif ( 'body' === $zone || ( 'pre' === $zone && ! $has_tag && 'html' !== $name ) ) {
				$body[] = $token;
				continue;
			}
		}

		$out['nodes'] = self::nodes( $body, $out['scripts'] );
		return $out;
	}

	/** Direct children of an element, given its full outer HTML. */
	public static function children( $outer_html ) {
		$tokens = self::tokenize( $outer_html );
		$inner  = array();
		$last   = count( $tokens ) - 1;
		while ( $last > 1 && ( 0 === $last % 2 || '/' !== substr( $tokens[ $last ], 1, 1 ) ) ) {
			$last--;
		}
		$first = 1;
		for ( $i = $first + 1; $i < $last; $i++ ) {
			$inner[] = $tokens[ $i ];
		}
		// Re-align so text stays on even positions for nodes().
		$scripts = '';
		return self::nodes( self::realign( $inner ), $scripts );
	}

	private static function realign( $tokens ) {
		return self::tokenize( implode( '', $tokens ) );
	}

	/**
	 * @return array<int,array{tag:string,open:string,html:string}>
	 */
	private static function nodes( $tokens, &$scripts ) {
		$tokens = self::realign( $tokens );
		$nodes  = array();
		$depth  = 0;
		$chunk  = '';
		$open   = '';

		$flush = static function () use ( &$nodes, &$chunk, &$open ) {
			if ( '' !== trim( $chunk ) ) {
				$nodes[] = array(
					'tag'  => self::tag_name( $open ),
					'open' => $open,
					'html' => trim( $chunk ),
				);
			}
			$chunk = '';
			$open  = '';
		};

		foreach ( $tokens as $i => $token ) {
			if ( 0 === $i % 2 ) {
				if ( 0 === $depth && '' === self::text_value( $token ) ) {
					continue;
				}
				$chunk .= $token;
				continue;
			}
			$name = self::tag_name( $token );
			if ( 'script' === $name ) {
				$scripts .= $token . "\n";
				continue;
			}
			if ( '' === $name ) {
				continue;
			}
			$closing = '/' === $token[1];
			$leaf    = in_array( $name, self::VOID, true ) || in_array( $name, self::OPAQUE, true ) || '/>' === substr( $token, -2 );

			if ( 0 === $depth && ! $closing ) {
				$flush();
				$open = $token;
			}
			$chunk .= $token;
			if ( $closing ) {
				$depth = max( 0, $depth - 1 );
			} elseif ( ! $leaf ) {
				$depth++;
			}
			if ( 0 === $depth ) {
				$flush();
			}
		}
		$flush();
		return $nodes;
	}
}
