<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\AgentReadiness;

use Automattic\WooCommerce\Enums\ProductStatus;

defined( 'ABSPATH' ) || exit;

/**
 * Loads the store's own pages and files as a visitor who isn't logged in gets
 * them, for checks that read what the store returns rather than its settings.
 * Built once per scan; each URL is requested once and kept for the rest of it.
 *
 * Only URLs on the store's host are requested, and redirects are followed only
 * on that host. A response is null when the store could not be reached or is in
 * coming soon mode, so a check reports "couldn't check" instead of "missing".
 * When the home page can't be reached, the rest of the scan makes no more requests.
 * The first request that times out is sent once more with RETRY_TIMEOUT, in case the page
 * was only slow to build once. After MAX_TIMEOUTS timed out requests the scan makes no more,
 * so a slow store costs a few timeouts, not one per page. A check that read a page that timed
 * out can say so (timeout_was_read()).
 *
 * A product page is read further than other files. Product JSON-LD is printed in
 * the footer, so a cap that keeps only the start of the page drops it.
 *
 * @since 11.4.0
 */
class StoreResponses {

	public const TIMEOUT = 5;

	/**
	 * The timeout of the one retry a scan sends, for the first request that times out.
	 */
	public const RETRY_TIMEOUT = 15;

	/**
	 * Timed out requests after which the scan makes no more.
	 */
	public const MAX_TIMEOUTS = 3;

	public const MAX_BYTES = 512 * KB_IN_BYTES;

	/**
	 * How much of a product page is downloaded. Product JSON-LD is printed in the
	 * footer, so the usual cap can cut it off.
	 */
	public const PRODUCT_PAGE_BYTES = 2 * MB_IN_BYTES;

	private const MAX_REDIRECTS = 2;

	/**
	 * Whether visitors get the real store, not a coming soon page.
	 *
	 * @var bool
	 */
	private bool $site_live;

	/**
	 * False after the home page failed to connect or timed out, or after MAX_TIMEOUTS timeouts.
	 *
	 * @var bool
	 */
	private bool $reachable = true;

	/**
	 * How many requests timed out, after their retry.
	 *
	 * @var int
	 */
	private int $timeouts = 0;

	/**
	 * Whether this scan has sent its one retry with RETRY_TIMEOUT.
	 *
	 * @var bool
	 */
	private bool $retried = false;

	/**
	 * Whether the last request() got no answer because the store took too long, or was skipped after timeouts.
	 *
	 * @var bool
	 */
	private bool $last_timed_out = false;

	/**
	 * Keys of `$responses` that are null because the store took too long.
	 *
	 * @var array<string, true>
	 */
	private array $timed_out = array();

	/**
	 * Whether a read since forget_timeout_read() got a page that timed out.
	 *
	 * @var bool
	 */
	private bool $timeout_read = false;

	/**
	 * Most requests failed_requests() keeps.
	 */
	public const MAX_FAILED_REQUESTS = 20;

	/**
	 * Requests that got no answer, or an answer other than 2xx, 404 or 410, in the order sent.
	 *
	 * @var array<int, array{method:string,url:string,status:int,location:string,error:string,ms:int}>
	 */
	private array $failed = array();

	/**
	 * Responses by request.
	 *
	 * @var array<string, array{status:int,body:string,headers:array<string,string>,truncated:bool}|null>
	 */
	private array $responses = array();

	/**
	 * How `get()` reached each URL: where it stopped when it didn't follow a redirect, the URL it landed on,
	 * and whether it stopped because a redirect led back to a URL it had already requested.
	 *
	 * @var array<string, array{stopped_at:string,final_url:string,loop?:bool}>
	 */
	private array $redirects = array();

	/**
	 * Most product pages a page check reads. It stops at the first page that fails.
	 */
	public const PRODUCT_SAMPLE_SIZE = 5;

	/**
	 * The product pages page checks read, in order, null until looked up.
	 *
	 * @var \WC_Product[]|null
	 */
	private ?array $sample = null;

	/**
	 * The product page checks read now: one of the sample, or null for the first one.
	 *
	 * @var \WC_Product|null
	 */
	private ?\WC_Product $focus = null;

	/**
	 * Whether product() and product_page() answer null, to test a check on its other pages.
	 *
	 * @var bool
	 */
	private bool $without_product = false;

