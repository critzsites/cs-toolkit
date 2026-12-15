<?php
/**
 * Module: Environment Indicator
 *
 * Color-coded admin-bar badge for the current environment. On non-production
 * sites it also adds a stripe under the admin bar and a browser-tab prefix
 * ([STG], [DEV]). Logged-in editors only — visitors and crawlers never see it.
 *
 * Detection order (first match wins):
 *   1. Production hostnames saved in Settings → CS Toolkit (per site)
 *   2. cs_toolkit_env_hosts filter (hostname => environment), for edge cases
 *   3. WP_ENVIRONMENT_TYPE, only if explicitly set in wp-config.php
 *   4. Hostname patterns: localhost/.local/.test, and subdomains whose first
 *      part looks like staging (stg, staging, stage) or dev (dev, development)
 *   5. UNKNOWN (gray) — never guess "production"
 *
 * Replaces the WPCodeBox "Environment Indicator" snippet. While that snippet is
 * still active, this module stays off and shows an admin notice instead.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Wait until init so WPCodeBox snippets have run, then check for the old snippet.
 */
add_action( 'init', 'cs_toolkit_env_boot' );

function cs_toolkit_env_boot() {
	// Old snippet versions used critz_env_get(), newer ones cs_env_get().
	if ( function_exists( 'critz_env_get' ) || function_exists( 'cs_env_get' ) ) {
		add_action( 'admin_notices', 'cs_toolkit_env_conflict_notice' );
		return;
	}

	add_action( 'admin_bar_menu', 'cs_toolkit_env_admin_bar_node', 100 );
	add_action( 'admin_head', 'cs_toolkit_env_styles' );
	add_action( 'wp_head', 'cs_toolkit_env_styles' );
	add_action( 'admin_footer', 'cs_toolkit_env_tab_prefix' );
	add_action( 'wp_footer', 'cs_toolkit_env_tab_prefix' );
}

/**
 * Tell (visible) admins to disable the old snippet. Clears itself once they do.
 */
function cs_toolkit_env_conflict_notice() {
	if ( ! current_user_can( 'manage_options' ) || ! cs_toolkit_user_can_see() ) {
		return;
	}
	echo '<div class="notice notice-warning"><p><strong>CS Toolkit:</strong> '
		. 'the WPCodeBox "Environment Indicator" snippet is still active. '
		. 'Disable it in WPCodeBox; the toolkit version takes over automatically.</p></div>';
}

/**
 * Guess an environment from the hostname alone.
 *
 * Only subdomains are pattern-matched (3+ labels), so a production domain
 * like "brightdev.com" is never mistaken for dev.
 *
 * @return string|null
 */
function cs_toolkit_env_from_host_pattern( $host ) {
	if ( '' === $host ) {
		return null;
	}

	if ( 'localhost' === $host || '127.0.0.1' === $host || preg_match( '/\.(local|test|localhost)$/', $host ) ) {
		return 'local';
	}

	$labels = explode( '.', $host );
	if ( count( $labels ) < 3 ) {
		return null;
	}

	// First label, e.g. "sederastaging", "getadvocacystg", "staging", "dev-client".
	$first = $labels[0];

	if ( preg_match( '/(^|-)(staging|stage|stg)(-|$)|(staging|stg)$/', $first ) ) {
		return 'staging';
	}
	if ( preg_match( '/(^|-)(dev|development)(-|$)|dev$/', $first ) ) {
		return 'development';
	}

	return null;
}

/**
 * Resolve the current environment.
 *
 * @return array{label:string,tab:string,bg:string,fg:string,key:string,host:string,source:string}
 */
function cs_toolkit_env_get() {
	static $env = null;
	if ( null !== $env ) {
		return $env;
	}

	// Actual request host (strip port if present). Empty under WP-CLI.
	$host = strtolower( preg_replace( '/:\d+$/', '', isset( $_SERVER['HTTP_HOST'] ) ? $_SERVER['HTTP_HOST'] : '' ) );

	$key    = null;
	$source = 'none';

	// 1) Saved production hostnames.
	if ( $host && in_array( $host, cs_toolkit_prod_hosts(), true ) ) {
		$key    = 'production';
		$source = 'production hostnames setting';
	}

	// 2) Code-level host map for edge cases.
	if ( ! $key ) {
		$map = (array) apply_filters( 'cs_toolkit_env_hosts', array() );
		if ( isset( $map[ $host ] ) ) {
			$key    = $map[ $host ];
			$source = 'cs_toolkit_env_hosts filter';
		}
	}

	// 3) WP's constant — ONLY if explicitly set (unset, it defaults to "production").
	if ( ! $key && ( defined( 'WP_ENVIRONMENT_TYPE' ) || getenv( 'WP_ENVIRONMENT_TYPE' ) ) ) {
		$key    = wp_get_environment_type();
		$source = 'WP_ENVIRONMENT_TYPE';
	}

	// 4) Hostname patterns.
	if ( ! $key ) {
		$key = cs_toolkit_env_from_host_pattern( $host );
		if ( $key ) {
			$source = 'hostname pattern';
		}
	}

	// Per-environment display settings. tab = browser-tab prefix ("" = none).
	$envs = array(
		'production'  => array( 'label' => 'PRODUCTION',  'tab' => '',        'bg' => '#1e8a3e', 'fg' => '#fff' ),
		'staging'     => array( 'label' => 'STAGING',     'tab' => '[STG]',   'bg' => '#f0b400', 'fg' => '#1d2327' ),
		'development' => array( 'label' => 'DEVELOPMENT', 'tab' => '[DEV]',   'bg' => '#d63638', 'fg' => '#fff' ),
		'local'       => array( 'label' => 'LOCAL',       'tab' => '[LOCAL]', 'bg' => '#2271b1', 'fg' => '#fff' ),
		'unknown'     => array( 'label' => 'UNKNOWN',     'tab' => '[?]',     'bg' => '#646970', 'fg' => '#fff' ),
	);

	if ( ! isset( $envs[ $key ] ) ) {
		$key    = 'unknown';
		$source = 'no match — add this host under Production hostnames if it is live';
	}

	return $env = array_merge(
		$envs[ $key ],
		array(
			'key'    => $key,
			'host'   => $host,
			'source' => $source,
		)
	);
}

