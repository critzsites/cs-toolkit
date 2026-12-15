<?php
/**
 * Module: Menu Manager
 *
 * Port of the FWS Admin Menu Manager WPCodeBox snippet (v3.5.2). Logic, UI and
 * stored data are unchanged on purpose:
 *   - option   fws_menu_manager_config  (each site's existing setup carries over)
 *   - user meta fws_mm_collapsed, fws_mm_preview_until
 *   - filters  fws_mm_*, kill switch FWS_MM_DISABLE, escape hatch ?fws_show_all=1
 *
 * Changes from the snippet:
 *   - Class is CS_Toolkit_Menu_Manager, aliased to FWS_Menu_Manager. The snippet
 *     starts with `if ( class_exists( 'FWS_Menu_Manager' ) ) return;`, so while
 *     both exist the snippet stands down by itself. Delete it once switched.
 *   - If the snippet somehow loaded first, this module stays off and shows a notice.
 *   - Ghost Mode also hides Tools → Menu Manager from admins not on its list.
 */

/**
 * FWS — Admin Menu Manager (Groups, Hide, Rename, Harden)
 * ==================================================================
 * Version: 3.5.2 (snippet) — CS Toolkit module since 2.2.0
 * Context: wp-admin only.
 *
 * WHAT IT DOES
 * ------------
 *  1. GROUP the left sidebar under custom headers, with drag ordering.
 *     Groups are collapsible; each user's open/closed state is stored on
 *     their own account, so the sidebar renders already-collapsed with no
 *     flash of the full menu.
 *  2. RENAME items and swap their dashicon.
 *  3. HIDE top-level items (and specific submenus) from everyone except
 *     the privileged users you list.
 *  4. HARDEN (optional): strip dangerous capabilities and/or block direct
 *     URL access to hidden screens — because hiding a menu item does NOT
 *     stop anyone from typing /wp-admin/plugins.php.
 *  5. PREVIEW: privileged users get an admin-bar toggle to see the menu
 *     as a normal user sees it. Auto-expires after 30 minutes.
 *
 * CHANGELOG
 * ---------
 *  3.5.2  Role-dependent menu slugs are matched to the item you configured.
 *         Some items register under a different slug for lower roles
 *         (Users becomes profile.php; Yoast SEO becomes wpseo_page_academy),
 *         so they used to escape their group and hide rules. Matching uses
 *         a built-in alias list (filter: fws_mm_slug_aliases), then the
 *         item label as remembered from the last save.
 *  3.5.1  Group headers no longer show when none of their items are
 *         visible to the user. Items the user lacks the capability for
 *         (and that have no reachable submenu) are dropped before groups
 *         are built, instead of being removed later by WordPress and
 *         leaving an empty header behind.
 *  3.5.0  Per-role rules.
 *         - Hide an item for specific roles only (item editor, pencil).
 *           Hidden only when ALL of a user's roles are ticked, so an admin
 *           who also holds Editor is not affected. The Hidden column still
 *           means "everyone except privileged users".
 *         - Role restrictions (Hardening): "Can't edit pages" and "No
 *           unfiltered HTML", applied at runtime through user_has_cap. The
 *           stored roles are never modified; untick to undo.
 *         - Block direct URLs now also covers post.php / post-new.php for
 *           post types whose list screen is hidden (e.g. popups).
 *         - Sidebar preview can show the menu as a specific role.
 *         Fully backward compatible: existing configs behave as before.
 *  3.4.1  Group headers are now a flex row: label and toggle arrow share
 *         one vertical center, padding is symmetric (8px above and below),
 *         and open/collapsed headers are the same height.
 *
 * SETUP
 * -----
 *  - Ships with CS Toolkit. Turn off per site with
 *    define( 'CS_TOOLKIT_MENU_MANAGER', false );
 *  - Go to Tools → Menu Manager (or the admin-bar shortcut).
 *  - Put your login OR email OR user ID in "Privileged users".
 *  - Drag items into groups, or into the Hidden column. Save.
 *
 * SAFETY VALVES
 * -------------
 *  - Append ?fws_show_all=1 to any admin URL to temporarily restore the
 *    full menu (requires manage_options).
 *  - Add   define( 'FWS_MM_DISABLE', true );   to wp-config.php to switch
 *    Menu Manager off (same switch the snippet used).
 *
 * KNOWN LIMITS
 * ------------
 *  - URL blocking is best-effort, not a permission system. Hiding
 *    users.php does not block user-edit.php. Capability enforcement is
 *    the real control; a purpose-built role is better still.
 *  - Icon overrides set $menu[6]. Plugins that paint their icon via CSS
 *    on the menu <li> (Divi, WP Engine) may keep their own artwork.
 *  - index.php can never be hidden, and if the config ends up hiding
 *    everything the Dashboard is restored rather than shipping an empty
 *    sidebar.
 * ==================================================================
 */

defined( 'ABSPATH' ) || exit;

// Same kill switch as the snippet (define in wp-config.php).
if ( defined( 'FWS_MM_DISABLE' ) && FWS_MM_DISABLE ) { return; }

// The snippet ran in wp-admin only ("Admin only (Backend)"); keep that.
if ( ! is_admin() ) { return; }

// The snippet's class already exists: it loaded before us. Don't run twice.
if ( class_exists( 'FWS_Menu_Manager' ) ) {
	add_action(
		'admin_notices',
		function () {
			if ( ! current_user_can( 'manage_options' ) || ! cs_toolkit_user_can_see() ) { return; }
			echo '<div class="notice notice-warning"><p><strong>CS Toolkit:</strong> '
				. 'the WPCodeBox "Admin Menu Manager" snippet loaded first, so the toolkit\'s Menu Manager is off. '
				. 'Disable the snippet in WPCodeBox; your menu setup carries over automatically.</p></div>';
		}
	);
	return;
}

class CS_Toolkit_Menu_Manager {

	/* ----------------------------------------------------------------
	 * Constants
	 * ---------------------------------------------------------------- */
	const OPTION       = 'fws_menu_manager_config';
	const STATE_META   = 'fws_mm_preview_until'; // per-user, timestamp
	const SLUG         = 'fws-menu-manager';
	const NONCE_TOGGLE = 'fws_mm_toggle';
	const NONCE_COLLAPSE = 'fws_mm_collapse';
	const COLLAPSE_META  = 'fws_mm_collapsed';   // per-user, gid => bool
	const NONCE_SAVE   = 'fws_mm_save';
	const SCHEMA       = 7;                      // bump to trigger migrations
	const PREVIEW_TTL  = 1800;                   // 30 minutes

	/** @var array slug => array( 'label' => string, 'icon' => string ) */
	private $all_items = array();

	/** @var bool re-entrancy guard for the user_has_cap filter */
	private $in_cap_filter = false;

	/** @var array|null runtime config cache */
	private $config = null;

	/** @var array|null per-user collapsed-group state */
	private $collapsed = null;

	/** @var array role => name, set while rendering the settings page */
	private $roles_ui = array();

	public function __construct() {
		// Menu pipeline. Snapshot must run before we rebuild.
		add_action( 'admin_menu', array( $this, 'snapshot_menu' ), 9990 );
		add_action( 'admin_menu', array( $this, 'register_page' ) );
		add_action( 'admin_menu', array( $this, 'apply_menu' ), 9999 );
		// Late submenu sweep: some plugins register submenus after admin_menu.
		add_action( 'admin_head', array( $this, 'late_submenu_sweep' ), 1 );

		// Assets.
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		// Admin bar: preview toggle + shortcut to this screen.
		add_action( 'admin_bar_menu', array( $this, 'admin_bar_nodes' ), 999 );
		add_action( 'admin_footer', array( $this, 'footer_script' ) );
		add_action( 'wp_ajax_fws_mm_toggle', array( $this, 'ajax_toggle' ) );

		// Accordion runtime. Runs for every logged-in user, not just admins.
		add_action( 'admin_footer', array( $this, 'runtime_script' ) );
		add_action( 'wp_ajax_fws_mm_collapse', array( $this, 'ajax_collapse' ) );

		// Optional hardening.
		add_filter( 'user_has_cap', array( $this, 'filter_caps' ), 10, 4 );
		add_action( 'admin_init', array( $this, 'block_direct_access' ), 1 );
	}

	/* ================================================================
	 * CONFIG
	 * ================================================================ */

	/**
	 * Default configuration. Deliberately conservative: nothing is hidden
	 * and no hardening is on until you opt in.
	 */
	private function defaults() {
		return array(
			'schema'           => self::SCHEMA,
			'privileged'       => array(),   // login / email / ID, set on first save
			'unassigned_label' => 'Other',
			'groups'           => array(
				array(
					'label'  => 'Content',
					'items'  => array( 'index.php', 'edit.php?post_type=page', 'upload.php' ),
					'hidden' => false,
				),
			),
			'hidden'       => array(),
			'hidden_sub'   => array(),
			'labels'       => array(),   // slug => custom label
			'icons'        => array(),   // slug => dashicons-*
			'collapsible'  => true,
			'enforce_caps' => false,
			'block_urls'   => false,
			'role_hidden'   => array(),  // slug => array( role, … ) hidden for those roles only
			'role_restrict' => array(),  // role => array( restriction_key => true )
			'base_labels'   => array(),  // slug => label as an admin saw it (for slug matching)
		);
	}

	/**
	 * Restrictions that can be switched on per role. Each strips a fixed set
	 * of capabilities at runtime (user_has_cap); the stored role is never
	 * touched. Filterable so a site can add its own.
	 *
	 * Popups and other plugin post types are deliberately NOT here: most of
	 * them reuse edit_posts, so stripping their capability would also stop
	 * the role writing blog posts. Hide them per role and turn on "Block
	 * direct URLs" instead.
	 */
	private function restriction_defs() {
		return apply_filters( 'fws_mm_role_restrictions', array(
			'no_pages' => array(
				'label' => "Can't edit pages",
				'help'  => 'Removes every page capability: the Pages menu disappears and pages cannot be opened, edited, published or deleted, including through the block editor.',
				'caps'  => array(
					'edit_pages', 'edit_others_pages', 'edit_published_pages', 'edit_private_pages',
					'publish_pages', 'read_private_pages',
					'delete_pages', 'delete_others_pages', 'delete_published_pages', 'delete_private_pages',
				),
			),
			'no_unfiltered_html' => array(
				'label' => 'No unfiltered HTML',
				'help'  => 'Scripts, iframes and other unsafe code are stripped when this role saves content. Normal formatting, links and images are unaffected.',
				'caps'  => array( 'unfiltered_html' ),
			),
		) );
	}

	/**
	 * Roles offered in the editor: roles that currently have users, plus any
	 * role already referenced in the config (so a rule never becomes
	 * invisible just because its last user was removed).
	 *
	 * @return array role => display name
	 */
	private function editable_roles_list() {
		$cfg    = $this->get_config();
		$counts = count_users();
		$want   = array();

		foreach ( (array) ( $counts['avail_roles'] ?? array() ) as $role => $n ) {
			if ( $n > 0 ) { $want[ $role ] = true; }
		}
		foreach ( (array) $cfg['role_hidden'] as $roles ) {
			foreach ( (array) $roles as $r ) { $want[ $r ] = true; }
		}
		foreach ( array_keys( (array) $cfg['role_restrict'] ) as $r ) { $want[ $r ] = true; }

		$names = wp_roles()->get_names();
		$out   = array();
		foreach ( array_keys( $want ) as $role ) {
			if ( 'none' === $role ) { continue; }
			$out[ $role ] = isset( $names[ $role ] ) ? translate_user_role( $names[ $role ] ) : $role;
		}
		return $out;
	}

	/**
	 * Does a per-role rule apply to this user? Only when EVERY role the user
	 * holds is in the list. A user with no roles is never matched.
	 */
	private function roles_all_in( $user_roles, $listed ) {
		$user_roles = array_values( array_filter( (array) $user_roles ) );
		if ( empty( $user_roles ) || empty( $listed ) ) { return false; }
		return ! array_diff( $user_roles, (array) $listed );
	}

	private function get_config() {
		if ( is_array( $this->config ) ) { return $this->config; }

		$cfg = get_option( self::OPTION );
		if ( ! is_array( $cfg ) ) { $cfg = $this->defaults(); }

		$stored_schema = isset( $cfg['schema'] ) ? (int) $cfg['schema'] : 1;

		// --- Migration from schema 3 -------------------------------------
		// Schema 3 nested the menu config inside profiles[] keyed by role
		// and user. That is gone; lift the default profile back to the top
		// level so nobody loses a layout on downgrade.
		if ( isset( $cfg['profiles'] ) && is_array( $cfg['profiles'] ) ) {
			$default = isset( $cfg['profiles']['default'] ) && is_array( $cfg['profiles']['default'] )
				? $cfg['profiles']['default']
				: array();

			foreach ( array( 'unassigned_label', 'groups', 'hidden', 'hidden_sub', 'labels', 'icons' ) as $migrate ) {
				if ( isset( $default[ $migrate ] ) ) { $cfg[ $migrate ] = $default[ $migrate ]; }
			}
			unset( $cfg['profiles'] );
		}

		// Schema 5 dropped the protected-accounts feature.
		unset( $cfg['protected_users'] );

		$cfg = wp_parse_args( $cfg, $this->defaults() );

		if ( $stored_schema < self::SCHEMA ) {
			$cfg['schema'] = self::SCHEMA;
			update_option( self::OPTION, $cfg );

			// Clean up per-user preview-as meta left behind by schema 3.
			delete_metadata( 'user', 0, 'fws_mm_preview_as', '', true );
		}

		$this->config = $cfg;
		return $cfg;
	}

