<?php

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Admin\Orders;

use Exception;

/**
 * Thrown when a request to save an order from the edit screen is missing required fields.
 *
 * Order items may already be saved when this is thrown.
 *
 * @since 11.5.0
 */
class IncompleteOrderRequestException extends Exception {}
