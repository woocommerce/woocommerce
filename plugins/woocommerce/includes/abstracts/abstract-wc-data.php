<?php
/**
 * Abstract Data.
 *
 * Handles generic data interaction which is implemented by
 * the different data store classes.
 *
 * @class       WC_Data
 * @version     3.0.0
 * @package     WooCommerce\Classes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Abstract WC Data Class
 *
 * Implemented by classes using the same CRUD(s) pattern.
 *
 * @since    2.6.0
 * @version  10.2.0
 * @package  WooCommerce\Abstracts
 */
abstract class WC_Data {

	/**
	 * Clone mode constant: Duplicate mode clears meta IDs (default, for backward compatibility).
	 *
	 * @since 10.4.0
	 */
	const CLONE_MODE_DUPLICATE = 'duplicate';

	/**
	 * Clone mode constant: Cache mode preserves meta IDs.
	 *
	 * @since 10.4.0
	 */
	const CLONE_MODE_CACHE = 'cache';

	/**
	 * Whether the object holds staged changes that are not saved yet. set_staged() sets it.
	 *
	 * @var bool
	 */
	protected $staged_mark = false;

	/**
	 * ID for this object.
	 *
	 * @since 3.0.0
	 * @var int
	 */
	protected $id = 0;

	/**
	 * Core data for this object. Name value pairs (name + default value).
	 *
	 * @since 3.0.0
	 * @var array
	 */
	protected $data = array();

	/**
	 * Core data changes for this object.
	 *
	 * @since 3.0.0
	 * @var array
	 */
	protected $changes = array();

	/**
	 * This is false until the object is read from the DB.
	 *
	 * @since 3.0.0
	 * @var bool
	 */
	protected $object_read = false;

	/**
	 * This is the name of this object type.
	 *
	 * @since 3.0.0
	 * @var string
	 */
	protected $object_type = 'data';

	/**
	 * Extra data for this object. Name value pairs (name + default value).
	 * Used as a standard way for sub classes (like product types) to add
	 * additional information to an inherited class.
	 *
	 * @since 3.0.0
	 * @var array
	 */
	protected $extra_data = array();

	/**
	 * Set to _data on construct so we can track and reset data if needed.
	 *
	 * @since 3.0.0
	 * @var array
	 */
	protected $default_data = array();

	/**
	 * Contains a reference to the data store for this class.
	 *
	 * @since 3.0.0
	 * @var object
	 */
	protected $data_store;

	/**
	 * Stores meta in cache for future reads.
	 * A group must be set to to enable caching.
	 *
	 * @since 3.0.0
	 * @var string
	 */
	protected $cache_group = '';

	/**
	 * Stores additional meta data.
	 *
	 * @since 3.0.0
	 * @var WC_Meta_Data[]|null
	 */
	protected $meta_data = null;

	/**
	 * Clone mode for controlling meta ID handling during clone operations.
	 *
	 * @since 10.4.0
	 * @var string Either CLONE_MODE_DUPLICATE (default, clears meta IDs) or CLONE_MODE_CACHE (preserves meta IDs).
	 */
	protected $clone_mode = self::CLONE_MODE_DUPLICATE;

	/**
	 * List of properties that were earlier managed by data store. However, since DataStore is a not a stored entity in itself, they used to store data in metadata of the data object.
	 * With custom tables, some of these are moved from metadata to their own columns, but existing code will still try to add them to metadata. This array is used to keep track of such properties.
	 *
	 * Only reason to add a property here is that you are moving properties from DataStore instance to data object. If you are adding a new property, consider adding it to to $data array instead.
	 *
	 * @var array
	 */
	protected $legacy_datastore_props = array();

	/**
	 * Default constructor.
	 *
	 * @param int|object|array $read ID to load from the DB (optional) or already queried data.
	 */
	public function __construct( $read = 0 ) {
		$this->data         = array_merge( $this->data, $this->extra_data );
		$this->default_data = $this->data;
	}

	/**
	 * Only store the object ID to avoid serializing the data object instance.
	 *
	 * @return array
	 */
	public function __sleep() {
		return array( 'id' );
	}

	/**
	 * Re-run the constructor with the object ID.
	 *
	 * If the object no longer exists, remove the ID.
	 */
	public function __wakeup() {
		try {
			$this->__construct( absint( $this->id ) );
		} catch ( Exception $e ) {
			$this->set_id( 0 );
			$this->set_object_read( true );
		}
	}

	/**
	 * When the object is cloned, make sure meta is cloned correctly.
	 *
	 * Meta ID handling depends on the clone mode:
	 * - CLONE_MODE_DUPLICATE (default): Forces reading of Meta and clears meta IDs for duplication (backward compatible).
	 * - CLONE_MODE_CACHE: Preserves meta IDs for caching purposes.
	 *
	 * The clone also gets its own date objects, because DateTime::modify() changes the object in place.
	 * The clone is not fully isolated: an object stored as a meta value stays shared with the original.
	 *
	 * @since 3.0.2
	 */
	public function __clone() {
		if ( self::CLONE_MODE_DUPLICATE === $this->clone_mode ) {
			$this->maybe_read_meta_data();
		}
		if ( ! empty( $this->meta_data ) ) {
			foreach ( $this->meta_data as $array_key => $meta ) {
				$this->meta_data[ $array_key ] = clone $meta;

				// Only clear meta IDs in duplicate mode (maintains backward compatibility).
				if ( self::CLONE_MODE_DUPLICATE === $this->clone_mode && ! empty( $meta->id ) ) {
					$this->meta_data[ $array_key ]->id = null;
				}
			}
		}
		foreach ( array( 'data', 'changes' ) as $set ) {
			foreach ( $this->{$set} as $prop => $value ) {
				if ( $value instanceof DateTime ) {
					$this->{$set}[ $prop ] = clone $value;
				}
			}
		}
		$this->staged_mark = false;
	}

