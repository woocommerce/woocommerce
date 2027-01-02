<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\Utils;

use Automattic\WooCommerce\Blocks\Utils\BlocksSharedState;

/**
 * Tests for the BlocksSharedState class.
 */
class BlocksSharedStateTest extends \WC_Unit_Test_Case {

	/**
	 * The consent statement required by the private API.
	 *
	 * @var string
	 */
	private string $consent = 'I acknowledge that using private APIs means my theme or plugin will inevitably break in the next version of WooCommerce';

	/**
	 * Set up each test.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->reset_shared_state();
	}

	/**
	 * Tear down each test.
	 */
	public function tearDown(): void {
		$this->reset_shared_state();
		parent::tearDown();
	}

	/**
	 * Reset the static flags and interactivity config so load_store_config()
	 * and load_cart_state() can run again with a clean slate.
	 */
	private function reset_shared_state(): void {
		$reflection = new \ReflectionClass( BlocksSharedState::class );

		$prop = $reflection->getProperty( 'core_config_registered' );
		$prop->setAccessible( true );
		$prop->setValue( null, false );

		$cart_state = $reflection->getProperty( 'blocks_shared_cart_state' );
		$cart_state->setAccessible( true );
		$cart_state->setValue( null, null );

		$interactivity     = wp_interactivity();
		$interactivity_ref = new \ReflectionClass( $interactivity );
		$config_data       = $interactivity_ref->getProperty( 'config_data' );

		$config_data->setAccessible( true );
		$data = $config_data->getValue( $interactivity );
		unset( $data['woocommerce'] );
		$config_data->setValue( $interactivity, $data );

		$state_data = $interactivity_ref->getProperty( 'state_data' );
		$state_data->setAccessible( true );
		$state = $state_data->getValue( $interactivity );
		unset( $state['woocommerce/store-notices'] );
		$state_data->setValue( $interactivity, $state );
	}

	/**
	 * Set the hydrated cart state that the class reads the cart errors from.
	 *
	 * @param array $cart_state The cart state.
	 */
	private function set_cart_state( array $cart_state ): void {
		$reflection = new \ReflectionClass( BlocksSharedState::class );
		$property   = $reflection->getProperty( 'blocks_shared_cart_state' );
		$property->setAccessible( true );
		$property->setValue( null, $cart_state );
	}

	/**
	 * @testdox Cart error notices keep their message in the store-notices state and return the other keys.
	 */
	public function test_cart_error_notices_keep_their_message_in_the_store_notices_state(): void {
		$this->set_cart_state(
			array(
				'errors' => array(
					array(
						'code'    => 'first_error',
						'message' => 'First <strong>message</strong>.',
					),
					array(
						'code'    => 'second_error',
						'message' => 'Second message.',
					),
				),
			)
		);

		$notices = BlocksSharedState::load_cart_error_notices( $this->consent );
		$state   = wp_interactivity_state( 'woocommerce/store-notices' );

		$this->assertCount( 2, $notices );
		foreach ( $notices as $notice ) {
			$this->assertSame( array( 'id', 'type', 'dismissible' ), array_keys( $notice ) );
			$this->assertSame( 'error', $notice['type'] );
			$this->assertTrue( $notice['dismissible'] );
		}
		$this->assertSame(
			array(
				$notices[0]['id'] => 'First <strong>message</strong>.',
				$notices[1]['id'] => 'Second message.',
			),
			$state['noticesHtml']
		);
	}

	/**
	 * @testdox Cart error notice IDs depend on the message, and a repeated message loads once.
	 */
	public function test_cart_error_notice_ids_depend_on_the_message(): void {
		$first  = array(
			'code'    => 'first_error',
			'message' => 'First message.',
		);
		$second = array(
			'code'    => 'second_error',
			'message' => 'Second message.',
		);

		$this->set_cart_state( array( 'errors' => array( $first, $second, $first ) ) );
		$notices = BlocksSharedState::load_cart_error_notices( $this->consent );

		$this->assertCount( 2, $notices );
		$this->assertNotSame( $notices[0]['id'], $notices[1]['id'] );

		$this->reset_shared_state();
		$this->set_cart_state( array( 'errors' => array( $second ) ) );
		$other_notices = BlocksSharedState::load_cart_error_notices( $this->consent );

		$this->assertSame( $notices[1]['id'], $other_notices[0]['id'] );
	}

	/**
	 * @testdox Without cart errors there are no notices and no store-notices state.
	 */
	public function test_no_cart_errors_load_no_notices(): void {
		$this->set_cart_state( array( 'errors' => array() ) );

		$this->assertSame( array(), BlocksSharedState::load_cart_error_notices( $this->consent ) );
		$this->assertArrayNotHasKey( 'noticesHtml', wp_interactivity_state( 'woocommerce/store-notices' ) );
	}