/**
 * Only show indicators to logged-in editors who can see the admin bar.
 */
function cs_toolkit_env_visible() {
	return is_admin_bar_showing() && current_user_can( 'edit_posts' );
}

/**
 * 1) Badge on the right side of the admin bar, just left of "Howdy".
 * Visible admins get a link to the settings page; everyone else gets a plain badge.
 *
 * @param WP_Admin_Bar $wp_admin_bar Admin bar instance.
 */
function cs_toolkit_env_admin_bar_node( $wp_admin_bar ) {
	if ( ! current_user_can( 'edit_posts' ) ) {
		return;
	}

	$env  = cs_toolkit_env_get();
	$node = array(
		'id'     => 'cs-tk-env',
		'parent' => 'top-secondary',
		// Prefix wrapped in a span so it can be hidden on narrow screens.
		'title'  => '<span class="cs-tk-env__prefix">Environment: </span>' . esc_html( $env['label'] ),
		'meta'   => array(
			'class' => 'cs-tk-env cs-tk-env--' . sanitize_html_class( $env['key'] ),
			'title' => $env['host'], // hover tooltip shows the hostname
		),
	);

	if ( current_user_can( 'manage_options' ) && cs_toolkit_user_can_see() ) {
		$node['href'] = cs_toolkit_settings_url();
	}

	$wp_admin_bar->add_node( $node );
}

/**
 * Styles: badge colors, non-production stripe, mobile visibility.
 */
function cs_toolkit_env_styles() {
	if ( ! cs_toolkit_env_visible() ) {
		return;
	}

	$env  = cs_toolkit_env_get();
	$bg   = sanitize_hex_color( $env['bg'] );
	$fg   = sanitize_hex_color( $env['fg'] );
	$prod = ( 'production' === $env['key'] );
	?>
	<style id="cs-tk-env-indicator">
		/* Badge */
		#wpadminbar #wp-admin-bar-cs-tk-env > .ab-item,
		#wpadminbar #wp-admin-bar-cs-tk-env:hover > .ab-item {
			background: <?php echo $bg; ?> !important;
			color: <?php echo $fg; ?> !important;
			font-weight: 600;
		}
		#wpadminbar #wp-admin-bar-cs-tk-env > div.ab-item { cursor: default; }
		<?php if ( ! $prod ) : ?>
		/* 2) Full-width stripe under the admin bar (overlays content, no layout shift) */
		#wpadminbar { box-shadow: 0 4px 0 <?php echo $bg; ?>; }
		<?php endif; ?>

		/* 3) Mobile: no room for a text badge. Hide it and rely on the stripe;
		   no stripe = production. */
		@media screen and (max-width: 782px) {
			#wpadminbar li#wp-admin-bar-cs-tk-env { display: none !important; }
			<?php if ( ! $prod ) : ?>
			#wpadminbar { box-shadow: 0 6px 0 <?php echo $bg; ?>; }
			<?php endif; ?>
		}
	</style>
	<?php
}

/**
 * 4) Browser-tab prefix on non-production, e.g. "[STG] Home – Sedera".
 * Done in JS so it works regardless of Yoast/Divi title handling.
 */
function cs_toolkit_env_tab_prefix() {
	if ( ! cs_toolkit_env_visible() ) {
		return;
	}

	$prefix = cs_toolkit_env_get()['tab'];
	if ( '' === $prefix ) {
		return;
	}
	?>
	<script>
	(function (p) {
		// Guard against double-prefixing
		if (document.title.indexOf(p) !== 0) {
			document.title = p + " " + document.title;
		}
	})(<?php echo wp_json_encode( $prefix ); ?>);
	</script>
	<?php
}
