<?php

declare(strict_types=1);

namespace Automattic\WooCommerce\Tests\Internal\ProductFilters;

use Automattic\WooCommerce\Internal\ProductFilters\CacheController;
use Automattic\WooCommerce\Internal\ProductFilters\FilterData;
use Automattic\WooCommerce\Internal\ProductFilters\QueryClauses;

/**
 * Tests for the filter-combination cache entry cap in FilterData.
 */
class FilterDataCacheCapTest extends AbstractProductFiltersTest {
	/**
	 * This class only reads its product catalog inside per-test transactions.
	 */
	protected static function uses_class_product_filter_fixtures(): bool {
		return true;
	}

	/**
	 * System under test.
	 *
	 * @var \Automattic\WooCommerce\Internal\ProductFilters\FilterData
	 */
	private $sut;

	/**
	 * Fixed start time for cache window assertions.
	 *
	 * @var int
	 */
	private $clock = 1000;

	/**
	 * Runs before each test.
	 */
	public function setUp(): void {
		parent::setUp();

		$container        = wc_get_container();
		$this->sut        = new class(
			$container->get( QueryClauses::class ),
			$container->get( \Automattic\WooCommerce\Internal\ProductFilters\TaxonomyHierarchyData::class ),
			$container->get( \Automattic\WooCommerce\Internal\ProductFilters\Params::class )
		) extends FilterData {
			/**
			 * Controlled timestamp shared with the cache spy.
			 *
			 * @var int
			 */
			public $clock;

			/**
			 * Return the controlled timestamp.
			 *
			 * @return int
			 */
			protected function get_current_time(): int {
				return $this->clock;
			}
		};
		$this->sut->clock = &$this->clock;
	}

	/**
	 * Runs after each test.
	 */
	public function tearDown(): void {
		delete_transient( CacheController::CACHE_ENTRY_COUNT_TRANSIENT );
		parent::tearDown();
	}

	/**
	 * @testdox When the cache cap is reached, new combinations are skipped.
	 */
	public function test_cache_cap_skips_new_entries_when_limit_reached() {
		add_filter( 'woocommerce_product_filter_cache_max_entries', fn() => 2 );

		$vars_1 = array_filter(
			( new \WP_Query(
				array(
					'post_type' => 'product',
					'max_price' => 10,
				)
			) )->query_vars
		);
		$vars_2 = array_filter(
			( new \WP_Query(
				array(
					'post_type' => 'product',
					'max_price' => 20,
				)
			) )->query_vars
		);
		$vars_3 = array_filter(
			( new \WP_Query(
				array(
					'post_type' => 'product',
					'max_price' => 30,
				)
			) )->query_vars
		);

		$this->sut->get_stock_status_counts( $vars_1, array( 'instock', 'outofstock', 'onbackorder' ) );
		$this->sut->get_stock_status_counts( $vars_2, array( 'instock', 'outofstock', 'onbackorder' ) );

		$this->assertSame( 2, (int) get_transient( CacheController::CACHE_ENTRY_COUNT_TRANSIENT ) );

		// Third call should be skipped — counter stays at 2.
		$this->sut->get_stock_status_counts( $vars_3, array( 'instock', 'outofstock', 'onbackorder' ) );

		$this->assertSame( 2, (int) get_transient( CacheController::CACHE_ENTRY_COUNT_TRANSIENT ) );
	}

	/**
	 * @testdox When the cap is 0 (disabled), no counter transient is written.
	 */
	public function test_cache_cap_disabled_when_max_entries_is_zero() {
		add_filter( 'woocommerce_product_filter_cache_max_entries', '__return_zero' );

		$vars = array_filter( ( new \WP_Query( array( 'post_type' => 'product' ) ) )->query_vars );
		$this->sut->get_stock_status_counts( $vars, array( 'instock', 'outofstock', 'onbackorder' ) );

		$this->assertFalse( get_transient( CacheController::CACHE_ENTRY_COUNT_TRANSIENT ) );
	}

