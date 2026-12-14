<?php
/**
 * The block editor (Gutenberg), and working out which editor built a page.
 *
 * Block pages are edited as markup, which is what a language model handles best. Writes are checked
 * first so a malformed layout is refused instead of saved, and every write goes through the change
 * history so it can be rolled back.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class WPMCP_Blocks {

	/** Everything wp_ping reports about editors. */
	public static function environment() {
		$theme = wp_get_theme();
		return array(
			'gutenberg' => array( 'active' => true, 'block_theme' => function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ),
			'divi'      => WPMCP_Divi::divi_info(),
			'theme'     => array( 'name' => $theme->get( 'Name' ), 'version' => $theme->get( 'Version' ) ),
		);
	}

	/** Which editor built this post: elementor, divi, gutenberg or classic. */
	public static function builder_for( $post_id ) {
		if ( 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true ) ) { return 'elementor'; }
		if ( 'on' === get_post_meta( $post_id, '_et_pb_use_builder', true ) ) { return 'divi'; }
		$post = get_post( $post_id );
		return $post && function_exists( 'has_blocks' ) && has_blocks( $post->post_content ) ? 'gutenberg' : 'classic';
	}

	public static function not_found() {
		return new WP_Error( 'wpmcp_not_found', 'Post not found.', array( 'status' => 404 ) );
	}

	public static function excerpt( $html, $max = 90 ) {
		$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $html ) ) );
		return mb_strlen( $text ) > $max ? mb_substr( $text, 0, $max - 1 ) . '…' : $text;
	}

	/** Rewrite a post's content through the history, so the change can be rolled back. */
	public static function save_content( $post_id, $content, $meta, $tool, $summary ) {
		$scope   = array( 'fields' => array( 'post_content' ), 'meta' => $meta, 'terms' => array(), 'thumbnail' => false );
		$history = WPMCP_History::begin_state( $post_id, $scope );
		$result  = wp_update_post( wp_slash( array( 'ID' => $post_id, 'post_content' => $content ) ), true );
		if ( is_wp_error( $result ) ) { return $result; }
		return $history ? array( $history, $tool, $summary ) : array( null, $tool, $summary );
	}

	public static function finish_save( $saved ) {
		if ( $saved[0] ) { WPMCP_History::finish_state( $saved[0], $saved[1], $saved[2] ); }
	}

	/**
	 * Writing blocks must not be a way round the plan: without Elementor and Divi layouts (Pro), a page
	 * built with either is left alone, force or not, and Divi's own blocks cannot be written.
	 *
	 * @return WP_Error|null
	 */
	private static function layout_refusal( $builder, $markup ) {
		if ( WPMCP_Plans::at_least( 'pro' ) ) { return null; }
		if ( in_array( $builder, array( 'elementor', 'divi' ), true ) ) {
			return new WP_Error( 'wpmcp_plan', WPMCP_Plans::upgrade_text( 'pro', sprintf( 'Changing the layout of a %s page', ucfirst( $builder ) ) ) . sprintf( ' To change words on it use %s.', 'elementor' === $builder ? 'wp_edit_elementor_text' : 'wp_edit_divi_text' ), array( 'status' => 403 ) );
		}
		if ( false !== stripos( $markup, '[et_pb_' ) || preg_match( '/<!--\s+\/?wp:divi\//i', $markup ) ) {
			return new WP_Error( 'wpmcp_plan', WPMCP_Plans::upgrade_text( 'pro', 'Writing Divi layouts' ), array( 'status' => 403 ) );
		}
		return null;
	}

	/* ----------------------------------------------------------------- */
	/* Gutenberg                                                         */
	/* ----------------------------------------------------------------- */

	public static function list_block_types( $search = '', $limit = 60 ) {
		$all = WP_Block_Type_Registry::get_instance()->get_all_registered();
		$out = array();
		foreach ( $all as $name => $type ) {
			if ( '' !== $search && false === stripos( $name . ' ' . (string) $type->title, $search ) ) { continue; }
			$out[] = array(
				'name'       => $name,
				'title'      => (string) $type->title,
				'category'   => (string) $type->category,
				'attributes' => array_slice( array_keys( (array) $type->attributes ), 0, 25 ),
			);
			if ( count( $out ) >= $limit ) { break; }
		}
		return array( 'registered' => count( $all ), 'shown' => count( $out ), 'blocks' => $out );
	}

	/** Top-level blocks of a post, without the blank-line filler between them. */
	private static function top_blocks( $content ) {
		return array_values( array_filter( parse_blocks( $content ), function ( $b ) { return null !== $b['blockName'] || '' !== trim( $b['innerHTML'] ); } ) );
	}

	private static function describe( $block, $depth ) {
		$out = array( 'name' => $block['blockName'] ? $block['blockName'] : 'core/freeform', 'attrs' => (object) $block['attrs'], 'text' => self::excerpt( $block['innerHTML'] ) );
		if ( $block['innerBlocks'] ) {
			$out['inner_blocks'] = $depth > 0 ? array_map( function ( $b ) use ( $depth ) { return self::describe( $b, $depth - 1 ); }, $block['innerBlocks'] ) : count( $block['innerBlocks'] );
		}
		return $out;
	}

	public static function get_blocks( $post_id, $args = array() ) {
		$post = get_post( (int) $post_id );
		if ( ! $post ) { return self::not_found(); }
		$top  = self::top_blocks( $post->post_content );
		$base = array( 'id' => $post->ID, 'builder' => self::builder_for( $post->ID ), 'top_level_blocks' => count( $top ) );

		if ( ! empty( $args['summary'] ) ) {
			$rows = array();
			foreach ( $top as $i => $block ) {
				$rows[] = array(
					'index'        => $i,
					'name'         => $block['blockName'] ? $block['blockName'] : 'core/freeform',
					'attrs'        => array_slice( array_keys( $block['attrs'] ), 0, 8 ),
					'text'         => self::excerpt( serialize_block( $block ) ),
					'inner_blocks' => count( $block['innerBlocks'] ),
					'markup_chars' => strlen( serialize_block( $block ) ),
				);
			}
			return $base + array( 'view' => 'summary', 'blocks' => $rows );
		}
		if ( isset( $args['index'] ) && '' !== $args['index'] ) {
			$i = (int) $args['index'];
			if ( ! isset( $top[ $i ] ) ) { return new WP_Error( 'wpmcp_bad_index', sprintf( 'Block index %d does not exist. This post has %d top-level blocks.', $i, count( $top ) ), array( 'status' => 400 ) ); }
			$depth = isset( $args['depth'] ) ? max( 0, (int) $args['depth'] ) : 3;
			return $base + array( 'view' => 'block', 'index' => $i, 'markup' => serialize_block( $top[ $i ] ), 'structure' => self::describe( $top[ $i ], $depth ) );
		}
		return $base + array( 'view' => 'full', 'markup' => $post->post_content );
	}

	/**
	 * Check block markup before it is saved: every block comment must be closed in
	 * order and its attributes must be valid JSON. Unbalanced markup would show as
	 * "unexpected or invalid content" in the editor.
	 *
	 * @return true|WP_Error
	 */
	public static function validate_blocks( $markup ) {
		preg_match_all( '/<!--\s+(\/)?wp:([a-z][a-z0-9_-]*(?:\/[a-z][a-z0-9_-]*)?)(?:\s+(\{.*?\}))?\s*(\/)?-->/s', $markup, $m, PREG_SET_ORDER );
		$stack = array();
		foreach ( $m as $tag ) {
			$closing = '/' === $tag[1];
			$self    = isset( $tag[4] ) && '/' === $tag[4];
			if ( ! empty( $tag[3] ) && null === json_decode( $tag[3], true ) ) {
				return new WP_Error( 'wpmcp_bad_block_attrs', sprintf( 'The attributes of a %s block are not valid JSON.', $tag[2] ), array( 'status' => 400 ) );
			}
			if ( $self ) { continue; }
			if ( ! $closing ) { $stack[] = $tag[2]; continue; }
			if ( ! $stack || array_pop( $stack ) !== $tag[2] ) {
				return new WP_Error( 'wpmcp_unbalanced_blocks', sprintf( 'The closing comment for wp:%s does not match an open block. Close blocks in the reverse order they were opened.', $tag[2] ), array( 'status' => 400 ) );
			}
		}
		if ( $stack ) { return new WP_Error( 'wpmcp_unbalanced_blocks', sprintf( 'The block wp:%s is never closed.', end( $stack ) ), array( 'status' => 400 ) ); }
		return true;
	}

	/** Combine existing and new top-level items by mode. Shared by Gutenberg and Divi. */
	public static function combine( $existing, $incoming, $mode, $index ) {
		if ( 'append' === $mode ) { return array_merge( $existing, $incoming ); }
		if ( 'prepend' === $mode ) { return array_merge( $incoming, $existing ); }
		if ( 'insert' === $mode ) {
			if ( $index < 0 || $index > count( $existing ) ) { return new WP_Error( 'wpmcp_bad_index', sprintf( 'Insert index %d is out of range (0-%d).', $index, count( $existing ) ), array( 'status' => 400 ) ); }
			return array_merge( array_slice( $existing, 0, $index ), $incoming, array_slice( $existing, $index ) );
		}
		if ( 'replace_item' === $mode ) {
			if ( ! isset( $existing[ $index ] ) ) { return new WP_Error( 'wpmcp_bad_index', sprintf( 'Index %d does not exist. There are %d top-level items.', $index, count( $existing ) ), array( 'status' => 400 ) ); }
			return array_merge( array_slice( $existing, 0, $index ), $incoming, array_slice( $existing, $index + 1 ) );
		}
		return $incoming;
	}

	public static function set_blocks( $post_id, $markup, $args = array() ) {
		$post = get_post( (int) $post_id );
		if ( ! $post ) { return self::not_found(); }
		if ( ! is_string( $markup ) || '' === trim( $markup ) ) { return new WP_Error( 'wpmcp_missing_arg', 'Provide "content" as block markup.', array( 'status' => 400 ) ); }
		$builder = self::builder_for( $post->ID );
		$blocked = self::layout_refusal( $builder, $markup );
		if ( is_wp_error( $blocked ) ) { return $blocked; }
		if ( in_array( $builder, array( 'elementor', 'divi' ), true ) && empty( $args['force'] ) ) {
			return new WP_Error( 'wpmcp_wrong_builder', sprintf( 'This page is built with %s. Use %s, or pass force=true to overwrite it with blocks.', ucfirst( $builder ), 'elementor' === $builder ? 'wp_set_elementor' : 'wp_set_divi' ), array( 'status' => 400 ) );
		}
		$valid = self::validate_blocks( $markup );
		if ( is_wp_error( $valid ) ) { return $valid; }

		$mode  = isset( $args['mode'] ) ? (string) $args['mode'] : 'replace';
		$mode  = 'replace_block' === $mode ? 'replace_item' : $mode;
		if ( ! in_array( $mode, array( 'replace', 'append', 'prepend', 'insert', 'replace_item' ), true ) ) { return new WP_Error( 'wpmcp_bad_mode', 'mode must be replace, append, prepend, insert or replace_block.', array( 'status' => 400 ) ); }
		$index = isset( $args['index'] ) ? (int) $args['index'] : 0;

		$incoming = self::top_blocks( $markup );
		$combined = self::combine( self::top_blocks( $post->post_content ), $incoming, $mode, $index );
		if ( is_wp_error( $combined ) ) { return $combined; }
		$content  = implode( "\n\n", array_map( 'serialize_block', $combined ) );

		$warnings = array();
		$registry = WP_Block_Type_Registry::get_instance();
		foreach ( $incoming as $block ) {
			if ( $block['blockName'] && ! $registry->is_registered( $block['blockName'] ) ) { $warnings[] = sprintf( 'Block %s is not registered on this site, so the editor will show it as missing.', $block['blockName'] ); }
			if ( null === $block['blockName'] ) { $warnings[] = 'Some content is outside any block and will appear as a Classic block.'; }
		}

		$saved = self::save_content( $post->ID, $content, array(), 'wp_set_blocks', sprintf( 'Changed the block content (%s)', $mode ) );
		if ( is_wp_error( $saved ) ) { return $saved; }
		self::finish_save( $saved );
		WPMCP_Cache::clear_post_caches( $post->ID );
		return array( 'ok' => true, 'id' => $post->ID, 'mode' => $mode, 'top_level_blocks' => count( $combined ), 'warnings' => array_values( array_unique( $warnings ) ), 'link' => get_permalink( $post->ID ) );
	}

	public static function tools_spec() {
		return array(
			array(
				'name'        => 'wp_list_block_types',
				'title'       => 'List block types',
				'description' => 'List the Gutenberg blocks registered on this site (name, title, category, attribute names). Use it to check a block exists before writing markup that uses it.',
				'inputSchema' => WPMCP_MCP::obj( array(
					'search' => array( 'type' => 'string', 'description' => 'Filter by name or title, e.g. "button".' ),
					'limit'  => array( 'type' => 'integer', 'description' => 'Maximum blocks to return (default 60).' ),
				) ),
				'annotations' => WPMCP_MCP::ann( 'List block types', true, false, true ),
			),
			array(
				'name'        => 'wp_get_blocks',
				'title'       => 'Read block editor content',
				'description' => 'Read a post or page built with the block editor (Gutenberg) as block markup. Start with summary=true for a numbered outline of the top-level blocks, then read one with index=N. Without arguments it returns the whole markup, which can be large. Check "builder" in the result: elementor and divi pages have their own tools.',
				'inputSchema' => WPMCP_MCP::obj( array(
					'id'      => array( 'type' => 'integer', 'description' => 'Post or page ID.' ),
					'summary' => array( 'type' => 'boolean', 'description' => 'Return an outline of the top-level blocks only.' ),
					'index'   => array( 'type' => 'integer', 'description' => 'Return one top-level block (markup and structure).' ),
					'depth'   => array( 'type' => 'integer', 'description' => 'How many levels of inner blocks to describe with index (default 3).' ),
				), array( 'id' ) ),
				'annotations' => WPMCP_MCP::ann( 'Read block editor content', true, false, true ),
			),
			array(
				'name'        => 'wp_set_blocks',
				'title'       => 'Write block editor content',
				'description' => 'Write block markup (for example <!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->) to a post or page. The markup is checked first: every block must be closed in order and its attributes must be valid JSON, otherwise nothing is saved. mode: replace (default, the whole content), append, prepend, insert (before index), or replace_block (the top-level block at index). Registered-block warnings are returned. Pages built with Elementor or Divi are refused unless force=true.',
				'inputSchema' => WPMCP_MCP::obj( array(
					'id'      => array( 'type' => 'integer', 'description' => 'Post or page ID.' ),
					'content' => array( 'type' => 'string', 'description' => 'Block markup.' ),
					'mode'    => array( 'type' => 'string', 'enum' => array( 'replace', 'append', 'prepend', 'insert', 'replace_block' ), 'description' => 'How to combine with the existing content (default replace).' ),
					'index'   => array( 'type' => 'integer', 'description' => 'Top-level block position for insert and replace_block.' ),
					'force'   => array( 'type' => 'boolean', 'description' => 'Write blocks over an Elementor or Divi page.' ),
				), array( 'id', 'content' ) ),
				'annotations' => WPMCP_MCP::ann( 'Write block editor content', false, true, false ),
			),
		);
	}
}
