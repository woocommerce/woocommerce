<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\BlockTypes;

use Automattic\WooCommerce\Internal\ProductFilters\TaxonomyHierarchyData;
use WC_Unit_Test_Case;

/**
 * Tests for the ProductFilterTaxonomy block type.
 */
class ProductFilterTaxonomyTest extends WC_Unit_Test_Case {

	/**
	 * Term counts returned by the product filter data hook.
	 *
	 * @var array
	 */
	private $taxonomy_counts = array();

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		// The container keeps the product_cat hierarchy map across tests, and nothing here clears it when
		// terms are created or deleted. The WC_Unit_Test_Case teardown drops it after each test, but a
		// class that extends WP_UnitTestCase directly can leave one behind, so clear it before as well.
		wc_get_container()->get( TaxonomyHierarchyData::class )->clear_cache( 'product_cat' );

		add_filter( 'woocommerce_pre_product_filter_data', array( $this, 'filter_product_filter_data' ), 10, 4 );
	}

	/**
	 * @testdox Should render decoded taxonomy term labels in checkbox filters.
	 */
	public function test_renders_decoded_taxonomy_term_labels_in_checkbox_filters(): void {
		$term = wp_insert_term( 'Indoor & Tropical Bonsai', 'product_cat' );

		$this->assertNotWPError( $term );

		$term_id                       = (int) $term['term_id'];
		$this->taxonomy_counts         = array( $term_id => 1 );
		$stored_term                   = get_term( $term_id, 'product_cat' );
		$expected_serialized_label     = 'Indoor &amp; Tropical Bonsai';
		$expected_context_label        = 'Indoor \\u0026 Tropical Bonsai';
		$double_encoded_serialization  = 'Indoor &amp;amp; Tropical Bonsai';
		$double_encoded_context_entity = '\\u0026amp;';

		$this->assertSame( 'Indoor &amp; Tropical Bonsai', $stored_term->name, 'Term fixture should use WordPress encoded storage.' );

		$output = $this->render_taxonomy_filter_with_checkbox_list();

		$this->assertStringContainsString( $expected_serialized_label, $output, 'Rendered label should be serialized once for HTML output.' );
		$this->assertStringContainsString( $expected_context_label, $output, 'Interactivity context should contain the decoded label.' );
		$this->assertStringNotContainsString( $double_encoded_serialization, $output, 'Rendered label should not be double-encoded.' );
		$this->assertStringNotContainsString( $double_encoded_context_entity, $output, 'Interactivity context should not contain an encoded entity label.' );
	}

	/**
	 * @testdox Should apply the sort order to subcategories at every level.
	 */
	public function test_sorts_subcategories_at_every_level(): void {
		$fruit  = $this->insert_term( 'Fruit' );
		$apple  = $this->insert_term( 'Apple', $fruit );
		$banana = $this->insert_term( 'Banana', $fruit );
		$cherry = $this->insert_term( 'Cherry', $fruit );
		$kiwi   = $this->insert_term( 'Kiwi', $banana );
		$mango  = $this->insert_term( 'Mango', $banana );

		$this->taxonomy_counts = array(
			$fruit  => 9,
			$apple  => 1,
			$banana => 5,
			$cherry => 3,
			$kiwi   => 2,
			$mango  => 4,
		);

		$output    = $this->render_taxonomy_filter_with_checkbox_list( 'count-desc' );
		$positions = array();
		foreach ( array( 'Fruit', 'Apple', 'Banana', 'Cherry', 'Kiwi', 'Mango' ) as $name ) {
			$positions[ $name ] = strpos( $output, $name );
			$this->assertNotFalse( $positions[ $name ], "$name should be rendered." );
		}
		asort( $positions );

		$this->assertSame( array( 'Fruit', 'Banana', 'Mango', 'Kiwi', 'Cherry', 'Apple' ), array_keys( $positions ) );
	}

	/**
	 * Insert a product category for the test and return its ID.
	 *
	 * @param string $name      Term name.
	 * @param int    $parent_id Parent term ID.
	 * @return int
	 */
	private function insert_term( string $name, int $parent_id = 0 ): int {
		$term = wp_insert_term( $name, 'product_cat', array( 'parent' => $parent_id ) );
		$this->assertNotWPError( $term );

		return (int) $term['term_id'];
	}

	/**
	 * @testdox Should not fatal when get_terms() returns no terms for a hierarchical taxonomy filter.
	 */
	public function test_renders_without_fatal_when_get_terms_returns_no_terms(): void {
		$term = wp_insert_term( 'Hidden Category', 'product_cat' );

		$this->assertNotWPError( $term );

		$term_id               = (int) $term['term_id'];
		$this->taxonomy_counts = array( $term_id => 1 );

		// Simulate a plugin filtering out all terms from get_terms(), while term
		// counts (from a direct SQL query) remain non-empty. See #72170.
		$hide_terms = function ( $terms, $taxonomies, $args ) {
			if ( in_array( 'product_cat', (array) $taxonomies, true ) && empty( $args['object_ids'] ) ) {
				return array();
			}
			return $terms;
		};
		add_filter( 'get_terms', $hide_terms, 10, 3 );
		wc_get_container()->get( TaxonomyHierarchyData::class )->clear_cache( 'product_cat' );

		try {
			$output = $this->render_taxonomy_filter_with_checkbox_list();
		} finally {
			remove_filter( 'get_terms', $hide_terms, 10 );
			wc_get_container()->get( TaxonomyHierarchyData::class )->clear_cache( 'product_cat' );
		}

		$this->assertIsString( $output );
		$this->assertStringNotContainsString( 'Hidden Category', $output );
	}

	/**
	 * Render a taxonomy filter block with a checkbox list inner block.
	 *
	 * @param string $sort_order Sort order attribute, such as name-asc or count-desc.
	 * @return string
	 */
	private function render_taxonomy_filter_with_checkbox_list( string $sort_order = 'name-asc' ): string {
		$taxonomy_block = array(
			'blockName'    => 'woocommerce/product-filter-taxonomy',
			'attrs'        => array(
				'taxonomy'  => 'product_cat',
				'sortOrder' => $sort_order,
			),
			'innerBlocks'  => array(
				array(
					'blockName'    => 'woocommerce/product-filter-checkbox-list',
					'attrs'        => array(),
					'innerBlocks'  => array(),
					'innerHTML'    => '',
					'innerContent' => array(),
				),
			),
			'innerHTML'    => '',
			'innerContent' => array( null ),
		);
		$parsed_block   = array(
			'blockName'    => 'woocommerce/product-filters',
			'attrs'        => array( 'showFilterDrawer' => false ),
			'innerBlocks'  => array( $taxonomy_block ),
			'innerHTML'    => '',
			'innerContent' => array( null ),
		);

		return ( new \WP_Block( $parsed_block ) )->render();
	}

	/**
	 * Filter product filter data for tests.
	 *
	 * @param mixed  $results     Filter data results.
	 * @param string $filter_type Filter type.
	 * @param array  $query_vars  Query variables.
	 * @param array  $extra       Extra filter arguments.
	 * @return mixed
	 */
	public function filter_product_filter_data( $results, string $filter_type, array $query_vars, array $extra ) {
		if ( 'taxonomy' === $filter_type && 'product_cat' === ( $extra['taxonomy'] ?? '' ) ) {
			return $this->taxonomy_counts;
		}

		return $results;
	}
}
