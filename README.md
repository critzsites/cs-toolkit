# CS Toolkit

Shared admin tooling for client sites, delivered as a regular plugin that updates itself from this repo's GitHub releases. It works on any host.

- **Environment indicator:** admin-bar chip with a pulsing status dot and `[STG]`/`[DEV]` tab prefix.
- **Menu Manager:** group, rename and hide admin sidebar items, with optional hardening. Ported from the FWS Admin Menu Manager snippet (v3.5.2).
- **Ghost Mode:** show the toolkit only to the administrators you choose.

Settings: **Settings → CS Toolkit**.

## Releasing an update

1. Bump the version in three places: the `Version:` header and `CS_TOOLKIT_VERSION` in `cs-toolkit.php`, plus `Stable tag:` in `readme.txt`. Add a changelog line.
2. Commit, then `git tag v2.0.1 && git push origin main v2.0.1`.
3. The Release workflow checks that the versions match, builds `cs-toolkit.zip` and publishes the release.
4. Sites show the update within about 12 hours. **Dashboard → Updates → Check again** shows it right away.

**Staging first:** keep auto-updates **off** for CS Toolkit on production. Update staging, check it, then update production. Pre-releases are ignored by the updater, so don't use them as a staging channel.

The repo must be **public**: sites download without a token. Never commit client-specific data. That belongs in each site's settings.

## Installing on a site

1. Download `cs-toolkit.zip` from the latest release and upload it under **Plugins → Add New → Upload**. Don't use GitHub's "Source code" zip: its folder name is wrong.
2. On **production**, go to Settings → CS Toolkit and add the live hostnames (e.g. `example.com`, `www.example.com`).
3. If the site still has the WPCodeBox Environment Indicator snippet, the toolkit shows a notice and keeps its badge off until you disable the snippet.
4. Optional: turn on Ghost Mode.

## Environment detection

First match wins:

1. Production hostnames saved in settings
2. `cs_toolkit_env_hosts` filter (`hostname => environment`)
3. `WP_ENVIRONMENT_TYPE`, only if explicitly defined
4. Hostname patterns: `localhost`, `*.local`, `*.test`; subdomains whose first part is or ends in `stg`/`staging`/`stage` or `dev`/`development` (e.g. `sederastaging.wpenginepowered.com`, `getadvocacydev.wpenginepowered.com`, `staging.example.com`)
5. UNKNOWN (gray). The plugin never guesses "production".

## Ghost Mode

Hides the settings page, Tools → Menu Manager, the Plugins and Updates rows, the update count and the toolkit's notices from admins not on the list. The environment badge stays visible to everyone.

- The admin who saves is always kept on the list.
- If nobody on the list is still an admin, Ghost Mode switches itself off.
- Emergency off switch in `wp-config.php`: `define( 'CS_TOOLKIT_GHOST_MODE', false );`

It is **not** a security feature. It changes what admins see, not what they can do.

## Per-site switches (wp-config.php)

```php
define( 'CS_TOOLKIT_ENV_INDICATOR', false ); // turn off the environment module
define( 'CS_TOOLKIT_MENU_MANAGER', false );  // turn off Menu Manager
define( 'CS_TOOLKIT_GHOST_MODE', false );    // force Ghost Mode off
```

## Switching a site from the Menu Manager snippet

The module reads the same option (`fws_menu_manager_config`) and user meta, so groups, hides, renames, role rules and each user's collapsed groups carry over. After updating CS Toolkit to 2.2.0+, the snippet stands down by itself, because its `class_exists( 'FWS_Menu_Manager' )` guard sees the module's class. Check that Tools → Menu Manager looks right, then disable and delete the snippet.

## Adding a module

1. Add `modules/your-module.php` and prefix its functions with `cs_`.
2. Register it in `cs_toolkit_load_modules()` in `cs-toolkit.php`.
3. If it replaces a WPCodeBox snippet, add the same `function_exists()` guard the environment module uses.
