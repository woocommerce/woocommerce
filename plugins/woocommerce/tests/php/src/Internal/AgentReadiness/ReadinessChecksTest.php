<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\AgentReadiness;

use Automattic\WooCommerce\Internal\AgentReadiness\AgentReadiness;
use Automattic\WooCommerce\Internal\AgentReadiness\Checks\DuplicateGtinCheck;
use Automattic\WooCommerce\Internal\AgentReadiness\Checks\ImageTooSmallCheck;
use Automattic\WooCommerce\Internal\AgentReadiness\Checks\MissingBrandCheck;
use Automattic\WooCommerce\Internal\AgentReadiness\Checks\MissingGtinCheck;
use Automattic\WooCommerce\Internal\AgentReadiness\Checks\MissingRegularPriceCheck;
use Automattic\WooCommerce\Internal\AgentReadiness\Checks\SimpleCheck;
use Automattic\WooCommerce\Internal\AgentReadiness\FeedChannels;
use Automattic\WooCommerce\Internal\AgentReadiness\ProductFields;
use Automattic\WooCommerce\Internal\AgentReadiness\ProductScan;
use Automattic\WooCommerce\Internal\AgentReadiness\ReadinessRule;
use Automattic\WooCommerce\Internal\AgentReadiness\StoreConditions;
use Automattic\WooCommerce\Internal\ComingSoon\ComingSoonHelper;
use WC_Helper_Product;
use WC_Unit_Test_Case;

/**
 * Tests for the agent readiness checks.
 */
class ReadinessChecksTest extends WC_Unit_Test_Case {

