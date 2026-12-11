# Settings search internals

> **Experimental.** The settings search is behind the `settings_search` feature flag, off by default, and everything here can change.

This is for WooCommerce developers working on the settings search. What plugin developers can use is in the [public README](../../../../Admin/Settings/Search/README.md): the `SettingsSearch` facade, the REST endpoint, the ability, search providers and the `search_keywords` key.

## Where things are

| Piece | Where |
|---|---|
| Public API (experimental) | `src/Admin/Settings/Search/`: `SettingsSearch` (facade) and `SearchProviderRegistry` (what providers register in) |
| Service, engine, crawlers, cache | This directory |
| REST endpoints | `SettingsSearchRestController` here, with two routes for the same search. `GET /wc/v3/settings-search/search` is the public one: a list of results with links to the REST settings API. `GET /wc-admin/settings/search` is for the search box and not for public use: its response follows what the box needs |
| Ability | `src/Internal/Abilities/Domain/SettingsSearch.php`, listed in `AbilitiesLoader` |
| Enums | `src/Enums/SettingsSearch*.php`: result kinds, scopes, layouts, filter links |
| Search box and arrival scripts | `client/admin/client/wp-admin-scripts/settings-search/`, built as the `wc-admin-settings-search` script |
| Ids on the new settings UI elements | `packages/js/settings-ui/src/element-markers.ts` |
| Results screen in the settings view | `includes/admin/views/html-admin-settings.php`, through `SettingsSearchUI::get_results_screen()` |
| Feature flag | `settings_search` in `FeaturesController` |
| Classes created on every request | `includes/class-woocommerce.php`: `CoreSearchProviders`, `SettingsSearchUI`, `SearchOptions`, `SearchCache` (they hook actions); the REST controller is registered there too |

## How a search works

1. `SettingsSearch::search()` (the internal service) gets the entries with `get_entries()`.
2. **Entries:** flat arrays built by `SearchEntries::create()`, one per tab, section, group, setting or provider item. Each has `kind`, `id`, `tab`, `section`, `breadcrumb`, `title`, `description`, `tip`, `keywords`, `url`, `source`, and two internal keys that never reach results: `capability` and `selector`. They come from three places:
    - `SettingsPagesCrawler`: the tabs, sections and settings arrays of `WC_Settings_Page` objects. It calls each page through a guard that keeps the global `$current_tab` and `$current_section`, discards output, and logs and skips errors.
    - `SettingsApiCrawler`: the form fields of payment gateways, emails, integrations and shipping methods with global settings.
    - `SearchProviderEntries`: the rows of the providers registered in the public `SearchProviderRegistry`.
3. Entries that need a capability the user doesn't have are dropped.
4. `SearchEngine::search()` matches and ranks them. It works on plain arrays and knows nothing about WooCommerce:
    - every term must match at the start of a word;
    - weights by field, a bonus by kind, light stemming, and typo tolerance as a second pass;
    - the scopes are the `SettingsSearchScope` enum;
    - the matched ranges come in the unit of the `SettingsSearchHighlights` enum that the caller asks for. The public API and the public REST route return none by default; the results screen and the route of the search box ask for UTF-16 code units.
5. The service counts the results by tab and by kind, applies the tab and kind filters, and pages. It adds `source_name` only for the results it returns.

## The cache

`SearchCache` keeps what is collected in transients, so that a search doesn't read every settings screen. Stored items are compressed (zlib and base64), since the settings item is about 1.2 KB per entry and some object caches refuse items over 1 MB.

### What items depend on

Items are named by a context:

- the language the texts are collected in (`determine_locale()`);
- a hash of the user's capabilities, roles included;
- the super admin flag.

Capabilities granted on the fly by `user_has_cap` filters are not part of the context.

Each item is stored with a key, and is only used while the key matches. The key of the settings screens covers:

- the WooCommerce version;
- a generation number;
- the active plugins, network-wide ones included;
- the theme;
- whether taxes and shipping are on;
- the tax classes.

The generation number (the `woocommerce_settings_search_cache_generation` option) changes on:

- `woocommerce_settings_saved`;
- `upgrader_process_complete`;
- `woocommerce_feature_enabled_changed`;
- `SettingsSearch::invalidate()` in the facade.

While the feature is off, the three hooks do nothing, except when the switched feature is the search itself. A call to `invalidate()` always works. Everything else, such as options changed through the REST API or plugins updated outside the WordPress updater, is covered by the expiry: a day, or an hour when a settings page or a form fields object failed while collecting, so that it's tried again sooner.

The service keeps what it collected for the rest of the request, and forgets it when the key, the language or the capabilities of the current user change.

### Admin screens and other requests

Some plugins only add their settings pages in admin screens: `is_admin()` checks, or hooks on `admin_init`. In core, that's the AI tools tab and the approved download directories section. A REST or ability request collects less, so the two are stored apart (`settings-admin` and `settings-other`):

- other requests use the admin item when there is one;
- admin screens never use the other item.

To keep the admin item fresh without slowing pages down, `SettingsSearchUI` tells the script of each settings screen whether the item is out of date (`needs_collection()`). The script then posts `wc_settings_search_collect` to `admin-ajax.php`: an admin request, as the same user. That request runs `collect_for_other_requests()`, which:

- collects the settings screens and the provider rows;
- takes a 60-second lock (an option), so that several open screens don't all collect.

Cron and Action Scheduler can't do this collection, since they run without the user and outside admin screens.

### Providers

`SearchProviderEntries` fires `woocommerce_settings_search_register_providers` once per request, with the public registry. It keeps each provider's rows under a name that includes its cache key: rows from a function are kept for an hour, or a day with a key. Rows given directly as an array are not stored. A provider that throws is logged, and an empty result is kept for five minutes.

