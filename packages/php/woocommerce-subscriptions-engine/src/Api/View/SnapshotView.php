<?php
/**
 * SnapshotView - a read-only view of a contract snapshot at the `Api\` boundary.
 *
 * Consumers read snapshots through this view instead of the Core entity. Getters may be
 * added, never removed.
 *
 * @package Automattic\WooCommerce\SubscriptionsEngine\Api\View
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsEngine\Api\View;

use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\Snapshot;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable snapshot view.
 */
final class SnapshotView {

	/**
	 * Snapshot id.
	 *
	 * @var int
	 */
	private $id;

	/**
	 * Contract id.
	 *
	 * @var int
	 */
	private $contract_id;

	/**
	 * Snapshot type.
	 *
	 * @var string
	 */
	private $type;

	/**
	 * The extension's reference to the source, or null.
	 *
	 * @var int|null
	 */
	private $parent_id;

	/**
	 * The extension's payload format version.
	 *
	 * @var int
	 */
	private $schema_version;

	/**
	 * The extension's payload.
	 *
	 * @var array<int|string, mixed>
	 */
	private $payload;

	/**
	 * When the engine stored the snapshot (GMT `Y-m-d H:i:s`).
	 *
	 * @var string
	 */
	private $date_created_gmt;

	/**
	 * Use {@see self::from_snapshot()}.
	 */
	private function __construct() {
	}

	/**
	 * Build a view of a stored snapshot.
	 *
	 * @internal Built by the engine `Api\` facades only.
	 *
	 * @param Snapshot $snapshot Stored snapshot.
	 */
	public static function from_snapshot( Snapshot $snapshot ): self {
		$view                   = new self();
		$view->id               = (int) $snapshot->get_id();
		$view->contract_id      = $snapshot->get_contract_id();
		$view->type             = $snapshot->get_type();
		$view->parent_id        = $snapshot->get_parent_id();
		$view->schema_version   = $snapshot->get_schema_version();
		$view->payload          = $snapshot->get_payload();
		$view->date_created_gmt = (string) $snapshot->get_date_created_gmt();

		return $view;
	}

	/**
	 * Snapshot id.
	 */
	public function get_id(): int {
		return $this->id;
	}

	/**
	 * Contract id.
	 */
	public function get_contract_id(): int {
		return $this->contract_id;
	}

	/**
	 * Snapshot type ({@see \Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\SnapshotType}).
	 */
	public function get_type(): string {
		return $this->type;
	}

	/**
	 * The extension's reference to the source (for example the plan id), or null.
	 */
	public function get_parent_id(): ?int {
		return $this->parent_id;
	}

	/**
	 * The payload format version the extension stored.
	 */
	public function get_schema_version(): int {
		return $this->schema_version;
	}

	/**
	 * The extension's payload, decoded.
	 *
	 * @return array<int|string, mixed>
	 */
	public function get_payload(): array {
		return $this->payload;
	}

	/**
	 * When the engine stored the snapshot (GMT `Y-m-d H:i:s`).
	 */
	public function get_date_created_gmt(): string {
		return $this->date_created_gmt;
	}
}
