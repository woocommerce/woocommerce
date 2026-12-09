<?php
/**
 * Test the API controller class that handles the marketing channels REST response.
 *
 * @package WooCommerce\Admin\Tests\Admin\API
 */

namespace Automattic\WooCommerce\Tests\Admin\API;

use Automattic\WooCommerce\Admin\Marketing\MarketingChannelInterface;
use Automattic\WooCommerce\Admin\Marketing\MarketingChannels as MarketingChannelsService;
use Automattic\WooCommerce\Tests\Admin\API\Fixtures\MarketingChannelWithProtectedSection;
use Automattic\WooCommerce\Tests\Admin\API\Fixtures\MarketingChannelWithProtectedLearnMoreUrl;
use WC_Logger_Interface;
use WC_REST_Unit_Test_Case;
use WP_REST_Request;

/**
 * MarketingChannels API controller test.
 *
 * @class MarketingChannelsTest.
 */
class MarketingChannelsTest extends WC_REST_Unit_Test_Case {
	/**
	 * Endpoint.
	 *
	 * @var string
	 */
	const ENDPOINT = '/wc-admin/marketing/channels';

	/**
	 * @var MarketingChannelsService
	 */
	private $marketing_channels_service;

	/**
	 * Set up.
	 */
	public function setUp(): void {
		parent::setUp();

		// Register an administrator user and log in.
		$this->user = $this->factory->user->create(
			array(
				'role' => 'administrator',
			)
		);
		wp_set_current_user( $this->user );

		$this->marketing_channels_service = wc_get_container()->get( MarketingChannelsService::class );
	}

	/**
	 * Test teardown.
	 */
	public function tearDown(): void {
		$this->marketing_channels_service->unregister_all();
		parent::tearDown();
	}

	/**
	 * Tests that the registered marketing channels are returned by the endpoint.
	 */
	public function test_returns_registered_marketing_channels() {
		// Register marketing channel.
		$test_channel_1 = $this->createMock( MarketingChannelInterface::class );
		$test_channel_1->expects( $this->any() )->method( 'get_slug' )->willReturn( 'test-channel-1' );
		$test_channel_1->expects( $this->any() )->method( 'get_name' )->willReturn( 'Test Channel One' );
		$this->marketing_channels_service->register( $test_channel_1 );

		$request  = new WP_REST_Request( 'GET', self::ENDPOINT );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertCount( 1, $data );
		$this->assertEquals( 'test-channel-1', $data[0]['slug'] );
		$this->assertEquals( 'Test Channel One', $data[0]['name'] );
		$this->assertSame( 'channels', $data[0]['section'] );
		$this->assertSame( '', $data[0]['learn_more_url'] );
	}

