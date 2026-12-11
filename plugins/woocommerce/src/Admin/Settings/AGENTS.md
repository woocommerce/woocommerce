# Settings UI

These classes powered the Settings UI renderer for classic `wc-settings` pages. The renderer was removed in WooCommerce 11.5.0, and the classes are deprecated. `SettingsSectionRegistry` still adds registered sections to the classic pages during the deprecation window; the rest are no-ops kept so extensions that reference them don't fail. Don't add features here. They are still called from legacy code (`includes/admin/settings/`) that runs on every settings request, so the rules below still apply until the classes are deleted.

## Mid-update fatal guard (required for every change)

During a plugin update, a request can pair new files on disk with stale cached classes (or the reverse). The settings surface renders wp-admin, so one unguarded call in that window white-screens the settings page. The 10.9.1 release was reverted on WP Cloud for exactly this bug class.

Rules for this package and its call sites:

- Code reachable from `includes/`, templates, or hook callbacks must call `SettingsUIRequestContext` (and the other classes here) either through methods that exist since WooCommerce 10.9, or inside a `class_exists` check plus `try/catch (\Throwable)` that falls back to legacy rendering. 10.9.x is the oldest release shipping these classes, so it is the version a stale class can be. Methods added after 10.9 include `is_drill_down()`, `get_settings_page()`, `has_script_handle_loading_failed()`, `enqueue_script_handles()`, and `get_schema_failure_reason()`; calls to these methods must stay inside the guarded fallback boundary.
- Public and protected method signatures are additive only. Never remove or change one; deprecate and keep it working.
- Never delete or rename a class file that has shipped in a release. A stale classmap entry pointing at a missing file fatals inside the autoloader, where no guard can catch it.
- Never add a required method to an interface here. Stale implementers fail at class-link time, uncatchably. Add a concrete default to the `SettingsSection` base class instead, the way `SettingsSectionUIPageProviderInterface` was introduced.
