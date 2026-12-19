<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Enums;

/**
 * Enum class for the possible statuses of the block usage index, stored in the `woocommerce_block_usage_index`
 * option.
 *
 * @since 11.5.0
 */
final class BlockUsageIndexStatus {
	/**
	 * A full build has finished, so the index lists every WooCommerce block saved content uses.
	 *
	 * @var string
	 */
	public const COMPLETE = 'complete';

	/**
	 * A full build is scheduled but has not finished, so the index can't be used yet.
	 *
	 * @var string
	 */
	public const PENDING = 'pending';
}
