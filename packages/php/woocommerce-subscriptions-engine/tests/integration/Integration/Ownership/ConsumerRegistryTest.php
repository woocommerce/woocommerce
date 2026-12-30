<?php
/**
 * Integration tests for the ConsumerRegistry (the store of engine-consuming extensions).
 *
 * Integration suite because removing a due handler re-checks the Action Scheduler schedule.
 * Registration validation is tested on the public facade, in `Api/ConsumersTest`.
 *
 * @package Automattic\WooCommerce\SubscriptionsEngine
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsEngine\Tests\Integration\Integration\Ownership;

use EngineIntegrationTestCase;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Dispatch\DueDispatcher;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Ownership\ConsumerRegistry;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsEngine\Integration\Ownership\ConsumerRegistry
 */
class ConsumerRegistryTest extends EngineIntegrationTestCase {

	public function set_up(): void {
		parent::set_up();
		ConsumerRegistry::reset();
	}

	public function tear_down(): void {
		as_unschedule_all_actions( DueDispatcher::HOOK, array(), DueDispatcher::GROUP );
		ConsumerRegistry::reset();
		parent::tear_down();
	}

	/**
	 * @testdox Nothing is registered and no owner has a due handler before any add.
	 */
	public function test_empty_before_any_add(): void {
		$this->assertFalse( ConsumerRegistry::has( 'lite' ) );
		$this->assertNull( ConsumerRegistry::get_contract_due_handler( 'lite' ) );
		$this->assertSame( array(), ConsumerRegistry::get_slugs_with_contract_due_handler() );
	}

	/**
	 * @testdox A registration without a due handler is stored but is not a dispatch owner.
	 */
	public function test_add_without_a_handler_records_a_consumer(): void {
		ConsumerRegistry::add( 'lite', array() );

		$this->assertTrue( ConsumerRegistry::has( 'lite' ) );
		$this->assertNull( ConsumerRegistry::get_contract_due_handler( 'lite' ) );
		$this->assertSame( array(), ConsumerRegistry::get_slugs_with_contract_due_handler(), 'A slug without a handler is not a dispatch owner.' );
	}

	/**
	 * @testdox A due handler is stored and returned for its slug.
	 */
	public function test_add_stores_the_due_handler(): void {
		$handler = static function (): void {};

		ConsumerRegistry::add( 'lite', array( 'contract_due_handler' => $handler ) );

		$this->assertSame( $handler, ConsumerRegistry::get_contract_due_handler( 'lite' ) );
		$this->assertSame( array( 'lite' ), ConsumerRegistry::get_slugs_with_contract_due_handler() );
	}

	/**
	 * @testdox Only slugs with a due handler are listed as dispatch owners.
	 */
	public function test_slugs_with_due_handler_lists_only_handler_owners(): void {
		ConsumerRegistry::add( 'lite', array( 'contract_due_handler' => static function (): void {} ) );
		ConsumerRegistry::add( 'premium', array() );

		$this->assertSame( array( 'lite' ), ConsumerRegistry::get_slugs_with_contract_due_handler() );
		$this->assertNull( ConsumerRegistry::get_contract_due_handler( 'unknown' ), 'An unregistered slug has no handler.' );
	}

	/**
	 * @testdox A slug is stored and looked up exactly as given.
	 */
	public function test_add_stores_the_slug_as_given(): void {
		$handler = static function (): void {};

		ConsumerRegistry::add( 'woocommerce-subscriptions-lite', array( 'contract_due_handler' => $handler ) );

		$this->assertSame( array( 'woocommerce-subscriptions-lite' ), ConsumerRegistry::get_slugs_with_contract_due_handler() );
		$this->assertSame( $handler, ConsumerRegistry::get_contract_due_handler( 'woocommerce-subscriptions-lite' ) );
		$this->assertFalse( ConsumerRegistry::has( ' woocommerce-subscriptions-lite ' ), 'Lookups are exact.' );
		$this->assertNull( ConsumerRegistry::get_contract_due_handler( ' woocommerce-subscriptions-lite ' ) );
	}

	/**
	 * @testdox Remove drops only the named consumer and its handler.
	 */
	public function test_remove_drops_only_the_named_consumer(): void {
		ConsumerRegistry::add( 'lite', array( 'contract_due_handler' => static function (): void {} ) );
		ConsumerRegistry::add( 'premium', array( 'contract_due_handler' => static function (): void {} ) );

		ConsumerRegistry::remove( 'lite' );
		$this->assertFalse( ConsumerRegistry::has( 'lite' ) );
		$this->assertNull( ConsumerRegistry::get_contract_due_handler( 'lite' ) );
		$this->assertSame( array( 'premium' ), ConsumerRegistry::get_slugs_with_contract_due_handler(), 'Only the named consumer is removed.' );

		ConsumerRegistry::remove( 'unknown' );
		$this->assertSame( array( 'premium' ), ConsumerRegistry::get_slugs_with_contract_due_handler(), 'An unknown slug is a no-op.' );

		ConsumerRegistry::remove( ' premium ' );
		$this->assertSame( array( 'premium' ), ConsumerRegistry::get_slugs_with_contract_due_handler(), 'The slug matches exactly, as add() stores it.' );

		ConsumerRegistry::remove( 'premium' );
		$this->assertSame( array(), ConsumerRegistry::get_slugs_with_contract_due_handler() );
	}

	/**
	 * @testdox Reset clears every registration.
	 */
	public function test_reset_clears_every_registration(): void {
		ConsumerRegistry::add( 'lite', array( 'contract_due_handler' => static function (): void {} ) );
		ConsumerRegistry::reset();

		$this->assertFalse( ConsumerRegistry::has( 'lite' ) );
		$this->assertSame( array(), ConsumerRegistry::get_slugs_with_contract_due_handler() );
		$this->assertNull( ConsumerRegistry::get_contract_due_handler( 'lite' ) );
	}
}
