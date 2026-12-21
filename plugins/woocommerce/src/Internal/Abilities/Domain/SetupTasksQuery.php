<?php
/**
 * Setup tasks query ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\AbilityDefinition;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\SetupTaskAbilityTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the tasks of the WooCommerce Home task lists, in the order the Home screen shows them.
 */
class SetupTasksQuery extends AbstractDomainAbility implements AbilityDefinition {

	use SetupTaskAbilityTrait;

	/**
	 * Get the ability name.
	 *
	 * @return string
	 *
	 * @since 11.5.0
	 */
	public static function get_name(): string {
		return 'woocommerce/setup-tasks-query';
	}

	/**
	 * Get the ability registration arguments.
	 *
	 * @return array
	 *
	 * @since 11.5.0
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Query setup tasks', 'woocommerce' ),
			'description'         => __(
				'List the store setup tasks on WooCommerce > Home, such as adding products or setting up payments, tax and shipping. Returns the tasks still to do unless status says otherwise. A task completes when its setting is done: use the ability in completed_by, or send the merchant to admin_url. Dismiss an optional task with woocommerce/setup-task-dismiss.',
				'woocommerce'
			),
			'category'            => 'woocommerce',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'include' => array(
						'type'        => 'array',
						'description' => __( 'Return only these task IDs, up to 50. An empty list applies no filter.', 'woocommerce' ),
						'maxItems'    => 50,
						'items'       => array(
							'type'      => 'string',
							'minLength' => 1,
						),
					),
					'list'    => array(
						'type'        => 'string',
						'description' => __( 'Return only the tasks of this list: setup for the first steps, extended for the things to do next.', 'woocommerce' ),
						'minLength'   => 1,
					),
					'status'  => array(
						'type'        => 'string',
						'description' => __( 'Return only tasks with this status, or all of them.', 'woocommerce' ),
						'enum'        => array( 'incomplete', 'complete', 'dismissed', 'all' ),
						'default'     => 'incomplete',
					),
				),
				'additionalProperties' => false,
				'default'              => array(),
			),
			'output_schema'       => array(
				'type'                 => 'object',
				'properties'           => array(
					'tasks' => array(
						'type'  => 'array',
						'items' => self::get_task_output_schema(),
					),
					'total' => array(
						'type'        => 'integer',
						'description' => __( 'Number of tasks returned.', 'woocommerce' ),
					),
				),
				'additionalProperties' => false,
			),
			'execute_callback'    => array( __CLASS__, 'execute' ),
			'permission_callback' => array( __CLASS__, 'can_manage_setup_tasks' ),
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array(
					'public' => true,
					'type'   => 'tool',
				),
				'annotations'  => array(
					'readonly'    => true,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		);
	}

	/**
	 * List the tasks of the visible task lists.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 *
	 * @since 11.5.0
	 */
	public static function execute( array $input ) {
		$lists = self::get_visible_task_lists();
		if ( is_wp_error( $lists ) ) {
			return $lists;
		}

		$include = $input['include'] ?? array();
		$status  = $input['status'] ?? 'incomplete';
		$tasks   = array();

		foreach ( $lists as $list_id => $task_list ) {
			if ( isset( $input['list'] ) && $input['list'] !== $list_id ) {
				continue;
			}

			foreach ( $task_list->sort_tasks()->get_viewable_tasks() as $task ) {
				if ( array() !== $include && ! in_array( $task->get_id(), $include, true ) ) {
					continue;
				}

				$item = self::prepare_task( $task );
				if ( 'all' === $status || $status === $item['status'] ) {
					$tasks[] = $item;
				}
			}
		}

		return array(
			'tasks' => $tasks,
			'total' => count( $tasks ),
		);
	}
}