	/* ================================================================
	 * IDENTITY & STATE
	 * ================================================================ */

	/**
	 * Is this user exempt from hiding?
	 *
	 * v1 compared only against user_login, which silently failed whenever
	 * the admin typed an email address. We now accept login, email, or ID.
	 *
	 * @param WP_User|null $user Defaults to the current user.
	 */
	private function is_privileged( $user = null ) {
		if ( null === $user ) { $user = wp_get_current_user(); }
		if ( ! $user instanceof WP_User || ! $user->ID ) { return false; }

		// Network super admins always pass. Guarded by is_multisite() because
		// on single site is_super_admin() calls user_can() -> user_has_cap,
		// which would recurse straight back into filter_caps().
		if ( is_multisite() && is_super_admin( $user->ID ) ) { return true; }

		$cfg  = $this->get_config();
		$list = array_map( 'strtolower', array_map( 'trim', (array) $cfg['privileged'] ) );
		if ( empty( $list ) ) { return false; }

		return in_array( strtolower( $user->user_login ), $list, true )
			|| in_array( strtolower( $user->user_email ), $list, true )
			|| in_array( (string) $user->ID, $list, true );
	}

	/** Is the privileged user currently previewing the restricted menu? */
	private function preview_active() {
		$until = (int) get_user_meta( get_current_user_id(), self::STATE_META, true );
		return $until > time();
	}

	/** Should hidden items actually be hidden for the CURRENT user right now? */
	private function should_hide() {
		// Escape hatch: ?fws_show_all=1 on any admin URL.
		if ( isset( $_GET['fws_show_all'] ) && current_user_can( 'manage_options' ) ) {
			return false;
		}
		if ( ! $this->is_privileged() ) { return true; }
		return $this->preview_active();
	}

	/**
	 * Stable id for a group, derived from its label. Renaming a group
	 * resets its collapsed state, which is the behaviour you want: a
	 * renamed group is effectively a new one.
	 */
	private function group_id( $label ) {
		$id = sanitize_title( (string) $label );
		return '' !== $id ? $id : 'group';
	}

	/** This user's explicit collapse overrides: gid => bool. */
	private function collapsed_state() {
		if ( is_array( $this->collapsed ) ) { return $this->collapsed; }
		$raw = get_user_meta( get_current_user_id(), self::COLLAPSE_META, true );
		$this->collapsed = is_array( $raw ) ? $raw : array();
		return $this->collapsed;
	}

	/**
	 * Is this group collapsed for the current user right now?
	 *
	 * The user's own choice wins; otherwise fall back to the group's
	 * "starts collapsed" default from the editor.
	 */
	private function is_group_collapsed( $gid, $group ) {
		$state = $this->collapsed_state();
		if ( array_key_exists( $gid, $state ) ) { return (bool) $state[ $gid ]; }
		return ! empty( $group['collapsed'] );
	}

	/**
	 * Items WordPress must never let you hide, or you strand the user with
	 * an empty sidebar and no way back to the Dashboard.
	 */
	private function is_safety_item( $slug ) {
		return in_array( $slug, apply_filters( 'fws_mm_safety_items', array( 'index.php' ) ), true );
	}

	/**
	 * Every top-level slug that should disappear for the CURRENT user:
	 * Hidden column + hidden groups + items hidden for all of this user's
	 * roles. Callers only use it when should_hide() is true.
	 */
	private function hidden_slugs() {
		$cfg = $this->get_config();

		$out = array();
		foreach ( (array) $cfg['hidden'] as $s ) { $out[ $s ] = true; }
		foreach ( (array) $cfg['groups'] as $g ) {
			if ( ! empty( $g['hidden'] ) ) {
				foreach ( (array) ( isset( $g['items'] ) ? $g['items'] : array() ) as $s ) {
					$out[ $s ] = true;
				}
			}
		}

		// Per-role hides. A privileged user previewing the client menu has
		// no client role, so these only show up in a real session (or in
		// the role picker on the Sidebar preview).
		$user = wp_get_current_user();
		if ( $user instanceof WP_User && $user->ID ) {
			foreach ( (array) $cfg['role_hidden'] as $s => $roles ) {
				if ( $this->roles_all_in( $user->roles, $roles ) ) { $out[ $s ] = true; }
			}
		}

		foreach ( array_keys( $out ) as $s ) {
			if ( $this->is_safety_item( $s ) ) { unset( $out[ $s ] ); }
		}

		return array_keys( $out );
	}

	/* ================================================================
	 * MENU: snapshot
	 * ================================================================ */

	public function snapshot_menu() {
		global $menu;
		if ( empty( $menu ) || ! is_array( $menu ) ) { return; }

		foreach ( $menu as $item ) {
			if ( ! isset( $item[2], $item[0] ) ) { continue; }
			if ( $this->is_separator( $item ) ) { continue; }
			if ( 0 === strpos( $item[2], 'fws-group-' ) ) { continue; }
			if ( ! $this->is_manageable_item( $item, $item[2] ) ) { continue; }

			$label = $this->clean_label( $item[0] );

			$this->all_items[ $item[2] ] = array(
				'label' => ( '' !== $label ) ? $label : $item[2],
				// Raw, NOT normalised. Plugins store a dashicon class, an image
				// URL, a base64 SVG, or "none"/"div" here. Flattening them all
				// to a dashicon is what turned every plugin icon into a gear.
				'icon'  => isset( $item[6] ) ? (string) $item[6] : '',
			);
		}
	}

	/**
	 * Should this item appear in the editor at all?
	 *
	 * Two cases get filtered out:
	 *  - screens the current administrator lacks the capability for
	 *  - dead screens: the legacy Links manager when link_manager_enabled
	 *    is off, and taxonomy screens whose manage_terms cap you lack
	 *
	 * Without this, the board fills up with items you can configure but
	 * nobody can ever reach.
	 */
	private function is_manageable_item( $item, $slug ) {
		$cap = isset( $item[1] ) ? (string) $item[1] : 'read';
		if ( '' !== $cap && ! current_user_can( $cap ) ) { return false; }

		$path  = (string) wp_parse_url( $slug, PHP_URL_PATH );
		$query = wp_parse_args( (string) wp_parse_url( $slug, PHP_URL_QUERY ) );

		if ( 'edit-tags.php' !== basename( $path ) || empty( $query['taxonomy'] ) ) {
			return true;
		}

		$taxonomy_name = sanitize_key( (string) $query['taxonomy'] );
		if ( 'link_category' === $taxonomy_name && ! get_option( 'link_manager_enabled' ) ) {
			return false;
		}

		$taxonomy = get_taxonomy( $taxonomy_name );
		return $taxonomy instanceof WP_Taxonomy && current_user_can( $taxonomy->cap->manage_terms );
	}

	private function is_separator( $item ) {
		return isset( $item[4] ) && false !== strpos( (string) $item[4], 'wp-menu-separator' );
	}

	/**
	 * Turn a raw menu label into plain text.
	 *
	 * v1 stripped tags first, which fused count-bubble digits onto the
	 * label ("Forms1", "Yoast SEO 00 notifications"). The bubble markup has
	 * to go BEFORE the tag strip.
	 */
	private function clean_label( $raw ) {
		$raw = (string) $raw;

		// Remove update/pending/awaiting count bubbles, including their digits.
		$raw = preg_replace(
			'#<span[^>]*class=["\'][^"\']*(count|update|awaiting|pending)[^"\']*["\'][^>]*>.*?</span>#is',
			'',
			$raw
		);

		$raw = wp_strip_all_tags( $raw );
		$raw = preg_replace( '/\s*\d+\s*$/', '', trim( $raw ) ); // belt and braces
		return trim( $raw );
	}

	/**
	 * Validate a user-supplied icon override. Overrides must be dashicons —
	 * that is the only form WordPress renders from $menu[6] without the
	 * plugin's own stylesheet cooperating.
	 *
	 * @return string 'dashicons-foo' or '' if invalid.
	 */
	private function sanitize_dashicon( $raw ) {
		$raw = sanitize_html_class( trim( (string) $raw ) );
		return ( 0 === strpos( $raw, 'dashicons-' ) ) ? $raw : '';
	}

	/**
	 * Render a menu icon faithfully on the Menu Manager board.
	 *
	 * Four cases, because plugins are inconsistent about $menu[6]:
	 *   'dashicons-foo'          -> dashicon
	 *   'https://…' / 'data:…'   -> <img>, forced to a grey silhouette so
	 *                               white sidebar SVGs stay visible on white
	 *   'none' / 'div' / ''      -> monogram. The plugin paints this one via
	 *                               CSS scoped to #adminmenu, which we cannot
	 *                               reproduce inside .wrap. A generic gear
	 *                               here would be a lie.
	 */
	private function icon_markup( $icon, $label ) {
		$icon = trim( (string) $icon );

		if ( 0 === strpos( $icon, 'dashicons-' ) ) {
			return '<span class="fws-ico dashicons ' . esc_attr( $icon ) . '" aria-hidden="true"></span>';
		}

		if ( preg_match( '#^(https?:)?//|^data:image/#i', $icon ) ) {
			// esc_attr, not esc_url: esc_url would need a custom protocol
			// whitelist for data: URIs and we have already matched the prefix.
			return '<img class="fws-ico fws-ico-img" src="' . esc_attr( $icon ) . '" alt="" aria-hidden="true">';
		}

		$letter = function_exists( 'mb_substr' )
			? mb_strtoupper( mb_substr( $label, 0, 1 ) )
			: strtoupper( substr( $label, 0, 1 ) );

		return '<span class="fws-ico fws-ico-mono" aria-hidden="true">' . esc_html( $letter ) . '</span>';
	}

	/* ================================================================
	 * MENU: hide, rename, reorder
	 * ================================================================ */

