<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\AgentReadiness;

use Automattic\WooCommerce\Enums\CatalogVisibility;
use Automattic\WooCommerce\Enums\ProductStatus;
use Automattic\WooCommerce\Enums\ProductType;
use Automattic\WooCommerce\Internal\ComingSoon\ComingSoonHelper;
use Automattic\WooCommerce\Internal\LlmsTxt\LlmsTxt;
use Automattic\WooCommerce\Internal\StructuredData\ShippingDestinations;
use Automattic\WooCommerce\StoreApi\Utilities\Ucp\Utils as UcpUtils;

defined( 'ABSPATH' ) || exit;

/**
 * Store checks that read what the store returns (robots.txt, sitemaps, page
 * markup), where a plugin can add or replace what core builds. They run only in
 * the background scan, and their results are kept in the stored report in the
 * same shape as StoreConditions.
 *
 * `ok` is true when any source provides the item, false when none does, and null
 * when the store could not load its own page (couldn't check). The product field
 * checks are also null when the page has no Product JSON-LD. These checks are
 * always recommended: a result that can be "couldn't check" never blocks UCP.
 *
 * @since 11.4.0
 */
class StoreOutputChecks {

	/**
	 * Option holding the running counts of catalog search checks, read by the tracker snapshot.
	 */
	public const SEARCH_COUNTS_OPTION = 'woocommerce_agent_readiness_ucp_search_counts';

	/**
	 * Coming soon mode helper.
	 *
	 * @var ComingSoonHelper
	 */
	private ComingSoonHelper $coming_soon_helper;

	/**
	 * Initialize dependencies.
	 *
	 * @internal
	 *
	 * @param ComingSoonHelper $coming_soon_helper Coming soon mode helper.
	 */
	final public function init( ComingSoonHelper $coming_soon_helper ): void {
		$this->coming_soon_helper = $coming_soon_helper;
	}

	/**
	 * The responses of one scan, shared by everything that reads the store during it.
	 */
	public function responses(): StoreResponses {
		return new StoreResponses( $this->coming_soon_helper->is_site_live() );
	}

	/**
	 * Run every check. Each URL is requested at most once.
	 *
	 * A likely conflict also names the address where it was seen. It doesn't name a plugin: any list of
	 * plugins goes stale, and several can change the same output.
	 *
	 * @return array<int, array{id:string,ok:bool|null,blocks:string,group:string,level:string,name:string,label:string,why:string,fix:string,fix_url:string,conflict:bool,pending:bool,no_product:bool,no_policy:bool,timed_out:bool,seen_at:string,source:string,product:int}>
	 */
	public function all(): array {
		return $this->all_for( $this->responses() );
	}

	/**
	 * Run every check against one scan's responses, so other checks can read the same pages.
	 *
	 * @since 11.4.0
	 *
	 * @param StoreResponses $responses Responses of the scan.
	 * @return array<int, array{id:string,ok:bool|null,blocks:string,group:string,level:string,name:string,label:string,why:string,fix:string,fix_url:string,conflict:bool,pending:bool,no_product:bool,no_policy:bool,timed_out:bool,seen_at:string,source:string,product:int}>
	 */
	public function all_for( StoreResponses $responses ): array {
		// The home page first: when it can't be reached, no other request is made.
		$responses->home_page();
		$results = array();
		$checks  = $this->checks();
		$first   = array_filter( $checks, static fn( array $check ): bool => in_array( $check['id'], self::RUN_FIRST, true ) );
		foreach ( $first + $checks as $position => $check ) {
			if ( StoreConditions::is_off( $check['id'] ) ) {
				continue;
			}
			// The UCP checkout check waits until this WooCommerce serves UCP checkout; it is reported as pending, not failed.
			$pending = 'ucp_checkout' === $check['id'] && ! StoreConditions::serves_ucp_checkout();
			$failed  = null;
			$responses->forget_timeout_read();
			try {
				$ok = $pending ? null : self::on_sample( $check['test'], $responses, $failed );
			} catch ( \Throwable $e ) {
				// Reported as couldn't check, so one broken check doesn't stop the scan.
				$ok = null;
				wc_get_logger()->warning(
					sprintf( 'Agent readiness check %s failed: %s', $check['id'], $e->getMessage() ),
					array( 'source' => 'agent-readiness' )
				);
			}
			// Read now: naming where a failure was seen reads pages again below.
			$timed_out = $responses->timeout_was_read();
			// Nothing to check when no sampled product has the detail, such as a barcode: not shown, rather than "couldn't check".
			$skipped  = null === $ok && isset( $check['applies'] ) && array() === array_filter( $responses->products(), $check['applies'] );
			$conflict = false === $ok && ! empty( $check['conflict'] );
			$source   = '';
			if ( 'ucp_profile_version' === $check['id'] && false === $ok ) {
				$source = self::served_version( $responses );
			}
			if ( 'llms_txt_present' === $check['id'] ) {
				$source = $this->llms_txt_source( $responses, $ok );
			}
			if ( 'open_graph_tags' === $check['id'] && false === $ok ) {
				// Which page lacks the tags picks the found line: home, product or both. A failing product page is named.
				$source = self::open_graph_missing( $responses );
				$failed = 'home' === $source ? null : $responses->product();
			}
			$seen_at = $conflict ? self::seen_at( (string) ( $check['seen_at'] ?? '' ), $responses ) : '';
			// A 5xx is couldn't check, not failed, and support still needs to see what the store answered and where.
			if ( 'ucp_endpoints_live' === $check['id'] && true !== $ok && ! $pending ) {
				$source  = self::search_seen( $responses );
				$seen_at = '' !== $source ? self::catalog_search_url( $responses ) : '';
			}
			if ( in_array( $check['id'], array( 'sitemap_lists_products', 'sitemap_lastmod' ), true ) && false === $ok && '' !== $this->sitemap_loop ) {
				// A redirect loop shows once, on the sitemap row: a sitemap no one can open has no dates to check.
				$skipped = 'sitemap_lastmod' === $check['id'];
				$ok      = $skipped ? null : $ok;
				$source  = 'redirect_loop';
				$seen_at = $this->sitemap_loop;
				if ( ! $skipped ) {
					$check = array_merge( $check, ReadinessCopy::sitemap_loop() );
				}
			}
			if ( 'llms_txt_links_resolve' === $check['id'] && false === $ok ) {
				// Where the file comes from picks the fix, and the broken link is named.
				$source  = $this->llms_txt_source( $responses, true );
				$seen_at = $this->broken_llms_link;
			}
			// Not checked rather than couldn't check: no privacy or refund and returns page is set and published.
			$no_policy            = 'policy_pages_linked' === $check['id'] && null === $ok && array() === self::policy_pages();
			$results[ $position ] = array(
				'id'         => $check['id'],
				'ok'         => $ok,
				'blocks'     => $check['blocks'],
				'group'      => $check['group'],
				'level'      => StoreConditions::LEVEL_RECOMMENDED,
				'name'       => $check['name'],
				'label'      => $check['label'],
				'why'        => $check['why'],
				'fix'        => ReadinessCopy::llms_txt_source( $source )['fix'] ?? $check['fix'],
				'fix_url'    => $check['fix_url'],
				'conflict'   => $conflict,
				'pending'    => $pending,
				'skipped'    => $skipped,
				// Not checked rather than couldn't check: the check reads a product page and there was no product to open.
				'no_product' => $this->take_no_product_page() && null === $ok,
				'no_policy'  => $no_policy,
				// Couldn't check because a page it needs took longer than StoreResponses::TIMEOUT, or was skipped after MAX_TIMEOUTS
				// timeouts. A missing policy page is the reason to show: the check needs one before a faster store would help.
				'timed_out'  => null === $ok && ! $pending && ! $no_policy && $timed_out,
				'seen_at'    => $seen_at,
				'source'     => $source,
				// The product whose page failed, 0 when the check doesn't read product pages or didn't fail on one.
				'product'    => null === $failed ? 0 : $failed->get_id(),
			);
			$responses->focus( null );
		}
		ksort( $results );
		return array_values( $results );
	}

	/**
	 * Which page the Open Graph check failed on: 'home', 'product' or 'both'. The product page is the
	 * one in focus, the sample's first that failed.
	 *
	 * @param StoreResponses $responses Store responses.
	 */
	private static function open_graph_missing( StoreResponses $responses ): string {
		$missing = static fn( ?array $page ): bool => null !== $page && ! ( self::has_open_graph( $page['body'], 'og:title' ) && self::has_open_graph( $page['body'], 'og:image' ) );
		$home    = $missing( $responses->home_page() );
		$product = $missing( $responses->product_page() );
		if ( $home && $product ) {
			return 'both';
		}
		return $home ? 'home' : 'product';
	}

	/**
	 * Run a check on each product page of the sample, up to the first one that fails. A check that
	 * doesn't read a product page runs once. Passes when a page passed and none failed, null when
	 * no page could be checked. The failing product stays in focus, so seen_at() names its page.
	 * It is named only when the check passes without it: otherwise another page, such as the home page, failed.
	 *
	 * @param callable         $test      Check test.
	 * @param StoreResponses   $responses Store responses.
	 * @param \WC_Product|null $failed    Set to the product whose page failed.
	 */
	private static function on_sample( callable $test, StoreResponses $responses, ?\WC_Product &$failed ): ?bool {
		$sample = $responses->products();
		$responses->focus( $sample[0] ?? null );
		$responses->forget_product_read();
		$ok = $test( $responses );
		if ( ! $responses->product_was_read() || array() === $sample ) {
			return $ok;
		}
		foreach ( array_slice( $sample, 1 ) as $product ) {
			if ( false === $ok ) {
				break;
			}
			$responses->focus( $product );
			$next = $test( $responses );
			$ok   = false === $next || null === $ok ? $next : $ok;
		}
		if ( false === $ok ) {
			$product = $responses->product();
			$responses->without_product( true );
			try {
				$elsewhere = false === $test( $responses );
			} finally {
				$responses->without_product( false );
			}
			$failed = $elsewhere ? null : $product;
		}
		return $ok;
	}

	/**
	 * Checks that read no product page. They run first, so slow product pages can't use up
	 * StoreResponses::MAX_TIMEOUTS before them. Results keep the order of checks().
	 */
	private const RUN_FIRST = array( 'llms_txt_present', 'llms_txt_valid', 'ucp_profile', 'ucp_profile_version', 'ucp_endpoints_live', 'ucp_checkout' );

	private const MAX_LISTED_SITEMAPS = 5;

	private const MAX_CHILD_SITEMAPS = 5;

	/**
	 * Statuses that answer whether a file exists. Anything else (a firewall's 403, a 5xx) is couldn't check.
	 */
	private const ANSWER_STATUSES = array( 200, 404, 410 );

	private const MAX_LLMS_TXT_LINKS = 5;

	/**
	 * The llms.txt link the last links check found broken, or ''.
	 *
	 * @var string
	 */
	private string $broken_llms_link = '';

	/**
	 * The sitemap whose redirects went round in a loop in the last sitemap check, or '' when there was none
	 * or another sitemap loaded: then the loop isn't why the check failed.
	 *
	 * @var string
	 */
	private string $sitemap_loop = '';

	/**
	 * Whether the check being run needed a product page and the scan had no product to open.
	 *
	 * @var bool
	 */
	private bool $no_product_page = false;

	/**
	 * Organization and the subtypes stores use for themselves.
	 */
	public const ORGANIZATION_TYPES = array( 'Organization', 'OnlineStore', 'OnlineBusiness', 'Corporation', 'LocalBusiness', 'Store' );

