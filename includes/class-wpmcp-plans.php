<?php
/**
 * Plans. Free is this plugin. Pro and Agency come from the separate WP MCP Pro add-on, which holds
 * the site's license; this plugin asks it what the license allows.
 *
 * A tool that is not listed here is part of Free. A tool listed here is refused (and not offered to
 * apps) until the site's plan is high enough, and the refusal says how to unlock it.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class WPMCP_Plans {
	const ORDER       = array( 'free' => 0, 'pro' => 1, 'agency' => 2 );
	const UPGRADE_URL = 'https://wpmcp.co/#pricing';

	/** Tool groups that need a paid plan: label => array( plan, tool names ). */
	public static function groups() {
		return array(
			'Elementor layouts and styles' => array( 'pro', array( 'wp_set_elementor', 'wp_elementor_globals', 'wp_elementor_guide', 'wp_elementor_template' ) ),
			'Divi layouts'                 => array( 'pro', array( 'wp_set_divi' ) ),
			'WooCommerce'                  => array( 'pro', array(
				'wp_woo_overview', 'wp_woo_list_products', 'wp_woo_get_product', 'wp_woo_list_config', 'wp_woo_sales_summary', 'wp_woo_list_orders', 'wp_woo_get_order', 'wp_woo_list_customers',
				'wp_woo_save_product', 'wp_woo_save_variation', 'wp_woo_bulk_update', 'wp_woo_save_category', 'wp_woo_save_coupon', 'wp_woo_create_order', 'wp_woo_update_order',
				'wp_woo_save_attribute', 'wp_woo_update_settings', 'wp_woo_refund_order', 'wp_woo_delete',
			) ),
			'Advanced Custom Fields'       => array( 'pro', array( 'wp_acf_list', 'wp_acf_save_post_type', 'wp_acf_save_taxonomy', 'wp_acf_save_field_group', 'wp_acf_delete', 'wp_acf_get_values', 'wp_acf_set_values' ) ),
			'Delete and settings'          => array( 'pro', array( 'wp_delete_content', 'wp_get_settings', 'wp_update_settings' ) ),
			'Plugins & themes'             => array( 'agency', array( 'wp_list_extensions', 'wp_install_extension', 'wp_list_extension_files', 'wp_read_extension_file', 'wp_edit_extension_file', 'wp_list_file_backups', 'wp_restore_extension_file', 'wp_set_extension_active' ) ),
			'Theme staging'                => array( 'agency', array( 'wp_stage_create', 'wp_stage_list', 'wp_stage_read', 'wp_stage_write', 'wp_stage_diff', 'wp_stage_publish', 'wp_stage_discard' ) ),
		);
	}

	/** What each plan includes, for the Plan screen. */
	public static function features() {
		return array(
			'free'   => array( 'MCP connection and sign-in', 'Posts, pages and media', 'Categories and tags', 'Change text on Elementor and Divi pages', 'Block editor layouts', 'Clear caches', 'Undo for 24 hours' ),
			'pro'    => array( 'Everything in Free', 'Full Elementor and Divi layouts', 'WooCommerce and ACF', 'Custom post types and taxonomies', 'Delete and site settings', 'Undo any change', 'Full access level' ),
			'agency' => array( 'Everything in Pro', 'Plugin and theme tools with file snapshots', 'Theme staging' ),
		);
	}

	public static function label( $plan ) {
		return isset( self::ORDER[ $plan ] ) ? ucfirst( $plan ) : 'Free';
	}

	/** The plan a tool needs. Anything not listed is Free. */
	public static function plan_of( $tool ) {
		foreach ( self::groups() as $group ) {
			if ( in_array( $tool, $group[1], true ) ) { return $group[0]; }
		}
		return 'free';
	}

	/** The site's plan, as reported by the Pro add-on's license. Without the add-on it is always Free. */
	public static function current() {
		// Asked of the add-on's license itself. There is no filter here: a filter would let a line of code on the site
		// hand itself a paid plan.
		if ( ! class_exists( 'WPMCP_Pro_License', false ) ) { return 'free'; }
		$plan = (string) WPMCP_Pro_License::plan();
		// An add-on from before 1.1.0 still says "plus" (now Pro) and "pro" (which held what Agency holds now).
		if ( defined( 'WPMCP_PRO_VERSION' ) && version_compare( WPMCP_PRO_VERSION, '1.1.0', '<' ) ) {
			$plan = 'pro' === $plan ? 'agency' : $plan;
		}
		$plan = self::known( $plan );
		return isset( self::ORDER[ $plan ] ) ? $plan : 'free';
	}

	/** The old Plus plan is part of Pro. */
	private static function known( $plan ) {
		return 'plus' === $plan ? 'pro' : $plan;
	}

	public static function pro_installed() {
		return (bool) apply_filters( 'wpmcp_pro_active', false );
	}

	public static function allows( $tool ) {
		return self::ORDER[ self::current() ] >= self::ORDER[ self::plan_of( $tool ) ];
	}

	/** Whether the plan reaches a level, for features that are not a single tool (custom post types, for example). */
	public static function at_least( $plan ) {
		$plan = self::known( $plan );
		return isset( self::ORDER[ $plan ] ) && self::ORDER[ self::current() ] >= self::ORDER[ $plan ];
	}

	/** Only the tools this plan includes. */
	public static function filter( $tools ) {
		return array_values( array_filter( $tools, function ( $tool ) { return self::allows( $tool['name'] ); } ) );
	}

	/** Why something is not available yet, and what to do. */
	public static function upgrade_text( $plan, $what ) {
		$name = 'WP MCP ' . self::label( $plan );
		if ( ! self::pro_installed() ) {
			return sprintf( '%s is part of %s. Install the WP MCP Pro add-on and activate a %s license to use it. Plans: %s', $what, $name, self::label( $plan ), self::UPGRADE_URL );
		}
		return sprintf( '%s is part of %s, and this site\'s license is %s. Ask the site owner to upgrade (WP MCP, Plan tab). Plans: %s', $what, $name, self::label( self::current() ), self::UPGRADE_URL );
	}

	public static function refusal( $tool ) {
		return self::upgrade_text( self::plan_of( $tool ), $tool );
	}
}