	public function apply_menu() {
		global $menu;
		if ( empty( $menu ) || ! is_array( $menu ) ) { return; }

		$cfg  = $this->get_config();
		$hide = $this->should_hide();

		// 1) Remove hidden submenus.
		if ( $hide && ! empty( $cfg['hidden_sub'] ) ) {
			$this->remove_hidden_submenus( $cfg['hidden_sub'] );
		}

		$hidden_top  = $hide ? array_flip( $this->hidden_slugs() ) : array();
		$collapsible = ! empty( $cfg['collapsible'] );

		// 2) Index real items, applying label/icon overrides as we go.
		//    Items are keyed by their canonical slug, so a role-dependent
		//    slug (profile.php for users.php) lands in the right group and
		//    obeys the right hide rules. The link itself is untouched.
		$configured = $this->configured_slugs();
		$present    = array();
		foreach ( $menu as $item ) {
			if ( isset( $item[2] ) ) { $present[ $item[2] ] = true; }
		}

		$by_slug = array();
		foreach ( $menu as $item ) {
			if ( ! isset( $item[2] ) ) { continue; }
			if ( $this->is_separator( $item ) ) { continue; }
			if ( 0 === strpos( $item[2], 'fws-group-' ) ) { continue; }

			$slug = $this->canonical_slug( $item, $configured, $present );
			if ( isset( $by_slug[ $slug ] ) ) { $slug = $item[2]; } // never merge two real items

			if ( isset( $hidden_top[ $slug ] ) ) { continue; }
			if ( ! $this->user_can_reach( $item ) ) { continue; }

			if ( ! empty( $cfg['labels'][ $slug ] ) ) {
				$item[0] = esc_html( $cfg['labels'][ $slug ] );
			}
			$override = ! empty( $cfg['icons'][ $slug ] ) ? $this->sanitize_dashicon( $cfg['icons'][ $slug ] ) : '';
			if ( '' !== $override ) {
				$item[6] = $override;
				// Plugins that paint their icon with CSS will keep doing so
				// unless we give ourselves a hook to null it out.
				$item[4] = trim( ( isset( $item[4] ) ? $item[4] : '' ) . ' fws-icon-override' );
			}

			$by_slug[ $slug ] = $item;
		}

		// 3) Rebuild with group headers.
		$used     = array();
		$new_menu = array();
		$pos      = 1;

		/**
		 * Group headers are fake menu items. When collapsible they also
		 * carry fws-menu-toggle, which the runtime script turns into a
		 * real role="button" with aria-expanded.
		 */
		$add_header = function ( $label, $gid, $toggle = false, $collapsed = false ) use ( &$new_menu, &$pos ) {
			$label = trim( (string) $label );
			if ( '' === $label ) { return; }

			$classes = 'wp-not-current-submenu menu-top fws-menu-group';
			if ( $toggle )    { $classes .= ' fws-menu-toggle'; }
			if ( $collapsed ) { $classes .= ' fws-collapsed'; }

			$slug = 'fws-group-' . $gid;
			$new_menu[ $pos++ ] = array(
				esc_html( $label ),
				'read',
				$slug,
				'',
				$classes,
				$slug,   // becomes the <li id="">, which the runtime targets
				'',
			);
		};

		/** Tag a member so the runtime can show/hide it by group. */
		$tag_member = function ( $item, $gid, $collapsed ) {
			$item[4] = trim( ( isset( $item[4] ) ? $item[4] : '' )
				. ' fws-member fws-in-' . $gid
				. ( $collapsed ? ' fws-hidden-member' : '' ) );
			return $item;
		};

		foreach ( (array) $cfg['groups'] as $group ) {
			$items = array();
			foreach ( (array) ( isset( $group['items'] ) ? $group['items'] : array() ) as $slug ) {
				if ( isset( $by_slug[ $slug ] ) && ! isset( $used[ $slug ] ) ) {
					$items[]      = $by_slug[ $slug ];
					$used[ $slug ] = true;
				}
			}
			if ( empty( $items ) ) { continue; }

			$label     = isset( $group['label'] ) ? $group['label'] : '';
			$gid       = $this->group_id( $label );
			$collapsed = $collapsible && $this->is_group_collapsed( $gid, $group );

			$add_header( $label, $gid, $collapsible, $collapsed );
			foreach ( $items as $gi ) {
				$new_menu[ $pos++ ] = $collapsible ? $tag_member( $gi, $gid, $collapsed ) : $gi;
			}
		}

		// 4) Anything not placed in a group.
		if ( false !== $cfg['unassigned_label'] ) {
			$leftovers = array();
			foreach ( $by_slug as $slug => $item ) {
				if ( ! isset( $used[ $slug ] ) ) { $leftovers[] = $item; }
			}
			if ( ! empty( $leftovers ) ) {
				$gid       = $this->group_id( $cfg['unassigned_label'] );
				$collapsed = $collapsible && $this->is_group_collapsed( $gid, array() );

				$add_header( $cfg['unassigned_label'], $gid, $collapsible, $collapsed );
				foreach ( $leftovers as $li ) {
					$new_menu[ $pos++ ] = $collapsible ? $tag_member( $li, $gid, $collapsed ) : $li;
				}
			}
		}

		// 5) Safety net. If the config hides everything, put the Dashboard
		// back rather than handing someone an empty sidebar.
		$real = 0;
		foreach ( $new_menu as $mi ) {
			if ( isset( $mi[2] ) && 0 !== strpos( $mi[2], 'fws-group-' ) ) { ++$real; }
		}
		if ( 0 === $real ) {
			$new_menu[ $pos++ ] = array(
				__( 'Dashboard' ), 'read', 'index.php', '',
				'menu-top menu-icon-dashboard', 'menu-dashboard', 'dashicons-dashboard',
			);
		}

		$menu = $new_menu;
	}

	/**
	 * Will WordPress actually show this top-level item to the current user?
	 *
	 * apply_menu() runs inside admin_menu, before wp-admin/menu.php strips
	 * items the user lacks the capability for. Without this check a group
	 * whose items are all unreachable still gets its header, and WordPress
	 * then removes the items underneath it, leaving an empty header.
	 *
	 * Mirrors core: an item is reachable if the user has its capability, or
	 * has the capability for at least one of its submenu entries (core then
	 * points the parent at that submenu).
	 */
	private function user_can_reach( $item ) {
		$cap = isset( $item[1] ) ? (string) $item[1] : 'read';
		if ( '' === $cap || current_user_can( $cap ) ) { return true; }

		global $submenu;
		$slug = isset( $item[2] ) ? $item[2] : '';
		foreach ( (array) ( $submenu[ $slug ] ?? array() ) as $sub ) {
			if ( isset( $sub[1] ) && current_user_can( $sub[1] ) ) { return true; }
		}
		return false;
	}

	/**
	 * Known slugs that change with the user's capabilities. Key = the slug a
	 * lower role gets, value = the slug the configuring admin sees.
	 */
	private function slug_aliases() {
		return apply_filters( 'fws_mm_slug_aliases', array(
			'profile.php'        => 'users.php',        // core: Users -> Profile without list_users
			'wpseo_page_academy' => 'wpseo_dashboard',  // Yoast SEO without wpseo_manage_options
			'wpseo_workouts'     => 'wpseo_dashboard',  // Yoast SEO, older versions
		) );
	}

	/** Every slug the config mentions anywhere. */
	private function configured_slugs() {
		$cfg = $this->get_config();
		$out = array();
		foreach ( (array) $cfg['groups'] as $g ) {
			foreach ( (array) ( $g['items'] ?? array() ) as $s ) { $out[ $s ] = true; }
		}
		foreach ( (array) $cfg['hidden'] as $s ) { $out[ $s ] = true; }
		foreach ( array( 'labels', 'icons', 'role_hidden' ) as $k ) {
			foreach ( array_keys( (array) $cfg[ $k ] ) as $s ) { $out[ $s ] = true; }
		}
		return $out;
	}

	/**
	 * The slug the config knows this item by. An item whose own slug is not
	 * configured is matched to a configured slug that is absent from this
	 * user's menu: first through the alias list, then by its label as it
	 * was when an admin last saved.
	 *
	 * @param array $item       Raw $menu entry.
	 * @param array $configured slug => true
	 * @param array $present    slug => true, slugs in this user's menu
	 */
	private function canonical_slug( $item, $configured, $present ) {
		$slug = (string) $item[2];
		if ( isset( $configured[ $slug ] ) ) { return $slug; }

		$aliases = $this->slug_aliases();
		if ( isset( $aliases[ $slug ] ) ) {
			$to = $aliases[ $slug ];
			if ( isset( $configured[ $to ] ) && ! isset( $present[ $to ] ) ) { return $to; }
		}

		$label = strtolower( $this->clean_label( isset( $item[0] ) ? $item[0] : '' ) );
		if ( '' !== $label ) {
			foreach ( (array) $this->get_config()['base_labels'] as $s => $l ) {
				if ( isset( $configured[ $s ] ) && ! isset( $present[ $s ] ) && strtolower( (string) $l ) === $label ) {
					return $s;
				}
			}
		}
		return $slug;
	}

	private function remove_hidden_submenus( $map ) {
		foreach ( (array) $map as $parent => $children ) {
			foreach ( (array) $children as $child ) {
				remove_submenu_page( $parent, $child );
			}
		}
	}

	/**
	 * Second pass at admin_head.
	 *
	 * A handful of plugins call add_submenu_page() after admin_menu has
	 * finished (or on admin_head itself), so a single sweep at priority
	 * 9999 misses them.
	 */
	public function late_submenu_sweep() {
		$cfg = $this->get_config();
		if ( empty( $cfg['hidden_sub'] ) || ! $this->should_hide() ) { return; }
		$this->remove_hidden_submenus( $cfg['hidden_sub'] );
	}

	/* ================================================================
	 * HARDENING (optional, off by default)
	 * ================================================================ */

	/**
	 * Capabilities stripped from non-privileged users when "Enforce
	 * capabilities" is on. Filterable so you can tune per site without
	 * editing the snippet.
	 *
	 * Deliberately NOT included by default:
	 *   edit_theme_options — also kills Appearance → Menus/Widgets, which
	 *                        clients often legitimately need.
	 *   unfiltered_html    — changes content-editing behaviour subtly.
	 */
	private function enforced_caps() {
		return apply_filters( 'fws_mm_enforced_caps', array(
			'activate_plugins', 'install_plugins', 'delete_plugins',
			'edit_plugins', 'update_plugins', 'upload_plugins',
			'switch_themes', 'edit_themes', 'delete_themes',
			'install_themes', 'update_themes', 'upload_themes',
			'edit_users', 'create_users', 'delete_users',
			'promote_users', 'remove_users', 'list_users',
			'update_core', 'edit_files',
		) );
	}

	/**
	 * This is the part that actually stops people, as opposed to just
	 * hiding the link. Menu removal alone is cosmetic.
	 */
	public function filter_caps( $allcaps, $caps, $args, $user ) {
		if ( $this->in_cap_filter ) { return $allcaps; }

		$cfg      = $this->get_config();
		$enforce  = ! empty( $cfg['enforce_caps'] );
		$restrict = ! empty( $cfg['role_restrict'] ) && $user instanceof WP_User;
		if ( ! $enforce && ! $restrict ) { return $allcaps; }

		$this->in_cap_filter = true;
		$exempt = $this->is_privileged( $user instanceof WP_User ? $user : null );
		$this->in_cap_filter = false;

		if ( $exempt ) { return $allcaps; }

		if ( $enforce ) {
			foreach ( $this->enforced_caps() as $cap ) {
				unset( $allcaps[ $cap ] );
			}
		}

		if ( $restrict ) {
			foreach ( $this->restricted_caps_for( $user ) as $cap ) {
				unset( $allcaps[ $cap ] );
			}
		}
		return $allcaps;
	}

	/**
	 * Capabilities removed from this user by per-role restrictions. A
	 * restriction applies only when EVERY role the user holds has it ticked.
	 * Cached per user for the request: user_has_cap runs hundreds of times.
	 */
	private $restricted_cache = array();

	private function restricted_caps_for( WP_User $user ) {
		if ( isset( $this->restricted_cache[ $user->ID ] ) ) { return $this->restricted_cache[ $user->ID ]; }

		$cfg  = $this->get_config();
		$caps = array();

		foreach ( $this->restriction_defs() as $key => $def ) {
			$roles_with = array();
			foreach ( (array) $cfg['role_restrict'] as $role => $flags ) {
				if ( ! empty( $flags[ $key ] ) ) { $roles_with[] = $role; }
			}
			if ( $this->roles_all_in( $user->roles, $roles_with ) ) {
				$caps = array_merge( $caps, (array) ( $def['caps'] ?? array() ) );
			}
		}

		$this->restricted_cache[ $user->ID ] = array_values( array_unique( $caps ) );
		return $this->restricted_cache[ $user->ID ];
	}

	/**
	 * Best-effort block on typing a hidden screen's URL directly.
	 *
	 * Treat this as defence in depth, not a permission system: hiding
	 * users.php does nothing about user-edit.php, and hiding themes.php
	 * does nothing about customize.php.
	 */
	public function block_direct_access() {
		$cfg = $this->get_config();
		if ( empty( $cfg['block_urls'] ) ) { return; }
		if ( wp_doing_ajax() || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) { return; }
		if ( ! $this->should_hide() ) { return; }

		$script = isset( $_SERVER['PHP_SELF'] )
			? basename( sanitize_text_field( wp_unslash( $_SERVER['PHP_SELF'] ) ) )
			: '';
		if ( in_array( $script, array( 'admin-ajax.php', 'admin-post.php' ), true ) ) { return; }

		$page    = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
		$hidden  = $this->hidden_slugs();
		$aliases = $this->slug_aliases();
		$page_as = ( '' !== $page && isset( $aliases[ $page ] ) ) ? $aliases[ $page ] : $page;

		// Editing or adding an item of a post type whose list screen is
		// hidden (e.g. popups): post.php?post=ID / post-new.php?post_type=X.
		if ( in_array( $script, array( 'post.php', 'post-new.php' ), true ) ) {
			$pt = '';
			if ( 'post.php' === $script && isset( $_GET['post'] ) ) {
				$pt = (string) get_post_type( absint( $_GET['post'] ) );
			} elseif ( 'post-new.php' === $script ) {
				$pt = isset( $_GET['post_type'] ) ? sanitize_key( wp_unslash( $_GET['post_type'] ) ) : 'post';
			}
			if ( '' !== $pt ) {
				$list = ( 'post' === $pt ) ? 'edit.php' : 'edit.php?post_type=' . $pt;
				if ( in_array( $list, $hidden, true ) ) { $this->deny(); }
			}
		}

		foreach ( $hidden as $slug ) {

			// admin.php?page=foo style slugs.
			if ( false === strpos( $slug, '.php' ) ) {
				if ( '' !== $page && ( $slug === $page || $slug === $page_as ) ) { $this->deny(); }
				continue;
			}

			// file.php[?args] style slugs.
			$parts     = explode( '?', $slug, 2 );
			$slug_file = $parts[0];
			if ( $slug_file !== $script ) { continue; }

			$need = array();
			if ( isset( $parts[1] ) ) { parse_str( $parts[1], $need ); }

			if ( empty( $need ) ) {
				// A bare "edit.php" must not swallow "edit.php?post_type=page".
				$pt = isset( $_GET['post_type'] ) ? sanitize_key( wp_unslash( $_GET['post_type'] ) ) : 'post';
				if ( in_array( $slug_file, array( 'edit.php', 'post-new.php' ), true ) && 'post' !== $pt ) {
					continue;
				}
				$this->deny();
			}

			$match = true;
			foreach ( $need as $k => $v ) {
				$have = isset( $_GET[ $k ] ) ? sanitize_text_field( wp_unslash( $_GET[ $k ] ) ) : null;
				if ( (string) $have !== (string) $v ) { $match = false; break; }
			}
			if ( $match ) { $this->deny(); }
		}
	}

