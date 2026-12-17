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
	 * Work that stage methods left for the next save of the order, by the point of the save it runs at: after the
	 * write, before the status hooks, or after them. It touches nothing outside the order before the order is written.
	 *
	 * @var array<string, callable[]>
	 */
	private $after_save = array();

	/**
	 * Whether a save of the order is running its last steps: the work that stage methods left, and the status hooks.
	 *
	 * @var bool
	 */
	private $finishing_save = false;

	/**
	 * Whether a save nested in those last steps is running, so the work for before and after the status hooks stays with the outer save.
	 *
	 * @var bool
	 */
	private $finishing_nested_save = false;

	/**
	 * Mark the order or the refund as staged, or remove the mark. The items of a refund do not see its mark. A refund
	 * never calculates item taxes, the only step where an item reads the mark.
	 *
	 * @internal Only the order and refund abilities set the mark.
	 * @since 11.5.0
	 * @param bool $staged Whether the order holds staged changes that are not saved yet.
	 */
	public function set_staged( bool $staged ): void {
		$this->staged = $staged && $this instanceof WC_Abstract_Order;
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
						\Automattic\WooCommerce\Internal\Abilities\StagedOrdersCompatibility::ERROR_CODE,
						sprintf(
							/* translators: 1: PHP class name, 2: method that the class overrides, 3: method that the class needs to override. */
							__( 'Nothing was changed. The class %1$s overrides %2$s() and needs to override %3$s() too. The store owner can make this change in WP Admin instead.', 'woocommerce' ),
							$class_name,
							$method,
							$stage_method
						),
						409,
						array( 'reason' => 'unsupported_code' )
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
	 * Run a callback in the next save that stores the order: 'after_write', or 'before_status' and 'after_status'
	 * around the status hooks when the order type has them. An order ability holds the last two until its change is
	 * final. A callback queued again with the same key replaces the earlier one.
	 *
	 * @param callable    $callback Work to run in the save.
	 * @param string      $point    When in the save the work runs.
	 * @param string|null $key      Key of the work, so it is queued once.
	 */
	protected function defer_until_saved( callable $callback, string $point = 'after_status', ?string $key = null ): void {
		if ( null === $key ) {
			$this->after_save[ $point ][] = $callback;
		} else {
			$this->after_save[ $point ][ $key ] = $callback;
		}
	}

	/**
	 * Run the last steps of a save. A save of the order from one of those steps, for example from a status hook that
	 * saves the order, still writes it, runs the work for after its write and fires its own status change, but leaves
	 * the work for after the status hooks to the outer save, so that work runs after all of them.
	 *
	 * @param callable $steps The last steps of the save.
	 */
	protected function run_finishing_steps( callable $steps ): void {
		if ( ! $this->finishing_save ) {
			$this->finishing_save = true;
			try {
				$steps();
			} finally {
				$this->finishing_save = false;
			}
			return;
		}
		$nested                      = $this->finishing_nested_save;
		$this->finishing_nested_save = true;
		try {
			$steps();
		} finally {
			$this->finishing_nested_save = $nested;
		}
	}

	/**
	 * Drop the work that stage methods left for the save, when the change it belongs to is not saved.
	 */
	protected function forget_after_save(): void {
		$this->after_save = array();
	}

	/**
	 * Run the work that stage methods left for one point of the save, once. A callback that throws is logged, and the
	 * others still run.
	 *
	 * @param string $point 'after_write', 'before_status' or 'after_status'.
	 */
	protected function run_after_save( string $point ): void {
		if ( 'after_write' !== $point && $this->finishing_nested_save ) {
			return;
		}
		$callbacks                  = $this->after_save[ $point ] ?? array();
		$this->after_save[ $point ] = array();
		foreach ( $callbacks as $callback ) {
			try {
				$callback();
			} catch ( \Throwable $e ) {
				try {
					wc_get_logger()->error(
						sprintf( 'Work that a stage method left for the save of order %d failed: %s', $this->get_id(), $e->getMessage() ),
						array( 'source' => 'woocommerce-staged-orders' )
					);
				} catch ( \Throwable $logging_error ) {
					unset( $logging_error );
				}
			}
		}
	}
}
