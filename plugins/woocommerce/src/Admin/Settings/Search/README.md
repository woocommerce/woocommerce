# Settings search

> **Experimental.** The settings search is behind the `settings_search` feature flag, off by default. Everything described here (the PHP classes, the REST endpoint, the ability, the hook, the row format and the result format) can change or be removed in any release, without a deprecation period. Don't rely on it in production code yet.

The settings search finds tabs, sections, groups of settings and settings in the WooCommerce settings screens (WooCommerce > Settings) by the words in their names and descriptions. Merchants use it through a search box in the header of the settings screens; code can use it through a PHP class, a REST endpoint and an ability.

It's turned on in WooCommerce > Settings > Advanced > Features, and its options are in WooCommerce > Settings > Advanced > Settings search.

## What is searched

- **Settings pages** (`WC_Settings_Page` classes): their tabs, sections, groups (`'type' => 'title'` entries) and settings, read from their settings arrays.
- **Form fields objects** (`WC_Settings_API` classes): payment gateways, emails, integrations and shipping methods with global settings, read from `get_form_fields()`.
- **Search providers**: rows registered by the code of screens that draw their own UI, which the search can't read by itself. See [Adding a search provider](#adding-a-search-provider).

Only titles, descriptions and tips are searched, never the values of the settings.

## Searching from PHP

Use `Automattic\WooCommerce\Admin\Settings\Search\SettingsSearch`, from the WooCommerce container:

```php
use Automattic\WooCommerce\Admin\Settings\Search\SettingsSearch;

if ( SettingsSearch::is_enabled() ) {
	$found = wc_get_container()->get( SettingsSearch::class )->search(
		'lost password',
		array(
			'scope'    => 'all',
			'tab'      => '',
			'kind'     => '',
			'page'     => 1,
			'per_page' => 10,
		)
	);
}
```

The search runs for the current user: results that need a capability the user doesn't have are left out.

### Arguments

| Argument | Meaning |
|---|---|
| `$query` | The text to search for. Every word must match, at the start of a word. Text in double quotes is one term. |
| `scope` | Where to search: `all` (default), `tab`, `section`, `group` (names), `title` (setting titles) or `description` (setting descriptions). Accepts a `SettingsSearchScope` enum too. |
| `tab` | Return only the results under the tab with this id. |
| `kind` | Return only the results of this kind: `tab`, `section`, `group`, `setting` or `suggestion`. Provider items of no particular kind count as settings. |
| `page`, `per_page` | Paging. Default page 1, 10 results per page. |
| `fuzzy` | When nothing matches, look for words with a typo. Default `true`. |
| `highlights` | Whether to return where the words were found in each result, and the unit of the offsets: `none` (default), `utf16-code-units` (the ones of JavaScript strings) or `characters` (Unicode code points, the ones of the `mb_*` functions). Accepts a `SettingsSearchHighlights` enum too. |

### Result

```php
array(
	'results'     => array( /* The results of the page, see below. */ ),
	'total'       => 1,     // After the tab and kind filters.
	'total_pages' => 1,
	'page'        => 1,
	'per_page'    => 10,
	'tabs'        => array( array( 'id' => 'advanced', 'label' => 'Advanced', 'count' => 1 ) ), // Before the filters.
	'kinds'       => array( array( 'id' => 'setting', 'count' => 1 ) ),                        // Before the filters.
	'fuzzy'       => false, // True when the results are for words similar to the searched ones.
)
```

Each result:

