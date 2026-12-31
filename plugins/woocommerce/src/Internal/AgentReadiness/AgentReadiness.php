<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\AgentReadiness;

use Automattic\WooCommerce\Internal\AgentReadiness\Checks\DuplicateGtinCheck;
use Automattic\WooCommerce\Internal\AgentReadiness\Checks\ImageTooSmallCheck;
use Automattic\WooCommerce\Internal\AgentReadiness\Checks\MissingBrandCheck;
use Automattic\WooCommerce\Internal\AgentReadiness\Checks\MissingGtinCheck;
use Automattic\WooCommerce\Internal\AgentReadiness\Checks\MissingRegularPriceCheck;
use Automattic\WooCommerce\Internal\AgentReadiness\Checks\SimpleCheck;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the readiness checks and returns the shared report format described in
 * this directory's README.
 *
 * @since 11.4.0
 */
class AgentReadiness {

	/**
	 * Product ids kept per check in the report.
	 */
	public const PRODUCT_IDS_LIMIT = 10;

	/**
	 * Option holding the last report, kept until the next scan replaces it.
	 */
	public const REPORT_OPTION = 'woocommerce_agent_readiness_report';

	/**
	 * Option holding the progress of a scan that runs in batches.
	 */
	public const SCAN_OPTION = 'woocommerce_agent_readiness_scan';

	/**
	 * Report field naming the scan that stored it. Removed before the report is read.
	 */
	public const REPORT_SCAN_ID = 'scan_id';

	/**
	 * Times one batch is tried before the scan gives up.
	 */
	public const MAX_ATTEMPTS = 3;

	/**
	 * Store-wide conditions.
	 *
	 * @var StoreConditions
	 */
	private StoreConditions $store_conditions;

	/**
	 * Store checks that read what the store returns.
	 *
	 * @var StoreOutputChecks
	 */
	private StoreOutputChecks $store_output_checks;

	/**
	 * What the store declares to agents.
	 *
	 * @var DeclaredToAgents
	 */
	private DeclaredToAgents $declared_to_agents;

	/**
	 * Rules from the published rules file.
	 *
	 * @var RemoteRules
	 */
	private RemoteRules $remote_rules;

	/**
	 * Product sales from Analytics.
	 *
	 * @var ProductSales
	 */
	private ProductSales $product_sales;

	/**
	 * Scan reused for single-product checks, with the shared GTINs the last stored scan found.
	 *
	 * @var ProductScan|null
	 */
	private ?ProductScan $product_scan = null;

	/**
	 * Rules that run and their channel maps, built once per instance.
	 *
	 * @var array{rules:array<string, ReadinessRule>,channel_rules:array<string, array<string, array{field:string,effect:string}>>}|null
	 */
	private ?array $active_rules = null;

	/**
	 * Initialize dependencies.
	 *
	 * @internal
	 *
	 * @param StoreConditions       $store_conditions    Store-wide conditions.
	 * @param StoreOutputChecks     $store_output_checks Store checks that read what the store returns.
	 * @param RemoteRules           $remote_rules        Rules from the published rules file.
	 * @param DeclaredToAgents|null $declared_to_agents  What the store declares to agents, resolved from the container when omitted.
	 * @param ProductSales|null     $product_sales       Product sales from Analytics, resolved from the container when omitted.
	 */
	final public function init( StoreConditions $store_conditions, StoreOutputChecks $store_output_checks, RemoteRules $remote_rules, ?DeclaredToAgents $declared_to_agents = null, ?ProductSales $product_sales = null ): void {
		$this->product_sales       = $product_sales ?? wc_get_container()->get( ProductSales::class );
		$this->store_conditions    = $store_conditions;
		$this->store_output_checks = $store_output_checks;
		$this->declared_to_agents  = $declared_to_agents ?? wc_get_container()->get( DeclaredToAgents::class );
		$this->remote_rules        = $remote_rules;
	}

	/**
	 * The bundled checks, keyed by id.
	 *
	 * @return array<string, ReadinessRule>
	 */
	public function get_default_rules(): array {
		$simple = SimpleCheck::table();
		$rules  = array();
		foreach (
			array(
				new MissingRegularPriceCheck(),
				$simple['missing_images'],
				$simple['missing_product_text'],
				new MissingBrandCheck(),
				$simple['invalid_gtin'],
				new MissingGtinCheck(),
				new DuplicateGtinCheck(),
				new ImageTooSmallCheck(),
				$simple['uncategorised'],
				$simple['variation_attributes_not_set'],
				$simple['missing_variation_images'],
				$simple['title_too_long'],
				$simple['image_alt_text'],
			) as $rule
		) {
			$rules[ $rule->id() ] = $rule;
		}
		return $rules;
	}

