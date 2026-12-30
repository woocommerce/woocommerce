<?php
/**
 * Integration tests for the public Consumers facade.
 *
 * Integration suite because invalid registrations raise `_doing_it_wrong()` notices.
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

	private const UNREGISTER = 'Automattic\WooCommerce\SubscriptionsEngine\Api\Consumers::unregister';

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

		$this->assertTrue( ConsumerRegistry::has( self::SLUG ) );
		$this->assertNull( ConsumerRegistry::get_contract_due_handler( self::SLUG ) );
		$this->assertSame( array(), ConsumerRegistry::get_slugs_with_contract_due_handler(), 'A slug without a handler is not a dispatch owner.' );
	}

	/**
	 * @testdox A slug that is not 1-64 lowercase letters, digits, hyphens or underscores raises a notice and registers nothing.
	 * @dataProvider provide_invalid_slugs
	 *
	 * @param string $slug Invalid slug.
	 */
	public function test_register_refuses_an_invalid_slug( string $slug ): void {
		$this->setExpectedIncorrectUsage( self::REGISTER );

		Consumers::register( $slug, array( 'contract_due_handler' => static function (): void {} ) );

		$this->assertFalse( ConsumerRegistry::has( $slug ) );
		$this->assertSame( array(), ConsumerRegistry::get_slugs_with_contract_due_handler() );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function provide_invalid_slugs(): array {
		return array(
			'empty'          => array( '' ),
			'whitespace'     => array( "  \t\n" ),
			'trailing space' => array( 'acme-subs ' ),
			'surrounded'     => array( '  acme-subs  ' ),
			'capitals'       => array( 'ACME-SUBS' ),
			'inner space'    => array( 'acme subs' ),
			'accent'         => array( 'acmé-subs' ),
			'65 characters'  => array( str_repeat( 'a', 65 ) ),
		);
	}

	/**
	 * @testdox A repeat registration raises a notice and keeps the first registration.
	 */
	public function test_repeat_registration_keeps_the_first(): void {
		$this->setExpectedIncorrectUsage( self::REGISTER );
		$first = static function (): void {};

		Consumers::register( self::SLUG, array( 'contract_due_handler' => $first ) );
		Consumers::register( self::SLUG, array( 'contract_due_handler' => static function (): void {} ) );

		$this->assertSame( $first, ConsumerRegistry::get_contract_due_handler( self::SLUG ) );
		$this->assertSame( array( self::SLUG ), ConsumerRegistry::get_slugs_with_contract_due_handler() );
	}

	/**
	 * @testdox A non-callable due handler raises a notice and is dropped; the slug still registers.
	 */
	public function test_non_callable_due_handler_is_dropped(): void {
		$this->setExpectedIncorrectUsage( self::REGISTER );

		Consumers::register( self::SLUG, array( 'contract_due_handler' => 'not_a_function_anywhere' ) );

		$this->assertTrue( ConsumerRegistry::has( self::SLUG ) );
		$this->assertNull( ConsumerRegistry::get_contract_due_handler( self::SLUG ) );
		$this->assertSame( array(), ConsumerRegistry::get_slugs_with_contract_due_handler() );

		// The slug registered: a later registration is a repeat and does not take.
		Consumers::register( self::SLUG, array( 'contract_due_handler' => static function (): void {} ) );
		$this->assertNull( ConsumerRegistry::get_contract_due_handler( self::SLUG ) );
	}

	/**
	 * @testdox An unknown configuration key raises a notice and is ignored; known keys still apply.
	 */
	public function test_unknown_config_key_is_ignored(): void {
		$this->setExpectedIncorrectUsage( self::REGISTER );
		$handler = static function (): void {};

		Consumers::register(
			self::SLUG,
			array(
				'contract_due_handler' => $handler,
				'renewal_handler'      => $handler,
			)
		);

		$this->assertSame( $handler, ConsumerRegistry::get_contract_due_handler( self::SLUG ), 'Known keys still apply.' );
	}

	/**
	 * @testdox unregister removes the consumer and its due handler.
	 */
	public function test_unregister_removes_the_consumer(): void {
		Consumers::register( self::SLUG, array( 'contract_due_handler' => static function (): void {} ) );

		Consumers::unregister( self::SLUG );

		$this->assertFalse( ConsumerRegistry::has( self::SLUG ) );
		$this->assertNull( ConsumerRegistry::get_contract_due_handler( self::SLUG ) );
		$this->assertSame( array(), ConsumerRegistry::get_slugs_with_contract_due_handler() );
	}

	/**
	 * @testdox unregister ignores a slug that is not registered.
	 */
	public function test_unregister_ignores_an_unknown_slug(): void {
		Consumers::register( self::SLUG, array( 'contract_due_handler' => static function (): void {} ) );

		Consumers::unregister( 'unknown' );

		$this->assertSame( array( self::SLUG ), ConsumerRegistry::get_slugs_with_contract_due_handler() );
	}

	/**
	 * @testdox unregister refuses an invalid slug with a notice and removes nothing.
	 */
	public function test_unregister_refuses_an_invalid_slug(): void {
		$this->setExpectedIncorrectUsage( self::UNREGISTER );
		Consumers::register( self::SLUG, array( 'contract_due_handler' => static function (): void {} ) );

		Consumers::unregister( ' acme-subs ' );

		$this->assertSame( array( self::SLUG ), ConsumerRegistry::get_slugs_with_contract_due_handler() );
	}
}