	private function deny() {
		wp_die(
			esc_html__( 'Sorry, you are not allowed to access this page.' ),
			esc_html__( 'Access denied' ),
			array( 'response' => 403, 'back_link' => true )
		);
	}

	/* ================================================================
	 * ADMIN BAR
	 * ================================================================ */

	public function admin_bar_nodes( $bar ) {
		if ( ! $this->is_privileged() || ! current_user_can( 'manage_options' ) ) { return; }

		$active = $this->preview_active();

		$bar->add_menu( array(
			'id'    => 'fws-mm',
			'title' => '<span class="ab-icon"></span>' . esc_html( $active ? 'Previewing client menu' : 'Menu Manager' ),
			'href'  => esc_url( admin_url( 'tools.php?page=' . self::SLUG ) ),
			'meta'  => array( 'class' => $active ? 'fws-mm-active' : 'fws-mm-inactive' ),
		) );

		// Shortcut, because Tools itself is often in the Hidden column.
		$bar->add_menu( array(
			'parent' => 'fws-mm',
			'id'     => 'fws-mm-settings',
			'title'  => 'Open Menu Manager',
			'href'   => esc_url( admin_url( 'tools.php?page=' . self::SLUG ) ),
		) );

		$bar->add_menu( array(
			'parent' => 'fws-mm',
			'id'     => 'fws-mm-toggle',
			'title'  => $active ? 'Stop preview' : 'Preview as client (30 min)',
			'href'   => '#',
		) );

		if ( $active ) {
			$bar->add_menu( array(
				'parent' => 'fws-mm',
				'id'     => 'fws-mm-showall',
				'title'  => 'Show everything once',
				'href'   => esc_url( add_query_arg( 'fws_show_all', 1 ) ),
			) );
		}
	}

	public function footer_script() {
		if ( ! $this->is_privileged() || ! current_user_can( 'manage_options' ) ) { return; }
		$nonce = wp_create_nonce( self::NONCE_TOGGLE );
		?>
		<script>
		jQuery(function ($) {
			// Preview toggle.
			$('#wp-admin-bar-fws-mm-toggle a').on('click', function (e) {
				e.preventDefault();
				$.post(ajaxurl, {
					action: 'fws_mm_toggle',
					_nonce: '<?php echo esc_js( $nonce ); ?>'
				}, function (r) { if (r && r.success) { location.reload(); } });
			});
		});
		</script>
		<?php
	}

	/**
	 * Accordion runtime. No jQuery, no dependencies, and it runs for every
	 * logged-in user rather than only privileged ones.
	 *
	 * The collapsed state is already rendered server-side from user meta,
	 * so this script only wires up interaction — the menu never flashes
	 * open and then snaps shut.
	 */
	public function runtime_script() {
		if ( ! is_user_logged_in() ) { return; }
		$nonce = wp_create_nonce( self::NONCE_COLLAPSE );
		?>
		<script>
		(function () {
			var menu = document.getElementById('adminmenu');
			if (!menu) { return; }

			var NONCE = '<?php echo esc_js( $nonce ); ?>';

			function members(gid) {
				return menu.querySelectorAll('li.fws-in-' + gid);
			}

			function setState(header, link, gid, collapsed, persist) {
				header.classList.toggle('fws-collapsed', collapsed);
				link.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
				Array.prototype.forEach.call(members(gid), function (li) {
					li.classList.toggle('fws-hidden-member', collapsed);
				});
				if (!persist || typeof ajaxurl === 'undefined') { return; }

				// Fire and forget: the UI has already updated, and a failed
				// write just means the state is not remembered next load.
				var body = new FormData();
				body.append('action', 'fws_mm_collapse');
				body.append('group', gid);
				body.append('collapsed', collapsed ? '1' : '0');
				body.append('_nonce', NONCE);
				fetch(ajaxurl, { method: 'POST', body: body, credentials: 'same-origin' })
					.catch(function () {});
			}

			Array.prototype.forEach.call(menu.querySelectorAll('li.fws-menu-group > a'), function (link) {
				var header = link.parentNode;

				// Headers are not navigable in either mode.
				link.removeAttribute('href');

				if (!header.classList.contains('fws-menu-toggle')) {
					// Decorative only. Keep it off the tab order so nobody
					// lands on a dead admin.php?page=fws-group-… screen.
					link.setAttribute('tabindex', '-1');
					link.setAttribute('aria-hidden', 'true');
					return;
				}

				var gid = (header.id || '').replace(/^fws-group-/, '');
				if (!gid) { return; }

				link.setAttribute('role', 'button');
				link.setAttribute('tabindex', '0');
				link.setAttribute('aria-expanded', header.classList.contains('fws-collapsed') ? 'false' : 'true');

				function toggle() {
					setState(header, link, gid, !header.classList.contains('fws-collapsed'), true);
				}

				link.addEventListener('click', function (e) { e.preventDefault(); toggle(); });
				link.addEventListener('keydown', function (e) {
					if (e.key === 'Enter' || e.key === ' ' || e.key === 'Spacebar') {
						e.preventDefault();
						toggle();
					}
				});
			});

			// Never leave the current screen hidden inside a collapsed group.
			// WordPress sets .current / .wp-has-current-submenu itself, which
			// handles post.php and other screens that are not menu slugs.
			var current = menu.querySelector('li.fws-member.current, li.fws-member.wp-has-current-submenu');
			var match   = current && current.className.match(/\bfws-in-([a-z0-9\-]+)\b/i);
			if (match) {
				var header = document.getElementById('fws-group-' + match[1]);
				if (header && header.classList.contains('fws-collapsed')) {
					// Expanded for this page view only — not persisted, so the
					// group goes back to collapsed once you navigate away.
					setState(header, header.querySelector('a'), match[1], false, false);
				}
			}
		})();
		</script>
		<?php
	}

	public function ajax_collapse() {
		check_ajax_referer( self::NONCE_COLLAPSE, '_nonce' );

		$uid = get_current_user_id();
		if ( ! $uid ) { wp_send_json_error( 'Not logged in', 403 ); }

		$gid = sanitize_title( wp_unslash( $_POST['group'] ?? '' ) );
		if ( '' === $gid ) { wp_send_json_error( 'Missing group', 400 ); }

		$state         = $this->collapsed_state();
		$state[ $gid ] = ! empty( $_POST['collapsed'] );

		// Renaming groups over time would otherwise grow this forever.
		if ( count( $state ) > 50 ) { $state = array_slice( $state, -50, null, true ); }

		update_user_meta( $uid, self::COLLAPSE_META, $state );
		$this->collapsed = $state;

		wp_send_json_success();
	}

	public function ajax_toggle() {
		if ( ! current_user_can( 'manage_options' ) || ! $this->is_privileged() ) {
			wp_send_json_error( 'Insufficient permissions', 403 );
		}
		check_ajax_referer( self::NONCE_TOGGLE, '_nonce' );

		$uid = get_current_user_id();
		if ( $this->preview_active() ) {
			delete_user_meta( $uid, self::STATE_META );
			wp_send_json_success( array( 'active' => false ) );
		}
		update_user_meta( $uid, self::STATE_META, time() + self::PREVIEW_TTL );
		wp_send_json_success( array( 'active' => true ) );
	}

	/* ================================================================
	 * ASSETS
	 * ================================================================ */

	public function enqueue_assets( $hook ) {
		// Sidebar styling ships on every admin screen.
		wp_add_inline_style( 'admin-menu', $this->sidebar_css() );

		if ( 'tools_page_' . self::SLUG !== $hook ) { return; }

		// jquery-ui-sortable already declares core/widget/mouse as deps.
		wp_enqueue_script( 'jquery-ui-sortable' );
		wp_enqueue_style( 'dashicons' );
	}