	/**
	 * @testdox Cache invalidation resets the entry counter.
	 */
	public function test_invalidation_resets_entry_counter() {
		add_filter( 'woocommerce_product_filter_cache_max_entries', fn() => 100 );

		$vars = array_filter( ( new \WP_Query( array( 'post_type' => 'product' ) ) )->query_vars );
		$this->sut->get_stock_status_counts( $vars, array( 'instock', 'outofstock', 'onbackorder' ) );

		$this->assertGreaterThan( 0, (int) get_transient( CacheController::CACHE_ENTRY_COUNT_TRANSIENT ) );

		wc_get_container()->get( CacheController::class )->invalidate_filter_data_cache();

		$this->assertFalse( get_transient( CacheController::CACHE_ENTRY_COUNT_TRANSIENT ) );
	}

	/**
	 * @testdox Counter increments for each filter type, not just each unique combo.
	 */
	public function test_counter_increments_per_filter_type_per_combo() {
		add_filter( 'woocommerce_product_filter_cache_max_entries', fn() => 100 );

		$vars = array_filter( ( new \WP_Query( array( 'post_type' => 'product' ) ) )->query_vars );

		$this->sut->get_filtered_price( $vars );
		$this->sut->get_stock_status_counts( $vars, array( 'instock', 'outofstock', 'onbackorder' ) );
		$this->sut->get_rating_counts( $vars );

		// 3 filter types on the same query vars = 3 cache entries.
		$this->assertSame( 3, (int) get_transient( CacheController::CACHE_ENTRY_COUNT_TRANSIENT ) );
	}

	/**
	 * @testdox Cap is reached after fewer unique combos when multiple filter types are used.
	 */
	public function test_cap_reached_faster_with_multiple_filter_types() {
		add_filter( 'woocommerce_product_filter_cache_max_entries', fn() => 5 );

		$vars_1 = array_filter(
			( new \WP_Query(
				array(
					'post_type' => 'product',
					'max_price' => 10,
				)
			) )->query_vars
		);
		$vars_2 = array_filter(
			( new \WP_Query(
				array(
					'post_type' => 'product',
					'max_price' => 20,
				)
			) )->query_vars
		);

		// First combo: 3 filter types = 3 entries.
		$this->sut->get_filtered_price( $vars_1 );
		$this->sut->get_stock_status_counts( $vars_1, array( 'instock', 'outofstock', 'onbackorder' ) );
		$this->sut->get_rating_counts( $vars_1 );

		$this->assertSame( 3, (int) get_transient( CacheController::CACHE_ENTRY_COUNT_TRANSIENT ) );

		// Second combo: 2 more entries hits the cap (5), third is skipped.
		$this->sut->get_filtered_price( $vars_2 );
		$this->sut->get_stock_status_counts( $vars_2, array( 'instock', 'outofstock', 'onbackorder' ) );
		$this->sut->get_rating_counts( $vars_2 );

		// Counter stops at 5, not 6.
		$this->assertSame( 5, (int) get_transient( CacheController::CACHE_ENTRY_COUNT_TRANSIENT ) );
	}

