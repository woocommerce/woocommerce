<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Blocks\BlockTypes\OrderConfirmation;

use Automattic\WooCommerce\Blocks\BlockTypes\EnableBlockJsonAssetsTrait;
use Automattic\WooCommerce\Internal\RegulatoryFields\OrderDetails;

/**
 * Shows an order's regulatory fields, such as the CPF/CNPJ in Brazil, on the order confirmation.
 *
 * The block is added to Order Confirmation templates through the Block Hooks API, so templates
 * saved before it existed show it too.
 *
 * @since 11.5.0
 */
class RegulatoryFields extends AbstractOrderConfirmationBlock {
	use EnableBlockJsonAssetsTrait;

	/**
	 * Where the block is added in a template, by order of preference. The first anchor block the template has is used.
	 */
	private const HOOK_PLACEMENTS = array(
		array( 'before', 'woocommerce/order-confirmation-additional-fields-wrapper' ),
		array( 'before', 'woocommerce/order-confirmation-additional-information' ),
		array( 'after', 'woocommerce/order-confirmation-totals-wrapper' ),
	);

	/**
	 * Block name.
	 *
	 * @var string
	 */
	protected $block_name = 'order-confirmation-regulatory-fields';

	/**
	 * Initialize this block type.
	 *
	 * @return void
	 */
	protected function initialize() {
		parent::initialize();

		add_filter( 'hooked_block_types', array( $this, 'handle_hooked_block_types' ), 10, 4 );
		add_filter( 'hooked_block_' . $this->get_full_block_name(), array( $this, 'handle_hooked_block' ) );
	}

	/**
	 * Add the block to a template that does not have it yet, at the first placement the template has an anchor for.
	 *
	 * @internal
	 *
	 * @param mixed $hooked_block_types Block types hooked at this position.
	 * @param mixed $relative_position  Position relative to the anchor block.
	 * @param mixed $anchor_block_type  Anchor block type.
	 * @param mixed $context            Template, template part, post or pattern the anchor block is in.
	 * @return mixed
	 */
	public function handle_hooked_block_types( $hooked_block_types, $relative_position, $anchor_block_type, $context ) {
		if ( ! is_array( $hooked_block_types ) || ! $context instanceof \WP_Block_Template || ! is_string( $context->content ) ) {
			return $hooked_block_types;
		}

		if ( str_contains( $context->content, '<!-- wp:' . $this->get_full_block_name() . ' ' ) ) {
			return $hooked_block_types;
		}

		foreach ( self::HOOK_PLACEMENTS as list( $position, $anchor ) ) {
			if ( ! str_contains( $context->content, '<!-- wp:' . $anchor . ' ' ) ) {
				continue;
			}

			if ( $position === $relative_position && $anchor === $anchor_block_type ) {
				$hooked_block_types[] = $this->get_full_block_name();
			}

			break;
		}

		return $hooked_block_types;
	}

	/**
	 * Give the block the same width as the other sections of the template when it is added through the Block Hooks API.
	 *
	 * @internal
	 *
	 * @param mixed $parsed_hooked_block Parsed block, or null when another filter removed it.
	 * @return mixed
	 */
	public function handle_hooked_block( $parsed_hooked_block ) {
		if ( ! is_array( $parsed_hooked_block ) ) {
			return $parsed_hooked_block;
		}

		$parsed_hooked_block['attrs']          = is_array( $parsed_hooked_block['attrs'] ?? null ) ? $parsed_hooked_block['attrs'] : array();
		$parsed_hooked_block['attrs']['align'] = 'wide';

		return $parsed_hooked_block;
	}

	/**
	 * Render the heading and the order's values. Renders nothing when the order has none.
	 *
	 * @param \WC_Order    $order      Order object.
	 * @param string|false $permission If the current user can view the order details or not.
	 * @param array        $attributes Block attributes.
	 * @param string       $content    Original block content.
	 * @return string
	 */
	protected function render_content( $order, $permission = false, $attributes = array(), $content = '' ) {
		if ( ! $permission ) {
			return '';
		}

		return wc_get_container()->get( OrderDetails::class )->get_section_html( $order );
	}
}
