<?php
/**
 * Module: Environment Indicator
 *
 * Color-coded chip with a pulsing status dot in the admin bar for the current
 * environment. On non-production sites it also adds a browser-tab prefix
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
 * Only allow simple hsl()/hex color values into inline CSS.
 */
function cs_toolkit_env_color( $value ) {
	$value = trim( (string) $value );
	return preg_match( '/^(#[0-9a-f]{3,8}|hsla?\([0-9.%\s,\/]+\))$/i', $value ) ? $value : 'currentColor';
}

/**
 * Resolve the current environment.
 *
 * @return array{label:string,tab:string,bg:string,fg:string,dot:string,key:string,host:string,source:string}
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

	// Per-environment display settings.
	// tab = browser-tab prefix ("" = none)
	// bg  = "-light" shade (chip background)
	// fg  = "-ultra-dark" shade (chip text)
	// dot = "-semi-dark" shade (pulsing status dot)
	// Hardcoded (no CSS variables) so it works on any site, front end and wp-admin.
	$envs = array(
		'production'  => array( 'label' => 'PRODUCTION',  'tab' => '',        'bg' => 'hsl(133 61% 85%)', 'fg' => 'hsl(133 61% 10%)', 'dot' => 'hsl(133 61% 35%)' ), // success
		'staging'     => array( 'label' => 'STAGING',     'tab' => '[STG]',   'bg' => 'hsl(45 100% 85%)', 'fg' => 'hsl(45 100% 10%)', 'dot' => 'hsl(45 100% 35%)' ), // warning
		'development' => array( 'label' => 'DEVELOPMENT', 'tab' => '[DEV]',   'bg' => 'hsl(354 70% 85%)', 'fg' => 'hsl(354 70% 10%)', 'dot' => 'hsl(354 70% 35%)' ), // danger
		'local'       => array( 'label' => 'LOCAL',       'tab' => '[LOCAL]', 'bg' => 'hsl(188 77% 85%)', 'fg' => 'hsl(188 77% 10%)', 'dot' => 'hsl(188 77% 35%)' ), // info
		'unknown'     => array( 'label' => 'UNKNOWN',     'tab' => '[?]',     'bg' => 'hsl(0 0% 85%)',    'fg' => 'hsl(0 0% 10%)',    'dot' => 'hsl(0 0% 35%)' ),    // neutral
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
 * Only show the chip to logged-in editors who can see the admin bar.
 */
function cs_toolkit_env_visible() {
	return is_admin_bar_showing() && current_user_can( 'edit_posts' );
}

/**
 * 1) Chip on the right side of the admin bar, just left of "Howdy".
 * Priority 100 runs after core's my-account item (priority 7).
 * Hover tooltip shows the hostname. Visible admins get a link to the settings
 * page; everyone else gets a plain chip.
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
		// Label in its own span so it can be trimmed to cap height for optical centering.
		'title'  => '<span class="cs-tk-env__label">' . esc_html( $env['label'] ) . '</span>',
		'meta'   => array(
			'class' => 'cs-tk-env cs-tk-env--' . sanitize_html_class( $env['key'] ),
			'title' => $env['host'],
		),
	);

	if ( current_user_can( 'manage_options' ) && cs_toolkit_user_can_see() ) {
		$node['href'] = cs_toolkit_settings_url();
	}

	$wp_admin_bar->add_node( $node );
}

/**
 * 2) Styles: chip, pulsing dot, mobile layout.
 * Selectors start with two IDs so they outrank core admin-bar rules.
 */
