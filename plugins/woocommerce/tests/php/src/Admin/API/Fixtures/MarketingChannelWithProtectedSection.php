<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Admin\API\Fixtures;

use Automattic\WooCommerce\Admin\Marketing\MarketingChannelInterface;

/**
 * Channel fixture with section metadata that is not publicly callable.
 */
abstract class MarketingChannelWithProtectedSection implements MarketingChannelInterface {

	/**
	 * Return section metadata that Core must not call.
	 *
	 * @return string
	 */
	protected function get_section(): string {
		return 'cross-channels';
	}
}
