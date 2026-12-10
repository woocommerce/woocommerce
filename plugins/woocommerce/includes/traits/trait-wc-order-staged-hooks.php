<?php
/**
 * The staged mark of an order or an order item, which decides whether the order hooks fire under their staged names.
 *
 * @package WooCommerce\Traits
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Trait WC_Order_Staged_Hooks.
 *
 * An order ability marks the order before it stages a change in memory, and removes the mark right before the save.
 * While the mark is set, the order and its items fire the staged twin of each order action that runs before the save, woocommerce_staged_ followed by the rest of the usual name, instead of the usual name.
 *
 * @since 11.5.0
 */
trait WC_Order_Staged_Hooks {

	/**
	 * Whether the order holds staged changes that are not saved yet.
	 *
	 * @var bool
	 */
	private $staged = false;

	/**
	 * Work that a stage method left for after the next save of the order: writes, notes and actions.
	 *
	 * @var callable[]
	 */
	private $after_save = array();

	/**
	 * Mark the order as staged, or remove the mark.
	 *
	 * @internal Only the order abilities set the mark.
	 * @since 11.5.0
	 * @param bool $staged Whether the order holds staged changes that are not saved yet.
	 */
	public function set_staged( bool $staged ): void {
		$this->staged = $staged;
	}

	/**
	 * Whether the order is marked as staged.
	 *
	 * @internal Not a contract for extensions.
	 * @since 11.5.0
	 * @return bool
	 */
	public function is_staged(): bool {
		return $this->staged;
	}

	/**
	 * Refuse a stage method when the object's class overrides one of the saving methods without overriding its
	 * stage method too, because staging would skip the rules of that override.
	 *
	 * @param array<string, string> $methods Saving method => stage method, for the stage method and the ones it calls.
	 * @throws WC_Data_Exception When a class has not adopted a stage method.
	 */
	protected function refuse_unstaged_overrides( array $methods ): void {
		foreach ( $methods as $method => $stage_method ) {
			for ( $class_name = get_class( $this ); $class_name; $class_name = get_parent_class( $class_name ) ) {
				$declares_method = ( new ReflectionMethod( $class_name, $method ) )->class === $class_name;
				$declares_stage  = ( new ReflectionMethod( $class_name, $stage_method ) )->class === $class_name;
				if ( $declares_method && ! $declares_stage ) {
					// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A plain text message for a client, built from PHP names.
					throw new WC_Data_Exception(
						'woocommerce_data_staging_unsupported',
						sprintf(
							/* translators: 1: PHP class name, 2: method that the class overrides, 3: method that the class needs to override. */
							__( 'This order does not support this change yet. The class %1$s overrides %2$s() and needs to override %3$s() too.', 'woocommerce' ),
							$class_name,
							$method,
							$stage_method
						),
						400
					);
					// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
				}
				if ( $declares_stage ) {
					break;
				}
			}
		}
	}

	/**
	 * Run a callback at the end of the next save of the order, after its status hooks when the order type has
	 * them. A stage method uses it for the writes, notes and actions that its saving method does right away.
	 *
	 * @param callable $callback Work to run after the save.
	 */
	protected function defer_until_saved( callable $callback ): void {
		$this->after_save[] = $callback;
	}

	/**
	 * Run the work that stage methods left for after the save, once.
	 */
	protected function run_after_save(): void {
		$callbacks        = $this->after_save;
		$this->after_save = array();
		foreach ( $callbacks as $callback ) {
			$callback();
		}
	}
}
