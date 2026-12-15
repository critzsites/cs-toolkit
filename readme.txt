=== CS Toolkit ===
Contributors: critzsites
Requires at least: 6.0
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 2.2.0
License: GPL-2.0-or-later

Shared admin tooling for client sites: environment indicator, Menu Manager and Ghost Mode.

== Description ==

* Environment indicator: color-coded admin-bar badge, stripe and browser-tab prefix on staging/dev.
* Menu Manager: group, rename and hide admin sidebar items, with optional hardening (Tools → Menu Manager).
* Ghost Mode: show CS Toolkit only to the administrators you choose.

Settings live under Settings → CS Toolkit.

== Changelog ==

= 2.2.0 =
* New module: Menu Manager, ported from the FWS Admin Menu Manager snippet (v3.5.2). Uses the same stored settings, so each site keeps its menu setup. The snippet stands down automatically while the module is active.
* Ghost Mode also hides Tools → Menu Manager from admins not on its list.

= 2.1.0 =
* Environment indicator synced with the latest snippet design: pastel chip with pulsing status dot, cap-height label centering, round status light on mobile, reduced-motion support.
* Tab prefix now re-applies when the block editor, Divi or Bricks rewrite the page title, and runs in builders that hide the admin bar.

= 2.0.1 =
* Fix: fatal error on sites where the WPCodeBox snippet already uses cs_env_* function names. Module functions renamed to cs_toolkit_env_*, and the snippet check now detects both old and new snippet names.

= 2.0.0 =
* Regular plugin with GitHub release updates (replaces the 1.0.0 mu-plugin build).
* Environment detection per site: production hostnames setting, WP_ENVIRONMENT_TYPE, hostname patterns. No client domains in code.
* New: Ghost Mode.