	/**
	 * Sidebar CSS.
	 *
	 * NOTE: single-quoted string. Do NOT put an apostrophe anywhere in here,
	 * including inside a CSS comment — it closes the string and takes the
	 * whole site down with a parse error. Reword instead of escaping.
	 */
	private function sidebar_css() {
		return '
		#adminmenu li.fws-menu-group { margin-top: 14px; pointer-events: none; }
		#adminmenu li.fws-menu-group > a,
		#adminmenu li.fws-menu-group > a:hover,
		#adminmenu li.fws-menu-group.menu-top:hover > a,
		#adminmenu li.fws-menu-group > a:focus {
			background: transparent !important;
			color: #8a8f94 !important;
			box-shadow: none !important;
			cursor: default;
			/* Flex row so the label and the toggle arrow share one vertical
			   center. Symmetric padding gives equal space above and below the
			   label, and keeps open and collapsed headers the same height. */
			display: flex;
			align-items: center;
			padding: 8px 0;
			border-top: 1px solid rgba(255,255,255,.13);
		}
		#adminmenu li.fws-menu-group .wp-menu-name {
			font-size: 10px; font-weight: 700; text-transform: uppercase;
			letter-spacing: .08em; color: #8a8f94 !important;
			/* Zero out the core 8px vertical padding so only the link padding
			   above sets the spacing. */
			padding: 0 0 0 14px; line-height: 16px;
		}
		#adminmenu li.fws-menu-group .wp-menu-image { display: none; }

		/* --- Collapsible groups ------------------------------------------
		   The collapsed class is rendered server-side from user meta, so the
		   sidebar paints already-closed instead of snapping shut on load. */
		#adminmenu li.fws-hidden-member { display: none !important; }
		/* A folded sidebar has no headers to click, so never hide members. */
		.folded #adminmenu li.fws-member { display: block !important; }

		/* Plain headers stay inert; toggles have to be clickable. */
		#adminmenu li.fws-menu-toggle { pointer-events: auto; }
		#adminmenu li.fws-menu-toggle > a { cursor: pointer; position: relative; }
		#adminmenu li.fws-menu-toggle > a:hover .wp-menu-name { color: #f0f0f1 !important; }
		/* Arrow is an in-flow flex item, centered with the label by
		   align-items on the link. margin-left auto pushes it right. */
		#adminmenu li.fws-menu-toggle > a:after {
			content: "\f140"; font-family: dashicons; font-size: 16px; line-height: 1;
			flex: none; margin-left: auto; margin-right: 8px;
			color: #8a8f94;
			transition: transform .15s ease;
		}
		#adminmenu li.fws-menu-toggle.fws-collapsed > a:after { transform: rotate(-90deg); }
		.folded #adminmenu li.fws-menu-toggle { display: none; }

		/* A collapsed header is a compact, self-contained row. */
		#adminmenu li.fws-menu-toggle.fws-collapsed { min-height: 0; }

		/* li.fws-menu-group carries margin-top:14px to separate a header from
		   the item above it. When the group above is collapsed there is no
		   visible item, so that margin becomes dead space. The last <li> before
		   a header belongs to the group above, so keying off
		   .fws-hidden-member zeroes the margin for exactly that case. */
		#adminmenu li.fws-hidden-member + li.fws-menu-group { margin-top: 0; }

		/* --- Toggle affordance -------------------------------------------
		   A collapsed header occupies a full item-height row and does
		   something when clicked, so it must not be the quietest element on
		   screen. The tint does double duty: it reads as a closed drawer,
		   which also stops a run of collapsed groups from looking like one
		   undifferentiated list of hairlines.

		   Specificity note: the decorative-header rules above use
		   background/color/box-shadow with !important, so every rule here
		   carries !important plus an extra class to outrank them rather than
		   relying on source order. */
		#adminmenu li.fws-menu-group.fws-menu-toggle.fws-collapsed > a {
			background: rgba(255,255,255,.035) !important;
		}
		#adminmenu li.fws-menu-group.fws-menu-toggle.fws-collapsed > a .wp-menu-name {
			color: #c3c4c7 !important;
		}

		#adminmenu li.fws-menu-group.fws-menu-toggle.menu-top:hover > a,
		#adminmenu li.fws-menu-group.fws-menu-toggle.menu-top > a:hover {
			background: rgba(255,255,255,.07) !important;
		}
		#adminmenu li.fws-menu-group.fws-menu-toggle.menu-top:hover > a .wp-menu-name,
		#adminmenu li.fws-menu-group.fws-menu-toggle.menu-top > a:hover .wp-menu-name {
			color: #f0f0f1 !important;
		}
		#adminmenu li.fws-menu-group.fws-menu-toggle.menu-top:hover > a:after,
		#adminmenu li.fws-menu-group.fws-menu-toggle.menu-top > a:hover:after {
			color: #c3c4c7;
		}

		/* #2271b1 on the #1d2327 sidebar is 3.07:1 — it scrapes past the 3:1
		   minimum for focus indicators with nothing to spare. #72aee6 is
		   6.74:1 on the same background. */
		#adminmenu li.fws-menu-group.fws-menu-toggle > a:focus {
			box-shadow: inset 0 0 0 2px #72aee6 !important; outline: none;
		}
		/* When an icon override is set, suppress artwork supplied by the plugin. */
		#adminmenu li.fws-icon-override .wp-menu-image { background-image: none !important; }
		#adminmenu li.fws-icon-override .wp-menu-image img,
		#adminmenu li.fws-icon-override .wp-menu-image svg { display: none !important; }
		#adminmenu li.fws-icon-override .wp-menu-image:before {
			font-family: dashicons !important; color: inherit !important;
		}
		.folded #adminmenu li.fws-menu-group { display: none; }
		#wpadminbar .fws-mm-active > .ab-item { background: #b32d2e !important; color: #fff !important; }
		#wpadminbar #wp-admin-bar-fws-mm .ab-icon:before { content: "\f160"; top: 2px; }
		#adminmenu li#collapse-menu {
			margin-top: 14px;
			border-top: 1px solid rgba(255,255,255,.13);
		}
		';
	}

	/* ================================================================
	 * SETTINGS PAGE
	 * ================================================================ */

	public function register_page() {
		// CS Toolkit Ghost Mode: admins not on its list don't get this screen.
		// Unregistered, a direct URL gets WordPress's normal "not allowed" page.
		if ( function_exists( 'cs_toolkit_user_can_see' ) && ! cs_toolkit_user_can_see() ) { return; }

		add_management_page(
			'Menu Manager',
			'Menu Manager',
			'manage_options',
			self::SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Handle POST. Returns a status string for the notice, or false.
	 */
	private function maybe_save() {
		if ( empty( $_POST['fws_action'] ) ) { return false; }
		if ( ! current_user_can( 'manage_options' ) ) { return false; }
		check_admin_referer( self::NONCE_SAVE );

		$action = sanitize_key( wp_unslash( $_POST['fws_action'] ) );

		if ( 'purge' === $action ) {
			delete_option( self::OPTION );
			delete_metadata( 'user', 0, self::STATE_META, '', true );
			delete_metadata( 'user', 0, self::COLLAPSE_META, '', true );
			delete_metadata( 'user', 0, 'fws_mm_preview_as', '', true ); // schema 3 leftover
			$this->config = null;
			return 'purged';
		}

		if ( 'reset' === $action ) {
			$cfg = $this->defaults();
			// Never lock yourself out on a reset.
			$cfg['privileged'] = array( wp_get_current_user()->user_login );
			update_option( self::OPTION, $cfg );
			$this->config = null;
			return 'reset';
		}

		if ( 'save' !== $action ) { return false; }

		$cfg = $this->get_config();

		// --- Board state (groups / hidden / labels / icons) as JSON. -----
		$raw  = isset( $_POST['fws_config_json'] ) ? wp_unslash( $_POST['fws_config_json'] ) : '';
		$data = json_decode( $raw, true );

		if ( is_array( $data ) ) {
			$cfg['groups'] = array();
			$cfg['hidden'] = array();
			$cfg['labels'] = array();
			$cfg['icons']  = array();

			foreach ( (array) ( $data['groups'] ?? array() ) as $g ) {
				$label = isset( $g['label'] ) ? sanitize_text_field( $g['label'] ) : '';
				$items = array();
				foreach ( (array) ( $g['items'] ?? array() ) as $slug ) {
					$items[] = $this->sanitize_slug( $slug );
				}
				$items = array_values( array_filter( $items ) );
				if ( '' === $label && empty( $items ) ) { continue; }

				$cfg['groups'][] = array(
					'label'     => $label,
					'items'     => $items,
					'hidden'    => ! empty( $g['hidden'] ),
					'collapsed' => ! empty( $g['collapsed'] ),
				);
			}

			foreach ( (array) ( $data['hidden'] ?? array() ) as $slug ) {
				$slug = $this->sanitize_slug( $slug );
				if ( '' !== $slug ) { $cfg['hidden'][] = $slug; }
			}

			foreach ( (array) ( $data['labels'] ?? array() ) as $slug => $label ) {
				$slug  = $this->sanitize_slug( $slug );
				$label = sanitize_text_field( $label );
				if ( '' !== $slug && '' !== $label ) { $cfg['labels'][ $slug ] = $label; }
			}

			foreach ( (array) ( $data['icons'] ?? array() ) as $slug => $icon ) {
				$slug = $this->sanitize_slug( $slug );
				$icon = $this->sanitize_dashicon( $icon );
				if ( '' !== $slug && '' !== $icon ) { $cfg['icons'][ $slug ] = $icon; }
			}

			$cfg['role_hidden'] = array();
			foreach ( (array) ( $data['role_hidden'] ?? array() ) as $slug => $roles ) {
				$slug  = $this->sanitize_slug( $slug );
				$roles = array_values( array_unique( array_filter( array_map( 'sanitize_key', (array) $roles ) ) ) );
				if ( '' !== $slug && ! empty( $roles ) && ! $this->is_safety_item( $slug ) ) {
					$cfg['role_hidden'][ $slug ] = $roles;
				}
			}
		}

		// --- Per-role restrictions: fws_role_restrict[role][key] = 1. -----
		$cfg['role_restrict'] = array();
		$defs = $this->restriction_defs();
		foreach ( (array) ( $_POST['fws_role_restrict'] ?? array() ) as $role => $flags ) {
			$role = sanitize_key( $role );
			if ( '' === $role ) { continue; }
			foreach ( (array) $flags as $key => $on ) {
				$key = sanitize_key( $key );
				if ( isset( $defs[ $key ] ) && ! empty( $on ) ) { $cfg['role_restrict'][ $role ][ $key ] = true; }
			}
		}

		$cfg['unassigned_label'] = sanitize_text_field( wp_unslash( $_POST['fws_unassigned_label'] ?? 'Other' ) );

		// --- Hidden submenus: "parent | child" lines. --------------------
		$cfg['hidden_sub'] = array();
		$lines = preg_split( '/\r\n|\r|\n/', wp_unslash( $_POST['fws_hidden_sub'] ?? '' ) );
		foreach ( (array) $lines as $line ) {
			if ( false === strpos( $line, '|' ) ) { continue; }
			list( $parent, $child ) = array_map( 'trim', explode( '|', $line, 2 ) );
			$parent = $this->sanitize_slug( $parent );
			$child  = $this->sanitize_slug( $child );
			if ( '' === $parent || '' === $child ) { continue; }
			$cfg['hidden_sub'][ $parent ][] = $child;
		}

		// --- Privileged users (login, email, or ID). ---------------------
		$raw_users = isset( $_POST['fws_privileged'] ) ? wp_unslash( $_POST['fws_privileged'] ) : '';
		$users     = preg_split( '/[\s,]+/', $raw_users, -1, PREG_SPLIT_NO_EMPTY );
		// sanitize_user() would mangle emails; these are matched loosely at
		// runtime, so plain text-field sanitisation is the right tool.
		$cfg['privileged'] = array_values( array_filter( array_map( 'sanitize_text_field', (array) $users ) ) );

		// Guard: an empty list means nobody is exempt, which is a lockout.
		if ( empty( $cfg['privileged'] ) ) {
			$cfg['privileged'] = array( wp_get_current_user()->user_login );
		}

		// Remember each item's label as this admin sees it, so lower roles
		// whose menu uses a different slug can still be matched by label.
		$base = (array) $cfg['base_labels'];
		foreach ( (array) $this->all_items as $s => $meta ) {
			if ( ! empty( $meta['label'] ) ) { $base[ $s ] = (string) $meta['label']; }
		}
		$cfg['base_labels'] = array_slice( $base, -300, null, true );

		$cfg['collapsible']  = ! empty( $_POST['fws_collapsible'] );
		$cfg['enforce_caps'] = ! empty( $_POST['fws_enforce_caps'] );
		$cfg['block_urls']   = ! empty( $_POST['fws_block_urls'] );

		$cfg['schema'] = self::SCHEMA;
		update_option( self::OPTION, $cfg );
		$this->config = null;

		return 'saved';
	}

	/**
	 * Menu slugs are not post slugs — they legitimately contain dots,
	 * query strings and equals signs (edit.php?post_type=page). We keep
	 * those but strip anything that looks like markup.
	 *
	 * Note: we deliberately do NOT whitelist against the live menu. A
	 * temporarily deactivated plugin would otherwise have its placement
	 * silently deleted on the next save.
	 */
	private function sanitize_slug( $slug ) {
		$slug = wp_strip_all_tags( (string) $slug );
		return (string) preg_replace( '/[^A-Za-z0-9_.?=&:\/\-]/', '', $slug );
	}

	public function render_page() {
		$status = $this->maybe_save();
		$cfg    = $this->get_config();
		$live   = $this->all_items;
		$this->roles_ui = $this->editable_roles_list();
		$roles  = $this->roles_ui;
		$defs   = $this->restriction_defs();

		// Placement maps.
		$in_group = array();
		foreach ( (array) $cfg['groups'] as $g ) {
			foreach ( (array) $g['items'] as $s ) { $in_group[ $s ] = true; }
		}
		$is_hidden = array_flip( (array) $cfg['hidden'] );

		$unassigned = array();
		foreach ( $live as $slug => $meta ) {
			if ( ! isset( $in_group[ $slug ] ) && ! isset( $is_hidden[ $slug ] ) ) {
				$unassigned[ $slug ] = $meta;
			}
		}

		// Count stale entries (configured but no longer present in the menu).
		$stale = 0;
		foreach ( array_merge( array_keys( $in_group ), array_keys( $is_hidden ) ) as $s ) {
			if ( ! isset( $live[ $s ] ) ) { $stale++; }
		}

		$sub_lines = array();
		foreach ( (array) $cfg['hidden_sub'] as $parent => $children ) {
			foreach ( (array) $children as $child ) { $sub_lines[] = $parent . ' | ' . $child; }
		}

		?>
		<div class="wrap fws-mm">
			<h1>Menu Manager</h1>

			<?php if ( 'saved' === $status ) : ?>
				<div class="notice notice-success is-dismissible"><p>Saved. Reload any admin screen to see the result.</p></div>
			<?php elseif ( 'reset' === $status ) : ?>
				<div class="notice notice-warning is-dismissible"><p>Configuration reset to defaults.</p></div>
			<?php elseif ( 'purged' === $status ) : ?>
				<div class="notice notice-warning is-dismissible"><p>All Menu Manager data deleted from this site.</p></div>
			<?php endif; ?>

			<form method="post" id="fws-mm-form">
				<?php wp_nonce_field( self::NONCE_SAVE ); ?>
				<input type="hidden" name="fws_action" id="fws_action" value="save">
				<input type="hidden" name="fws_config_json" id="fws_config_json" value="">

				<table class="form-table">
					<tr>
						<th scope="row"><label for="fws_privileged">Privileged users</label></th>
						<td>
							<input type="text" class="regular-text" id="fws_privileged" name="fws_privileged"
								value="<?php echo esc_attr( implode( ', ', (array) $cfg['privileged'] ) ); ?>"
								placeholder="caleb, caleb@critzsites.com, 1">
							<p class="description">
								Comma separated. Matches <strong>login</strong>, <strong>email</strong>, or <strong>user ID</strong>.
								These users see everything and get the admin-bar preview toggle.
								Leave blank and it will fall back to your own login rather than lock you out.
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fws_unassigned_label">Leftover items header</label></th>
						<td>
							<input type="text" id="fws_unassigned_label" name="fws_unassigned_label"
								value="<?php echo esc_attr( $cfg['unassigned_label'] ); ?>" placeholder="Other">
							<p class="description">Header for visible items not placed in a group. Blank for no header.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Groups</th>
						<td>
							<label>
								<input type="checkbox" name="fws_collapsible" id="fws_collapsible" value="1"
									<?php checked( ! empty( $cfg['collapsible'] ) ); ?>>
								<strong>Collapsible groups</strong> — clicking a group header opens or closes it.
							</label>
							<p class="description" style="margin:4px 0 0 24px;">
								Each user's open/closed state is saved on their own account, so the sidebar
								renders already-collapsed rather than snapping shut after load. Use the
								<span class="dashicons dashicons-arrow-down-alt2" style="font-size:14px;vertical-align:text-bottom;"></span>
								button on a group below to set which ones start closed for someone who has
								not touched them yet.
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Hardening</th>
						<td>
							<label>
								<input type="checkbox" name="fws_enforce_caps" value="1" <?php checked( ! empty( $cfg['enforce_caps'] ) ); ?>>
								<strong>Enforce capabilities</strong> — strip plugin, theme, user-management and core-update
								capabilities from non-privileged users.
							</label>
							<p class="description" style="margin:4px 0 14px 24px;">
								Hiding a menu item does not stop anyone typing <code>/wp-admin/plugins.php</code>.
								This is what actually stops them. Test on staging first; if it goes wrong, add
								<code>define( 'FWS_MM_DISABLE', true );</code> to <code>wp-config.php</code>.
							</p>

							<label>
								<input type="checkbox" name="fws_block_urls" value="1" <?php checked( ! empty( $cfg['block_urls'] ) ); ?>>
								<strong>Block direct URLs</strong> — return 403 when a non-privileged user requests a hidden screen.
							</label>
							<p class="description" style="margin:4px 0 0 24px;">
								Defence in depth only. Blocking <code>users.php</code> does not block <code>user-edit.php</code>.
								Hidden post types (e.g. popups) are also blocked on their edit and add-new screens.
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Role restrictions</th>
						<td>
							<?php if ( empty( $roles ) ) : ?>
								<p class="description">No roles with users found.</p>
							<?php else : ?>
							<table class="fws-role-table">
								<thead>
									<tr>
										<th scope="col">Role</th>
										<?php foreach ( $defs as $key => $def ) : ?>
											<th scope="col"><?php echo esc_html( $def['label'] ); ?></th>
										<?php endforeach; ?>
									</tr>
								</thead>
								<tbody>
									<?php foreach ( $roles as $role => $name ) : ?>
										<tr>
											<th scope="row"><?php echo esc_html( $name ); ?></th>
											<?php foreach ( $defs as $key => $def ) :
												$fid = 'fws-rr-' . $role . '-' . $key; ?>
												<td>
													<input type="checkbox" id="<?php echo esc_attr( $fid ); ?>"
														name="fws_role_restrict[<?php echo esc_attr( $role ); ?>][<?php echo esc_attr( $key ); ?>]" value="1"
														<?php checked( ! empty( $cfg['role_restrict'][ $role ][ $key ] ) ); ?>>
													<label for="<?php echo esc_attr( $fid ); ?>" class="screen-reader-text"><?php echo esc_html( $def['label'] . ' - ' . $name ); ?></label>
												</td>
											<?php endforeach; ?>
										</tr>
									<?php endforeach; ?>
								</tbody>
							</table>
							<?php foreach ( $defs as $def ) : ?>
								<p class="description" style="margin:6px 0 0;"><strong><?php echo esc_html( $def['label'] ); ?>:</strong> <?php echo esc_html( $def['help'] ); ?></p>
							<?php endforeach; ?>
							<p class="description" style="margin:6px 0 0;">
								Applied while the page loads; the stored roles are never changed, so unticking undoes it at once.
								A restriction applies to a user only when every role they hold has it ticked. Privileged users are always exempt.
							</p>
							<?php endif; ?>
						</td>
					</tr>
				</table>

				<div class="fws-toolbar">
					<button type="button" class="button" id="fws-add-group">+ Add group</button>
					<input type="search" id="fws-filter" class="fws-filter" placeholder="Filter items…" aria-label="Filter menu items">
					<span class="fws-spacer"></span>
					<button type="button" class="button" id="fws-export">Export config</button>
					<button type="button" class="button" id="fws-import">Import config</button>
				</div>

				<p class="description">
					Drag items between columns by their <span class="dashicons dashicons-menu-alt2"></span> grip, or use the pencil to rename an item, change its icon,
					or move it with the keyboard. Drag a group by its
					<span class="dashicons dashicons-move"></span> handle to reorder. Click a group's
					<span class="dashicons dashicons-visibility"></span> to hide the whole group.
				</p>

				<div id="fws-board">
					<div class="fws-groups" id="fws-groups">
						<?php
						foreach ( (array) $cfg['groups'] as $g ) :
							$g_hidden    = ! empty( $g['hidden'] );
							$g_collapsed = ! empty( $g['collapsed'] );
							?>
							<div class="fws-group-box<?php echo $g_hidden ? ' is-hidden-group' : ''; ?><?php echo $g_collapsed ? ' is-collapsed-group' : ''; ?>">
								<div class="fws-group-head">
									<span class="fws-group-move dashicons dashicons-move" title="Drag to reorder group"></span>
									<input type="text" class="fws-group-name" aria-label="Group name"
										value="<?php echo esc_attr( $g['label'] ); ?>" placeholder="Group name">
									<span class="fws-count">0</span>
									<button type="button" class="button-link fws-collapse-group"
										aria-label="Start this group collapsed" title="Start this group collapsed">
										<span class="dashicons <?php echo $g_collapsed ? 'dashicons-arrow-right-alt2' : 'dashicons-arrow-down-alt2'; ?>"></span>
									</button>
									<button type="button" class="button-link fws-hide-group"
										aria-label="Hide this group from normal users" title="Hide this group from normal users">
										<span class="dashicons <?php echo $g_hidden ? 'dashicons-hidden' : 'dashicons-visibility'; ?>"></span>
									</button>
									<button type="button" class="button-link fws-del-group"
										aria-label="Delete group" title="Delete group">&times;</button>
								</div>
								<ul class="fws-sortable">
									<?php foreach ( (array) $g['items'] as $slug ) { $this->render_item( $slug, $live, $cfg ); } ?>
								</ul>
							</div>
						<?php endforeach; ?>
					</div>

					<aside class="fws-rail">
						<div class="fws-group-box fws-hidden-box">
							<div class="fws-group-head">
								<span class="dashicons dashicons-hidden"></span>
								<strong>Hidden</strong>
								<span class="fws-count">0</span>
							</div>
							<ul class="fws-sortable" id="fws-hidden">
								<?php foreach ( (array) $cfg['hidden'] as $slug ) { $this->render_item( $slug, $live, $cfg ); } ?>
							</ul>
						</div>

						<div class="fws-group-box fws-unassigned-box">
							<div class="fws-group-head">
								<strong>Unassigned</strong>
								<span class="fws-count">0</span>
							</div>
							<ul class="fws-sortable" id="fws-unassigned">
								<?php foreach ( $unassigned as $slug => $meta ) { $this->render_item( $slug, $live, $cfg ); } ?>
							</ul>
						</div>

						<div class="fws-group-box fws-preview-box">
							<div class="fws-group-head">
								<strong>Sidebar preview</strong>
								<?php if ( ! empty( $roles ) ) : ?>
									<select id="fws-preview-role" class="fws-preview-role" aria-label="Preview the sidebar as">
										<option value="">Any non-privileged user</option>
										<?php foreach ( $roles as $r => $rname ) : ?>
											<option value="<?php echo esc_attr( $r ); ?>"><?php echo esc_html( $rname ); ?></option>
										<?php endforeach; ?>
									</select>
								<?php endif; ?>
							</div>
							<div id="fws-preview" class="fws-preview"></div>
						</div>
					</aside>
				</div>

				<h2 style="margin-top:28px;">Hide submenus (advanced)</h2>
				<p class="description">One per line as <code>parent-slug | submenu-slug</code>, e.g. <code>index.php | update-core.php</code></p>
				<textarea name="fws_hidden_sub" rows="4" class="large-text code"
					placeholder="index.php | update-core.php"><?php echo esc_textarea( implode( "\n", $sub_lines ) ); ?></textarea>

				<div class="fws-savebar">
					<button type="submit" class="button button-primary button-hero">Save Changes</button>
					<span class="fws-dirty" hidden>Unsaved changes</span>
					<span class="fws-spacer"></span>
					<button type="button" class="button button-link-delete" id="fws-reset">Reset to defaults</button>
					<button type="button" class="button button-link-delete" id="fws-purge">Delete all data</button>
				</div>
			</form>

			<!-- Import/export drawer -->
			<div id="fws-json-drawer" class="fws-drawer" hidden>
				<p class="description" id="fws-json-help"></p>
				<textarea id="fws-json" rows="8" class="large-text code" spellcheck="false"></textarea>
				<p>
					<button type="button" class="button button-primary" id="fws-json-apply">Apply</button>
					<button type="button" class="button" id="fws-json-close">Close</button>
				</p>
			</div>

			<script type="text/template" id="fws-group-tpl">
				<div class="fws-group-box">
					<div class="fws-group-head">
						<span class="fws-group-move dashicons dashicons-move" title="Drag to reorder group"></span>
						<input type="text" class="fws-group-name" aria-label="Group name" value="" placeholder="Group name">
						<span class="fws-count">0</span>
						<button type="button" class="button-link fws-collapse-group" aria-label="Start this group collapsed"><span class="dashicons dashicons-arrow-down-alt2"></span></button>
						<button type="button" class="button-link fws-hide-group" aria-label="Hide this group from normal users"><span class="dashicons dashicons-visibility"></span></button>
						<button type="button" class="button-link fws-del-group" aria-label="Delete group">&times;</button>
					</div>
					<ul class="fws-sortable"></ul>
				</div>
			</script>
		</div>

		<?php $this->page_styles(); ?>
		<?php $this->page_script( $live ); ?>
		<?php
	}

	/**
	 * Render a single draggable chip.
	 *
	 * Unlike v1 this handles the "slug configured but plugin gone" case
	 * explicitly instead of the dead `isset(...) || true` check.
	 */
	private function render_item( $slug, $live, $cfg ) {
		$known = isset( $live[ $slug ] );
		$base  = $known ? $live[ $slug ]['label'] : $slug;
		$icon  = $known ? $live[ $slug ]['icon' ] : 'dashicons-warning';

		$custom_label = $cfg['labels'][ $slug ] ?? '';
		$custom_icon  = $cfg['icons'][ $slug ]  ?? '';
		$shown_icon   = $custom_icon ? $custom_icon : $icon;
		$role_hidden  = (array) ( $cfg['role_hidden'][ $slug ] ?? array() );
		$role_names   = array();
		foreach ( $role_hidden as $r ) { $role_names[] = $this->roles_ui[ $r ] ?? $r; }
		?>
		<li class="fws-item<?php echo $known ? '' : ' is-stale'; ?>"
			data-slug="<?php echo esc_attr( $slug ); ?>"
			data-base="<?php echo esc_attr( $base ); ?>"
			data-label="<?php echo esc_attr( $custom_label ); ?>"
			data-icon="<?php echo esc_attr( $custom_icon ); ?>">

			<div class="fws-item-row">
				<span class="fws-grip dashicons dashicons-menu-alt2" aria-hidden="true"></span>
				<?php echo $this->icon_markup( $shown_icon, $base ); // phpcs:ignore -- escaped in icon_markup() ?>
				<span class="fws-name"><?php echo esc_html( $custom_label ? $custom_label : $base ); ?></span>
				<?php if ( ! $known ) : ?><span class="fws-badge">missing</span><?php endif; ?>
				<span class="fws-role-badge"<?php echo $role_names ? '' : ' hidden'; ?> title="Hidden for these roles"><?php echo esc_html( implode( ', ', $role_names ) ); ?></span>
				<button type="button" class="button-link fws-edit" aria-label="Edit this item">
					<span class="dashicons dashicons-edit"></span>
				</button>
			</div>
			<code class="fws-slug"><?php echo esc_html( $slug ); ?></code>

			<div class="fws-item-editor" hidden>
				<label>Label <input type="text" class="fws-in-label" value="<?php echo esc_attr( $custom_label ); ?>" placeholder="<?php echo esc_attr( $base ); ?>"></label>
				<label>Icon
					<input type="text" class="fws-in-icon" value="<?php echo esc_attr( $custom_icon ); ?>"
						placeholder="<?php echo esc_attr( 0 === strpos( $icon, 'dashicons-' ) ? $icon : 'dashicons-…' ); ?>">
					<span class="fws-hint">Dashicons only. <a href="https://developer.wordpress.org/resource/dashicons/" target="_blank" rel="noopener">List</a></span>
				</label>
				<?php if ( ! $this->is_safety_item( $slug ) && ! empty( $this->roles_ui ) ) : ?>
					<fieldset class="fws-role-hide">
						<legend>Hide for roles</legend>
						<?php foreach ( $this->roles_ui as $r => $rname ) : ?>
							<label class="fws-role-opt"><input type="checkbox" class="fws-in-role" value="<?php echo esc_attr( $r ); ?>"
								<?php checked( in_array( $r, $role_hidden, true ) ); ?>> <?php echo esc_html( $rname ); ?></label>
						<?php endforeach; ?>
						<span class="fws-hint">Only users whose roles are all ticked lose this item. Privileged users always see it.</span>
					</fieldset>
				<?php endif; ?>
				<div class="fws-item-actions">
					<button type="button" class="button button-small fws-up" aria-label="Move up">&uarr;</button>
					<button type="button" class="button button-small fws-down" aria-label="Move down">&darr;</button>
					<select class="fws-move-to" aria-label="Move to column"><option value="">Move to…</option></select>
					<?php if ( ! $known ) : ?>
						<button type="button" class="button button-small button-link-delete fws-remove">Delete</button>
					<?php endif; ?>
				</div>
			</div>
		</li>
		<?php
	}

	/* ================================================================
	 * SETTINGS PAGE — CSS
	 * ================================================================ */

	private function page_styles() {
		?>
		<style>
		.fws-mm .fws-toolbar { display:flex; align-items:center; gap:8px; margin:16px 0 8px; }
		.fws-mm .fws-spacer { flex:1 1 auto; }
		.fws-mm .fws-filter { min-width:220px; }

		/* Two zones: fluid group grid + sticky rail. */
		.fws-mm #fws-board {
			display:grid; grid-template-columns:minmax(0,1fr) 300px;
			gap:24px; align-items:start; margin-top:12px;
		}
		@media (max-width:1100px) { .fws-mm #fws-board { grid-template-columns:1fr; } }
		.fws-mm .fws-groups {
			display:grid; grid-template-columns:repeat(auto-fill,minmax(240px,1fr)); gap:16px; align-items:start;
		}
		.fws-mm .fws-rail { display:grid; gap:16px; position:sticky; top:48px; }

		.fws-mm .fws-group-box { background:#fff; border:1px solid #c3c4c7; border-radius:8px; }
		.fws-mm .fws-group-head {
			display:flex; align-items:center; gap:6px; padding:8px 10px;
			border-bottom:1px solid #dcdcde; background:#f6f7f7; border-radius:8px 8px 0 0;
		}
		.fws-mm .fws-group-move { cursor:move; color:#8c8f94; }
		.fws-mm .fws-group-name { width:100%; font-weight:600; border-color:transparent; background:transparent; }
		.fws-mm .fws-group-name:focus { border-color:#2271b1; background:#fff; }
		.fws-mm .fws-count {
			flex:0 0 auto; background:#dcdcde; color:#2c3338; border-radius:10px;
			padding:0 7px; font-size:11px; line-height:18px; font-weight:600;
		}
		.fws-mm .fws-hide-group { color:#646970; line-height:1; text-decoration:none; }
		.fws-mm .fws-del-group  { color:#b32d2e; font-size:18px; line-height:1; text-decoration:none; }

		/* A group flagged hidden: striped, so it reads differently from the
		   solid-pink Hidden column rather than looking like a stray copy. */
		.fws-mm .is-hidden-group { border-color:#d9a9a9; }
		.fws-mm .is-hidden-group .fws-group-head {
			background:repeating-linear-gradient(45deg,#fcf3f3,#fcf3f3 6px,#f7e6e6 6px,#f7e6e6 12px);
		}
		.fws-mm .is-hidden-group .fws-hide-group { color:#b32d2e; }
		.fws-mm .fws-collapse-group { color:#646970; line-height:1; text-decoration:none; }
		.fws-mm .fws-collapse-group:hover { color:#2271b1; }
		.fws-mm .is-collapsed-group .fws-collapse-group { color:#2271b1; }
		.fws-mm .is-collapsed-group .fws-group-head { border-bottom-style:dashed; }

		.fws-mm .fws-sortable { min-height:72px; margin:0; padding:8px; list-style:none; }
		.fws-mm .fws-item {
			background:#f6f7f7; border:1px solid #dcdcde; border-left:3px solid #2271b1;
			border-radius:4px; padding:6px 8px; margin:0 0 6px; font-size:13px;
		}
		.fws-mm .fws-item-row { display:flex; align-items:center; gap:6px; }
		.fws-mm .fws-grip { cursor:move; color:#a7aaad; font-size:16px; }
		.fws-mm .fws-ico { flex:0 0 16px; width:16px; height:16px; color:#50575e; font-size:16px; line-height:16px; }
		/* Sidebar SVGs are often pure white. Force every bitmap/SVG icon to a
		   uniform grey silhouette so it is visible on the white board. */
		.fws-mm .fws-ico-img { object-fit:contain; filter:brightness(0) opacity(.55); }
		/* Plugins whose icon is painted by #adminmenu-scoped CSS cannot be
		   reproduced here, so show a monogram rather than a fake gear. */
		.fws-mm .fws-ico-mono {
			border-radius:3px; background:#c3c4c7; color:#fff;
			font-size:9px; font-weight:700; text-align:center; letter-spacing:0;
		}
		.fws-mm .fws-name { flex:1 1 auto; font-weight:500; }
		.fws-mm .fws-slug { display:block; margin-left:22px; opacity:.55; font-size:10px; background:none; padding:0; }
		.fws-mm .fws-edit { color:#8c8f94; line-height:1; }
		.fws-mm .fws-edit:hover { color:#2271b1; }
		.fws-mm .fws-badge {
			background:#f0b849; color:#3c2f00; border-radius:3px;
			font-size:10px; padding:1px 5px; text-transform:uppercase; letter-spacing:.04em;
		}
		.fws-mm .fws-item.is-stale { border-left-color:#f0b849; }
		.fws-mm .fws-role-badge {
			background:#f0f0f1; color:#3c434a; border:1px solid #c3c4c7; border-radius:3px;
			font-size:10px; padding:0 5px; line-height:16px; max-width:110px;
			white-space:nowrap; overflow:hidden; text-overflow:ellipsis;
		}
		.fws-mm .fws-role-badge[hidden] { display:none; }
		.fws-mm .fws-role-hide { margin:4px 0 8px; padding:6px 8px 4px; border:1px solid #dcdcde; border-radius:4px; }
		.fws-mm .fws-role-hide legend { font-size:11px; color:#50575e; padding:0 4px; }
		.fws-mm .fws-item-editor .fws-role-opt { display:inline-flex; align-items:center; gap:4px; margin:0 10px 4px 0; font-size:12px; color:#1d2327; }
		.fws-mm .fws-item-editor .fws-role-opt input { width:auto; margin:0; }
		.fws-mm .fws-role-table { border-collapse:collapse; margin:0 0 4px; }
		.fws-mm .fws-role-table th, .fws-mm .fws-role-table td { padding:6px 14px 6px 0; text-align:left; }
		.fws-mm .fws-role-table thead th { font-weight:600; border-bottom:1px solid #dcdcde; }
		.fws-mm .fws-role-table td { text-align:center; }
		.fws-mm .fws-preview-role { margin-left:auto; font-size:11px; min-height:24px; line-height:1.4; max-width:150px; background:#2c3338; color:#f0f0f1; border-color:#50575e; }
		.fws-mm .fws-item.is-filtered { display:none; }

		.fws-mm .fws-item-editor { margin:8px 0 2px; padding:8px; background:#fff; border:1px solid #dcdcde; border-radius:4px; }
		.fws-mm .fws-item-editor label { display:block; font-size:11px; color:#50575e; margin-bottom:6px; }
		.fws-mm .fws-hint { display:block; margin-top:2px; font-size:10px; color:#8c8f94; }
		.fws-mm .fws-item-editor input { width:100%; }
		.fws-mm .fws-item-actions { display:flex; gap:4px; align-items:center; }
		.fws-mm .fws-move-to { flex:1 1 auto; max-width:120px; font-size:11px; }

		.fws-mm .fws-hidden-box { background:#fcf3f3; border-color:#d9a9a9; }
		.fws-mm .fws-hidden-box .fws-group-head { background:#f9e7e7; }
		.fws-mm .fws-hidden-box .fws-item { background:#fbeaea; border-color:#e6c4c4; border-left-color:#b32d2e; }
		.fws-mm .fws-unassigned-box { background:#fbfbfc; }
		.fws-mm .fws-preview-box { background:#1d2327; border-color:#1d2327; }
		.fws-mm .fws-preview-box .fws-group-head { background:#2c3338; border-color:#3c434a; color:#f0f0f1; }

		.fws-mm .fws-preview { padding:8px 0 12px; font-size:13px; }
		.fws-mm .fws-preview .p-head {
			color:#8a8f94; font-size:10px; font-weight:700; text-transform:uppercase;
			letter-spacing:.08em; padding:10px 12px 4px; margin-top:8px; border-top:1px solid rgba(255,255,255,.13);
		}
		.fws-mm .fws-preview .p-item { color:#c3c4c7; padding:5px 12px; display:flex; gap:8px; align-items:center; }
		.fws-mm .fws-preview .p-item .fws-ico { color:#a7aaad; }
		.fws-mm .fws-preview .p-item .fws-ico-img { filter:brightness(0) invert(1) opacity(.7); }
		.fws-mm .fws-preview .p-item .fws-ico-mono { background:#3c434a; color:#c3c4c7; }
		.fws-mm .fws-preview .p-head.is-toggle:after { content:"\25be"; float:right; opacity:.7; }
		.fws-mm .fws-preview .p-head.is-toggle.is-shut:after { content:"\25b8"; }

		.fws-mm .fws-placeholder { height:34px; border:1px dashed #2271b1; border-radius:4px; margin:0 0 6px; background:#f0f6fc; }
		.fws-mm .fws-col-placeholder { border:2px dashed #2271b1; border-radius:8px; background:#f0f6fc; min-height:120px; }

		.fws-mm .fws-savebar {
			position:sticky; bottom:0; z-index:10; display:flex; align-items:center; gap:12px;
			margin:24px -20px 0; padding:12px 20px; background:#fff; border-top:1px solid #dcdcde;
			box-shadow:0 -2px 6px rgba(0,0,0,.06);
		}
		.fws-mm .fws-dirty { color:#b26200; font-weight:600; font-size:12px; }
		.fws-mm .fws-drawer { margin-top:16px; padding:16px; background:#fff; border:1px solid #c3c4c7; border-radius:8px; }
		</style>
		<?php
	}

	/* ================================================================
	 * SETTINGS PAGE — JS
	 * ================================================================ */

	private function page_script( $live ) {
		?>
		<script>
		var FWS_LIVE  = <?php echo wp_json_encode( $live ); ?>;
		var FWS_ROLES = <?php echo wp_json_encode( (object) $this->roles_ui ); ?>;

		jQuery(function ($) {

			var $board = $('#fws-board'), dirty = false;

			function markDirty() { dirty = true; $('.fws-dirty').prop('hidden', false); }

			/* ---------- icon rendering (mirrors PHP icon_markup) ----- */
			function escAttr(v) { return $('<div>').text(v || '').html().replace(/"/g, '&quot;'); }

			function iconMarkup(icon, label) {
				icon = (icon || '').trim();
				if (icon.indexOf('dashicons-') === 0) {
					return '<span class="fws-ico dashicons ' + escAttr(icon) + '"></span>';
				}
				if (/^(https?:)?\/\//i.test(icon) || /^data:image\//i.test(icon)) {
					return '<img class="fws-ico fws-ico-img" src="' + escAttr(icon) + '" alt="">';
				}
				return '<span class="fws-ico fws-ico-mono">' +
					escAttr((label || '?').charAt(0).toUpperCase()) + '</span>';
			}

			/* ---------- chip factory (used by import) ---------------- */
			function roleNames(roles) {
				return (roles || []).map(function (r) { return FWS_ROLES[r] || r; }).join(', ');
			}

			function makeItem(slug, label, icon, roles) {
				roles = roles || [];
				var known = Object.prototype.hasOwnProperty.call(FWS_LIVE, slug);
				var base  = known ? FWS_LIVE[slug].label : slug;
				var ico   = icon || (known ? FWS_LIVE[slug].icon : 'dashicons-warning');
				var esc   = escAttr;

				return $(
					'<li class="fws-item' + (known ? '' : ' is-stale') + '"' +
					' data-slug="' + esc(slug) + '" data-base="' + esc(base) + '"' +
					' data-label="' + esc(label) + '" data-icon="' + esc(icon) + '">' +
						'<div class="fws-item-row">' +
							'<span class="fws-grip dashicons dashicons-menu-alt2"></span>' +
							iconMarkup(ico, base) +
							'<span class="fws-name">' + esc(label || base) + '</span>' +
							(known ? '' : '<span class="fws-badge">missing</span>') +
							'<span class="fws-role-badge"' + (roles.length ? '' : ' hidden') + ' title="Hidden for these roles">' + esc(roleNames(roles)) + '</span>' +
							'<button type="button" class="button-link fws-edit" aria-label="Edit this item"><span class="dashicons dashicons-edit"></span></button>' +
						'</div>' +
						'<code class="fws-slug">' + esc(slug) + '</code>' +
						'<div class="fws-item-editor" hidden>' +
							'<label>Label <input type="text" class="fws-in-label" value="' + esc(label) + '" placeholder="' + esc(base) + '"></label>' +
							'<label>Icon <input type="text" class="fws-in-icon" value="' + esc(icon) +
								'" placeholder="' + esc(ico.indexOf('dashicons-') === 0 ? ico : 'dashicons-…') + '">' +
								'<span class="fws-hint">Dashicons only.</span></label>' +
								(slug === 'index.php' || !Object.keys(FWS_ROLES).length ? '' :
									'<fieldset class="fws-role-hide"><legend>Hide for roles</legend>' +
									Object.keys(FWS_ROLES).map(function (r) {
										return '<label class="fws-role-opt"><input type="checkbox" class="fws-in-role" value="' + esc(r) + '"' +
											(roles.indexOf(r) > -1 ? ' checked' : '') + '> ' + esc(FWS_ROLES[r]) + '</label>';
									}).join('') +
									'<span class="fws-hint">Only users whose roles are all ticked lose this item. Privileged users always see it.</span></fieldset>') +
							'<div class="fws-item-actions">' +
								'<button type="button" class="button button-small fws-up">&uarr;</button>' +
								'<button type="button" class="button button-small fws-down">&darr;</button>' +
								'<select class="fws-move-to"><option value="">Move to…</option></select>' +
								(known ? '' : '<button type="button" class="button button-small button-link-delete fws-remove">Delete</button>') +
							'</div>' +
						'</div>' +
					'</li>'
				);
			}

			/* ---------- sortables ------------------------------------ */
			function initSortables() {
				$('.fws-sortable').not('.ui-sortable').sortable({
					connectWith: '.fws-sortable',
					handle: '.fws-grip',
					placeholder: 'fws-placeholder',
					forcePlaceholderSize: true,
					update: refresh
				}).disableSelection();
			}

			$('#fws-groups').sortable({
				handle: '.fws-group-move',
				placeholder: 'fws-col-placeholder',
				forcePlaceholderSize: true,
				cancel: 'input,.fws-sortable',
				update: refresh
			});

			/* ---------- counts, preview, move-to selects ------------- */
			function columnName($box) {
				if ($box.hasClass('fws-hidden-box'))     { return 'Hidden'; }
				if ($box.hasClass('fws-unassigned-box')) { return 'Unassigned'; }
				return $box.find('.fws-group-name').val() || 'Untitled group';
			}

			function refresh() {
				// Counts.
				$('.fws-group-box').each(function () {
					$(this).find('.fws-count').first().text($(this).find('.fws-item').length);
				});

				// "Move to…" options.
				var cols = [];
				$('.fws-group-box').each(function () {
					if ($(this).hasClass('fws-preview-box')) { return; }
					cols.push({ name: columnName($(this)), el: $(this).find('.fws-sortable')[0] });
				});
				$('.fws-move-to').each(function () {
					var $sel = $(this), cur = $sel.val();
					$sel.empty().append('<option value="">Move to…</option>');
					cols.forEach(function (c, i) { $sel.append($('<option>').val(i).text(c.name)); });
					$sel.data('cols', cols).val(cur);
				});

				renderPreview();
				markDirty();
			}

			function renderPreview() {
				var html = '';
				var collapsible = $('#fws_collapsible').is(':checked');
				var asRole = $('#fws-preview-role').val() || '';
				function roleHides($i) {
					return asRole !== '' && $i.find('.fws-in-role[value="' + asRole + '"]').is(':checked');
				}

				$('#fws-groups .fws-group-box').each(function () {
					var $box = $(this);
					if ($box.hasClass('is-hidden-group')) { return; }
					var items = $box.find('.fws-item').filter(function () { return !roleHides($(this)); });
					if (!items.length) { return; }

					var shut = collapsible && $box.hasClass('is-collapsed-group');
					html += '<div class="p-head' + (collapsible ? ' is-toggle' : '') +
						(shut ? ' is-shut' : '') + '">' +
						$('<div>').text(columnName($box)).html() + '</div>';
					if (shut) { return; }

					items.each(function () {
						var $i = $(this);
						var ico = $i.find('.fws-ico').prop('outerHTML') || '';
						html += '<div class="p-item">' + ico +
							$('<div>').text($i.find('.fws-name').text()).html() + '</div>';
					});
				});
				var leftover = $('#fws-unassigned .fws-item').filter(function () { return !roleHides($(this)); });
				if (leftover.length) {
					var lbl = $('#fws_unassigned_label').val();
					if (lbl) { html += '<div class="p-head">' + $('<div>').text(lbl).html() + '</div>'; }
					leftover.each(function () {
						html += '<div class="p-item">' + ($(this).find('.fws-ico').prop('outerHTML') || '') +
							$('<div>').text($(this).find('.fws-name').text()).html() + '</div>';
					});
				}
				$('#fws-preview').html(html || '<div class="p-item">Nothing visible</div>');
			}

			/* ---------- group actions -------------------------------- */
			$('#fws-add-group').on('click', function () {
				$('#fws-groups').prepend($('#fws-group-tpl').html());
				initSortables();
				$('#fws-groups .fws-group-box').first().find('.fws-group-name').trigger('focus');
				refresh();
			});

			$board.on('click', '.fws-del-group', function () {
				var $box = $(this).closest('.fws-group-box');
				if ($box.find('.fws-item').length && !confirm('Delete this group? Its items move to Unassigned.')) { return; }
				$box.find('.fws-item').appendTo('#fws-unassigned');
				$box.remove();
				refresh();
			});

			$board.on('click', '.fws-collapse-group', function () {
				var $box = $(this).closest('.fws-group-box');
				$box.toggleClass('is-collapsed-group');
				$(this).find('.dashicons')
					.toggleClass('dashicons-arrow-down-alt2', !$box.hasClass('is-collapsed-group'))
					.toggleClass('dashicons-arrow-right-alt2', $box.hasClass('is-collapsed-group'));
				refresh();
			});

			$board.on('click', '.fws-hide-group', function () {
				var $box = $(this).closest('.fws-group-box');
				$box.toggleClass('is-hidden-group');
				$(this).find('.dashicons')
					.toggleClass('dashicons-visibility', !$box.hasClass('is-hidden-group'))
					.toggleClass('dashicons-hidden', $box.hasClass('is-hidden-group'));
				refresh();
			});

			$board.on('input', '.fws-group-name', refresh);
			$('#fws_unassigned_label').on('input', renderPreview);
			$('#fws_collapsible').on('change', renderPreview);
			$('#fws-preview-role').on('change', renderPreview);

			/* ---------- item actions --------------------------------- */
			$board.on('click', '.fws-edit', function () {
				var $ed = $(this).closest('.fws-item').find('.fws-item-editor');
				$ed.prop('hidden', !$ed.prop('hidden'));
			});

			$board.on('input', '.fws-in-label', function () {
				var $i = $(this).closest('.fws-item'), v = $(this).val();
				$i.data('label', v).attr('data-label', v);
				$i.find('.fws-name').text(v || $i.attr('data-base'));
				refresh();
			});

			$board.on('input', '.fws-in-icon', function () {
				var $i = $(this).closest('.fws-item'), v = $(this).val().trim();
				$i.data('icon', v).attr('data-icon', v);

				// Blank reverts to whatever the plugin originally supplied.
				var slug = $i.attr('data-slug');
				var fallback = (FWS_LIVE[slug] && FWS_LIVE[slug].icon) || 'dashicons-warning';
				$i.find('.fws-ico').replaceWith(iconMarkup(v || fallback, $i.attr('data-base')));
				refresh();
			});

			$board.on('change', '.fws-in-role', function () {
				var $i = $(this).closest('.fws-item');
				var roles = $i.find('.fws-in-role:checked').map(function () { return this.value; }).get();
				$i.find('.fws-role-badge').text(roleNames(roles)).prop('hidden', !roles.length);
				refresh();
			});

			// Keyboard-accessible reordering — drag-only fails WCAG 2.1.1.
			$board.on('click', '.fws-up', function () {
				var $i = $(this).closest('.fws-item'); $i.prev('.fws-item').before($i); refresh();
			});
			$board.on('click', '.fws-down', function () {
				var $i = $(this).closest('.fws-item'); $i.next('.fws-item').after($i); refresh();
			});
			$board.on('change', '.fws-move-to', function () {
				var cols = $(this).data('cols'), idx = $(this).val();
				if (idx === '' || !cols || !cols[idx]) { return; }
				$(this).closest('.fws-item').appendTo(cols[idx].el);
				refresh();
			});
			$board.on('click', '.fws-remove', function () {
				$(this).closest('.fws-item').remove(); refresh();
			});

			/* ---------- filter --------------------------------------- */
			$('#fws-filter').on('input', function () {
				var q = $(this).val().toLowerCase();
				$('.fws-item').each(function () {
					var hay = ($(this).attr('data-slug') + ' ' + $(this).find('.fws-name').text()).toLowerCase();
					$(this).toggleClass('is-filtered', q !== '' && hay.indexOf(q) === -1);
				});
			});

			/* ---------- serialise ------------------------------------ */
			function collect() {
				var groups = [], hidden = [], labels = {}, icons = {}, role_hidden = {};

				$('#fws-groups .fws-group-box').each(function () {
					var items = [];
					$(this).find('.fws-item').each(function () { items.push($(this).attr('data-slug')); });
					groups.push({
						label:     $(this).find('.fws-group-name').val() || '',
						items:     items,
						hidden:    $(this).hasClass('is-hidden-group'),
						collapsed: $(this).hasClass('is-collapsed-group')
					});
				});

				$('#fws-hidden .fws-item').each(function () { hidden.push($(this).attr('data-slug')); });

				$('.fws-item').each(function () {
					var s = $(this).attr('data-slug'),
						l = ($(this).attr('data-label') || '').trim(),
						c = ($(this).attr('data-icon')  || '').trim();
					if (l) { labels[s] = l; }
					if (c) { icons[s]  = c; }
					var rs = $(this).find('.fws-in-role:checked').map(function () { return this.value; }).get();
					if (rs.length) { role_hidden[s] = rs; }
				});

				return { groups: groups, hidden: hidden, labels: labels, icons: icons, role_hidden: role_hidden };
			}

			$('#fws-mm-form').on('submit', function () {
				$('#fws_config_json').val(JSON.stringify(collect()));
				dirty = false;
			});

			/* ---------- import / export ------------------------------ */
			function drawer(help, value, mode) {
				$('#fws-json-help').text(help);
				$('#fws-json').val(value).data('mode', mode);
				$('#fws-json-drawer').prop('hidden', false);
				$('#fws-json-apply').prop('hidden', mode !== 'import');
				$('html, body').animate({ scrollTop: $('#fws-json-drawer').offset().top - 60 }, 200);
			}

			$('#fws-export').on('click', function () {
				drawer('Copy this and paste it into the Import box on another site.',
					JSON.stringify(collect(), null, 2), 'export');
			});

			$('#fws-import').on('click', function () {
				drawer('Paste a config exported from another site, then Apply, then Save. ' +
					'Slugs that do not exist here will be flagged as missing.', '', 'import');
			});

			$('#fws-json-close').on('click', function () { $('#fws-json-drawer').prop('hidden', true); });

			$('#fws-json-apply').on('click', function () {
				var data;
				try { data = JSON.parse($('#fws-json').val()); }
				catch (e) { alert('That is not valid JSON.'); return; }
				if (!data || !data.groups) { alert('No groups found in that config.'); return; }

				var labels = data.labels || {}, icons = data.icons || {}, rh = data.role_hidden || {}, placed = {};

				$('#fws-groups').empty();
				$('#fws-hidden').empty();
				$('#fws-unassigned').empty();

				data.groups.forEach(function (g) {
					var $box = $($('#fws-group-tpl').html());
					$box.find('.fws-group-name').val(g.label || '');
					if (g.hidden) {
						$box.addClass('is-hidden-group')
							.find('.fws-hide-group .dashicons')
							.removeClass('dashicons-visibility').addClass('dashicons-hidden');
					}
					if (g.collapsed) {
						$box.addClass('is-collapsed-group')
							.find('.fws-collapse-group .dashicons')
							.removeClass('dashicons-arrow-down-alt2').addClass('dashicons-arrow-right-alt2');
					}
					(g.items || []).forEach(function (s) {
						$box.find('.fws-sortable').append(makeItem(s, labels[s] || '', icons[s] || '', rh[s]));
						placed[s] = true;
					});
					$('#fws-groups').append($box);
				});

				(data.hidden || []).forEach(function (s) {
					$('#fws-hidden').append(makeItem(s, labels[s] || '', icons[s] || '', rh[s]));
					placed[s] = true;
				});

				Object.keys(FWS_LIVE).forEach(function (s) {
					if (!placed[s]) { $('#fws-unassigned').append(makeItem(s, labels[s] || '', icons[s] || '', rh[s])); }
				});

				$('#fws-json-drawer').prop('hidden', true);
				initSortables();
				refresh();
			});

			/* ---------- destructive actions -------------------------- */
			$('#fws-reset').on('click', function () {
				if (!confirm('Reset all Menu Manager settings to defaults?')) { return; }
				$('#fws_action').val('reset'); $('#fws-mm-form').off('submit').trigger('submit');
			});

			$('#fws-purge').on('click', function () {
				if (!confirm('Delete all Menu Manager data from this site? The menu returns to stock. This cannot be undone.')) { return; }
				$('#fws_action').val('purge'); $('#fws-mm-form').off('submit').trigger('submit');
			});

			/* ---------- unsaved-changes guard ------------------------ */
			$(window).on('beforeunload', function () { if (dirty) { return 'You have unsaved changes.'; } });

			/* ---------- boot ----------------------------------------- */
			initSortables();
			refresh();
			dirty = false;
			$('.fws-dirty').prop('hidden', true);
		});
		</script>
		<?php
	}
}

// Register the old class name so the WPCodeBox snippet's own guard skips it.
class_alias( 'CS_Toolkit_Menu_Manager', 'FWS_Menu_Manager' );

new CS_Toolkit_Menu_Manager();