	/**
	 * @testdox Should normalize the result of an optional section method without changing legacy channels.
	 * @testWith ["cross-channels", "cross-channels"]
	 *           ["channels", "channels"]
	 *           ["unsupported", "channels"]
	 *           ["", "channels"]
	 *           [null, "channels"]
	 *           [false, "channels"]
	 *           [123, "channels"]
	 *           [["cross-channels"], "channels"]
	 *
	 * @param mixed  $section Plugin-provided section.
	 * @param string $expected Expected normalized section.
	 */
	public function test_optional_section( $section, string $expected ): void {
		$channel = $this->getMockBuilder( MarketingChannelInterface::class )->onlyMethods( get_class_methods( MarketingChannelInterface::class ) )->addMethods( array( 'get_section' ) )->getMock();
		$channel->method( 'get_slug' )->willReturn( 'section-channel' );
		$channel->expects( $this->once() )->method( 'get_section' )->willReturn( $section );
		$this->marketing_channels_service->register( $channel );

		$legacy = $this->createMock( MarketingChannelInterface::class );
		$legacy->method( 'get_slug' )->willReturn( 'legacy-channel' );
		$this->marketing_channels_service->register( $legacy );

		$response = $this->server->dispatch( new WP_REST_Request( 'GET', self::ENDPOINT ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 2, $data );
		$this->assertSame( $expected, $data[0]['section'] );
		$this->assertSame( 'channels', $data[1]['section'] );
	}

	/**
	 * @testdox Should ignore a protected section method without attempting to call it.
	 */
	public function test_protected_section_method(): void {
		$channel = $this->getMockForAbstractClass( MarketingChannelWithProtectedSection::class );
		$channel->method( 'get_slug' )->willReturn( 'protected-section-channel' );
		$this->marketing_channels_service->register( $channel );

		// An attempted call would be caught and logged, masking a missing callable guard.
		$logger = $this->createMock( WC_Logger_Interface::class );
		$logger->expects( $this->never() )->method( 'debug' );
		add_filter(
			'woocommerce_logging_class',
			static function () use ( $logger ) {
				return $logger;
			}
		);

		$response = $this->server->dispatch( new WP_REST_Request( 'GET', self::ENDPOINT ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'channels', $response->get_data()[0]['section'] );
	}

	/**
	 * @testdox Should keep the endpoint available when an optional section method throws.
	 */
	public function test_throwing_section_method(): void {
		$channel = $this->getMockBuilder( MarketingChannelInterface::class )->onlyMethods( get_class_methods( MarketingChannelInterface::class ) )->addMethods( array( 'get_section' ) )->getMock();
		$channel->method( 'get_section' )->willThrowException( new \RuntimeException( 'Test failure' ) );
		$this->marketing_channels_service->register( $channel );

		$response = $this->server->dispatch( new WP_REST_Request( 'GET', self::ENDPOINT ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'channels', $response->get_data()[0]['section'] );
	}

	/**
	 * @testdox Should sanitize optional learn more URLs without changing setup URLs.
	 * @testWith ["https://example.com/learn?a=1&b=2", "https://example.com/learn?a=1&b=2"]
	 *           ["http://example.com/learn more", "http://example.com/learn%20more"]
	 *           ["javascript:alert(1)", ""]
	 *           ["data:text/html,test", ""]
	 *           ["mailto:help@example.com", ""]
	 *           [null, ""]
	 *           [123, ""]
	 *           [["https://example.com/"], ""]
	 *
	 * @param mixed  $url Plugin-provided URL.
	 * @param string $expected Sanitized URL.
	 */
	public function test_optional_learn_more_url( $url, string $expected ): void {
		$channel = $this->getMockBuilder( MarketingChannelInterface::class )->onlyMethods( get_class_methods( MarketingChannelInterface::class ) )->addMethods( array( 'get_learn_more_url' ) )->getMock();
		$channel->method( 'get_slug' )->willReturn( 'learn-more-channel' );
		$channel->method( 'get_setup_url' )->willReturn( '/wp-admin/admin.php?page=setup' );
		$channel->expects( $this->once() )->method( 'get_learn_more_url' )->willReturn( $url );
		$this->marketing_channels_service->register( $channel );

		$response = $this->server->dispatch( new WP_REST_Request( 'GET', self::ENDPOINT ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $expected, $response->get_data()[0]['learn_more_url'] );
		$this->assertSame( '/wp-admin/admin.php?page=setup', $response->get_data()[0]['settings_url'] );
	}

	/**
	 * @testdox Should ignore a non-public learn more method without calling it.
	 */
	public function test_protected_learn_more_url_method(): void {
		$channel = $this->getMockForAbstractClass( MarketingChannelWithProtectedLearnMoreUrl::class );
		$this->marketing_channels_service->register( $channel );

		$logger = $this->createMock( WC_Logger_Interface::class );
		$logger->expects( $this->never() )->method( 'debug' );
		add_filter(
			'woocommerce_logging_class',
			static function () use ( $logger ) {
				return $logger;
			}
		);

		$response = $this->server->dispatch( new WP_REST_Request( 'GET', self::ENDPOINT ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '', $response->get_data()[0]['learn_more_url'] );
	}

	/**
	 * @testdox Should keep channels available when an optional learn more method fails.
	 * @testWith ["RuntimeException"]
	 *           ["TypeError"]
	 *
	 * @param string $error_class Throwable class.
	 */
	public function test_throwing_learn_more_url_method( string $error_class ): void {
		$channel = $this->getMockBuilder( MarketingChannelInterface::class )->onlyMethods( get_class_methods( MarketingChannelInterface::class ) )->addMethods( array( 'get_learn_more_url' ) )->getMock();
		$channel->method( 'get_learn_more_url' )->willThrowException( new $error_class( 'Test failure' ) );
		$this->marketing_channels_service->register( $channel );

		$response = $this->server->dispatch( new WP_REST_Request( 'GET', self::ENDPOINT ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '', $response->get_data()[0]['learn_more_url'] );
	}
}
