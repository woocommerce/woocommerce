# Agent readiness

Checks published simple and variable products against the product data specs of AI shopping channels and reports what keeps them from being listed or found.

## What the checks read

The checks read product data and store settings, because most gaps are empty fields only the merchant can fill, and a check can name the product and field. When data is filled in but a store output (UCP catalog, product structured data) doesn't send it, that is a bug fixed in that output's code, not a check. Where a plugin can add or replace what core builds (robots.txt, sitemaps, `llms.txt`, page markup), store checks read what the store returns instead (`StoreOutputChecks`), and pass when any source provides the item. A crawler block at a CDN or firewall shows only when the store's request to itself goes through it; an outside scan of the store's public pages covers the rest, along with page speed and layout shift.

## Channels

| Id | Channel | Spec |
| --- | --- | --- |
| `chatgpt` | ChatGPT | [OpenAI product feed spec](https://developers.openai.com/commerce/specs/feed) |
| `google` | Google (Shopping, AI Mode, Gemini) | [Google Merchant Center product data spec](https://support.google.com/merchants/answer/7052112) |
| `copilot` | Copilot | [Microsoft Merchant Center product data](https://learn.microsoft.com/en-us/advertising/shopping-content/products-resource) |

## Checks

Each check is a `ReadinessRule` in `Checks/`: a row in `SimpleCheck::table()` when it is only data, or its own class when its result changes per product (price, brand, GTIN, duplicate GTIN, image size). Per channel it names the feed field it tests and an effect:

- `not_listable`: the channel's spec requires the field, so the product can't be listed there without it.
- `gaps`: the product lists, but is harder to find or shows a warning.

A channel whose spec does not ask for the field is left out of the check's map.

| Id | ChatGPT | Google | Copilot |
| --- | --- | --- | --- |
| `missing_regular_price` | price, not_listable | price, not_listable | price, not_listable |
| `missing_images` | image_url, not_listable | image_link, not_listable | imageLink, not_listable |
| `missing_product_text` | description, not_listable | description, gaps | description, gaps |
| `missing_brand` | brand, not_listable | brand, gaps | brand, gaps |
| `invalid_gtin` | gtin, gaps | gtin, not_listable | gtin, gaps |
| `missing_gtin` | gtin, gaps | gtin, gaps | gtin, gaps |
| `duplicate_gtin` | | gtin, gaps | |
| `image_too_small` | | image_link, gaps (not_listable from 2027-01-31) | |
| `uncategorised` | product_category, gaps | product_type, gaps | productType, gaps |
| `variation_attributes_not_set` | variant_dict, gaps | color, size, gaps | color, sizes, gaps |
| `missing_variation_images` | image_url, gaps | image_link, gaps | imageLink, gaps |
| `title_too_long` | title, gaps | title, gaps | title, gaps |
| `image_alt_text` | | | |

`image_alt_text` (the main image has no alt text) is about the product page, not a feed: no channel's spec asks for it. A check with no channel map lists its products but doesn't change the channel totals. Like every check, it runs once a rules file is stored only when the file names it, here with an empty channel map (`"image_alt_text": { "channels": {} }`), so removing it from the file turns it off. The rules filter can still remove it; a check whose channels the filter empties doesn't run.

A variable product with some priced variations fails `missing_regular_price` but counts as `gaps`, not `not_listable`, in the channel totals, since its priced variations still list.

Two Google exceptions, per product: `missing_brand` leaves Google out when Google for WooCommerce sends its own brand (`_wc_gla_brand`), and `missing_gtin` leaves Google out when the product has a brand and an MPN (`_wc_gla_mpn` or an "MPN" attribute). Brands set through Google for WooCommerce attribute mapping rules are not read yet.

A product's GTIN is WooCommerce's GTIN field, else the first barcode plugin field that has one: EAN for WooCommerce (`_alg_ean`), Germanized (`_ts_gtin`), Google for WooCommerce (`_wc_gla_gtin`). `ProductFields::gtin()` reads it for the missing, invalid and duplicate GTIN checks and the UCP catalog's barcodes. The product page GTIN check does not: WooCommerce's structured data prints only the GTIN field, so a barcode kept only in a plugin field is skipped there, the same way a brand WooCommerce does not print is skipped.

## Scope

Only published simple and variable products are checked, the types agents can buy today. Agents find other types through the UCP catalog, but its cart sends only a product and a quantity: grouped and external products aren't purchasable, and subscriptions, bookings and bundles need a plan, a date or options it doesn't send. Two groups are counted instead of checked, so the merchant sees them without being asked to fix them:

- Products with catalog visibility "Hidden". Agents see the products shoppers see in the shop, so hiding one is the merchant's choice, not a problem. "Search results only" products are checked, since agents find them by search.
- Products of any other type: grouped, external, subscription, booking, bundle and so on. A product keeps its stored type when its plugin is inactive, so it stays in this group.

Store-wide conditions (`StoreConditions`) are reported first because they affect every product: coming soon mode and "Discourage search engines" hide the products, UCP off, no HTTPS and a `/.well-known/ucp` the store can't serve (Plain permalinks without a static file, a file WooCommerce didn't write in the way, or WooCommerce's file with an outdated profile; see `UcpDiscovery::serve_status()`, which picks the fix shown) hide the catalog from UCP agents, no payment method turned on stops agents placing orders, and guest checkout off stops UCP checkout while agents can still build carts. Missing policy pages and order emails off weaken agent orders. Each condition's `blocks` says which, so a reader can tell a hidden store from one agents can't buy from.

## Store output checks

`StoreOutputChecks` runs in the background scan only. It loads the store's own pages as a logged-out visitor (`StoreResponses`): only URLs on the store's host, redirects followed on that host only, a 5 second timeout and 512 KB per response, each URL once per scan, nothing at all in coming soon mode. A product page is read up to 2 MB, because its JSON-LD is printed in the footer and the usual cap can cut it off. Checks of "the product page" read up to five product pages (`StoreResponses::products()`): the best seller when the store has enough sales, the newest product, then products picked the same way on every scan of the store, priced products first. A check stops at the first page that fails, and the result's `product` names that product; it passes when a page passed and none failed. Its results go into the report's `store_checks` with the same keys, with `ok` set to `null` when the check could not run ("Couldn't check"), or when that read was cut off before any Product JSON-LD. They are always `recommended`, so they never block the UCP switch.

| Id | Passes when |
| --- | --- |
| `sitemap_lists_products` | A sitemap listed in robots.txt, or `/wp-sitemap.xml`, `/sitemap_index.xml` or `/sitemap.xml`, names a product sitemap or product pages. An index that does not has its child sitemaps opened, at any depth, up to five child requests. |
| `product_jsonld_from_core` | The product's JSON-LD is WooCommerce's own and isn't repeated; a failure shows as a likely conflict. |
| `product_jsonld_present` | The product page has Product (or ProductGroup) JSON-LD that parses, from WooCommerce, an SEO plugin or the theme. |
| `product_jsonld_required_fields` | That JSON-LD gives a name and an image, from one block or several. The price and stock are `product_offer_jsonld`'s. `null` when the page has no Product JSON-LD; the settings page hides it then. |
| `product_offer_jsonld` | One of its offers has a price (`price`, `lowPrice` or a price specification, as a number or with a currency) and an availability. `null` when the page has no Product JSON-LD; the settings page hides it then. |
| `llms_txt_present` | `/llms.txt` at the host root is served as text. |
| `llms_txt_valid` | It starts with a `# Name` heading. |
| `llms_txt_links_resolve` | The first five links in it to the store's own pages open (no 4xx). Links to other sites, or with a query string, aren't loaded. |
| `open_graph_tags` | The home and product page have `og:title` and `og:image`. |
| `meta_description` | The home, product, shop and category page have a meta description, of those that loaded. |
| `canonical_url` | The product page has a canonical link. Shop and category archives are not checked: WordPress does not print one there, and WooCommerce does not add one yet. |
| `organization_schema` | The home page's JSON-LD has an Organization, or a type stores use for themselves such as OnlineStore. |
| `ai_snippet_directives` | No robots meta tag or `X-Robots-Tag` header on the home or product page sets `nosnippet` or a `max-snippet` limit. |
| `content_in_raw_html` | The product page's text, without scripts or comments, has the product's name and its price as a whole amount. |
| `no_noindex_directives` | No robots meta tag or `X-Robots-Tag` header on the home or product page sets `noindex`, `none`, `noai` or `noimageai`. |
| `pages_public` | The home, shop and product page don't redirect to `wp-login.php` or My account. A 401 or 403 is "couldn't check": a firewall can refuse the store's request to itself. |
| `sitemap_lastmod` | A sitemap listed in robots.txt, or `/wp-sitemap.xml`, `/sitemap_index.xml` or `/sitemap.xml`, has `lastmod` dates. An index that does not has its child sitemaps on this host opened, at any depth, up to five child requests. |
| `rss_feed` | The home page links to an RSS or Atom feed. |
| `viewport_meta` | The home page and the product page have a viewport meta tag. |
| `html_lang_and_charset` | The home page's and the product page's `html` element has `lang`, and a meta tag or the `Content-Type` header gives a charset. |
| `images_have_alt` | Every image on the home and product page has an `alt` attribute (empty counts); images hidden from assistive technology, 1×1 tracking pixels and `noscript` fallbacks are skipped. |
| `single_h1` | The product page has exactly one `h1`. |
| `schema_matches_product` | A Product item names the product and, for a product with one price, one of its own items offers that price with or without tax, at any tax rate of its tax class since the page was served to one location; a failure shows as a likely conflict. |
| `product_gtin_jsonld` | The product's JSON-LD or its offers give a valid GTIN (`gtin`, `gtin8`, `gtin12`, `gtin13` or `gtin14`), from any source. Fails as a likely conflict only when the product's own GTIN is valid but the page gives none or an invalid one. Skipped when the product doesn't need one, or its own GTIN is missing or invalid: `missing_gtin` and `invalid_gtin` report those. |
| `product_brand_jsonld` | The product's JSON-LD gives a brand, from any source. Fails as a likely conflict only when the product has a WooCommerce brand (`product_brand`), the only brand WooCommerce prints. A brand kept in an attribute or another plugin's taxonomy isn't printed by WooCommerce, so the check is skipped then and `missing_brand` reports the stored value. |
| `product_review_markup` | Each sampled product with ratings has `aggregateRating` or `review` in its JSON-LD; when none has ratings, the newest product with ratings (of the five newest) does. Passes when ratings are off or no product has any. |
| `policy_pages_linked` | The home page links to the privacy policy and refund and returns pages the store set. Skipped when neither is set. |
| `ucp_profile` | With UCP on: `/.well-known/ucp` is served and names a REST endpoint. |
| `ucp_endpoints_live` | With UCP on: a POST to `{endpoint}/catalog/search`, the route agents call, answers with JSON. A 200 or a 400 both count: an empty body is refused because a query or a filter is required. The endpoint is the one the profile names, or WooCommerce's when there is no profile. A failed answer is asked once more before the check fails, and the report's `source` keeps the last answer's status and content type (`403 text/html`). |
| `ucp_profile_version` | With UCP on: the served profile declares the UCP version WooCommerce implements (`UcpUtils::VERSION`). A different version usually means another plugin serves its own profile. |
| `ucp_checkout` | With UCP on: the served profile declares `dev.ucp.shopping.checkout`. Pending until this WooCommerce serves UCP checkout; not shown while guest checkout is off, since the profile then offers none. |
| `product_return_policy_schema` | A product offer, or the store's OnlineStore or Organization item, in the product page's JSON-LD has `hasMerchantReturnPolicy`. |
| `product_shipping_schema` | A product offer has `shippingDetails`. Without them it fails when no shipping zone has a delivery method (local pickup doesn't count), which the merchant can add, or when WooCommerce would print them. It's "couldn't check" when WooCommerce wouldn't: a product with no price, one that isn't simple (only a chosen variation gets them) or doesn't ship, or a store WooCommerce can't describe the shipping of (shipping off, no shipping countries, or a zone criteria filter). |
| `product_buy_action_schema` | The product or an offer has a `BuyAction` in `potentialAction`. "Couldn't check" without one for a variable product, or one not purchasable or out of stock: WooCommerce links only a chosen variation, and only a product in stock, to checkout (WOOPRD-3946, after the ProductGroup work in WOOPRD-3907). |

A likely conflict names the page where it was seen (`seen_at`), not a plugin: a list of plugins goes stale, and several plugins can change the same output (WOOAI-1618).

The checks judge what the store returns, whoever provides it. Some things they can't see, by design (WOOAI-1618):

- What a plugin sends a channel directly. Google for WooCommerce sends its own GTIN and brand to Google, so the page can pass while Google gets another value (WOOAI-1595).
- Output that depends on the shopper. The scan is a logged-out visitor with the store's default currency and prices; a currency switcher or wholesale pricing shows other shoppers other values.
- Values added in the browser. The page is read as the server sends it, so JSON-LD a script adds after load is missed.
- Every product. Output checks read up to five product pages; the stored-data checks run on every product.

`ucp_checkout` tests output WooCommerce doesn't build yet. Until this WooCommerce serves UCP checkout it doesn't run: it's reported with `ok` null and `pending` true, so it reads as coming soon, not as failed or couldn't check.

A check listed in `ReadinessCheckPage::SAME_CAUSE` isn't shown while the setup step it names fails, so one cause shows once: `no_noindex_directives`, `sitemap_lists_products` and `sitemap_lastmod` while "Discourage search engines" is on (WordPress prints noindex and turns its sitemap off), `product_return_policy_schema` while no published refund and returns page is chosen, and `ucp_checkout` while guest checkout is off. A stock store creates that page as a draft, so the setup step shows instead. Setup steps don't show in the AI shopping health cards: they live in the Setup checklist, and a failing required one also leads Fix first. The cards hold only what the scan read, so a scanned check hidden by `SAME_CAUSE` shows nowhere on that page while its setup step fails, except through Fix first.

robots.txt is loaded from the host root, only to find the sitemaps it lists. Its crawler rules aren't checked: a host or CDN can rewrite the file or block crawlers without it, and the store's request to itself skips both, so they wait for an outside view of the store (WOOPRD-3953). The sitemap check is "couldn't check" when robots.txt could not be read, or a candidate sitemap could not be loaded or answered other than 200, 404 or 410, and no fetched sitemap names products. A category sitemap does not count. When an index does not name products, its child sitemaps on this host are checked, nested indexes included (Jetpack serves one past 1,000 URLs), up to five child requests in all. Sitemap lines on another host, or written as `//host/path`, are skipped and do not use up the five listed slots. Checks on the home and product page read the ones that loaded. The product structured data checks also read the variants a ProductGroup lists in `hasVariant`, where a variable product's offers sit once it is printed as a ProductGroup (WOOPRD-3907). The category page is one of the sampled product's categories, or the largest category when it has none. The home page loads first; when it can't be reached, the scan makes no more requests, so a store that can't reach itself waits for one timeout. With no product the scan checks, or when no sampled product page answers 200, the product checks are "couldn't check". The barcode and brand checks are `skipped`, and not shown, when they couldn't decide and none of the sampled products has a barcode or brand set: there was nothing to look for.

The checks from `no_noindex_directives` down pass on a stock store today. They stay as regression guards, so a merchant hears when a host, theme or plugin breaks one.

## Failures per product

`refresh_report()` stores what each product fails in product meta (`ProductFailures`), one row per check and per channel status, plus a `checked` row on every product the checks cover, passing ones included. `ProductsList` updates a product's rows when it is saved, except for a save that changes only stock or nothing, and at the end of the request when a category, brand or attribute term is added to it or removed, or a brand, MPN or barcode plugin field is written outside a save (`update_post_meta()` after `save()`) (the editor, quick edit and bulk edit save terms before the product, and deleting a term saves no product; `ProductsList::RETEST_LIMIT` products per request, the rest waiting for the next daily check; only products noted on the site current at the end of the request, so a change made while switched to another site of a multisite network waits for that site's next save or check), removes them when it is trashed, tests the parent again when a variation is trashed, restored or deleted, and filters the Products list on them for the links from the readiness pages (`?agent_readiness=<value>`); there is no column or dropdown on the list. A notice above the list, before other notices, says it shows products from AI shopping health, with a Show all products link (`ProductsList::filter_notice()`). For a failing check it also names the issue with the report's title and count ("Add a brand to 11 products", from `ReadinessCopy::product_check()` and `ProductFailures::counts()`) and links back to AI shopping health. A covered product without rows was not tested, by the scan's product limit. The stored report's product counts are read from these rows, the total from the `checked` rows, so a product fixed, added or removed since the scan counts now. The example products per check can be out of date; the count links to the filtered Products list. The scan stores the GTINs more than one product shares in the report (`shared_gtins`, not returned by the report readers, up to `ProductScan::SHARED_GTINS_LIMIT`), so checking one product on save or with the run ability doesn't read every published product. Past the limit, nothing is stored and a check of one product reads the catalog. The catalog read pages through published products by id and compares their GTINs in PHP, so it also works on SQLite (Studio, Playground); memory holds one product id per distinct GTIN. A GTIN shared since the scan, on the saved product or another, is flagged at the next scan. Core refuses an exact duplicate on save, so this is one that differs only by separators or leading zeros, a barcode plugin's field, or a direct meta write.

## What the store declares to agents

`DeclaredToAgents` lists protocols and files as found or not found, for information. Each has a path or signal from its spec, and a JSON document has to have the fields its spec requires. Its results go into the report's `declared` and never count as a problem. It lists only what the scan reads, so nothing is "not checked" on every store. Sales readiness lists only the items found, and has no declared card when none is.

Markdown is asked for on the product page, or the home page without a product: with `Accept: text/markdown`. An HTML answer doesn't count. A copy at the page's `.md` address isn't requested: each declared item reads a response the scan already loads. `Vary: Accept` isn't listed: hosts and CDNs set it, and the store's request to itself skips them.

## Report format

`AgentReadiness::get_report()` returns:

```php
array(
	'generated_at' => '2026-10-28T12:00:00+00:00',
	'products'            => 120,  // Published simple and variable products checked.
	'hidden_from_catalog' => 4,    // Not checked: catalog visibility "Hidden", the merchant's choice.
	'unsupported_types'   => 6,    // Not checked: grouped, external, subscription, bundle and other types agents can find but can't add to a cart yet.
	'store_checks' => array(
		// blocks: 'listing' (every product on every channel), 'discovery' (harder to find and read), 'ucp' (the catalog for UCP agents) or 'checkout' (agent orders).
		// ok: true, false, or null. Null means the page could not be loaded, or a product field check found no Product JSON-LD (the settings page hides that).
		array( 'id' => 'launched', 'ok' => true, 'blocks' => 'listing', 'level' => 'required', 'name' => '…', 'label' => '…', 'why' => '…', 'fix' => '…', 'fix_url' => '…' ),
	),
	// What the store declares to agents, for information: found is true, false, or null when it couldn't be checked.
	'declared' => array(
		array( 'id' => 'security-txt', 'name' => '…', 'found' => false ),
	),
	'channels'     => array(
		'chatgpt' => array(
			'name'         => 'ChatGPT',
			'spec'         => 'OpenAI product feed spec',
			'url'          => 'https://…',
			'listable'     => 100,  // products - not_listable.
			'not_listable' => 20,
			'with_gaps'    => 60,
			'complete'     => 40,
		),
	),
	'checks'       => array(
		array(
			'id'          => 'missing_brand',
			'label'       => 'Products with no brand',
			'why'         => '…',
			'fix'         => '…',
			'channels'    => array( 'chatgpt' => array( 'field' => 'brand', 'effect' => 'not_listable' ) ),
			'count'       => 20,
			'product_ids' => array( 12, 34 ), // Up to 10, in the order they were checked.
			'fix_url'     => 'https://example.com/wp-admin/edit.php?post_type=product',
		),
	),
	'truncated'    => false, // True when the scan stopped at 5,000 products.
	'bestsellers_first' => false, // On a truncated scan: true when bestsellers led the list.
	'bestsellers_count' => 0, // How many of the checked products are those bestsellers. The limit, when they fill it.
)
```

## One product

`AgentReadiness::check_product( $product )` judges one product as the scan does: each failing check with its field and effect per channel for that product (after per-product exceptions such as a partly priced variable product), and the product's status per channel (`not_listable`, `with_gaps`, `complete`). It returns null for products the scan leaves out, and judges a variation by its parent. Extensions that rank or fix products one at a time use it, since the stored report keeps only counts and up to 10 example ids per check.

## Rules file

Channel specs change faster than WooCommerce releases, so each background scan first fetches a published rules file (`RemoteRules`). Only a GET of the file is made; the request's user agent includes the site URL, as other WooCommerce.com polls do. The `woocommerce_agent_readiness_rules_url` filter changes the URL; an empty URL turns the fetch off. With marketplace suggestions turned off (`woocommerce_show_marketplace_suggestions` set to `no`), the WooCommerce.com file isn't fetched, as for the other WooCommerce.com polls; a URL set by the filter is still fetched. With the fetch turned off either way, the next scan removes a copy stored earlier and the bundled checks run, so the store gets the checks of its WooCommerce version instead of a file that can no longer update. With no stored file the bundled checks run; a failed fetch keeps the last good copy.

The file has a `version` (the date of its last change, `Y-m-d`), a `checks` object and an optional `store_checks` object. `store_checks` changes store checks by id: `"required": true` or `false` sets whether a setup step or output check is shown as Required (badge, Fix first, Setup checklist), and `"off": true` stops it running and leaves it out of the report. An id it leaves out keeps its bundled behaviour (`StoreConditions::SHOWN_REQUIRED`). Shown as Required still doesn't keep AI shopping from being turned on; only `launched`, `https` and `ucp_discovery` do, and those are always Required and can't be turned off. The ids in `checks` are the checks that run, and each one has to match a check shipped in code. An id the file leaves out does not run. An id code does not know, or an unknown channel, is dropped. A check whose entry has a known channel with a missing field, an effect other than `not_listable` or `gaps`, or a bad `effect_from` runs with its bundled channels, so a typo never turns a check off. With no stored file, or a file that names nothing this code can run, the bundled checks run. A failed or malformed fetch keeps the last good copy (option `woocommerce_agent_readiness_remote_rules`).

Per check, `channels` maps a channel id to the feed field and the effect, the same shape as the `woocommerce_agent_readiness_rules` filter. A channel entry may carry `effect_from` (`{ "2027-01-31": "not_listable" }`) for a spec change announced ahead. The filter runs last, so it can still drop a check or put a bundled one back. The file cannot add a check the code has never seen: that still needs a class.

`rules.json` in this directory is the file to publish. It lists every check the code has today, and its `store_checks` repeat the bundled levels (the Required setup steps, and `pages_public` as not Required), so the first publish changes nothing. Removing an id there turns that check off without a WooCommerce release. It will be served from `https://woocommerce.com/wp-json/wccom/agent-readiness/1.0/rules.json`, the same host as the payment gateway suggestions (`wccom-plugins` on WooCommerce.com).

## Background scan and REST

"Check your store" on WooCommerce > Sales readiness, or `POST wc/v3/agent-readiness/scan`, queues the scan in Action Scheduler (`ScheduledScan`). On a store that was never checked, opening AI shopping health or Settings > AI tools queues the first scan without a click (`ScheduledScan::queue_first()`, called from `ReadinessCheckPage::view()`, so `GET wc/v3/agent-readiness/view` does too). The page shows it running, with a line on how long a check can take (before the first results, where they will show; once results exist, to reload the page for the new ones, because polling stops after ten minutes), and before the first results a banner and a card on what the check looks at. With no results and nothing running, the page says the check didn't start and offers Check your store. This happens once per store (the `woocommerce_agent_readiness_first_scan` option), so a first scan that gives up without a report isn't queued again on every visit; Check your store still runs one. A newly queued scan requested by a merchant logged in to wp-admin starts Action Scheduler's async queue runner right away (`maybe_dispatch()`), so it doesn't wait up to a minute for WP-Cron or the next admin page load. It takes Action Scheduler's 60-second `async-request-runner` lock when that lock is free, so two requests don't each send a loopback. A lock left by an idle admin page, which sets it before checking for due actions, does not block the scan. A queue already at its batch limit is not sent another loopback. A scan already waiting doesn't send another loopback request. A scan requested without a login cookie (application passwords, OAuth, WP-CLI, cron) still waits for WP-Cron: the loopback request's nonce is checked against the request's cookies. The report is stored in the `woocommerce_agent_readiness_report` option (not autoloaded). When daily checks are on, each run schedules the next one for the coming night before scanning (`ScheduledScan::next_daily_run()`: a minute between 1:00 and 5:00 on the store's clock, fixed per store by its address), so a failed scan doesn't stop the daily refresh and a run that starts late doesn't move the next one. A slot less than 6 hours away is left for the night after. "Automatically run checks daily" on the page (`POST wc/v3/agent-readiness/daily-checks`, option `woocommerce_agent_readiness_daily_scan`) turns the daily run off: its action is removed, runs schedule no next one, and checks only run on request. Cancelling the scheduled actions under Tools > Scheduled Actions stops the chain until the next manual check. If a queued scan still hasn't started 10 minutes after it was due and no other scheduled action has finished, failed or started in that time (Action Scheduler isn't running), the Sales readiness page says so and the scan stays queued. The scan never runs in a page or REST request.

A scan runs as a chain of actions (`NEXT_HOOK`, with the scan's id), so no action tests more than one batch of products. The first lists the products to test, newest change first (on a catalog over 5,000 products with sales to rank by, best sellers of the last 90 days first, skipping any the scan does not check and reading the next sellers until the limit is filled or the sales run out, then newest change), and stores that list with the totals in the `woocommerce_agent_readiness_scan` option (not autoloaded). Starting reads the store's 90-day totals once (`ProductSales::last_days()`). When those totals say the scan can rank, it then reads the best seller ids, summed in SQL and limited to published products, so memory doesn't grow with the number of products sold. A page of sellers the scan cannot check is followed by the next page, up to ten pages. Each later batch reads only its own products' sales, so the whole store's sales map is never loaded. Each action tests the next batch of 200, saves the totals and queues the next; the last builds the report, with the store output checks, and stores it. Before testing, an action queues a retry RETRY_AFTER (10 minutes) later, which it removes when it finishes, so a batch that ends early, as on a timeout, is tried again from the last finished batch. After MAX_ATTEMPTS (3) tries of the same batch, the scan stops and the last report stays. Giving up, cancelling, or replacing a scan removes failure rows it wrote for products the last report never covered, so the Products list stays aligned with that report. A new request (or the daily run) replaces a scan in progress and starts over; the replaced scan's actions change nothing. `refresh_report()` runs the same steps in one request.

On a store with 11,000 products, a scan (stopping at 5,000) took about 4 seconds and 144 MB. A product saved since the scan is already reflected in the counts, as described under Failures per product.

`GET wc/v3/agent-readiness` returns `{ "report": <report or null>, "scan_pending": <bool>, "scan_stalled": <bool> }` from `AgentReadiness::get_served_report()`, so `store_checks` are read now; `scan_stalled` is true while a queued scan waits on a stalled Action Scheduler. `GET wc/v3/agent-readiness/view` returns what the Sales readiness page and the AI tools Overview show (`ReadinessCheckPage::view()`): text, badges and links only, so the React views render it without knowing the checks. While a scan runs, its `run.message` says which of two steps it is on: the products, with how many of the scan's list are tested (`AgentReadiness::scan_progress()`, read from the scan option), then the store pages, which the last action checks before it stores the report. `GET wc/v3/agent-readiness/support-report` returns `{ "filename", "text" }`: the text file "Download your results" saves from the Need help? line (`SupportReport`), with the site, versions, every setup step and store check with its status, the AI shopping state, and product check counts with their example products. Like the System Status Report, its labels are in English and it marks checks ✔ or ❌. It reads the stored report and runs no check, and holds no customer or order data and no keys. All these routes need `manage_woocommerce`.

The same shape is meant for every consumer: WooCommerce > Sales readiness and AI shopping, an outside scan of a store, and extensions that rank the findings by sales or offer fixes. Check and channel ids are stable keys.

The scan walks published simple and variable products not set to Hidden in batches of 200, most recently modified first (best sellers first on a catalog over 5,000 products, see above), primes meta, terms, images and variations per batch, and stops at 5,000 products. The list of products is read once when the scan starts, so a product changed while it runs neither moves nor gets tested twice; a product saved meanwhile stores its own results, as described under Failures per product.

## Abilities

`AbilitiesLoader` registers these abilities in the WordPress Abilities API with the `Ability` class, which converts their input to the schema types. Each definition class in this directory owns its arguments. They show in REST and to MCP clients, for users with `manage_woocommerce`:

- `woocommerce/get-agent-readiness` and `GET wc/v3/agent-readiness` both return `{ report, scan_pending, scan_stalled }` from `AgentReadiness::get_served_report()`: settings changed since the scan show their current state, and store output checks come from the stored report. The abilities leave out every field that would be null, as Core abilities do: `report` before the first scan, `ok` on a check that couldn't run, `sales_share` and `sales` without sales to compare, and `report_generated_at`.
- `woocommerce/run-agent-readiness-check` with `product_id` checks that product now (`check_product()`) and returns its failing checks with label and fix, and its status per channel. Without one it queues the background scan, like `POST wc/v3/agent-readiness/scan`, and returns `scan_pending`, `scan_stalled` and `report_generated_at`, so the agent knows when to read the report again, or that it won't change until scheduled actions run.

## AI tools and Sales readiness

WooCommerce > Settings > AI tools (`AgenticCommerceSettings`, `AgenticCommerceSettingsPage`) and WooCommerce > Sales readiness (`ReadinessCheckPage`, a WooCommerce Admin page at `admin.php?page=wc-admin&path=/sales-readiness`, between Reports and Settings in the menu) show in the admin. They follow the WOOPRD-3796 and WOOPRD-3947 designs. Both are React views on `@wordpress/ui` in `client/admin/client/sales-readiness/`, fed by `GET wc/v3/agent-readiness/view`; every string, badge and ranking is built in `ReadinessCheckPage::view()`, where the tests are. AI tools opens on the Overview, a React root mounted by the `settings-embed` script, with two cards. The AI shopping card has the Status badge, whether AI assistants can shop the store and how many setup steps are left, and a button that opens AI shopping (`&section=shopping`): Continue setup while a required step is left, otherwise View settings. Before the UCP setting is first saved, the card says what AI shopping does and offers Set up AI shopping instead; once UCP is turned off, it says AI shopping is off. The Sales readiness card has Fix first (no card when nothing fails; Check your store before the first scan) and View all checks, which opens the page. AI shopping (`&section=shopping`) is a React view too (`client/admin/client/sales-readiness/ai-shopping.tsx`, mounted by `settings-embed`): an `@wordpress/admin-ui` Page with a breadcrumb back to AI tools and Save in its header, then `@wordpress/dataviews` DataForm cards. `AgenticCommerceSettingsPage` builds everything it shows (steps with their button labels and links, counts, the policy pages, the connection URL, coming soon) and prints it as JSON on the root, so the page draws without a request. Save posts the WooCommerce settings form around the page: the policy fields are hidden inputs named after their options, so they save and validate through the settings fields as before. The page warns before leaving with unsaved fields. The AI tools tab and Sales readiness have no admin footer (`AgenticCommerceSettings::handle_admin_footer()`). The wording of setup steps that AI shopping and Sales readiness share is in the `ReadinessMarkup` trait.

AI shopping has one card per part:

- The UCP switch, first, with Learn how it works. It saves on its own through `POST wc/v3/agent-readiness/ucp` (`{ "enabled": true }`). A failing required check keeps it from being turned on, and that POST answers 409; turning it off still works. Turning it on writes the discovery file under Plain permalinks and checks again, so a failed write leaves it on with `needs_attention` and `ucp_discovery` failing. After it changes, a snackbar says "AI assistants can now shop your store." or "AI assistants can no longer shop your store.", except when it turns on with `needs_attention`: then the page shows Needs attention and the step to fix. The page reloads after it changes and shows the snackbar, unless a policy field has unsaved changes; then the snackbar shows at once and it asks to save them. In coming soon mode the card has a warning notice that agents can't shop the store yet, with Change store visibility.
- Product visibility: Visible, Hidden and Not supported, counted when the page loads (`ProductScan::catalog_counts()`), so they match the lists they link to after products change; the report keeps the counts from the last check. Each links to the Products list filtered to those products (`ProductScan::count_query()`, the query the scan counts with). Hidden and Not supported have an info button that opens a popover saying what they mean.
- Setup checklist: a badge with how many steps are left (the required ones while any is left, as the summary line counts them, then the optional ones), then the store conditions from `StoreConditions`, the same list the readiness report shows. Open conditions are one list, failing `required` ones first (coming soon mode, HTTPS and the UCP address), marked Required; failing `recommended` ones, such as a missing privacy, terms, refund and returns, or shipping policy page (policy pages are not required by the UCP spec), follow. The card says how many required steps are left to fix, or how many steps are left when none is required. Each step says why it matters and links to where to fix it; a chosen policy page that isn't published links to its editor, and a store page chosen as one asks for another page. Each open step's button says where it goes (View Site Health, Choose page, Edit page and so on). Passing conditions fold behind "Show N completed steps", with the same title and why line. Both lists, and the setup steps in Fix first, go by importance (`ReadinessCheckPage::SETUP_ORDER`): what blocks AI shopping (live, HTTPS, readable permalinks), then payments, the privacy, terms and refund pages, search engine indexing and order emails, then guest checkout and the shipping policy page.
- Store policy pages. Refund and returns, privacy and terms are the existing options, so they stay in sync with Advanced > Page setup and Settings > Privacy; shipping policy, FAQ and warranty are new. They are for the policy links a UCP checkout can carry (`links`); the UCP endpoints don't send them yet. The dropdowns list published pages other than the cart, checkout, shop and My account pages, and saving leaves a stored page in place even when it's a draft or one of those store pages, which then fails its check. A link from the checklist opens the page on its field, focused.
- The connection URL AI assistants start from (`/.well-known/ucp`), read only, with Copy and a link to test it in UCP Playground.

Sales readiness opens with when the last check ran and Check again ("Check your store" before the first), then Fix first, then a card per question. It shows the setup steps from `StoreConditions` (UCP aside, as the switch) under the question each answers, a failing required one marked Required, and the store output checks from the stored report, since they only run in the scan. Each check names the question it answers in `group` (`access`, `find`, `understand` or `buy`), and each question's card has a badge: how many issues, All passed, Couldn't check when nothing failed but a check tried to run and couldn't, or Not checked yet while the checks wait for the merchant: in coming soon mode, after a check that ran while coming soon once the store is live, with no products or none that can be checked, or with nothing to check, such as Store access while AI shopping is off. A failing check has a Required badge when it is required, and no badge otherwise. A failing setup step shows in both places: in the Setup checklist and Fix first, and as a row in its question's card, which counts it in its issues. Failing and unchecked rows come first, then passed ones; each card shows the first two and folds the rest behind "Show N more checks", with "Hide" below the opened list. Checks waiting on a later update (`pending`) aren't shown. Output checks are never required, so they don't affect the switch or Status. A failing row is named by its failing title (`label`), then what it affects ("Affects: how AI assistants summarize your store", by check, or from `blocks`), why it matters, what to do and a link. The product checks are their own question, before "Buying through AI assistants". The last card, "What does your store share with AI assistants?", has no badge: it says how many declared items were found ("Found 4 of 33"), with every item behind a fold.

The product checks, under "Listings in AI shopping apps", show how many products each channel can list ("2 of 15 can be listed"), then each failing product check, titled with what to do and its count ("Add a brand to 13 products"), why it matters, and "View N products", which opens the Products list filtered to them. With up to three failing products the title names them ("Add a brand to Blue hoodie and Red cap") when their failures are stored; one product without them is "a product", and more than three are counted. The copy is in `ReadinessCopy`. Product image alt text isn't listed there, since the `images_have_alt` store check covers it.

Fix first, a card of its own, lists the required setup steps that fail, then the top three other issues. When it holds only setup steps, its first line counts them as the Setup checklist does, and it has no ranking line or link. Required setup steps include the ones shown as Required (`StoreConditions::SHOWN_REQUIRED`, or `store_checks` in the rules file): `search_visible`, `payment_method`, `order_emails`, `privacy_page`, `terms_page` and `refund_returns_page`. Guest checkout is optional. Of the scanned checks, a failing `ucp_profile` or `ucp_checkout` is Required with UCP on, and so is one that keeps AI assistants off the store's pages, except `pages_public`: a store whose pages all need a login, such as a members-only store, chose that and can still be ready for AI assistants that sign in. It is Recommended: it shows in Store access without a badge and in Fix first under Needed to list products, and doesn't count toward the required steps or keep AI shopping from being turned on. A failing `ucp_endpoints_live` has no badge, like any failing check that isn't Required, and stays out of Fix first, since it can fail now and then with nothing changed on the store. While AI shopping is off, Store access notes that some checks only run when it is on; when the card has no other check to show, it says what turning AI shopping on checks instead, with a Turn on AI shopping button. A question card's badge counts its issues, says All passed, Couldn't check when nothing failed but a check tried to run and couldn't, or Not checked yet while the checks wait for the merchant (the row says why). Issues are ranked by what they stop, then by sales: store checks that block `listing` (such as structured data) and product checks that keep products off a channel (`not_listable`), then product checks that only make products harder to find. Within each, the larger share of sales on the affected products comes first, then the larger product count, then page order. Missing barcode numbers (`missing_gtin`) rank after every other issue when more than half of the check's example products (the up to 10 the report lists, still failing) have the store's name as their brand (`ProductFields::is_store_brand()`: case, extra spaces and HTML entities don't matter; a product with several brands doesn't match). A store that makes its own goods needs no barcode numbers for them, so the row still shows on its card and in Fix first when nothing else is left, but doesn't push out other fixes. Its fix line says barcode numbers are optional for products the store makes and links GS1, and the brand fix says to use the store name as the brand. Without sales to compare, a product check's count is multiplied by the AI apps it affects, so 3 products kept out of 3 apps come before 5 products kept out of 1. Store checks with no sales link, such as a missing meta description, stay out of Fix first. `ProductSales` reads each product's net sales over the last 90 days from the Analytics lookup tables (`wc_order_product_lookup` joined with `wc_order_stats`), with the order statuses Analytics excludes left out and variations counted toward their parent and on their own. The scan adds up the sales of each check's failing products. A check a variable product fails through some of its variations (a missing price or GTIN, a missing variation image, or an option set to "any") adds only those variations' sales. An invalid GTIN, a GTIN shared with another product, and an image under 500 pixels still count the whole product's sales, which only changes the rank. The report stores each check's `sales_share` (0 to 1) and `sales` (`days`, `orders`, `imported`). While Analytics is off, `sales` is null. With fewer than `ProductSales::MIN_ORDERS` (20) orders in the period, too few to rank by, shares are null. They are null too while a store with at least 20 orders has under 90% of them in Analytics (`imported` false), as when past orders were never imported. Orders in several currencies are summed without conversion, as Analytics does. In both cases Fix first ranks by product count and AI apps, and says why. It says to start with the fixes that affect the most sales, over the period the figures cover, only when an issue on the card sold something; otherwise it says it ranks by product count. A share is rounded to 4 places and any sales keep at least 0.0001, so small sales never read as "No sales". A share is not shown once a check's count changes after the scan, since it was measured on the products failing then, but Fix first still ranks the check by it (`ranked_share`), so fixing one product doesn't move the issue down. Under headings for what each group stops (Required for AI shopping, Needed to list products, Helps shoppers find products), a product issue is badged by its share of sales ("38% of sales"); its line starts with the share, the first saying over which period ("38% of your sales in the last 90 days."); products that sold nothing in the period say "No sales" instead of 0%.

Tracks event: `agentic_commerce_ucp_toggled` (`enabled`), sent only when the store allows tracking.

### Tracking

The React views send Tracks events through `@woocommerce/tracks` (`client/admin/client/sales-readiness/tracks.ts`), so they get the `wcadmin_` prefix and are sent only when the store allows usage tracking. `surface` is `page` (AI shopping health), `overview` (AI tools) or `shopping` (AI shopping). Check ids are the report's ids (`refund_policy`, `image`, `llms_txt`), never translated titles; `ReadinessCheckPage::view()` adds an `id` to every row and Fix first item for this. wc-admin's own `wcadmin_page_view` already counts visits to the page.

| Event | When | Properties |
| --- | --- | --- |
| `wcadmin_sales_readiness_viewed` | The view first loads, once per visit | `surface`, `checked`, `pending`, `fix_first_count`, `open_count`, `required_count`, `unknown_count`, `pass_count` (a check shown in two cards counts once) |
| `wcadmin_sales_readiness_run_check_clicked` | Run checks or Check again | `surface`, `first_check` |
| `wcadmin_sales_readiness_link_clicked` | A fix link or another link or button on these pages | `surface`, `area`: `fix_first`, `section`, `view_all`, `shopping` (Manage), `agent_connect` (Connect to WordPress.com), `setup` (a Setup checklist step), `coming_soon` (Change site visibility), `connection_url_copy`, `connection_url_test`, `product_visibility` (with `count_id`), `learn_more` (next to the AI shopping switch) or `support_download`. Fixes and setup steps add `check_id`, plus `position` in Fix first, `section` and `state` in a section card, or `state` in the Setup checklist |
| `wcadmin_sales_readiness_agent_connect_viewed` | The Connect to WordPress.com card shows on the Overview, once per visit | `surface`, `connected`, `result` (`connected` or `error` when the merchant comes back from a connection attempt, otherwise `none`) |
| `wcadmin_sales_readiness_fold_toggle` | Show N passed checks or Hide passed checks | `surface`, `section` (a section id, or `declared`), `open` |
| `wcadmin_sales_readiness_error` | The view can't load, or a check can't start | `surface`, `action` (`load` or `run`) |
| `wcadmin_agentic_commerce_ucp_toggled` | The AI shopping switch saves (sent from PHP, `UcpSwitch`) | `enabled` (`yes` or `no`) |

## Usage tracking

The weekly WC Tracker snapshot (sent only by stores that allow usage tracking) has an `agent_readiness` block, from `Telemetry`:

- `feature_enabled`: always `yes`. Kept from when the feature had a flag, so readers of the snapshot keep working.
- `last_scan`: the day the stored report was built (`Y-m-d`), or empty before the first scan.
- `truncated`: `yes` when the last scan stopped at the product limit, otherwise `no` (including before the first scan). On a truncated scan, product check statuses cover only the products that were checked.
- `store_checks`: each store check id with `pass`, `problem` or `unknown` (couldn't check, or still waiting for a result). Setup steps are read when the snapshot is built, so they are there before the first scan too; output checks come from the stored report.
- `product_checks`: each product check id with `problem` when any product fails it, otherwise `pass`.
- `ucp_search`: running counts of the catalog search check (`ucp_endpoints_live`) since `since` (`Y-m-d`, the first counted check): `checks` run, `first_try_failed`, `failed` after the retry, `no_answer` (a 5xx or no answer, shown as couldn't check), `last_seen` / `last_seen_on` (status and content type of the last answer that didn't pass, such as `403 text/html`, and the day), and `last_recovered` / `last_recovered_on` (what the first try answered when the retry got past it, and the day). `first_try_failed` includes `failed` and `no_answer`; the retry recovered `first_try_failed - failed - no_answer`. Only checks that sent the request count, so not in coming soon mode. A scan that runs the check again before the report is stored (a failed write, or an action that dies and is retried) can count more than once. Totals only grow; compare two snapshots for a week's numbers.

Check ids, statuses and the catalog search counts only: no URLs, product names or product ids.

## Updating rules

The per-channel field and effect live in each check's `channels()`, and that is what runs until a rules file is stored. After that, `rules.json` is the list. The `woocommerce_agent_readiness_rules` filter still runs last; unknown channels and effects in what it returns are dropped.

## Product feeds

`AgentReadiness::get_failing_check_ids( $product )` returns the ids of the checks a product fails, so a feed integration can reuse them. It judges a variation by its parent, as the scan counts it, and returns an empty list for products the scan leaves out.

Core's UCP catalog mapper (`src/Internal/ProductFeed/Mapping/UcpProductMapper.php`) sends each product's or variation's own valid GTIN as a barcode, so `missing_gtin` fails a variable product when any published variation has no GTIN of its own. UCP has no brand field, so `missing_brand` applies to the other channels, not UCP.

## Trying it

Open WooCommerce > Sales readiness and select "Check your store". AI shopping is under WooCommerce > Settings > AI tools.
