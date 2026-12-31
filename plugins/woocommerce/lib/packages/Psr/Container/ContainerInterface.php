<?php

declare(strict_types=1);

namespace Automattic\WooCommerce\Vendor\Psr\Container;

/**
 * Describes the interface of a container that exposes methods to read its entries.
 *
 * @deprecated 11.6.0 WooCommerce does not use this interface and will remove it in a future release.
 *                    Use \Psr\Container\ContainerInterface from your own copy of psr/container instead.
 */
interface ContainerInterface
{
    /**
     * Finds an entry of the container by its identifier and returns it.
     *
     * @param string $id Identifier of the entry to look for.
     *
     * @throws NotFoundExceptionInterface  No entry was found for **this** identifier.
     * @throws ContainerExceptionInterface Error while retrieving the entry.
     *
     * @return mixed Entry.
     */
    public function get(string $id);

    /**
     * Returns true if the container can return an entry for the given identifier.
     * Returns false otherwise.
     *
     * `has($id)` returning true does not mean that `get($id)` will not throw an exception.
     * It does however mean that `get($id)` will not throw a `NotFoundExceptionInterface`.
     *
     * @param string $id Identifier of the entry to look for.
     *
     * @return bool
     */
    public function has(string $id);
}