	/**
	 * Whether a check asked for the product or its page since forget_product_read().
	 *
	 * @var bool
	 */
	private bool $product_read = false;

	/**
	 * The product with the most net sales, 0 when sales aren't known.
	 *
	 * @var int
	 */
	private int $best_seller = 0;

	/**
	 * The category page's URL once looked up; '' when there is none.
	 *
	 * @var string|null
	 */
	private ?string $category_url = null;

	/**
	 * Constructor.
	 *
	 * @param bool $site_live Whether visitors get the real store, not a coming soon page.
	 */
	public function __construct( bool $site_live ) {
		$this->site_live = $site_live;
	}

	/**
	 * The response for a URL on the store's host, or for a path from the home URL such as /llms.txt.
	 *
	 * @param string $url URL or path.
	 * @return array{status:int,body:string,headers:array<string,string>,truncated:bool}|null Null when the store could not be reached.
	 */
	public function get( string $url ): ?array {
		$url = self::absolute( $url );
		// product_page() may have loaded this URL already, under its own key and with a larger cap.
		$product_key = 'PRODUCT ' . $url;
		if ( ! array_key_exists( $url, $this->responses ) && array_key_exists( $product_key, $this->responses ) ) {
			return $this->load( $product_key, '__return_null' );
		}
		return $this->load( $url, fn() => $this->site_live ? $this->fetch( $url ) : null );
	}

	/**
	 * A response this scan keeps under a key, loaded the first time it is asked for.
	 *
	 * @param string                                                                                      $key  Key in `$responses`.
	 * @param callable():(array{status:int,body:string,headers:array<string,string>,truncated:bool}|null) $load Loads the response.
	 * @return array{status:int,body:string,headers:array<string,string>,truncated:bool}|null
	 */
	private function load( string $key, callable $load ): ?array {
		if ( ! array_key_exists( $key, $this->responses ) ) {
			$this->responses[ $key ] = $load();
			if ( null === $this->responses[ $key ] && $this->last_timed_out ) {
				$this->timed_out[ $key ] = true;
			}
			// Requests are only sent from here, so the next load starts clear.
			$this->last_timed_out = false;
		}
		if ( isset( $this->timed_out[ $key ] ) ) {
			$this->timeout_read = true;
		}
		return $this->responses[ $key ];
	}

	/**
	 * Start watching whether a check reads a page that timed out.
	 */
	public function forget_timeout_read(): void {
		$this->timeout_read = false;
	}

	/**
	 * Whether a check read a page that timed out since forget_timeout_read(), or one the scan
	 * skipped after too many timeouts.
	 */
	public function timeout_was_read(): bool {
		return $this->timeout_read;
	}

	/**
	 * The response when a URL on the store's host is asked for as Markdown. Redirects are not followed.
	 *
	 * @param string $url URL or path.
	 * @return array{status:int,body:string,headers:array<string,string>,truncated:bool}|null Null when the store could not be reached.
	 */
	public function get_as_markdown( string $url ): ?array {
		$url = self::absolute( $url );
		return $this->load( 'MARKDOWN ' . $url, fn() => $this->site_live && $this->is_store_url( $url ) ? $this->request( $url, array( 'headers' => array( 'Accept' => 'text/markdown' ) ) ) : null );
	}

	/**
	 * The URL of a redirect `get()` did not follow for a URL ('' when none), the URL it landed on,
	 * and whether its redirects went round in a loop.
	 *
	 * @param string $url URL or path, as given to `get()`.
	 * @return array{stopped_at:string,final_url:string,loop:bool}
	 */
	public function redirects( string $url ): array {
		return ( $this->redirects[ self::absolute( $url ) ] ?? array() ) + array(
			'stopped_at' => '',
			'final_url'  => '',
			'loop'       => false,
		);
	}

