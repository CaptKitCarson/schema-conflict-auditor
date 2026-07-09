<?php
/**
 * Plugin Name:       Schema Conflict Auditor
 * Plugin URI:        https://kitmobley.com/plugins/schema-conflict-auditor/
 * Description:       Scans your pages for duplicate and conflicting JSON-LD schema emitted by SEO plugins, themes, and WooCommerce. Diagnoses the mess without ripping out your existing setup.
 * Version:           1.0.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Kit Mobley
 * Author URI:        https://kitmobley.com
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       schema-conflict-auditor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SCA_VERSION', '1.0.0' );
define( 'SCA_FILE', __FILE__ );
define( 'SCA_DIR', plugin_dir_path( __FILE__ ) );
define( 'SCA_URL', plugin_dir_url( __FILE__ ) );
define( 'SCA_BASENAME', plugin_basename( __FILE__ ) );

require_once SCA_DIR . 'includes/class-fetcher.php';
require_once SCA_DIR . 'includes/class-parser.php';
require_once SCA_DIR . 'includes/class-detector.php';
require_once SCA_DIR . 'includes/class-source-identifier.php';
require_once SCA_DIR . 'includes/class-auditor.php';
require_once SCA_DIR . 'includes/class-admin.php';

register_activation_hook( __FILE__, function () {
	if ( false === get_option( 'sca_settings' ) ) {
		add_option( 'sca_settings', array(
			'sample_size' => 10,
			'include_home' => 1,
			'include_posts' => 1,
			'include_pages' => 1,
			'include_products' => 1,
		) );
	}
} );

add_action( 'plugins_loaded', function () {
	load_plugin_textdomain( 'schema-conflict-auditor', false, dirname( SCA_BASENAME ) . '/languages' );
} );

add_action( 'init', function () {
	if ( is_admin() ) {
		new SCA_Admin();
	}
} );

add_filter( 'plugin_action_links_' . SCA_BASENAME, function ( $links ) {
	$audit_link = '<a href="' . esc_url( admin_url( 'tools.php?page=schema-conflict-auditor' ) ) . '">' . esc_html__( 'Run Audit', 'schema-conflict-auditor' ) . '</a>';
	array_unshift( $links, $audit_link );
	return $links;
} );
