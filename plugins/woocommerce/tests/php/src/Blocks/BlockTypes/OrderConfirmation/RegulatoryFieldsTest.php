<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\BlockTypes\OrderConfirmation;

use Automattic\WooCommerce\Blocks\BlockTypes\OrderConfirmation\RegulatoryFields;
use WC_Order;
use WC_Unit_Test_Case;
use WP_Block_Template;

/**
 * Tests for the RegulatoryFields block type.
 */
class RegulatoryFieldsTest extends WC_Unit_Test_Case {

	private const BLOCK_NAME   = 'woocommerce/order-confirmation-regulatory-fields';
	private const FIELDS_BLOCK = '<!-- wp:woocommerce/order-confirmation-additional-fields-wrapper {"align":"wide"} --><!-- /wp:woocommerce/order-confirmation-additional-fields-wrapper -->';
	private const INFO_BLOCK   = '<!-- wp:woocommerce/order-confirmation-additional-information /-->';
	private const TOTALS_BLOCK = '<!-- wp:woocommerce/order-confirmation-totals-wrapper {"align":"wide"} --><!-- /wp:woocommerce/order-confirmation-totals-wrapper -->';

	/**
	 * The System Under Test.
	 *
	 * @var RegulatoryFields
	 */
	private $sut;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->sut = new class() extends RegulatoryFields {
			// phpcs:ignore Squiz.Commenting.FunctionComment.Missing
			public function __construct() {
			}
			// phpcs:ignore Squiz.Commenting.FunctionComment.Missing
			public function render_content_proxy( $order, $permission ) {
				return $this->render_content( $order, $permission );
			}
		};
	}

	/**
	 * @testdox Should render the section for an order with a value, only to someone allowed to view the order.
	 *
	 * @testWith ["full", true]
	 *           [false, false]
	 *
	 * @param string|false $permission  View permission for the order.
	 * @param bool         $is_expected Whether the section should be rendered.
	 */
	public function test_renders_section_for_order_with_value( $permission, bool $is_expected ): void {
		$order = new WC_Order();
		$order->update_meta_data( '_wc_regulatory_br_tax_id', '52998224725' );

		$expected = $is_expected
			? '<section class="wc-block-order-confirmation-regulatory-fields"><h2 class="wp-block-heading">Identification details</h2><dl class="wc-block-components-additional-fields-list"><dt>CPF/CNPJ</dt><dd>529.982.247-25</dd></dl></section>'
			: '';

		$this->assertSame( $expected, $this->sut->render_content_proxy( $order, $permission ) );
	}

	/**
	 * @testdox Should add the block once to a template, at the first placement the template has an anchor block for.
	 *
	 * @dataProvider provider_template_placements
	 *
	 * @param string     $template_content   Blocks in the template.
	 * @param array|null $expected_placement Position and anchor block the block is added at, or null for none.
	 */
	public function test_adds_block_at_first_available_placement( string $template_content, ?array $expected_placement ): void {
		$template          = new WP_Block_Template();
		$template->content = $template_content;
		$placements        = array();

		foreach ( array( 'before', 'after', 'first_child', 'last_child' ) as $position ) {
			foreach ( array( 'additional-fields-wrapper', 'additional-information', 'totals-wrapper', 'summary' ) as $anchor ) {
				$hooked = $this->sut->handle_hooked_block_types( array(), $position, 'woocommerce/order-confirmation-' . $anchor, $template );

				if ( in_array( self::BLOCK_NAME, $hooked, true ) ) {
					$placements[] = array( $position, $anchor );
				}
			}
		}

		$this->assertSame( null === $expected_placement ? array() : array( $expected_placement ), $placements );
	}

	/**
	 * Templates with every anchor block, some of them, none of them, and with the block already in place.
	 *
	 * @return array<string, array{string, array{string, string}|null}>
	 */
	public function provider_template_placements(): array {
		return array(
			'default template'                    => array( self::TOTALS_BLOCK . self::FIELDS_BLOCK . self::INFO_BLOCK, array( 'before', 'additional-fields-wrapper' ) ),
			'without the additional fields block' => array( self::TOTALS_BLOCK . self::INFO_BLOCK, array( 'before', 'additional-information' ) ),
			'with only the totals block'          => array( self::TOTALS_BLOCK, array( 'after', 'totals-wrapper' ) ),
			'without any anchor block'            => array( '<!-- wp:woocommerce/order-confirmation-summary /-->', null ),
			'with the block already in place'     => array( self::TOTALS_BLOCK . '<!-- wp:' . self::BLOCK_NAME . ' {"align":"wide"} /-->' . self::FIELDS_BLOCK, null ),
		);
	}
}