	/**
	 * The response to a POST of a JSON object, without following redirects.
	 * Only a URL on the store's host is requested.
	 *
	 * @param string               $url  URL or path.
	 * @param array<string, mixed> $body JSON object. An empty array is sent as {}.
	 * @return array{status:int,body:string,headers:array<string,string>,truncated:bool}|null Null when the store could not be reached.
	 */
	public function post_json( string $url, array $body ): ?array {
		$url = self::absolute( $url );
		return $this->load(
			self::post_key( $url, $body ),
			fn() => $this->site_live && $this->is_store_url( $url ) ? $this->request(
				$url,
				array(
					'method'  => 'POST',
					'headers' => array( 'Content-Type' => 'application/json' ),
					'body'    => (string) wp_json_encode( (object) $body ),
				)
			) : null
		);
	}

	/**
	 * Whether this scan sends a request to a URL: only while the store is live, only to the store,
	 * and not once the home page couldn't be reached or MAX_TIMEOUTS requests timed out.
	 *
	 * @since 11.4.0
	 *
	 * @param string $url URL or path.
	 */
	public function can_request( string $url ): bool {
		return $this->site_live && $this->reachable && $this->is_store_url( self::absolute( $url ) );
	}

	/**
	 * The response to a POST of a JSON object, sent again instead of read from this scan's earlier answer.
	 * A retry that gets no answer leaves the earlier one in place, so the scan can still say what came back.
	 *
	 * @param string               $url  URL or path.
	 * @param array<string, mixed> $body JSON object.
	 * @return array{status:int,body:string,headers:array<string,string>,truncated:bool}|null Null when the store could not be reached.
	 */
	public function post_json_again( string $url, array $body ): ?array {
		$key      = self::post_key( self::absolute( $url ), $body );
		$previous = $this->responses[ $key ] ?? null;
		unset( $this->responses[ $key ], $this->timed_out[ $key ] );
		$again = $this->post_json( $url, $body );
		if ( null === $again && null !== $previous ) {
			$this->responses[ $key ] = $previous;
			unset( $this->timed_out[ $key ] );
		}
		return $again;
	}

	/**
	 * The key this scan keeps a POST's answer under: one per URL and body.
	 *
	 * @param string               $url  Absolute URL.
	 * @param array<string, mixed> $body JSON object.
	 */
	private static function post_key( string $url, array $body ): string {
		return 'POST ' . $url . ' ' . wp_json_encode( (object) $body );
	}

	/**
	 * The shop page, or null when there is none or it didn't answer 200.
	 *
	 * @return array{status:int,body:string,headers:array<string,string>,truncated:bool}|null
	 */
	public function shop_page(): ?array {
		$url = wc_get_page_permalink( 'shop', '' );
		return '' === $url ? null : self::ok( $this->get( $url ) );
	}

	/**
	 * The page of a product category with products: one of `product()`'s, else the store's largest. Null when
	 * there is none or it didn't answer 200.
	 *
	 * @return array{status:int,body:string,headers:array<string,string>,truncated:bool}|null
	 */
	public function category_page(): ?array {
		if ( null === $this->category_url ) {
			$product            = $this->product();
			$ids                = null === $product ? array() : $product->get_category_ids();
			$terms              = get_terms(
				array_merge(
					array(
						'taxonomy'   => 'product_cat',
						'hide_empty' => true,
						'number'     => 1,
					),
					array() === $ids ? array(
						'orderby' => 'count',
						'order'   => 'DESC',
					) : array( 'include' => $ids )
				)
			);
			$term               = is_array( $terms ) ? reset( $terms ) : false;
			$url                = $term instanceof \WP_Term ? get_term_link( $term ) : '';
			$this->category_url = is_string( $url ) ? $url : '';
		}
		return '' === $this->category_url ? null : self::ok( $this->get( $this->category_url ) );
	}

	/**
	 * Use the store's sales to read the best-selling product's page first.
	 *
	 * @param array<int, float> $by_product Net sales by product id.
	 */
	public function use_sales( array $by_product ): void {
		$by_product = array_filter( $by_product, static fn( $sales ): bool => $sales > 0 );
		arsort( $by_product );
		$this->best_seller = (int) ( array_key_first( $by_product ) ?? 0 );
		$this->sample      = null;
	}