	/**
	 * @testdox When the cache cap is reached, new product ID entries are skipped.
	 */
	public function test_product_ids_cache_cap_skips_new_entries_when_limit_reached(): void {
		\WC_Cache_Helper::invalidate_cache_group( CacheController::CACHE_GROUP );

		$cap = static function () {
			return 1;
		};
		add_filter( 'woocommerce_product_filter_cache_max_entries', $cap );

		$query_count = 0;
		$counter     = static function ( $posts ) use ( &$query_count ) {
			++$query_count;
			return $posts;
		};

		$cache_prefix   = \WC_Cache_Helper::get_cache_prefix( CacheController::CACHE_GROUP );
		$count_key      = $cache_prefix . 'product_ids_entry_count_' . ( $this->clock + DAY_IN_SECONDS );
		$previous_cache = $GLOBALS['wp_object_cache'];
		$recorded       = array();

		$this->install_cache_spy(
			$previous_cache,
			$recorded,
			array(
				'prefix'    => $cache_prefix,
				'count_key' => $count_key,
			)
		);

		try {
			$vars_1 = array_filter(
				( new \WP_Query(
					array(
						'post_type' => 'product',
						'min_price' => 10,
					)
				) )->query_vars
			);
			$vars_2 = array_filter(
				( new \WP_Query(
					array(
						'post_type' => 'product',
						'max_price' => 20,
					)
				) )->query_vars
			);

			$this->sut->get_filtered_price( $vars_1 );
			$this->assertSame( 1, (int) wp_cache_get( $count_key ) );
			$this->assertCount( 1, $recorded['published_keys'] );
			$vars_1_key = $recorded['published_keys'][0];

			$this->sut->get_filtered_price( $vars_2 );
			$this->assertSame( 1, (int) wp_cache_get( $count_key ) );
			$this->assertSame( array( $vars_1_key ), $recorded['published_keys'] );

			add_filter( 'posts_pre_query', $counter );

			$this->sut->get_stock_status_counts( $vars_1, array( 'instock', 'outofstock', 'onbackorder' ) );
			$this->assertSame( 0, $query_count );

			// Reuses the request-local memo even though the shared cache skipped $vars_2 at the cap.
			$this->sut->get_stock_status_counts( $vars_2, array( 'instock', 'outofstock', 'onbackorder' ) );
			$this->assertSame( 0, $query_count );
			$this->assertSame( 1, (int) wp_cache_get( $count_key ) );
			$this->assertSame( array( $vars_1_key ), $recorded['published_keys'] );
		} finally {
			$this->set_object_cache( $previous_cache );
			remove_filter( 'posts_pre_query', $counter );
			remove_filter( 'woocommerce_product_filter_cache_max_entries', $cap );
			\WC_Cache_Helper::invalidate_cache_group( CacheController::CACHE_GROUP );
		}
	}

	/**
	 * @testdox Setting max entries to 0 disables the product IDs cache cap.
	 */
	public function test_product_ids_cache_cap_disabled_when_max_entries_is_zero(): void {
		\WC_Cache_Helper::invalidate_cache_group( CacheController::CACHE_GROUP );

		$cap = static function () {
			return 0;
		};
		add_filter( 'woocommerce_product_filter_cache_max_entries', $cap );

		$query_count = 0;
		$counter     = static function ( $posts ) use ( &$query_count ) {
			++$query_count;
			return $posts;
		};

		try {
			$vars_1 = array_filter(
				( new \WP_Query(
					array(
						'post_type' => 'product',
						'min_price' => 10,
					)
				) )->query_vars
			);
			$vars_2 = array_filter(
				( new \WP_Query(
					array(
						'post_type' => 'product',
						'max_price' => 20,
					)
				) )->query_vars
			);

			$count_key = \WC_Cache_Helper::get_cache_prefix( CacheController::CACHE_GROUP ) . 'product_ids_entry_count_' . ( $this->clock + DAY_IN_SECONDS );

			$this->sut->get_filtered_price( $vars_1 );
			$this->sut->get_filtered_price( $vars_2 );
			$this->assertFalse( wp_cache_get( $count_key ) );

			add_filter( 'posts_pre_query', $counter );
			$this->sut->get_stock_status_counts( $vars_2, array( 'instock', 'outofstock', 'onbackorder' ) );
			$this->assertSame( 0, $query_count );
		} finally {
			remove_filter( 'posts_pre_query', $counter );
			remove_filter( 'woocommerce_product_filter_cache_max_entries', $cap );
			\WC_Cache_Helper::invalidate_cache_group( CacheController::CACHE_GROUP );
		}
	}

