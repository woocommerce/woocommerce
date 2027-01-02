<?php
/**
 * Testing WC_Widget functionality.
 *
 * @package WooCommerce\Tests\Widgets
 */

/**
 * Class for testing WC_Widget functionality.
 */
class WC_Tests_Widget extends WC_Unit_Test_Case {
	/**
	 * Test instance creation
	 *
	 * @return void
	 */
	public function test_instance() {
		require_once __DIR__ . '/class-dummy-widget.php';
		$dummy_widget = new Dummy_Widget();
		$this->assertTrue( property_exists( $dummy_widget, 'widget_id' ) );
	}

	/**
	 * Test widget caching.
	 *
	 * @return void
	 */
	public function test_caching() {
		global $wp_widget_factory;
		require_once __DIR__ . '/class-dummy-widget.php';
		register_widget( 'Dummy_Widget' );

		$dummy_widget = $wp_widget_factory->widgets['Dummy_Widget'];

		// Uncached widget.
		ob_start();
		$cache_hit = $dummy_widget->get_cached_widget( array( 'widget_id' => $dummy_widget->widget_id ) );
		$output    = ob_get_clean();
		$this->assertFalse( $cache_hit );
		$this->assertEmpty( $output );

		// Render widget to prime the cache.
		ob_start();
		$dummy_widget->widget( array( 'widget_id' => $dummy_widget->widget_id ), array() );
		ob_get_clean();

		// Cached widget.
		ob_start();
		$cache_hit = $dummy_widget->get_cached_widget( array( 'widget_id' => $dummy_widget->widget_id ) );
		$output    = ob_get_clean();
		$this->assertTrue( $cache_hit );
		$this->assertEquals( 'Dummy', $output );
	}

	/**
	 * Test widget form.
	 *
	 * @return void
	 */
	public function test_form() {
		global $wp_widget_factory;
		require_once __DIR__ . '/class-dummy-widget.php';
		register_widget( 'Dummy_Widget' );
		$dummy_widget = $wp_widget_factory->widgets['Dummy_Widget'];
		$this->assertEmpty( $dummy_widget->form( array( 'widget_id' => $dummy_widget->widget_id ) ) );
	}

	/**
	 * @testdox Should keep every queried term in the current page URL when a request names more than one.
	 *
	 * @testWith ["product_cat", "product_cat=first,second", "product_cat=first%2Csecond"]
	 *           ["product_cat", "product_cat=first+second", "product_cat=first%2Bsecond"]
	 *           ["product_tag", "product_tag=first,second", "product_tag=first%2Csecond"]
	 *           ["product_tag", "product_tag=first+second", "product_tag=first%2Bsecond"]
	 *           ["product_tag", "product_tag[]=first&product_tag[]=second", "product_tag=first%2Csecond"]
	 *
	 * @param string $taxonomy       Taxonomy being viewed.
	 * @param string $request_query  Query string of the request.
	 * @param string $expected_query Query string expected in the current page URL.
	 */
	public function test_current_page_url_with_multiple_terms( string $taxonomy, string $request_query, string $expected_query ): void {
		require_once __DIR__ . '/class-dummy-widget.php';
		// Sanitizing either combination of slugs gives us "firstsecond".
		foreach ( array( 'first', 'second', 'firstsecond' ) as $slug ) {
			self::factory()->term->create(
				array(
					'taxonomy' => $taxonomy,
					'slug'     => $slug,
				)
			);
		}

		$this->go_to( home_url( "/?{$request_query}" ) );

		$method = new ReflectionMethod( WC_Widget::class, 'get_current_page_url' );
		$method->setAccessible( true );

		$this->assertSame( home_url( "/?{$expected_query}" ), $method->invoke( new Dummy_Widget() ) );
	}

