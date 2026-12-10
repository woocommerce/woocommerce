<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Admin\API\Fixtures;

use Automattic\WooCommerce\Admin\Marketing\MarketingChannelInterface;

/**
 * Channel fixture with a learn more URL that is not publicly callable.
 */
abstract class MarketingChannelWithProtectedLearnMoreUrl implements MarketingChannelInterface {

	/**
	 * Return a URL that Core must not call.
	 *
	 * @return string
	 */
	protected function get_learn_more_url(): string {
		return 'https://example.com/learn';
	}
}