	/**
	 * @testdox Invalidating filter data resets the prefix-scoped product IDs counter.
	 */
	public function test_product_ids_cache_invalidation_resets_counter(): void {
		\WC_Cache_Helper::invalidate_cache_group( CacheController::CACHE_GROUP );

		$cap = static function () {
			return 1;
		};
		add_filter( 'woocommerce_product_filter_cache_max_entries', $cap );

		try {
			$vars_1 = array_filter(
				( new \WP_Query(
					array(
						'post_type' => 'product',
						'min_price' => 10,
					)
				) )->query_vars
			);
			$vars_2 = array_filter(
				( new \WP_Query(
					array(
						'post_type' => 'product',
						'max_price' => 20,
					)
				) )->query_vars
			);

			$this->sut->get_filtered_price( $vars_1 );

			wc_get_container()->get( CacheController::class )->invalidate_filter_data_cache();

			$new_count_key = \WC_Cache_Helper::get_cache_prefix( CacheController::CACHE_GROUP ) . 'product_ids_entry_count_' . ( $this->clock + DAY_IN_SECONDS );
			$this->assertFalse( wp_cache_get( $new_count_key ) );

			$this->sut->get_filtered_price( $vars_2 );
			$this->assertSame( 1, (int) wp_cache_get( $new_count_key ) );
		} finally {
			remove_filter( 'woocommerce_product_filter_cache_max_entries', $cap );
			\WC_Cache_Helper::invalidate_cache_group( CacheController::CACHE_GROUP );
		}
	}

	/**
	 * Swap the cache used by the WordPress cache functions for the duration of a test.
	 *
	 * @param object $cache Cache spy or original cache.
	 */
	private function set_object_cache( $cache ): void {
		$GLOBALS['wp_object_cache'] = $cache; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The cache API reads this global directly. Each test restores it in finally.
	}

	/**
	 * Installs a temporary wp_object_cache spy for verifying TTLs and failure handling.
	 *
	 * @param object $inner    Underlying object cache instance.
	 * @param array  $recorded Output bag populated with `expirations` and `published_keys`.
	 * @param array  $options  Optional flags: `prefix`, `count_key`, `fail_incr`, `fail_entry_set`.
	 * @return void
	 */
	private function install_cache_spy( $inner, array &$recorded, array $options = array() ): void {
		$recorded = array(
			'expirations'    => array(),
			'published_keys' => array(),
		);

		$spy = new class( $inner, $recorded, $options ) {
			/**
			 * Underlying object cache instance.
			 *
			 * @var object
			 */
			private $inner;

			/**
			 * Output bag populated by spy methods.
			 *
			 * @var array
			 */
			private $recorded;

			/**
			 * Cache key prefix for product ID entries.
			 *
			 * @var string
			 */
			private $prefix;

			/**
			 * Counter cache key.
			 *
			 * @var string
			 */
			private $count_key;

			/**
			 * Whether to fail incr() calls for count_key.
			 *
			 * @var bool
			 */
			private $fail_incr;

			/**
			 * Whether to fail set() calls for product ID entries.
			 *
			 * @var bool
			 */
			private $fail_entry_set;

			/**
			 * Optional callback invoked on incr() for count_key.
			 *
			 * @var callable|null
			 */
			private $on_incr;

			/**
			 * Constructor.
			 *
			 * @param object $inner    Underlying object cache instance.
			 * @param array  $recorded Output bag reference.
			 * @param array  $options  Optional spy configuration.
			 */
			public function __construct( $inner, array &$recorded, array $options ) {
				$this->inner          = $inner;
				$this->recorded       = &$recorded;
				$this->prefix         = (string) ( $options['prefix'] ?? '' );
				$this->count_key      = (string) ( $options['count_key'] ?? '' );
				$this->fail_incr      = ! empty( $options['fail_incr'] );
				$this->fail_entry_set = ! empty( $options['fail_entry_set'] );
				$this->on_incr        = $options['on_incr'] ?? null;
			}

			/**
			 * Records expiration passed to add().
			 *
			 * @param int|string $key    Cache key.
			 * @param mixed      $data   Cache value.
			 * @param string     $group  Cache group.
			 * @param int        $expire Cache TTL.
			 * @return bool
			 */
			public function add( $key, $data, $group = 'default', $expire = 0 ) {
				$this->recorded['expirations'][ (string) $key ] = (int) $expire;
				return $this->inner->add( $key, $data, $group, $expire );
			}

			/**
			 * Optionally fails incr() for the counter key.
			 *
			 * @param int|string $key    Cache key.
			 * @param int        $offset Increment amount.
			 * @param string     $group  Cache group.
			 * @return int|false
			 */
			public function incr( $key, $offset = 1, $group = 'default' ) {
				if ( $this->fail_incr && (string) $key === $this->count_key ) {
					return false;
				}
				$result = $this->inner->incr( $key, $offset, $group );
				if ( is_callable( $this->on_incr ) && (string) $key === $this->count_key ) {
					( $this->on_incr )();
				}
				return $result;
			}

			/**
			 * Records expiration and published keys, optionally failing entry writes.
			 *
			 * @param int|string $key    Cache key.
			 * @param mixed      $data   Cache value.
			 * @param string     $group  Cache group.
			 * @param int        $expire Cache TTL.
			 * @return bool
			 */
			public function set( $key, $data, $group = 'default', $expire = 0 ) {
				$key_str                                   = (string) $key;
				$this->recorded['expirations'][ $key_str ] = (int) $expire;

				if ( '' !== $this->prefix && 0 === strpos( $key_str, $this->prefix ) && $key_str !== $this->count_key ) {
					$this->recorded['published_keys'][] = $key_str;
					if ( $this->fail_entry_set ) {
						return false;
					}
				}

				return $this->inner->set( $key, $data, $group, $expire );
			}

			/**
			 * Forwards cache reads with pass-by-reference $found parameter.
			 *
			 * @param int|string $key   Cache key.
			 * @param string     $group Cache group.
			 * @param bool       $force Whether to force update.
			 * @param bool|null  $found Whether key was found.
			 * @return mixed
			 */
			public function get( $key, $group = 'default', $force = false, &$found = null ) {
				return $this->inner->get( $key, $group, $force, $found );
			}

			/**
			 * Proxies all other cache methods.
			 *
			 * @param string $name Method name.
			 * @param array  $args Method arguments.
			 * @return mixed
			 */
			public function __call( $name, $args ) {
				return $this->inner->$name( ...$args );
			}
		};
		$this->set_object_cache( $spy );
	}