	/**
	 * @testdox Should keep every queried term in the current page URL when pretty permalinks are on.
	 *
	 * @testWith ["product_cat", "product-category", ["first", "second", "firstsecond"], "first+second"]
	 *           ["product_tag", "product-tag", ["first", "second", "firstsecond"], "first+second"]
	 *           ["product_cat", "product-category", ["\u0444", "\u0430"], "%D1%84+%D0%B0"]
	 *           ["product_tag", "product-tag", ["\u0444", "\u0430"], "%D1%84+%D0%B0"]
	 *
	 * @param string   $taxonomy Taxonomy being viewed.
	 * @param string   $base     Permalink base of the taxonomy.
	 * @param string[] $slugs    Term slugs to create; the first two are queried.
	 * @param string   $segment  Path segment expected for the queried terms.
	 */
	public function test_current_page_url_with_multiple_terms_and_pretty_permalinks( string $taxonomy, string $base, array $slugs, string $segment ): void {
		require_once __DIR__ . '/class-dummy-widget.php';
		foreach ( $slugs as $slug ) {
			self::factory()->term->create(
				array(
					'taxonomy' => $taxonomy,
					'slug'     => $slug,
				)
			);
		}

		$this->set_permalink_structure( '/%postname%/' );
		get_taxonomy( $taxonomy )->add_rewrite_rules();
		flush_rewrite_rules( false );

		try {
			$this->go_to( home_url( "/?{$taxonomy}={$slugs[0]}+{$slugs[1]}" ) );

			$method = new ReflectionMethod( WC_Widget::class, 'get_current_page_url' );
			$method->setAccessible( true );
			$url = $method->invoke( new Dummy_Widget() );

			$this->assertSame( home_url( "/{$base}/{$segment}/" ), $url );

			// Following the link must still query both terms.
			$this->go_to( $url );

			$parts = explode( '+', get_query_var( $taxonomy ) );
			$this->assertCount( 2, $parts );
			foreach ( $parts as $part ) {
				$this->assertInstanceOf( WP_Term::class, get_term_by( 'slug', $part, $taxonomy ) );
			}

			// The link built on the path request, whose query var is still percent-encoded, must be the same.
			$this->assertSame( $url, $method->invoke( new Dummy_Widget() ) );
		} finally {
			$this->set_permalink_structure( '' );
		}
	}

	/**
	 * @testdox Should keep every queried term and the sort order in the Brand widget's links when a request names more than one term.
	 *
	 * @testWith ["product_cat", ","]
	 *           ["product_cat", "+"]
	 *           ["product_tag", ","]
	 *           ["product_tag", "+"]
	 *
	 * @param string $taxonomy  Taxonomy being viewed.
	 * @param string $separator Separator between the term slugs.
	 */
	public function test_brand_nav_page_base_url_with_multiple_terms( string $taxonomy, string $separator ): void {
		if ( ! class_exists( 'WC_Widget_Brand_Nav' ) ) {
			require_once WC()->plugin_path() . '/includes/widgets/class-wc-widget-brand-nav.php';
		}
		foreach ( array( 'first', 'second', 'firstsecond' ) as $slug ) {
			self::factory()->term->create(
				array(
					'taxonomy' => $taxonomy,
					'slug'     => $slug,
				)
			);
		}
		$slugs = "first{$separator}second";

		$this->go_to( home_url( "/?{$taxonomy}={$slugs}&orderby=menu_order" ) );

		$method = new ReflectionMethod( WC_Widget_Brand_Nav::class, 'get_page_base_url' );
		$method->setAccessible( true );

		$this->assertSame(
			home_url( "/?{$taxonomy}=" . rawurlencode( $slugs ) . '&orderby=menu_order' ),
			$method->invoke( new WC_Widget_Brand_Nav(), 'product_brand' )
		);
	}

	/**
	 * @testdox Should preserve extension-provided recently viewed cookie IDs in widget queries.
	 */
	public function test_recently_viewed_widget_query_preserves_extension_cookie_ids(): void {
		$viewed_product_ids = range( 1, 20 );
		$query_args         = array();
		$query_args_filter  = static function ( $args ) use ( &$query_args ) {
			$query_args = $args;

			return $args;
		};
		$cookies            = $_COOKIE; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Preserve global test cookie state.

		$_COOKIE['woocommerce_recently_viewed'] = implode( '|', $viewed_product_ids );
		add_filter( 'woocommerce_recently_viewed_products_widget_query_args', $query_args_filter );

		try {
			$sut = new WC_Widget_Recently_Viewed();

			ob_start();
			try {
				$sut->widget( array(), array() );
			} finally {
				ob_end_clean();
			}

			$this->assertSame(
				array_reverse( $viewed_product_ids ),
				$query_args['post__in'],
				'The recently viewed widget query should preserve every product ID provided through the shared cookie.'
			);
		} finally {
			remove_filter( 'woocommerce_recently_viewed_products_widget_query_args', $query_args_filter );

			$_COOKIE = $cookies;
		}
	}
}
