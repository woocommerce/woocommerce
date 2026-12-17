<?php
/**
 * Setup task ability trait file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain\Traits;

use Automattic\WooCommerce\Admin\Features\OnboardingTasks\Task;
use Automattic\WooCommerce\Admin\Features\OnboardingTasks\TaskList;
use Automattic\WooCommerce\Admin\Features\OnboardingTasks\TaskLists;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the tasks of the WooCommerce Home task lists for the setup task abilities, without the Tracks events the Home screen records.
 */
trait SetupTaskAbilityTrait {

	/**
	 * The Core ability that does the work of each Core task, by list and task ID, since task IDs repeat across lists.
	 * Extensions use the woocommerce_ability_setup_task_completed_by filter instead.
	 *
	 * @var array<string, array<string, string>>
	 */
	private static $completed_by = array(
		'setup' => array(
			'products' => 'woocommerce/product-create',
			'payments' => 'woocommerce/payment-gateway-update',
			'tax'      => 'woocommerce/tax-rate-create',
			'shipping' => 'woocommerce/shipping-zone-create',
		),
	);

	/**
	 * Get the task lists the Home screen shows. Hidden lists, and lists without a task the user can view, are left out.
	 *
	 * @return array<string, TaskList>|\WP_Error
	 */
	private static function get_visible_task_lists() {
		$lists = TaskLists::get_lists();
		if ( empty( $lists ) ) {
			return new \WP_Error(
				'woocommerce_ability_setup_task_list_unavailable',
				__( 'The store setup task list is not available on this store.', 'woocommerce' ),
				array( 'status' => 404 )
			);
		}

		return array_filter(
			$lists,
			static fn( $task_list ): bool => $task_list instanceof TaskList && $task_list->is_visible()
		);
	}

	/**
	 * Find a task the Home screen shows by its ID. When two lists have a task with that ID, the dismissable one wins.
	 *
	 * @param string $id Task ID.
	 * @return Task|\WP_Error
	 */
	private static function get_visible_task( string $id ) {
		$lists = self::get_visible_task_lists();
		if ( is_wp_error( $lists ) ) {
			return $lists;
		}

		$found = null;
		foreach ( $lists as $task_list ) {
			$task = $task_list->get_task( $id );
			if ( ! $task instanceof Task || ! $task->can_view() ) {
				continue;
			}
			if ( $task->is_dismissable() ) {
				return $task;
			}
			$found = $found ?? $task;
		}

		if ( $found instanceof Task ) {
			return $found;
		}

		return new \WP_Error(
			'woocommerce_ability_setup_task_not_found',
			/* translators: %s: setup task ID. */
			sprintf( __( 'There is no setup task %s.', 'woocommerce' ), $id ),
			array( 'status' => 404 )
		);
	}

	/**
	 * Get a task as the abilities return it.
	 *
	 * @param Task $task Task.
	 * @return array
	 */
	private static function prepare_task( Task $task ): array {
		$item = array(
			'id'          => $task->get_id(),
			'list'        => $task->get_parent_id(),
			'title'       => wp_strip_all_tags( (string) $task->get_title() ),
			'description' => wp_strip_all_tags( (string) $task->get_content() ),
			'status'      => self::get_task_status( $task ),
			'dismissable' => (bool) $task->is_dismissable(),
		);

		/**
		 * Filters the ability that does the work of a WooCommerce Home setup task, so an extension can name its own ability for its own task.
		 * The ability is returned only when it is registered.
		 *
		 * @since 11.5.0
		 *
		 * @param string $ability Ability name, or an empty string when no ability does the work.
		 * @param Task   $task    The setup task.
		 */
		$ability = apply_filters( 'woocommerce_ability_setup_task_completed_by', self::get_core_completed_by( $task ), $task );
		if ( is_string( $ability ) && '' !== $ability && wp_has_ability( $ability ) ) {
			$item['completed_by'] = $ability;
		}

		$item['admin_url'] = (string) $task->get_action_url();
		if ( '' === $item['admin_url'] ) {
			$item['admin_url'] = admin_url( 'admin.php?page=wc-admin&task=' . rawurlencode( $task->get_id() ) );
		}

		return $item;
	}

	/**
	 * Get the Core ability that does the work of a task, or an empty string.
	 *
	 * @param Task $task Task.
	 * @return string
	 */
	private static function get_core_completed_by( Task $task ): string {
		// With WooPayments active, the payments task completes only once WooPayments is onboarded, which no ability does.
		if ( 'setup' === $task->get_parent_id() && 'payments' === $task->get_id() && class_exists( '\WC_Payments' ) ) {
			return '';
		}

		return self::$completed_by[ $task->get_parent_id() ][ $task->get_id() ] ?? '';
	}

	/**
	 * Get the status of a task. A task that is done counts as complete, also when it was dismissed.
	 *
	 * @param Task $task Task.
	 * @return string
	 */
	private static function get_task_status( Task $task ): string {
		if ( $task->is_complete() ) {
			return 'complete';
		}

		return $task->is_dismissed() ? 'dismissed' : 'incomplete';
	}

	/**
	 * Get the output schema of one task.
	 *
	 * @return array
	 */
	private static function get_task_output_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'           => array( 'type' => 'string' ),
				'list'         => array(
					'type'        => 'string',
					'description' => __( 'The task list: setup for the first steps, extended for the things to do next.', 'woocommerce' ),
				),
				'title'        => array( 'type' => 'string' ),
				'description'  => array( 'type' => 'string' ),
				'status'       => array(
					'type' => 'string',
					'enum' => array( 'incomplete', 'complete', 'dismissed' ),
				),
				'dismissable'  => array(
					'type'        => 'boolean',
					'description' => __( 'Whether woocommerce/setup-task-dismiss can dismiss the task. Other tasks complete when their setting is done.', 'woocommerce' ),
				),
				'completed_by' => array(
					'type'        => 'string',
					'description' => __( 'The ability that does the work of the task. Omitted when the merchant has to finish the task in the store admin.', 'woocommerce' ),
				),
				'admin_url'    => array(
					'type'        => 'string',
					'format'      => 'uri',
					'description' => __( 'Where the merchant finishes the task in the store admin.', 'woocommerce' ),
				),
			),
			'additionalProperties' => false,
		);
	}

	/**
	 * Check the same capability as the onboarding tasks REST API.
	 *
	 * @return bool
	 */
	public static function can_manage_setup_tasks(): bool {
		return current_user_can( 'manage_woocommerce' );
	}
}