	/**
	 * Runs in a separate process because DONOTCACHEPAGE can't be undefined once another test defines it.
	 *
	 * @testdox A page is marked non-cacheable only when the visitor may have a session or the cart has items.
	 *
	 * @testWith ["none", false]
	 *           ["cookie", true]
	 *           ["item-added", true]
	 *           ["item-without-session", true]
	 *           ["unknown-handler", true]
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @param string $session        No session, a session cookie with an empty cart, an item added in this request, an item without a session, or a session handler that can't report one.
	 * @param bool   $non_cacheable  Whether the page should be marked non-cacheable.
	 */
	public function test_page_is_not_cacheable_when_the_visitor_has_a_session_or_cart_items( string $session, bool $non_cacheable ): void {
		WC()->session = 'unknown-handler' === $session ? new \WC_Mock_Session_Handler() : new \WC_Session_Handler();
		WC()->session->init();

		if ( 'cookie' === $session ) {
			WC()->customer->set_billing_email( 'shopper@example.com' );
			WC()->session->set_customer_session_cookie( true );
		} elseif ( 'item-added' === $session ) {
			WC()->cart->add_to_cart( \WC_Helper_Product::create_simple_product()->get_id() );
		} elseif ( 'item-without-session' === $session ) {
			// As when an item is added after the headers are sent, so WooCommerce can't set the session cookie.
			remove_action( 'woocommerce_set_cart_cookies', array( WC()->session, 'set_customer_session_cookie' ) );
			WC()->cart->add_to_cart( \WC_Helper_Product::create_simple_product()->get_id() );
			$this->assertFalse( WC()->session->has_session(), 'The visitor should not have a session.' );
		}

		BlocksSharedState::load_cart_state( $this->consent );

		$this->assertSame( $non_cacheable, defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE, 'Only a visitor who may have a session or a cart with items should get a non-cacheable page.' );
	}

	/**
	 * @testdox Currency data decodes HTML entities in the price separators.
	 */
	public function test_currency_data_decodes_separator_entities(): void {
		update_option( 'woocommerce_price_thousand_sep', '&nbsp;' );
		update_option( 'woocommerce_price_decimal_sep', '&#44;' );

		$method = new \ReflectionMethod( BlocksSharedState::class, 'get_currency_data' );
		$method->setAccessible( true );
		$currency_data = $method->invoke( null );

		$this->assertSame( "\u{00A0}", $currency_data['currency']['thousandSeparator'] );
		$this->assertSame( ',', $currency_data['currency']['decimalSeparator'] );
	}

	/**
	 * @testdox Currency symbol position follows the filtered price format.
	 */
	public function test_currency_data_symbol_position_uses_filtered_price_format(): void {
		update_option( 'woocommerce_currency_pos', 'left' );
		add_filter(
			'woocommerce_price_format',
			function () {
				return '%2$s&nbsp;%1$s';
			}
		);

		$method = new \ReflectionMethod( BlocksSharedState::class, 'get_currency_data' );
		$method->setAccessible( true );
		$currency_data = $method->invoke( null );

		$this->assertSame( 'right_space', $currency_data['currency']['symbolPosition'] );
	}

	/**
	 * @testdox Loading the cart publishes the text of a refused add in the site's language.
	 */
	public function test_refused_add_message_is_translated(): void {
		$translate = static fn( $translation, $text, $domain ) => 'woocommerce' === $domain && 'This product cannot be added to the cart.' === $text
			? 'Este producto no se puede añadir al carrito.'
			: $translation;
		add_filter( 'gettext', $translate, 10, 3 );

		BlocksSharedState::load_cart_state( $this->consent );
		remove_filter( 'gettext', $translate, 10 );

		$this->assertSame(
			array(
				'missing_product' => 'Este producto no se puede añadir al carrito.',
				'invalid_payload' => 'Este producto no se puede añadir al carrito.',
			),
			wp_interactivity_config( 'woocommerce' )['errorMessages'] ?? null
		);
	}

	/**
	 * @testdox nonOptimisticProperties is empty when no filter is registered.
	 */
	public function test_no_filter_returns_empty_non_optimistic_properties(): void {
		BlocksSharedState::load_cart_state( $this->consent );

		$config = wp_interactivity_config( 'woocommerce' );

		$this->assertArrayHasKey( 'nonOptimisticProperties', $config );
		$this->assertSame( array(), $config['nonOptimisticProperties'] );
	}

	/**
	 * @testdox nonOptimisticProperties contains items_count when a third-party filter is registered.
	 */
	public function test_third_party_filter_detected(): void {
		add_filter( 'woocommerce_cart_contents_count', fn( $count ) => $count + 1 );

		BlocksSharedState::load_cart_state( $this->consent );

		$config = wp_interactivity_config( 'woocommerce' );

		$this->assertArrayHasKey( 'nonOptimisticProperties', $config );
		$this->assertContains( 'cart.items_count', $config['nonOptimisticProperties'] );
	}

	/**
	 * @testdox nonOptimisticProperties is empty when a filter is added and then removed.
	 */
	public function test_filter_added_then_removed_returns_empty(): void {
		$callback = fn( $count ) => $count + 1;

		add_filter( 'woocommerce_cart_contents_count', $callback );
		remove_filter( 'woocommerce_cart_contents_count', $callback );

		BlocksSharedState::load_cart_state( $this->consent );

		$config = wp_interactivity_config( 'woocommerce' );

		$this->assertArrayHasKey( 'nonOptimisticProperties', $config );
		$this->assertSame( array(), $config['nonOptimisticProperties'] );
	}
}
