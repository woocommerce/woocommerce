<?php

namespace Automattic\WooCommerce\Vendor\Psr\Container;

use Throwable;

/**
 * Base interface representing a generic exception in a container.
 *
 * @deprecated 11.6.0 WooCommerce does not use this interface and will remove it in a future release.
 *                    Use \Psr\Container\ContainerExceptionInterface from your own copy of psr/container instead.
 */
interface ContainerExceptionInterface extends Throwable
{
}
