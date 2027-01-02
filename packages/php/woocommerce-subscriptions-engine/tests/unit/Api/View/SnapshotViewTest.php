<?php
/**
 * Unit tests for SnapshotView.
 *
 * @package Automattic\WooCommerce\SubscriptionsEngine
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsEngine\Tests\Unit\Api\View;

use PHPUnit\Framework\TestCase;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\SnapshotView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\Snapshot;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsEngine\Api\View\SnapshotView
 */
class SnapshotViewTest extends TestCase {

	public function test_every_getter_reads_the_stored_row(): void {
		$snapshot = Snapshot::from_storage(
			array(
				'id'               => '9',
				'contract_id'      => '10',
				'type'             => 'plan',
				'parent_id'        => '4',
				'schema_version'   => '2',
				'payload'          => '{"name":"Monthly"}',
				'date_created_gmt' => '2026-02-01 00:00:00',
			)
		);

		$view = SnapshotView::from_snapshot( $snapshot );

		$this->assertSame( 9, $view->get_id() );
		$this->assertSame( 10, $view->get_contract_id() );
		$this->assertSame( 'plan', $view->get_type() );
		$this->assertSame( 4, $view->get_parent_id() );
		$this->assertSame( 2, $view->get_schema_version() );
		$this->assertSame( array( 'name' => 'Monthly' ), $view->get_payload() );
		$this->assertSame( '2026-02-01 00:00:00', $view->get_date_created_gmt() );
	}

	public function test_a_snapshot_without_a_parent_reads_null(): void {
		$snapshot = Snapshot::from_storage(
			array(
				'id'             => 1,
				'contract_id'    => 2,
				'type'           => 'items',
				'parent_id'      => null,
				'schema_version' => 1,
				'payload'        => '[]',
			)
		);

		$view = SnapshotView::from_snapshot( $snapshot );

		$this->assertNull( $view->get_parent_id() );
		$this->assertSame( array(), $view->get_payload() );
	}
}
