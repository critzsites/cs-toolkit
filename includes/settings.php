<?php
/**
 * Settings → CS Toolkit
 *
 * Two cards: Environment (production hostnames) and Ghost Mode.
 * Hidden admins never get the page registered, so a direct URL returns
 * WordPress's normal "not allowed" screen, and the save handlers refuse them.
 */

defined( 'ABSPATH' ) || exit;

const CS_TOOLKIT_PROD_HOSTS_OPTION = 'cs_toolkit_prod_hosts';
const CS_TOOLKIT_PAGE              = 'cs-toolkit';

/**
 * Register the page only for admins who can see the toolkit.
 */
add_action(
	'admin_menu',
	function () {
		if ( ! cs_toolkit_user_can_see() ) {
			return;
		}

		add_options_page( 'CS Toolkit', 'CS Toolkit', 'manage_options', CS_TOOLKIT_PAGE, 'cs_toolkit_render_settings' );
	}
);

/**
 * "Settings" link on the Plugins row.
 */
add_filter(
	'plugin_action_links_' . CS_TOOLKIT_BASENAME,
	function ( $links ) {
		array_unshift( $links, '<a href="' . esc_url( cs_toolkit_settings_url() ) . '">Settings</a>' );
		return $links;
	}
);

function cs_toolkit_settings_url( $args = array() ) {
	return add_query_arg( array_merge( array( 'page' => CS_TOOLKIT_PAGE ), $args ), admin_url( 'options-general.php' ) );
}

/**
 * Shared guard for every save handler.
 */
function cs_toolkit_verify_request( $nonce_action ) {
	if ( ! current_user_can( 'manage_options' ) || ! cs_toolkit_user_can_see() ) {
		wp_die( 'Sorry, you are not allowed to do that.', 403 );
	}
	check_admin_referer( $nonce_action );
}

/**
 * Production hostnames saved for this site (lowercase, no scheme/port/path).
 *
 * @return string[]
 */
function cs_toolkit_prod_hosts() {
	return array_values( array_filter( (array) get_option( CS_TOOLKIT_PROD_HOSTS_OPTION, array() ) ) );
}

/* -------------------------------------------------------------------------
 * Save handlers (admin-post.php)
 * ---------------------------------------------------------------------- */

add_action(
	'admin_post_cs_toolkit_save_env',
	function () {
		cs_toolkit_verify_request( 'cs_toolkit_save_env' );

		$raw   = isset( $_POST['prod_hosts'] ) ? wp_unslash( $_POST['prod_hosts'] ) : '';
		$hosts = array();

		foreach ( preg_split( '/[\s,]+/', (string) $raw ) as $line ) {
			// Accept pasted URLs: keep only the hostname.
			$line = strtolower( trim( $line ) );
			$line = preg_replace( '#^[a-z]+://#', '', $line );
			$line = preg_replace( '#[/:].*$#', '', $line );

			if ( '' !== $line && preg_match( '/^[a-z0-9.-]+$/', $line ) ) {
				$hosts[] = $line;
			}
		}

		update_option( CS_TOOLKIT_PROD_HOSTS_OPTION, array_values( array_unique( $hosts ) ) );

		wp_safe_redirect( cs_toolkit_settings_url( array( 'cs_msg' => 'env' ) ) );
		exit;
	}
);

add_action(
	'admin_post_cs_toolkit_save_ghost',
	function () {
		cs_toolkit_verify_request( 'cs_toolkit_save_ghost' );

		$ids = isset( $_POST['visible'] ) ? array_map( 'absint', (array) $_POST['visible'] ) : array();

		// Lockout protection: whoever saves always stays visible.
		$ids[] = get_current_user_id();

		$ids = array_values(
			array_unique(
				array_filter(
					$ids,
					function ( $id ) {
						return $id && user_can( $id, 'manage_options' );
					}
				)
			)
		);

		update_option(
			CS_TOOLKIT_GHOST_OPTION,
			array(
				'enabled' => true,
				'visible' => $ids,
			)
		);

		wp_safe_redirect( cs_toolkit_settings_url( array( 'cs_msg' => 'ghost' ) ) );
		exit;
	}
);