	/**
	 * Field and effect per channel for each check that runs. With a stored
	 * rules file, the file is the list: an id it leaves out does not run, an
	 * id code does not know is dropped, and an id whose entry is malformed
	 * runs with its bundled channels. A check no channel asks for is named
	 * with an empty channel map. With no file, the bundled checks
	 * run. The woocommerce_agent_readiness_rules filter runs last, and a check
	 * whose id is missing from the filtered array does not run.
	 *
	 * @return array<string, array<string, array{field:string,effect:string}>>
	 */
	public function get_channel_rules(): array {
		$bundled = array();
		foreach ( $this->get_default_rules() as $id => $rule ) {
			$bundled[ $id ] = $rule->channels();
		}
		if ( $this->remote_rules->has_stored_file() ) {
			$from_file = array();
			foreach ( $this->sanitize_channel_rules( $this->remote_rules->channel_rules(), $bundled ) as $id => $channels ) {
				$from_file[ $id ] = array() !== $channels ? $channels : $bundled[ $id ];
			}
			// A file with no check this code can run does not turn the bundled checks off.
			$defaults = array() !== $from_file ? $from_file : $bundled;
		} else {
			$defaults = $bundled;
		}

		/**
		 * Filters the per-channel field and effect of each agent readiness check.
		 *
		 * Keys are check ids; values map a channel id (chatgpt, google, copilot)
		 * to the feed field the check tests there and its effect: not_listable
		 * when the channel's spec requires the field, gaps when the product
		 * lists with a gap. Remove a check id to stop that check running. Add
		 * back an id the rules file left out to run that bundled check.
		 *
		 * @since 11.4.0
		 *
		 * @param array $rules Field and effect by channel, keyed by check id.
		 */
		$filtered = apply_filters( 'woocommerce_agent_readiness_rules', $defaults );

		if ( ! is_array( $filtered ) ) {
			return $defaults;
		}
		// A check left with no valid channel doesn't run, as if the filter had removed it, unless it never had one.
		return array_filter(
			$this->sanitize_channel_rules( $filtered, $bundled ),
			static fn( array $channels, $id ): bool => ! empty( $channels ) || empty( $bundled[ $id ] ),
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * Keep only known checks, known channels and valid effects from a filtered rules array.
	 *
	 * @param array                                                           $filtered Filtered rules.
	 * @param array<string, array<string, array{field:string,effect:string}>> $defaults Bundled rules.
	 * @return array<string, array<string, array{field:string,effect:string}>>
	 */
	private function sanitize_channel_rules( array $filtered, array $defaults ): array {
		$channels = FeedChannels::all();
		$effects  = array( ReadinessRule::EFFECT_NOT_LISTABLE, ReadinessRule::EFFECT_GAPS );
		$rules    = array();
		foreach ( $filtered as $id => $rule_channels ) {
			if ( ! isset( $defaults[ $id ] ) || ! is_array( $rule_channels ) ) {
				continue;
			}
			$rules[ $id ] = array();
			foreach ( $rule_channels as $channel => $spec ) {
				$field = is_array( $spec ) ? ( $spec['field'] ?? null ) : null;
				if ( ! isset( $channels[ $channel ] ) || ! is_string( $field ) || ! in_array( $spec['effect'] ?? null, $effects, true ) ) {
					continue;
				}
				$rules[ $id ][ $channel ] = array(
					'field'  => $field,
					'effect' => $spec['effect'],
				);
			}
		}
		return $rules;
	}

	/**
	 * Run every check over the catalog, in this request, without storing anything.
	 *
	 * @return array{generated_at:string,products:int,available:int,hidden_from_catalog:int,unsupported_types:int,store_checks:array<int,array<string,mixed>>,declared:array<int,array{id:string,name:string,found:bool|null}>,channels:array<string,array<string,mixed>>,checks:array<int,array<string,mixed>>,truncated:bool,bestsellers_first:bool,bestsellers_count:int,pages_best_seller?:bool,sales:array{days:int,orders:int,imported:bool}|null}
	 */
	public function get_report(): array {
		$scan  = $this->start_scan();
		$total = count( $scan['ids'] );
		while ( $scan['position'] < $total ) {
			$scan = $this->scan_batch( $scan, null );
		}
		$report = $this->finish_scan( $scan );
		unset( $report['shared_gtins'], $report['failed_requests'] );
		return $report;
	}

	/**
	 * Start a scan: the rules, the sales period and the products to test, before any is tested.
	 * Each later step runs from what this returns, so a scan can go on in another request.
	 *
	 * @return array{ids:array<int,int>,position:int,sales:array{days:int,since:string,orders:int,imported:bool,total:float}|null,ranked:bool,best_seller:int,bestsellers_first:bool,bestsellers_count:int,scan:array<string,mixed>}
	 */
	private function start_scan(): array {
		// Rebuild the rules for each scan: a long-running process may have fetched a new rules file since.
		$this->active_rules = null;
		$this->product_scan = null;
		$sales              = $this->product_sales->last_days();
		$ranked             = null !== $sales && $sales['imported'] && $sales['orders'] >= ProductSales::MIN_ORDERS && $sales['total'] > 0;
		$since              = null === $sales ? '' : $sales['since'];
		// The seller ids are a second query, so a store the scan will not rank never groups its sales.
		$best_sellers = $ranked ? $this->product_sales->more_top_products( $since, 0, ProductSales::TOP_PRODUCTS ) : array();
		$product_scan = new ProductScan();
		$more         = $ranked && count( $best_sellers ) >= ProductScan::PRODUCT_LIMIT
			? function ( int $offset, int $limit ) use ( $since ): array {
				return $this->product_sales->more_top_products( $since, $offset, $limit );
			}
			: null;
		$ids          = $product_scan->start_best_sellers_first( $best_sellers, $more );
		// Only the best seller's id is kept, for the page checks at finish.
		$best_seller = (int) ( $best_sellers[0] ?? 0 );
		return array(
			'ids'               => $ids,
			'position'          => 0,
			// The period and totals only: each batch reads its own products' sales, so the whole store's are never kept.
			'sales'             => null === $sales ? null : array(
				'days'     => $sales['days'],
				'since'    => $sales['since'],
				'orders'   => $sales['orders'],
				'imported' => $sales['imported'],
				'total'    => $sales['total'],
			),
			'ranked'            => $ranked,
			'best_seller'       => $best_seller,
			// Whether a catalog over the limit was listed with its bestsellers first, and how many of those led the list.
			'bestsellers_first' => $product_scan->best_sellers_first(),
			'bestsellers_count' => $product_scan->bestsellers_count(),
			'scan'              => $product_scan->state(),
		);
	}

	/**
	 * Test the next batch of products.
	 *
	 * @param array<string, mixed> $scan               What start_scan() or the last batch returned.
	 * @param callable|null        $on_tested          Called with each product id and its failures.
	 * @param bool                 $skip_unloadable    When true, products that fail to load are skipped (last attempt).
	 * @param array<int, int>      $skipped_unloadable Filled with ids skipped when $skip_unloadable is true.
	 * @return array<string, mixed> The scan with this batch added.
	 */
	private function scan_batch( array $scan, ?callable $on_tested, bool $skip_unloadable = false, array &$skipped_unloadable = array() ): array {
		$active       = $this->get_active_rules();
		$product_ids  = array_slice( $scan['ids'], $scan['position'], ProductScan::BATCH_SIZE );
		$product_scan = ProductScan::from_state( $scan['scan'] );
		if ( $scan['ranked'] ) {
			$sales = $this->product_sales->for_products( $product_ids, $scan['sales']['since'] );
			$product_scan->use_sales( $sales['by_product'], $sales['by_variation'] );
		}
		$product_scan->test( $product_ids, $active['rules'], $active['channel_rules'], self::PRODUCT_IDS_LIMIT, $on_tested, $skip_unloadable, $skipped_unloadable );
		$scan['position'] += count( $product_ids );
		$scan['scan']      = $product_scan->state();
		return $scan;
	}

	/**
	 * Build the report once every batch is tested. The store output checks request the store's own pages, so they run here, once.
	 *
	 * @param array<string, mixed> $scan The scan after its last batch.
	 * @return array{generated_at:string,products:int,available:int,hidden_from_catalog:int,unsupported_types:int,store_checks:array<int,array<string,mixed>>,declared:array<int,array{id:string,name:string,found:bool|null}>,channels:array<string,array<string,mixed>>,checks:array<int,array<string,mixed>>,truncated:bool,bestsellers_first:bool,bestsellers_count:int,pages_best_seller:bool,sales:array{days:int,orders:int,imported:bool}|null,shared_gtins?:array<int,string>,failed_requests:array<int,array<string,mixed>>}
	 */
	private function finish_scan( array $scan ): array {
		$active       = $this->get_active_rules();
		$product_scan = ProductScan::from_state( $scan['scan'] );
		$sales        = $scan['sales'];

		$checks = array();
		foreach ( $active['rules'] as $id => $rule ) {
			$result   = $product_scan->result( $id );
			$checks[] = array(
				'id'          => $id,
				'label'       => $rule->label(),
				'why'         => $rule->why(),
				'fix'         => $rule->fix(),
				'channels'    => $active['channel_rules'][ $id ],
				'count'       => $result['count'],
				'product_ids' => $result['product_ids'],
				// Share of the store's sales on the products that fail; null without enough sales to compare.
				'sales_share' => $scan['ranked'] ? self::share( $result['sales'] / $sales['total'] ) : null,
				'fix_url'     => admin_url( 'edit.php?post_type=product' ),
			);
		}

		$responses   = $this->store_output_checks->responses();
		$best_seller = (int) ( $scan['best_seller'] ?? 0 );
		if ( $best_seller > 0 ) {
			// Page checks read the best seller's page first. Only the id is kept from start(); the amount is unused.
			$responses->use_sales( array( $best_seller => 1.0 ) );
		}

		$report = array(
			'generated_at'        => gmdate( 'c' ),
			'products'            => $product_scan->products(),
			'available'           => $product_scan->available(),
			'hidden_from_catalog' => $product_scan->hidden_from_catalog(),
			'unsupported_types'   => $product_scan->unsupported_types(),
			'store_checks'        => array_merge( $this->store_conditions->all(), $this->store_output_checks->all_for( $responses ) ),
			'declared'            => $this->declared_to_agents->all( $responses ),
			// Whether the product pages the page checks read start with the best seller, or with the newest product.
			'pages_best_seller'   => $responses->starts_with_best_seller(),
			'channels'            => $product_scan->channel_totals(),
			'checks'              => $checks,
			'truncated'           => $product_scan->truncated(),
			// On a scan that stopped at the limit: whether bestsellers led, and how many of the checked products they are.
			'bestsellers_first'   => ! empty( $scan['bestsellers_first'] ),
			'bestsellers_count'   => (int) ( $scan['bestsellers_count'] ?? 0 ),
			// How sales shares were measured: null while Analytics is off.
			'sales'               => null === $sales ? null : array(
				'days'     => $sales['days'],
				'orders'   => $sales['orders'],
				'imported' => $sales['imported'],
			),
		);
		if ( null !== $product_scan->shared_gtins() ) {
			// Stored for checks of one product, so a save doesn't read every published product.
			$report['shared_gtins'] = $product_scan->shared_gtins();
		}
		// Only for the support download (failed_requests()), so the report readers leave it out.
		$report['failed_requests'] = $responses->failed_requests();
		return $report;
	}

	/**
	 * A share of sales from 0 to 1, rounded to 4 places. Any sales at all keep at least 0.0001, so they never read as none.
	 *
	 * @param float $share Unrounded share; refunds can push it below 0 or, with other products' refunds, above 1.
	 */
	private static function share( float $share ): float {
		$share = min( 1.0, max( 0.0, $share ) );
		return $share > 0.0 ? max( 0.0001, round( $share, 4 ) ) : 0.0;
	}

	/**
	 * The last stored report, or null when there is none.
	 *
	 * @return array<string, mixed>|null
	 */
	public function get_cached_report(): ?array {
		$report = get_option( self::REPORT_OPTION );
		if ( ! is_array( $report ) ) {
			return null;
		}
		unset( $report['shared_gtins'], $report['failed_requests'], $report[ self::REPORT_SCAN_ID ] );
		return self::with_saved_products( $report );
	}

	/**
	 * Whether a report has been stored.
	 */
	public function has_report(): bool {
		return is_array( get_option( self::REPORT_OPTION ) );
	}

	/**
	 * A stored report with its product counts as they stand now, so a product fixed since the scan no longer counts.
	 *
	 * @param array<string, mixed> $report Stored report.
	 * @return array<string, mixed>
	 */
	private static function with_saved_products( array $report ): array {
		if ( empty( $report['failures_stored'] ) ) {
			return $report;
		}
		$counts = ProductFailures::counts();
		$checks = is_array( $report['checks'] ?? null ) ? $report['checks'] : array();
		// One query for the example products' meta, instead of one per product.
		$example_ids = array();
		foreach ( $checks as $check ) {
			$example_ids = array_merge( $example_ids, array_map( 'intval', is_array( $check ) ? (array) ( $check['product_ids'] ?? array() ) : array() ) );
		}
		if ( array() !== $example_ids ) {
			update_meta_cache( 'post', array_unique( $example_ids ) );
		}
		foreach ( $checks as $index => $check ) {
			if ( ! is_array( $check ) || ! isset( $check['id'] ) ) {
				continue;
			}
			$id       = (string) $check['id'];
			$count    = $counts[ $id ] ?? 0;
			$examples = array_map( 'intval', (array) ( $check['product_ids'] ?? array() ) );
			$still    = array_values(
				array_filter(
					$examples,
					static fn( int $product_id ): bool => in_array( $id, ProductFailures::for_product( $product_id ), true )
				)
			);
			// Drop the displayed share when the failing set changed, even if the count stayed the same
			// (e.g. one example fixed and another product now fails). Fix first still ranks by the scan-time share.
			if ( (int) ( $check['count'] ?? 0 ) !== $count || $still !== $examples ) {
				$report['checks'][ $index ]['ranked_share'] = $check['sales_share'] ?? null;
				$report['checks'][ $index ]['sales_share']  = null;
			}
			$report['checks'][ $index ]['count']       = $count;
			$report['checks'][ $index ]['product_ids'] = $still;
		}
		// Every product the checks cover has a checked row, so products added, fixed or removed since the scan count now.
		$products           = $counts[ ProductFailures::CHECKED ] ?? 0;
		$report['products'] = $products;
		foreach ( is_array( $report['channels'] ?? null ) ? $report['channels'] : array() as $id => $channel ) {
			if ( ! is_array( $channel ) ) {
				continue;
			}
			$not_listable              = $counts[ ProductFailures::channel_value( ProductScan::NOT_LISTABLE, (string) $id ) ] ?? 0;
			$with_gaps                 = $counts[ ProductFailures::channel_value( ProductScan::WITH_GAPS, (string) $id ) ] ?? 0;
			$report['channels'][ $id ] = array_merge(
				$channel,
				array(
					'listable'     => max( 0, $products - $not_listable ),
					'not_listable' => $not_listable,
					'with_gaps'    => $with_gaps,
					'complete'     => max( 0, $products - $not_listable - $with_gaps ),
				)
			);
		}
		return $report;
	}

	/**
	 * Store checks as they stand now: the store conditions read live, then the
	 * store output checks from the stored report, since those run only in the scan.
	 * Output checks are always recommended, whatever the stored report says, and
	 * one the rules file has turned off since the scan is left out.
	 *
	 * @param array<string, mixed>|null                                                                                                               $report Stored report.
	 * @param array<int, array{id:string,ok:bool|null,blocks:string,level:string,name:string,label:string,why:string,fix:string,fix_url:string}>|null $live   Store conditions already read, or null to read them.
	 * @return array<int, array{id:string,ok:bool|null,blocks:string,group?:string,level:string,name:string,label:string,why:string,fix:string,fix_url:string,conflict?:bool,pending?:bool,skipped?:bool,no_product?:bool,no_policy?:bool,timed_out?:bool,seen_at?:string,source?:string,product?:int}>
	 */
	public function get_store_checks( ?array $report, ?array $live = null ): array {
		$checks   = $live ?? $this->store_conditions->all();
		$live_ids = array_column( $checks, 'id' );
		foreach ( is_array( $report['store_checks'] ?? null ) ? $report['store_checks'] : array() as $check ) {
			if ( ! is_array( $check ) || ! isset( $check['id'], $check['name'] ) || in_array( $check['id'], $live_ids, true ) ) {
				continue;
			}
			// The signing key condition is always read live, so a stored one no longer applies.
			if ( StoreConditions::SIGNING_KEY === $check['id'] || StoreConditions::is_off( (string) $check['id'] ) ) {
				continue;
			}
			$checks[] = array(
				'id'         => (string) $check['id'],
				'ok'         => isset( $check['ok'] ) ? (bool) $check['ok'] : null,
				'blocks'     => (string) ( $check['blocks'] ?? '' ),
				'group'      => (string) ( $check['group'] ?? '' ),
				'level'      => StoreConditions::LEVEL_RECOMMENDED,
				'name'       => (string) $check['name'],
				'label'      => (string) ( $check['label'] ?? '' ),
				'why'        => (string) ( $check['why'] ?? '' ),
				'fix'        => (string) ( $check['fix'] ?? '' ),
				'fix_url'    => (string) ( $check['fix_url'] ?? '' ),
				'conflict'   => ! empty( $check['conflict'] ),
				'pending'    => ! empty( $check['pending'] ),
				'skipped'    => ! empty( $check['skipped'] ),
				'no_product' => ! empty( $check['no_product'] ),
				'no_policy'  => ! empty( $check['no_policy'] ),
				'timed_out'  => ! empty( $check['timed_out'] ),
				'seen_at'    => (string) ( $check['seen_at'] ?? '' ),
				'source'     => sanitize_text_field( (string) ( $check['source'] ?? '' ) ),
				// The product whose page failed, so the found line can name it.
				'product'    => absint( $check['product'] ?? 0 ),
			);
		}
		return $checks;
	}

	/**
	 * The store's requests to its own pages that failed in the last scan, for the support download:
	 * the URL, the status (0 without an answer), where a redirect pointed, the error and how long it took.
	 * Null when there is no report, the report was stored before these were kept, or a newer scan replaced it.
	 *
	 * @param string $generated_at When the report the caller read was made, so both describe one scan.
	 * @return array<int, array{method:string,url:string,status:int,location:string,error:string,ms:int}>|null
	 */
	public function failed_requests( string $generated_at ): ?array {
		$report = get_option( self::REPORT_OPTION );
		if ( ! is_array( $report ) || ! is_array( $report['failed_requests'] ?? null ) || (string) ( $report['generated_at'] ?? '' ) !== $generated_at ) {
			return null;
		}
		$failed = $report['failed_requests'];
		return array_values(
			array_map(
				array( StoreResponses::class, 'redact_failed_request' ),
				array_filter( $failed, 'is_array' )
			)
		);
	}

	/**
	 * The stored report with setup checks read now, or null when there is none.
	 * Output checks stay as the scan stored them.
	 *
	 * @return array<string, mixed>|null
	 */
	public function get_served_report(): ?array {
		$report = $this->get_cached_report();
		if ( null !== $report ) {
			$report['store_checks'] = $this->get_store_checks( $report );
		}
		return $report;
	}

	/**
	 * Run the report and store it, in this request. Not autoloaded: only the readiness screens read it.
	 *
	 * @return array<string, mixed>
	 */
	public function refresh_report(): array {
		$chain = $this->start_refresh();
		// Each call tests one batch, then the last one stores the report.
		do {
			$more = $this->continue_refresh( $chain );
		} while ( $more );
		$report = (array) get_option( self::REPORT_OPTION, array() );
		unset( $report['shared_gtins'], $report['failed_requests'], $report[ self::REPORT_SCAN_ID ] );
		return $report;
	}

	/**
	 * Start a scan that runs one batch per call to continue_refresh(), replacing any scan
	 * in progress. Its progress is kept in SCAN_OPTION, so each batch can run in its own
	 * background action.
	 *
	 * @param array{trigger:string,first:bool,wait:int|null,started:int}|array{} $timing When the scan was queued and started, for scan_timing().
	 *                                                                            Saved with the progress, so a scan never has another one's.
	 * @return string The scan's id, for continue_refresh().
	 */
	public function start_refresh( array $timing = array() ): string {
		// Drop rows a replaced scan wrote for products the last report never covered.
		$previous = get_option( self::SCAN_OPTION );
		if ( is_array( $previous ) ) {
			$this->abandon_refresh( $previous );
		}
		// Taken first, so a save while the product list is read still counts as during the scan.
		$rows_as_of = microtime( true );
		$state      = array_merge(
			$this->start_scan(),
			array(
				'id'         => wp_generate_uuid4(),
				'attempts'   => 0,
				'timing'     => $timing,
				'rows_as_of' => $rows_as_of,
				// Taken before the scan. A product saved while it runs is absent here, so its new rows stay.
				'had_rows'   => ProductFailures::stored_product_ids(),
				// Product ids evaluated, plus unloadable ids skipped on the last attempt so keep_only leaves their rows.
				'tested'     => array(),
			)
		);
		update_option( self::SCAN_OPTION, $state, false );
		return $state['id'];
	}

	/**
	 * Test the next batch of the scan in progress, or, once every batch is tested, store the report.
	 * A batch that ends early is tried again from where the last one stopped, up to MAX_ATTEMPTS times.
	 *
	 * @param string $chain The id start_refresh() returned.
	 * @return bool True while there is more to do; false once the report is stored, or when $chain is not the scan in progress.
	 */
	public function continue_refresh( string $chain ): bool {
		if ( ! $this->is_current( $chain ) ) {
			return false;
		}
		$state = (array) get_option( self::SCAN_OPTION );
		if ( $state['attempts'] >= self::MAX_ATTEMPTS ) {
			// The same batch failed every time: give up and keep the last report rather than loop.
			$this->abandon_refresh( $state );
			return false;
		}
		++$state['attempts'];
		update_option( self::SCAN_OPTION, $state, false );

		if ( $state['position'] < count( $state['ids'] ) ) {
			// Collect first, then store only if this chain is still current: a replaced scan must not write failure rows.
			// On the last attempt, skip products that still fail to load so one broken product cannot freeze every scan.
			$written            = array();
			$skipped_unloadable = array();
			$skip_unloadable    = $state['attempts'] >= self::MAX_ATTEMPTS;
			$state              = $this->scan_batch(
				$state,
				static function ( int $product_id, array $failures ) use ( &$written ): void {
					$written[ $product_id ] = $failures;
				},
				$skip_unloadable,
				$skipped_unloadable
			);
			if ( ! $this->is_current( $chain ) ) {
				return false;
			}
			// ProductScan flushes the runtime cache after the batch; prime again before the store loop.
			_prime_post_caches( array_map( 'intval', array_keys( $written ) ), true, true );
			foreach ( $written as $product_id => $failures ) {
				ProductFailures::store( (int) $product_id, $failures, false );
			}
			// Skipped unloadable ids count as tested so keep_only() leaves their existing rows alone.
			$state['tested'] = array_values(
				array_unique(
					array_merge(
						array_map( 'intval', (array) ( $state['tested'] ?? array() ) ),
						array_map( 'intval', array_keys( $written ) ),
						array_map( 'intval', $skipped_unloadable )
					)
				)
			);
			if ( $skipped_unloadable ) {
				wc_get_logger()->warning(
					sprintf(
						'Agent readiness skipped %d product(s) that failed to load on the last attempt: %s',
						count( $skipped_unloadable ),
						implode( ', ', $skipped_unloadable )
					),
					array( 'source' => 'agent-readiness' )
				);
			}
			$state['attempts'] = 0;
			// A scan that replaced this one while the rows were stored keeps its own progress.
			if ( ! $this->is_current( $chain ) ) {
				return false;
			}
			update_option( self::SCAN_OPTION, $state, false );
			return true;
		}

		$report                         = $this->finish_scan( $state );
		$report['failures_stored']      = true;
		$report[ self::REPORT_SCAN_ID ] = $chain;
		if ( ! $this->is_current( $chain ) ) {
			return false;
		}
		// Store the report first. A failed write leaves the previous report and the rows it counts.
		if ( false === update_option( self::REPORT_OPTION, $report, false ) ) {
			return true;
		}
		if ( ! $this->is_current( $chain ) ) {
			return false;
		}
		$this->keep_tested_rows( $state );
		// Re-check before deleting: a replacement scan must keep its own progress.
		if ( ! $this->is_current( $chain ) ) {
			return false;
		}
		delete_option( self::SCAN_OPTION );
		return false;
	}

	/**
	 * Whether a scan is still the one in progress. A new scan replaces it while a batch
	 * runs, and that batch must not write over the new scan's progress.
	 *
	 * @phpstan-impure
	 *
	 * @param string $chain Scan id.
	 */
	private function is_current( string $chain ): bool {
		$state = get_option( self::SCAN_OPTION );
		return is_array( $state ) && ( $state['id'] ?? '' ) === $chain;
	}

	/**
	 * Stop the scan in progress, if any, keeping the last stored report.
	 */
	public function cancel_refresh(): void {
		$state = get_option( self::SCAN_OPTION );
		if ( is_array( $state ) ) {
			$this->abandon_refresh( $state );
			return;
		}
		delete_option( self::SCAN_OPTION );
	}

	/**
	 * How far the scan in progress is: products tested so far and products to test. Once every
	 * product is tested, the last action checks the store's pages and stores the report.
	 *
	 * @since 11.5.0
	 *
	 * @return array{done:int,total:int}|null Null when no scan has started.
	 */
	public function scan_progress(): ?array {
		$state = get_option( self::SCAN_OPTION );
		if ( ! is_array( $state ) || ! isset( $state['position'], $state['ids'] ) ) {
			return null;
		}
		$total = count( (array) $state['ids'] );
		return array(
			'done'  => min( (int) $state['position'], $total ),
			'total' => $total,
		);
	}

	/**
	 * The timing start_refresh() was given for a scan.
	 *
	 * @since 11.5.0
	 *
	 * @param string $chain Scan id.
	 * @return array{trigger:string,first:bool,wait:int|null,started:int}|array{} Empty when it has none, or is not the scan in progress.
	 */
	public function scan_timing( string $chain ): array {
		$state = get_option( self::SCAN_OPTION );
		return is_array( $state ) && ( $state['id'] ?? '' ) === $chain ? (array) ( $state['timing'] ?? array() ) : array();
	}

	/**
	 * End a scan without storing a report. Removes failure rows it wrote for products the
	 * previous report never covered, so the Products list stays aligned with that report.
	 * Rows a save wrote while the scan ran stay, as when a scan finishes.
	 * A scan whose report is already stored only finishes that cleanup.
	 *
	 * @param array{id?:string,ids?:array<int,int>,had_rows?:array<int,int>,tested?:array<int,int>,rows_as_of?:float} $state Scan progress.
	 */
	private function abandon_refresh( array $state ): void {
		$stored  = get_option( self::REPORT_OPTION );
		$scan_id = (string) ( $state['id'] ?? '' );
		if ( is_array( $stored ) && '' !== $scan_id && ( $stored[ self::REPORT_SCAN_ID ] ?? '' ) === $scan_id ) {
			$this->keep_tested_rows( $state );
			delete_option( self::SCAN_OPTION );
			return;
		}
		$had_rows = array_map( 'intval', (array) ( $state['had_rows'] ?? array() ) );
		$ids      = array_map( 'intval', (array) ( $state['ids'] ?? array() ) );
		// Only products that have rows now: a scan can list thousands that never got any.
		ProductFailures::forget_unless_written_since(
			array_values( array_intersect( array_diff( $ids, $had_rows ), ProductFailures::stored_product_ids() ) ),
			isset( $state['rows_as_of'] ) ? (float) $state['rows_as_of'] : null
		);
		delete_option( self::SCAN_OPTION );
	}

	/**
	 * Drop rows the scan did not test, keeping rows saved while it ran.
	 *
	 * @param array{had_rows?:array<int,int>,tested?:array<int,int>,rows_as_of?:float} $state Scan progress.
	 */
	private function keep_tested_rows( array $state ): void {
		ProductFailures::keep_only(
			array_map( 'intval', (array) ( $state['had_rows'] ?? array() ) ),
			array_map( 'intval', (array) ( $state['tested'] ?? array() ) ),
			isset( $state['rows_as_of'] ) ? (float) $state['rows_as_of'] : null
		);
	}

	/**
	 * Ids of the checks one product fails. A variation is judged by its parent,
	 * as the scan counts it; other products the scan leaves out (other types,
	 * set to Hidden, unpublished) have no issues.
	 *
	 * If the shared-barcode lookup fails, no barcode counts as shared, so a feed export keeps running.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @return array<int, string>
	 */
	public function get_failing_check_ids( \WC_Product $product ): array {
		try {
			$result = $this->check_product( $product );
		} catch ( \RuntimeException $exception ) {
			$scan = new ProductScan();
			$scan->use_shared_gtins( array() );
			$result = $this->judge_product( $product, $scan );
		}
		return null === $result ? array() : array_map( 'strval', array_keys( $result['checks'] ) );
	}

	/**
	 * One product as the scan judges it: each failing check with its field and
	 * effect per channel for this product, and the product's status on each
	 * channel. Null for products the scan leaves out (grouped, external,
	 * unpublished). A variation is judged by its parent.
	 *
	 * For extensions that rank or fix products one at a time; the stored
	 * report keeps only counts and a few example ids per check. Shared GTINs
	 * come from the last stored scan, so a GTIN shared since then, on this
	 * product or another, is flagged at the next scan. Core refuses an exact
	 * duplicate on save, so this is one that differs only by separators or
	 * leading zeros, or a direct meta write. Before the first scan, or past
	 * ProductScan::SHARED_GTINS_LIMIT, they're read from the catalog.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @return array{product_id:int,checks:array<string, array<string, array{field:string,effect:string}>>,statuses:array<string, string>}|null
	 *
	 * @throws \RuntimeException When the shared-barcode lookup fails.
	 */
	public function check_product( \WC_Product $product ): ?array {
		if ( null === $this->product_scan ) {
			$this->product_scan = new ProductScan();
			$stored             = get_option( self::REPORT_OPTION );
			if ( is_array( $stored ) && is_array( $stored['shared_gtins'] ?? null ) ) {
				$this->product_scan->use_shared_gtins( $stored['shared_gtins'] );
			}
		}
		return $this->judge_product( $product, $this->product_scan );
	}

	/**
	 * One product as the given scan judges it. See check_product().
	 *
	 * @param \WC_Product $product Product or variation.
	 * @param ProductScan $scan    Scan to judge with.
	 * @return array{product_id:int,checks:array<string, array<string, array{field:string,effect:string}>>,statuses:array<string, string>}|null
	 *
	 * @throws \RuntimeException When the shared-barcode lookup fails.
	 */
	private function judge_product( \WC_Product $product, ProductScan $scan ): ?array {
		if ( $product instanceof \WC_Product_Variation ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( ! $parent instanceof \WC_Product ) {
				return null;
			}
			$product = $parent;
		}
		if ( ! ProductScan::covers( $product ) ) {
			return null;
		}
		$active = $this->get_active_rules();
		$checks = $scan->failures( $product, $active['rules'], $active['channel_rules'] );
		return array(
			'product_id' => $product->get_id(),
			'checks'     => $checks,
			'statuses'   => ProductScan::statuses( array_values( $checks ) ),
		);
	}

	/**
	 * The checks that run after the rules filter, with their channel maps.
	 * Built once, so the feed path does not rebuild them per product.
	 *
	 * @return array{rules:array<string, ReadinessRule>,channel_rules:array<string, array<string, array{field:string,effect:string}>>}
	 */
	private function get_active_rules(): array {
		if ( null === $this->active_rules ) {
			$channel_rules      = $this->get_channel_rules();
			$this->active_rules = array(
				'rules'         => array_intersect_key( $this->get_default_rules(), $channel_rules ),
				'channel_rules' => $channel_rules,
			);
		}
		return $this->active_rules;
	}
}
