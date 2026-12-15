<?php
/**
 * Clean up options when the plugin is deleted (not on deactivation).
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'cs_toolkit_ghost' );
delete_option( 'cs_toolkit_prod_hosts' );
