# WooCommerce Analytics

## Overview

Enhanced analytics package for WooCommerce stores with comprehensive frontend tracking for Automattic based projects.

### Key Features

-   **Comprehensive Event Tracking**: 25+ predefined events covering e-commerce, navigation, and user interactions
-   **Session Management**: Intelligent session tracking and user engagement metrics
-   **Proxy Tracking**: Optional proxy-based tracking for enhanced privacy and performance

## Installation & Setup

### WordPress Plugin Integration

```php
// Add to your plugin
use Automattic\Woocommerce_Analytics;

add_action(
 'after_setup_theme',
 function() {
  Woocommerce_Analytics::init();
 }
);

```

#### Initialization

The package only starts tracking when:

-   WooCommerce 7.5 or higher is active and installed
-   Jetpack is connected (Phase 1 requirement — will be decoupled in Phase 2)
-   In site page context (not admin, ajax, xmlrpc, login, feed, cli, etc.)

### Requirements

-   WordPress 6.1+
-   WooCommerce 7.5+
-   PHP 7.4+

### Package Installation

This package lives in the WooCommerce monorepo at `packages/php/woocommerce-analytics/`.
It is included as a Composer dependency of the WooCommerce plugin — no separate installation is needed.

For standalone use outside the monorepo, add to your `composer.json`:

```bash
composer require automattic/woocommerce-analytics
```

## Configuration

### Feature Flags

Enable advanced features using WordPress filters:

#### ClickHouse Tracking

```php
// Enable ClickHouse event tracking
add_filter( 'woocommerce_analytics_clickhouse_enabled', '__return_true' );
```

#### Proxy Tracking (Experimental)

```php
// Enable proxy tracking for enhanced privacy and performance
add_filter( 'woocommerce_analytics_experimental_proxy_tracking_enabled', '__return_true' );
```

This registers the unauthenticated `POST /wp-json/woocommerce-analytics/v1/track`
endpoint. Sites that have never enabled proxy tracking do not get it. After it
has been enabled, the route returns `403 proxy_tracking_disabled` while the
filter is `false`, so cached pages fail visibly instead of receiving a `404`.
Below WooCommerce 7.5 the package does not start, so the route is not
registered and returns a `404`.

Events arriving through it are untrusted. Server-derived properties replace
client values; the reserved set is
`WC_Analytics_Tracking::get_reserved_property_names()`. `_lg`, `_dl`, and
`_dr` are client values because they describe the page, not the `/track` request.

Input is limited. Long values are truncated with `…`, and the payload budget
keeps the cheapest properties first. The same value limit applies to
request-derived values and the session cookie.

| Limit                     | Value |
| ------------------------- | ----- |
| Events per request        | 50    |
| Properties per event      | 50    |
| Members per array value   | 50    |
| Characters per value      | 1000  |
| Characters per name       | 100   |
| Encoded payload per event | 4096  |
| Pixel URL bytes           | 8192  |

Invalid event names and oversized pixel URLs return an error. Events beyond the
batch limit are ignored.

Three options carry this state, because the speed module runs before plugins
register filters and cannot read them:

-   `woocommerce_analytics_proxy_tracking_ever_enabled` is sticky and decides
    whether the route is registered at all. Nothing in the package clears it:
    `Woocommerce_Analytics::reset_proxy_tracking_state()` is the only way, and it
    has no caller, so a host that wants the endpoint gone has to call it from its
    own deactivation or uninstall routine once the cached pages have expired.
-   `woocommerce_analytics_proxy_tracking_enabled` mirrors proxy tracking at each
    `init` for the speed module (see "Server-Side Optimizations"). Only an explicit
    `yes` lets it serve; otherwise it falls through to the REST route rather than
    answering itself, so the `403` always comes from one place.
-   `woocommerce_analytics_speed_module_event_props` holds the scalar properties
    that `jetpack_woocommerce_analytics_event_props` callbacks added at the last
    hourly cron run, for the speed module to replay. It is deleted once proxy
    tracking is off.

**The filter must resolve to the same value for every request on a site, and must
be registered before `init` priority 20.** A value that varies by cohort,
percentage or geo makes cached pages disagree with what `/track` decides, and flips
the option the speed module reads on alternate runs. A callback added
after `init` priority 20 is never seen: the route is registered from the option,
not from the filter, and the option is written there.

## Privacy & Consent Management

