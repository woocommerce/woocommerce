<?php
/**
 * The staged mark of an order or an order item, and the phase-named actions that fire while it is set.
 *
 * @package WooCommerce\Traits
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Trait WC_Order_Phase_Hooks.
 *
 * An order ability marks the order before it stages a change in memory, and removes the mark right before the save.
 * While the mark is set, the order and its items fire each order action under its phase name instead of its old name.
 *
 * @since 11.5.0
 */
trait WC_Order_Phase_Hooks {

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
	 * Fire an order action. Outside a staged change the old name fires, as before. On a staged order the
	 * phase-named action fires instead, with the same arguments, and the old name does not fire.
	 *
	 * Contract of a phase-named action: it fires on an order in memory, during a step that the save has not reached
	 * yet. A listener changes the order in memory only. It does not save the order, does not write to the database,
	 * and does not read the order from the database. A write belongs in an action that fires after the save, such as
	 * woocommerce_after_order_object_save.
	 *
	 * @param string $old_name   Action name outside a staged change.
	 * @param string $phase_name Action name on a staged order.
	 * @param mixed  ...$args    Action arguments.
	 */
	protected function do_phase_action( string $old_name, string $phase_name, ...$args ): void {
		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- The caller documents both names.
		do_action( $this->is_staged() ? $phase_name : $old_name, ...$args );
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
	 * Run a callback after the next save of the order, after its status hooks. A stage method uses it for the
	 * writes, notes and actions that its saving method does right away.
	 *
	 * @param callable $callback Work to run after the save.
	 * @throws WC_Data_Exception When the order type does not run work after its save.
	 */
	protected function defer_until_saved( callable $callback ): void {
		if ( ! $this instanceof WC_Order ) {
			throw new WC_Data_Exception( 'woocommerce_data_staging_unsupported', __( 'This order type does not support this change yet.', 'woocommerce' ), 400 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A plain text message for a client.
		}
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