	/**
	 * Mark the object as staged, or remove the mark. Only the code that stages a change and then saves it sets
	 * the mark: it marks the object before the first change and removes the mark right before the save.
	 *
	 * @internal
	 * @since 11.5.0
	 * @param bool $staged Whether the object holds staged changes that are not saved yet.
	 */
	public function set_staged( bool $staged ): void {
		$this->staged_mark = $staged;
	}

	/**
	 * The marked object that holds the staged change: this object when it is marked, or null.
	 *
	 * @return WC_Data|null
	 */
	protected function get_staged_object() {
		return $this->staged_mark ? $this : null;
	}

	/**
	 * Fire an action about this object. On the saving path the action fires as before. On a marked object only its
	 * staged twin fires: the same name followed by `_staged`, with the same arguments. Before it fires, each plugin
	 * with a listener on the old name must have a listener on the staged name too.
	 *
	 * @param string $hook    Action name.
	 * @param mixed  ...$args Action arguments.
	 * @throws WC_Data_Exception When a plugin with a listener on the old name has none on the staged name.
	 */
	protected function do_staged_action( string $hook, ...$args ): void {
		if ( null === $this->get_staged_object() ) {
			do_action( $hook, ...$args ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Fires a hook that the caller names; the caller documents it.
			return;
		}
		self::refuse_unadapted_owners( $hook );
		do_action( $hook . '_staged', ...$args ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- The staged twin of a hook that the caller documents.
	}

	/**
	 * Apply a filter about this object, like do_staged_action(): the old name on the saving path, the staged twin
	 * on a marked object.
	 *
	 * @param string $hook    Filter name.
	 * @param mixed  $value   Value to filter.
	 * @param mixed  ...$args Other filter arguments.
	 * @return mixed
	 * @throws WC_Data_Exception When a plugin with a listener on the old name has none on the staged name.
	 */
	protected function apply_staged_filters( string $hook, $value, ...$args ) {
		if ( null === $this->get_staged_object() ) {
			return apply_filters( $hook, $value, ...$args ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Applies a filter that the caller names; the caller documents it.
		}
		self::refuse_unadapted_owners( $hook );
		return apply_filters( $hook . '_staged', $value, ...$args ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- The staged twin of a filter that the caller documents.
	}

	/**
	 * Refuse a staged change when a plugin, mu-plugin or theme has a listener on the old hook name and no listener on
	 * its staged twin. The result is kept per hook for the request, until a listener of either name changes.
	 *
	 * @param string $hook Old hook name.
	 * @throws WC_Data_Exception When an owner has not adapted.
	 */
	private static function refuse_unadapted_owners( string $hook ): void {
		global $wp_filter;
		static $results = array();

		$old = isset( $wp_filter[ $hook ] ) ? $wp_filter[ $hook ]->callbacks : array();
		if ( empty( $old ) ) {
			return;
		}
		$staged = isset( $wp_filter[ $hook . '_staged' ] ) ? $wp_filter[ $hook . '_staged' ]->callbacks : array();
		$key    = self::listener_key( $old ) . '|' . self::listener_key( $staged );
		if ( ! isset( $results[ $hook ] ) || $results[ $hook ][0] !== $key ) {
			$results[ $hook ] = array( $key, self::unadapted_listeners( $old, $staged ) );
		}
		if ( empty( $results[ $hook ][1] ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A plain text message for a client, built from PHP names.
		throw new WC_Data_Exception(
			'woocommerce_data_staging_unsupported',
			sprintf(
				/* translators: 1: hook name, 2: comma-separated list of PHP callbacks with their plugin, 3: staged hook name. */
				__( 'This change cannot be staged, because code on the %1$s hook has not adapted to staged changes: %2$s. While the order is staged, %1$s does not fire and %3$s fires instead. Each plugin listed needs a listener on %3$s.', 'woocommerce' ),
				$hook,
				implode( ', ', $results[ $hook ][1] ),
				$hook . '_staged'
			),
			400
		);
		// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}

	/**
	 * A key that changes when a listener is added to or removed from a hook.
	 *
	 * @param array $callbacks Callbacks of a WP_Hook, by priority.
	 * @return string
	 */
	private static function listener_key( array $callbacks ): string {
		$key = '';
		foreach ( $callbacks as $priority => $list ) {
			$key .= $priority . ':' . implode( ',', array_keys( $list ) ) . ';';
		}
		return $key;
	}

	/**
	 * Listeners of the old name whose owner has no listener on the staged name.
	 *
	 * @param array $old    Callbacks of the old name, by priority.
	 * @param array $staged Callbacks of the staged name, by priority.
	 * @return string[] Callback names with their owner.
	 */
	private static function unadapted_listeners( array $old, array $staged ): array {
		$adapted = array();
		foreach ( $staged as $list ) {
			foreach ( $list as $callback ) {
				$adapted[ (string) self::callback_owner( $callback['function'] ) ] = true;
			}
		}
		$missing = array();
		foreach ( $old as $list ) {
			foreach ( $list as $callback ) {
				$owner = self::callback_owner( $callback['function'] );
				if ( null !== $owner && ! isset( $adapted[ $owner ] ) ) {
					$missing[] = self::callback_name( $callback['function'] ) . ' (' . $owner . ')';
				}
			}
		}
		return $missing;
	}

	/**
	 * The plugin, mu-plugin or theme folder of a callback's file. For a method it is the class of the object or
	 * the named class, not the class that declares the method. Webhooks return null: they are not checked, and they
	 * do not fire on a staged order. PHP functions and classes with no file return 'php'.
	 *
	 * @param mixed $callback Hook callback.
	 * @return string|null
	 */
	private static function callback_owner( $callback ) {
		try {
			if ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
				$callback = explode( '::', $callback, 2 );
			}
			if ( is_array( $callback ) ) {
				if ( $callback[0] instanceof WC_Webhook ) {
					return null;
				}
				$reflection = new ReflectionClass( $callback[0] );
			} elseif ( is_object( $callback ) && ! $callback instanceof Closure ) {
				$reflection = new ReflectionClass( $callback );
			} else {
				$reflection = new ReflectionFunction( $callback );
			}
		} catch ( ReflectionException $e ) {
			return 'unknown';
		}
		$file = $reflection->getFileName();
		return false === $file ? 'php' : self::file_owner( $file );
	}

	/**
	 * The owner of a PHP file: a plugin folder name, `mu-plugin:<name>`, `theme:<name>`, `WordPress`, or the folder
	 * of the file. Code run by eval() belongs to the file that ran it. Symlinked plugin folders are mapped back.
	 *
	 * @param string $file PHP file path.
	 * @return string
	 */
	private static function file_owner( string $file ): string {
		global $wp_plugin_paths;

		$file = (string) preg_replace( '/\(\d+\) : eval\(\)\'d code$/', '', wp_normalize_path( $file ) );
		foreach ( (array) $wp_plugin_paths as $dir => $real_dir ) {
			if ( 0 === strpos( $file, $real_dir . '/' ) ) {
				$file = $dir . substr( $file, strlen( $real_dir ) );
				break;
			}
		}
		$roots = array(
			''           => WP_PLUGIN_DIR,
			'mu-plugin:' => WPMU_PLUGIN_DIR,
			'theme:'     => get_theme_root(),
		);
		foreach ( $roots as $prefix => $root ) {
			$root = wp_normalize_path( $root ) . '/';
			if ( 0 === strpos( $file, $root ) ) {
				return $prefix . strtok( substr( $file, strlen( $root ) ), '/' );
			}
		}
		if ( 0 === strpos( $file, wp_normalize_path( ABSPATH . WPINC ) . '/' ) || 0 === strpos( $file, wp_normalize_path( ABSPATH ) . 'wp-admin/' ) ) {
			return 'WordPress';
		}
		return dirname( $file );
	}

	/**
	 * Readable name of a hook callback.
	 *
	 * @param mixed $callback Hook callback.
	 * @return string
	 */
	private static function callback_name( $callback ): string {
		if ( is_string( $callback ) ) {
			return $callback;
		}
		if ( is_array( $callback ) && isset( $callback[0], $callback[1] ) ) {
			return ( is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0] ) . '::' . $callback[1];
		}
		if ( $callback instanceof Closure ) {
			$function = new ReflectionFunction( $callback );
			$file     = wp_normalize_path( (string) $function->getFileName() );
			$content  = wp_normalize_path( WP_CONTENT_DIR ) . '/';
			$file     = 0 === strpos( $file, $content ) ? substr( $file, strlen( $content ) ) : wp_basename( $file );
			return sprintf( 'a closure in %1$s on line %2$d', $file, $function->getStartLine() );
		}

		return is_object( $callback ) ? get_class( $callback ) . '::__invoke' : '';
	}

	/**
	 * Refuse a stage method when the object's class overrides one of the saving methods without overriding its
	 * stage method too, because staging would skip the rules of that override.
	 *
	 * @param array<string, string> $methods Saving method => stage method, for the stage method and the ones it calls.
	 * @throws WC_Data_Exception When a class has not adopted a stage method.
	 */
	protected function refuse_unstaged_overrides( array $methods ): void {
		foreach ( $methods as $method => $stage_method ) {
			for ( $class_name = get_class( $this ); $class_name; $class_name = get_parent_class( $class_name ) ) {
				$declares_method = ( new ReflectionMethod( $class_name, $method ) )->class === $class_name;
				$declares_stage  = ( new ReflectionMethod( $class_name, $stage_method ) )->class === $class_name;
				if ( $declares_method && ! $declares_stage ) {
					// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A plain text message for a client, built from PHP names.
					throw new WC_Data_Exception(
						'woocommerce_data_staging_unsupported',
						sprintf(
							/* translators: 1: PHP class name, 2: method that the class overrides, 3: method that the class needs to override. */
							__( 'This object does not support this change yet. The class %1$s overrides %2$s() and needs to override %3$s() too.', 'woocommerce' ),
							$class_name,
							$method,
							$stage_method
						),
						400
					);
					// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
				}
				if ( $declares_stage ) {
					break;
				}
			}
		}
	}

	/**
	 * Set the clone mode.
	 *
	 * This controls how meta IDs are handled when the object is cloned:
	 * - CLONE_MODE_DUPLICATE (default): Clears meta IDs for duplication workflows
	 * - CLONE_MODE_CACHE: Preserves meta IDs for caching workflows
	 *
	 * @since 10.4.0
	 * @param string $mode One of the CLONE_MODE_* constants.
	 * @throws InvalidArgumentException If an invalid mode is provided.
	 */
	public function set_clone_mode( $mode ) {
		if ( ! in_array( $mode, array( self::CLONE_MODE_DUPLICATE, self::CLONE_MODE_CACHE ), true ) ) {
			throw new InvalidArgumentException( 'Clone mode must be either WC_Data::CLONE_MODE_DUPLICATE or WC_Data::CLONE_MODE_CACHE' );
		}
		$this->clone_mode = $mode;
	}

	/**
	 * Get the current clone mode.
	 *
	 * @since 10.4.0
	 * @return string The current clone mode (one of the CLONE_MODE_* constants).
	 */
	public function get_clone_mode() {
		return $this->clone_mode;
	}

	/**
	 * Get the data store.
	 *
	 * @since  3.0.0
	 * @return object
	 */
	public function get_data_store() {
		return $this->data_store;
	}

	/**
	 * Returns the unique ID for this object.
	 *
	 * @since  2.6.0
	 * @return int
	 */
	public function get_id() {
		return $this->id;
	}

	/**
	 * Delete an object, set the ID to 0, and return result.
	 *
	 * @since  2.6.0
	 * @param  bool $force_delete Should the date be deleted permanently.
	 * @return bool result
	 */
	public function delete( $force_delete = false ) {
		/**
		 * Filters whether an object deletion should take place. Equivalent to `pre_delete_post`.
		 *
		 * @param mixed   $check Whether to go ahead with deletion.
		 * @param WC_Data $this The data object being deleted.
		 * @param bool    $force_delete Whether to bypass the trash.
		 *
		 * @since 8.1.0.
		 */
		$check = apply_filters( "woocommerce_pre_delete_$this->object_type", null, $this, $force_delete );
		if ( null !== $check ) {
			return $check;
		}
		if ( $this->data_store ) {
			$this->data_store->delete( $this, array( 'force_delete' => $force_delete ) );
			$this->set_id( 0 );
			return true;
		}
		return false;
	}

	/**
	 * Save should create or update based on object existence.
	 *
	 * @since  2.6.0
	 * @return int
	 */
	public function save() {
		if ( ! $this->data_store ) {
			return $this->get_id();
		}

		/**
		 * Trigger action before saving to the DB. Allows you to adjust object props before save.
		 *
		 * @param WC_Data          $this The object being saved.
		 * @param WC_Data_Store_WP $data_store THe data store persisting the data.
		 */
		do_action( 'woocommerce_before_' . $this->object_type . '_object_save', $this, $this->data_store );

		if ( $this->get_id() ) {
			$this->data_store->update( $this );
		} else {
			$this->data_store->create( $this );
		}

		/**
		 * Trigger action after saving to the DB.
		 *
		 * @param WC_Data          $this The object being saved.
		 * @param WC_Data_Store_WP $data_store THe data store persisting the data.
		 */
		do_action( 'woocommerce_after_' . $this->object_type . '_object_save', $this, $this->data_store );

		return $this->get_id();
	}

	/**
	 * Change data to JSON format.
	 *
	 * @since  2.6.0
	 * @return string Data in JSON format.
	 */
	public function __toString() {
		return wp_json_encode( $this->get_data() );
	}

	/**
	 * Returns all data for this object.
	 *
	 * @since  2.6.0
	 * @return array
	 */
	public function get_data() {
		return array_merge( array( 'id' => $this->get_id() ), $this->data, array( 'meta_data' => $this->get_meta_data() ) );
	}

	/**
	 * Returns array of expected data keys for this object.
	 *
	 * @since   3.0.0
	 * @return array
	 */
	public function get_data_keys() {
		return array_keys( $this->data );
	}

	/**
	 * Returns all "extra" data keys for an object (for sub objects like product types).
	 *
	 * @since  3.0.0
	 * @return array
	 */
	public function get_extra_data_keys() {
		return array_keys( $this->extra_data );
	}

	/**
	 * Filter null meta values from array.
	 *
	 * @since  3.0.0
	 * @param mixed $meta Meta value to check.
	 * @return bool
	 */
	protected function filter_null_meta( $meta ) {
		return ! is_null( $meta->value );
	}

	/**
	 * Get All Meta Data.
	 *
	 * @since 2.6.0
	 * @return array of objects.
	 */
	public function get_meta_data() {
		$this->maybe_read_meta_data();
		return array_values( array_filter( $this->meta_data, array( $this, 'filter_null_meta' ) ) );
	}

	/**
	 * Check if the key is an internal one.
	 *
	 * @since  3.2.0
	 * @param  string $key Key to check.
	 * @return bool   true if it's an internal key, false otherwise
	 */
	protected function is_internal_meta_key( $key ) {
		$internal_meta_key = ! empty( $key ) && $this->data_store && in_array( $key, $this->data_store->get_internal_meta_keys(), true );

		if ( ! $internal_meta_key ) {
			return false;
		}

		$has_setter_or_getter = is_callable( array( $this, 'set_' . ltrim( $key, '_' ) ) ) || is_callable( array( $this, 'get_' . ltrim( $key, '_' ) ) );

		if ( ! $has_setter_or_getter ) {
			return false;
		}

		if ( in_array( $key, $this->legacy_datastore_props, true ) ) {
			return true; // return without warning because we don't want to break legacy code which was calling add/get/update/delete meta.
		}

		wc_doing_it_wrong( __FUNCTION__, sprintf( 'Generic add/update/get meta methods should not be used for internal meta data, including "%s". Use getters and setters.', $key ), '3.2.0' );

		return true;
	}

	/**
	 * Get Meta Data by Key.
	 *
	 * @since  2.6.0
	 * @param  string $key Meta Key.
	 * @param  bool   $single return first found meta with key, or all with $key.
	 * @param  string $context What the value is for. Valid values are view and edit.
	 * @return mixed
	 */
	public function get_meta( $key = '', $single = true, $context = 'view' ) {
		if ( $this->is_internal_meta_key( $key ) ) {
			$function = 'get_' . ltrim( $key, '_' );

			if ( is_callable( array( $this, $function ) ) ) {
				return $this->{$function}();
			}
		}

		$meta_data  = $this->get_meta_data();
		$array_keys = array_keys( wp_list_pluck( $meta_data, 'key' ), $key, true );
		$value      = $single ? '' : array();

		if ( ! empty( $array_keys ) ) {
			// We don't use the $this->meta_data property directly here because we don't want meta with a null value (i.e. meta which has been deleted via $this->delete_meta_data()).
			if ( $single ) {
				$value = $meta_data[ current( $array_keys ) ]->value;
			} else {
				$value = array_intersect_key( $meta_data, array_flip( $array_keys ) );
			}
		}

		if ( 'view' === $context ) {
			$value = apply_filters( $this->get_hook_prefix() . $key, $value, $this );
		}

		return $value;
	}

	/**
	 * See if meta data exists, since get_meta always returns a '' or array().
	 *
	 * @since  3.0.0
	 * @param  string $key Meta Key.
	 * @return boolean
	 */
	public function meta_exists( $key = '' ) {
		$array_keys = wp_list_pluck( $this->get_meta_data(), 'key' );
		return in_array( $key, $array_keys, true );
	}

	/**
	 * Set all meta data from array.
	 *
	 * @since 2.6.0
	 * @param array $data Key/Value pairs.
	 */
	public function set_meta_data( $data ) {
		if ( ! empty( $data ) && is_array( $data ) ) {
			$this->maybe_read_meta_data();
			foreach ( $data as $meta ) {
				$meta = (array) $meta;
				if ( isset( $meta['key'], $meta['value'], $meta['id'] ) ) {
					$this->meta_data[] = new WC_Meta_Data(
						array(
							'id'    => $meta['id'],
							'key'   => $meta['key'],
							'value' => $meta['value'],
						)
					);
				}
			}
		}
	}

	/**
	 * Add meta data.
	 *
	 * @since 2.6.0
	 *
	 * @param string       $key Meta key.
	 * @param string|array $value Meta value.
	 * @param bool         $unique Should this be a unique key?.
	 */
	public function add_meta_data( $key, $value, $unique = false ) {
		if ( $this->is_internal_meta_key( $key ) ) {
			$function = 'set_' . ltrim( $key, '_' );

			if ( is_callable( array( $this, $function ) ) ) {
				return $this->{$function}( $value );
			}
		}

		$this->maybe_read_meta_data();
		if ( $unique ) {
			$this->delete_meta_data( $key );
		}
		$this->meta_data[] = new WC_Meta_Data(
			array(
				'key'   => $key,
				'value' => $value,
			)
		);
	}

	/**
	 * Update meta data by key or ID, if provided.
	 *
	 * @since  2.6.0
	 *
	 * @param  string       $key Meta key.
	 * @param  string|array $value Meta value.
	 * @param  int          $meta_id Meta ID.
	 */
	public function update_meta_data( $key, $value, $meta_id = 0 ) {
		if ( $this->is_internal_meta_key( $key ) ) {
			$function = 'set_' . ltrim( $key, '_' );

			if ( is_callable( array( $this, $function ) ) ) {
				return $this->{$function}( $value );
			}
		}

		$this->maybe_read_meta_data();

		$array_key = false;

		if ( $meta_id ) {
			$array_keys = array_keys( wp_list_pluck( $this->meta_data, 'id' ), $meta_id, true );
			$array_key  = $array_keys ? current( $array_keys ) : false;
		} else {
			// Find matches by key.
			$matches = array();
			foreach ( $this->meta_data as $meta_data_array_key => $meta ) {
				if ( $meta->key === $key ) {
					$matches[] = $meta_data_array_key;
				}
			}

			if ( ! empty( $matches ) ) {
				// Update first match and delete the rest.
				$array_key = array_shift( $matches );
				foreach ( $matches as $meta_data_array_key ) {
					$this->meta_data[ $meta_data_array_key ]->value = null;
				}
			}
		}

		if ( false !== $array_key ) {
			$meta        = $this->meta_data[ $array_key ];
			$meta->key   = $key;
			$meta->value = $value;
		} else {
			$this->add_meta_data( $key, $value, true );
		}
	}

	/**
	 * Delete meta data.
	 *
	 * @since 2.6.0
	 * @param string $key Meta key.
	 */
	public function delete_meta_data( $key ) {
		$this->maybe_read_meta_data();
		$array_keys = array_keys( wp_list_pluck( $this->meta_data, 'key' ), $key, true );

		if ( $array_keys ) {
			foreach ( $array_keys as $array_key ) {
				$this->meta_data[ $array_key ]->value = null;
			}
		}
	}

	/**
	 * Delete meta data with a matching value.
	 *
	 * @since 7.7.0
	 * @param string $key   Meta key.
	 * @param mixed  $value Meta value. Entries will only be removed that match the value.
	 */
	public function delete_meta_data_value( $key, $value ) {
		$this->maybe_read_meta_data();
		$array_keys = array_keys( wp_list_pluck( $this->meta_data, 'key' ), $key, true );

		if ( $array_keys ) {
			foreach ( $array_keys as $array_key ) {
				if ( $value === $this->meta_data[ $array_key ]->value ) {
					$this->meta_data[ $array_key ]->value = null;
				}
			}
		}
	}

	/**
	 * Delete meta data.
	 *
	 * @since 2.6.0
	 * @param int $mid Meta ID.
	 */
	public function delete_meta_data_by_mid( $mid ) {
		$this->maybe_read_meta_data();
		$array_keys = array_keys( wp_list_pluck( $this->meta_data, 'id' ), (int) $mid, true );

		if ( $array_keys ) {
			foreach ( $array_keys as $array_key ) {
				$this->meta_data[ $array_key ]->value = null;
			}
		}
	}

	/**
	 * Read meta data if null.
	 *
	 * @since 3.0.0
	 */
	protected function maybe_read_meta_data() {
		if ( is_null( $this->meta_data ) ) {
			$this->read_meta_data();
		}
	}

	/**
	 * Helper method to compute meta cache key. Different from WP Meta cache key in that meta data cached using this key also contains meta_id column.
	 *
	 * @since 4.7.0
	 *
	 * @return string
	 */
	public function get_meta_cache_key() {
		if ( ! $this->get_id() ) {
			wc_doing_it_wrong( 'get_meta_cache_key', 'ID needs to be set before fetching a cache key.', '4.7.0' );
			return false;
		}
		return self::generate_meta_cache_key( $this->get_id(), $this->cache_group );
	}

	/**
	 * Generate cache key from id and group.
	 *
	 * @since 4.7.0
	 *
	 * @param int|string $id          Object ID.
	 * @param string     $cache_group Group name use to store cache. Whole group cache can be invalidated in one go.
	 *
	 * @return string Meta cache key.
	 */
	public static function generate_meta_cache_key( $id, $cache_group ) {
		return WC_Cache_Helper::get_cache_prefix( $cache_group ) . WC_Cache_Helper::get_cache_prefix( 'object_' . $id ) . 'object_meta_' . $id;
	}

	/**
	 * Prime caches for raw meta data. This includes meta_id column as well, which is not included by default in WP meta data.
	 *
	 * @since 4.7.0
	 *
	 * @param array  $raw_meta_data_collection Array of objects of { object_id => array( meta_row_1, meta_row_2, ... }.
	 * @param string $cache_group              Name of cache group.
	 */
	public static function prime_raw_meta_data_cache( $raw_meta_data_collection, $cache_group ) {
		foreach ( $raw_meta_data_collection as $object_id => $raw_meta_data_array ) {
			$cache_key = self::generate_meta_cache_key( $object_id, $cache_group );
			wp_cache_set( $cache_key, $raw_meta_data_array, $cache_group );
		}
	}

	/**
	 * Delete this object's cached raw meta data entry, if a cache group is set.
	 *
	 * Counterpart to prime_raw_meta_data_cache(): it removes the entry stored under this object's
	 * own cache group (for example 'orders' for WC_Abstract_Order), so the next read_meta_data()
	 * misses the cache and re-reads from the database. Used to recover from a corrupt persistent
	 * object cache entry.
	 *
	 * @since 11.0.0
	 *
	 * @return void
	 */
	public function delete_meta_cache(): void {
		if ( empty( $this->cache_group ) || ! $this->get_id() ) {
			return;
		}
		$cache_key = self::generate_meta_cache_key( $this->get_id(), $this->cache_group );
		wp_cache_delete( $cache_key, $this->cache_group );
	}

	/**
	 * Read Meta Data from the database. Ignore any internal properties.
	 * Uses it's own caches because get_metadata does not provide meta_ids.
	 *
	 * @since 2.6.0
	 * @param bool $force_read True to force a new DB read (and update cache).
	 */
	public function read_meta_data( $force_read = false ) {
		$this->meta_data = array();
		$cache_loaded    = false;

		if ( ! $this->get_id() ) {
			return;
		}

		if ( ! $this->data_store ) {
			return;
		}

		if ( ! empty( $this->cache_group ) ) {
			// Prefix by group allows invalidation by group until https://core.trac.wordpress.org/ticket/4476 is implemented.
			$cache_key = $this->get_meta_cache_key();
		}

		if ( ! $force_read ) {
			if ( ! empty( $this->cache_group ) ) {
				$cached_meta  = wp_cache_get( $cache_key, $this->cache_group );
				$cache_loaded = is_array( $cached_meta );
			}
		}

		// We filter the raw meta data again when loading from cache, in case we cached in an earlier version where filter conditions were different.
		$raw_meta_data = $cache_loaded ? $this->data_store->filter_raw_meta_data( $this, $cached_meta ) : $this->data_store->read_meta( $this );

		if ( is_array( $raw_meta_data ) ) {
			$this->init_meta_data( $raw_meta_data );
			if ( ! $cache_loaded && ! empty( $this->cache_group ) ) {
				wp_cache_set( $cache_key, $raw_meta_data, $this->cache_group );
			}
		}
	}

	/**
	 * Helper function to initialize metadata entries from filtered raw meta data.
	 *
	 * @param array $filtered_meta_data Filtered metadata fetched from DB.
	 */
	public function init_meta_data( array $filtered_meta_data = array() ) {
		$this->meta_data = array();
		foreach ( $filtered_meta_data as $meta ) {
			$this->meta_data[] = new WC_Meta_Data(
				array(
					// Virtual meta injected by data-store read filters can omit meta_id; default it to 0 rather than emitting an undefined-property warning.
					'id'    => (int) ( $meta->meta_id ?? 0 ),
					'key'   => $meta->meta_key,
					'value' => maybe_unserialize( $meta->meta_value ),
				)
			);
		}
	}

	/**
	 * Update Meta Data in the database.
	 *
	 * @since 2.6.0
	 */
	public function save_meta_data() {
		if ( ! $this->data_store || is_null( $this->meta_data ) ) {
			return;
		}
		foreach ( $this->meta_data as $array_key => $meta ) {
			if ( is_null( $meta->value ) ) {
				if ( ! empty( $meta->id ) ) {
					$this->data_store->delete_meta( $this, $meta );
					/**
					 * Fires immediately after deleting metadata.
					 *
					 * @param int    $meta_id    ID of deleted metadata entry.
					 * @param int    $object_id  Object ID.
					 * @param string $meta_key   Metadata key.
					 * @param mixed  $meta_value Metadata value (will be empty for delete).
					 */
					do_action( "deleted_{$this->object_type}_meta", $meta->id, $this->get_id(), $meta->key, $meta->value );

					unset( $this->meta_data[ $array_key ] );
				}
			} elseif ( empty( $meta->id ) ) {
				$meta->id = $this->data_store->add_meta( $this, $meta );
				/**
				 * Fires immediately after adding metadata.
				 *
				 * @param int    $meta_id    ID of added metadata entry.
				 * @param int    $object_id  Object ID.
				 * @param string $meta_key   Metadata key.
				 * @param mixed  $meta_value Metadata value.
				 */
				do_action( "added_{$this->object_type}_meta", $meta->id, $this->get_id(), $meta->key, $meta->value );

				$meta->apply_changes();
			} elseif ( $meta->get_changes() ) {
					$this->data_store->update_meta( $this, $meta );
					/**
					 * Fires immediately after updating metadata.
					 *
					 * @param int    $meta_id    ID of updated metadata entry.
					 * @param int    $object_id  Object ID.
					 * @param string $meta_key   Metadata key.
					 * @param mixed  $meta_value Metadata value.
					 */
					do_action( "updated_{$this->object_type}_meta", $meta->id, $this->get_id(), $meta->key, $meta->value );

					$meta->apply_changes();
			}
		}
		if ( ! empty( $this->cache_group ) ) {
			$cache_key = self::generate_meta_cache_key( $this->get_id(), $this->cache_group );
			wp_cache_delete( $cache_key, $this->cache_group );
		}
	}

	/**
	 * Set ID.
	 *
	 * @since 3.0.0
	 * @param int $id ID.
	 */
	public function set_id( $id ) {
		$this->id = absint( $id );
	}

	/**
	 * Set all props to default values.
	 *
	 * @since 3.0.0
	 */
	public function set_defaults() {
		$this->data    = $this->default_data;
		$this->changes = array();
		$this->set_object_read( false );
	}

	/**
	 * Set object read property.
	 *
	 * @since 3.0.0
	 * @param boolean $read Should read?.
	 */
	public function set_object_read( $read = true ) {
		$this->object_read = (bool) $read;
	}

	/**
	 * Get object read property.
	 *
	 * @since  3.0.0
	 * @return boolean
	 */
	public function get_object_read() {
		return (bool) $this->object_read;
	}

	/**
	 * Set a collection of props in one go, collect any errors, and return the result.
	 * Only sets using public methods.
	 *
	 * @since  3.0.0
	 *
	 * @param array  $props Key value pairs to set. Key is the prop and should map to a setter function name.
	 * @param string $context In what context to run this.
	 *
	 * @return bool|WP_Error
	 */
	public function set_props( $props, $context = 'set' ) {
		$errors = false;

		foreach ( $props as $prop => $value ) {
			try {
				/**
				 * Checks if the prop being set is allowed, and the value is not null.
				 */
				if ( is_null( $value ) || in_array( $prop, array( 'prop', 'date_prop', 'meta_data' ), true ) ) {
					continue;
				}
				$setter = "set_$prop";

				if ( is_callable( array( $this, $setter ) ) ) {
					$this->{$setter}( $value );
				}
			} catch ( WC_Data_Exception $e ) {
				if ( ! $errors ) {
					$errors = new WP_Error();
				}
				$errors->add( $e->getErrorCode(), $e->getMessage(), array( 'property_name' => $prop ) );
			}
		}

		return $errors && count( $errors->get_error_codes() ) ? $errors : true;
	}

	/**
	 * Sets a prop for a setter method.
	 *
	 * This stores changes in a special array so we can track what needs saving
	 * the DB later.
	 *
	 * @since 3.0.0
	 * @param string $prop Name of prop to set.
	 * @param mixed  $value Value of the prop.
	 */
	protected function set_prop( $prop, $value ) {
		if ( array_key_exists( $prop, $this->data ) ) {
			if ( true === $this->object_read ) {
				if ( $value !== $this->data[ $prop ] || array_key_exists( $prop, $this->changes ) ) {
					$this->changes[ $prop ] = $value;
				}
			} else {
				$this->data[ $prop ] = $value;
			}
		}
	}

	/**
	 * Return data changes only.
	 *
	 * @since 3.0.0
	 * @return array
	 */
	public function get_changes() {
		return $this->changes;
	}

	/**
	 * Merge changes with data and clear.
	 *
	 * @since 3.0.0
	 */
	public function apply_changes() {
		$this->data    = array_replace_recursive( $this->data, $this->changes ); // @codingStandardsIgnoreLine
		$this->changes = array();
	}

	/**
	 * Prefix for action and filter hooks on data.
	 *
	 * @since  3.0.0
	 * @return string
	 */
	protected function get_hook_prefix() {
		return 'woocommerce_' . $this->object_type . '_get_';
	}

	/**
	 * Gets a prop for a getter method.
	 *
	 * Gets the value from either current pending changes, or the data itself.
	 * Context controls what happens to the value before it's returned.
	 *
	 * @since  3.0.0
	 * @param  string $prop Name of prop to get.
	 * @param  string $context What the value is for. Valid values are view and edit.
	 * @return mixed
	 */
	protected function get_prop( $prop, $context = 'view' ) {
		$value = null;

		if ( array_key_exists( $prop, $this->data ) ) {
			$value = array_key_exists( $prop, $this->changes ) ? $this->changes[ $prop ] : $this->data[ $prop ];

			if ( 'view' === $context ) {
				$value = apply_filters( $this->get_hook_prefix() . $prop, $value, $this );
			}
		}

		return $value;
	}

	/**
	 * Sets a date prop whilst handling formatting and datetime objects.
	 *
	 * @since 3.0.0
	 * @param string         $prop Name of prop to set.
	 * @param string|integer $value Value of the prop.
	 */
	protected function set_date_prop( $prop, $value ) {
		try {
			if ( empty( $value ) || '0000-00-00 00:00:00' === $value ) {
				$this->set_prop( $prop, null );
				return;
			}

			if ( $value instanceof WC_DateTime ) {
				$datetime = $value;
			} elseif ( is_numeric( $value ) ) {
				// Timestamps are handled as UTC timestamps in all cases.
				$datetime = new WC_DateTime( "@{$value}", new DateTimeZone( 'UTC' ) );
			} elseif ( is_string( $value ) ) {
				// Strings are defined in local WP timezone. Convert to UTC.
				if ( 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(Z|((-|\+)\d{2}:\d{2}))$/', $value, $date_bits ) ) {
					$offset    = ! empty( $date_bits[7] ) ? iso8601_timezone_to_offset( $date_bits[7] ) : wc_timezone_offset();
					$timestamp = gmmktime( $date_bits[4], $date_bits[5], $date_bits[6], $date_bits[2], $date_bits[3], $date_bits[1] ) - $offset;
				} else {
					$timestamp = wc_string_to_timestamp( get_gmt_from_date( gmdate( 'Y-m-d H:i:s', wc_string_to_timestamp( $value ) ) ) );
				}
				$datetime = new WC_DateTime( "@{$timestamp}", new DateTimeZone( 'UTC' ) );
			} else {
				// If we get here, the value is not a valid date type.
				$this->error( 'invalid_date', __( 'Invalid date provided.', 'woocommerce' ) );
			}

			// Set local timezone or offset.
			if ( get_option( 'timezone_string' ) ) {
				$datetime->setTimezone( new DateTimeZone( wc_timezone_string() ) );
			} else {
				$datetime->set_utc_offset( wc_timezone_offset() );
			}

			$this->set_prop( $prop, $datetime );
		} catch ( Exception $e ) {} // @codingStandardsIgnoreLine.
	}

	/**
	 * When invalid data is found, throw an exception unless reading from the DB.
	 *
	 * @throws WC_Data_Exception Data Exception.
	 * @since 3.0.0
	 * @param string $code             Error code.
	 * @param string $message          Error message.
	 * @param int    $http_status_code HTTP status code.
	 * @param array  $data             Extra error data.
	 */
	protected function error( $code, $message, $http_status_code = 400, $data = array() ) {
		throw new WC_Data_Exception( $code, $message, $http_status_code, $data );
	}
}
