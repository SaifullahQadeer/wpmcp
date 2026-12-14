<?php
/**
 * Clearing caches.
 *
 * Each cache plugin is reached through its own public function or action, and only when that plugin
 * is present, so clearing never fails because a particular plugin is missing.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class WPMCP_Cache {

	/* ----------------------------------------------------------------- */
	/* Caches                                                            */
	/* ----------------------------------------------------------------- */

	/** Page and optimization cache plugins: label => callable that purges everything, or null when absent. */
	private static function page_caches() {
		$action = function ( $hook ) {
			return has_action( $hook ) ? function () use ( $hook ) { do_action( $hook ); } : null;
		};
		return array(
			'LiteSpeed Cache'    => $action( 'litespeed_purge_all' ),
			'WP Rocket'          => function_exists( 'rocket_clean_domain' ) ? function () { rocket_clean_domain(); if ( function_exists( 'rocket_clean_minify' ) ) { rocket_clean_minify(); } } : null,
			'W3 Total Cache'     => function_exists( 'w3tc_flush_all' ) ? function () { w3tc_flush_all(); } : null,
			'WP Super Cache'     => function_exists( 'wp_cache_clear_cache' ) ? function () { wp_cache_clear_cache(); } : null,
			'WP Fastest Cache'   => function_exists( 'wpfc_clear_all_cache' ) ? function () { wpfc_clear_all_cache( true ); } : null,
			'Autoptimize'        => class_exists( 'autoptimizeCache' ) ? function () { autoptimizeCache::clearall(); } : null,
			'SiteGround Speed'   => function_exists( 'sg_cachepress_purge_cache' ) ? function () { sg_cachepress_purge_cache(); } : null,
			'Cache Enabler'      => $action( 'cache_enabler_clear_complete_cache' ),
			'Breeze'             => $action( 'breeze_clear_all_cache' ),
			'Hummingbird'        => $action( 'wphb_clear_page_cache' ),
			'Nginx Helper'       => $action( 'rt_nginx_helper_purge_all' ),
		);
	}

	/** Labels of the page cache plugins found on this site. */
	public static function detected_caches() {
		return array_keys( array_filter( self::page_caches() ) );
	}

	/** Clear Divi's generated static CSS and JavaScript, for one post or everything. */
	public static function clear_divi( $post_id = 'all' ) {
		if ( ! class_exists( 'ET_Core_PageResource' ) ) { return false; }
		try {
			ET_Core_PageResource::remove_static_resources( $post_id, 'all' );
			return true;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** Light, per-post purge after a layout write, so visitors see the change without a full flush. */
	public static function clear_post_caches( $post_id ) {
		try {
			if ( function_exists( 'clean_post_cache' ) ) { clean_post_cache( $post_id ); }
			self::clear_divi( $post_id );
			WPMCP_Elementor::clear_cache( $post_id );
			if ( has_action( 'litespeed_purge_post' ) ) { do_action( 'litespeed_purge_post', $post_id ); }
			if ( function_exists( 'rocket_clean_post' ) ) { rocket_clean_post( $post_id ); }
			if ( function_exists( 'w3tc_flush_post' ) ) { w3tc_flush_post( $post_id ); }
		} catch ( \Throwable $e ) {
			// A cache plugin misbehaving must not fail the edit that already succeeded.
		}
	}

	/**
	 * @param string[] $targets Any of: object, transients, elementor, divi, page. Empty means all.
	 * @return array{ok:bool,results:array,note:string}
	 */
	public static function clear_cache( $targets = array() ) {
		$valid   = array( 'object', 'transients', 'elementor', 'divi', 'page' );
		$targets = array_values( array_intersect( $valid, array_map( 'strval', (array) $targets ) ) );
		$all     = array() === $targets;
		$run     = function ( $name ) use ( $targets, $all ) { return $all || in_array( $name, $targets, true ); };
		$results = array();

		if ( $run( 'object' ) ) {
			$results[] = array( 'target' => 'WordPress object cache', 'cleared' => (bool) wp_cache_flush() );
		}
		if ( $run( 'transients' ) ) {
			if ( function_exists( 'delete_expired_transients' ) ) { delete_expired_transients( true ); }
			$results[] = array( 'target' => 'Expired transients', 'cleared' => function_exists( 'delete_expired_transients' ) );
		}
		if ( $run( 'elementor' ) ) {
			$active = WPMCP_Elementor::is_active();
			if ( $active ) { WPMCP_Elementor::clear_cache(); }
			$results[] = array( 'target' => 'Elementor CSS cache', 'cleared' => $active, 'note' => $active ? '' : 'Elementor is not active' );
		}
		if ( $run( 'divi' ) ) {
			$done      = self::clear_divi();
			$results[] = array( 'target' => 'Divi static resources', 'cleared' => $done, 'note' => $done ? '' : 'Divi is not active' );
		}
		if ( $run( 'page' ) ) {
			$found = 0;
			foreach ( self::page_caches() as $label => $purge ) {
				if ( null === $purge ) { continue; }
				$found++;
				try {
					$purge();
					$results[] = array( 'target' => $label, 'cleared' => true );
				} catch ( \Throwable $e ) {
					$results[] = array( 'target' => $label, 'cleared' => false, 'note' => $e->getMessage() );
				}
			}
			if ( 0 === $found ) { $results[] = array( 'target' => 'Page cache plugins', 'cleared' => false, 'note' => 'None detected (LiteSpeed, WP Rocket, W3 Total Cache, WP Super Cache, WP Fastest Cache, Autoptimize, SiteGround, Cache Enabler, Breeze, Hummingbird, Nginx Helper). Host-level and CDN caches are not covered.' ); }
		}
		return array(
			'ok'      => true,
			'results' => $results,
			'note'    => 'Host-level caches (for example a CDN or server cache outside WordPress) are not cleared from here.',
		);
	}

	public static function tools_spec() {
		return array(
			array(
				'name'        => 'wp_clear_cache',
				'title'       => 'Clear caches',
				'description' => 'Clear caches so changes show on the front end: the WordPress object cache, expired transients, Elementor CSS, Divi static resources, and the page cache plugin if one is installed (LiteSpeed, WP Rocket, W3 Total Cache, WP Super Cache, WP Fastest Cache, Autoptimize, SiteGround, Cache Enabler, Breeze, Hummingbird, Nginx Helper). Reports what was cleared. Host-level and CDN caches are outside WordPress and are not cleared.',
				'inputSchema' => WPMCP_MCP::obj( array(
					'targets' => array( 'type' => 'array', 'items' => array( 'type' => 'string', 'enum' => array( 'object', 'transients', 'elementor', 'divi', 'page' ) ), 'description' => 'Which caches to clear. Omit for all.' ),
				) ),
				'annotations' => WPMCP_MCP::ann( 'Clear caches', false, false, true ),
			),
		);
	}
}
