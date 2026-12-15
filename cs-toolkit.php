<?php
/**
 * Plugin Name:       CS Toolkit
 * Plugin URI:        https://github.com/critzsites/cs-toolkit
 * Description:       Shared admin tooling for client sites: environment indicator, Menu Manager and Ghost Mode. Updates from GitHub releases.
 * Version:           2.2.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Critz Sites LLC
 * License:           GPL-2.0-or-later
 *
 * Every module is ON by default. To turn one off on a single site,
 * define its constant as false in wp-config.php, e.g.:
 *
 *     define( 'CS_TOOLKIT_ENV_INDICATOR', false );
 *     define( 'CS_TOOLKIT_MENU_MANAGER', false );
 */

defined( 'ABSPATH' ) || exit;

// Keep in sync with the Version header above (the release workflow checks this).
define( 'CS_TOOLKIT_VERSION', '2.2.0' );
define( 'CS_TOOLKIT_FILE', __FILE__ );
define( 'CS_TOOLKIT_DIR', __DIR__ );
define( 'CS_TOOLKIT_BASENAME', plugin_basename( __FILE__ ) );

if ( ! defined( 'CS_TOOLKIT_REPO' ) ) {
	define( 'CS_TOOLKIT_REPO', 'https://github.com/critzsites/cs-toolkit/' );
}

require_once CS_TOOLKIT_DIR . '/includes/ghost-mode.php';
require_once CS_TOOLKIT_DIR . '/includes/settings.php';

/**
 * Updates: checks GitHub releases (public repo, no token needed) and shows
 * the normal "update available" notice in wp-admin. Pre-releases are ignored.
 */
require_once CS_TOOLKIT_DIR . '/vendor/plugin-update-checker/plugin-update-checker.php';

$cs_toolkit_updater = YahnisElsts\PluginUpdateChecker\v6\PucFactory::buildUpdateChecker(
	CS_TOOLKIT_REPO,
	CS_TOOLKIT_FILE,
	'cs-toolkit'
);
$cs_toolkit_updater->setBranch( 'main' );
// Install the clean zip the release workflow attaches, not GitHub's source zip.
$cs_toolkit_updater->getVcsApi()->enableReleaseAssets( '/^cs-toolkit\.zip$/i' );
unset( $cs_toolkit_updater );

/**
 * Load enabled modules.
 *
 * Map: module slug => file in /modules. The slug becomes the toggle
 * constant: "env-indicator" => CS_TOOLKIT_ENV_INDICATOR.
 */
function cs_toolkit_load_modules() {
	$modules = array(
		'env-indicator' => 'environment-indicator.php',
		'menu-manager'  => 'menu-manager.php',
		// Add new shared modules here.
	);

	foreach ( $modules as $slug => $file ) {
		$constant = 'CS_TOOLKIT_' . strtoupper( str_replace( '-', '_', $slug ) );

		if ( defined( $constant ) && false === constant( $constant ) ) {
			continue;
		}

		$path = CS_TOOLKIT_DIR . '/modules/' . $file;
		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}
}
cs_toolkit_load_modules();