	/**
	 * The product pages page checks read, up to PRODUCT_SAMPLE_SIZE: the best seller when sales are
	 * known, the newest product, then products picked the same way on every scan of this store.
	 * Only products the scan checks (ProductScan::count_query()) without a password count, since a
	 * password protected page shows a form. Products with a price come first, so an unfinished
	 * product doesn't decide a check for the whole store.
	 *
	 * @return \WC_Product[]
	 */
	public function products(): array {
		if ( null === $this->sample ) {
			$query = array(
				'post_type'    => 'product',
				'post_status'  => ProductStatus::PUBLISH,
				'has_password' => false,
				'tax_query'    => ProductScan::count_query( ProductScan::COUNT_AVAILABLE ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- A few rows, once per background scan.
				'fields'       => 'ids',
			);
			$ids   = array_merge(
				$this->best_seller > 0 ? get_posts( $query + array( 'post__in' => array( $this->best_seller ) ) ) : array(),
				get_posts(
					$query + array(
						'posts_per_page' => 1,
						'orderby'        => 'date',
						'order'          => 'DESC',
					)
				),
				// A seed from the store's address keeps the same products on every scan.
				get_posts(
					$query + array(
						'posts_per_page' => 2 * self::PRODUCT_SAMPLE_SIZE,
						'orderby'        => 'RAND(' . absint( crc32( home_url() ) ) . ')',
					)
				)
			);
			$priced   = array();
			$unpriced = array();
			foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
				$product = wc_get_product( $id );
				if ( $product instanceof \WC_Product ) {
					if ( '' !== $product->get_price() ) {
						$priced[] = $product;
					} else {
						$unpriced[] = $product;
					}
				}
			}
			$this->sample = array_slice( array() === $priced ? $unpriced : $priced, 0, self::PRODUCT_SAMPLE_SIZE );
		}
		return $this->sample;
	}

	/**
	 * Whether the sample starts with the best seller. It doesn't without sales, or when the best
	 * seller can't be checked, such as one without a price.
	 */
	public function starts_with_best_seller(): bool {
		$first = $this->products()[0] ?? null;
		return $this->best_seller > 0 && null !== $first && $first->get_id() === $this->best_seller;
	}

	/**
	 * The product whose page checks read: the one set by focus(), else the first of products().
	 * Null when there is none.
	 */
	public function product(): ?\WC_Product {
		$this->product_read = true;
		return $this->without_product ? null : ( $this->focus ?? ( $this->products()[0] ?? null ) );
	}

	/**
	 * Make product() and product_page() answer null, or answer again.
	 *
	 * @param bool $without Whether to leave the product out.
	 */
	public function without_product( bool $without ): void {
		$this->without_product = $without;
	}

	/**
	 * Make product() and product_page() answer for one product of the sample, or for the first one with null.
	 *
	 * @param \WC_Product|null $product Product of products(), or null.
	 */
	public function focus( ?\WC_Product $product ): void {
		$this->focus = $product;
	}

	/**
	 * Start watching whether a check reads the product or its page.
	 */
	public function forget_product_read(): void {
		$this->product_read = false;
	}

	/**
	 * Whether a check read the product or its page since forget_product_read().
	 */
	public function product_was_read(): bool {
		return $this->product_read;
	}

	/**
	 * The page of `product()`, or null when there is no product or its page didn't answer 200.
	 * Read up to PRODUCT_PAGE_BYTES, so the footer JSON-LD survives the cap.
	 *
	 * @return array{status:int,body:string,headers:array<string,string>,truncated:bool}|null
	 */
	public function product_page(): ?array {
		$product = $this->product();
		if ( null === $product ) {
			return null;
		}
		$url = self::absolute( (string) $product->get_permalink() );
		return self::ok( $this->load( 'PRODUCT ' . $url, fn() => $this->site_live ? $this->fetch( $url, self::PRODUCT_PAGE_BYTES ) : null ) );
	}

	/**
	 * The home page, or null when it didn't answer 200.
	 *
	 * @return array{status:int,body:string,headers:array<string,string>,truncated:bool}|null
	 */
	public function home_page(): ?array {
		return self::ok( $this->get( '/' ) );
	}

	/**
	 * Whether a path or URL is on the store's host, so `get()` would request it.
	 * Paths from the home URL are. A robots.txt Sitemap line on another host is not,
	 * nor a //host/path reference, since a sitemap location must be a full URL.
	 *
	 * @param string $url URL or path.
	 */
	public static function is_store_url( string $url ): bool {
		if ( str_starts_with( $url, '//' ) ) {
			return false;
		}
		$store = self::origin( home_url() );
		return null !== $store && self::origin( str_starts_with( $url, '/' ) ? home_url( $url ) : $url ) === $store;
	}

