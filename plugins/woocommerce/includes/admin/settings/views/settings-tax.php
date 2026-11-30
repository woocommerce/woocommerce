<?php
/**
 * Tax settings.
 *
 * @package WooCommerce\Admin\Settings.
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Enums\TaxBasedOn;
use Automattic\WooCommerce\Enums\TaxDisplayMode;

$shipping_methods_with_tax_inclusion = array();
foreach ( WC()->shipping()->get_shipping_methods() as $shipping_method ) {
	if ( $shipping_method->supports( 'costs-entered-with-tax' ) ) {
		$shipping_methods_with_tax_inclusion[] = wp_strip_all_tags( $shipping_method->get_method_title() );
	}
}

// Read-only estimate shown under "Calculate tax based on": what an un-addressed shopper is quoted,
// how it follows the Default customer location setting, and the per-class rates at the store address.
// Display only; it does not change how tax is calculated.
$shop_base_tax_notice          = ( new Automattic\WooCommerce\Internal\Tax\ShopBaseTaxEstimateNotice() )->get_notice();
$base_location_estimate_text   = $shop_base_tax_notice['estimate'];
$base_location_no_rate_warning = $shop_base_tax_notice['warning'];

$settings = array(

	array(
		'title' => __( 'Tax options', 'woocommerce' ),
		'type'  => 'title',
		'desc'  => '',
		'id'    => 'tax_options',
	),

	array(
		'title'     => __( 'Prices entered with tax', 'woocommerce' ),
		'id'        => 'woocommerce_prices_include_tax',
		'abilities' => array(
			'read'  => true,
			'write' => true,
		),
		'default'   => 'no',
		'type'      => 'radio',
		'desc_tip'  => __( 'This option is important as it will affect how you input prices. If you select "Yes", enter prices including your base location\'s tax rate, the baseline for tax calculations. Changing this option will not update existing products.', 'woocommerce' ),
		'options'   => array(
			'yes' => __( 'Yes, I will enter prices inclusive of tax', 'woocommerce' ),
			'no'  => __( 'No, I will enter prices exclusive of tax', 'woocommerce' ),
		),
	),

	'shipping-prices-include-tax'        => array(
		'title'             => __( 'Shipping costs entered with tax', 'woocommerce' ),
		'id'                => 'woocommerce_shipping_prices_include_tax',
		'default'           => 'no',
		'skip_initial_save' => true,
		'type'              => 'radio',
		'desc'              => __( 'Applies to supported methods where you enter shipping costs. Live carrier rates are not affected. Changing this setting leaves saved costs unchanged and changes how tax is calculated at checkout.', 'woocommerce' ),
		'options'           => array(
			'yes' => __( 'Yes, I will enter shipping costs inclusive of tax', 'woocommerce' ),
			'no'  => __( 'No, I will enter shipping costs exclusive of tax', 'woocommerce' ),
		),
		'custom_attributes' => array(
			'data-change-confirmation' => sprintf(
				/* translators: %s: Shipping methods that support tax-inclusive costs. */
				__( 'Changing this setting will recalculate shipping tax and change checkout prices for these methods: %s. Saved shipping costs will stay the same. Continue?', 'woocommerce' ),
				implode( ', ', array_unique( $shipping_methods_with_tax_inclusion ) )
			),
		),
	),

	array(
		'title'     => __( 'Calculate tax based on', 'woocommerce' ),
		'id'        => 'woocommerce_tax_based_on',
		'abilities' => array(
			'read'  => true,
			'write' => true,
		),
		'desc'      => $base_location_estimate_text,
		'desc_tip'  => __( 'This option determines which address is used to calculate tax.', 'woocommerce' ),
		'default'   => TaxBasedOn::SHIPPING,
		'type'      => 'select',
		'class'     => 'wc-enhanced-select',
		'options'   => array(
			TaxBasedOn::SHIPPING => __( 'Customer shipping address', 'woocommerce' ),
			TaxBasedOn::BILLING  => __( 'Customer billing address', 'woocommerce' ),
			TaxBasedOn::BASE     => __( 'Shop base address', 'woocommerce' ),
		),
	),

	'base-location-tax-estimate-warning' => array(
		'type'        => 'notice',
		'notice_type' => 'warning',
		'text'        => $base_location_no_rate_warning,
	),

	'shipping-tax-class'                 => array(
		'title'     => __( 'Shipping tax class', 'woocommerce' ),
		'desc'      => __( 'Optionally control which tax class shipping gets, or leave it so shipping tax is based on the cart items themselves.', 'woocommerce' ),
		'id'        => 'woocommerce_shipping_tax_class',
		'abilities' => array(
			'read'  => true,
			'write' => true,
		),
		'css'       => 'min-width:150px;',
		'default'   => 'inherit',
		'type'      => 'select',
		'class'     => 'wc-enhanced-select',
		'options'   => array( 'inherit' => __( 'Shipping tax class based on cart items', 'woocommerce' ) ) + wc_get_product_tax_class_options(),
		'desc_tip'  => true,
	),

	array(
		'title'     => __( 'Rounding', 'woocommerce' ),
		'desc'      => __( 'Round tax at subtotal level, instead of rounding per line', 'woocommerce' ),
		'id'        => 'woocommerce_tax_round_at_subtotal',
		'abilities' => array(
			'read'  => true,
			'write' => true,
		),
		'default'   => 'no',
		'type'      => 'checkbox',
	),

	array(
		'title'     => __( 'Additional tax classes', 'woocommerce' ),
		'desc_tip'  => __( 'List additional tax classes you need below (1 per line, e.g. Reduced Rates). These are in addition to "Standard rate" which exists by default.', 'woocommerce' ),
		'id'        => 'woocommerce_tax_classes',
		'abilities' => array( 'read' => true ),
		'css'       => 'height: 65px;',
		'type'      => 'textarea',
		'default'   => '',
		'is_option' => false,
		'value'     => implode( "\n", WC_Tax::get_tax_classes() ),
	),

	array(
		'title'     => __( 'Display prices in the shop', 'woocommerce' ),
		'id'        => 'woocommerce_tax_display_shop',
		'abilities' => array(
			'read'  => true,
			'write' => true,
		),
		'default'   => TaxDisplayMode::EXCLUSIVE,
		'type'      => 'select',
		'class'     => 'wc-enhanced-select',
		'options'   => array(
			TaxDisplayMode::INCLUSIVE => __( 'Including tax', 'woocommerce' ),
			TaxDisplayMode::EXCLUSIVE => __( 'Excluding tax', 'woocommerce' ),
		),
	),

	array(
		'title'     => __( 'Display prices during cart and checkout', 'woocommerce' ),
		'id'        => 'woocommerce_tax_display_cart',
		'abilities' => array(
			'read'  => true,
			'write' => true,
		),
		'default'   => TaxDisplayMode::EXCLUSIVE,
		'type'      => 'select',
		'class'     => 'wc-enhanced-select',
		'options'   => array(
			TaxDisplayMode::INCLUSIVE => __( 'Including tax', 'woocommerce' ),
			TaxDisplayMode::EXCLUSIVE => __( 'Excluding tax', 'woocommerce' ),
		),
	),

	array( 'type' => 'conflict_error' ), // React mount point for embedded banner slotfill.
	array( 'type' => 'add_settings_slot' ), // React mount point for settings slotfill.

	array(
		'title'       => __( 'Price display suffix', 'woocommerce' ),
		'id'          => 'woocommerce_price_display_suffix',
		'abilities'   => array(
			'read'  => true,
			'write' => true,
		),
		'default'     => '',
		'placeholder' => __( 'N/A', 'woocommerce' ),
		'type'        => 'text',
		'desc_tip'    => __( 'Define text to show after your product prices. This could be, for example, "inc. Vat" to explain your pricing. You can also have prices substituted here using one of the following: {price_including_tax}, {price_excluding_tax}.', 'woocommerce' ),
	),

	array(
		'title'     => __( 'Display tax totals', 'woocommerce' ),
		'id'        => 'woocommerce_tax_total_display',
		'abilities' => array(
			'read'  => true,
			'write' => true,
		),
		'default'   => 'itemized',
		'type'      => 'select',
		'class'     => 'wc-enhanced-select',
		'options'   => array(
			'single'   => __( 'As a single total', 'woocommerce' ),
			'itemized' => __( 'Itemized', 'woocommerce' ),
		),
		'autoload'  => false,
	),

	array(
		'type' => 'sectionend',
		'id'   => 'tax_options',
	),

);

if ( ! wc_shipping_enabled() ) {
	unset( $settings['shipping-prices-include-tax'] );
	unset( $settings['shipping-tax-class'] );
}

if ( '' === $base_location_no_rate_warning ) {
	unset( $settings['base-location-tax-estimate-warning'] );
}

return apply_filters( 'woocommerce_tax_settings', $settings );
