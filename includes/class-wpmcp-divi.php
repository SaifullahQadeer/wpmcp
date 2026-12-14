<?php
/**
 * Divi: reading a layout and changing its words (both in Free).
 *
 * Writing or rearranging a whole layout is the Pro add-on's wp_set_divi. The text editor here only ever
 * touches words: in Divi 4, the text inside a module and a short list of text attributes; in Divi 5, the
 * text kept in a module's "innerContent". Everything else is carried over byte for byte.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class WPMCP_Divi {
	const DIVI_SECTIONS = array( 'et_pb_section', 'et_pb_fullwidth_section', 'et_pb_specialty_section' );
	const DIVI_META     = array( '_et_pb_use_builder', '_et_pb_built_for_post_type', '_et_pb_old_content' );
	const MAX_REPLACE   = 20;
	const MAX_LENGTH    = 20000;

	/** Divi 4 shortcode attributes that hold words a visitor reads. */
	const TEXT_ATTRS = array( 'title', 'subhead', 'heading', 'button_text', 'button_one_text', 'button_two_text', 'author', 'job_title', 'company_name', 'sum', 'frequency', 'subtitle' );

	/** Modules whose content is code, not words. */
	const CODE_MODULES = array( 'et_pb_code', 'et_pb_fullwidth_code', 'divi/code', 'divi/fullwidth-code' );

	public static function divi_info() {
		$theme   = wp_get_theme();
		$parent  = $theme->parent() ? $theme->parent() : $theme;
		$is_theme = 'Divi' === $parent->get_template();
		$active  = defined( 'ET_BUILDER_VERSION' ) || $is_theme;
		$version = defined( 'ET_BUILDER_VERSION' ) ? (string) ET_BUILDER_VERSION : ( $is_theme ? (string) $parent->get( 'Version' ) : '' );
		return array(
			'active'     => $active,
			'version'    => $version,
			'source'     => $active ? ( $is_theme ? 'theme' : 'plugin' ) : null,
			'generation' => $active ? ( (int) $version >= 5 ? 'v5-blocks' : 'v4-shortcodes' ) : null,
		);
	}

	/* ----------------------------------------------------------------- */
	/* Divi 4 (shortcodes)                                               */
	/* ----------------------------------------------------------------- */

	/**
	 * Split Divi shortcode content into its top-level sections and check nesting.
	 *
	 * @return array{sections:array<int,array{tag:string,raw:string}>,stray:string}|WP_Error
	 */
	public static function divi_sections( $content ) {
		preg_match_all( '/\[(\/?)(et_pb_[a-z0-9_]+)(?:\s[^\]]*?)?(\/)?\]/i', $content, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		$stack = array();
		$sections = array();
		$cursor = 0;
		$stray  = '';
		foreach ( $m as $tag ) {
			$whole   = $tag[0][0];
			$pos     = $tag[0][1];
			$closing = '' !== $tag[1][0];
			$name    = strtolower( $tag[2][0] );
			$self    = isset( $tag[3] ) && '/' === $tag[3][0];
			if ( $self ) { continue; }
			if ( ! $closing ) {
				if ( ! $stack ) {
					if ( ! in_array( $name, self::DIVI_SECTIONS, true ) ) { return new WP_Error( 'wpmcp_divi_structure', sprintf( 'Top-level [%s] found. Divi layouts must start with a section ([et_pb_section]).', $name ), array( 'status' => 400 ) ); }
					$stray .= substr( $content, $cursor, $pos - $cursor );
					$start = $pos;
				}
				$stack[] = $name;
				continue;
			}
			if ( ! $stack || array_pop( $stack ) !== $name ) { return new WP_Error( 'wpmcp_divi_unbalanced', sprintf( 'The closing [/%s] does not match an open shortcode. Close them in the reverse order they were opened.', $name ), array( 'status' => 400 ) ); }
			if ( ! $stack ) {
				$end        = $pos + strlen( $whole );
				$sections[] = array( 'tag' => $name, 'raw' => substr( $content, $start, $end - $start ) );
				$cursor     = $end;
			}
		}
		if ( $stack ) { return new WP_Error( 'wpmcp_divi_unbalanced', sprintf( 'The shortcode [%s] is never closed.', end( $stack ) ), array( 'status' => 400 ) ); }
		return array( 'sections' => $sections, 'stray' => trim( $stray . substr( $content, $cursor ) ) );
	}

	public static function divi_gate( $post_id ) {
		$post = get_post( (int) $post_id );
		if ( ! $post ) { return WPMCP_Blocks::not_found(); }
		$info = self::divi_info();
		if ( $info['active'] && 'v5-blocks' === $info['generation'] ) {
			return new WP_Error( 'wpmcp_divi5', 'This site runs Divi 5, which stores layouts as blocks. Use wp_get_blocks and wp_set_blocks instead.', array( 'status' => 400 ) );
		}
		return $post;
	}

	public static function get_divi( $post_id, $args = array() ) {
		$post = self::divi_gate( $post_id );
		if ( is_wp_error( $post ) ) { return $post; }
		$parsed = self::divi_sections( $post->post_content );
		$base   = array( 'id' => $post->ID, 'builder' => WPMCP_Blocks::builder_for( $post->ID ), 'divi' => self::divi_info() );
		if ( is_wp_error( $parsed ) ) {
			return $base + array( 'view' => 'unparsed', 'problem' => $parsed->get_error_message(), 'content' => $post->post_content );
		}
		$sections = $parsed['sections'];
		if ( ! empty( $args['summary'] ) ) {
			$rows = array();
			foreach ( $sections as $i => $section ) {
				$rows[] = array(
					'index'   => $i,
					'type'    => $section['tag'],
					'rows'    => preg_match_all( '/\[et_pb_row[\s\]_]/i', $section['raw'] ) ?: 0,
					'modules' => max( 0, preg_match_all( '/\[(et_pb_(?!section|fullwidth_section|specialty_section|row|row_inner|column|column_inner)[a-z0-9_]+)[\s\]]/i', $section['raw'] ) ),
					'text'    => WPMCP_Blocks::excerpt( preg_replace( '/\[[^\]]*\]/', ' ', $section['raw'] ) ),
					'chars'   => strlen( $section['raw'] ),
				);
			}
			return $base + array( 'view' => 'summary', 'sections' => $rows, 'stray_content' => '' !== $parsed['stray'] );
		}
		if ( isset( $args['index'] ) && '' !== $args['index'] ) {
			$i = (int) $args['index'];
			if ( ! isset( $sections[ $i ] ) ) { return new WP_Error( 'wpmcp_bad_index', sprintf( 'Section index %d does not exist. This page has %d sections.', $i, count( $sections ) ), array( 'status' => 400 ) ); }
			return $base + array( 'view' => 'section', 'index' => $i, 'content' => $sections[ $i ]['raw'] );
		}
		return $base + array( 'view' => 'full', 'sections_count' => count( $sections ), 'content' => $post->post_content );
	}

	/* ----------------------------------------------------------------- */
	/* Text only                                                         */
	/* ----------------------------------------------------------------- */

	private static function bad( $message ) {
		return new WP_Error( 'wpmcp_divi_text', $message, array( 'status' => 400 ) );
	}

	/** Replace inside the words of a piece of HTML, never inside a tag or a shortcode. */
	private static function replace_words( $html, $find, $with, &$count ) {
		$parts = preg_split( '/(<[^>]*>|\[[^\]]*\])/', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		foreach ( $parts as $i => $part ) {
			if ( $i % 2 || false === strpos( $part, $find ) ) { continue; } // Odd pieces are the tags and shortcodes.
			$count += substr_count( $part, $find );
			$parts[ $i ] = str_replace( $find, $with, $part );
		}
		return implode( '', $parts );
	}

	/** Divi keeps quotes, brackets and backslashes in attributes as these codes. */
	private static function attr_decode( $value ) {
		return str_replace( array( '%22', '%91', '%93', '%92' ), array( '"', '[', ']', '\\' ), $value );
	}

	private static function attr_encode( $value ) {
		return str_replace( array( '\\', '"', '[', ']' ), array( '%92', '%22', '%91', '%93' ), $value );
	}

	/** One replacement over Divi 4 shortcodes. */
	private static function replace_shortcodes( $content, $find, $with, &$count ) {
		// Text attributes, inside each opening tag.
		$content = preg_replace_callback( '/\[et_pb_[a-z0-9_]+\s[^\]]*\]/i', function ( $tag ) use ( $find, $with, &$count ) {
			return preg_replace_callback( '/(\s)([a-z0-9_]+)="([^"]*)"/i', function ( $m ) use ( $find, $with, &$count ) {
				if ( ! in_array( strtolower( $m[2] ), self::TEXT_ATTRS, true ) ) { return $m[0]; }
				$old = self::attr_decode( $m[3] );
				if ( false === strpos( $old, $find ) ) { return $m[0]; }
				$found = 0;
				$new   = self::replace_words( $old, $find, wp_strip_all_tags( $with ), $found );
				if ( ! $found ) { return $m[0]; }
				$count += $found;
				return $m[1] . $m[2] . '="' . self::attr_encode( $new ) . '"';
			}, $tag[0] );
		}, $content );

		// The text a module wraps: what lies between its opening and closing tag, with no other module inside.
		return preg_replace_callback( '/(\[(et_pb_[a-z0-9_]+)(?:\s[^\]]*)?\])((?:(?!\[\/?et_pb_).)*)(\[\/\2\])/is', function ( $m ) use ( $find, $with, &$count ) {
			if ( in_array( strtolower( $m[2] ), self::CODE_MODULES, true ) ) { return $m[0]; }
			return $m[1] . self::replace_words( $m[3], $find, $with, $count ) . $m[4];
		}, $content );
	}

	/** Change text inside a decoded Divi 5 "innerContent" tree. */
	private static function walk_inner( &$node, $key, $find, $with, &$count ) {
		if ( is_object( $node ) || is_array( $node ) ) {
			foreach ( $node as $k => &$child ) {
				self::walk_inner( $child, is_int( $k ) ? $key : (string) $k, $find, $with, $count );
			}
			unset( $child );
			return;
		}
		if ( is_string( $node ) && in_array( $key, array( 'value', 'text', 'title', 'content' ), true ) ) {
			$node = self::replace_words( $node, $find, $with, $count );
		}
	}

	private static function walk_attrs( &$node, $find, $with, &$count ) {
		if ( ! is_object( $node ) && ! is_array( $node ) ) { return; }
		foreach ( $node as $k => &$child ) {
			if ( 'innerContent' === $k ) { self::walk_inner( $child, 'innerContent', $find, $with, $count ); } else { self::walk_attrs( $child, $find, $with, $count ); }
		}
		unset( $child );
	}

	/** One replacement over Divi 5 blocks. Only the comments of blocks whose words change are rewritten. */
	private static function replace_blocks( $content, $find, $with, &$count ) {
		return preg_replace_callback( '/(<!--\s+wp:(divi\/[a-z0-9_-]+)\s+)(\{(?:(?!-->).)*\})(\s+\/?-->)/s', function ( $m ) use ( $find, $with, &$count ) {
			if ( in_array( $m[2], self::CODE_MODULES, true ) ) { return $m[0]; }
			$attrs = json_decode( $m[3] ); // Objects stay objects, so an empty {} is not turned into [].
			if ( null === $attrs ) { return $m[0]; }
			$found = 0;
			self::walk_attrs( $attrs, $find, $with, $found );
			if ( ! $found ) { return $m[0]; }
			$count += $found;
			return $m[1] . serialize_block_attributes( $attrs ) . $m[4];
		}, $content );
	}

	/** wp_edit_divi_text: find and replace words on a Divi page. */
	public static function edit_text( $post_id, $args ) {
		$post = get_post( (int) $post_id );
		if ( ! $post ) { return WPMCP_Blocks::not_found(); }
		$content = $post->post_content;
		$blocks  = (bool) preg_match( '/<!--\s+wp:divi\//', $content );
		if ( ! $blocks && ( 'on' !== get_post_meta( $post->ID, '_et_pb_use_builder', true ) || false === strpos( $content, '[et_pb_' ) ) ) {
			return self::bad( 'This page has no Divi layout. Use wp_update_content for pages that are not built with a page builder.' );
		}
		$replace = isset( $args['replace'] ) ? $args['replace'] : array();
		if ( ! is_array( $replace ) || ! $replace ) { return self::bad( 'Give replace: a list of {"find":"old words","replace":"new words"}.' ); }
		if ( count( $replace ) > self::MAX_REPLACE ) { return self::bad( sprintf( 'At most %d replacements per call.', self::MAX_REPLACE ) ); }

		$changes = array();
		foreach ( array_values( $replace ) as $i => $rule ) {
			if ( ! is_array( $rule ) || ! isset( $rule['find'], $rule['replace'] ) || ! is_string( $rule['find'] ) || '' === $rule['find'] || ! is_scalar( $rule['replace'] ) || mb_strlen( $rule['find'] ) > 2000 || mb_strlen( (string) $rule['replace'] ) > self::MAX_LENGTH ) {
				return self::bad( sprintf( 'Replacement %d must look like {"find":"old words","replace":"new words"}.', $i + 1 ) );
			}
			$find = $rule['find'];
			$with = wp_kses_post( (string) $rule['replace'] );
			if ( preg_match( '/[<>\[\]]/', $find ) || preg_match( '/[\[\]]/', $with ) ) {
				return self::bad( sprintf( 'Replacement %d: only words can be changed, so "find" cannot hold < > [ ] and "replace" cannot hold [ ].', $i + 1 ) );
			}
			$count   = 0;
			$content = $blocks ? self::replace_blocks( $content, $find, $with, $count ) : self::replace_shortcodes( $content, $find, $with, $count );
			if ( null === $content ) { return self::bad( 'This layout is too large to search safely, so nothing was saved.' ); }
			if ( 0 === $count ) { return self::bad( sprintf( 'Replacement %d: "%s" was not found in the text of this page.', $i + 1, WPMCP_Blocks::excerpt( $find, 80 ) ) ); }
			$changes[] = array( 'find' => WPMCP_Blocks::excerpt( $find, 80 ), 'replace' => WPMCP_Blocks::excerpt( $with, 80 ), 'times' => $count );
		}

		if ( $content === $post->post_content ) { return array( 'ok' => true, 'id' => $post->ID, 'changed' => 0, 'note' => 'The text was already what you asked for. Nothing changed.' ); }
		if ( ! empty( $args['dry_run'] ) ) { return array( 'ok' => true, 'dry_run' => true, 'id' => $post->ID, 'replacements' => $changes ); }

		$total = array_sum( array_column( $changes, 'times' ) );
		$saved = WPMCP_Blocks::save_content( $post->ID, $content, array(), 'wp_edit_divi_text', sprintf( 'Changed text in %d place(s) on a Divi page', $total ) );
		if ( is_wp_error( $saved ) ) { return $saved; }
		WPMCP_Blocks::finish_save( $saved );
		WPMCP_Cache::clear_post_caches( $post->ID );
		return array( 'ok' => true, 'id' => $post->ID, 'changed' => $total, 'replacements' => $changes, 'link' => get_permalink( $post->ID ), 'note' => 'Only text was changed. The layout is exactly as it was.' );
	}

	public static function tools_spec() {
		return array(
			array(
				'name'        => 'wp_get_divi',
				'title'       => 'Read a Divi layout',
				'description' => 'Read a page built with the Divi Builder (Divi 4 shortcodes). Start with summary=true for a numbered outline of the sections (rows, modules, text), then read one with index=N. Without arguments it returns the whole shortcode content. On Divi 5 sites use wp_get_blocks instead.',
				'inputSchema' => WPMCP_MCP::obj( array(
					'id'      => array( 'type' => 'integer', 'description' => 'Post or page ID.' ),
					'summary' => array( 'type' => 'boolean', 'description' => 'Return an outline of the sections only.' ),
					'index'   => array( 'type' => 'integer', 'description' => 'Return one section.' ),
				), array( 'id' ) ),
				'annotations' => WPMCP_MCP::ann( 'Read a Divi layout', true, false, true ),
			),
			array(
				'name'        => 'wp_edit_divi_text',
				'title'       => 'Change text on a Divi page',
				'description' => 'Change words on a Divi page without touching its layout: find and replace inside module text and headings, button labels and similar text fields. Read the page with wp_get_divi first (on Divi 5, wp_get_blocks) and copy the words exactly. Nothing else can be changed, and nothing is saved if a "find" is not there. Use dry_run to preview. It is recorded in the history.',
				'inputSchema' => WPMCP_MCP::obj( array(
					'id'      => array( 'type' => 'integer', 'description' => 'Post or page ID.' ),
					'replace' => array( 'type' => 'array', 'items' => WPMCP_MCP::obj( array( 'find' => array( 'type' => 'string' ), 'replace' => array( 'type' => 'string' ) ), array( 'find', 'replace' ) ), 'description' => 'Words to find and what to put instead.' ),
					'dry_run' => array( 'type' => 'boolean', 'description' => 'Report what would change without saving.' ),
				), array( 'id', 'replace' ) ),
				'annotations' => WPMCP_MCP::ann( 'Change text on a Divi page', false, true, false ),
			),
		);
	}
}
