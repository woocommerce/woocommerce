<?php
/**
 * Integration tests for the public Consumers facade.
 *
 * @package Automattic\WooCommerce\SubscriptionsEngine
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsEngine\Tests\Integration\Api;

use EngineIntegrationTestCase;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Consumers;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Dispatch\DueDispatcher;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Ownership\ConsumerRegistry;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsEngine\Api\Consumers
 */
class ConsumersTest extends EngineIntegrationTestCase {

	private const SLUG = 'acme-subs';

	private const REGISTER = 'Automattic\WooCommerce\SubscriptionsEngine\Api\Consumers::register';

	/**
	 * Option caching the dispatcher's last positive schedule check.
	 */
	private const SCHEDULE_CHECK_OPTION = 'woocommerce_subscriptions_engine_due_dispatch_scheduled_check';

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
	 * @testdox register makes the extension's due handler the one the dispatcher calls.
	 */
	public function test_register_records_the_due_handler(): void {
		$handler = static function (): void {};

		Consumers::register( self::SLUG, array( 'contract_due_handler' => $handler ) );

		$this->assertSame( $handler, ConsumerRegistry::get_contract_due_handler( self::SLUG ) );
		$this->assertSame( array( self::SLUG ), ConsumerRegistry::get_slugs_with_contract_due_handler() );
	}

	/**
	 * @testdox register without configuration records a consumer with no due handler.
	 */
	public function test_register_without_configuration_records_no_due_handler(): void {
		Consumers::register( self::SLUG );

		$this->assertNull( ConsumerRegistry::get_contract_due_handler( self::SLUG ) );
		$this->assertSame( array(), ConsumerRegistry::get_slugs_with_contract_due_handler() );
	}

	/**
	 * @testdox An invalid registration raises a notice naming the facade method.
	 * @dataProvider provide_invalid_registrations
	 *
	 * @param string               $slug   Consumer slug.
	 * @param array<string, mixed> $config Consumer configuration.
	 */
	public function test_an_invalid_registration_raises_a_notice_naming_the_facade( string $slug, array $config ): void {
		$this->setExpectedIncorrectUsage( self::REGISTER );

		Consumers::register( $slug, $config );

		$this->assertSame( array(), ConsumerRegistry::get_slugs_with_contract_due_handler() );
	}

	/**
	 * @return array<string, array{0: string, 1: array<string, mixed>}>
	 */
	public function provide_invalid_registrations(): array {
		return array(
			'invalid slug'         => array( 'Acme Subs', array( 'contract_due_handler' => static function (): void {} ) ),
			'non-callable handler' => array( self::SLUG, array( 'contract_due_handler' => 'not_a_function_anywhere' ) ),
			'unknown key'          => array( self::SLUG, array( 'renewal_handler' => static function (): void {} ) ),
		);
	}

	/**
	 * @testdox unregister removes the consumer and, with no due handler left, the recurring due scan.
	 */
	public function test_unregister_removes_the_consumer_and_the_due_scan(): void {
		delete_option( self::SCHEDULE_CHECK_OPTION );
		Consumers::register( self::SLUG, array( 'contract_due_handler' => static function (): void {} ) );
		$this->assertNotFalse( as_next_scheduled_action( DueDispatcher::HOOK, array(), DueDispatcher::GROUP ), 'A handler registered after wp_loaded schedules the scan.' );

		Consumers::unregister( self::SLUG );

		$this->assertNull( ConsumerRegistry::get_contract_due_handler( self::SLUG ) );
		$this->assertFalse( as_next_scheduled_action( DueDispatcher::HOOK, array(), DueDispatcher::GROUP ) );
	}

	/**
	 * @testdox unregister ignores a slug that is not registered.
	 */
	public function test_unregister_ignores_an_unknown_slug(): void {
		Consumers::register( self::SLUG, array( 'contract_due_handler' => static function (): void {} ) );

		Consumers::unregister( 'unknown' );

		$this->assertSame( array( self::SLUG ), ConsumerRegistry::get_slugs_with_contract_due_handler() );
	}
}
