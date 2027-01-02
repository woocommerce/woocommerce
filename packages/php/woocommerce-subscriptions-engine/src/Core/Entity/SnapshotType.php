<?php
/**
 * SnapshotType - the types a contract snapshot can have.
 *
 * @package Automattic\WooCommerce\SubscriptionsEngine\Core\Entity
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsEngine\Core\Entity;

defined( 'ABSPATH' ) || exit;

/**
 * Snapshot types: a fixed set, each matching the links a snapshot can be used for.
 */
final class SnapshotType {

	/**
	 * The plan terms a contract or a cycle runs on. Contracts and cycles link to it.
	 */
	public const PLAN = 'plan';

	/**
	 * The items a cycle billed. Cycles link to it.
	 */
	public const ITEMS = 'items';

	/**
	 * Constants only.
	 */
	private function __construct() {}
}