	/**
	 * Request a URL, following redirects that stay on the store's host.
	 * A redirect to a URL with a query string is not followed.
	 *
	 * @param string $url   URL.
	 * @param int    $limit Bytes to read.
	 * @return array{status:int,body:string,headers:array<string,string>,truncated:bool}|null
	 */
	private function fetch( string $url, int $limit = self::MAX_BYTES ): ?array {
		$asked   = $url;
		$visited = array();
		for ( $redirects = 0; $redirects <= self::MAX_REDIRECTS; $redirects++ ) {
			$visited[ $url ]           = true;
			$this->redirects[ $asked ] = array(
				'stopped_at' => '',
				'final_url'  => '',
			);
			// A login redirect can carry the password in the userinfo. Do not request it. The store's own address may have one.
			$has_login = $redirects > 0 && self::url_has_userinfo( $url );
			if ( $has_login || ! $this->is_store_url( $url ) ) {
				$this->redirects[ $asked ]['stopped_at'] = $has_login ? self::shareable_url( $url ) : $url;
				return null;
			}
			$response = $this->request( $url, array(), $limit );
			if ( null === $response ) {
				// When the home page can't be reached, other URLs would fail the same way, so a scan
				// of a store that can't reach itself waits for one timeout, not one per URL.
				if ( untrailingslashit( $asked ) === untrailingslashit( home_url( '/' ) ) ) {
					$this->reachable = false;
				}
				return null;
			}
			$location = $response['headers']['location'] ?? '';
			if ( $response['status'] < 300 || $response['status'] >= 400 || '' === $location ) {
				$this->redirects[ $asked ]['final_url'] = $url;
				return $response;
			}
			$url = \WP_Http::make_absolute_url( $location, $url );
			if ( isset( $visited[ $url ] ) ) {
				$this->redirects[ $asked ] = array(
					'stopped_at' => $url,
					'final_url'  => '',
					'loop'       => true,
				);
				return null;
			}
			if ( is_string( wp_parse_url( $url, PHP_URL_QUERY ) ) || $redirects >= self::MAX_REDIRECTS ) {
				$this->redirects[ $asked ]['stopped_at'] = $url;
				return null;
			}
		}
		return null;
	}

	/**
	 * One request, without following redirects. Only the headers checks read are kept.
	 * `truncated` means the response stopped at the read limit, so the end of the body may be missing.
	 *
	 * @param string               $url   URL.
	 * @param array<string, mixed> $args  Extra request arguments.
	 * @param int                  $limit Bytes to read.
	 * @return array{status:int,body:string,headers:array<string,string>,truncated:bool}|null
	 */
	private function request( string $url, array $args = array(), int $limit = self::MAX_BYTES ): ?array {
		if ( ! $this->reachable ) {
			// Skipped after timeouts: the page would most likely have timed out too.
			$this->last_timed_out = $this->timeouts > 0;
			return null;
		}
		// One entry per request: the retry is the same request given more time, so only its outcome is kept.
		$started  = microtime( true );
		$send     = static fn( int $timeout ) => wp_remote_request(
			$url,
			$args + array(
				'method'              => 'GET',
				'timeout'             => $timeout,
				'redirection'         => 0,
				'limit_response_size' => $limit,
				// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Core's hook for requests a site makes to itself.
				'sslverify'           => (bool) apply_filters( 'https_local_ssl_verify', false ),
			)
		);
		$response = $send( self::TIMEOUT );
		if ( self::is_timeout( $response ) && ! $this->retried ) {
			// Once per scan: a page can be slow only the first time it is built, before a cache has it.
			$this->retried = true;
			$response      = $send( self::RETRY_TIMEOUT );
		}
		$this->note_failure( (string) ( $args['method'] ?? 'GET' ), $url, $response, $started );
		$this->last_timed_out = self::is_timeout( $response );
		if ( $this->last_timed_out && ++$this->timeouts >= self::MAX_TIMEOUTS ) {
			$this->reachable = false;
		}
		if ( is_wp_error( $response ) ) {
			return null;
		}
		$headers = array();
		foreach ( array( 'location', 'x-robots-tag', 'content-type', 'vary', 'link', 'x-woocommerce-llms-txt' ) as $name ) {
			$value = wp_remote_retrieve_header( $response, $name );
			$value = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
			if ( '' !== $value ) {
				$headers[ $name ] = $value;
			}
		}
		$body     = (string) wp_remote_retrieve_body( $response );
		$length   = wp_remote_retrieve_header( $response, 'content-length' );
		$declared = is_string( $length ) && is_numeric( $length ) && (int) $length > strlen( $body );
		return array(
			'status'    => (int) wp_remote_retrieve_response_code( $response ),
			'body'      => strlen( $body ) > $limit ? substr( $body, 0, $limit ) : $body,
			'headers'   => $headers,
			'truncated' => strlen( $body ) >= $limit || $declared,
		);
	}

