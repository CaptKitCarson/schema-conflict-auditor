<?php
/**
 * Backward-compat wrapper around KitMobley\PluginCore\License.
 *
 * The full license implementation now lives in
 *   includes/vendor/kitmobley-core/src/License.php
 * (source of truth: github.com/CaptKitCarson/wp-plugin-core).
 *
 * This wrapper preserves the SCA_License class name so any existing code
 * or third-party integration doing `new SCA_License()` keeps working
 * across the 1.1.0 → 1.1.1 refactor. Options key, transient key, and
 * AJAX action names are unchanged.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SCA_License extends \KitMobley\PluginCore\License {
	public function __construct() {
		parent::__construct( sca_plugin_config() );
	}
}
