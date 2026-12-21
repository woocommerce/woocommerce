<?php
/**
 * This file is part of the WooCommerce Email Editor package
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare(strict_types = 1);
namespace Automattic\WooCommerce\EmailEditor\Engine\Renderer;

use Automattic\WooCommerce\EmailEditor\Integrations\Core\Initializer;

/**
 * Gives core blocks their email renderers for tests that render a whole email.
 */
trait Wires_Core_Block_Renderers {
	/**
	 * Block types that got an email render callback in setUp, each with the callback it had before.
	 *
	 * @var array<int, array{\WP_Block_Type, mixed}>
	 */
	private array $wired_block_types = array();

	/**
	 * Gives core blocks their email renderers, as Bootstrap does in production. Blocks are
	 * registered before the test starts, so the block settings filter can't do it here.
	 */
	private function wire_core_block_renderers(): void {
		$initializer = $this->di_container->get( Initializer::class );
		$initializer->initialize();
		foreach ( \WP_Block_Type_Registry::get_instance()->get_all_registered() as $block_type ) {
			$settings = $initializer->update_block_settings( array( 'name' => $block_type->name ) );
			if ( isset( $settings['render_email_callback'] ) ) {
				$this->wired_block_types[] = array( $block_type, get_object_vars( $block_type )['render_email_callback'] ?? null );
				$this->set_email_callback( $block_type, $settings['render_email_callback'] );
			}
		}
	}

	/**
	 * Puts back the email render callbacks the block types had before wire_core_block_renderers().
	 */
	private function unwire_core_block_renderers(): void {
		foreach ( $this->wired_block_types as list( $block_type, $previous_callback ) ) {
			$this->set_email_callback( $block_type, $previous_callback );
		}
		$this->wired_block_types = array();
	}

	/**
	 * Sets only the email render callback of a block type. set_props() would also reset its attributes.
	 *
	 * @param \WP_Block_Type $block_type Block type.
	 * @param mixed          $callback   Email render callback, or null for none.
	 */
	private function set_email_callback( \WP_Block_Type $block_type, $callback ): void {
		$block_type->__set( 'render_email_callback', $callback );
	}
}