| Key | Meaning |
|---|---|
| `kind` | `tab`, `section`, `group`, `setting`, `suggestion` (something a screen offers to install), or `item` (anything else a provider registered). |
| `id`, `tab`, `section` | Ids of the result, its tab and its section. For settings, `id` is the setting id. |
| `title`, `description`, `tip` | Plain text. |
| `keywords` | Other words the result is found by (see [`search_keywords`](#search_keywords)). |
| `url` | Admin URL that opens the result. |
| `breadcrumb` | List of `label` and `url`, from the tab down to the result itself. |
| `source`, `source_name` | Where the result comes from: `core`, a plugin directory, `theme:{directory}` or `mu-plugin:{file}`, and its name (empty for WooCommerce). |
| `matched` | The fields where the terms were found. |
| `highlights` | Only when asked for with the `highlights` argument: the matched ranges of each field, as pairs of start and length in the unit asked for. |
| `settings_group`, `setting_id`, `abilities` | Only for settings of settings pages: the group and id that the REST settings API and the settings abilities use, and whether those abilities can read and change it (`read`, `write`). |

### Refreshing what the search collected

The search reads the settings screens once and keeps what it found, for a day at most. Saving a settings screen, updating plugins, themes or translations, activating or deactivating plugins, switching themes, switching features, turning taxes or shipping on or off, and adding tax classes all make it read them again.

If a plugin changes which settings pages, sections or settings it shows in another way, for example through its own REST API, call:

```php
wc_get_container()->get( SettingsSearch::class )->invalidate();
```

Search providers don't need this: they give a cache key when they register.

## Searching through the REST API

```http
GET /wp-json/wc/v3/settings-search/search?search=lost%20password&per_page=10
```

The endpoint is only registered while the feature is enabled. It is authenticated like the rest of the WooCommerce REST API, needs the permission to read the settings (`manage_woocommerce`, or an API key with read access), and takes the same arguments as the PHP method: `search` (required), `scope`, `tab`, `kind`, `page`, `per_page` (up to 100), `fuzzy` and `highlights`. Unknown values of `scope` and `highlights` are rejected.

The response body is the list of results of the requested page, and the totals are in the `X-WP-Total` and `X-WP-TotalPages` headers. Each result has the keys described above, with these differences:

- There are no `abilities`.
- `fuzzy` says whether the result was found by words similar to the searched ones, because nothing matched them exactly.
- The settings of settings pages whose ids the REST settings API accepts have a `setting` link in `_links`, to `/wc/v3/settings/{settings_group}/{setting_id}`: follow it to read or change the setting.

```json
[
	{
		"id": "woocommerce_manage_stock",
		"kind": "setting",
		"tab": "products",
		"section": "inventory",
		"title": "Manage stock",
		"description": "Enable stock management",
		"tip": "",
		"keywords": [],
		"url": "https://example.com/wp-admin/admin.php?page=wc-settings&tab=products&section=inventory&wc_settings_highlight=woocommerce_manage_stock",
		"breadcrumb": [
			{ "label": "Products", "url": "https://example.com/wp-admin/admin.php?page=wc-settings&tab=products" },
			{ "label": "Inventory", "url": "https://example.com/wp-admin/admin.php?page=wc-settings&tab=products&section=inventory" },
			{ "label": "Manage stock", "url": "https://example.com/wp-admin/admin.php?page=wc-settings&tab=products&section=inventory&wc_settings_highlight=woocommerce_manage_stock" }
		],
		"source": "core",
		"source_name": "",
		"matched": [ "title", "description" ],
		"settings_group": "products",
		"setting_id": "woocommerce_manage_stock",
		"fuzzy": false,
		"_links": {
			"setting": [ { "href": "https://example.com/wp-json/wc/v3/settings/products/woocommerce_manage_stock" } ]
		}
	}
]
```

The texts are in the language of the site. Add `_locale=user` to get them in the language of the user.

Some plugins only add their settings pages in admin screens. A REST request finds those once a user with the same capabilities has opened a settings screen since the settings last changed.

## Searching through the abilities API

The `woocommerce/settings-search` ability, registered while the feature is enabled, is meant for AI agents and other callers of the abilities API:

- **Input:** `search` (required), `scope`, `tab`, `page` and `per_page`.
- **Output:** `results`, `total`, `total_pages`, `page` and `per_page`. Each result has `kind`, `location` (the breadcrumb as one string), `title`, `description`, `tip` and `url`. Settings also have `settings_group`, `setting_id`, `can_query` and `can_update`, to read or change the setting with the `woocommerce/settings-query` and `woocommerce/settings-update` abilities.

It returns no setting values.

## Adding a search provider

A screen that draws its own UI, for example with React, is invisible to the search except for its tab name. Its code can register a provider that says what can be found in it:

```php
use Automattic\WooCommerce\Admin\Settings\Search\SearchProviderRegistry;

add_action(
	'woocommerce_settings_search_register_providers',
	function ( $registry ) {
		if ( ! $registry instanceof SearchProviderRegistry ) {
			return;
		}

		$registry->register(
			'my-plugin',
			function (): array {
				return array(
					array(
						'id'          => 'my_plugin_api_key',
						'tab'         => 'my_plugin',
						'kind'        => 'setting',
						'title'       => __( 'API key', 'my-plugin' ),
						'description' => __( 'The key to connect to the My Plugin service.', 'my-plugin' ),
						'keywords'    => array( __( 'token', 'my-plugin' ) ),
						'selector'    => '#my-plugin-api-key',
					),
				);
			},
			array( 'cache_key' => MY_PLUGIN_VERSION )
		);
	}
);
```

### When the action fires

The action fires whenever the search collects what can be found: in admin screens, and in other requests such as REST and ability searches. Register your provider in all of them, not only in admin screens.

### register()

```php
$registry->register( string $id, callable|array $rows, array $args = array() );
```

- **`$id`**: an id for the provider, normally the plugin slug. Registering the same id again replaces the earlier registration.
- **`$rows`**: a function that takes no arguments and returns the rows, or the rows themselves.
    - **Given as a function**, the rows are kept between requests: for an hour, or with a `cache_key` for a day, and rebuilt as soon as the key changes. This is the recommended form.
    - **Given directly**, they are built on every search request, so only use that for a few rows that need no work to build.
- **`$args['cache_key']`**: a string that describes what the rows are built from, for example the plugin version and the options that change the rows. The rows of each key are kept apart, so a key can depend on the user.

The results of a provider are shown as coming from the plugin, theme or must-use plugin whose code calls `register()`. That's the name shown when the "Plugin names" option is on.

### Rows

| Key | Required | Meaning |
|---|---|---|
| `id` | Yes | Id of the thing. Without `url` and `selector`, it's also what is located when the result is opened (see [Arriving at a result](#arriving-at-a-result)). |
| `tab` | Yes | Id of an existing settings tab. Rows for tabs that don't exist in the request are dropped. |
| `title` | Yes | The name shown in the results. |
| `kind` | No | `section`, `group`, `setting` or `suggestion`, for the label shown with the result. Anything else is a generic item. |
| `section` | No | Section id, for the breadcrumb and the default URL. |
| `section_label` | No | Name of the section, when the search doesn't know it from the settings page. |
| `group` | No | Name of the group the thing is in, shown in the breadcrumb. |
| `description`, `tip` | No | More text to search and show. |
| `keywords` | No | Array of other words the thing is found by. Shown only when they are what matched. |
| `url` | No | Where the result leads. Default: the tab and section, with the row id to locate. |
| `capability` | No | Capability the user needs to see the result, besides the one needed to see the settings. |
| `selector` | No | CSS selector of what to bring into view and outline when the result is opened. |

Texts can contain HTML: the search strips it. Invalid rows are dropped and logged with the `settings-search` source, and a provider that throws is logged and not called again for five minutes.

### Network requests

Merchants can stop the search from making requests to other sites. A provider whose rows need such a request must check `$registry->are_network_requests_allowed()` and leave those rows out when it returns `false`.

### Keeping the rows and the screen in step

A provider describes a screen in PHP, and a screen drawn with JavaScript has its texts in JavaScript, so the same texts end up written twice. When someone rewords the screen and forgets the provider, the search keeps finding the old wording, and nothing reports it.

To write them once, keep the texts in one PHP method that belongs to the screen, and use it for both:

```php
class My_Plugin_Settings_Texts {
	/**
	 * The parts of the settings screen: used to draw the screen and to make it searchable.
	 */
	public static function get_rows(): array {
		return array(
			'api_key' => array(
				'id'          => 'my_plugin_api_key',
				'tab'         => 'my_plugin',
				'kind'        => 'setting',
				'title'       => __( 'API key', 'my-plugin' ),
				'description' => __( 'The key to connect to the My Plugin service.', 'my-plugin' ),
				'selector'    => '#my-plugin-api-key',
			),
		);
	}
}

// The search reads them, only when it collects what can be found.
add_action(
	'woocommerce_settings_search_register_providers',
	function ( $registry ) {
		$registry->register(
			'my-plugin',
			fn() => array_values( My_Plugin_Settings_Texts::get_rows() ),
			array( 'cache_key' => MY_PLUGIN_VERSION )
		);
	}
);

// The screen gets them with the rest of its data, whether or not the search is enabled.
add_action(
	'admin_enqueue_scripts',
	function () {
		wp_add_inline_script(
			'my-plugin-settings',
			'window.myPluginSettingsTexts = ' . wp_json_encode( My_Plugin_Settings_Texts::get_rows() ) . ';',
			'before'
		);
	}
);
```

```js
const { api_key: apiKey } = window.myPluginSettingsTexts;

<TextControl id="my-plugin-api-key" label={ apiKey.title } help={ apiKey.description } />;
```

Things to keep in mind:

- **The screen owns the texts, not the search.** The registration action only fires while the search is enabled and collecting, so a screen can't take its texts from there: pass them to the script yourself, in the way the screen already gets its data from the server.
- **The texts are translated in PHP,** so their translations come from the plugin's PHP translation files.
- **Texts with markup:** the search strips HTML from the rows, so a description can carry the placeholders the screen needs for links, such as `<a>Learn more</a>`.
- **Only the searchable texts move.** Button labels, notices and other texts that are not rows can stay in JavaScript.
- **Scripts can be older or newer than the PHP code** while a plugin is being updated or its files are cached. Don't let the screen break when a text is missing.

Where moving the texts isn't practical, test for drift instead: WooCommerce's own providers copy the texts of their screens, and a test checks that every copied text, selector and route is still in the screens' scripts (`CoreSearchProvidersTest`).

## Arriving at a result

A result's URL opens its settings screen with two query arguments, available as constants of `SettingsSearch`:

- `SettingsSearch::SEARCH_ARG` (`wc_settings_search`): the searched text. Its words are marked in the screen.
- `SettingsSearch::HIGHLIGHT_ARG` (`wc_settings_highlight`): the id of what to locate.

The screen looks for the target, in this order:

1. the provider's `selector`;
2. the element with that id, or the form field with that name (for classic settings, the field's `id`);
3. the element with a `data-setting-id` attribute of that id, as in the new settings UI;
4. a group whose heading has the group's title.

It brings the target into view, outlines it and moves the focus to it. Screens drawn with React show their content after the page loads, so the search keeps looking for the target for about five seconds.

## Keys in the settings arrays

### search_keywords

Settings, and group titles (`'type' => 'title'`), in the settings arrays of `WC_Settings_Page` classes, and the form fields of `WC_Settings_API` classes, can have a `search_keywords` key. It lists other words the setting is found by, which the screen doesn't show:

```php
array(
	'title'           => __( 'Enable taxes', 'woocommerce' ),
	'desc'            => __( 'Enable tax rates and calculations', 'woocommerce' ),
	'id'              => 'woocommerce_calc_taxes',
	'type'            => 'checkbox',
	'search_keywords' => array( __( 'VAT', 'woocommerce' ), __( 'GST', 'woocommerce' ), __( 'sales tax', 'woocommerce' ) ),
),
```

Make each keyword translatable. The key is ignored by the code that draws the settings screens.

### Other keys that matter to the search

The search reads the usual keys; a few details decide how well a setting is found and located:

- **`id` on group titles:** give every `'type' => 'title'` entry an `id`. Without one, the group's id is made from its title, so the links to it change when the title or the language changes, and the screen has to find it by the text of its heading.
- **`title`, `desc` and `desc_tip`:** they are searched as the setting's name, description and tip. For checkboxes, `desc` is the text next to the box, and the checkboxes of a `checkboxgroup` after the first are named by it.
- **`abilities`:** `'abilities' => array( 'read' => true, 'write' => true )` is what makes `can_query` and `can_update` true in the ability's results.
- **Skipped fields:** fields of type `hidden`, and fields with no title or text, are not searched.
