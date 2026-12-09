# WooCommerce Analytics package

Jetpack also bundles this package, so this code runs on stores whose WooCommerce is older than trunk (the README lists WooCommerce 7.5+). Tracking starts only on 7.5+, but `src/actions.php` and the hooks `should_track_store()` registers before its version check run on any WooCommerce version, so guard Core behavior there too.

- Before relying on a Core behavior (order saves, HPOS sync, hooks, data store methods), find the release it first shipped in. If that release is newer than the oldest WooCommerce this package supports, don't rely on it, or guard it.
- When a change depends on Core behavior, test it on an older WooCommerce release, not only on trunk.