	/**
	 * Whether a request got no answer because it ran out of time. WordPress reports a cURL timeout as
	 * "cURL error 28: ..." ("Operation timed out", "Connection timeout after ..."), and its other transport as "fsocket timed out".
	 *
	 * @param mixed $response What wp_remote_request() returned.
	 */
	private static function is_timeout( $response ): bool {
		if ( ! is_wp_error( $response ) || 'http_request_failed' !== $response->get_error_code() ) {
			return false;
		}
		$message = $response->get_error_message();
		return str_starts_with( $message, 'cURL error 28:' ) || false !== stripos( $message, 'timed out' );
	}

	/**
	 * Keep a request that got no answer, or an answer other than 2xx, 404 or 410, for support:
	 * a redirect, a firewall's 403 and a timeout read the same on the page, but need different fixes.
	 *
	 * @param string          $method   Request method.
	 * @param string          $url      URL.
	 * @param array|\WP_Error $response What wp_remote_request() returned.
	 * @param float           $started  When the request started, from microtime().
	 */
	private function note_failure( string $method, string $url, $response, float $started ): void {
		$status = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( ( $status >= 200 && $status < 300 ) || in_array( $status, array( 404, 410 ), true ) || count( $this->failed ) >= self::MAX_FAILED_REQUESTS ) {
			return;
		}
		// The catalog search check posts an empty body on purpose: a JSON 400 is the route answering, so it passes.
		if ( 'POST' === $method && 400 === $status && is_array( json_decode( wp_remote_retrieve_body( $response ), true ) ) ) {
			return;
		}
		$targets = array();
		foreach ( is_wp_error( $response ) ? array() : (array) wp_remote_retrieve_header( $response, 'location' ) as $target ) {
			$target = trim( (string) $target );
			// Resolved as fetch() does, so a target like "login.php" or "//host/login" is listed too.
			$targets[] = '' === $target ? '' : self::listed_url( \WP_Http::make_absolute_url( $target, $url ) );
		}
		$this->failed[] = self::redact_failed_request(
			array(
				'method'   => $method,
				'url'      => $url,
				'status'   => $status,
				'location' => implode( ', ', array_filter( $targets, static fn( string $target ): bool => '' !== $target ) ),
				'error'    => is_wp_error( $response ) ? $response->get_error_message() : '',
				'ms'       => (int) round( ( microtime( true ) - $started ) * 1000 ),
			)
		);
	}

