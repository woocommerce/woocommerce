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
 * incr() and decr() are not covered: they change the shared cache only.
 */
class RequestLocalObjectCache extends \WP_Object_Cache {

	/**
	 * Values read during this request, keyed by group and key.
	 *
	 * @var array
	 */
	private $local = array();

	/**
	 * Writes and delete calls, in order, as "set group:key" or "delete group:key", while logging is on.
	 * A delete is logged even when the key was not cached.
	 *
	 * @var string[]|null
	 */
	private $log = null;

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
			$value = $this->local[ $group ][ $key ];
			return is_object( $value ) ? clone $value : $value;
		}

		$value = parent::get( $key, $group, $force, $found );
		if ( $found ) {
			$this->local[ $group ][ $key ] = $value;
		}

		return is_object( $value ) ? clone $value : $value;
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
		$group = empty( $group ) ? 'default' : $group;
		if ( ! parent::set( $key, $data, $group, $expire ) ) {
			return false;
		}

		$this->local[ $group ][ $key ] = is_object( $data ) ? clone $data : $data;
		$this->log_operation( 'set', $key, $group );

		return true;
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
		$this->log_operation( 'delete', $key, $group );

		return parent::delete( $key, $group, $deprecated );
	}

	/**
	 * Start recording writes and deletes.
	 */
	public function start_logging(): void {
		$this->log = array();
	}

	/**
	 * Get the writes and deletes recorded since logging started.
	 *
	 * @return string[] The operations, in order.
	 */
	public function get_log(): array {
		return $this->log ?? array();
	}

	/**
	 * Record a write or delete while logging is on.
	 *
	 * @param string     $operation The operation.
	 * @param int|string $key       The key.
	 * @param string     $group     The group.
	 */
	private function log_operation( string $operation, $key, string $group ): void {
		if ( null !== $this->log ) {
			$this->log[] = "$operation $group:$key";
		}
	}

	/**
	 * Clear the shared cache and the request-local copy.
	 *
	 * @return true Always returns true.
	 */
	public function flush() {
		$this->local = array();

		return parent::flush();
	}

	/**
	 * Clear a group in the shared cache and the request-local copy.
	 *
	 * @param string $group The group.
	 *
	 * @return true Always returns true.
	 */
	public function flush_group( $group ) {
		unset( $this->local[ $group ] );

		return parent::flush_group( $group );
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
