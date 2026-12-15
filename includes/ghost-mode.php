<?php
/**
 * Ghost Mode — show CS Toolkit only to the administrators you choose.
 *
 * Hides the toolkit's settings page, Tools → Menu Manager, its row in Plugins
 * and Updates, its update count, and its notices from everyone else. It changes what other admins SEE,
 * not what they can DO: anyone with file, WP-CLI or database access can still
 * find and disable it. It is not a security feature.
 *
 * Does NOT hide the environment badge — that is a feature for every editor.
 *
 * Lockout protection:
 * - The admin who saves the settings is always kept on the visible list.
 * - If none of the listed users is still an administrator (deleted, demoted,
 *   different site), Ghost Mode switches itself off for everyone.
 * - Emergency off switch in wp-config.php: define( 'CS_TOOLKIT_GHOST_MODE', false );
 */

defined( 'ABSPATH' ) || exit;

const CS_TOOLKIT_GHOST_OPTION = 'cs_toolkit_ghost';

/**
 * Raw saved setting: [ 'enabled' => bool, 'visible' => int[] ].
 */
function cs_ghost_settings() {
	$saved = get_option( CS_TOOLKIT_GHOST_OPTION, array() );

	return array(
		'enabled' => ! empty( $saved['enabled'] ),
		'visible' => isset( $saved['visible'] ) ? array_map( 'absint', (array) $saved['visible'] ) : array(),
	);
}

/**
 * Listed users who are still administrators on this site.
 *
 * @return int[]
 */
function cs_ghost_valid_visible_ids() {
	static $ids = null;
	if ( null !== $ids ) {
		return $ids;
	}

	$ids = array_values(
		array_filter(
			cs_ghost_settings()['visible'],
			function ( $id ) {
				return $id && user_can( $id, 'manage_options' );
			}
		)
	);

	return $ids;
}

/**
 * Is Ghost Mode actually in effect right now?
 */
function cs_ghost_is_active() {
	if ( defined( 'CS_TOOLKIT_GHOST_MODE' ) && false === CS_TOOLKIT_GHOST_MODE ) {
		return false;
	}

	if ( ! cs_ghost_settings()['enabled'] ) {
		return false;
	}

	// Fail open: no valid visible admin left means nobody could manage it.
	return ! empty( cs_ghost_valid_visible_ids() );
}

/**
 * Can this user see the toolkit's UI? Defaults to the current user.
 */
function cs_toolkit_user_can_see( $user_id = null ) {
	if ( ! cs_ghost_is_active() ) {
		return true;
	}

	$user_id = null === $user_id ? get_current_user_id() : (int) $user_id;

	return in_array( $user_id, cs_ghost_valid_visible_ids(), true );
}

/**
 * Should we hide things in THIS request? Only for logged-in, hidden users in
 * wp-admin — never during cron, WP-CLI or background auto-updates.
 */
function cs_ghost_should_hide() {
	if ( ! is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
		return false;
	}

	return is_user_logged_in() && ! cs_toolkit_user_can_see();
}

/**
 * Plugins screen: drop the toolkit's row.
 */
add_filter(
	'all_plugins',
	function ( $plugins ) {
		if ( cs_ghost_should_hide() ) {
			unset( $plugins[ CS_TOOLKIT_BASENAME ] );
		}
		return $plugins;
	}
);

/**
 * Updates screen + update count bubbles: drop the toolkit's pending update.
 * Runs late so it comes after the update checker adds its entry. Only the
 * value read in this request changes; the stored transient is untouched.
 */
add_filter(
	'site_transient_update_plugins',
	function ( $transient ) {
		if ( cs_ghost_should_hide() && is_object( $transient ) ) {
			foreach ( array( 'response', 'no_update' ) as $key ) {
				if ( isset( $transient->{$key}[ CS_TOOLKIT_BASENAME ] ) ) {
					unset( $transient->{$key}[ CS_TOOLKIT_BASENAME ] );
				}
			}
		}
		return $transient;
	},
	9999
);