	/**
	 * The checks, each with a test that returns true, false, or null for couldn't check.
	 *
	 * @return array<int, array{id:string,test:callable(StoreResponses):(bool|null),blocks:string,group:string,name:string,label:string,why:string,fix:string,fix_url:string,conflict?:bool,seen_at?:string}>
	 */
	protected function checks(): array {
		$checks = array(
			array(
				'id'      => 'sitemap_lists_products',
				'group'   => 'find',
				'test'    => fn( StoreResponses $responses ): ?bool => $this->sitemap_lists_products( $responses ),
				'blocks'  => 'discovery',
				'name'    => __( 'A sitemap lists your products', 'woocommerce' ),
				'label'   => __( 'No sitemap lists your products', 'woocommerce' ),
				'why'     => __( 'Crawlers use the sitemap to find new and changed products.', 'woocommerce' ),
				'fix'     => __( 'Turn on the sitemap in your SEO plugin, or remove the code that turns off the WordPress sitemap, and include products in it.', 'woocommerce' ),
				'fix_url' => '',
			),
			array(
				'id'       => 'product_jsonld_present',
				'group'    => 'understand',
				'test'     => fn( StoreResponses $responses ): ?bool => $this->with_products( $responses, static fn( array $products ): bool => array() !== $products ),
				'blocks'   => 'discovery',
				'name'     => __( 'A recent product page has product structured data', 'woocommerce' ),
				'label'    => __( 'A recent product page has no product structured data', 'woocommerce' ),
				'why'      => __( 'Shopping crawlers and search engines read the product\'s JSON-LD to get its name, price and stock without guessing from the page.', 'woocommerce' ),
				'fix'      => __( 'WooCommerce adds it to the product page. Check whether your theme or an SEO plugin turns WooCommerce\'s structured data off.', 'woocommerce' ),
				'fix_url'  => '',
				// WooCommerce prints it on every product page, so a page without it points to a theme or plugin removing it.
				'conflict' => true,
				'seen_at'  => 'product',
			),
			array(
				'id'       => 'product_jsonld_from_core',
				'group'    => 'understand',
				'test'     => fn( StoreResponses $responses ): ?bool => $this->with_products( $responses, static fn( array $products ): ?bool => array() === $products ? false : self::has_only_core_product( $products, $responses ) ),
				'blocks'   => 'discovery',
				'name'     => __( 'Product structured data comes from WooCommerce, once', 'woocommerce' ),
				'label'    => __( 'Something removes, replaces or repeats WooCommerce\'s product structured data', 'woocommerce' ),
				'why'      => __( 'AI assistants may read values that differ from your product, two versions of it, or none.', 'woocommerce' ),
				'fix'      => __( 'Usually an SEO plugin or your theme. Check its schema settings; if you chose to use its product details instead, you can ignore it.', 'woocommerce' ),
				'fix_url'  => '',
				'conflict' => true,
				'seen_at'  => 'product',
			),
			array(
				'id'      => 'product_jsonld_required_fields',
				'group'   => 'understand',
				'test'    => fn( StoreResponses $responses ): ?bool => $this->with_products( $responses, static fn( array $products ): ?bool => array() === $products ? null : self::has_required_fields( $products ) ),
				'blocks'  => 'discovery',
				'name'    => __( 'Product structured data has a name and image', 'woocommerce' ),
				'label'   => __( 'Product structured data is missing a name or image', 'woocommerce' ),
				'why'     => __( 'Without these, AI assistants and search engines can\'t show the product.', 'woocommerce' ),
				'fix'     => __( 'Give the product a name and an image. If it has them, check the product schema settings in your SEO plugin.', 'woocommerce' ),
				'fix_url' => '',
			),
			array(
				'id'      => 'product_offer_jsonld',
				'group'   => 'understand',
				'test'    => fn( StoreResponses $responses ): ?bool => $this->with_products( $responses, static fn( array $products ): ?bool => array() === $products ? null : self::has_priced_offer( $products ) ),
				'blocks'  => 'discovery',
				'name'    => __( 'Product offer has a price and stock status', 'woocommerce' ),
				'label'   => __( 'Product offer is missing a price or stock status', 'woocommerce' ),
				'why'     => __( 'AI assistants compare price and availability before they suggest a product.', 'woocommerce' ),
				'fix'     => __( 'Set a price and stock status on the product. If they\'re set, check the product schema settings in your SEO plugin.', 'woocommerce' ),
				'fix_url' => '',
			),
			array(
				'id'      => 'llms_txt_present',
				'group'   => 'find',
				'test'    => fn( StoreResponses $responses ): ?bool => $this->with_llms_txt( $responses, '__return_true' ),
				'blocks'  => 'discovery',
				'name'    => __( 'Store serves an llms.txt file', 'woocommerce' ),
				'label'   => __( 'No llms.txt file', 'woocommerce' ),
				'why'     => __( 'llms.txt gives AI assistants a short summary of your store and links to its main pages.', 'woocommerce' ),
				'fix'     => __( 'Turn on llms.txt in your SEO plugin, or add an llms.txt file to your site\'s root folder.', 'woocommerce' ),
				'fix_url' => '',
			),
			array(
				'id'      => 'llms_txt_valid',
				'group'   => 'find',
				'test'    => fn( StoreResponses $responses ): ?bool => $this->with_llms_txt( $responses, static fn( string $llms_txt ): bool => 1 === preg_match( '/\A\s*#[ \t]+\S/', $llms_txt ) ),
				'blocks'  => 'discovery',
				'name'    => __( 'llms.txt starts with the store\'s name as a heading', 'woocommerce' ),
				'label'   => __( 'llms.txt doesn\'t follow the format', 'woocommerce' ),
				'why'     => __( 'The format asks for a "# Name" heading first; AI assistants use it to know whose file they read.', 'woocommerce' ),
				'fix'     => __( 'Start llms.txt with a line such as "# Your store name", in your SEO plugin or the file in your site\'s root folder.', 'woocommerce' ),
				'fix_url' => '',
			),
			array(
				'id'      => 'llms_txt_links_resolve',
				'group'   => 'find',
				'test'    => fn( StoreResponses $responses ): ?bool => $this->llms_txt_links_resolve( $responses ),
				'blocks'  => 'discovery',
				'name'    => __( 'Links in llms.txt open', 'woocommerce' ),
				'label'   => __( 'llms.txt links to pages that don\'t open', 'woocommerce' ),
				'why'     => __( 'AI assistants follow the links in llms.txt to read your store; a broken link wastes the visit.', 'woocommerce' ),
				'fix'     => __( 'Update or remove the broken links in llms.txt, in your SEO plugin or the file in your site\'s root folder.', 'woocommerce' ),
				'fix_url' => '',
			),
			array(
				'id'      => 'open_graph_tags',
				'group'   => 'find',
				'test'    => fn( StoreResponses $responses ): ?bool => $this->on_pages( $responses, static fn( string $html ): bool => self::has_open_graph( $html, 'og:title' ) && self::has_open_graph( $html, 'og:image' ) ),
				'blocks'  => 'discovery',
				'name'    => __( 'Pages have Open Graph tags', 'woocommerce' ),
				'label'   => __( 'Pages are missing Open Graph tags', 'woocommerce' ),
				'why'     => __( 'AI assistants and social apps use og:title and og:image to show a page as a card with a picture.', 'woocommerce' ),
				'fix'     => __( 'WooCommerce adds them to product pages. For your home page, turn on Open Graph or social tags in your SEO plugin, or in Jetpack.', 'woocommerce' ),
				'fix_url' => '',
			),
			array(
				'id'      => 'meta_description',
				'group'   => 'find',
				'test'    => fn( StoreResponses $responses ): ?bool => self::on_loaded( array( $responses->home_page(), $responses->product_page(), $responses->shop_page(), $responses->category_page() ), static fn( string $html ): bool => PageMarkup::has_meta( $html, 'name', 'description' ) ),
				'blocks'  => 'discovery',
				'name'    => __( 'Home, product, shop and category pages have a meta description', 'woocommerce' ),
				'label'   => __( 'Some store pages are missing a meta description', 'woocommerce' ),
				'why'     => __( 'Search and AI answers often quote the meta description to say what a page is about.', 'woocommerce' ),
				'fix'     => __( 'Add meta descriptions for your home page, shop, categories and products in your SEO plugin.', 'woocommerce' ),
				'fix_url' => '',
			),
			array(
				'id'      => 'canonical_url',
				'group'   => 'find',
				'test'    => fn( StoreResponses $responses ): ?bool => $this->on_product_page( $responses, static fn( string $html ): bool => '' !== PageMarkup::canonical( $html ) ),
				'blocks'  => 'discovery',
				'name'    => __( 'Product pages name their canonical URL', 'woocommerce' ),
				'label'   => __( 'Product pages don\'t name a canonical URL', 'woocommerce' ),
				'why'     => __( 'A product can be reached by several URLs; the canonical link tells AI assistants which one to show.', 'woocommerce' ),
				'fix'     => __( 'WordPress adds a canonical link to product pages. If it\'s missing, a plugin or your theme is removing it.', 'woocommerce' ),
				'fix_url' => '',
			),
			array(
				'id'      => 'organization_schema',
				'group'   => 'find',
				'test'    => fn( StoreResponses $responses ): ?bool => $this->on_home_page( $responses, static fn( string $html ): bool => array() !== JsonLd::items( $html, ...self::ORGANIZATION_TYPES ) ),
				'blocks'  => 'discovery',
				'name'    => __( 'Home page describes the store as an organization', 'woocommerce' ),
				'label'   => __( 'Home page has no organization structured data', 'woocommerce' ),
				'why'     => __( 'Organization JSON-LD gives AI assistants your store\'s name, logo and contact details in one place.', 'woocommerce' ),
				'fix'     => __( 'Fill in your organization or business details in your SEO plugin.', 'woocommerce' ),
				'fix_url' => '',
			),
			array(
				'id'      => 'ai_snippet_directives',
				'group'   => 'find',
				'test'    => fn( StoreResponses $responses ): ?bool => $this->snippets_allowed( $responses ),
				'blocks'  => 'discovery',
				'name'    => __( 'Pages let search and AI answers quote them', 'woocommerce' ),
				'label'   => __( 'Pages ask search and AI answers not to quote them', 'woocommerce' ),
				'why'     => __( 'A nosnippet or max-snippet robots rule keeps AI answers from quoting your pages, so your products get left out.', 'woocommerce' ),
				'fix'     => __( 'Remove nosnippet and max-snippet from the robots settings in your SEO plugin, or ask your hosting provider about an X-Robots-Tag header.', 'woocommerce' ),
				'fix_url' => '',
			),
			array(
				'id'      => 'content_in_raw_html',
				'group'   => 'understand',
				'test'    => fn( StoreResponses $responses ): ?bool => $this->product_in_raw_html( $responses ),
				'blocks'  => 'discovery',
				'name'    => __( 'Product name and price are in the page without JavaScript', 'woocommerce' ),
				'label'   => __( 'Product name or price only shows with JavaScript', 'woocommerce' ),
				'why'     => __( 'Most AI crawlers don\'t run JavaScript, so they miss what only appears after it runs.', 'woocommerce' ),
				'fix'     => __( 'Use a theme or page builder that prints the product name and price in the page, or ask its developer.', 'woocommerce' ),
				'fix_url' => '',
			),
			array(
				'id'      => 'no_noindex_directives',
				'group'   => 'access',
				'test'    => fn( StoreResponses $responses ): ?bool => $this->on_pages( $responses, static fn( string $html, array $headers ): bool => ! self::restricts_indexing( self::robots_rules( $html, $headers ) ) ),
				'blocks'  => 'listing',
				'name'    => __( 'Pages let search and AI crawlers index them', 'woocommerce' ),
				'label'   => __( 'Pages ask search and AI crawlers not to index them', 'woocommerce' ),
				'why'     => __( 'A noindex or none robots rule keeps your pages and products out of search and AI answers.', 'woocommerce' ),
				'fix'     => __( 'Remove noindex and none from the robots settings in your SEO plugin, or ask your hosting provider about an X-Robots-Tag header.', 'woocommerce' ),
				'fix_url' => '',
			),
			array(
				'id'      => 'pages_public',
				'group'   => 'access',
				'test'    => fn( StoreResponses $responses ): ?bool => $this->pages_public( $responses ),
				'blocks'  => 'listing',
				'name'    => __( 'Store pages open without logging in', 'woocommerce' ),
				'label'   => __( 'Store pages ask visitors to sign in', 'woocommerce' ),
				'why'     => __( 'AI assistants don\'t sign in, so they can\'t read your home, shop or product pages.', 'woocommerce' ),
				'fix'     => __( 'Check the membership, private store or maintenance plugin that asks visitors to sign in.', 'woocommerce' ),
				'fix_url' => '',
			),
			array(
				'id'      => 'sitemap_lastmod',
				'group'   => 'find',
				'test'    => fn( StoreResponses $responses ): ?bool => $this->sitemap_has_lastmod( $responses ),
				'blocks'  => 'discovery',
				'name'    => __( 'Sitemap says when pages changed', 'woocommerce' ),
				'label'   => __( 'Sitemap has no lastmod dates', 'woocommerce' ),
				'why'     => __( 'Crawlers use lastmod dates to come back for changed prices and stock first.', 'woocommerce' ),
				'fix'     => __( 'Turn on lastmod dates in your SEO plugin\'s sitemap settings.', 'woocommerce' ),
				'fix_url' => '',
			),
			array(
				'id'      => 'rss_feed',
				'group'   => 'find',
				'test'    => fn( StoreResponses $responses ): ?bool => $this->on_home_page( $responses, static fn( string $html ): bool => self::has_feed_link( $html ) ),
				'blocks'  => 'discovery',
				'name'    => __( 'Home page links to a feed', 'woocommerce' ),
				'label'   => __( 'Home page doesn\'t link to a feed', 'woocommerce' ),
				'why'     => __( 'Some AI assistants follow your RSS or Atom feed to see what is new.', 'woocommerce' ),
				'fix'     => __( 'Check whether your theme or a plugin removes the feed links WordPress adds.', 'woocommerce' ),
				'fix_url' => '',
			),
			array(
				'id'      => 'viewport_meta',
				'group'   => 'understand',
				'test'    => fn( StoreResponses $responses ): ?bool => $this->on_pages( $responses, static fn( string $html ): bool => PageMarkup::has_meta( $html, 'name', 'viewport' ) ),
				'blocks'  => 'discovery',
				'name'    => __( 'Home and product pages set a viewport', 'woocommerce' ),
				'label'   => __( 'A home or product page has no viewport tag', 'woocommerce' ),
				'why'     => __( 'AI assistants used in browsers load your pages at a phone or desktop size; without a viewport tag the layout can break.', 'woocommerce' ),
				'fix'     => __( 'Use a theme that adds a viewport meta tag, or ask its developer.', 'woocommerce' ),
				'fix_url' => '',
			),
			array(
				'id'      => 'html_lang_and_charset',
				'group'   => 'understand',
				'test'    => fn( StoreResponses $responses ): ?bool => $this->on_pages( $responses, static fn( string $html, array $headers ): bool => self::has_lang_and_charset( $html, $headers ) ),
				'blocks'  => 'discovery',
				'name'    => __( 'Home and product pages declare their language and encoding', 'woocommerce' ),
				'label'   => __( 'A home or product page doesn\'t declare its language or encoding', 'woocommerce' ),
				'why'     => __( 'AI assistants use the language to answer shoppers in theirs, and the encoding to read names and prices without garbled text.', 'woocommerce' ),
				'fix'     => __( 'Use a theme that sets the lang attribute and a charset meta tag, or ask its developer.', 'woocommerce' ),
				'fix_url' => '',
			),
			array(
				'id'      => 'images_have_alt',
				'group'   => 'understand',
				'test'    => fn( StoreResponses $responses ): ?bool => $this->on_pages( $responses, static fn( string $html ): bool => self::images_have_alt( $html ) ),
				'blocks'  => 'discovery',
				'name'    => __( 'Images have alt text', 'woocommerce' ),
				'label'   => __( 'Some images have no alt text', 'woocommerce' ),
				'why'     => __( 'AI assistants that can\'t see images rely on alt text to know what a picture shows.', 'woocommerce' ),
				'fix'     => __( 'Add alt text to images in the media library and to product images. Images your theme adds need its developer.', 'woocommerce' ),
				'fix_url' => admin_url( 'upload.php' ),
			),
			array(
				'id'      => 'single_h1',
				'group'   => 'understand',
				'test'    => fn( StoreResponses $responses ): ?bool => $this->on_product_page( $responses, static fn( string $html ): bool => 1 === self::count_tags( $html, 'h1' ) ),
				'blocks'  => 'discovery',
				'name'    => __( 'Product pages have one main heading', 'woocommerce' ),
				'label'   => __( 'Product pages have no main heading, or more than one', 'woocommerce' ),
				'why'     => __( 'AI assistants read the H1 heading as the name of the product the page is about.', 'woocommerce' ),
				'fix'     => __( 'Check the product template of your theme or page builder: the product title should be the only H1.', 'woocommerce' ),
				'fix_url' => '',
			),
			array(
				'id'       => 'schema_matches_product',
				'group'    => 'understand',
				'test'     => fn( StoreResponses $responses ): ?bool => $this->with_products( $responses, static fn( array $products ): ?bool => array() === $products ? null : self::schema_matches( $products, $responses->product() ) ),
				'blocks'   => 'discovery',
				'name'     => __( 'Product structured data matches the product', 'woocommerce' ),
				'label'    => __( 'Product structured data shows a different name or price', 'woocommerce' ),
				'why'      => __( 'AI assistants quote the structured data, so shoppers may see a name or price your store doesn\'t charge.', 'woocommerce' ),
				'fix'      => __( 'Usually an SEO plugin or your theme. Check its schema settings, or clear your page cache.', 'woocommerce' ),
				'fix_url'  => '',
				'conflict' => true,
				'seen_at'  => 'product',
			),
			array(
				'id'       => 'product_gtin_jsonld',
				'group'    => 'understand',
				'test'     => fn( StoreResponses $responses ): ?bool => $this->with_products( $responses, static fn( array $products ): ?bool => array() === $products ? null : self::served_gtin_ok( $products, $responses->product() ) ),
				'applies'  => static fn( \WC_Product $product ): bool => ProductFields::needs_identifiers( $product ) && ProductFields::is_valid_gtin( (string) preg_replace( '/\D/', '', (string) $product->get_global_unique_id() ) ),
				'blocks'   => 'discovery',
				'name'     => __( 'Product structured data has a valid GTIN', 'woocommerce' ),
				'label'    => __( 'Product structured data has no valid GTIN', 'woocommerce' ),
				'why'      => __( 'AI assistants match products by GTIN, and the product page gives none or an invalid one.', 'woocommerce' ),
				'fix'      => __( 'WooCommerce adds the GTIN from the product\'s GTIN field. If it\'s filled in, an SEO plugin or your theme is likely replacing it: check its schema settings.', 'woocommerce' ),
				'fix_url'  => '',
				'conflict' => true,
				'seen_at'  => 'product',
			),
			array(
				'id'       => 'product_brand_jsonld',
				'group'    => 'understand',
				'test'     => fn( StoreResponses $responses ): ?bool => $this->with_products( $responses, static fn( array $products ): ?bool => array() === $products ? null : self::served_brand_ok( $products, $responses->product() ) ),
				'applies'  => static fn( \WC_Product $product ): bool => taxonomy_exists( 'product_brand' ) && is_array( get_the_terms( $product->get_id(), 'product_brand' ) ),
				'blocks'   => 'discovery',
				'name'     => __( 'Product structured data has a brand', 'woocommerce' ),
				'label'    => __( 'Product structured data has no brand', 'woocommerce' ),
				'why'      => __( 'AI assistants use the brand to match and compare products. Your product has one, but the page gives them none.', 'woocommerce' ),
				'fix'      => __( 'WooCommerce adds the product\'s brand. Usually an SEO plugin or your theme replaces it: check its schema settings.', 'woocommerce' ),
				'fix_url'  => '',
				'conflict' => true,
				'seen_at'  => 'product',
			),
			array(
				'id'      => 'product_review_markup',
				'group'   => 'understand',
				'test'    => fn( StoreResponses $responses ): ?bool => $this->reviews_marked_up( $responses ),
				'blocks'  => 'discovery',
				'name'    => __( 'Product reviews are in structured data', 'woocommerce' ),
				'label'   => __( 'Product reviews are missing from structured data', 'woocommerce' ),
				'why'     => __( 'AI assistants compare ratings between stores; reviews only on the page are easy to miss.', 'woocommerce' ),
				'fix'     => __( 'WooCommerce adds the rating to product structured data. Check whether your theme or an SEO plugin removes it.', 'woocommerce' ),
				'fix_url' => '',
			),
			array(
				'id'      => 'policy_pages_linked',
				'group'   => 'buy',
				'test'    => fn( StoreResponses $responses ): ?bool => self::links_policy_pages( $responses->home_page() ),
				'blocks'  => 'checkout',
				'name'    => __( 'Home page links to your privacy and returns pages', 'woocommerce' ),
				'label'   => __( 'Home page doesn\'t link to your privacy or returns page', 'woocommerce' ),
				'why'     => __( 'AI assistants look for policy links on the home page before they send a shopper to your checkout.', 'woocommerce' ),
				'fix'     => __( 'Add your privacy policy and refund and returns pages to the footer or a menu.', 'woocommerce' ),
				'fix_url' => '',
			),
			array(
				'id'      => 'product_return_policy_schema',
				'group'   => 'buy',
				'test'    => fn( StoreResponses $responses ): ?bool => $this->with_products( $responses, static fn( array $products ): ?bool => array() === $products ? null : self::offer_has( $products, 'hasMerchantReturnPolicy' ) || self::store_has_return_policy( $responses ) ),
				'blocks'  => 'checkout',
				'name'    => __( 'Product structured data links your returns policy', 'woocommerce' ),
				'label'   => __( 'Product structured data has no returns policy', 'woocommerce' ),
				'why'     => __( 'AI assistants tell shoppers whether they can return an item before they buy, and read it from the product\'s structured data.', 'woocommerce' ),
				'fix'     => __( 'Publish your refund and returns page and choose it under Store policies.', 'woocommerce' ),
				'fix_url' => '',
			),
			array(
				'id'      => 'product_shipping_schema',
				'group'   => 'buy',
				'test'    => fn( StoreResponses $responses ): ?bool => $this->with_products( $responses, static fn( array $products ): ?bool => array() === $products ? null : ( self::offer_has( $products, 'shippingDetails' ) ? true : ( null === self::ships( $responses ) ? null : false ) ) ),
				'blocks'  => 'checkout',
				'name'    => __( 'Product structured data gives shipping details', 'woocommerce' ),
				'label'   => __( 'Product structured data has no shipping details', 'woocommerce' ),
				'why'     => __( 'AI assistants tell shoppers the delivery options and cost before they buy.', 'woocommerce' ),
				'fix'     => __( 'Add a shipping zone with a delivery method other than local pickup, so WooCommerce can add shipping details to your products. If you already have one, check whether your theme or an SEO plugin replaces WooCommerce\'s structured data.', 'woocommerce' ),
				'fix_url' => admin_url( 'admin.php?page=wc-settings&tab=shipping' ),
			),
			array(
				'id'      => 'product_buy_action_schema',
				'group'   => 'buy',
				'test'    => fn( StoreResponses $responses ): ?bool => $this->with_products( $responses, static fn( array $products ): ?bool => array() === $products ? null : self::has_buy_action( $products, $responses->product() ) ),
				'blocks'  => 'checkout',
				'name'    => __( 'Product structured data says how to buy', 'woocommerce' ),
				'label'   => __( 'Product structured data has no buy action', 'woocommerce' ),
				'why'     => __( 'A BuyAction tells AI assistants where to send a shopper to buy the product.', 'woocommerce' ),
				'fix'     => __( 'Check whether another plugin replaces WooCommerce\'s product structured data.', 'woocommerce' ),
				'fix_url' => '',
			),
		);
		if ( self::core_open_graph_on() ) {
			$checks[] = array(
				'id'       => 'open_graph_from_core',
				'group'    => 'find',
				'test'     => fn( StoreResponses $responses ): ?bool => $this->on_product_page( $responses, static fn( string $html ): bool => self::has_open_graph( $html, 'og:title' ) ),
				'blocks'   => 'discovery',
				'name'     => __( 'Product pages keep WooCommerce\'s Open Graph tags', 'woocommerce' ),
				'label'    => __( 'Product pages are missing WooCommerce\'s Open Graph tags', 'woocommerce' ),
				'why'      => __( 'WooCommerce adds og:title and og:image to product pages, so AI assistants and social apps can show the product as a card.', 'woocommerce' ),
				'fix'      => __( 'Usually an SEO, social or caching plugin, or your theme, rewrites the page. Check their Open Graph settings.', 'woocommerce' ),
				'fix_url'  => '',
				'conflict' => true,
				'seen_at'  => 'product',
			);
		}
		if ( ! UcpUtils::is_enabled() ) {
			return $checks;
		}
		// With UCP off nothing is served, which the ucp_on store condition reports already.
		$checks[] = array(
			'id'       => 'ucp_profile',
			'group'    => 'access',
			'test'     => fn( StoreResponses $responses ): ?bool => ( $responses->get( '/.well-known/ucp' )['status'] ?? 500 ) >= 500 ? null : null !== self::ucp_endpoint( $responses ),
			'blocks'   => 'ucp',
			'name'     => __( 'Store serves its UCP profile', 'woocommerce' ),
			'label'    => __( 'UCP profile isn\'t served', 'woocommerce' ),
			'why'      => __( 'AI assistants read /.well-known/ucp to find your catalog. UCP is on, but visitors don\'t get the profile.', 'woocommerce' ),
			'fix'      => __( 'Save Settings > Permalinks to refresh the rules. If it still fails, ask your hosting provider whether caching or a firewall blocks /.well-known/ucp.', 'woocommerce' ),
			'fix_url'  => admin_url( 'options-permalink.php' ),
			'conflict' => true,
			'seen_at'  => home_url( '/.well-known/ucp' ),
		);
		$checks[] = array(
			'id'       => 'ucp_profile_version',
			'group'    => 'access',
			'test'     => fn( StoreResponses $responses ): ?bool => self::profile_version_matches( $responses ),
			'blocks'   => 'ucp',
			/* translators: %s: UCP version, a date such as 2026-04-08. */
			'name'     => sprintf( __( 'UCP profile declares version %s', 'woocommerce' ), UcpUtils::VERSION ),
			'label'    => __( 'UCP profile declares a different version', 'woocommerce' ),
			'why'      => __( 'AI assistants use the version to know which requests your store accepts. A different version usually means another plugin serves its own UCP profile.', 'woocommerce' ),
			'fix'      => __( 'Look for another plugin that adds UCP or agentic commerce, and turn off its UCP profile.', 'woocommerce' ),
			'fix_url'  => admin_url( 'plugins.php' ),
			'conflict' => true,
			'seen_at'  => home_url( '/.well-known/ucp' ),
		);
		$checks[] = array(
			'id'      => 'ucp_endpoints_live',
			'group'   => 'access',
			'test'    => fn( StoreResponses $responses ): ?bool => self::ucp_endpoint_answers( $responses ),
			'blocks'  => 'ucp',
			'name'    => __( 'UCP endpoint answers', 'woocommerce' ),
			'label'   => __( 'UCP endpoint is blocked or doesn\'t answer', 'woocommerce' ),
			'why'     => __( 'AI assistants search your catalog and build carts through this endpoint; when it\'s blocked they can\'t find your products.', 'woocommerce' ),
			'fix'     => __( 'Ask your hosting provider or security plugin to allow requests to the WordPress REST API under /wp-json/wc/ucp/.', 'woocommerce' ),
			'fix_url' => '',
		);
		$checks[] = array(
			'id'      => 'ucp_checkout',
			'group'   => 'access',
			'test'    => fn( StoreResponses $responses ): ?bool => self::profile_declares( $responses, 'dev.ucp.shopping.checkout' ),
			'blocks'  => 'ucp',
			'name'    => __( 'UCP profile offers checkout', 'woocommerce' ),
			'label'   => __( 'UCP profile doesn\'t offer checkout', 'woocommerce' ),
			'why'     => __( 'AI assistants build a cart and hand the shopper to your checkout through UCP checkout.', 'woocommerce' ),
			'fix'     => __( 'Look for another plugin that adds UCP or agentic commerce, and turn off its UCP profile.', 'woocommerce' ),
			'fix_url' => admin_url( 'plugins.php' ),
		);
		return $checks;
	}