	/**
	 * Whether a URL carries HTTP basic-auth details. Those are credentials, so the scan does not follow a redirect to it.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private static function url_has_userinfo( string $url ): bool {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			// A port PHP rejects makes wp_parse_url() fail, and the password would still be in the string.
			return 1 === preg_match( '~^[a-z][a-z0-9+.-]*://[^/?#]*@~i', $url );
		}
		return isset( $parts['user'] ) || isset( $parts['pass'] );
	}

	/**
	 * A URL safe to put in the support download: no userinfo, query or fragment, where a login token or password sits.
	 * The scheme is lowercased. Anything that is not http(s), or that cannot be parsed, is dropped.
	 * Several Location values are separated by ", " followed by a URL. Everything after the first query or fragment
	 * is dropped, because a URL there can be part of it.
	 *
	 * @param string $url URL, or several http(s) URLs separated by ", ".
	 * @return string
	 */
	public static function shareable_url( string $url ): string {
		$url = trim( substr( $url, 0, strcspn( $url, '?#' ) ) );
		if ( '' === $url ) {
			return '';
		}
		if ( 1 === preg_match( '/,\s+https?:\/\//i', $url ) ) {
			$parts = preg_split( '/,\s+(?=https?:\/\/)/i', $url );
			$parts = array_map( array( self::class, 'shareable_url' ), is_array( $parts ) ? $parts : array() );
			return implode( ', ', array_filter( $parts, static fn( string $part ): bool => '' !== $part ) );
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return '';
		}
		$path = $parts['path'] ?? '';
		if ( empty( $parts['host'] ) ) {
			return str_starts_with( $path, '/' ) ? $path : '';
		}
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return '';
		}
		$port = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		return $scheme . '://' . strtolower( (string) $parts['host'] ) . $port . $path;
	}

	/**
	 * A shareable URL as the support download lists it. It says when a query was removed: without that, a
	 * redirect from the home page to "/?auto_login=1" reads as a redirect to itself.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function listed_url( string $url ): string {
		$shared = self::shareable_url( $url );
		if ( '' === $shared || false === strpos( $url, '?' ) ) {
			return $shared;
		}
		// The note needs a path before it, or it would be read as part of the host or port on download.
		return ( null === wp_parse_url( $shared, PHP_URL_PATH ) ? $shared . '/' : $shared ) . ' (query removed)';
	}

	/**
	 * One failed request with its URL, redirect target and error safe to share.
	 * Applied when the request is stored and again when the download is built, so a value already in the option is covered.
	 *
	 * @param array<string, mixed> $request Failed request.
	 * @return array{method:string,url:string,status:int,location:string,error:string,ms:int}
	 */
	public static function redact_failed_request( array $request ): array {
		$raw_url      = (string) ( $request['url'] ?? '' );
		$raw_location = (string) ( $request['location'] ?? '' );
		$url          = self::shareable_url( $raw_url );
		$location     = self::shareable_url( $raw_location );
		$error        = (string) ( $request['error'] ?? '' );
		if ( '' !== $raw_url && $raw_url !== $url ) {
			$error = str_replace( $raw_url, $url, $error );
		}
		if ( '' !== $raw_location && $raw_location !== $location ) {
			$error = str_replace( $raw_location, $location, $error );
		}
		return array(
			'method'   => (string) ( $request['method'] ?? 'GET' ),
			'url'      => self::listed_url( $raw_url ),
			'status'   => (int) ( $request['status'] ?? 0 ),
			'location' => self::listed_url( $raw_location ),
			'error'    => $error,
			'ms'       => (int) ( $request['ms'] ?? 0 ),
		);
	}

	/**
	 * The requests of this scan that got no answer, or an answer other than 2xx, 404 or 410, up to
	 * MAX_FAILED_REQUESTS: the URL, the status (0 without an answer), where a redirect pointed,
	 * the error and how long it took.
	 *
	 * @return array<int, array{method:string,url:string,status:int,location:string,error:string,ms:int}>
	 */
	public function failed_requests(): array {
		return $this->failed;
	}

	/**
	 * A response that answered 200, else null.
	 *
	 * @param array{status:int,body:string,headers:array<string,string>,truncated:bool}|null $response Response.
	 * @return array{status:int,body:string,headers:array<string,string>,truncated:bool}|null
	 */
	private static function ok( ?array $response ): ?array {
		return null !== $response && 200 === $response['status'] ? $response : null;
	}

	/**
	 * A path from the home URL as a URL; a URL as it is.
	 *
	 * @param string $url URL or path.
	 */
	private static function absolute( string $url ): string {
		return str_starts_with( $url, '/' ) ? home_url( $url ) : $url;
	}

	/**
	 * Host and port of an http(s) URL, or null for any other scheme. The port is
	 * only the one written in the URL, so moving from http to https on the
	 * default ports stays on the store, while another port on the same host does not.
	 *
	 * @param string $url URL.
	 */
	private static function origin( string $url ): ?string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! in_array( strtolower( $parts['scheme'] ?? '' ), array( 'http', 'https' ), true ) || empty( $parts['host'] ) ) {
			return null;
		}
		return strtolower( $parts['host'] ) . ':' . ( $parts['port'] ?? '' );
	}
}