	/**
	 * @testdox Product IDs object cache entries use a one-day expiration.
	 */
	public function test_product_ids_cache_uses_day_expiration(): void {
		\WC_Cache_Helper::invalidate_cache_group( CacheController::CACHE_GROUP );

		$cache_prefix       = \WC_Cache_Helper::get_cache_prefix( CacheController::CACHE_GROUP );
		$count_key          = $cache_prefix . 'product_ids_entry_count_' . ( $this->clock + DAY_IN_SECONDS );
		$window_expires_key = $cache_prefix . 'product_ids_entry_count_expires';
		$previous_cache     = $GLOBALS['wp_object_cache'];
		$recorded           = array();

		$this->install_cache_spy( $previous_cache, $recorded );

		try {
			$vars = array_filter(
				( new \WP_Query(
					array(
						'post_type' => 'product',
						'min_price' => 10,
					)
				) )->query_vars
			);

			$this->sut->get_filtered_price( $vars );

			$expirations = $recorded['expirations'];
			$this->assertArrayHasKey( $count_key, $expirations );
			$this->assertSame( DAY_IN_SECONDS, $expirations[ $count_key ] );
			$this->assertArrayHasKey( $window_expires_key, $expirations );
			$this->assertSame( DAY_IN_SECONDS, $expirations[ $window_expires_key ] );

			$product_id_keys = array_filter(
				array_keys( $expirations ),
				static function ( $key ) use ( $cache_prefix, $count_key, $window_expires_key ) {
					return 0 === strpos( $key, $cache_prefix ) && $key !== $count_key && $key !== $window_expires_key;
				}
			);
			$this->assertNotEmpty( $product_id_keys );

			foreach ( $product_id_keys as $key ) {
				$this->assertSame( DAY_IN_SECONDS, $expirations[ $key ] );
			}
		} finally {
			$this->set_object_cache( $previous_cache );
			\WC_Cache_Helper::invalidate_cache_group( CacheController::CACHE_GROUP );
		}
	}

