<?php
/**
 * Core business logic for WP MCP.
 *
 * All content/media/Elementor operations live here as static methods so they
 * can be shared by BOTH the REST controller and the embedded MCP server.
 * Each method returns a plain array on success or a WP_Error on failure.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPMCP_Core {

	/* ----------------------------------------------------------------- */
	/* Formatting helpers                                                */
	/* ----------------------------------------------------------------- */

	public static function format_post( $post, $include_body = false, $include_elementor = true ) {
		$data = array(
			'id'             => $post->ID,
			'type'           => $post->post_type,
			'title'          => get_the_title( $post ),
			'slug'           => $post->post_name,
			'status'         => $post->post_status,
			'link'           => get_permalink( $post ),
			'edit_link'      => get_edit_post_link( $post->ID, 'raw' ),
			'parent'         => (int) $post->post_parent,
			'menu_order'     => (int) $post->menu_order,
			'author'         => (int) $post->post_author,
			'date'           => $post->post_date_gmt,
			'modified'       => $post->post_modified_gmt,
			'featured_media' => (int) get_post_thumbnail_id( $post->ID ),
			'builder'        => self::builder_of( $post->ID ),
		);

		if ( $include_body ) {
			$data['content'] = $post->post_content;
			$data['excerpt'] = $post->post_excerpt;
			$data['meta']    = self::get_public_meta( $post->ID );

			$el = WPMCP_Elementor::get_data( $post->ID );
			if ( $include_elementor ) {
				$data['elementor'] = $el;
			} else {
				// Summary only. A full Elementor tree can blow past the host's
				// tool-result size cap on its own.
				$data['elementor'] = array(
					'has_elementor'  => $el['has_elementor'],
					'edit_mode'      => $el['edit_mode'],
					'elements_count' => $el['elements_count'],
					'raw_size'       => $el['raw_size'],
					'note'           => 'Omitted. Read it with wp_get_elementor (start with summary=true).',
				);
			}
		}

		return $data;
	}

	/** elementor, divi, gutenberg or classic. */
	public static function builder_of( $post_id ) {
		$builder = 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true ) ? 'elementor' : null;
		if ( ! $builder ) {
			$post    = get_post( $post_id );
			$builder = $post && function_exists( 'has_blocks' ) && has_blocks( $post->post_content ) ? 'gutenberg' : 'classic';
		}
		return apply_filters( 'wpmcp_builder_for', 'elementor' === $builder ? $builder : WPMCP_Blocks::builder_for( $post_id ), $post_id );
	}

	public static function get_public_meta( $post_id ) {
		$all = get_post_meta( $post_id );
		$out = array();
		foreach ( $all as $key => $values ) {
			if ( in_array( $key, array( '_elementor_data', '_elementor_css' ), true ) ) {
				continue;
			}
			if ( '_' === substr( $key, 0, 1 ) ) {
				continue;
			}
			$out[ $key ] = ( 1 === count( $values ) ) ? maybe_unserialize( $values[0] ) : array_map( 'maybe_unserialize', $values );
		}
		return $out;
	}

	private static function apply_meta( $post_id, $meta ) {
		if ( ! is_array( $meta ) ) {
			return;
		}
		foreach ( $meta as $key => $value ) {
			if ( ! is_string( $key ) || '' === $key ) {
				continue;
			}
			update_post_meta( $post_id, $key, wp_slash( $value ) );
		}
	}

	/** Taxonomies Free may use. Pro lifts the limit (returns null). */
	public static function allowed_taxonomies() {
		return WPMCP_Plans::at_least( 'pro' ) ? null : array( 'category', 'post_tag' );
	}

	/** Post types Free may use. Pro lifts the limit (returns null). */
	public static function allowed_types() {
		return WPMCP_Plans::at_least( 'pro' ) ? null : array( 'post', 'page' );
	}

	/**
	 * Refuse, before anything is saved, extras the site's plan does not include: a full Elementor tree
	 * (Pro), ACF values (Pro), and taxonomies other than categories and tags (Pro).
	 */
	private static function check_extras( $body, $post_id = 0 ) {
		$layout_data = self::layout_refusal( $body, $post_id );
		if ( $layout_data ) { return $layout_data; }
		if ( isset( $body['elementor'] ) && ! WPMCP_Plans::allows( 'wp_set_elementor' ) ) {
			return new WP_Error( 'wpmcp_plan', WPMCP_Plans::upgrade_text( 'pro', 'Writing an Elementor layout' ) . ' To change words on an Elementor page use wp_edit_elementor_text.', array( 'status' => 403 ) );
		}
		if ( isset( $body['elementor'] ) ) { // The Pro add-on checks the layout against this Elementor before anything is saved.
			$layout = apply_filters( 'wpmcp_layout', self::layout_from( $body['elementor'] ) );
			if ( is_wp_error( $layout ) ) { return $layout; }
		}
		if ( isset( $body['acf'] ) && ! WPMCP_Plans::allows( 'wp_acf_set_values' ) ) {
			return new WP_Error( 'wpmcp_plan', WPMCP_Plans::upgrade_text( 'pro', 'Saving ACF field values' ), array( 'status' => 403 ) );
		}
		$taxonomies = self::allowed_taxonomies();
		if ( null !== $taxonomies && isset( $body['terms'] ) && is_array( $body['terms'] ) ) {
			foreach ( array_keys( $body['terms'] ) as $taxonomy ) {
				if ( ! in_array( $taxonomy, $taxonomies, true ) ) {
					return new WP_Error( 'wpmcp_plan', WPMCP_Plans::upgrade_text( 'pro', sprintf( 'Using the "%s" taxonomy', (string) $taxonomy ) ) . ' Free covers ' . implode( ' and ', $taxonomies ) . '.', array( 'status' => 403 ) );
				}
			}
		}
		return null;
	}

	/** A custom field that holds a page builder's layout or settings. Names are compared as the database would. */
	private static function is_layout_meta( $key ) {
		$name = strtolower( trim( $key ) );
		return 0 === strpos( $name, '_elementor' ) || 0 === strpos( $name, '_et_' );
	}

	/**
	 * Without full layouts (Pro), a page builder's layout cannot be written by another road: not as custom fields,
	 * and not as Divi shortcodes or blocks in the content.
	 *
	 * @return WP_Error|null
	 */
	private static function layout_refusal( $body, $post_id ) {
		if ( WPMCP_Plans::at_least( 'pro' ) ) { return null; }
		$refuse = function ( $text ) { return new WP_Error( 'wpmcp_plan', $text, array( 'status' => 403 ) ); };
		if ( isset( $body['meta'] ) && is_array( $body['meta'] ) ) {
			foreach ( array_keys( $body['meta'] ) as $key ) {
				// The database treats accented and other look-alike letters as equal, so only plain names are accepted.
				if ( preg_match( '/[^\x20-\x7e]/', (string) $key ) ) { return $refuse( 'On the Free plan, custom field names use plain English letters, numbers and symbols only.' ); }
				if ( self::is_layout_meta( (string) $key ) ) { return $refuse( WPMCP_Plans::upgrade_text( 'pro', 'Writing page builder data' ) . ' To change words use wp_edit_elementor_text or wp_edit_divi_text.' ); }
			}
		}
		if ( ! array_key_exists( 'content', $body ) ) { return null; }
		$content = is_string( $body['content'] ) ? $body['content'] : (string) wp_json_encode( $body['content'] );
		if ( false !== stripos( $content, '[et_pb_' ) || preg_match( '/<!--\s+\/?wp:divi\//i', $content ) ) { return $refuse( WPMCP_Plans::upgrade_text( 'pro', 'Writing Divi layouts' ) ); }
		if ( $post_id && 'on' === get_post_meta( $post_id, '_et_pb_use_builder', true ) ) { return $refuse( WPMCP_Plans::upgrade_text( 'pro', 'Changing the layout of a Divi page' ) . ' To change words on it use wp_edit_divi_text.' ); }
		return null;
	}

	/** The element list of an "elementor" argument, which may be the list itself or an object holding it. */
	private static function layout_from( $value ) {
		return is_array( $value ) && isset( $value['elements'] ) ? $value['elements'] : $value;
	}

	/** Saves featured image, meta, terms and the Elementor tree, then lets the Pro add-on save its extras (ACF). Returns their results by name. */
	private static function apply_post_extras( $post_id, $body ) {
		if ( isset( $body['featured_media'] ) ) {
			set_post_thumbnail( $post_id, (int) $body['featured_media'] );
		}
		if ( isset( $body['meta'] ) && is_array( $body['meta'] ) ) {
			self::apply_meta( $post_id, $body['meta'] );
		}
		if ( isset( $body['terms'] ) && is_array( $body['terms'] ) ) {
			foreach ( $body['terms'] as $taxonomy => $terms ) {
				if ( taxonomy_exists( $taxonomy ) ) {
					wp_set_object_terms( $post_id, $terms, $taxonomy, false );
				}
			}
		}
		if ( isset( $body['elementor'] ) ) {
			$elements = apply_filters( 'wpmcp_layout', self::layout_from( $body['elementor'] ) ); // Normalised (ids) by the add-on's check.
			WPMCP_Elementor::set_data( $post_id, is_wp_error( $elements ) ? self::layout_from( $body['elementor'] ) : $elements );
		}
		return (array) apply_filters( 'wpmcp_post_extras', array(), $post_id, $body );
	}

	/** Add the extras' outcomes to a content result: what was set, or why it was not. */
	private static function with_extras( $result, $extras ) {
		foreach ( (array) $extras as $name => $outcome ) {
			$result[ $name ] = is_wp_error( $outcome ) ? array( 'ok' => false, 'error' => $outcome->get_error_message() ) : $outcome;
		}
		return $result;
	}

	/** Post types another plugin manages itself (WooCommerce products and orders): changing them as plain posts would skip its rules. */
	private static function owned_error( $type ) {
		$error = apply_filters( 'wpmcp_owned_type_error', null, $type );
		return is_wp_error( $error ) ? $error : null;
	}

	private static function validate_write_type( $type ) {
		$valid = self::validate_type( $type );
		$owned = self::owned_error( $type );
		return is_wp_error( $valid ) ? $valid : ( $owned ? $owned : true );
	}

	private static function validate_type( $type ) {
		$allowed = self::allowed_types();
		if ( null !== $allowed && ! in_array( $type, $allowed, true ) ) {
			return new WP_Error( 'wpmcp_plan', WPMCP_Plans::upgrade_text( 'pro', sprintf( 'Working with "%s" content', (string) $type ) ) . ' Free covers ' . implode( ' and ', $allowed ) . '.', array( 'status' => 403 ) );
		}
		if ( ! post_type_exists( $type ) ) {
			return new WP_Error(
				'wpmcp_unknown_type',
				sprintf( 'Post type "%s" does not exist. Use list_post_types to see valid values.', $type ),
				array( 'status' => 404 )
			);
		}
		return true;
	}

	/* ----------------------------------------------------------------- */
	/* Operations                                                        */
	/* ----------------------------------------------------------------- */

	public static function ping() {
		$allowed = self::allowed_types();
		$types   = array();
		foreach ( get_post_types( array( 'show_ui' => true ), 'objects' ) as $slug => $obj ) {
			if ( null !== $allowed && ! in_array( $slug, $allowed, true ) ) { continue; }
			$types[] = array(
				'slug'  => $slug,
				'label' => $obj->labels->name,
			);
		}
		$out = array(
			'ok'                 => true,
			'plugin_version'     => WPMCP_VERSION,
			'plan'               => array( 'plan' => WPMCP_Plans::current(), 'pro_addon' => WPMCP_Plans::pro_installed() ),
			'site_name'          => get_bloginfo( 'name' ),
			'site_url'           => home_url(),
			'wp_version'         => get_bloginfo( 'version' ),
			'php_version'        => PHP_VERSION,
			'elementor_active'   => WPMCP_Elementor::is_active(),
			'elementor'          => WPMCP_Elementor::environment(),
			'max_result_chars'   => (int) apply_filters( 'wpmcp_max_result_chars', WPMCP_MAX_RESULT_CHARS ),
			'post_types'         => $types,
		);
		if ( $out['elementor_active'] ) { $out['elementor_site'] = WPMCP_Elementor::profile(); }
		$out['editors']       = WPMCP_Blocks::environment();
		$out['cache_plugins'] = WPMCP_Cache::detected_caches();
		return apply_filters( 'wpmcp_ping', $out );
	}

	public static function list_post_types() {
		$allowed = self::allowed_types();
		$out     = array();
		foreach ( get_post_types( array(), 'objects' ) as $slug => $obj ) {
			if ( null !== $allowed && ! in_array( $slug, $allowed, true ) ) { continue; }
			$out[] = array(
				'slug'         => $slug,
				'label'        => $obj->labels->name,
				'public'       => (bool) $obj->public,
				'show_ui'      => (bool) $obj->show_ui,
				'hierarchical' => (bool) $obj->hierarchical,
				'taxonomies'   => get_object_taxonomies( $slug ),
			);
		}
		return array( 'post_types' => $out );
	}

	public static function list_content( $type, $args = array() ) {
		$valid = self::validate_type( $type );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		$per_page = min( 100, max( 1, (int) ( $args['per_page'] ?? 20 ) ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$status   = ! empty( $args['status'] ) ? $args['status'] : 'any';
		$search   = $args['search'] ?? '';

		$q = array(
			'post_type'      => $type,
			'posts_per_page' => $per_page,
			'paged'          => $page,
			'post_status'    => ( 'any' === $status ) ? array( 'publish', 'draft', 'pending', 'private', 'future' ) : $status,
			'orderby'        => 'modified',
			'order'          => 'DESC',
		);
		if ( ! empty( $search ) ) {
			$q['s'] = sanitize_text_field( $search );
		}

		$query = new WP_Query( $q );
		$items = array();
		foreach ( $query->posts as $post ) {
			$items[] = self::format_post( $post, false );
		}

		return array(
			'type'        => $type,
			'total'       => (int) $query->found_posts,
			'total_pages' => (int) $query->max_num_pages,
			'page'        => $page,
			'per_page'    => $per_page,
			'count'       => count( $items ),
			'items'       => $items,
		);
	}

	public static function get_content( $type, $id, $include_elementor = true ) {
		$allowed = self::allowed_types();
		if ( null !== $allowed && ! in_array( $type, $allowed, true ) ) { return self::validate_type( $type ); }
		$post = get_post( (int) $id );
		if ( ! $post || $post->post_type !== $type ) {
			return new WP_Error( 'wpmcp_not_found', 'Item not found for that type/id.', array( 'status' => 404 ) );
		}
		return self::format_post( $post, true, $include_elementor );
	}

	public static function create_content( $type, $body ) {
		$valid = self::validate_write_type( $type );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		$body = is_array( $body ) ? $body : array();
		$gate = self::check_extras( $body );
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}

		$postarr = array(
			'post_type'    => $type,
			'post_title'   => isset( $body['title'] ) ? wp_strip_all_tags( $body['title'] ) : '',
			'post_content' => isset( $body['content'] ) ? $body['content'] : '',
			'post_excerpt' => isset( $body['excerpt'] ) ? $body['excerpt'] : '',
			'post_status'  => isset( $body['status'] ) ? sanitize_key( $body['status'] ) : 'draft',
		);
		if ( isset( $body['slug'] ) ) {
			$postarr['post_name'] = sanitize_title( $body['slug'] );
		}
		if ( isset( $body['parent'] ) ) {
			$postarr['post_parent'] = (int) $body['parent'];
		}
		if ( isset( $body['menu_order'] ) ) {
			$postarr['menu_order'] = (int) $body['menu_order'];
		}

		$post_id = wp_insert_post( wp_slash( $postarr ), true ); // Expects slashed data; without this backslashes in content are lost.
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}
		$extras = self::apply_post_extras( $post_id, $body );
		WPMCP_History::record( 'wp_create_content', 'post', $post_id, $postarr['post_title'], sprintf( 'Created %s', $type ), array( 'op' => 'trash_created' ) );

		return self::with_extras( array(
			'ok'   => true,
			'post' => self::format_post( get_post( $post_id ), true ),
		), $extras );
	}

	public static function update_content( $type, $id, $body ) {
		$owned = self::owned_error( $type );
		if ( $owned ) { return $owned; }
		$allowed = self::allowed_types();
		if ( null !== $allowed && ! in_array( $type, $allowed, true ) ) { return self::validate_type( $type ); }
		$post = get_post( (int) $id );
		if ( ! $post || $post->post_type !== $type ) {
			return new WP_Error( 'wpmcp_not_found', 'Item not found for that type/id.', array( 'status' => 404 ) );
		}
		$body = is_array( $body ) ? $body : array();
		$gate = self::check_extras( $body, (int) $id );
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}

		$postarr = array( 'ID' => (int) $id );
		if ( array_key_exists( 'title', $body ) ) {
			$postarr['post_title'] = wp_strip_all_tags( $body['title'] );
		}
		if ( array_key_exists( 'content', $body ) ) {
			$postarr['post_content'] = $body['content'];
		}
		if ( array_key_exists( 'excerpt', $body ) ) {
			$postarr['post_excerpt'] = $body['excerpt'];
		}
		if ( array_key_exists( 'status', $body ) ) {
			$postarr['post_status'] = sanitize_key( $body['status'] );
		}
		if ( array_key_exists( 'slug', $body ) ) {
			$postarr['post_name'] = sanitize_title( $body['slug'] );
		}
		if ( array_key_exists( 'parent', $body ) ) {
			$postarr['post_parent'] = (int) $body['parent'];
		}
		if ( array_key_exists( 'menu_order', $body ) ) {
			$postarr['menu_order'] = (int) $body['menu_order'];
		}

		$history = WPMCP_History::begin_state( (int) $id, WPMCP_History::scope_for_update( $body ) );
		$result  = wp_update_post( wp_slash( $postarr ), true ); // Expects slashed data; without this backslashes in content are lost.
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$extras  = self::apply_post_extras( (int) $id, $body );
		$changed = array_values( array_intersect( array_keys( $body ), array( 'title', 'content', 'excerpt', 'status', 'slug', 'parent', 'menu_order', 'featured_media', 'meta', 'terms', 'elementor' ) ) );
		WPMCP_History::finish_state( $history, 'wp_update_content', sprintf( 'Updated %s (%s)', $type, implode( ', ', $changed ) ) );

		return self::with_extras( array(
			'ok'   => true,
			'post' => self::format_post( get_post( (int) $id ), true ),
		), $extras );
	}

	public static function delete_content( $type, $id, $force = false ) {
		$owned = self::owned_error( $type );
		if ( $owned ) { return $owned; }
		$allowed = self::allowed_types();
		if ( null !== $allowed && ! in_array( $type, $allowed, true ) ) { return self::validate_type( $type ); }
		$post = get_post( (int) $id );
		if ( ! $post || $post->post_type !== $type ) {
			return new WP_Error( 'wpmcp_not_found', 'Item not found for that type/id.', array( 'status' => 404 ) );
		}
		$snapshot = WPMCP_History::full_snapshot( (int) $id );
		$result   = wp_delete_post( (int) $id, (bool) $force );
		if ( ! $result ) {
			return new WP_Error( 'wpmcp_delete_failed', 'Could not delete the item.', array( 'status' => 500 ) );
		}
		$trashed = (bool) get_post( (int) $id ); // Still there means it went to the trash and can simply be restored.
		WPMCP_History::record( 'wp_delete_content', 'post', (int) $id, $post->post_title, $trashed ? sprintf( 'Moved %s to the trash', $type ) : sprintf( 'Deleted %s permanently', $type ), $trashed ? array( 'op' => 'untrash' ) : $snapshot );
		return array(
			'ok'      => true,
			'deleted' => (int) $id,
			'forced'  => (bool) $force,
		);
	}

	/**
	 * Read an Elementor layout.
	 *
	 * Supports three ways of asking for less than the whole tree, because a
	 * single builder page routinely exceeds a client's tool-result size cap:
	 *   summary=true  -> outline only (types, ids, labels, child counts)
	 *   index=N       -> one top-level section, in full
	 *   depth=N       -> whole tree, cut off below level N
	 *
	 * @param int   $id   Post ID.
	 * @param array $args Optional arguments.
	 * @return array|WP_Error
	 */
	public static function get_elementor( $id, $args = array() ) {
		$post = get_post( (int) $id );
		if ( ! $post ) {
			return new WP_Error( 'wpmcp_not_found', 'Post not found.', array( 'status' => 404 ) );
		}

		$args     = is_array( $args ) ? $args : array();
		$data     = WPMCP_Elementor::get_data( (int) $id );
		$elements = $data['elements'];

		$out = array(
			'id'               => (int) $id,
			'title'            => get_the_title( $post ),
			'link'             => get_permalink( $post ),
			'elementor_active' => WPMCP_Elementor::is_active(),
			'elementor'        => WPMCP_Elementor::environment(),
			'has_elementor'    => $data['has_elementor'],
			'elements_count'   => $data['elements_count'],
			'raw_size'         => $data['raw_size'],
			'page_settings'    => WPMCP_Elementor::get_page_settings( (int) $id ),
		);

		// Outline only. Start at the requested depth and step back until the
		// outline itself fits comfortably inside the client's result budget --
		// a 40-section page with 40 widgets each still overflows at depth 3.
		if ( ! empty( $args['summary'] ) ) {
			$limit  = (int) apply_filters( 'wpmcp_max_result_chars', WPMCP_MAX_RESULT_CHARS );
			$budget = (int) ( $limit * 0.6 );
			$depth  = isset( $args['depth'] ) ? max( 1, (int) $args['depth'] ) : 2;

			$outline = WPMCP_Elementor::outline( $elements, $depth );
			while ( $depth > 1 && strlen( (string) wp_json_encode( $outline ) ) > $budget ) {
				$depth--;
				$outline = WPMCP_Elementor::outline( $elements, $depth );
			}

			$out['view']    = 'summary';
			$out['depth']   = $depth;
			$out['outline'] = $outline;
			$out['note']    = 'Outline only, ' . $depth . ' level(s) deep. Fetch a section in full with index=N, or go one level deeper with summary=true and depth=' . ( $depth + 1 ) . '.';
			return $out;
		}

		// A single top-level section.
		if ( isset( $args['index'] ) && '' !== $args['index'] ) {
			$index = (int) $args['index'];
			if ( ! isset( $elements[ $index ] ) ) {
				return new WP_Error(
					'wpmcp_bad_index',
					sprintf( 'No top-level element at index %d. This page has %d (valid: 0-%d).', $index, count( $elements ), max( 0, count( $elements ) - 1 ) ),
					array( 'status' => 400 )
				);
			}
			$section = array( $elements[ $index ] );
			if ( ! empty( $args['depth'] ) ) {
				$section = WPMCP_Elementor::limit_depth( $section, max( 1, (int) $args['depth'] ) );
			}
			$out['view']     = 'section';
			$out['index']    = $index;
			$out['elements'] = $section;
			return $out;
		}

		// Whole tree, optionally depth-limited.
		if ( ! empty( $args['depth'] ) ) {
			$out['view']     = 'depth-limited';
			$out['depth']    = max( 1, (int) $args['depth'] );
			$out['elements'] = WPMCP_Elementor::limit_depth( $elements, $out['depth'] );
			return $out;
		}

		$out['view']     = 'full';
		$out['elements'] = $elements;
		return $out;
	}

	public static function list_media( $args = array() ) {
		$per_page = min( 100, max( 1, (int) ( $args['per_page'] ?? 20 ) ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$search   = $args['search'] ?? '';

		$q = array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'posts_per_page' => $per_page,
			'paged'          => $page,
		);
		if ( ! empty( $search ) ) {
			$q['s'] = sanitize_text_field( $search );
		}

		$query = new WP_Query( $q );
		$items = array();
		foreach ( $query->posts as $att ) {
			$items[] = array(
				'id'        => $att->ID,
				'title'     => get_the_title( $att ),
				'url'       => wp_get_attachment_url( $att->ID ),
				'mime_type' => $att->post_mime_type,
				'alt'       => get_post_meta( $att->ID, '_wp_attachment_image_alt', true ),
			);
		}
		return array(
			'total'       => (int) $query->found_posts,
			'total_pages' => (int) $query->max_num_pages,
			'page'        => $page,
			'count'       => count( $items ),
			'items'       => $items,
		);
	}

	public static function upload_media( $body ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$body     = is_array( $body ) ? $body : array();
		$tmp      = '';
		$filename = isset( $body['filename'] ) ? sanitize_file_name( $body['filename'] ) : '';

		if ( ! empty( $body['url'] ) ) {
			$url = esc_url_raw( $body['url'] );
			$tmp = download_url( $url, 60 );
			if ( is_wp_error( $tmp ) ) {
				return new WP_Error( 'wpmcp_download_failed', 'Could not download the URL: ' . $tmp->get_error_message(), array( 'status' => 400 ) );
			}
			if ( '' === $filename ) {
				$filename = basename( wp_parse_url( $url, PHP_URL_PATH ) );
			}
		} elseif ( ! empty( $body['base64'] ) ) {
			if ( '' === $filename ) {
				return new WP_Error( 'wpmcp_no_filename', 'A "filename" is required when uploading base64 data.', array( 'status' => 400 ) );
			}
			$raw = $body['base64'];
			if ( false !== strpos( $raw, ',' ) && stripos( $raw, 'base64' ) !== false ) {
				$raw = substr( $raw, strpos( $raw, ',' ) + 1 );
			}
			$decoded = base64_decode( $raw, true );
			if ( false === $decoded ) {
				return new WP_Error( 'wpmcp_bad_base64', 'The base64 data could not be decoded.', array( 'status' => 400 ) );
			}
			$tmp = wp_tempnam( $filename );
			file_put_contents( $tmp, $decoded );
		} else {
			return new WP_Error( 'wpmcp_no_media', 'Provide either "url" or "base64" (+ filename).', array( 'status' => 400 ) );
		}

		$file_array = array(
			'name'     => $filename ? $filename : 'upload.bin',
			'tmp_name' => $tmp,
		);

		$attachment_id = media_handle_sideload( $file_array, 0, isset( $body['title'] ) ? sanitize_text_field( $body['title'] ) : null );
		if ( is_wp_error( $attachment_id ) ) {
			@unlink( $tmp );
			return new WP_Error( 'wpmcp_upload_failed', 'Upload failed: ' . $attachment_id->get_error_message(), array( 'status' => 500 ) );
		}

		if ( isset( $body['alt'] ) ) {
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', sanitize_text_field( $body['alt'] ) );
		}
		WPMCP_History::record( 'wp_upload_media', 'attachment', $attachment_id, get_the_title( $attachment_id ), 'Uploaded ' . $file_array['name'], array( 'op' => 'delete_attachment' ) );

		return array(
			'ok'        => true,
			'id'        => $attachment_id,
			'url'       => wp_get_attachment_url( $attachment_id ),
			'mime_type' => get_post_mime_type( $attachment_id ),
		);
	}

	private static function check_taxonomy( $taxonomy ) {
		$allowed = self::allowed_taxonomies();
		if ( null !== $allowed && ! in_array( $taxonomy, $allowed, true ) ) {
			return new WP_Error( 'wpmcp_plan', WPMCP_Plans::upgrade_text( 'pro', sprintf( 'Using the "%s" taxonomy', (string) $taxonomy ) ) . ' Free covers ' . implode( ' and ', $allowed ) . '.', array( 'status' => 403 ) );
		}
		return null;
	}

	public static function list_terms( $taxonomy ) {
		$gate = self::check_taxonomy( $taxonomy );
		if ( $gate ) {
			return $gate;
		}
		if ( ! taxonomy_exists( $taxonomy ) ) {
			return new WP_Error( 'wpmcp_unknown_taxonomy', 'Taxonomy does not exist.', array( 'status' => 404 ) );
		}
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'number'     => 200,
			)
		);
		$out = array();
		foreach ( $terms as $term ) {
			$out[] = array(
				'id'    => $term->term_id,
				'name'  => $term->name,
				'slug'  => $term->slug,
				'count' => $term->count,
			);
		}
		return array(
			'taxonomy' => $taxonomy,
			'terms'    => $out,
		);
	}

	public static function create_term( $taxonomy, $body ) {
		$gate = self::check_taxonomy( $taxonomy );
		if ( $gate ) {
			return $gate;
		}
		if ( ! taxonomy_exists( $taxonomy ) ) {
			return new WP_Error( 'wpmcp_unknown_taxonomy', 'Taxonomy does not exist.', array( 'status' => 404 ) );
		}
		$body = is_array( $body ) ? $body : array();
		$name = isset( $body['name'] ) ? sanitize_text_field( $body['name'] ) : '';
		if ( '' === $name ) {
			return new WP_Error( 'wpmcp_no_name', 'A term "name" is required.', array( 'status' => 400 ) );
		}
		$args = array();
		if ( isset( $body['slug'] ) ) {
			$args['slug'] = sanitize_title( $body['slug'] );
		}
		if ( isset( $body['parent'] ) ) {
			$args['parent'] = (int) $body['parent'];
		}
		$result = wp_insert_term( $name, $taxonomy, $args );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		WPMCP_History::record( 'wp_create_term', 'term', (int) $result['term_id'], $name, sprintf( 'Created %s term', $taxonomy ), array( 'op' => 'delete_term', 'taxonomy' => $taxonomy, 'term_id' => (int) $result['term_id'] ) );
		return array(
			'ok'   => true,
			'id'   => $result['term_id'],
			'name' => $name,
		);
	}
}