	/**
	 * Shared scan for the checks.
	 *
	 * @var ProductScan
	 */
	private ProductScan $scan;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->scan = new ProductScan();
	}

	/**
	 * @testdox A physical product with no brand fails; a brand term or a virtual product passes.
	 */
	public function test_missing_brand(): void {
		$sut     = new MissingBrandCheck();
		$product = WC_Helper_Product::create_simple_product();

		$this->assertTrue( $sut->fails( $product, $this->scan ), 'A product with no brand should fail' );

		wp_set_object_terms( $product->get_id(), 'Acme', 'product_brand' );
		$this->assertFalse( $sut->fails( wc_get_product( $product->get_id() ), $this->scan ), 'A product with a brand term should pass' );

		$virtual = WC_Helper_Product::create_simple_product( true, array( 'virtual' => true ) );
		$this->assertFalse( $sut->fails( $virtual, $this->scan ), 'A virtual product is not asked for a brand' );
	}

	/**
	 * @testdox The simple checks cover every channel and judge categories and variations.
	 */
	public function test_simple_checks(): void {
		$table = SimpleCheck::table();
		foreach ( $table as $id => $check ) {
			$this->assertSame( $id, $check->id() );
			$expected = 'image_alt_text' === $id ? array() : array_keys( FeedChannels::all() );
			$this->assertSame( $expected, array_keys( $check->channels() ), "$id names a field on every channel, or none for a page check" );
		}

		$simple = WC_Helper_Product::create_simple_product();
		$this->assertTrue( $table['uncategorised']->fails( $simple, $this->scan ), 'Only the default category' );
		$category = wp_insert_term( 'Mugs', 'product_cat' );
		$simple->set_category_ids( array( $category['term_id'] ) );
		$this->assertFalse( $table['uncategorised']->fails( $simple, $this->scan ) );
		$this->assertFalse( $table['missing_variation_images']->fails( $simple, $this->scan ), 'A simple product has no variations' );
		$this->assertFalse( $table['variation_attributes_not_set']->fails( $simple, $this->scan ) );

		$variable  = WC_Helper_Product::create_variation_product();
		$variation = wc_get_product( $variable->get_children()[0] );
		$this->assertTrue( $table['missing_variation_images']->fails( $variable, $this->scan ), 'Variations without their own image' );
		$attributes = $variation->get_attributes();
		$variation->set_attributes( array_fill_keys( array_keys( $attributes ), '' ) );
		$variation->save();
		$this->assertTrue( $table['variation_attributes_not_set']->fails( wc_get_product( $variable->get_id() ), $this->scan ), 'A variation set to "any"' );
		$this->assertContains( $variation->get_id(), $table['variation_attributes_not_set']->failing_variations( wc_get_product( $variable->get_id() ), $this->scan ) );

		$variable->set_attributes( array() );
		$variable->save();
		$whole = wc_get_product( $variable->get_id() );
		$this->assertTrue( $table['variation_attributes_not_set']->fails( $whole, $this->scan ), 'No variation attribute on the parent' );
		$this->assertNull( $table['variation_attributes_not_set']->failing_variations( $whole, $this->scan ), 'The blank child does not shrink a parent-level failure to one variation' );
	}

	/**
	 * @testdox Image alt text is read from the main image only: not the gallery, and a variable product by its own image.
	 */
	public function test_image_alt_text(): void {
		$sut     = SimpleCheck::table()['image_alt_text'];
		$image   = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		$gallery = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		$product = WC_Helper_Product::create_simple_product();
		$this->assertFalse( $sut->fails( $product, $this->scan ), 'No image is missing_images, not this check' );

		$product->set_image_id( $image );
		$product->set_gallery_image_ids( array( $gallery ) );
		$product->save();
		$this->assertTrue( $sut->fails( $product, $this->scan ) );
		update_post_meta( $image, '_wp_attachment_image_alt', '  ' );
		$this->assertTrue( $sut->fails( $product, $this->scan ), 'Blank alt text is no alt text' );
		update_post_meta( $image, '_wp_attachment_image_alt', 'Blue wool beanie' );
		$this->assertFalse( $sut->fails( $product, $this->scan ), 'A gallery image without alt text does not count' );

		$variable  = WC_Helper_Product::create_variation_product();
		$variation = wc_get_product( $variable->get_children()[0] );
		$variation->set_image_id( $gallery );
		$variation->save();
		$variable->set_image_id( $image );
		$variable->save();
		$this->assertFalse( $sut->fails( wc_get_product( $variable->get_id() ), $this->scan ), 'A variation image without alt text does not count' );
	}

	/**
	 * @testdox A check with no channel lists the product with no channel effect, and the rules filter can still remove it.
	 */
	public function test_check_with_no_channel(): void {
		StoreOutputChecksTest::block_requests();
		$product = WC_Helper_Product::create_simple_product();
		wp_set_object_terms( $product->get_id(), 'Acme', 'product_brand' );
		$image = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		$product->set_image_id( $image );
		$product->save();
		$readiness = wc_get_container()->get( AgentReadiness::class );

		$result = $readiness->check_product( wc_get_product( $product->get_id() ) );
		$this->assertArrayHasKey( 'image_alt_text', $result['checks'] );
		$this->assertSame( array(), $result['checks']['image_alt_text'] );

		$checks = array_column( $readiness->get_report()['checks'], null, 'id' );
		$this->assertSame( 1, $checks['image_alt_text']['count'] );

		add_filter(
			'woocommerce_agent_readiness_rules',
			static function ( $rules ) {
				unset( $rules['image_alt_text'] );
				return $rules;
			}
		);
		$this->assertArrayNotHasKey( 'image_alt_text', wc_get_container()->get( AgentReadiness::class )->get_channel_rules() );
	}

	/**
	 * @testdox The payment method check passes while any gateway is turned on.
	 */
	public function test_payment_method_condition(): void {
		$gateways = WC()->payment_gateways()->payment_gateways();
		$enabled  = array_map( static fn( $gateway ) => $gateway->enabled, $gateways );
		$sut      = wc_get_container()->get( StoreConditions::class );
		$ok       = static fn() => array_column( $sut->all(), 'ok', 'id' )['payment_method'];
		$this->assertNotEmpty( $gateways, 'Core registers its gateways' );
		try {
			foreach ( $gateways as $gateway ) {
				$gateway->enabled = 'no';
			}
			$this->assertFalse( $ok() );

			reset( $gateways )->enabled = 'yes';
			$this->assertTrue( $ok() );
		} finally {
			foreach ( $gateways as $id => $gateway ) {
				$gateway->enabled = $enabled[ $id ];
			}
		}
	}

	/**
	 * @testdox A brand set only in Google for WooCommerce still fails, but no longer counts against Google.
	 */
	public function test_missing_brand_with_google_feed_brand(): void {
		$sut     = new MissingBrandCheck();
		$product = WC_Helper_Product::create_simple_product();
		$product->update_meta_data( '_wc_gla_brand', 'Acme' );
		$product->save();

		$this->assertTrue( $sut->fails( $product, $this->scan ), 'ChatGPT and Copilot do not read the Google for WooCommerce brand' );
		$channels = $sut->channels_for( $product, $sut->channels() );
		$this->assertArrayNotHasKey( FeedChannels::GOOGLE, $channels );
		$this->assertArrayHasKey( FeedChannels::CHATGPT, $channels );
	}

	/**
	 * @testdox A product's brand is the store's when it matches the store name, ignoring case, extra spaces and entities; several brands, another brand, none, or a store with no name don't match.
	 */
	public function test_is_store_brand(): void {
		$name = get_option( 'blogname' );
		update_option( 'blogname', 'Hill &amp; Vale  Roasters' );
		try {
			$product = WC_Helper_Product::create_simple_product();
			$this->assertFalse( ProductFields::is_store_brand( $product ), 'No brand' );

			wp_set_object_terms( $product->get_id(), ' hill & vale roasters ', 'product_brand' );
			$this->assertTrue( ProductFields::is_store_brand( wc_get_product( $product->get_id() ) ), 'Case, spaces and entities differ' );

			wp_set_object_terms( $product->get_id(), array( 'Hill & Vale Roasters', 'Acme' ), 'product_brand' );
			$this->assertFalse( ProductFields::is_store_brand( wc_get_product( $product->get_id() ) ), 'Several brands' );

			wp_set_object_terms( $product->get_id(), 'Acme', 'product_brand' );
			$this->assertFalse( ProductFields::is_store_brand( wc_get_product( $product->get_id() ) ), 'Another brand' );

			update_option( 'blogname', 'Acme' );
			wp_set_object_terms( $product->get_id(), 'Acme [gallery]', 'product_brand' );
			$this->assertFalse( ProductFields::is_store_brand( wc_get_product( $product->get_id() ) ), 'Shortcode-like text is part of the brand name' );

			update_option( 'blogname', 'Salt, Pepper' );
			wp_set_object_terms( $product->get_id(), array( 'Salt', 'Pepper' ), 'product_brand' );
			$this->assertFalse( ProductFields::is_store_brand( wc_get_product( $product->get_id() ) ), 'Two brands joined with a comma are not one brand' );
			wp_set_object_terms( $product->get_id(), 'Salt, Pepper', 'product_brand' );
			$this->assertTrue( ProductFields::is_store_brand( wc_get_product( $product->get_id() ) ), 'One brand whose name contains a comma' );

			update_option( 'blogname', '' );
			wp_set_object_terms( $product->get_id(), array(), 'product_brand' );
			$this->assertFalse( ProductFields::is_store_brand( wc_get_product( $product->get_id() ) ), 'No store name and no brand' );
		} finally {
			update_option( 'blogname', $name );
		}
	}

	/**
	 * @testdox A variable product fails when any published variation lacks its own GTIN; the parent needs none, and virtual or disabled variations are skipped.
	 */
	public function test_missing_gtin_per_variation(): void {
		$sut      = new MissingGtinCheck();
		$variable = WC_Helper_Product::create_variation_product();
		$children = $variable->get_children();
		$this->assertGreaterThan( 1, count( $children ) );
		$this->assertTrue( $sut->fails( wc_get_product( $variable->get_id() ), $this->scan ), 'No variation has a GTIN' );

		foreach ( $children as $i => $child_id ) {
			update_post_meta( $child_id, '_global_unique_id', (string) ( 4006381333000 + $i ) );
		}
		$this->assertFalse( $sut->fails( wc_get_product( $variable->get_id() ), $this->scan ), 'Every variation has its own GTIN; the parent has none' );

		$last = wc_get_product( end( $children ) );
		delete_post_meta( $last->get_id(), '_global_unique_id' );
		$this->assertTrue( $sut->fails( wc_get_product( $variable->get_id() ), $this->scan ), 'One variation has no GTIN of its own, even though the others do' );

		$last = wc_get_product( $last->get_id() );
		$last->set_virtual( true );
		$last->save();
		$this->assertFalse( $sut->fails( wc_get_product( $variable->get_id() ), $this->scan ), 'A virtual variation is not asked for a GTIN' );

		$disabled = WC_Helper_Product::create_variation_product();
		foreach ( $disabled->get_children() as $child_id ) {
			wp_update_post(
				array(
					'ID'          => $child_id,
					'post_status' => 'private',
				)
			);
		}
		$this->assertFalse( $sut->fails( wc_get_product( $disabled->get_id() ), $this->scan ), 'With every variation disabled, the parent is not asked for a GTIN' );
	}

	/**
	 * @testdox A product with no GTIN but a brand and an MPN no longer counts against Google.
	 */
	public function test_missing_gtin_with_brand_and_mpn(): void {
		$sut     = new MissingGtinCheck();
		$product = WC_Helper_Product::create_simple_product();
		$this->assertArrayHasKey( FeedChannels::GOOGLE, $sut->channels_for( $product, $sut->channels() ), 'No brand and no MPN' );

		$product->update_meta_data( '_wc_gla_mpn', 'AC-100' );
		$product->save();
		$this->assertArrayHasKey( FeedChannels::GOOGLE, $sut->channels_for( $product, $sut->channels() ), 'An MPN without a brand is not enough' );

		$product->update_meta_data( '_wc_gla_brand', 'Acme' );
		$product->save();
		$this->assertTrue( $sut->fails( $product, $this->scan ) );
		$channels = $sut->channels_for( $product, $sut->channels() );
		$this->assertArrayNotHasKey( FeedChannels::GOOGLE, $channels );
		$this->assertArrayHasKey( FeedChannels::COPILOT, $channels );

		$branded = WC_Helper_Product::create_simple_product();
		wp_set_object_terms( $branded->get_id(), 'Acme', 'product_brand' );
		$branded = wc_get_product( $branded->get_id() );
		$branded->update_meta_data( '_wc_gla_mpn', 'AC-200' );
		$branded->save();
		$this->assertArrayNotHasKey( FeedChannels::GOOGLE, $sut->channels_for( $branded, $sut->channels() ), 'A WooCommerce Brands brand counts too' );
	}

	/**
	 * @testdox A variable product with some unpriced variations fails as a gap; with none priced it can't be listed.
	 */
	public function test_missing_price_on_partly_priced_variable_product(): void {
		$sut      = new MissingRegularPriceCheck();
		$product  = WC_Helper_Product::create_variation_product();
		$children = $product->get_children();

		$this->assertFalse( $sut->fails( wc_get_product( $product->get_id() ), $this->scan ), 'A fully priced variable product should pass' );

		$this->unprice( (int) $children[0] );
		$partly = wc_get_product( $product->get_id() );

		$this->assertTrue( $sut->fails( $partly, $this->scan ), 'A partly priced variable product should fail' );
		$effects = array_unique( array_column( $sut->channels_for( $partly, $sut->channels() ), 'effect' ) );
		$this->assertSame( array( ReadinessRule::EFFECT_GAPS ), array_values( $effects ), 'Priced variations still list, so the effect is a gap' );

		foreach ( $children as $child_id ) {
			$this->unprice( (int) $child_id );
		}
		$unpriced = wc_get_product( $product->get_id() );

		$this->assertTrue( $sut->fails( $unpriced, $this->scan ), 'A variable product with no priced variation should fail' );
		$effects = array_unique( array_column( $sut->channels_for( $unpriced, $sut->channels() ), 'effect' ) );
		$this->assertSame( array( ReadinessRule::EFFECT_NOT_LISTABLE ), array_values( $effects ), 'With no price at all the product can\'t be listed' );
	}

	/**
	 * @testdox GTIN validation checks length and check digit and keeps leading zeros.
	 *
	 * @testWith ["036000291452", true]
	 *           ["0036000291452", true]
	 *           ["00036000291452", true]
	 *           ["036000291453", false]
	 *           ["96385074", true]
	 *           ["4006381333931", true]
	 *           ["4006381333932", false]
	 *           ["0306406152", false]
	 *           ["12345", false]
	 *           ["ABC000291452", false]
	 *
	 * @param string $gtin     GTIN as stored.
	 * @param bool   $expected Whether it is valid.
	 */
	public function test_is_valid_gtin( string $gtin, bool $expected ): void {
		$this->assertSame( $expected, ProductFields::is_valid_gtin( ProductFields::normalise_gtin( $gtin ) ) );
	}

	/**
	 * @testdox A GTIN with hyphens and spaces is normalised before validation.
	 */
	public function test_invalid_gtin_check_normalises_separators(): void {
		$sut     = SimpleCheck::table()['invalid_gtin'];
		$valid   = WC_Helper_Product::create_simple_product( true, array( 'global_unique_id' => '4006-3813 33931' ) );
		$invalid = WC_Helper_Product::create_simple_product( true, array( 'global_unique_id' => '4006381333932' ) );

		$this->assertFalse( $sut->fails( $valid, $this->scan ), 'A valid GTIN with separators should pass' );
		$this->assertTrue( $sut->fails( $invalid, $this->scan ), 'A GTIN with a wrong check digit should fail' );
	}

	/**
	 * @testdox GTINs that differ only by a narrow no-break space or a byte order mark count as duplicates.
	 */
	public function test_duplicate_gtin_strips_the_same_separators_as_validation(): void {
		$sut    = new DuplicateGtinCheck();
		$plain  = WC_Helper_Product::create_simple_product();
		$narrow = WC_Helper_Product::create_simple_product();
		$bom    = WC_Helper_Product::create_simple_product();
		$other  = WC_Helper_Product::create_simple_product();
		// Written to meta directly, as imports do, past core's uniqueness check.
		update_post_meta( $plain->get_id(), '_global_unique_id', '4006381333931' );
		update_post_meta( $narrow->get_id(), '_global_unique_id', "4006381\u{202F}333931" );
		update_post_meta( $bom->get_id(), '_global_unique_id', "\u{FEFF}036000291452" );
		update_post_meta( $other->get_id(), '_global_unique_id', '036000291452' );

		foreach ( array( $plain, $narrow, $bom, $other ) as $product ) {
			$this->assertTrue( $sut->fails( wc_get_product( $product->get_id() ), $this->scan ), 'Product ' . $product->get_id() . ' shares its GTIN' );
		}
	}

	/**
	 * @testdox The duplicate check compares stored GTINs, as the scan does, not a value a filter puts on the GTIN or a barcode plugin field.
	 */
	public function test_duplicate_gtin_reads_stored_values(): void {
		$first  = WC_Helper_Product::create_simple_product();
		$second = WC_Helper_Product::create_simple_product();
		update_post_meta( $first->get_id(), '_alg_ean', '4006381333931' );
		update_post_meta( $second->get_id(), '_alg_ean', '4006381333931' );
		$first_id = $first->get_id();
		$filter   = static function ( $gtin, $product ) use ( $first_id ) {
			return $product instanceof \WC_Product && $product->get_id() === $first_id ? '036000291452' : $gtin;
		};
		$sut      = new DuplicateGtinCheck();
		foreach ( array( 'woocommerce_product_get_global_unique_id', 'woocommerce_product_get__alg_ean' ) as $hook ) {
			add_filter( $hook, $filter, 10, 2 );
			try {
				$this->assertTrue( $sut->fails( wc_get_product( $first_id ), new ProductScan() ), "The first product stores the shared GTIN ($hook)" );
				$this->assertTrue( $sut->fails( wc_get_product( $second->get_id() ), new ProductScan() ), "The second product stores the shared GTIN ($hook)" );
			} finally {
				remove_filter( $hook, $filter, 10 );
			}
		}
	}

	/**
	 * @testdox Shared GTINs are the ones the MySQL query with TRIM( LEADING '0' ) found: leading zeros and separators ignored, one owner per variable product, unpublished products and variations left out, barcode plugin fields read in order.
	 */
	public function test_shared_gtins_match_the_mysql_query(): void {
		global $wpdb;
		$set    = static function ( int $id, string $gtin ): void {
			update_post_meta( $id, '_global_unique_id', $gtin );
		};
		$simple = static fn( string $status = 'publish' ): int => WC_Helper_Product::create_simple_product( true, array( 'status' => $status ) )->get_id();

		// One GTIN on three products, written with a leading zero and with separators.
		$set( $simple(), '4006381333931' );
		$set( $simple(), '04006381333931' );
		$set( $simple(), "4006-381\u{00A0}333931" );
		// A no-break space only.
		$set( $simple(), "\u{202F}12345601" );
		$set( $simple(), '12345601' );
		// A variable product and its variations with one GTIN: one owner.
		$variable = WC_Helper_Product::create_variation_product();
		$set( $variable->get_id(), '036000291452' );
		foreach ( $variable->get_children() as $child_id ) {
			$set( $child_id, '0036000291452' );
		}
		// A draft product, and a variation of a draft parent, don't count.
		$set( $simple(), '96385074' );
		$set( $simple( 'draft' ), '96385074' );
		$draft = WC_Helper_Product::create_variation_product();
		wp_update_post(
			array(
				'ID'          => $draft->get_id(),
				'post_status' => 'draft',
			)
		);
		$set( $draft->get_children()[0], '12345670' );
		$set( $simple(), '12345670' );
		// A disabled variation of a published parent doesn't count.
		$disabled = WC_Helper_Product::create_variation_product();
		$hidden   = $disabled->get_children()[0];
		wp_update_post(
			array(
				'ID'          => $hidden,
				'post_status' => 'private',
			)
		);
		$set( $hidden, '55123457' );
		$set( $simple(), '55123457' );
		// Barcode plugin fields: one GTIN in three plugins' fields, and a plugin value
		// behind a filled WooCommerce field that is not read.
		update_post_meta( $simple(), '_alg_ean', '73513537' );
		update_post_meta( $simple(), '_ts_gtin', '0073513537' );
		$behind = $simple();
		$set( $behind, ' ' );
		update_post_meta( $behind, '_wc_gla_gtin', '73513537' );
		$hides = $simple();
		$set( $hides, '50000003' );
		update_post_meta( $hides, '_wc_gla_gtin', '96385074' );

		$saw    = false;
		$marked = static function ( $query ) use ( &$saw ) {
			$saw = $saw || false !== strpos( (string) $query, "pm.meta_key IN ( '_global_unique_id'" );
			return $query;
		};
		add_filter( 'query', $marked );
		$found = ( new ProductScan() )->shared_gtins();
		remove_filter( 'query', $marked );
		$this->assertTrue( $saw, 'The catalog query is the one a stored scan is checked against' );
		sort( $found );
		$this->assertSame( array( '12345601', '73513537', '4006381333931' ), $found );
		if ( ! empty( $wpdb->is_mysql ) ) {
			$this->assertSame( $this->shared_gtins_by_mysql(), $found, 'Same result as the query this replaced' );
		}

		// Two rows per batch, so the shared GTINs span batches.
		$small   = static fn( $query ) => str_replace( 'LIMIT ' . ProductScan::GTIN_BATCH, 'LIMIT 2', (string) $query );
		add_filter( 'query', $small );
		$batched = ( new ProductScan() )->shared_gtins();
		remove_filter( 'query', $small );
		sort( $batched );
		$this->assertSame( $found, $batched, 'Read in small batches' );
	}

	/**
	 * @testdox A shared barcode follows gtin(): the first row of a field, and a scalar value. A failed page is not kept.
	 */
	public function test_shared_gtins_follow_the_product_gtin(): void {
		$simple = static fn(): int => WC_Helper_Product::create_simple_product()->get_id();

		$empty_first = $simple();
		add_post_meta( $empty_first, '_alg_ean', '' );
		add_post_meta( $empty_first, '_alg_ean', '4006381333931' );
		update_post_meta( $empty_first, '_ts_gtin', '73513537' );
		update_post_meta( $simple(), '_alg_ean', '4006381333931' );

		$serialized = $simple();
		update_post_meta( $serialized, '_alg_ean', array( '96385074' ) );
		update_post_meta( $serialized, '_ts_gtin', '12345601' );
		update_post_meta( $simple(), '_global_unique_id', '96385074' );
		update_post_meta( $simple(), '_ts_gtin', '12345601' );

		$found = ( new ProductScan() )->shared_gtins();
		$this->assertSame( array( '12345601' ), $found, 'An empty first row and a non-scalar value are skipped for the next field, as gtin() does' );

		$fail = static function ( $query ) {
			return is_string( $query ) && false !== strpos( $query, "pm.meta_key IN ( '_global_unique_id'" )
				? 'SELECT 1 FROM wc_ar_missing_gtin_table'
				: $query;
		};
		add_filter( 'query', $fail );
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$scan     = new ProductScan();
		try {
			$scan->shared_gtins();
			$this->fail( 'A failed page was stored as the whole catalog' );
		} catch ( \RuntimeException $exception ) {
			$this->assertStringContainsString( 'shared barcodes', $exception->getMessage() );
		} finally {
			remove_filter( 'query', $fail );
			$wpdb->suppress_errors( $suppress );
		}

		$saw  = false;
		$mark = static function ( $query ) use ( &$saw ) {
			$saw = $saw || ( is_string( $query ) && false !== strpos( $query, "pm.meta_key IN ( '_global_unique_id'" ) );
			return $query;
		};
		add_filter( 'query', $mark );
		$again = $scan->shared_gtins();
		remove_filter( 'query', $mark );
		$this->assertTrue( $saw, 'The lookup runs again instead of reusing the failed page' );
		$this->assertSame( array( '12345601' ), $again );
	}

	/**
	 * @testdox A shared barcode ignores placeholders, and reads WooCommerce's GTIN field as the product does, so junk in it falls back to a plugin field.
	 */
	public function test_shared_gtins_skip_placeholders_and_clean_the_core_field(): void {
		$simple = static fn(): int => WC_Helper_Product::create_simple_product()->get_id();
		$dup    = new DuplicateGtinCheck();

		$placeholders = array();
		foreach ( array( 'N/A', 'n/a', '0', '00' ) as $value ) {
			$placeholders[] = $simple();
			update_post_meta( end( $placeholders ), '_alg_ean', $value );
		}

		$junk = $simple();
		update_post_meta( $junk, '_global_unique_id', 'n/a' );
		update_post_meta( $junk, '_alg_ean', '4006381333931' );
		update_post_meta( $simple(), '_global_unique_id', '4006381333931' );
		$quoted = $simple();
		update_post_meta( $quoted, '_global_unique_id', "'036000291452" );
		update_post_meta( $simple(), '_global_unique_id', '036000291452' );

		$scan  = new ProductScan();
		$found = $scan->shared_gtins();
		sort( $found );
		$this->assertSame( array( '36000291452', '4006381333931' ), $found );
		$this->assertSame( '4006381333931', ProductFields::gtin( wc_get_product( $junk ), 'edit' ), 'The product reads the plugin field past the junk' );
		$this->assertTrue( $dup->fails( wc_get_product( $junk ), $scan ) );
		$this->assertTrue( $dup->fails( wc_get_product( $quoted ), $scan ) );
		foreach ( $placeholders as $id ) {
			$this->assertFalse( $dup->fails( wc_get_product( $id ), $scan ), 'A placeholder is not a shared barcode' );
		}
	}

	/**
	 * Shared GTINs as the earlier MySQL query found them, barcode plugin fields included, with TRIM( LEADING '0' ), which SQLite can't run.
	 *
	 * @return array<int, string>
	 */
	private function shared_gtins_by_mysql(): array {
		global $wpdb;
		$normalise     = static function ( string $column ): string {
			foreach ( ProductFields::GTIN_SEPARATORS as $separator ) {
				$column = "REPLACE( {$column}, _utf8mb4 X'" . bin2hex( $separator ) . "', '' )";
			}
			return $column;
		};
		$value         = $normalise( 'pm.meta_value' );
		$earlier       = $normalise( 'earlier.meta_value' );
		$keys          = array_merge( array( '_global_unique_id' ), ProductFields::GTIN_PLUGIN_META_KEYS );
		$in            = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );
		$order         = static function ( string $column ) use ( $keys, $wpdb ): string {
			$cases = '';
			foreach ( $keys as $position => $key ) {
				$cases .= $wpdb->prepare( ' WHEN %s THEN %d', $key, $position );
			}
			return "CASE {$column}{$cases} END";
		};
		$earlier_order = $order( 'earlier.meta_key' );
		$value_order   = $order( 'pm.meta_key' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery
		$gtins = $wpdb->get_col(
			$wpdb->prepare(
				"
				SELECT owned.gtin
				FROM (
					SELECT DISTINCT IF( p.post_type = %s, p.post_parent, p.ID ) AS owner_id,
						TRIM( LEADING '0' FROM {$value} ) AS gtin
					FROM {$wpdb->postmeta} pm
					INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
					INNER JOIN {$wpdb->posts} owner ON owner.ID = IF( p.post_type = %s, p.post_parent, p.ID )
					WHERE pm.meta_key IN ( {$in} )
						AND {$value} != ''
						AND NOT EXISTS (
							SELECT 1 FROM {$wpdb->postmeta} earlier
							WHERE earlier.post_id = pm.post_id
								AND earlier.meta_key IN ( {$in} )
								AND {$earlier_order} < {$value_order}
								AND {$earlier} != ''
						)
						AND p.post_type IN ( %s, %s )
						AND p.post_status = %s
						AND owner.post_status = %s
				) owned
				GROUP BY owned.gtin
				HAVING COUNT(*) > 1
				",
				array_merge(
					array( 'product_variation', 'product_variation' ),
					$keys,
					$keys,
					array( 'product', 'product_variation', 'publish', 'publish' )
				)
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery
		$gtins = array_map( 'strval', (array) $gtins );
		sort( $gtins );
		return $gtins;
	}

	/**
	 * @testdox A GTIN from a barcode plugin counts in the missing, invalid and duplicate checks; WooCommerce's GTIN field is read first.
	 */
	public function test_barcode_plugin_gtins_count_in_every_gtin_check(): void {
		$missing   = new MissingGtinCheck();
		$invalid   = SimpleCheck::table()['invalid_gtin'];
		$duplicate = new DuplicateGtinCheck();

		$ean = WC_Helper_Product::create_simple_product();
		update_post_meta( $ean->get_id(), '_alg_ean', '4006381333931' );
		$ean = wc_get_product( $ean->get_id() );

		$variable = WC_Helper_Product::create_variation_product();
		$valid    = array( '12345601', '12345618', '12345625', '12345632', '12345649', '12345656', '12345663', '12345670' );
		foreach ( array_values( $variable->get_children() ) as $i => $child_id ) {
			update_post_meta( $child_id, '_ts_gtin', $valid[ $i ] );
		}
		ProductFields::forget_variations( $variable->get_id() );
		$variable = wc_get_product( $variable->get_id() );

		$google = WC_Helper_Product::create_simple_product();
		update_post_meta( $google->get_id(), '_wc_gla_gtin', '4006381333932' );
		$google = wc_get_product( $google->get_id() );

		// Same EAN as $ean, in WooCommerce's field, plus an older plugin value that is not read.
		$core = WC_Helper_Product::create_simple_product();
		update_post_meta( $core->get_id(), '_global_unique_id', '04006381333931' );
		update_post_meta( $core->get_id(), '_alg_ean', '036000291452' );
		$core  = wc_get_product( $core->get_id() );
		$other = WC_Helper_Product::create_simple_product();
		update_post_meta( $other->get_id(), '_global_unique_id', '036000291452' );
		$other = wc_get_product( $other->get_id() );

		$scan = new ProductScan();
		$this->assertSame( '4006381333931', ProductFields::gtin( $ean ) );
		$this->assertSame( '04006381333931', ProductFields::gtin( $core ), 'WooCommerce\'s GTIN field is read first' );
		$this->assertFalse( $missing->fails( $ean, $scan ), 'An EAN for WooCommerce GTIN is a GTIN' );
		$this->assertFalse( $invalid->fails( $ean, $scan ) );
		$this->assertFalse( $missing->fails( $variable, $scan ), 'Germanized GTINs on each variation' );
		$this->assertFalse( $invalid->fails( $variable, $scan ) );
		$this->assertFalse( $missing->fails( $google, $scan ) );
		$this->assertTrue( $invalid->fails( $google, $scan ), 'A Google for WooCommerce GTIN with a wrong check digit' );
		$this->assertTrue( $duplicate->fails( $ean, $scan ), 'The plugin GTIN is shared with another product\'s GTIN field' );
		$this->assertTrue( $duplicate->fails( $core, $scan ) );
		$this->assertFalse( $duplicate->fails( $other, $scan ), 'A plugin value behind a filled GTIN field is not read, so it shares nothing' );
	}

	/**
	 * @testdox A small main image is a gap on Google before January 31, 2027 and required from then.
	 *
	 * @testWith ["2027-01-30", "gaps"]
	 *           ["2027-01-31", "not_listable"]
	 *
	 * @param string $date     Date to judge at.
	 * @param string $expected Expected Google effect.
	 */
	public function test_image_too_small_effect_switches_on_date( string $date, string $expected ): void {
		$sut = new ImageTooSmallCheck( (int) strtotime( $date . ' 12:00:00 UTC' ) );

		$this->assertSame( $expected, $sut->channels()[ FeedChannels::GOOGLE ]['effect'] );
	}

	/**
	 * @testdox A variable product with no main image is listed with a published variation's own image, which is also checked for size.
	 */
	public function test_missing_images_counts_variation_images(): void {
		$sut      = SimpleCheck::table()['missing_images'];
		$variable = WC_Helper_Product::create_variation_product();
		$variable->set_image_id( 0 );
		$variable->save();
		$variable = wc_get_product( $variable->get_id() );

		$this->assertTrue( $sut->fails( $variable, $this->scan ), 'No image on the product or any variation' );

		$variation = wc_get_product( $variable->get_children()[0] );
		$variation->set_image_id( self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) ) );
		$variation->save();

		$this->assertFalse( $sut->fails( wc_get_product( $variable->get_id() ), $this->scan ), 'A variation with its own image can be listed' );

		wp_update_attachment_metadata(
			$variation->get_image_id(),
			array(
				'width'  => 300,
				'height' => 300,
			)
		);
		$this->assertTrue( ( new ImageTooSmallCheck() )->fails( wc_get_product( $variable->get_id() ), $this->scan ), 'The variation image it lists with is checked for size' );
	}

	/**
	 * @testdox A variable product fails the image size check when any variation lists with a small image, whatever the variation order.
	 */
	public function test_image_too_small_checks_every_variation_image(): void {
		$sut        = new ImageTooSmallCheck();
		$image      = function ( int $size ): int {
			$id = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
			wp_update_attachment_metadata(
				$id,
				array(
					'width'  => $size,
					'height' => $size,
				)
			);
			return $id;
		};
		$variable   = WC_Helper_Product::create_variation_product();
		$variations = array_slice( $variable->get_children(), 0, 2 );
		$variable->set_image_id( 0 );
		$variable->save();

		foreach ( array( array( 800, 100 ), array( 100, 800 ) ) as $sizes ) {
			foreach ( $variations as $i => $variation_id ) {
				$variation = wc_get_product( $variation_id );
				$variation->set_image_id( $image( $sizes[ $i ] ) );
				$variation->save();
			}
			$this->assertTrue( $sut->fails( wc_get_product( $variable->get_id() ), $this->scan ), implode( ' x ', $sizes ) . ': a small variation image fails in either order' );
		}

		foreach ( $variable->get_children() as $variation_id ) {
			$variation = wc_get_product( $variation_id );
			$variation->set_image_id( $image( 800 ) );
			$variation->save();
		}
		$this->assertFalse( $sut->fails( wc_get_product( $variable->get_id() ), $this->scan ), 'All variation images are large enough' );

		$variable = wc_get_product( $variable->get_id() );
		$variable->set_image_id( $image( 100 ) );
		$variable->save();
		$this->assertFalse( $sut->fails( wc_get_product( $variable->get_id() ), $this->scan ), 'A small parent image no variation lists with is not counted' );
	}

	/**
	 * @testdox An image under 500 pixels on either side fails; one without recorded size does not.
	 */
	public function test_image_too_small_reads_attachment_size(): void {
		$sut        = new ImageTooSmallCheck();
		$product    = WC_Helper_Product::create_simple_product();
		$attachment = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		$product->set_image_id( $attachment );
		$product->save();

		$this->assertFalse( $sut->fails( $product, $this->scan ), 'An image with no recorded size should not be flagged' );

		wp_update_attachment_metadata(
			$attachment,
			array(
				'width'  => 800,
				'height' => 400,
			)
		);
		$this->assertTrue( $sut->fails( $product, $this->scan ), 'An 800 x 400 image should fail' );

		wp_update_attachment_metadata(
			$attachment,
			array(
				'width'  => 500,
				'height' => 500,
			)
		);
		$this->assertFalse( $sut->fails( $product, $this->scan ), 'A 500 x 500 image should pass' );
	}

	/**
	 * @testdox Store conditions report coming soon mode, discouraged search engines, UCP and guest checkout.
	 */
	public function test_store_conditions(): void {
		$sut = new StoreConditions();
		$sut->init( new ComingSoonHelper() );
		$ok = static fn(): array => array_intersect_key( array_column( $sut->all(), 'ok', 'id' ), array_flip( array( 'launched', 'search_visible', 'ucp_on', 'guest_checkout' ) ) );

		update_option( 'woocommerce_coming_soon', 'no' );
		update_option( 'blog_public', '1' );
		update_option( 'woocommerce_feature_ucp_enabled', 'yes' );
		update_option( 'woocommerce_enable_guest_checkout', 'yes' );
		$this->assertSame(
			array(
				'launched'       => true,
				'search_visible' => true,
				'ucp_on'         => true,
				'guest_checkout' => true,
			),
			$ok()
		);

		update_option( 'woocommerce_coming_soon', 'yes' );
		update_option( 'woocommerce_store_pages_only', 'yes' );
		update_option( 'blog_public', '0' );
		update_option( 'woocommerce_feature_ucp_enabled', 'no' );
		update_option( 'woocommerce_enable_guest_checkout', 'no' );
		$this->assertSame(
			array(
				'launched'       => false,
				'search_visible' => false,
				'ucp_on'         => false,
				'guest_checkout' => false,
			),
			$ok()
		);

		update_option( 'woocommerce_enable_guest_checkout', 'yes' );
		add_filter( 'woocommerce_checkout_registration_required', '__return_true' );
		$guest_checkout = array_column( $sut->all(), 'ok', 'id' )['guest_checkout'];
		remove_filter( 'woocommerce_checkout_registration_required', '__return_true' );
		$this->assertFalse( $guest_checkout, 'An extension that requires registration should fail the check' );

		$this->assertSame(
			array(
				'launched'             => 'listing',
				'search_visible'       => 'listing',
				'ucp_on'               => 'ucp',
				'https'                => 'ucp',
				'ucp_discovery'        => 'ucp',
				'price_decimals'       => 'ucp',
				'privacy_page'         => 'checkout',
				'terms_page'           => 'checkout',
				'refund_returns_page'  => 'checkout',
				'shipping_policy_page' => 'checkout',
				'payment_method'       => 'checkout',
				'guest_checkout'       => 'checkout',
				'order_emails'         => 'checkout',
			),
			array_column( $sut->all(), 'blocks', 'id' )
		);
	}

	/**
	 * Clear the prices on a variation.
	 *
	 * @param int $variation_id Variation id.
	 */
	private function unprice( int $variation_id ): void {
		$variation = wc_get_product( $variation_id );
		$variation->set_regular_price( '' );
		$variation->set_sale_price( '' );
		$variation->set_price( '' );
		$variation->save();
	}
}
