<?php
/**
 * MarketingChannelsQueryTest class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\ExtensibleAbilities;
use Automattic\WooCommerce\Admin\Marketing\MarketingChannelInterface;
use Automattic\WooCommerce\Admin\Marketing\MarketingChannels;
use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;
use Automattic\WooCommerce\Internal\Abilities\Ability;
use Automattic\WooCommerce\Internal\Abilities\Domain\MarketingChannelsQuery;
use Automattic\WooCommerce\Tests\Internal\Abilities\ExtensibleAbilitiesTestTrait;

/**
 * Tests for the marketing-channels-query ability.
 */
class MarketingChannelsQueryTest extends \WC_Unit_Test_Case {
	use ExtensibleAbilitiesTestTrait;

	/**
	 * The System Under Test.
	 *
	 * @var Ability
	 */
	private $sut;

	/**
	 * Registry the ability reads.
	 *
	 * @var MarketingChannels
	 */
	private $registry;

	/**
	 * Build the ability over an empty registry, acting as a shop manager.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->reset_container_resolutions();
		$this->registry = new MarketingChannels();
		wc_get_container()->replace( MarketingChannels::class, $this->registry );
		$this->sut = new Ability( MarketingChannelsQuery::get_name(), MarketingChannelsQuery::get_registration_args() );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'shop_manager' ) ) );
	}

	/**
	 * Put back the shared registry, which the container keeps across tests.
	 */
	public function tearDown(): void {
		try {
			$this->reset_container_replacements();
			$this->reset_container_resolutions();
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * @testdox Should return an empty list when no extension registers a channel.
	 */
	public function test_returns_empty_list_without_channels(): void {
		$result = $this->sut->execute();

		$this->assertNotWPError( $result );
		$this->assertSame( array(), $result['channels'] );
		$this->assertSame( 0, $result['total'] );
	}

	/**
	 * @testdox Should return the status, error count and setup link of a channel, with tags stripped from its text.
	 */
	public function test_returns_channel_details(): void {
		$this->registry->register(
			$this->create_channel(
				'google',
				array(
					'get_name'                    => '<b>Google</b>',
					'get_description'             => 'Sell on <a href="https://example.com">Google</a>.',
					'is_setup_completed'          => true,
					'get_setup_url'               => 'https://example.com/wp-admin/admin.php?page=wc-admin&path=/google/settings',
					'get_product_listings_status' => MarketingChannelInterface::PRODUCT_LISTINGS_SYNC_FAILED,
					'get_errors_count'            => 3,
				)
			)
		);

		$result = $this->sut->execute();

		$this->assertNotWPError( $result );
		$this->assertSame( 1, $result['total'] );
		$channel = $result['channels'][0];
		$this->assertSame( 'google', $channel['slug'] );
		$this->assertSame( 'Google', $channel['name'] );
		$this->assertSame( 'Sell on Google.', $channel['description'] );
		$this->assertSame( 'channels', $channel['section'] );
		$this->assertTrue( $channel['is_setup_completed'] );
		$this->assertSame( 'https://example.com/wp-admin/admin.php?page=wc-admin&path=/google/settings', $channel['setup_url'] );
		$this->assertSame( 'sync-failed', $channel['product_listings_status'] );
		$this->assertSame( 3, $channel['errors_count'] );
	}

	/**
	 * @testdox Should return only the included channels, leave out unknown slugs, and refuse an empty list.
	 */
	public function test_filters_by_include(): void {
		$this->registry->register( $this->create_channel( 'google' ) );
		$this->registry->register( $this->create_channel( 'tiktok' ) );

		$included = $this->sut->execute( array( 'include' => array( 'tiktok', 'unknown' ) ) );
		$all      = $this->sut->execute();
		$empty    = $this->sut->execute( array( 'include' => array() ) );

		$this->assertSame( array( 'tiktok' ), array_column( $included['channels'], 'slug' ) );
		$this->assertSame( 1, $included['total'] );
		$this->assertSame( array( 'google', 'tiktok' ), array_column( $all['channels'], 'slug' ) );
		$this->assertWPError( $empty );
		$this->assertSame( 'ability_invalid_input', $empty->get_error_code() );
	}

	/**
	 * @testdox Should leave out a sync status or setup link that is not usable, and never return a negative error count.
	 */
	public function test_omits_unusable_values(): void {
		$this->registry->register(
			$this->create_channel(
				'custom',
				array(
					'get_setup_url'               => 'javascript:alert(1)',
					'get_product_listings_status' => 'paused',
					'get_errors_count'            => -1,
				)
			)
		);

		$result = $this->sut->execute();

		$this->assertNotWPError( $result, 'An unknown status should not fail the output validation.' );
		$this->assertArrayNotHasKey( 'setup_url', $result['channels'][0] );
		$this->assertArrayNotHasKey( 'product_listings_status', $result['channels'][0] );
		$this->assertSame( 0, $result['channels'][0]['errors_count'] );
	}

	/**
	 * @testdox Should log a channel that throws, return its slug as unreadable, and still list the others.
	 */
	public function test_lists_other_channels_when_one_throws(): void {
		$this->registry->register( $this->create_broken_channel() );
		$this->registry->register( $this->create_channel( 'tiktok' ) );
		$this->expect_logged_error( 'Token expired.' );

		$result = $this->sut->execute();

		$this->assertNotWPError( $result );
		$this->assertSame( array( 'tiktok' ), array_column( $result['channels'], 'slug' ) );
		$this->assertSame( 1, $result['total'] );
		$this->assertSame( array( 'broken' ), $result['unreadable_channels'] );
	}

	/**
	 * @testdox Should tell an included channel that throws from an unknown slug, and not report one that was not included.
	 */
	public function test_reports_only_included_channels_as_unreadable(): void {
		$this->registry->register( $this->create_broken_channel() );
		$this->registry->register( $this->create_channel( 'tiktok' ) );
		$this->expect_logged_error( 'Token expired.' );

		$working = $this->sut->execute( array( 'include' => array( 'tiktok' ) ) );
		$broken  = $this->sut->execute( array( 'include' => array( 'broken', 'unknown' ) ) );

		$this->assertArrayNotHasKey( 'unreadable_channels', $working );
		$this->assertSame( array(), $broken['channels'] );
		$this->assertSame( array( 'broken' ), $broken['unreadable_channels'] );
	}

	/**
	 * @testdox Should log a channel whose slug cannot be read, and still list the others.
	 */
	public function test_lists_other_channels_when_a_slug_throws(): void {
		$nameless = $this->createMock( MarketingChannelInterface::class );
		$nameless->method( 'get_slug' )->willThrowException( new \RuntimeException( 'No slug.' ) );
		$google = $this->create_channel( 'google' );
		add_filter( 'woocommerce_marketing_channels', static fn() => array( $nameless, $google ) );
		$this->expect_logged_error( 'No slug.' );

		$result = $this->sut->execute();

		$this->assertNotWPError( $result );
		$this->assertSame( array( 'google' ), array_column( $result['channels'], 'slug' ) );
		$this->assertArrayNotHasKey( 'unreadable_channels', $result );
	}

	/**
	 * @testdox Should still report an unreadable channel and list the others when the logger fails too.
	 */
	public function test_lists_other_channels_when_the_logger_throws(): void {
		$broken = $this->createMock( MarketingChannelInterface::class );
		$broken->method( 'get_slug' )->willReturn( 'broken' );
		$broken->method( 'get_name' )->willThrowException( new \RuntimeException( 'Token expired.' ) );
		$google = $this->create_channel( 'google' );
		add_filter( 'woocommerce_marketing_channels', static fn() => array( $broken, $google ) );
		$logger = $this->createMock( \WC_Logger_Interface::class );
		$logger->method( 'error' )->willThrowException( new \RuntimeException( 'Disk full.' ) );
		add_filter( 'woocommerce_logging_class', static fn() => $logger );

		$result = $this->sut->execute();

		$this->assertNotWPError( $result );
		$this->assertSame( array( 'google' ), array_column( $result['channels'], 'slug' ) );
		$this->assertSame( array( 'broken' ), $result['unreadable_channels'] );
	}

	/**
	 * @testdox Should skip a filtered entry that is not a marketing channel.
	 */
	public function test_skips_entries_that_are_not_channels(): void {
		$this->registry->register( $this->create_channel( 'google' ) );
		add_filter( 'woocommerce_marketing_channels', static fn( $channels ) => array_merge( $channels, array( 'tiktok', null, new \stdClass() ) ) );

		$result = $this->sut->execute();

		$this->assertNotWPError( $result );
		$this->assertSame( array( 'google' ), array_column( $result['channels'], 'slug' ) );
	}

	/**
	 * @testdox Should log and return an error when a filter does not return a list of channels.
	 */
	public function test_returns_error_when_filter_returns_no_list(): void {
		add_filter( 'woocommerce_marketing_channels', '__return_false' );
		$this->expect_logged_error( 'array_values()' );

		$result = $this->sut->execute();

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_marketing_channel_unavailable', $result->get_error_code() );
		$this->assertSame( 500, $result->get_error_data()['status'] );
	}

	/**
	 * @testdox Should return an extension field only on the channel it applies to, and only while the feature is on.
	 */
	public function test_returns_extension_field_of_its_channel(): void {
		$this->register_issues_field( static fn( MarketingChannelInterface $channel ) => array( $channel->get_slug() . ' is disconnected.' ) );
		$this->registry->register( $this->create_channel( 'google' ) );
		$this->registry->register( $this->create_channel( 'tiktok' ) );

		$result = $this->sut->execute();
		update_option( 'woocommerce_feature_extensible_abilities_enabled', 'no' );
		$without_feature = $this->sut->execute();

		$this->assertNotWPError( $result );
		$this->assertSame( array( 'google is disconnected.' ), $result['channels'][0]['extensions']['my_extension']['issues'] );
		$this->assertArrayNotHasKey( 'extensions', $result['channels'][1] );
		$this->assertArrayNotHasKey( 'extensions', $without_feature['channels'][0] );
	}

	/**
	 * @testdox Should return a channel as unreadable when an extension field fails, and still list the others.
	 */
	public function test_reports_channel_as_unreadable_when_its_field_fails(): void {
		$this->register_issues_field(
			static function () {
				throw new \RuntimeException( 'API down.' );
			}
		);
		$this->registry->register( $this->create_channel( 'google' ) );
		$this->registry->register( $this->create_channel( 'tiktok' ) );
		$this->setExpectedIncorrectUsage( ExtensibleAbilities::class . '::register_field' );
		$this->expect_logged_error( '"issues" field' );

		$result = $this->sut->execute();

		$this->assertNotWPError( $result );
		$this->assertSame( array( 'tiktok' ), array_column( $result['channels'], 'slug' ) );
		$this->assertSame( array( 'google' ), $result['unreadable_channels'] );
	}

	/**
	 * @testdox Should refuse a customer.
	 */
	public function test_refuses_customer(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'customer' ) ) );

