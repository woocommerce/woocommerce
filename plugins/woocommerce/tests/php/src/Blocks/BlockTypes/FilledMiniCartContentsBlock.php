<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\BlockTypes;

use Automattic\WooCommerce\Blocks\Utils\BlocksSharedState;

/**
 * Tests for the FilledMiniCartContentsBlock block type.
 */
class FilledMiniCartContentsBlock extends \WC_Unit_Test_Case {

	/**
	 * Prefix of the store-notices context that the block renders.
	 *
	 * @var string
	 */
	private const NOTICES_CONTEXT_PREFIX = 'woocommerce/store-notices::';

	/**
	 * Set up each test.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->reset_state();
	}

	/**
	 * Tear down each test.
	 */
	public function tearDown(): void {
		$this->reset_state();
		parent::tearDown();
	}

	/**
	 * Reset the shared cart state and the store-notices interactivity state.
	 */
	private function reset_state(): void {
		$this->set_cart_state( null );

		$interactivity = wp_interactivity();
		$reflection    = new \ReflectionClass( $interactivity );
		$state_data    = $reflection->getProperty( 'state_data' );
		$state_data->setAccessible( true );
		$state = $state_data->getValue( $interactivity );
		unset( $state['woocommerce/store-notices'] );
		$state_data->setValue( $interactivity, $state );
	}

	/**
	 * Set the hydrated cart state that BlocksSharedState reads the cart errors from.
	 *
	 * @param array|null $cart_state The cart state.
	 */
	private function set_cart_state( ?array $cart_state ): void {
		$reflection = new \ReflectionClass( BlocksSharedState::class );
		$property   = $reflection->getProperty( 'blocks_shared_cart_state' );
		$property->setAccessible( true );
		$property->setValue( null, $cart_state );
	}

	/**
	 * Render the block and return its store-notices context.
	 *
	 * @return array|null The decoded context, or null when the block renders none.
	 */
	private function render_notices_context(): ?array {
		$output    = render_block( parse_blocks( '<!-- wp:woocommerce/filled-mini-cart-contents-block /-->' )[0] );
		$processor = new \WP_HTML_Tag_Processor( $output );

		while ( $processor->next_tag() ) {
			$value = $processor->get_attribute( 'data-wp-context' );
			if ( is_string( $value ) && str_starts_with( $value, self::NOTICES_CONTEXT_PREFIX ) ) {
				return json_decode( substr( $value, strlen( self::NOTICES_CONTEXT_PREFIX ) ), true );
			}
		}

		return null;
	}

	/**
	 * @testdox The cart error notices render in the context by ID, with their HTML in the store-notices state.
	 */
	public function test_cart_error_notices_render_in_the_context_with_their_html_in_the_state(): void {
		$this->set_cart_state(
			array(
				'errors' => array(
					array(
						'code'    => 'an_error',
						'message' => 'A <strong>message</strong>.',
					),
				),
			)
		);

		$context = $this->render_notices_context();
		$state   = wp_interactivity_state( 'woocommerce/store-notices' );

		$this->assertIsArray( $context );
		$this->assertCount( 1, $context['notices'] );
		$notice = $context['notices'][0];
		$this->assertSame( array( 'id', 'type', 'dismissible' ), array_keys( $notice ) );
		$this->assertSame( 'A <strong>message</strong>.', $state['noticesHtml'][ $notice['id'] ] );
	}

	/**
	 * @testdox Without cart errors the block renders an empty notices list.
	 */
	public function test_no_cart_errors_render_an_empty_notices_list(): void {
		$this->set_cart_state( array( 'errors' => array() ) );

		$this->assertSame( array( 'notices' => array() ), $this->render_notices_context() );
	}
}
