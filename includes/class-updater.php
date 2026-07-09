<?php
/**
 * Backward-compat wrapper around KitMobley\PluginCore\Updater.
 *
 * See includes/vendor/kitmobley-core/src/Updater.php for the implementation.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SCA_Updater extends \KitMobley\PluginCore\Updater {
	public function __construct() {
		parent::__construct( sca_plugin_config(), new SCA_License() );
	}
}