	/**
	 * @testdox Product IDs cache entries expire no later than the active counter window.
	 */
	public function test_product_ids_cache_entry_ttl_matches_remaining_counter_window(): void {
		\WC_Cache_Helper::invalidate_cache_group( CacheController::CACHE_GROUP );

		$remaining_ttl      = 12 * HOUR_IN_SECONDS;
		$cache_prefix       = \WC_Cache_Helper::get_cache_prefix( CacheController::CACHE_GROUP );
		$count_key          = $cache_prefix . 'product_ids_entry_count_' . ( $this->clock + $remaining_ttl );
		$window_expires_key = $cache_prefix . 'product_ids_entry_count_expires';
		$previous_cache     = $GLOBALS['wp_object_cache'];
		$recorded           = array();

		wp_cache_set( $window_expires_key, $this->clock + $remaining_ttl, '', $remaining_ttl );
		wp_cache_set( $count_key, 1, '', $remaining_ttl );

		$this->install_cache_spy(
			$previous_cache,
			$recorded,
			array(
				'prefix'    => $cache_prefix,
				'count_key' => $count_key,
			)
		);

		try {
			$vars = array_filter(
				( new \WP_Query(
					array(
						'post_type' => 'product',
						'min_price' => 10,
					)
				) )->query_vars
			);

			$this->sut->get_filtered_price( $vars );

			$this->assertNotEmpty( $recorded['published_keys'] );
			foreach ( $recorded['published_keys'] as $key ) {
				$this->assertGreaterThan( 0, $recorded['expirations'][ $key ] );
				$this->assertLessThanOrEqual( $remaining_ttl, $recorded['expirations'][ $key ] );
			}
		} finally {
			$this->set_object_cache( $previous_cache );
			\WC_Cache_Helper::invalidate_cache_group( CacheController::CACHE_GROUP );
		}
	}

	/**
	 * @testdox Database errors in the product IDs query are not cached or counted against the cap.
	 */
	public function test_product_ids_cache_skips_publish_on_database_error(): void {
		\WC_Cache_Helper::invalidate_cache_group( CacheController::CACHE_GROUP );

		global $wpdb;
		$cache_prefix        = \WC_Cache_Helper::get_cache_prefix( CacheController::CACHE_GROUP );
		$count_key           = $cache_prefix . 'product_ids_entry_count_' . ( $this->clock + DAY_IN_SECONDS );
		$previous_cache      = $GLOBALS['wp_object_cache'];
		$previous_suppressed = $wpdb->suppress_errors( true );
		$recorded            = array();
		$fail_query          = static function () {
			return 'SELECT nonexistent_column FROM wc_nonexistent_product_ids_table';
		};

		$this->install_cache_spy(
			$previous_cache,
			$recorded,
			array(
				'prefix'    => $cache_prefix,
				'count_key' => $count_key,
			)
		);

		try {
			$vars = array_filter(
				( new \WP_Query(
					array(
						'post_type' => 'product',
						'min_price' => 10,
					)
				) )->query_vars
			);

			add_filter( 'posts_request', $fail_query );
			$this->sut->get_filtered_price( $vars );
			remove_filter( 'posts_request', $fail_query );

			$this->assertEmpty( $recorded['published_keys'] );
			$this->assertFalse( wp_cache_get( $count_key ) );

			$this->sut->get_filtered_price( $vars );
			$this->assertNotEmpty( $recorded['published_keys'] );
		} finally {
			remove_filter( 'posts_request', $fail_query );
			$wpdb->suppress_errors( $previous_suppressed );
			$this->set_object_cache( $previous_cache );
			\WC_Cache_Helper::invalidate_cache_group( CacheController::CACHE_GROUP );
		}
	}

