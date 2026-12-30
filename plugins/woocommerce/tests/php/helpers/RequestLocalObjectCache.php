<?php
/**
 * Request-local object cache helper.
 *
 * @package WooCommerce\Tests
 */

declare( strict_types = 1 );

/**
 * Object cache that keeps a copy of each value it reads for the rest of the request, like
 * persistent object cache drop-ins. A read with $force = true goes to the shared cache.
 */
class RequestLocalObjectCache extends \WP_Object_Cache {

	/**
	 * Values read during this request, keyed by group and key.
	 *
	 * @var array
	 */
	private $local = array();

	/**
	 * Get a value, from the request-local copy unless $force is true.
	 *
	 * @param int|string $key   The key.
	 * @param string     $group The group.
	 * @param bool       $force Whether to read from the shared cache.
	 * @param bool|null  $found Whether the key was found.
	 *
	 * @return mixed The value, or false.
	 */
	public function get( $key, $group = 'default', $force = false, &$found = null ) {
		$group = empty( $group ) ? 'default' : $group;
		if ( ! $force && isset( $this->local[ $group ] ) && array_key_exists( $key, $this->local[ $group ] ) ) {
			$found = true;
			return $this->local[ $group ][ $key ];
		}

		$value = parent::get( $key, $group, $force, $found );
		if ( $found ) {
			$this->local[ $group ][ $key ] = $value;
		}

		return $value;
	}

	/**
	 * Get several values.
	 *
	 * @param array  $keys  The keys.
	 * @param string $group The group.
	 * @param bool   $force Whether to read from the shared cache.
	 *
	 * @return array The values keyed by key, false for keys not found.
	 */
	public function get_multiple( $keys, $group = 'default', $force = false ) {
		$values = array();
		foreach ( $keys as $key ) {
			$values[ $key ] = $this->get( $key, $group, $force );
		}

		return $values;
	}

	/**
	 * Set a value in the shared cache and the request-local copy.
	 *
	 * @param int|string $key    The key.
	 * @param mixed      $data   The value.
	 * @param string     $group  The group.
	 * @param int        $expire Expiration in seconds.
	 *
	 * @return bool Whether the value was set.
	 */
	public function set( $key, $data, $group = 'default', $expire = 0 ) {
		$group                         = empty( $group ) ? 'default' : $group;
		$this->local[ $group ][ $key ] = $data;

		return parent::set( $key, $data, $group, $expire );
	}

	/**
	 * Delete a value from the shared cache and the request-local copy.
	 *
	 * @param int|string $key        The key.
	 * @param string     $group      The group.
	 * @param bool       $deprecated Unused.
	 *
	 * @return bool Whether the value was deleted.
	 */
	public function delete( $key, $group = 'default', $deprecated = false ) {
		$group = empty( $group ) ? 'default' : $group;
		unset( $this->local[ $group ][ $key ] );

		return parent::delete( $key, $group, $deprecated );
	}

	/**
	 * Set a value in the shared cache only, as another request would.
	 *
	 * @param int|string $key   The key.
	 * @param mixed      $data  The value.
	 * @param string     $group The group.
	 */
	public function set_in_shared_cache( $key, $data, string $group ): void {
		parent::set( $key, $data, $group );
	}
}
