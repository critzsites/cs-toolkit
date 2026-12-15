=== CS Toolkit ===
Contributors: critzsites
Requires at least: 6.0
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 2.1.0
License: GPL-2.0-or-later

Shared admin tooling for client sites: environment indicator and Ghost Mode.

== Description ==

* Environment indicator: color-coded admin-bar badge, stripe and browser-tab prefix on staging/dev.
* Ghost Mode: show CS Toolkit only to the administrators you choose.

Settings live under Settings → CS Toolkit.

== Changelog ==

= 2.1.0 =
* Environment indicator synced with the latest snippet design: pastel chip with pulsing status dot, cap-height label centering, round status light on mobile, reduced-motion support.
* Tab prefix now re-applies when the block editor, Divi or Bricks rewrite the page title, and runs in builders that hide the admin bar.

= 2.0.1 =
* Fix: fatal error on sites where the WPCodeBox snippet already uses cs_env_* function names. Module functions renamed to cs_toolkit_env_*, and the snippet check now detects both old and new snippet names.

= 2.0.0 =
* Regular plugin with GitHub release updates (replaces the 1.0.0 mu-plugin build).
* Environment detection per site: production hostnames setting, WP_ENVIRONMENT_TYPE, hostname patterns. No client domains in code.
* New: Ghost Mode.