	/**
	 * @testdox Product IDs are not published when publication is delayed past counter expiry.
	 */
	public function test_product_ids_cache_skips_publish_when_reservation_expires_before_set(): void {
		\WC_Cache_Helper::invalidate_cache_group( CacheController::CACHE_GROUP );

		$cache_prefix   = \WC_Cache_Helper::get_cache_prefix( CacheController::CACHE_GROUP );
		$count_key      = $cache_prefix . 'product_ids_entry_count_' . ( $this->clock + DAY_IN_SECONDS );
		$previous_cache = $GLOBALS['wp_object_cache'];
		$recorded       = array();

		$this->install_cache_spy(
			$previous_cache,
			$recorded,
			array(
				'prefix'    => $cache_prefix,
				'count_key' => $count_key,
				'on_incr'   => function () use ( $cache_prefix, $count_key, $previous_cache ) {
					$this->clock += DAY_IN_SECONDS + 1;
					$expires_at   = $this->clock + DAY_IN_SECONDS;
					$previous_cache->delete( $count_key );
					$previous_cache->set( $cache_prefix . 'product_ids_entry_count_expires', $expires_at );
					$previous_cache->set( $cache_prefix . 'product_ids_entry_count_' . $expires_at, 1 );
				},
			)
		);

		try {
			$vars = array_filter(
				( new \WP_Query(
					array(
						'post_type' => 'product',
						'min_price' => 10,
					)
				) )->query_vars
			);

			$this->sut->get_filtered_price( $vars );
			$this->assertEmpty( $recorded['published_keys'] );
			$replacement_key = $cache_prefix . 'product_ids_entry_count_' . ( $this->clock + DAY_IN_SECONDS );
			$this->assertSame( 1, wp_cache_get( $replacement_key ) );
		} finally {
			$this->set_object_cache( $previous_cache );
			\WC_Cache_Helper::invalidate_cache_group( CacheController::CACHE_GROUP );
		}
	}

	/**
	 * @testdox Product IDs are not cached when reserving capacity fails.
	 */
	public function test_product_ids_cache_skips_publish_when_counter_increment_fails(): void {
		\WC_Cache_Helper::invalidate_cache_group( CacheController::CACHE_GROUP );

		$cap = static function () {
			return 1;
		};
		add_filter( 'woocommerce_product_filter_cache_max_entries', $cap );

		$cache_prefix   = \WC_Cache_Helper::get_cache_prefix( CacheController::CACHE_GROUP );
		$count_key      = $cache_prefix . 'product_ids_entry_count_' . ( $this->clock + DAY_IN_SECONDS );
		$previous_cache = $GLOBALS['wp_object_cache'];
		$recorded       = array();

		$this->install_cache_spy(
			$previous_cache,
			$recorded,
			array(
				'prefix'    => $cache_prefix,
				'count_key' => $count_key,
				'fail_incr' => true,
			)
		);

		try {
			$vars = array_filter(
				( new \WP_Query(
					array(
						'post_type' => 'product',
						'min_price' => 10,
					)
				) )->query_vars
			);

			$this->sut->get_filtered_price( $vars );
			$this->assertEmpty( $recorded['published_keys'] );
		} finally {
			$this->set_object_cache( $previous_cache );
			remove_filter( 'woocommerce_product_filter_cache_max_entries', $cap );
			\WC_Cache_Helper::invalidate_cache_group( CacheController::CACHE_GROUP );
		}
	}

	/**
	 * @testdox Reserved product IDs capacity is released when writing the entry fails.
	 */
	public function test_product_ids_cache_releases_reservation_when_entry_write_fails(): void {
		\WC_Cache_Helper::invalidate_cache_group( CacheController::CACHE_GROUP );

		$cap = static function () {
			return 1;
		};
		add_filter( 'woocommerce_product_filter_cache_max_entries', $cap );

		$cache_prefix   = \WC_Cache_Helper::get_cache_prefix( CacheController::CACHE_GROUP );
		$count_key      = $cache_prefix . 'product_ids_entry_count_' . ( $this->clock + DAY_IN_SECONDS );
		$previous_cache = $GLOBALS['wp_object_cache'];
		$recorded       = array();

		$this->install_cache_spy(
			$previous_cache,
			$recorded,
			array(
				'prefix'         => $cache_prefix,
				'count_key'      => $count_key,
				'fail_entry_set' => true,
			)
		);

		try {
			$vars = array_filter(
				( new \WP_Query(
					array(
						'post_type' => 'product',
						'min_price' => 10,
					)
				) )->query_vars
			);

			$this->sut->get_filtered_price( $vars );
			$this->assertSame( 0, (int) wp_cache_get( $count_key ) );
		} finally {
			$this->set_object_cache( $previous_cache );
			remove_filter( 'woocommerce_product_filter_cache_max_entries', $cap );
			\WC_Cache_Helper::invalidate_cache_group( CacheController::CACHE_GROUP );
		}
	}
}