### WP Consent API Integration

The package integrates with [WP Consent API](https://wordpress.org/plugins/wp-consent-api/) to ensure GDPR and privacy regulation compliance. Tracking only occurs when users have granted consent for statistics collection.

With WP Consent API active, `stats.wp.com/s-*.js`, which sets the `tk_*` referrer cookies, prints as `type="text/plain"` and only runs after statistics consent. Dequeuing or filtering its `woocommerce-analytics` script handle works as before.

Withdrawing statistics consent expires the `tk_*` cookies and the `woocommerceanalytics_pages` cookie on the page and drops events not yet sent. A page loaded with statistics consent denied expires any of these cookies left from an earlier visit, right away when the denial is stored in the statistics consent cookie, even if the WP Consent API script is delayed.

If an optimization plugin delays the WP Consent API script, for example until the visitor interacts with the page, nothing is tracked until that script loads and reports statistics consent, and a visit where it never loads is not tracked. This applies when a consent plugin sets a consent type through `wp_get_consent_type` or sets it later in the browser through `wp_consent_api_waitfor_consent_hook`. Both are read into the cacheable page, so they must resolve to the same value for every request. A consent plugin that sets `window.wp_consent_type` only in JavaScript, without either filter, is not detected, and tracking starts before the delayed script loads. Without a consent type, tracking also starts before the delayed script loads, unless the shopper's statistics consent cookie stores a deny.

When WP Consent API is not active, the package defaults to allowing all tracking to maintain backward compatibility.

### Found-From Pages

Only stores with ClickHouse enabled (`woocommerce_analytics_clickhouse_enabled`) record found-from pages, since only the ClickHouse events use them. Adding a product to the cart stores on the cart item the name of the page it was found on:

-   On the product's own page, or a grouped product page that lists it: the page that led there. A grouped product page that is not published, or is password protected, counts as anywhere else, so the cart never reveals which products it lists.
-   Anywhere else, such as a product grid or another product's related products: the page the button was pressed on.

The first add wins: adding the same item again keeps its page.

Cart items that other code adds get a page too, from the same request. A product bundle's child items get the bundle's own page, `product:<bundle id>`, while the bundle gets the page that led to it. Items added by gift plugins or Order again get a page from the request that added them.

The page is part of the cart item, so it is part of the cart hash: when a shopper whose payment failed removes the cart's last line and adds the product back from another page, checkout starts a new order instead of resuming the pending one. Removing and re-adding any other line already does that.

The server finds that page by hashing the request's referrer the way the browser hashes its pages in the `woocommerceanalytics_pages` cookie (see Page Names). A request with no referrer, or from a page without analytics, stores no page, and the events send an empty one. The cookie keeps one entry per URL, so when the same product page is open in two tabs reached from different pages, an add from either tab credits the page that led to the tab loaded last. A store whose `Referrer-Policy` sends only the origin credits adds the way it fills `from_page`. Nothing is stored for shoppers without statistics consent, for bots, or for requests without the `tk_ai` cookie, as no add to cart or purchase events are recorded for them.

Nothing is stored on orders. Checkout sends the purchase events before it empties the cart, so each order line takes the page of the cart item for the same product and variation. When the cart holds that product and variation more than once with different pages, the purchase line sends an empty page. So does paying an order made from a cart that has since changed, such as an existing order paid later.

### Order References

Purchase events carry `order_id`, a random reference stored only in the order's `_wc_analytics_order_ref` meta. They also still carry the order number as `oi`; the order confirmation view event carries the WooCommerce order ID as `oi` and no `order_id`. Tools > Erase Personal Data and order anonymization remove the reference while a plugin that loads this package is active, even when the store no longer tracks. To resolve a reference, match it against the `Order_Reference::META_KEY` order meta. On WooCommerce 10.3 and older, an HPOS copy of the order made before the erasure can keep the reference, because syncing from posts storage there does not delete meta. A plugin that replaces `order_id` through `jetpack_woocommerce_analytics_event_props` must erase its own value, since erasing this meta does not unlink events that carry it.

### Page Names

To name the page before, and so the server can credit an add to the cart to the page it was made on, the browser keeps the last 10 pages in the `woocommerceanalytics_pages` cookie (about 300 bytes, two days). Each entry is a hash of the page's URL, its page name, and the name of the page that led to it; the URL itself is never stored. The cookie is kept under the store's path, so stores in other directories of the domain never receive it. A store under another one, such as one under a store at the domain root, receives both cookies and reads its own, which browsers send first. The hash includes the store's home URL as set in its settings, so stores never read each other's pages, and a language plugin's directory does not change it. When block pagination or filters change the URL without loading a page, the new URL is kept too, and a URL replaced in place is dropped. A URL on another path shows another page, so it is not kept, and events sent after moving to it carry no page names. It is written only with statistics consent, and removed when consent is withdrawn or denied. `from_page` is empty when the shopper came from a page without analytics. A page reached from itself, as through pagination or a product form posting back, gets the page that first led to it. A store whose `Referrer-Policy` sends only the origin (`origin` or `strict-origin`) gives every page its domain root as the referrer: at the root of its domain, `from_page` reads `front` once the shopper has visited the home page; installed in a subdirectory, it stays empty.

## Tracked Events

### Session Events

| Event Name           | Trigger                       | ClickHouse | Recording Method | Description                                                   |
| -------------------- | ----------------------------- | ---------- | ---------------- | ------------------------------------------------------------- |
| `session_started`    | Page load                     | ✓          | JS               | When user session begins                                      |
| `session_engagement` | Page load (returning session) | ✓          | JS               | When user visits site in existing session (engagement marker) |

### Navigation Events

| Event Name  | Trigger       | ClickHouse | Recording Method | Description                   |
| ----------- | ------------- | ---------- | ---------------- | ----------------------------- |
| `page_view` | Page load     | ✓          | JS               | General page view tracking    |
| `search`    | Search action | ✓          | PHP → JS Queue   | When site search is performed |

### Store Events

| Event Name                | Trigger             | ClickHouse | Recording Method | Description                                        |
| ------------------------- | ------------------- | ---------- | ---------------- | -------------------------------------------------- |
| `product_view`            | Single product page | ✓          | PHP → JS Queue   | When product page is viewed                        |
| `cart_view`               | Cart page           | ✓          | PHP → JS Queue   | When cart page is viewed                           |
| `add_to_cart`             | Add to cart action  | ✓          | PHP (Immediate)  | When products are added to cart                    |
| `remove_from_cart`        | Remove from cart    | ✓          | PHP (Immediate)  | When products are removed from cart                |
| `checkout_view`           | Checkout page       | ✓          | PHP → JS Queue   | When checkout page is viewed                       |
| `product_checkout`        | Checkout page       | ✓          | PHP → JS Queue   | When checkout page is viewed and cart is not empty |
| `product_purchase`        | Order placed        | ✓          | PHP (Immediate)  | When purchase is completed                         |
| `order_confirmation_view` | Thank you page      | ✓          | PHP → JS Queue   | When order confirmation page is viewed             |
| `post_account_creation`   | Account creation    | -          | PHP → JS Queue   | When new account is created during checkout        |

### Account Events

| Event Name                      | Trigger               | ClickHouse | Recording Method | Description                                    |
| ------------------------------- | --------------------- | ---------- | ---------------- | ---------------------------------------------- |
| `my_account_tab_click`          | Tab click             | -          | JS               | When account navigation log out tab is clicked |
| `my_account_page_view`          | Tab view              | -          | PHP → JS Queue   | When account tabs/pages are viewed             |
| `my_account_order_number_click` | Order number click    | -          | PHP → JS Queue   | When order number link is clicked              |
| `my_account_order_action_click` | Order action click    | -          | PHP → JS Queue   | When order action buttons are clicked          |
| `my_account_address_click`      | Address link click    | -          | PHP → JS Queue   | When address edit links are clicked            |
| `my_account_address_save`       | Address update        | -          | PHP (Immediate)  | When user saves address information            |
| `my_account_payment_add`        | Payment method page   | -          | PHP → JS Queue   | When add payment method page is viewed         |
| `my_account_payment_save`       | Payment method add    | -          | PHP (Immediate)  | When payment method is added                   |
| `my_account_payment_delete`     | Payment method delete | -          | PHP (Immediate)  | When payment method is deleted                 |
| `my_account_details_save`       | Profile update        | -          | PHP (Immediate)  | When account details are saved                 |

### Recording Methods Explained

The **Recording Method** column shows how each event is processed:

-   **`JS`** - Pure client-side events recorded directly by JavaScript without server involvement
-   **`PHP → JS Queue`** - Server-side events that are queued during page generation and passed to frontend for transmission
-   **`PHP (Immediate)`** - Server-side events sent immediately when triggered via WordPress hooks/actions

### Event Properties

Each event includes contextual data such as:

-   **Product Information**: ID, name, price, categories, SKU
-   **Cart Details**: Item quantities, totals, currency
-   **User Data**: Customer ID (when available and permitted)
-   **Session Information**: Session ID, engagement metrics
-   **Page Context**: URL, referrer
-   **Store Data**: Order number or ID (`oi`), payment method, shipping info
-   **Visitor ID Source**: `visitor_id_source` on every event the server sends, `tk_ai` when the visitor ID came from the cookie or `ip_hash` when it came from proxy tracking
-   **Cart Trigger**: `cart_trigger` on `add_to_cart` and `remove_from_cart` events the server sends, naming what changed the cart: `link` (a non-POST `?add-to-cart=` request, what crawlers follow; adds only), `form` (a POST), `ajax`, `store_api` or `other`. Shoppers also follow `link`s, for example when the store turns off AJAX add to cart buttons, so `link` alone does not mark a crawler
-   **Order Reference**: `order_id` on purchase events, a random number saved in the order's `_wc_analytics_order_ref` meta, not the WooCommerce order ID
-   **Found From**: `found_from` on add to cart and purchase events when ClickHouse is enabled, the name of the store page the product was found on, or empty when unknown. Only the server sets it
-   **Page Names**: with ClickHouse enabled, every event the browser sends carries `page`, the page it comes from, and `from_page`, the store page the shopper came from or empty. A page is named by what it shows, not its URL: `front`, `shop`, `search`, `product:<id>`, `post:<id>`, `term:<term_id>` or `other`, so its name survives a slug or permalink change and never holds personal data

## Architecture

### PHP Backend

-   **`Woocommerce_Analytics`** - Main initialization class
-   **`Universal`** - Core tracking logic and WooCommerce hooks
-   **`My_Account`** - Account-specific event tracking
-   **`WC_Analytics_Tracking`** - Event queuing and processing
-   **`Order_Reference`** - Random per-order reference on purchase events, and its privacy eraser
-   **`Page_Name`** - Names the current page for the `page` and `from_page` event properties
-   **`Found_From`** - Page a product was found on, kept on the cart item for the cart and purchase events
-   **`Features`** - Feature flag management

### Frontend

-   **`Analytics`** - Main client-side analytics class
-   **`SessionManager`** - Session tracking and management
-   **`ApiClient`** - REST API communication for proxy tracking
-   **Event Listeners** - Page-specific event handlers

### Data Flow

**PHP (Immediate)** events:

1. WooCommerce action/hook triggers PHP method
2. `WC_Analytics_Tracking::record_event()` called directly
3. Event sent immediately to Tracks and/or ClickHouse

**PHP → JS Queue** events:

1. WooCommerce action/hook triggers PHP method
2. Event queued via `enqueue_event()` method
3. Queue injected into page via `window.wcAnalytics.eventQueue`
4. Frontend JavaScript processes queue and sends to `_wca` tracking pixel if proxy tracking is disabled, otherwise sent to Proxy API endpoint

**JS** events:

1. Frontend JavaScript directly records events via `recordEvent()`
2. Events sent to `_wca` tracking pixel if proxy tracking is disabled, otherwise sent to Proxy API endpoint

### User Identification

The package uses a hierarchical approach to identify users for analytics:

**Anonymous User Identification (in order of preference):**

1. **`tk_ai` Cookie**: Primary method using Tracks anonymous identifier cookie. The client writes it for one year with `SameSite=Lax`, so a link from another site, such as an email, still sends it. A `tk_ai` it wrote earlier with `SameSite=Strict` is rewritten once with the same value, which restarts its one-year expiry. It is left as is when local storage cannot remember the rewrite, and when it is the session cookie WooCommerce sets in the admin (`woo:`), which links already send.
2. **IP-based ID** (when proxy tracking enabled, only for events the browser posts to the proxy): Generates visitor ID from:
    - Daily rotating salt (privacy-focused, changes daily)
    - Domain name
    - User IP address
    - User agent string
    - Creates SHA256 hash (16-char substring) for anonymous but consistent identification
3. Otherwise no visitor ID, and the event is skipped. Events the server fires itself (add to cart, purchase) always need the `tk_ai` cookie.

**Session Management:**

-   Session cookies (`woocommerceanalytics_session`) expire after 30 minutes without a page view
-   Used for tracking user journey within a session (separate from user identification)
-   Contains session ID, landing page, and engagement status, except a cookie the server writes, which has only the session ID. The landing page is the page name of the session's first page, never page titles, since store text in a cookie sent with every request can trip firewall rules such as the OWASP Core Rule Set
-   When a server-side event (such as a purchase) fires after the cookie expired, the server writes a cookie with only the session ID, which also expires after 30 minutes. The next page adopts that ID as a new session: it sets the landing page, sends `session_started` and restarts the 30 minutes
-   Like `tk_ai`, the cookie is `SameSite=Lax`, so a page loaded from a link on another site continues the session. On a form post from another site the browser leaves the cookie out, so the server does not write one there
-   When a consent plugin sets the consent type in the browser, the server writes that cookie only after the shopper allowed statistics, since PHP cannot tell whether consent was given

## Development

This package is part of the [WooCommerce monorepo](https://github.com/woocommerce/woocommerce).

```bash
# From the monorepo root
pnpm --filter=@automattic/woocommerce-analytics run build
pnpm --filter=@automattic/woocommerce-analytics run typecheck

# Or from within packages/php/woocommerce-analytics/
pnpm run build
pnpm run watch
```

See [package.json](./package.json) for all available commands.

## Advanced Topics

### Proxy Tracking

When proxy tracking is enabled:

-   Events are sent to a local WordPress REST API endpoint to improve event delivery reliability
-   Server-side event validation and processing

#### API Endpoint

-   **URL**: `/wp-json/woocommerce-analytics/v1/track`
-   **Method**: POST
-   **Permission**: No authentication required
-   **Content-Type**: `application/json`

#### Performance Optimizations

**Client-Side Batching Logic:**

-   Events queued until batch size (10 events) or debounce delay (1s) reached
-   Immediate flush on page unload (`beforeunload`, `pagehide` events)
-   Failed events automatically re-queued for retry

**Server-Side Optimizations:**

`Proxy_Speed_Module` answers proxy requests before regular plugins finish loading and exits, which significantly reduces their cost. Code on the site turns it on, such as WordPress.com's platform plugin or a VIP `client-mu-plugins` file, by calling `enable()` once a Jetpack autoloader that can find this package has loaded:

```php
if ( class_exists( \Automattic\Woocommerce_Analytics\Proxy_Speed_Module::class ) ) {
	\Automattic\Woocommerce_Analytics\Proxy_Speed_Module::enable();
}
```

Called from an MU-plugin, it serves on `muplugins_loaded`, when a `wp_consent_cookie_prefix` filter from any MU-plugin is already registered. Called from a plugin's main file, it serves at once, so it also sees that filter from the plugins that load before it, but not from those after. A call after `plugins_loaded` is refused with a `_doing_it_wrong()` notice.

The module serves only while proxy tracking was on at the last `init`, and otherwise leaves the request to the REST route. A request from a shopper whose statistics consent cookie stores a deny is left to the REST route too, which applies the consent check.

Plugin callbacks on `jetpack_woocommerce_analytics_event_props` have not registered when the module serves, so it adds the scalar properties they returned at the last hourly `woocommerce_analytics_record_speed_module_event_props` cron run, which has no user logged in and no cookies. A new or changed callback, or a value it returns, reaches these events after the next run that records, normally within the hour. A run where a callback throws or returns a non-array keeps the last record, and logs why. With `ALTERNATE_WP_CRON`, cron runs inside a visitor's request, so only a run from WP-CLI records. Whatever a callback returns for that run's empty event name is added to every one of these events, so a property meant only for some events, visitors or requests must be left out when the event name is empty. MU-plugin callbacks still run on each event and see its real name.

`woocommerce_analytics_auto_install_proxy_speed_module` is deprecated and has no effect.

### Debugging

Enable debug mode for detailed logging:

```javascript
// In browser console or add to page
localStorage.setItem( 'debug', 'wc-analytics:*' );
```

## Security

Need to report a security vulnerability? Go to [https://automattic.com/security/](https://automattic.com/security/) or directly to our security bug bounty site [https://hackerone.com/automattic](https://hackerone.com/automattic).

## License

woocommerce-analytics is licensed under [GNU General Public License v2 (or later)](./LICENSE.txt)