function cs_toolkit_env_styles() {
	if ( ! cs_toolkit_env_visible() ) {
		return;
	}

	$env = cs_toolkit_env_get();
	$bg  = cs_toolkit_env_color( $env['bg'] );
	$fg  = cs_toolkit_env_color( $env['fg'] );
	$dot = cs_toolkit_env_color( $env['dot'] );
	?>
	<style id="cs-tk-env-indicator">
		/* Chip: fixed height, contents centered by flexbox (not line-height) */
		#wpadminbar #wp-admin-bar-cs-tk-env > .ab-item,
		#wpadminbar #wp-admin-bar-cs-tk-env:hover > .ab-item {
			display: flex;
			align-items: center;
			box-sizing: border-box;
			height: 22px;
			margin: 5px 8px 5px 0; /* (32px bar - 22px chip) / 2 */
			padding: 0 8px;
			border-radius: 4px;
			background: <?php echo $bg; ?> !important;
			color: <?php echo $fg; ?> !important;
			font-size: 12px;
			font-weight: 600;
			line-height: 1;
			letter-spacing: 0.03em;
		}
		/* Plain chip (no settings link) shouldn't look clickable */
		#wpadminbar #wp-admin-bar-cs-tk-env > div.ab-item { cursor: default; }

		/* Label: core's "#wpadminbar *" reset gives every element 13px text and a
		   32px line-height, so inherit the chip's type instead. text-box trims the
		   box to cap height so all-caps text centers optically (ignored by older
		   browsers, which fall back to line-height: 1). */
		#wpadminbar #wp-admin-bar-cs-tk-env .cs-tk-env__label {
			display: block;
			font: inherit;
			line-height: 1;
			letter-spacing: inherit;
			color: inherit;
			text-box: trim-both cap alphabetic;
			/* The font's cap-height metric is slightly shorter than the rendered
			   glyphs, so the ink pokes ~1 device px above the trimmed box and the
			   text reads high. Nudge it down to center the ink, not the metric. */
			position: relative;
			top: 0.5px;
		}

		/* Status dot */
		#wpadminbar #wp-admin-bar-cs-tk-env > .ab-item::before {
			content: "";
			flex: none;
			width: 7px;
			height: 7px;
			margin: 0 6px 0 0;
			padding: 0;
			border-radius: 50%;
			background: <?php echo $dot; ?>;
			animation: cs-tk-env-pulse 2s ease-in-out infinite;
		}

		@keyframes cs-tk-env-pulse {
			0%, 100% { opacity: 1; }
			50%      { opacity: 0.3; }
		}

		/* No blinking for people who've asked the OS to reduce motion */
		@media (prefers-reduced-motion: reduce) {
			#wpadminbar #wp-admin-bar-cs-tk-env > .ab-item::before {
				animation: none;
			}
		}

		/* Mobile (46px bar): no room for text (the label pushes "My Account" onto a
		   second line), so the chip collapses to a round status light. */
		@media screen and (max-width: 782px) {
			#wpadminbar li#wp-admin-bar-cs-tk-env {
				display: block !important; /* core hides most items on mobile */
			}
			#wpadminbar #wp-admin-bar-cs-tk-env > .ab-item,
			#wpadminbar #wp-admin-bar-cs-tk-env:hover > .ab-item {
				justify-content: center;
				width: 26px;
				height: 26px;
				margin: 10px 6px; /* (46px bar - 26px chip) / 2 */
				padding: 0;
				border-radius: 50%;
			}
			#wpadminbar #wp-admin-bar-cs-tk-env > .ab-item::before {
				width: 9px;
				height: 9px;
				margin: 0;
			}
			#wpadminbar #wp-admin-bar-cs-tk-env .cs-tk-env__label {
				display: none;
			}
		}
	</style>
	<?php
}

/**
 * 3) Browser-tab prefix on non-production, e.g. "[STG] Home – Sedera".
 * Done in JS so it works regardless of Yoast/Divi title handling, and it never
 * reaches visitors or crawlers (logged-in editors only).
 *
 * Checks the capability only (not admin-bar visibility) so it also runs in
 * builders that hide the admin bar.
 */
function cs_toolkit_env_tab_prefix() {
	if ( ! current_user_can( 'edit_posts' ) ) {
		return;
	}

	$prefix = cs_toolkit_env_get()['tab'];
	if ( '' === $prefix ) {
		return;
	}
	?>
	<script>
	(function (p) {
		// Add the prefix unless it's already there (also prevents an observer loop,
		// since setting document.title triggers another mutation)
		function apply() {
			if (document.title.indexOf(p) !== 0) {
				document.title = p + " " + document.title;
			}
		}

		apply();

		// The block editor, Divi Visual Builder and Bricks rewrite the title after
		// load, sometimes by replacing the <title> element itself, so watch the
		// whole <head> and re-apply whenever anything title-related changes.
		if (window.MutationObserver && document.head) {
			new MutationObserver(apply).observe(document.head, {
				childList: true,
				subtree: true,
				characterData: true
			});
		}
	})(<?php echo wp_json_encode( $prefix ); ?>);
	</script>
	<?php
}