Stored rows are tied to the collection of the settings screens they were built with (its `build` id), since their breadcrumbs use its tab and section names.

### English keywords

On sites whose language isn't `en_US`, the settings screens are collected a second time under `switch_to_locale( 'en_US' )`, and each English title that differs is added to the entry's keywords:

- **Pairing:** the two passes are paired by position when they found the same kinds in the same order; otherwise by key.
- **Failure:** if the English pass fails, it's logged and skipped.
- **Limits:** texts translated when an object is created stay in the site's language. That's the tab names, and the form fields of gateways and emails.

## Core providers

`CoreSearchProviders` registers providers for the core screens that draw their own UI:

- **Payments** (`woocommerce-payments-settings`): the main groups, the offline payments screens, and the payment extensions the screen suggests. The suggestions are left out when network requests are turned off.
- **Site visibility** (`woocommerce-site-visibility`).

Its texts, selectors and routes are copies of the ones in the scripts that draw those screens. `CoreSearchProvidersTest` fails when one of them is no longer in those scripts. Three Payments descriptions are written for the search and are listed in the test as such.

### Adding a core provider

1. Add a `get_{screen}_rows()` method to `CoreSearchProviders` that returns rows in the format of the public README, and register it in `handle_woocommerce_settings_search_register_providers()`:
    - give it a `cache_key` with everything the rows depend on besides the language, such as the WooCommerce version and the options that change them;
    - copy the texts from the screen's scripts, with the `woocommerce` text domain, so their translations are shared;
    - give a `selector` for what to outline when a result is opened.
2. Add the screen's script folder to `CoreSearchProvidersTest`, so that drift between the copies and the screen is caught.
3. Rows that need a network request go behind `$this->options->are_network_requests_allowed()`.

The team that owns the screen should review the rows, since they have to keep them in step with the screen.

## The settings screens

- **Search box:** `SettingsSearchUI::handle_admin_enqueue_scripts()` loads the script and passes its configuration (`window.wcSettingsSearch`). The box goes into the WooCommerce header through a `WooHeaderItem`.
    - **Live results** come from the REST endpoint; each response is remembered for the life of the page.
    - **The "/" shortcut** moves the focus to the box.
- **Results screen:** when a settings request has `wc_settings_search` and no tab, `html-admin-settings.php` asks `SettingsSearchUI::get_results_screen()` for its HTML. That call is guarded with `class_exists` and `try`/`catch`, as the [mid-update rules](../../../../Admin/Settings/AGENTS.md) ask. The screen is built in an output buffer, so a failing search falls back to the regular settings screen.
- **Arriving at a result:** `arrival.ts` locates, outlines and focuses the target, marks the searched words with the CSS Custom Highlight API, and shows a notice that links back to the results. Dismissing the notice removes the search arguments from the address. In the new settings UI, the settings-ui package puts `data-settings-group-id` and `data-setting-id` on its elements, so that results can be located there too.
- **Recent searches:** `RecentSearches` keeps, per user and site, the searches that found something. They're recorded:
    - when the results screen shows results;
    - when a settings screen is opened from a search that is checked to find something.

  They're suggested when a search finds nothing, and the user can clear them (`admin-post.php`, action `wc_settings_search_clear_recent`).

## Options

`SearchOptions` adds the Settings > Advanced > Settings search section, while the feature is enabled:

| Option | Default | What it does |
|---|---|---|
| `woocommerce_settings_search_preview` | yes | Live results below the box |
| `woocommerce_settings_search_preview_results` | 6 | How many live results |
| `woocommerce_settings_search_per_page` | 10 | Results per page in the results screen |
| `woocommerce_settings_search_recent_searches` | 5 | Recent searches kept per user; 0 turns them off |
| `woocommerce_settings_search_layout` | list | One list, or grouped by tab (`SettingsSearchLayout`) |
| `woocommerce_settings_search_filter_links` | tab | Filter links by tab, by kind or none (`SettingsSearchFilterLinks`) |
| `woocommerce_settings_search_badges` | yes | Kind of each result |
| `woocommerce_settings_search_source_badges` | no | Plugin name of each result |
| `woocommerce_settings_search_result_marks` | yes | Marks on the searched text in the live results and in the results screen |
| `woocommerce_settings_search_highlight` | yes | Outline and marks on arrival |
| `woocommerce_settings_search_shortcut` | yes | The "/" shortcut |
| `woocommerce_settings_search_network_requests` | yes | Results of WooCommerce that need a request to another site |

## Tests

- PHP: `tests/php/src/Internal/Admin/Settings/Search/`, `tests/php/src/Admin/Settings/Search/`, `tests/php/src/Internal/Abilities/Domain/SettingsSearchTest.php`, and the settings view tests in `tests/php/includes/admin/views/class-wc-admin-settings-view-test.php`. Run them from `plugins/woocommerce` with `pnpm test:php:env -- --filter 'Settings.Search|SettingsSearch|SearchCache|SearchEntries|RecentSearches|SearchProviderRegistry|CoreSearchProviders|WC_Admin_Settings_View_Test'`.
- Scripts: `client/admin/client/wp-admin-scripts/settings-search/test/`, run from `client/admin` with `npx jest --config client/jest.config.js client/wp-admin-scripts/settings-search`. The element markers are tested in `packages/js/settings-ui/src/test/element-markers.test.tsx`.
- Each test that simulates a new request builds new instances of the service, the cache and the provider classes. The container keeps one instance of each for the whole test run.
