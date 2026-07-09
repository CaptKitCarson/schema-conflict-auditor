<?php
/**
 * Plugin Name:       Schema Conflict Auditor
 * Plugin URI:        https://kitmobley.com/plugins/schema-conflict-auditor/
 * Description:       Scans your pages for duplicate and conflicting JSON-LD schema emitted by SEO plugins, themes, and WooCommerce. Diagnoses the mess without ripping out your existing setup.
 * Version:           1.1.1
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

define( 'SCA_VERSION', '1.1.1' );
define( 'SCA_SLUG', 'schema-conflict-auditor' );
define( 'SCA_FILE', __FILE__ );
define( 'SCA_DIR', plugin_dir_path( __FILE__ ) );
define( 'SCA_URL', plugin_dir_url( __FILE__ ) );
define( 'SCA_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Override the license API base by defining SCA_LICENSE_API_BASE in wp-config.php
 * (useful for local development against a staging kitmobley deploy).
 */
if ( ! defined( 'SCA_LICENSE_API_BASE' ) ) {
	define( 'SCA_LICENSE_API_BASE', 'https://kitmobley.com/api' );
}

// Shared KitMobley plugin-core library (license, updater, license UI).
// Bundled at build time from ~/Projects/wp-plugin-core/.
require_once SCA_DIR . 'includes/vendor/kitmobley-core/src/Config.php';
require_once SCA_DIR . 'includes/vendor/kitmobley-core/src/License.php';
require_once SCA_DIR . 'includes/vendor/kitmobley-core/src/Updater.php';
require_once SCA_DIR . 'includes/vendor/kitmobley-core/src/LicenseUI.php';

require_once SCA_DIR . 'includes/class-fetcher.php';
require_once SCA_DIR . 'includes/class-parser.php';
require_once SCA_DIR . 'includes/class-detector.php';
require_once SCA_DIR . 'includes/class-source-identifier.php';
require_once SCA_DIR . 'includes/class-auditor.php';
require_once SCA_DIR . 'includes/class-license.php';
require_once SCA_DIR . 'includes/class-merger.php';
require_once SCA_DIR . 'includes/class-updater.php';
require_once SCA_DIR . 'includes/class-admin.php';

/**
 * Memoized Config for the shared plugin-core library. Wraps the SCA_*
 * constants so backward-compat wrapper classes (SCA_License, SCA_Updater)
 * can hand it to their parent Namespace\PluginCore\License etc.
 */
function sca_plugin_config() {
	static $cfg = null;
	if ( null === $cfg ) {
		$cfg = new \KitMobley\PluginCore\Config( array(
			'slug'          => SCA_SLUG,
			'version'       => SCA_VERSION,
			'basename'      => SCA_BASENAME,
			'text_domain'   => 'schema-conflict-auditor',
			'api_base'      => SCA_LICENSE_API_BASE,
			'option_key'    => 'sca_license',
			'transient_key' => 'sca_update_manifest',
			'ajax_prefix'   => 'sca',
			'pro_url'       => 'https://kitmobley.com/plugins/' . SCA_SLUG . '/#pricing',
		) );
	}
	return $cfg;
}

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
	// Schedule weekly license re-validation.
	if ( ! wp_next_scheduled( 'sca_license_revalidate' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'weekly', 'sca_license_revalidate' );
	}
} );

register_deactivation_hook( __FILE__, function () {
	$timestamp = wp_next_scheduled( 'sca_license_revalidate' );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, 'sca_license_revalidate' );
	}
} );

add_action( 'sca_license_revalidate', function () {
	( new SCA_License() )->revalidate();
} );

add_action( 'init', function () {
	// Register update hook globally so admin AND cron pick up new versions.
	( new SCA_Updater() )->register();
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