	/**
	 * A path at the host root, including when WordPress lives in a subdirectory.
	 *
	 * @param string $path Path from the host root, such as /llms.txt.
	 */
	public static function host_root( string $path ): string {
		$home = (array) wp_parse_url( home_url() );
		return ( $home['scheme'] ?? 'http' ) . '://' . ( $home['host'] ?? '' ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . $path;
	}

	/**
	 * The address a conflict was seen at: 'product' for the product page the scan read, else the address itself.
	 *
	 * @param string         $seen_at   'product' or an address.
	 * @param StoreResponses $responses Store responses.
	 */
	private static function seen_at( string $seen_at, StoreResponses $responses ): string {
		if ( 'product' !== $seen_at ) {
			return $seen_at;
		}
		$product = $responses->product();
		return null === $product ? '' : (string) $product->get_permalink();
	}

	/**
	 * Whether WooCommerce adds Open Graph tags to product pages. It needs WordPress's template output buffer.
	 */
	private static function core_open_graph_on(): bool {
		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Documented in StructuredData\OpenGraph.
		return function_exists( 'wp_start_template_enhancement_output_buffer' ) && (bool) apply_filters( 'woocommerce_enable_open_graph', true );
	}

	/**
	 * The robots.txt crawlers get. '' when the store answered that there is none.
	 * Null when it could not be read: the request failed, or the body is a page.
	 *
	 * Loaded from the host root, also when WordPress is in a subdirectory. With plain permalinks
	 * WordPress answers /robots.txt with a page, so crawlers get no rules: that reads as none.
	 *
	 * @param StoreResponses $responses Store responses.
	 */
	private function robots_txt( StoreResponses $responses ): ?string {
		$response = $responses->get( self::host_root( '/robots.txt' ) );
		if ( null === $response || ! in_array( $response['status'], self::ANSWER_STATUSES, true ) ) {
			return null;
		}
		if ( in_array( $response['status'], array( 404, 410 ), true ) ) {
			return '';
		}
		if ( ! str_starts_with( ltrim( $response['body'] ), '<' ) ) {
			return $response['body'];
		}
		// A theme or a login wall that answers every URL with a page is not a robots.txt.
		return '' === (string) get_option( 'permalink_structure' ) ? '' : null;
	}

	/**
	 * Where a store's sitemaps may be: those robots.txt lists on this host (the first five), then the usual paths.
	 *
	 * @param string $robots The robots.txt text.
	 * @return string[]
	 */
	private static function sitemap_urls( string $robots ): array {
		$listed   = array_slice(
			array_values( array_filter( ( new RobotsTxt( $robots ) )->sitemaps(), array( StoreResponses::class, 'is_store_url' ) ) ),
			0,
			self::MAX_LISTED_SITEMAPS
		);
		$defaults = array( '/sitemap_index.xml', '/sitemap.xml' );
		if ( function_exists( 'wp_sitemaps_get_server' ) && wp_sitemaps_get_server()->sitemaps_enabled() ) {
			// /?sitemap=index with plain permalinks.
			$defaults[] = (string) get_sitemap_url( 'index' );
		}
		return array_values( array_unique( array_merge( $listed, $defaults ) ) );
	}

	/**
	 * Whether a sitemap the store serves names products. An index that does not
	 * has its child sitemaps on this host opened, at any depth, up to five child
	 * requests in all. Null when robots.txt or one of those sitemaps could not
	 * be loaded and none named products.
	 *
	 * @param StoreResponses $responses Store responses.
	 */
	private function sitemap_lists_products( StoreResponses $responses ): ?bool {
		return $this->sitemap_matches( $responses, array( self::class, 'names_products' ) );
	}

	/**
	 * Whether a test passes for a sitemap the store serves. Child sitemaps on this host are opened
	 * at any depth, up to five child requests. A child on another host is skipped. Null when
	 * robots.txt or one of those sitemaps could not be loaded and the test never passed.
	 *
	 * @param StoreResponses $responses Store responses.
	 * @param callable       $test      Test, given a sitemap body.
	 */
	private function sitemap_matches( StoreResponses $responses, callable $test ): ?bool {
		$robots  = $this->robots_txt( $responses );
		$queue   = array_values( array_unique( array_map( array( self::class, 'absolute_url' ), self::sitemap_urls( (string) $robots ) ) ) );
		$seen    = array_fill_keys( $queue, true );
		$budget  = count( $queue ) + self::MAX_CHILD_SITEMAPS;
		$unknown = null === $robots;
		$loaded  = false;
		$loops   = array();
		$named   = array();

		$this->sitemap_loop = '';
		for ( $i = 0; isset( $queue[ $i ] ) && $i < $budget; $i++ ) {
			$body = $this->sitemap_body( $responses, $queue[ $i ], $unknown, $loops );
			if ( null === $body ) {
				continue;
			}
			// A page served in place of a missing sitemap doesn't rule out the loop as the cause.
			$loaded = $loaded || self::is_sitemap( $body );
			if ( $test( $body ) ) {
				return true;
			}
			foreach ( self::index_child_urls( $body ) as $child ) {
				if ( ! StoreResponses::is_store_url( $child ) ) {
					continue;
				}
				$child   = self::absolute_url( $child );
				$named[] = $child;
				if ( ! isset( $seen[ $child ] ) ) {
					$seen[ $child ] = true;
					$queue[]        = $child;
				}
			}
		}
		if ( array() !== array_intersect( $loops, $named ) ) {
			// The index loaded, and the child no one could read may be the one that lists products. robots.txt may list that child too.
			return null;
		}
		if ( ! $loaded ) {
			$this->sitemap_loop = $loops[0] ?? '';
		}
		return $unknown ? null : false;
	}

	/**
	 * A path from the home URL as a full URL, so one sitemap is one queue entry however it was written.
	 *
	 * @param string $url URL or path.
	 */
	private static function absolute_url( string $url ): string {
		return str_starts_with( $url, '/' ) ? home_url( $url ) : $url;
	}

	/**
	 * Body of a sitemap response with status 200, or null. A failed request, or
	 * any status other than 200, 404 or 410 (a firewall's 403, a 5xx), marks the check unknown.
	 * A redirect loop doesn't: it is added to `$loops` instead.
	 *
	 * @param StoreResponses $responses Store responses.
	 * @param string         $url       URL or path.
	 * @param bool           $unknown   Whether a sitemap could not be loaded. Passed by reference.
	 * @param string[]       $loops     Sitemaps that redirect in a loop. Passed by reference.
	 * @return string|null
	 */
	private function sitemap_body( StoreResponses $responses, string $url, bool &$unknown, array &$loops ): ?string {
		$response = $responses->get( $url );
		if ( null === $response && $responses->redirects( $url )['loop'] ) {
			// Crawlers can't open a sitemap that redirects in a loop either, so this is a failure, not couldn't check.
			$loops[] = $url;
			return null;
		}
		if ( null === $response || ! in_array( $response['status'], self::ANSWER_STATUSES, true ) ) {
			$unknown = true;
			return null;
		}
		return 200 === $response['status'] ? $response['body'] : null;
	}

	/**
	 * Child sitemap URLs listed in a sitemap index. Empty when the body is not an index.
	 *
	 * @param string $xml Sitemap body.
	 * @return array<int, string>
	 */
	private static function index_child_urls( string $xml ): array {
		if ( false === stripos( $xml, '<sitemapindex' ) ) {
			return array();
		}
		return self::loc_urls( $xml );
	}

	/**
	 * The decoded URL in each loc element.
	 *
	 * @param string $xml Sitemap body.
	 * @return array<int, string>
	 */
	private static function loc_urls( string $xml ): array {
		$urls   = array();
		$offset = 0;
		$start  = stripos( $xml, '<loc>', $offset );
		while ( false !== $start ) {
			$start += strlen( '<loc>' );
			$end    = stripos( $xml, '</loc>', $start );
			if ( false === $end ) {
				break;
			}
			$url = html_entity_decode( trim( str_replace( array( '<![CDATA[', ']]>' ), '', substr( $xml, $start, $end - $start ) ) ), ENT_QUOTES | ENT_XML1 );
			if ( '' !== $url ) {
				$urls[] = $url;
			}
			$offset = $end + strlen( '</loc>' );
			$start  = stripos( $xml, '<loc>', $offset );
		}
		return $urls;
	}

	/**
	 * Run a test on the Product items in a product page's JSON-LD, or null when no product page could be loaded.
	 *
	 * @param StoreResponses $responses Store responses.
	 * @param callable       $test      Test, given the Product items.
	 */
	private function with_products( StoreResponses $responses, callable $test ): ?bool {
		if ( $this->without_product( $responses ) ) {
			return null;
		}
		$page = $responses->product_page();
		if ( null === $page ) {
			return null;
		}
		$products = JsonLd::items( $page['body'], 'Product', 'ProductGroup' );
		// A cut-off page can hide the footer JSON-LD. That is "couldn't check", not "missing".
		if ( array() === $products && $page['truncated'] ) {
			return null;
		}
		$result = $test( $products );
		return null === $result ? null : (bool) $result;
	}

	/**
	 * Whether the Product items give a name and an image, from one source or several. The price and
	 * stock are product_offer_jsonld's.
	 *
	 * @param array<int, array<string, mixed>> $products Product items.
	 */
	private static function has_required_fields( array $products ): bool {
		$products = self::with_variants( $products );
		foreach ( array( 'name', 'image' ) as $field ) {
			if ( array() === array_filter( $products, static fn( array $product ): bool => ! empty( $product[ $field ] ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether the page has one Product item and it is WooCommerce's, which it marks with the @id
	 * `<permalink>#product`. Values aren't compared: tax, currency and formatting differ without a conflict.
	 *
	 * @param array<int, array<string, mixed>> $products  Product items.
	 * @param StoreResponses                   $responses Store responses.
	 */
	private static function has_only_core_product( array $products, StoreResponses $responses ): ?bool {
		$product = $responses->product();
		if ( null === $product ) {
			return null;
		}
		return 1 === count( $products ) && self::comparable_url( $product->get_permalink() . '#product' ) === self::comparable_url( (string) ( $products[0]['@id'] ?? '' ) );
	}

	/**
	 * Whether one offer of the Product items has both a price and an availability. A price
	 * can be the offer's price, an AggregateOffer's lowPrice or a price specification's price.
	 *
	 * @param array<int, array<string, mixed>> $products Product items.
	 */
	private static function has_priced_offer( array $products ): bool {
		foreach ( self::offers( $products ) as $offer ) {
			$prices = array_merge( array( $offer['price'] ?? null, $offer['lowPrice'] ?? null ), array_column( self::as_list( $offer['priceSpecification'] ?? null ), 'price' ) );
			if ( ! empty( $offer['availability'] ) && array() !== array_filter( $prices, array( self::class, 'has_price_amount' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Run a test on the product page's HTML, or null when it couldn't be loaded.
	 *
	 * @param StoreResponses $responses Store responses.
	 * @param callable       $test      Test, given the HTML.
	 */
	private function on_product_page( StoreResponses $responses, callable $test ): ?bool {
		if ( $this->without_product( $responses ) ) {
			return null;
		}
		$page = $responses->product_page();
		return null === $page ? null : (bool) $test( $page['body'] );
	}

	/**
	 * Whether the scan has no product to open. If so, marks the check being run as waiting for one
	 * (Not checked yet) rather than couldn't check. Every check that reads the product page calls this first.
	 *
	 * @param StoreResponses $responses Store responses.
	 */
	private function without_product( StoreResponses $responses ): bool {
		if ( null !== $responses->product() ) {
			return false;
		}
		$this->no_product_page = true;
		return true;
	}

	/**
	 * Whether the check just run needed a product page with no product to open, then clear it for the next check.
	 */
	private function take_no_product_page(): bool {
		$needed                = $this->no_product_page;
		$this->no_product_page = false;
		return $needed;
	}

	/**
	 * Run a test on the home page's HTML, or null when it couldn't be loaded.
	 *
	 * @param StoreResponses $responses Store responses.
	 * @param callable       $test      Test, given the HTML.
	 */
	private function on_home_page( StoreResponses $responses, callable $test ): ?bool {
		$page = $responses->home_page();
		return null === $page ? null : (bool) $test( $page['body'] );
	}

	/**
	 * Whether a test passes on the home page and the product page. A failure on a page that loaded
	 * counts even when the other page didn't. Null when a page that had to load didn't, and nothing failed.
	 * A store with no product to check is judged on its home page.
	 *
	 * @param StoreResponses $responses Store responses.
	 * @param callable       $test      Test, given the HTML and the response headers.
	 */
	private function on_pages( StoreResponses $responses, callable $test ): ?bool {
		$home    = $responses->home_page();
		$product = $responses->product_page();
		$result  = self::on_loaded( array( $home, $product ), $test );
		if ( false === $result ) {
			return false;
		}
		if ( null === $home || ( null === $product && null !== $responses->product() ) ) {
			return null;
		}
		return $result;
	}

	/**
	 * Whether a test passes on each page that loaded. Null when none loaded.
	 *
	 * @param array<int, array{status:int,body:string,headers:array<string,string>}|null> $pages Pages, null for one that didn't load.
	 * @param callable                                                                    $test  Test, given the HTML and the response headers.
	 */
	private static function on_loaded( array $pages, callable $test ): ?bool {
		$pages = array_filter( $pages );
		if ( array() === $pages ) {
			return null;
		}
		foreach ( $pages as $page ) {
			if ( ! $test( $page['body'], $page['headers'] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether an Open Graph tag has content. Open Graph uses the property attribute; some plugins write name.
	 *
	 * @param string $html Page HTML.
	 * @param string $tag  Tag, such as og:title.
	 */
	private static function has_open_graph( string $html, string $tag ): bool {
		return PageMarkup::has_meta( $html, 'property', $tag ) || PageMarkup::has_meta( $html, 'name', $tag );
	}

	/**
	 * Run a test on the served llms.txt: false when there is none, null when it couldn't be loaded.
	 *
	 * @param StoreResponses $responses Store responses.
	 * @param callable       $test      Test, given the file.
	 */
	private function with_llms_txt( StoreResponses $responses, callable $test ): ?bool {
		$response = $responses->get( self::host_root( '/llms.txt' ) );
		if ( null === $response || self::blocked( $response['status'] ) ) {
			return null;
		}
		$body = trim( $response['body'] );
		// A theme that answers every URL with a page has no llms.txt.
		if ( 200 !== $response['status'] || '' === $body || str_starts_with( $body, '<' ) ) {
			return false;
		}
		return (bool) $test( $body );
	}

	/**
	 * Where the served llms.txt comes from, from WooCommerce's own fallback (woocommerce #70741).
	 * '' without that fallback, for a status it doesn't know, when llms.txt couldn't be loaded, when the
	 * host returned a page or an empty 200, or in a subdirectory. When served: 'woocommerce' when its
	 * response header is present, 'file' for a file in the site root, or 'other' otherwise. When missing:
	 * 'disabled' when the fallback is turned off, else 'not_reached'.
	 *
	 * @param StoreResponses $responses Store responses.
	 * @param bool|null      $served    Whether llms.txt is served, null when it couldn't be loaded.
	 */
	private function llms_txt_source( StoreResponses $responses, ?bool $served ): string {
		if ( '' !== trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' ) ) {
			return '';
		}
		$status = null === $served ? null : $this->llms_txt_status();
		if ( null === $status || ! in_array( $status['status'], array( 'disabled', 'physical_file', 'unknown' ), true ) ) {
			return '';
		}
		if ( false === $served ) {
			// A 200 reached the store (a page, or an empty body). A miss is a non-200.
			if ( 200 === (int) ( $responses->get( self::host_root( '/llms.txt' ) )['status'] ?? 0 ) ) {
				return '';
			}
			if ( 'disabled' === $status['status'] ) {
				return 'disabled';
			}
			// A root file still blocks WooCommerce's fallback, even when /llms.txt is not reached.
			if ( 'physical_file' === $status['status'] ) {
				return '';
			}
			return 'not_reached';
		}
		$response = $responses->get( self::host_root( '/llms.txt' ) );
		if ( '1' === ( $response['headers']['x-woocommerce-llms-txt'] ?? '' ) ) {
			return 'woocommerce';
		}
		return 'physical_file' === $status['status'] ? 'file' : 'other';
	}

	/**
	 * Whether a served llms.txt holds WooCommerce's guidance, as WooCommerce's own file does.
	 * Line endings are normalized so a CRLF copy of the section still matches.
	 *
	 * @param string $body    Served llms.txt.
	 * @param string $section Guidance WooCommerce adds, '' when it adds none.
	 */
	public static function has_llms_txt_guidance( string $body, string $section ): bool {
		$section = trim( str_replace( "\r\n", "\n", $section ) );
		$body    = str_replace( "\r\n", "\n", $body );
		return '' !== $section && str_contains( $body, $section );
	}

	/**
	 * WooCommerce's llms.txt status: disabled, physical_file or unknown, with the guidance it adds.
	 * Null when reading status fails.
	 *
	 * @return array{status:string,section:string}|null
	 */
	public static function core_llms_txt_status(): ?array {
		try {
			$status = wc_get_container()->get( LlmsTxt::class )->get_status();
		} catch ( \Throwable $e ) {
			wc_get_logger()->warning( 'Agent readiness could not read the llms.txt status: ' . $e->getMessage(), array( 'source' => 'agent-readiness' ) );
			return null;
		}
		return is_string( $status['status'] ?? null ) && is_string( $status['section'] ?? null ) ? $status : null;
	}

	/**
	 * WooCommerce's llms.txt status for instance callers and test overrides.
	 *
	 * @return array{status:string,section:string}|null
	 */
	protected function llms_txt_status(): ?array {
		return self::core_llms_txt_status();
	}

	/**
	 * Whether the first few links in llms.txt to the store's own pages open. Links to other sites
	 * aren't loaded. Null when one couldn't be loaded and none was broken.
	 *
	 * @param StoreResponses $responses Store responses.
	 */
	private function llms_txt_links_resolve( StoreResponses $responses ): ?bool {
		// Clear before any early return so a later scan does not keep a previous broken URL.
		$this->broken_llms_link = '';
		$links                  = array();
		$has                    = $this->with_llms_txt(
			$responses,
			static function ( string $llms_txt ) use ( &$links ): bool {
				preg_match_all( '/\]\(\s*(https?:\/\/[^\s)]+)/i', $llms_txt, $matches );
				$links = $matches[1];
				return true;
			}
		);
		if ( true !== $has ) {
			return $has;
		}
		// Links with a query string are skipped: one such as ?add-to-cart=12 would act on the store.
		$links   = array_map( static fn( string $link ): string => explode( '#', $link, 2 )[0], $links );
		$links   = array_filter( $links, static fn( string $link ): bool => $responses->is_store_url( $link ) && ! str_contains( $link, '?' ) );
		$links   = array_slice( array_values( array_unique( $links ) ), 0, self::MAX_LLMS_TXT_LINKS );
		$unknown = false;
		foreach ( $links as $link ) {
			$response = $responses->get( $link );
			if ( null === $response || self::blocked( $response['status'] ) ) {
				$unknown = true;
			} elseif ( $response['status'] >= 400 ) {
				$this->broken_llms_link = $link;
				return false;
			}
		}
		return $unknown ? null : true;
	}

	/**
	 * Whether a status says the store's request to itself was refused or failed, not that the
	 * page is missing: a server error, rate limit (429), or a firewall or security plugin
	 * answering 401 or 403. A check then reports couldn't check, as it does when the page times out.
	 *
	 * @since 11.4.0
	 *
	 * @param int $status HTTP status.
	 */
	public static function blocked( int $status ): bool {
		return $status >= 500 || in_array( $status, array( 401, 403, 429 ), true );
	}

	/**
	 * Whether no robots meta tag or X-Robots-Tag header on the home and product page sets
	 * nosnippet, or a max-snippet other than -1 (no limit). Rules for one crawler count too.
	 *
	 * @param StoreResponses $responses Store responses.
	 */
	private function snippets_allowed( StoreResponses $responses ): ?bool {
		return $this->on_pages(
			$responses,
			static function ( string $html, array $headers ): bool {
				$rules = self::robots_rules( $html, $headers );
				if ( preg_match( '/(?<![\w-])nosnippet\b/', $rules ) ) {
					return false;
				}
				preg_match_all( '/max-snippet\s*:\s*(-?\d+)/', $rules, $limits );
				return array() === array_diff( $limits[1], array( '-1' ) );
			}
		);
	}

	/**
	 * Whether the product page's text, without running JavaScript, has the product's name and, when it has one, its price.
	 *
	 * @param StoreResponses $responses Store responses.
	 */
	private function product_in_raw_html( StoreResponses $responses ): ?bool {
		$product = $responses->product();
		return $this->on_product_page(
			$responses,
			static function ( string $html ) use ( $product ): bool {
				$text = PageMarkup::text( $html );
				if ( null === $product || ! self::text_has_name( $text, $product->get_name() ) ) {
					return false;
				}
				if ( '' === $product->get_price() ) {
					return true;
				}
				// The amount as the store prints it, with its separators and filters, without the currency symbol.
				$amount = PageMarkup::text( wc_price( wc_get_price_to_display( $product ) ) );
				$amount = (string) preg_replace( '/[^\d.,\x{00A0}\x{2009}\x{202F}\' ]/u', '', $amount );
				$amount = (string) preg_replace( '/^\D+|\D+$/u', '', $amount );
				if ( '' === $amount ) {
					return false;
				}
				return 1 === preg_match( '/(?<!\d)' . preg_quote( $amount, '/' ) . '(?!\d)/', $text );
			}
		);
	}

	/**
	 * Whether the page text has the product name, as saved or as WordPress prints titles: wptexturize()
	 * turns a straight apostrophe into a curly one, a spaced hyphen into an en dash, 3" into 3″ and so on.
	 * A name can hold tags such as <sub> or <em>, which the page text no longer has, so each form is also
	 * compared without its tags. A name that shows no visible characters once its tags are gone never
	 * matches; spaces and invisible format characters such as a zero-width space don't count.
	 *
	 * @param string $text Page text, as PageMarkup::text() reads it.
	 * @param string $name Product name as saved.
	 */
	private static function text_has_name( string $text, string $name ): bool {
		foreach ( array_unique( array( $name, wptexturize( $name ) ) ) as $printed ) {
			$shown = PageMarkup::text( $printed );
			if ( 1 !== preg_match( '/[^\s\p{Z}\p{Cf}]/u', $shown ) ) {
				continue;
			}
			foreach ( array_unique( array( html_entity_decode( $printed, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $shown ) ) as $needle ) {
				if ( str_contains( $text, $needle ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * The UCP REST endpoint the served profile names, or null when the profile isn't served or names none.
	 *
	 * @param StoreResponses $responses Store responses.
	 */
	private static function ucp_endpoint( StoreResponses $responses ): ?string {
		$profile = self::served_profile( $responses );
		foreach ( (array) ( $profile['ucp']['services']['dev.ucp.shopping'] ?? array() ) as $service ) {
			if ( is_array( $service ) && 'rest' === ( $service['transport'] ?? '' ) && is_string( $service['endpoint'] ?? null ) && '' !== $service['endpoint'] ) {
				return $service['endpoint'];
			}
		}
		return null;
	}

	/**
	 * The served UCP profile, or null when it isn't served as a UCP profile.
	 *
	 * @param StoreResponses $responses Store responses.
	 * @return array<string, mixed>|null
	 */
	private static function served_profile( StoreResponses $responses ): ?array {
		$response = $responses->get( '/.well-known/ucp' );
		$profile  = null !== $response && 200 === $response['status'] ? json_decode( $response['body'], true ) : null;
		return is_array( $profile ) && is_array( $profile['ucp'] ?? null ) ? $profile : null;
	}

	/**
	 * The UCP version the served profile declares when it is older than WooCommerce's, or '' when it
	 * isn't a date like 2026-04-08 or isn't older, so the message never calls a newer version older.
	 *
	 * @param StoreResponses $responses Store responses.
	 */
	private static function served_version( StoreResponses $responses ): string {
		$version = self::served_profile( $responses )['ucp']['version'] ?? '';
		return is_string( $version ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $version ) && strcmp( $version, UcpUtils::VERSION ) < 0 ? $version : '';
	}

	/**
	 * Whether the served profile declares the UCP version WooCommerce implements. Null when no
	 * profile is served, which the ucp_profile check reports.
	 *
	 * @param StoreResponses $responses Store responses.
	 */
	private static function profile_version_matches( StoreResponses $responses ): ?bool {
		$profile = self::served_profile( $responses );
		return null === $profile ? null : UcpUtils::VERSION === ( $profile['ucp']['version'] ?? null );
	}

	/**
	 * Whether the served profile declares a capability. Null when no profile is served.
	 *
	 * @param StoreResponses $responses  Store responses.
	 * @param string         $capability Capability name.
	 */
	private static function profile_declares( StoreResponses $responses, string $capability ): ?bool {
		$profile = self::served_profile( $responses );
		return null === $profile ? null : ! empty( $profile['ucp']['capabilities'][ $capability ] );
	}

	/**
	 * Whether an offer of the Product items has a property.
	 *
	 * @param array<int, array<string, mixed>> $products Product items.
	 * @param string                           $property Offer property.
	 */
	private static function offer_has( array $products, string $property ): bool {
		foreach ( self::offers( $products ) as $offer ) {
			if ( ! empty( $offer[ $property ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the product page names a returns policy for the whole store: WooCommerce adds it to an
	 * OnlineStore item there once a refund and returns page is chosen, and SEO plugins may add it to
	 * their Organization item.
	 *
	 * @param StoreResponses $responses Store responses.
	 */
	private static function store_has_return_policy( StoreResponses $responses ): bool {
		$page = $responses->product_page();
		if ( null === $page ) {
			return false;
		}
		foreach ( JsonLd::items( $page['body'], ...self::ORGANIZATION_TYPES ) as $store ) {
			if ( ! empty( $store['hasMerchantReturnPolicy'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether WooCommerce would print shipping details for the scanned product: a simple product with a
	 * price that needs shipping (the conditions in WC_Structured_Data::generate_product_data()), on a store
	 * ShippingDestinations can describe. False when the store has no zone with a delivery method other than
	 * local pickup, which the merchant can fix. Null when WooCommerce wouldn't print them for another reason:
	 * a variable product, shipping off, a zone criteria filter, or zones it can't describe.
	 *
	 * @param StoreResponses $responses Store responses.
	 */
	private static function ships( StoreResponses $responses ): ?bool {
		$product = $responses->product();
		if ( null !== $product && ( '' === $product->get_price() || ! $product->is_type( ProductType::SIMPLE ) || ! $product->needs_shipping() ) ) {
			return null;
		}
		if ( ! wc_shipping_enabled() || has_filter( 'woocommerce_get_zone_criteria' ) ) {
			return null;
		}
		if ( ! self::has_delivery_method() ) {
			return false;
		}
		return array() !== wc_get_container()->get( ShippingDestinations::class )->get_shipping_details() ? true : null;
	}

	/**
	 * Whether a shipping zone, "Rest of the world" included, has an enabled method other than local pickup,
	 * the methods ShippingDestinations describes.
	 */
	private static function has_delivery_method(): bool {
		$zones    = \WC_Shipping_Zones::get_shipping_zones();
		$zones[0] = new \WC_Shipping_Zone( 0 );
		foreach ( $zones as $zone ) {
			foreach ( $zone->get_shipping_methods( true ) as $method ) {
				if ( $method instanceof \WC_Shipping_Method && 'local_pickup' !== $method->id && ! $method->supports( 'local-pickup' ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * The Product items and the variants a ProductGroup lists in hasVariant. A variable product
	 * printed as a ProductGroup carries its offers and buy actions on the variants, not the group.
	 *
	 * @param array<int, array<string, mixed>> $products Product items.
	 * @return array<int, array<string, mixed>>
	 */
	private static function with_variants( array $products ): array {
		$items = $products;
		foreach ( $products as $product ) {
			array_push( $items, ...self::as_list( $product['hasVariant'] ?? null ) );
		}
		return $items;
	}

	/**
	 * The product's own items, including a variant listed separately and linked with isVariantOf.
	 *
	 * @param array<int, array<string, mixed>> $products Product items.
	 * @param \WC_Product                      $product  The product of the page.
	 * @return array<int, array<string, mixed>>
	 */
	private static function identifier_items( array $products, \WC_Product $product ): array {
		$own = self::own_items( $products, $product );
		return self::with_variants( self::with_referenced_variants( array_merge( $own, self::variants_of( $own, $products ) ), $products ) );
	}

	/**
	 * Replace a hasVariant entry that is only an @id with the Product node that id names.
	 *
	 * @param array<int, array<string, mixed>> $items     Selected items.
	 * @param array<int, array<string, mixed>> $products Every Product item on the page.
	 * @return array<int, array<string, mixed>>
	 */
	private static function with_referenced_variants( array $items, array $products ): array {
		$by_id = array();
		foreach ( $products as $item ) {
			$id = $item['@id'] ?? null;
			if ( is_string( $id ) && '' !== $id ) {
				$by_id[ self::comparable_url( $id ) ] = $item;
			}
		}
		foreach ( $items as $index => $item ) {
			$variants = array();
			foreach ( self::as_list( $item['hasVariant'] ?? null ) as $variant ) {
				$id = $variant['@id'] ?? null;
				if ( ! is_string( $id ) || '' === $id || array() !== array_diff( array_keys( $variant ), array( '@id', '@type' ) ) ) {
					$variants[] = $variant;
					continue;
				}
				$key        = self::comparable_url( $id );
				$variants[] = $by_id[ $key ] ?? $variant;
			}
			if ( array() !== $variants ) {
				$items[ $index ]['hasVariant'] = $variants;
			}
		}
		return $items;
	}

	/**
	 * Items that say they are a variant of one of the selected items.
	 *
	 * @param array<int, array<string, mixed>> $own      Selected items.
	 * @param array<int, array<string, mixed>> $products Every Product item on the page.
	 * @return array<int, array<string, mixed>>
	 */
	private static function variants_of( array $own, array $products ): array {
		$ids = array();
		foreach ( $own as $item ) {
			if ( is_string( $item['@id'] ?? null ) && '' !== $item['@id'] ) {
				$ids[ self::comparable_url( $item['@id'] ) ] = true;
			}
		}
		if ( array() === $ids ) {
			return array();
		}
		$linked = array();
		foreach ( $products as $item ) {
			foreach ( self::variant_of_ids( $item ) as $id ) {
				if ( isset( $ids[ self::comparable_url( $id ) ] ) ) {
					$linked[] = $item;
					break;
				}
			}
		}
		return $linked;
	}

	/**
	 * Identifiers an item's isVariantOf property gives.
	 *
	 * @param array<string, mixed> $item Product item.
	 * @return array<int, string>
	 */
	private static function variant_of_ids( array $item ): array {
		$of = $item['isVariantOf'] ?? null;
		if ( is_string( $of ) ) {
			return '' === $of ? array() : array( $of );
		}
		$ids = array();
		foreach ( self::as_list( $of ) as $one ) {
			if ( is_string( $one['@id'] ?? null ) && '' !== $one['@id'] ) {
				$ids[] = $one['@id'];
			}
		}
		return $ids;
	}

	/**
	 * Whether a Product item, a variant or one of their offers has a BuyAction potentialAction.
	 * Null without one when WooCommerce wouldn't print it: it links only a simple product, or a chosen
	 * variation, that can be bought now (the conditions of WC_Structured_Data::get_product_checkout_url()),
	 * and prints no offer at all for a product without a price.
	 *
	 * @param array<int, array<string, mixed>> $products Product items.
	 * @param \WC_Product|null                 $scanned  The scanned product.
	 */
	private static function has_buy_action( array $products, ?\WC_Product $scanned = null ): ?bool {
		foreach ( self::with_variants( $products ) as $product ) {
			$items = array_merge( array( $product ), self::as_list( $product['offers'] ?? null ) );
			foreach ( $items as $item ) {
				foreach ( self::as_list( $item['potentialAction'] ?? null ) as $action ) {
					if ( in_array( 'BuyAction', (array) ( $action['@type'] ?? array() ), true ) ) {
						return true;
					}
				}
			}
		}
		if ( null !== $scanned && ( '' === $scanned->get_price() || ! $scanned->is_type( ProductType::SIMPLE ) || ( ! $scanned->is_visible() && CatalogVisibility::SEARCH !== $scanned->get_catalog_visibility() ) || ! $scanned->is_publicly_viewable() || ! $scanned->is_purchasable() || ! $scanned->is_in_stock() || ! $scanned->has_enough_stock( 1 ) ) ) {
			return null;
		}
		return false;
	}

	/**
	 * Whether catalog search, the route agents call, answers with JSON. The endpoint is the one the
	 * served profile names, or WooCommerce's when the profile isn't served. The body is empty, so
	 * WooCommerce refuses it with a JSON 400: a query or a filter is required. That 400 means the
	 * route answered. A firewall or plugin that blocks the route blocks this request too.
	 *
	 * @param StoreResponses $responses Store responses.
	 */
	private static function ucp_endpoint_answers( StoreResponses $responses ): ?bool {
		$url = self::catalog_search_url( $responses );
		// Read before sending: a search that times out can stop the scan's later requests, and it was still sent.
		$sent           = $responses->can_request( $url );
		$first_response = $responses->post_json( $url, array() );
		$first          = self::endpoint_answer( $first_response );
		// Only the search's last try says whether it timed out: not the profile read that names the endpoint,
		// nor a first try the retry got an answer after. So nothing below reads the profile again.
		$responses->forget_timeout_read();
		// Asked once more before it fails, so one slow or briefly refused request doesn't mark AI shopping as broken.
		$answer = true === $first ? true : self::endpoint_answer( $responses->post_json_again( $url, array() ) );
		if ( $sent ) {
			// The first answer is read before the retry replaces it, so a recovery still says what was in the way.
			$first_seen = self::seen_from( $first_response );
			$recovered  = true === $answer && true !== $first ? $first_seen : '';
			$seen       = true === $answer ? '' : self::seen_from( $responses->post_json( $url, array() ) );
			self::count_search_answer( $first, $answer, $seen, $recovered );
		}
		return $answer;
	}

	/**
	 * Add one catalog search check to the running counts the tracker snapshot sends, so we can see
	 * how often stores fail it, and whether the retry helps.
	 *
	 * @param bool|null $first     The first answer: true when it was the JSON, null when the store didn't answer.
	 * @param bool|null $answer    The result after the retry.
	 * @param string    $seen      What the store last answered, such as `403 text/html`, when the check didn't pass.
	 * @param string    $recovered What the first try answered when the retry got past it.
	 */
	private static function count_search_answer( ?bool $first, ?bool $answer, string $seen, string $recovered ): void {
		$counts          = self::search_counts();
		$counts['since'] = '' === $counts['since'] ? gmdate( 'Y-m-d' ) : $counts['since'];
		++$counts['checks'];
		if ( true !== $first ) {
			++$counts['first_try_failed'];
		}
		if ( false === $answer ) {
			++$counts['failed'];
		} elseif ( null === $answer ) {
			++$counts['no_answer'];
		}
		$today = gmdate( 'Y-m-d' );
		if ( '' !== $seen ) {
			$counts['last_seen']    = $seen;
			$counts['last_seen_on'] = $today;
		}
		if ( '' !== $recovered ) {
			$counts['last_recovered']    = $recovered;
			$counts['last_recovered_on'] = $today;
		}
		update_option( self::SEARCH_COUNTS_OPTION, $counts, false );
	}

	/**
	 * Running counts of catalog search checks since `since`. `first_try_failed` includes `failed`
	 * and `no_answer` (a 5xx or none, shown as couldn't check). The retry recovered
	 * `first_try_failed - failed - no_answer`. `last_seen` / `last_seen_on` are what the store last
	 * answered when one didn't pass, and the day. `last_recovered` / `last_recovered_on` are what the
	 * first try answered when the retry got past it, and the day.
	 *
	 * @since 11.4.0
	 *
	 * @return array{since:string,checks:int,first_try_failed:int,failed:int,no_answer:int,last_seen:string,last_seen_on:string,last_recovered:string,last_recovered_on:string}
	 */
	public static function search_counts(): array {
		$stored = get_option( self::SEARCH_COUNTS_OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		return array(
			'since'             => is_string( $stored['since'] ?? null ) ? $stored['since'] : '',
			'checks'            => (int) ( $stored['checks'] ?? 0 ),
			'first_try_failed'  => (int) ( $stored['first_try_failed'] ?? 0 ),
			'failed'            => (int) ( $stored['failed'] ?? 0 ),
			'no_answer'         => (int) ( $stored['no_answer'] ?? 0 ),
			'last_seen'         => is_string( $stored['last_seen'] ?? null ) ? $stored['last_seen'] : '',
			'last_seen_on'      => is_string( $stored['last_seen_on'] ?? null ) ? $stored['last_seen_on'] : '',
			'last_recovered'    => is_string( $stored['last_recovered'] ?? null ) ? $stored['last_recovered'] : '',
			'last_recovered_on' => is_string( $stored['last_recovered_on'] ?? null ) ? $stored['last_recovered_on'] : '',
		);
	}

	/**
	 * Catalog search on the endpoint the served profile names, or WooCommerce's when it isn't served.
	 *
	 * @param StoreResponses $responses Store responses.
	 */
	private static function catalog_search_url( StoreResponses $responses ): string {
		return untrailingslashit( self::ucp_endpoint( $responses ) ?? rest_url( 'wc/ucp/v1' ) ) . '/catalog/search';
	}

	/**
	 * The status and content type of the last answer from catalog search, such as `403 text/html`,
	 * so a failed check says what was in the way. Only a known media type is kept. Empty when the store didn't answer.
	 *
	 * @param StoreResponses $responses Store responses.
	 */
	private static function search_seen( StoreResponses $responses ): string {
		return self::seen_from( $responses->post_json( self::catalog_search_url( $responses ), array() ) );
	}

	/**
	 * Status and content type from one catalog search answer, such as `403 text/html`. Only a known
	 * media type is kept. Empty when there was no answer.
	 *
	 * @param array{status:int,body:string,headers:array<string,string>,truncated:bool}|null $response Response.
	 */
	private static function seen_from( ?array $response ): string {
		if ( null === $response ) {
			return '';
		}
		$type = strtolower( trim( explode( ';', (string) ( $response['headers']['content-type'] ?? '' ) )[0] ) );
		$type = sanitize_text_field( $type );
		if ( ! in_array( $type, array( 'text/html', 'text/plain', 'application/json', 'application/problem+json' ), true ) ) {
			$type = '';
		}
		return trim( $response['status'] . ' ' . $type );
	}

	/**
	 * Whether one answer from catalog search is its JSON, or null when the store didn't answer.
	 *
	 * @param array{status:int,body:string,headers:array<string,string>,truncated:bool}|null $response Response.
	 */
	private static function endpoint_answer( ?array $response ): ?bool {
		if ( null === $response || $response['status'] >= 500 ) {
			return null;
		}
		$json = is_array( json_decode( $response['body'], true ) );
		return $json && ( 200 === $response['status'] || 400 === $response['status'] );
	}

	/**
	 * The number in a JSON-LD price, or null when it isn't one. `10,00`, `99.00 USD`, `R$ 10,00` and `EUR 10,-` count.
	 * A dot or slash in the currency, as in `S/.` or `kr.`, is not part of the number.
	 *
	 * @param mixed $value Price value.
	 */
	private static function price_amount( $value ): ?float {
		if ( is_int( $value ) || is_float( $value ) ) {
			return is_finite( $value ) ? (float) $value : null;
		}
		if ( ! is_string( $value ) ) {
			return null;
		}
		$chars = self::amount_characters( $value );
		if ( null === $chars ) {
			return null;
		}
		// "10,-" and "10.-" are zero cents. The dash is not a minus sign.
		$count = count( $chars );
		if ( $count >= 2 && '-' === $chars[ $count - 1 ] && ( ',' === $chars[ $count - 2 ] || '.' === $chars[ $count - 2 ] ) ) {
			array_pop( $chars );
		}
		$kept  = str_replace( "'", '', implode( '', $chars ) );
		$comma = strrpos( $kept, ',' );
		$dot   = strrpos( $kept, '.' );
		if ( false !== $comma && false !== $dot ) {
			$decimal   = $dot > $comma ? '.' : ',';
			$thousands = '.' === $decimal ? ',' : '.';
			$kept      = str_replace( $decimal, '.', str_replace( $thousands, '', $kept ) );
		} elseif ( false !== $comma && strlen( $kept ) - $comma - 1 <= 2 ) {
			$kept = str_replace( ',', '.', $kept );
		} else {
			$kept = str_replace( ',', '', $kept );
		}
		return is_numeric( $kept ) ? (float) $kept : null;
	}

	/**
	 * Whether a JSON-LD price is a number, or text that is one with an optional currency symbol or code
	 * (`10.00`, `10,00`, `$10`, `R$ 10,00`, `US$10`, `S/. 10`, `EUR 10,-`, `10,00 kr.`). A trailing
	 * `,-` or `.-` means zero cents. Text such as `call 555` is not a price.
	 *
	 * @param mixed $value Price value.
	 */
	private static function has_price_amount( $value ): bool {
		if ( is_int( $value ) || is_float( $value ) ) {
			return is_finite( $value );
		}
		return is_string( $value ) && null !== self::amount_characters( $value );
	}

	/**
	 * The amount characters of a price, currency removed from either end. Null when it isn't a price.
	 *
	 * @param string $value Price text.
	 * @return array<int, string>|null
	 */
	private static function amount_characters( string $value ): ?array {
		$chars = self::price_characters( $value );
		if ( array() === $chars ) {
			return null;
		}
		$chars = self::without_leading_currency( $chars );
		$chars = array_reverse( self::without_leading_currency( array_reverse( $chars ) ) );
		return self::characters_are_amount( $chars ) ? $chars : null;
	}

	/**
	 * Characters of a price, without the spaces a store uses between the amount and the currency.
	 *
	 * @param string $value Price text.
	 * @return array<int, string>
	 */
	private static function price_characters( string $value ): array {
		$chars = mb_str_split( $value );
		if ( ! is_array( $chars ) ) {
			return array();
		}
		$kept = array();
		foreach ( $chars as $char ) {
			if ( ' ' === $char || "\t" === $char || "\n" === $char || "\r" === $char || "\u{00A0}" === $char || "\u{2009}" === $char || "\u{202F}" === $char ) {
				continue;
			}
			$kept[] = $char;
		}
		return $kept;
	}

	/**
	 * Drop one currency token from the front. A token is currency symbols and up to three letters,
	 * plus the "." and "/" in abbreviations such as "kr." and "S/.". A longer word, such as "call", stays.
	 *
	 * @param array<int, string> $chars Characters.
	 * @return array<int, string>
	 */
	private static function without_leading_currency( array $chars ): array {
		$letters = 0;
		$marked  = false;
		$taken   = 0;
		foreach ( $chars as $char ) {
			$kind = self::price_char_kind( $char );
			if ( 'letter' === $kind ) {
				++$letters;
				if ( $letters > 3 ) {
					return $chars;
				}
				$marked = true;
				++$taken;
				continue;
			}
			if ( 'symbol' === $kind ) {
				$marked = true;
				++$taken;
				continue;
			}
			// "." and "/" only belong to a token that also has a letter or a symbol, so "10.00" is left whole.
			if ( 'mark' === $kind ) {
				++$taken;
				continue;
			}
			break;
		}
		return $marked ? array_slice( $chars, $taken ) : $chars;
	}

	/**
	 * Whether a character is part of a currency token: a letter, a currency symbol, or "." or "/".
	 *
	 * Currency symbols have no other test than Unicode's Sc category.
	 *
	 * @param string $char One character.
	 * @return string 'letter', 'symbol', 'mark' or ''.
	 */
	private static function price_char_kind( string $char ): string {
		if ( '.' === $char || '/' === $char ) {
			return 'mark';
		}
		if ( 1 === strlen( $char ) ) {
			$byte = ord( $char );
			if ( ( $byte >= 65 && $byte <= 90 ) || ( $byte >= 97 && $byte <= 122 ) ) {
				return 'letter';
			}
			return '$' === $char ? 'symbol' : '';
		}
		return 1 === preg_match( '/^\p{Sc}$/u', $char ) ? 'symbol' : '';
	}

	/**
	 * Whether the characters are a number, with "," or "." as a separator and an optional leading minus.
	 * A trailing ",-" or ".-" means zero cents. A dash anywhere else is not an amount.
	 *
	 * @param array<int, string> $chars Characters.
	 * @return bool
	 */
	private static function characters_are_amount( array $chars ): bool {
		if ( array() !== $chars && '-' === $chars[0] ) {
			array_shift( $chars );
		}
		$count = count( $chars );
		if ( $count >= 2 && '-' === $chars[ $count - 1 ] && ( ',' === $chars[ $count - 2 ] || '.' === $chars[ $count - 2 ] ) ) {
			array_pop( $chars );
			array_pop( $chars );
		}
		if ( array() === $chars ) {
			return false;
		}
		foreach ( $chars as $char ) {
			if ( ! ctype_digit( $char ) && '.' !== $char && ',' !== $char && "'" !== $char ) {
				return false;
			}
		}
		$last = count( $chars ) - 1;
		return ctype_digit( $chars[0] ) && ctype_digit( $chars[ $last ] );
	}

	/**
	 * A JSON-LD value that may be one object or a list of them, as a list of objects.
	 *
	 * @param mixed $value Value.
	 * @return array<int, array<string, mixed>>
	 */
	private static function as_list( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		return array_values( array_filter( wp_is_numeric_array( $value ) ? $value : array( $value ), 'is_array' ) );
	}

	/**
	 * A JSON-LD property that may repeat, as a list of its values.
	 *
	 * @param mixed $value The property.
	 * @return array<int, mixed>
	 */
	private static function values( $value ): array {
		return is_array( $value ) && wp_is_numeric_array( $value ) ? $value : array( $value );
	}

	/**
	 * Whether a body is a sitemap or a sitemap index, not a page.
	 *
	 * @param string $body Response body.
	 */
	private static function is_sitemap( string $body ): bool {
		return 1 === preg_match( '#<(urlset|sitemapindex)[\s>]#i', $body );
	}

	/**
	 * Whether a sitemap index names a product sitemap (product-sitemap.xml,
	 * wp-sitemap-posts-product-1.xml, or ?sitemap-subtype=product), or a urlset lists a product page.
	 * A category sitemap and a page that isn't a sitemap never count.
	 *
	 * @param string $xml Sitemap body.
	 */
	private static function names_products( string $xml ): bool {
		if ( ! self::is_sitemap( $xml ) ) {
			return false;
		}
		if ( 1 === preg_match( '#<loc>[^<]*(?:product-sitemap|wp-sitemap-posts-product-)[^<]*\.xml\s*</loc>#i', $xml ) ) {
			return true;
		}
		if ( '' === (string) get_option( 'permalink_structure' ) && self::plain_permalink_names_products( $xml ) ) {
			return true;
		}
		// The fixed part of the product base, before a tag such as %product_cat%.
		$base = trim( (string) strtok( (string) ( wc_get_permalink_structure()['product_base'] ?? '' ), '%' ), '/' );
		return '' !== $base && 1 === preg_match( '#<loc>[^<]*/' . preg_quote( $base, '#' ) . '/[^<]+</loc>#i', $xml );
	}

	/**
	 * Whether a plain-permalink sitemap names products. The product sitemap's subtype is
	 * `product`, and a product page has a `product` query argument, in any position.
	 *
	 * @param string $xml Sitemap body.
	 */
	private static function plain_permalink_names_products( string $xml ): bool {
		foreach ( self::loc_urls( $xml ) as $url ) {
			$query = wp_parse_url( $url, PHP_URL_QUERY );
			if ( ! is_string( $query ) || '' === $query ) {
				continue;
			}
			$args = array();
			wp_parse_str( $query, $args );
			$subtype = $args['sitemap-subtype'] ?? '';
			$product = $args['product'] ?? '';
			if ( ( is_string( $subtype ) && 'product' === $subtype ) || ( is_string( $product ) && '' !== $product ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The page's robots meta tags and X-Robots-Tag header in lowercase, rules for one crawler included.
	 *
	 * @param string                $html    Page HTML.
	 * @param array<string, string> $headers Response headers.
	 */
	private static function robots_rules( string $html, array $headers ): string {
		// googlebot-news contains "bot" without ending in it. "robots" does too.
		$rules   = PageMarkup::meta( $html, 'name', static fn( string $name ): bool => str_contains( $name, 'bot' ) );
		$rules[] = $headers['x-robots-tag'] ?? '';
		return strtolower( implode( ', ', $rules ) );
	}

	/**
	 * Whether robots rules ask crawlers not to index the page. `none` as the value of
	 * max-image-preview, max-snippet, max-video-preview or unavailable_after does not.
	 *
	 * @param string $rules Lowercase robots rules.
	 */
	private static function restricts_indexing( string $rules ): bool {
		$blocking = array( 'noindex', 'none' );
		$valued   = array( 'max-image-preview', 'max-snippet', 'max-video-preview', 'unavailable_after' );
		foreach ( explode( ',', $rules ) as $directive ) {
			$directive = trim( $directive );
			if ( '' === $directive ) {
				continue;
			}
			$colon = strpos( $directive, ':' );
			if ( false === $colon ) {
				// A comma is the usual separator; "noindex nofollow" is the same pair written with a space.
				foreach ( explode( ' ', str_replace( "\t", ' ', $directive ) ) as $token ) {
					if ( in_array( $token, $blocking, true ) ) {
						return true;
					}
				}
				continue;
			}
			$name  = trim( substr( $directive, 0, $colon ) );
			$value = trim( substr( $directive, $colon + 1 ) );
			if ( in_array( $name, $valued, true ) ) {
				continue;
			}
			if ( in_array( $name, $blocking, true ) || in_array( $value, $blocking, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The home, shop and product page URLs a visitor would open first; shop and product only when the store has them.
	 *
	 * @param StoreResponses $responses Store responses.
	 * @return string[]
	 */
	private static function store_page_urls( StoreResponses $responses ): array {
		$product = $responses->product();
		$shop    = wc_get_page_permalink( 'shop', '' );
		$query   = wp_parse_url( $shop, PHP_URL_QUERY );
		$args    = array();
		if ( is_string( $query ) ) {
			wp_parse_str( $query, $args );
		}
		// wc_template_redirect sends /?page_id=<shop> to the product archive. A front page, a filtered permalink, or a missing page has no page_id, so it stays.
		$page_id = isset( $args['page_id'] ) && is_scalar( $args['page_id'] ) ? (int) $args['page_id'] : 0;
		if ( 0 < $page_id && wc_get_page_id( 'shop' ) === $page_id && '' === (string) get_option( 'permalink_structure' ) ) {
			$archive = get_post_type_archive_link( 'product' );
			if ( is_string( $archive ) && '' !== $archive ) {
				$shop = $archive;
			}
		}
		return array_values( array_filter( array( home_url( '/' ), $shop, null === $product ? '' : (string) $product->get_permalink() ) ) );
	}

	/**
	 * Whether the home, shop and product page open without sending the visitor to sign in.
	 * False when one redirects to wp-login.php or My account. A 401 or 403 is couldn't check:
	 * a firewall or security plugin can refuse the store's request to itself. Null when one
	 * couldn't be loaded and none redirected to sign in.
	 *
	 * @param StoreResponses $responses Store responses.
	 */
	private function pages_public( StoreResponses $responses ): ?bool {
		$unknown = false;
		$account = (string) wp_parse_url( wc_get_page_permalink( 'myaccount', '' ), PHP_URL_PATH );
		foreach ( self::store_page_urls( $responses ) as $url ) {
			$response = $responses->get( $url );
			$followed = $responses->redirects( $url );
			if ( self::sign_in_path( $followed['stopped_at'], $account ) || self::sign_in_path( $followed['final_url'], $account ) ) {
				return false;
			}
			if ( null === $response || self::blocked( $response['status'] ) ) {
				$unknown = true;
			}
		}
		return $unknown ? null : true;
	}

	/**
	 * Whether a URL is the sign-in page or wp-login.php.
	 *
	 * @param string $url     URL, or '' when there is none.
	 * @param string $account Path of the My Account page.
	 */
	private static function sign_in_path( string $url, string $account ): bool {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		return '' !== $path && ( str_ends_with( $path, '/wp-login.php' ) || ( '' !== $account && '/' !== $account && untrailingslashit( $path ) === untrailingslashit( $account ) ) );
	}

	/**
	 * Whether a sitemap the store serves has lastmod dates, in the index or in a child sitemap on this host.
	 *
	 * @param StoreResponses $responses Store responses.
	 */
	private function sitemap_has_lastmod( StoreResponses $responses ): ?bool {
		return $this->sitemap_matches(
			$responses,
			static fn( string $xml ): bool => false !== stripos( $xml, '<lastmod' )
		);
	}

	/**
	 * Whether the page links to an RSS or Atom feed with a link tag.
	 *
	 * @param string $html Page HTML.
	 */
	private static function has_feed_link( string $html ): bool {
		$tags = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( array( 'tag_name' => 'link' ) ) ) {
			$rel  = strtolower( (string) $tags->get_attribute( 'rel' ) );
			$type = strtolower( trim( (string) $tags->get_attribute( 'type' ) ) );
			if ( in_array( 'alternate', explode( ' ', (string) preg_replace( '/\s+/', ' ', $rel ) ), true ) && in_array( $type, array( 'application/rss+xml', 'application/atom+xml' ), true ) && '' !== trim( (string) $tags->get_attribute( 'href' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the page's html element has a lang attribute and the page declares its encoding,
	 * in a meta tag or the Content-Type header.
	 *
	 * @param string                $html    Page HTML.
	 * @param array<string, string> $headers Response headers.
	 */
	private static function has_lang_and_charset( string $html, array $headers ): bool {
		$tags    = new \WP_HTML_Tag_Processor( $html );
		$lang    = $tags->next_tag( array( 'tag_name' => 'html' ) ) && '' !== trim( (string) $tags->get_attribute( 'lang' ) );
		$charset = false !== stripos( $headers['content-type'] ?? '', 'charset=' );
		$tags    = new \WP_HTML_Tag_Processor( $html );
		while ( ! $charset && $tags->next_tag( array( 'tag_name' => 'meta' ) ) ) {
			$charset = null !== $tags->get_attribute( 'charset' ) || false !== stripos( (string) $tags->get_attribute( 'content' ), 'charset=' );
		}
		return $lang && $charset;
	}

	/**
	 * Whether every image has an alt attribute. An empty alt marks a decorative image and counts;
	 * images hidden from assistive technology don't need one, nor do templates whose alt a script
	 * fills in, such as the Mini-Cart block's empty item images.
	 *
	 * @param string $html Page HTML.
	 */
	private static function images_have_alt( string $html ): bool {
		$tags     = new \WP_HTML_Tag_Processor( $html );
		$noscript = 0;
		while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			if ( 'NOSCRIPT' === $tags->get_tag() ) {
				$noscript = max( 0, $noscript + ( $tags->is_tag_closer() ? -1 : 1 ) );
				continue;
			}
			if ( 'IMG' !== $tags->get_tag() || $noscript > 0 || null !== $tags->get_attribute( 'alt' ) ) {
				continue;
			}
			// A tracking pixel or an image hidden from assistive technology needs no alt.
			$pixel  = '1' === (string) $tags->get_attribute( 'width' ) && '1' === (string) $tags->get_attribute( 'height' );
			$hidden = 'true' === strtolower( (string) $tags->get_attribute( 'aria-hidden' ) ) || in_array( strtolower( (string) $tags->get_attribute( 'role' ) ), array( 'presentation', 'none' ), true );
			$bound  = null !== $tags->get_attribute( 'data-wp-bind--alt' );
			if ( ! $pixel && ! $hidden && ! $bound ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * How many tags of a name the page has.
	 *
	 * @param string $html Page HTML.
	 * @param string $name Tag name.
	 */
	private static function count_tags( string $html, string $name ): int {
		$tags  = new \WP_HTML_Tag_Processor( $html );
		$count = 0;
		while ( $tags->next_tag( array( 'tag_name' => $name ) ) ) {
			++$count;
		}
		return $count;
	}

	/**
	 * Whether the page gives the product a valid GTIN, from WooCommerce or any other source. When it doesn't, a
	 * failure only when WooCommerce would have printed one, the product's own valid GTIN field. A barcode kept
	 * only in a plugin field is not printed, so this stays null; missing_gtin passes that product, as it reads the plugin field.
	 *
	 * @param array<int, array<string, mixed>> $products Product items.
	 * @param \WC_Product|null                 $product  The product of the page.
	 */
	private static function served_gtin_ok( array $products, ?\WC_Product $product ): ?bool {
		if ( null === $product || ! ProductFields::needs_identifiers( $product ) ) {
			return null;
		}
		foreach ( self::served_gtins( self::identifier_items( $products, $product ) ) as $gtin ) {
			if ( ProductFields::is_valid_gtin( $gtin ) ) {
				return true;
			}
		}
		// WooCommerce prints the product's own GTIN field on its page, never a variation's or a barcode plugin's.
		$own = (string) preg_replace( '/\D/', '', (string) $product->get_global_unique_id() );
		return ProductFields::is_valid_gtin( $own ) ? false : null;
	}

	/**
	 * GTINs the Product items and their offers give, digits only.
	 *
	 * @param array<int, array<string, mixed>> $products Product items.
	 * @return array<int, string>
	 */
	private static function served_gtins( array $products ): array {
		$gtins = array();
		// The caller already included variants. Expanding hasVariant again only repeats them.
		foreach ( array_merge( $products, self::offers_of( $products ) ) as $item ) {
			foreach ( array( 'gtin', 'gtin8', 'gtin12', 'gtin13', 'gtin14' ) as $key ) {
				foreach ( self::values( $item[ $key ] ?? null ) as $value ) {
					$gtin = is_string( $value ) || is_int( $value ) ? (string) preg_replace( '/\D/', '', (string) $value ) : '';
					if ( '' !== $gtin ) {
						$gtins[] = $gtin;
					}
				}
			}
		}
		return array_values( array_unique( $gtins ) );
	}

	/**
	 * Whether the page gives a brand, from WooCommerce or any other source. When it doesn't, a failure only when
	 * WooCommerce would have printed one: it prints the product's first WooCommerce brand. A brand kept in an
	 * attribute or another plugin's taxonomy isn't printed by WooCommerce, so its absence is null, not a conflict.
	 *
	 * @param array<int, array<string, mixed>> $products Product items.
	 * @param \WC_Product|null                 $product  The product of the page.
	 */
	private static function served_brand_ok( array $products, ?\WC_Product $product ): ?bool {
		if ( null === $product ) {
			return null;
		}
		foreach ( self::identifier_items( $products, $product ) as $item ) {
			foreach ( self::values( $item['brand'] ?? null ) as $brand ) {
				$name = is_array( $brand ) ? ( $brand['name'] ?? null ) : $brand;
				if ( is_string( $name ) && '' !== trim( $name ) ) {
					return true;
				}
			}
		}
		if ( ! taxonomy_exists( 'product_brand' ) ) {
			return null;
		}
		$terms = get_the_terms( $product->get_id(), 'product_brand' );
		return is_array( $terms ) && array() !== $terms ? false : null;
	}

	/**
	 * The Product items that are this product: the ones that name it, or, when none does, the ones whose
	 * url or @id is its permalink. An upsell that matches neither is left out.
	 *
	 * @param array<int, array<string, mixed>> $products Product items.
	 * @param \WC_Product                      $product  The product of the page.
	 * @return array<int, array<string, mixed>>
	 */
	private static function own_items( array $products, \WC_Product $product ): array {
		$named = self::naming( $products, $product );
		if ( array() !== $named ) {
			return $named;
		}
		$permalink = (string) $product->get_permalink();
		return array_values(
			array_filter(
				$products,
				static function ( array $item ) use ( $permalink ): bool {
					foreach ( array( 'url', '@id' ) as $key ) {
						$value = $item[ $key ] ?? null;
						if ( is_string( $value ) && self::same_page( $value, $permalink ) ) {
							return true;
						}
					}
					return false;
				}
			)
		);
	}

	/**
	 * Whether a JSON-LD url or @id points at this product's permalink. A fragment after # is ignored.
	 *
	 * @param string $value     url or @id.
	 * @param string $permalink Product permalink.
	 */
	private static function same_page( string $value, string $permalink ): bool {
		$hash = strpos( $value, '#' );
		if ( false !== $hash ) {
			$value = substr( $value, 0, $hash );
		}
		return '' !== $value && self::comparable_url( $value ) === self::comparable_url( $permalink );
	}

	/**
	 * A URL compared the way a served page can differ from the stored permalink: entities decoded, scheme and trailing slash dropped.
	 *
	 * @param string $url URL.
	 */
	private static function comparable_url( string $url ): string {
		$url   = html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$lower = strtolower( $url );
		foreach ( array( 'https:', 'http:' ) as $scheme ) {
			if ( str_starts_with( $lower, $scheme ) ) {
				$url = substr( $url, strlen( $scheme ) );
				break;
			}
		}
		return untrailingslashit( $url );
	}

	/**
	 * The Product items whose name is the product's.
	 *
	 * @param array<int, array<string, mixed>> $products Product items.
	 * @param \WC_Product                      $product  The product of the page.
	 * @return array<int, array<string, mixed>>
	 */
	private static function naming( array $products, \WC_Product $product ): array {
		$name = strtolower( trim( html_entity_decode( $product->get_name(), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		return array_values( array_filter( $products, static fn( array $item ): bool => is_string( $item['name'] ?? null ) && strtolower( trim( html_entity_decode( $item['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) === $name ) );
	}

	/**
	 * Whether a Product item names the product, and, for a product with one price, one of its own items
	 * offers that price with or without tax; a related product's offer at that price doesn't count.
	 * Offers without a price aren't judged here: product_offer_jsonld reports them.
	 *
	 * @param array<int, array<string, mixed>> $products Product items.
	 * @param \WC_Product|null                 $product  The product of the page.
	 */
	private static function schema_matches( array $products, ?\WC_Product $product ): ?bool {
		if ( null === $product ) {
			return null;
		}
		if ( array() === self::naming( $products, $product ) ) {
			return false;
		}
		if ( '' === $product->get_price() || $product->is_type( 'variable' ) ) {
			return true;
		}
		$prices   = array();
		$unparsed = false;
		foreach ( self::offers( self::own_items( $products, $product ) ) as $offer ) {
			$values = array( $offer['price'] ?? null, $offer['lowPrice'] ?? null );
			foreach ( self::as_list( $offer['priceSpecification'] ?? null ) as $specification ) {
				$type = (string) ( $specification['priceType'] ?? '' );
				// ListPrice is a price that is not the current one, such as the price before a sale.
				if ( 'ListPrice' === $type || str_ends_with( $type, '/ListPrice' ) ) {
					continue;
				}
				$values[] = $specification['price'] ?? null;
			}
			foreach ( $values as $price ) {
				if ( null === $price || '' === $price ) {
					continue;
				}
				$amount = self::price_amount( $price );
				if ( null === $amount ) {
					$unparsed = true;
					continue;
				}
				$prices[] = $amount;
			}
		}
		if ( array() === $prices ) {
			return $unparsed ? null : true;
		}
		$excl     = (float) wc_get_price_excluding_tax( $product );
		$expected = array(
			(float) $product->get_price(),
			(float) wc_get_price_including_tax( $product ),
			$excl,
			// Display paths split a price that includes tax as the cart does (round_tax).
			(float) wc_get_price_including_tax( $product, array( 'round_tax' => true ) ),
			(float) wc_get_price_excluding_tax( $product, array( 'round_tax' => true ) ),
		);
		// The page was served to one location; its tax may differ from the store's base rate.
		$rates = $product->is_taxable() ? \WC_Tax::get_rates_for_tax_class( $product->get_tax_class() ) : array();
		$rates = is_array( $rates ) ? $rates : array();
		foreach ( $rates as $rate ) {
			$expected[] = $excl * ( 1 + (float) $rate->tax_rate / 100 );
		}
		// WooCommerce prints the JSON-LD price rounded with wc_format_decimal(). With 0 decimals, 9.99 is served as 10.
		$decimals = wc_get_price_decimals();
		$printed  = array();
		foreach ( $expected as $amount ) {
			$printed[] = (float) wc_format_decimal( $amount, $decimals );
		}
		$expected = array_merge( $expected, $printed );
		foreach ( $prices as $price ) {
			foreach ( $expected as $amount ) {
				if ( abs( $price - $amount ) < 0.01 ) {
					return true;
				}
			}
		}
		// Several rates of one class can apply together, so a price that matches none of them stays unknown.
		return count( $rates ) > 1 ? null : false;
	}

	/**
	 * Whether the sampled product's page has its rating in its JSON-LD. A sampled product without
	 * ratings gives no answer. When no sampled product has ratings, the newest product with ratings
	 * is checked instead, and stays in focus so a failure names it. True when ratings are off or no
	 * product has any, since there is nothing to mark up.
	 *
	 * @param StoreResponses $responses Store responses.
	 */
	private function reviews_marked_up( StoreResponses $responses ): ?bool {
		// The passes below load no page. Without a product page the rest of the card couldn't run, so neither does this.
		if ( $this->without_product( $responses ) ) {
			return null;
		}
		if ( null === $responses->product_page() ) {
			return null;
		}
		// WooCommerce prints a rating only when ratings are on and the product has rated reviews; the rating count is stored per star, the average as a number.
		if ( ! wc_review_ratings_enabled() ) {
			return true;
		}
		$rated = static fn( \WC_Product $product ): bool => (float) $product->get_average_rating() > 0;
		if ( array() !== array_filter( $responses->products(), $rated ) ) {
			$product = $responses->product();
			return null !== $product && $rated( $product ) ? self::rating_marked_up( $responses ) : null;
		}
		// The fallback page is the same for every sampled page, so it is checked on the first pass only.
		$first = $responses->products()[0] ?? null;
		if ( null !== $first && $responses->product() !== $first ) {
			return null;
		}
		// wc_get_products() ignores meta_query, so the reviewed product is looked up as a post.
		// The same products the scan checks: Search results only included, Hidden left out.
		$ids     = get_posts(
			array(
				'post_type'        => 'product',
				'post_status'      => ProductStatus::PUBLISH,
				'has_password'     => false,
				'posts_per_page'   => 5,
				'fields'           => 'ids',
				'orderby'          => 'date',
				'order'            => 'DESC',
				'suppress_filters' => false,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Five rows, once per background scan.
				'tax_query'        => ProductScan::count_query( ProductScan::COUNT_AVAILABLE ),
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Five rows, once per background scan.
				'meta_query'       => array(
					array(
						'key'     => '_wc_average_rating',
						'value'   => 0,
						'compare' => '>',
						'type'    => 'DECIMAL',
					),
				),
			)
		);
		$product = null;
		foreach ( $ids as $id ) {
			$candidate = wc_get_product( (int) $id );
			// A product the scan checks, "Search results only" included.
			if ( $candidate instanceof \WC_Product && ProductScan::covers( $candidate ) ) {
				$product = $candidate;
				break;
			}
		}
		if ( null === $product ) {
			return true;
		}
		$responses->focus( $product );
		return self::rating_marked_up( $responses );
	}

	/**
	 * Whether the focused product's page has its rating in its JSON-LD. Null when the page didn't load, was cut off or has no Product items.
	 *
	 * @param StoreResponses $responses Store responses.
	 */
	private static function rating_marked_up( StoreResponses $responses ): ?bool {
		$page    = $responses->product_page();
		$product = $responses->product();
		if ( null === $page || null === $product ) {
			return null;
		}
		$items = JsonLd::items( $page['body'], 'Product', 'ProductGroup' );
		if ( array() === $items ) {
			return null;
		}
		foreach ( self::naming( $items, $product ) as $item ) {
			if ( ! empty( $item['aggregateRating'] ) || ! empty( $item['review'] ) ) {
				return true;
			}
		}
		// A cut-off page can hide the rating. That is "couldn't check", not "missing".
		return $page['truncated'] ? null : false;
	}

	/**
	 * The privacy policy and refund and returns pages the store set, when published: the pages the
	 * policy links check looks for. The same test as the setup steps (StoreConditions::is_policy_page()).
	 *
	 * @return int[]
	 */
	private static function policy_pages(): array {
		return array_values(
			array_filter(
				array_map(
					static fn( string $option ): int => (int) get_option( $option ),
					array( AgenticCommerceSettings::PRIVACY_PAGE_OPTION, AgenticCommerceSettings::REFUND_RETURNS_PAGE_OPTION )
				),
				array( StoreConditions::class, 'is_policy_page' )
			)
		);
	}

	/**
	 * Whether the home page links to the privacy policy and refund and returns pages the store set.
	 * Null when the page didn't load or neither page is set: the page checks report a missing page.
	 *
	 * @param array{status:int,body:string,headers:array<string,string>}|null $home Home page.
	 */
	private static function links_policy_pages( ?array $home ): ?bool {
		$pages = self::policy_pages();
		if ( null === $home || array() === $pages ) {
			return null;
		}
		$links = array();
		$tags  = new \WP_HTML_Tag_Processor( $home['body'] );
		while ( $tags->next_tag( array( 'tag_name' => 'a' ) ) ) {
			$links[] = (string) \WP_Http::make_absolute_url( (string) $tags->get_attribute( 'href' ), home_url( '/' ) );
		}
		foreach ( $pages as $id ) {
			$permalink = (string) get_permalink( $id );
			foreach ( $links as $link ) {
				if ( self::same_page( $link, $permalink ) ) {
					continue 2;
				}
			}
			return false;
		}
		return true;
	}

	/**
	 * The offers of the Product items, with those an AggregateOffer lists, one level down.
	 *
	 * @param array<int, array<string, mixed>> $products Product items.
	 * @return array<int, array<string, mixed>>
	 */
	private static function offers( array $products ): array {
		return self::offers_of( self::with_variants( $products ) );
	}

	/**
	 * The offers of these items, with those an AggregateOffer lists, one level down.
	 * Variants are not expanded: the caller includes them when it has them.
	 *
	 * @param array<int, array<string, mixed>> $items Product items.
	 * @return array<int, array<string, mixed>>
	 */
	private static function offers_of( array $items ): array {
		$offers = array();
		foreach ( $items as $item ) {
			array_push( $offers, ...self::as_list( $item['offers'] ?? null ) );
		}
		$nested = array();
		foreach ( $offers as $offer ) {
			array_push( $nested, ...self::as_list( $offer['offers'] ?? null ) );
		}
		return array_merge( $offers, $nested );
	}
}