		$result = $this->sut->execute();

		$this->assertWPError( $result );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
	}

	/**
	 * Create a channel that is not set up, has no errors and does not sync products.
	 *
	 * @param string $slug      Channel slug.
	 * @param array  $overrides Return values keyed by method name.
	 * @return MarketingChannelInterface
	 */
	private function create_channel( string $slug, array $overrides = array() ): MarketingChannelInterface {
		$values = array_merge(
			array(
				'get_slug'                    => $slug,
				'get_name'                    => $slug,
				'get_description'             => '',
				'is_setup_completed'          => false,
				'get_setup_url'               => 'https://example.com/setup',
				'get_product_listings_status' => MarketingChannelInterface::PRODUCT_LISTINGS_NOT_APPLICABLE,
				'get_errors_count'            => 0,
			),
			$overrides
		);

		$channel = $this->createMock( MarketingChannelInterface::class );
		foreach ( $values as $method => $value ) {
			$channel->method( $method )->willReturn( $value );
		}

		return $channel;
	}

	/**
	 * Turn extensible abilities on with an `issues` field on the google channel, and build the ability again with its schema.
	 *
	 * @param callable $get_callback Returns the issues of a channel.
	 */
	private function register_issues_field( callable $get_callback ): void {
		$this->enable_extensible_abilities(
			static function () use ( $get_callback ) {
				ExtensibleAbilities::register_field(
					array(
						'resource'      => ExtensibleAbilitiesResource::MARKETING_CHANNEL,
						'namespace'     => 'my_extension',
						'field'         => 'issues',
						'object_types'  => array( 'include' => array( 'google' ) ),
						'get_callback'  => $get_callback,
						'output_schema' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
					)
				);
			}
		);
		$this->sut = new Ability( MarketingChannelsQuery::get_name(), MarketingChannelsQuery::get_registration_args() );
	}

	/**
	 * Create a channel that throws when its setup status is read.
	 *
	 * @return MarketingChannelInterface
	 */
	private function create_broken_channel(): MarketingChannelInterface {
		$channel = $this->createMock( MarketingChannelInterface::class );
		$channel->method( 'get_slug' )->willReturn( 'broken' );
		$channel->method( 'is_setup_completed' )->willThrowException( new \RuntimeException( 'Token expired.' ) );

		return $channel;
	}

	/**
	 * Expect one error in the marketing channels log that says why it failed.
	 *
	 * @param string $reason Part of the message the extension threw.
	 */
	private function expect_logged_error( string $reason ): void {
		$logger = $this->createMock( \WC_Logger_Interface::class );
		$logger->expects( $this->once() )->method( 'error' )->with( $this->stringContains( $reason ), $this->callback( static fn( $context ) => 'marketing-channels' === $context['source'] ) );
		add_filter( 'woocommerce_logging_class', static fn() => $logger );
	}
}
