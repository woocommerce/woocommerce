<?php
/**
 * StagedOrders class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Abilities;

use Automattic\WooCommerce\Internal\Abilities\StagedOrdersCompatibility;

defined( 'ABSPATH' ) || exit;

/**
 * Lets an extension take part in the order changes that AI agents make, which WooCommerce stages in memory before it saves.
 *
 * @since 11.5.0
 */
final class StagedOrders {

	/**
	 * Say that the plugin's callbacks on an order action have nothing to do while an order is staged, for example because
	 * they only matter at checkout. Without this, or a callback on the staged action, WooCommerce refuses the change.
	 *
	 * @since 11.5.0
	 *
	 * @param string $hook_name   Usual action, for example woocommerce_order_after_calculate_totals.
	 * @param string $plugin_file A file of the plugin, usually __FILE__.
	 */
	public static function nothing_to_do( string $hook_name, string $plugin_file ): void {
		StagedOrdersCompatibility::set_nothing_to_do( $hook_name, $plugin_file );
	}
}