add_action(
	'admin_post_cs_toolkit_disable_ghost',
	function () {
		cs_toolkit_verify_request( 'cs_toolkit_disable_ghost' );

		if ( empty( $_POST['confirm'] ) ) {
			wp_safe_redirect( cs_toolkit_settings_url( array( 'cs_msg' => 'confirm' ) ) );
			exit;
		}

		// Keep the visible list so turning it back on restores the same choices.
		$settings            = cs_ghost_settings();
		$settings['enabled'] = false;
		update_option( CS_TOOLKIT_GHOST_OPTION, $settings );

		wp_safe_redirect( cs_toolkit_settings_url( array( 'cs_msg' => 'ghost_off' ) ) );
		exit;
	}
);

/* -------------------------------------------------------------------------
 * Page
 * ---------------------------------------------------------------------- */

function cs_toolkit_render_settings() {
	$ghost      = cs_ghost_settings();
	$active     = cs_ghost_is_active();
	$forced_off = defined( 'CS_TOOLKIT_GHOST_MODE' ) && false === CS_TOOLKIT_GHOST_MODE;
	$me         = get_current_user_id();
	$admins     = get_users(
		array(
			'role'    => 'administrator',
			'orderby' => 'display_name',
			'fields'  => array( 'ID', 'display_name', 'user_email', 'user_login' ),
		)
	);

	// Checked boxes: saved list when it exists, otherwise just "you".
	$checked = $ghost['visible'] ? $ghost['visible'] : array( $me );

	$messages = array(
		'env'       => array( 'success', 'Production hostnames saved.' ),
		'ghost'     => array( 'success', 'Ghost Mode saved.' ),
		'ghost_off' => array( 'success', 'Ghost Mode is off. Every administrator can see CS Toolkit again.' ),
		'confirm'   => array( 'error', 'Tick the confirmation box to turn off Ghost Mode.' ),
	);
	$msg = isset( $_GET['cs_msg'] ) ? sanitize_key( $_GET['cs_msg'] ) : '';

	$env = function_exists( 'cs_toolkit_env_get' ) ? cs_toolkit_env_get() : null;
	?>
	<div class="wrap cs-tk">
		<h1>CS Toolkit <span class="cs-tk__ver">v<?php echo esc_html( CS_TOOLKIT_VERSION ); ?></span></h1>

		<?php if ( isset( $messages[ $msg ] ) ) : ?>
			<div class="notice notice-<?php echo esc_attr( $messages[ $msg ][0] ); ?> is-dismissible"><p><?php echo esc_html( $messages[ $msg ][1] ); ?></p></div>
		<?php endif; ?>

		<!-- Environment -->
		<div class="cs-tk__card">
			<h2>Environment</h2>
			<?php if ( $env ) : ?>
				<p>
					This request: <code><?php echo esc_html( $env['host'] ? $env['host'] : '(no host)' ); ?></code>
					&rarr; <span class="cs-tk__pill" style="background:<?php echo esc_attr( cs_toolkit_env_color( $env['bg'] ) ); ?>;color:<?php echo esc_attr( cs_toolkit_env_color( $env['fg'] ) ); ?>"><?php echo esc_html( $env['label'] ); ?></span>
					<span class="description">(detected by: <?php echo esc_html( $env['source'] ); ?>)</span>
				</p>
			<?php else : ?>
				<p class="description">The environment indicator module is turned off on this site.</p>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'cs_toolkit_save_env' ); ?>
				<input type="hidden" name="action" value="cs_toolkit_save_env">
				<h3 class="cs-tk__label"><label for="cs-prod-hosts">Production hostnames</label></h3>
				<p class="description">One per line, e.g. <code>example.com</code> and <code>www.example.com</code>. Any other host is detected automatically (staging/dev names, <code>WP_ENVIRONMENT_TYPE</code>) or shows UNKNOWN. Safe to copy between environments: matching is by hostname.</p>
				<textarea id="cs-prod-hosts" name="prod_hosts" rows="4" class="large-text code"><?php echo esc_textarea( implode( "\n", cs_toolkit_prod_hosts() ) ); ?></textarea>
				<p><button type="submit" class="button button-primary">Save hostnames</button></p>
			</form>
		</div>

		<!-- Ghost Mode -->
		<div class="cs-tk__card">
			<h2>
				Ghost Mode
				<span class="cs-tk__status cs-tk__status--<?php echo $active ? 'on' : 'off'; ?>"><?php echo $active ? 'On' : 'Off'; ?></span>
			</h2>
			<p>Show CS Toolkit only to the administrators you choose.</p>

			<?php if ( $forced_off ) : ?>
				<div class="notice notice-info inline"><p><code>CS_TOOLKIT_GHOST_MODE</code> is set to <code>false</code> in wp-config.php, so Ghost Mode is off regardless of the setting below.</p></div>
			<?php elseif ( $ghost['enabled'] && ! $active ) : ?>
				<div class="notice notice-warning inline"><p>Ghost Mode is switched on, but none of the chosen users is still an administrator, so it is off for everyone. Save the list again to fix it.</p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'cs_toolkit_save_ghost' ); ?>
				<input type="hidden" name="action" value="cs_toolkit_save_ghost">

				<h3 class="cs-tk__label">Visible to</h3>
				<p class="description">Choose the administrators who keep seeing CS Toolkit. You always stay on the list.</p>

				<fieldset class="cs-tk__users">
					<?php foreach ( $admins as $user ) : ?>
						<?php
						$id    = (int) $user->ID;
						$is_me = ( $id === $me );
						$id_label = is_email( $user->user_email ) ? $user->user_email : $user->user_login;
						?>
						<label>
							<input type="checkbox" name="visible[]" value="<?php echo esc_attr( $id ); ?>"
								<?php checked( $is_me || in_array( $id, $checked, true ) ); ?>
								<?php disabled( $is_me ); ?>>
							<?php echo esc_html( $user->display_name . ' (' . $id_label . ')' ); ?>
							<?php if ( $is_me ) : ?><strong>(you)</strong><?php endif; ?>
						</label>
					<?php endforeach; ?>
				</fieldset>

				<p><button type="submit" class="button button-primary"><?php echo $ghost['enabled'] ? 'Save changes' : 'Turn on Ghost Mode'; ?></button></p>
			</form>
		</div>

		<div class="cs-tk__warning">
			<strong>Ghost Mode is not a security feature.</strong>
			It hides the CS Toolkit settings page, Tools → Menu Manager, the toolkit's row and updates in the Plugins and Updates screens, and its notices.
			It changes what other administrators see, not what they can do: anyone with file, WP-CLI or database access can still find and disable it.
			The environment badge stays visible to every editor.
		</div>

		<?php if ( $ghost['enabled'] ) : ?>
			<div class="cs-tk__card">
				<h2>Turn off Ghost Mode</h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'cs_toolkit_disable_ghost' ); ?>
					<input type="hidden" name="action" value="cs_toolkit_disable_ghost">
					<p><label><input type="checkbox" name="confirm" value="1"> I understand that every administrator will see CS Toolkit again.</label></p>
					<p><button type="submit" class="button">Turn off Ghost Mode</button></p>
				</form>
			</div>
		<?php endif; ?>
	</div>

	<style>
		.cs-tk { max-width: 900px; }
		.cs-tk__ver { font-size: 13px; font-weight: 400; color: #646970; }
		.cs-tk__card { background: #fff; border: 1px solid #dcdcde; border-radius: 8px; padding: 8px 24px 16px; margin: 20px 0; }
		.cs-tk__card h2 { display: flex; align-items: center; gap: 10px; }
		.cs-tk__label { font-size: 12px; text-transform: uppercase; letter-spacing: .05em; color: #50575e; margin: 20px 0 4px; }
		.cs-tk__status { font-size: 12px; font-weight: 600; padding: 3px 10px; border-radius: 999px; }
		.cs-tk__status--on { background: #edfaef; color: #00a32a; }
		.cs-tk__status--off { background: #f0f0f1; color: #50575e; }
		.cs-tk__pill { font-size: 11px; font-weight: 600; padding: 2px 8px; border-radius: 3px; }
		.cs-tk__users label { display: block; margin: 8px 0; }
		.cs-tk__warning { background: #fcf0f1; border: 1px solid #f2c4c6; border-left: 4px solid #d63638; border-radius: 8px; padding: 14px 18px; line-height: 1.6; }
		.cs-tk__warning strong { color: #b32d2e; }
	</style>
	<?php
}
