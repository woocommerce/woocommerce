<?php
/**
 * Class WC_Coupon_Data_Store_CPT file.
 *
 * @package WooCommerce\DataStores
 */

use Automattic\WooCommerce\Internal\Caches\CouponCodeLookupInvalidator;
use Automattic\WooCommerce\Internal\DataStores\PostDataSlashing;
use Automattic\WooCommerce\Internal\Utilities\DatabaseTransaction;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WC Coupon Data Store: Custom Post Type.
 *
 * @version  3.0.0
 */
class WC_Coupon_Data_Store_CPT extends WC_Data_Store_WP implements WC_Coupon_Data_Store_Interface, WC_Object_Data_Store_Interface {

	/**
	 * Internal meta type used to store coupon data.
	 *
	 * @since 3.0.0
	 * @var string
	 */
	protected $meta_type = 'post';

	/**
	 * Data stored in meta keys, but not considered "meta" for a coupon.
	 *
	 * @since 3.0.0
	 * @var array
	 */
	protected $internal_meta_keys = array(
		'discount_type',
		'coupon_amount',
		'expiry_date',
		'date_expires',
		'usage_count',
		'individual_use',
		'product_ids',
		'exclude_product_ids',
		'usage_limit',
		'usage_limit_per_user',
		'limit_usage_to_x_items',
		'free_shipping',
		'product_categories',
		'exclude_product_categories',
		'exclude_sale_items',
		'minimum_amount',
		'maximum_amount',
		'customer_email',
		'_used_by',
		'_used_by_email',
		'_edit_lock',
		'_edit_last',
	);

	/**
	 * The updated coupon properties.
	 *
	 * Accumulates the properties written by every save performed through this data
	 * store instance, with duplicates, and is never reset. It feeds the payload of
	 * the deprecated woocommerce_coupon_object_updated_props action and must not be
	 * removed while that action still fires. Use the woocommerce_coupon_updated_props
	 * action to learn what the current save changed.
	 *
	 * @since 4.1.0
	 * @deprecated 11.1.0 Use the woocommerce_coupon_updated_props action.
	 * @var array
	 */
	protected $updated_props = array();

	/**
	 * Method to create a new coupon in the database.
	 *
	 * @since 3.0.0
	 * @param WC_Coupon $coupon Coupon object.
	 */
	public function create( &$coupon ) {
		if ( ! $coupon->get_date_created( 'edit' ) ) {
			$coupon->set_date_created( time() );
		}

		/**
		 * Filters the post data used to create a coupon.
		 *
		 * Values are unslashed. They are slashed before being passed to wp_insert_post().
		 *
		 * @since 3.0.0
		 * @param array $data Post data for wp_insert_post().
		 */
		$post_data = apply_filters(
			'woocommerce_new_coupon_data',
			array(
				'post_type'     => 'shop_coupon',
				'post_status'   => $coupon->get_status( 'edit' ) ? $coupon->get_status( 'edit' ) : 'publish',
				'post_author'   => get_current_user_id(),
				'post_title'    => $coupon->get_code( 'edit' ),
				'post_content'  => '',
				'post_excerpt'  => $coupon->get_description( 'edit' ),
				'post_date'     => gmdate( 'Y-m-d H:i:s', $coupon->get_date_created()->getOffsetTimestamp() ),
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $coupon->get_date_created()->getTimestamp() ),
			)
		);

		$coupon_id = wp_insert_post( PostDataSlashing::slash( $post_data ), true );

		if ( $coupon_id ) {
			$coupon->set_id( $coupon_id );
			$this->update_post_meta( $coupon );
			$coupon->save_meta_data();
			$coupon->apply_changes();
			delete_transient( 'rest_api_coupons_type_count' );
			do_action( 'woocommerce_new_coupon', $coupon_id, $coupon );
		}
	}

	/**
	 * Method to read a coupon.
	 *
	 * @since 3.0.0
	 *
	 * @param WC_Coupon $coupon Coupon object.
	 *
	 * @throws Exception If invalid coupon.
	 */
	public function read( &$coupon ) {
		$coupon->set_defaults();

		$post_object = get_post( $coupon->get_id() );

		if ( ! $coupon->get_id() || ! $post_object || 'shop_coupon' !== $post_object->post_type ) {
			throw new Exception( __( 'Invalid coupon.', 'woocommerce' ) );
		}

		$coupon_id              = $coupon->get_id();
		$limit_usage_to_x_items = get_post_meta( $coupon_id, 'limit_usage_to_x_items', true );
		$coupon->set_props(
			array(
				'code'                        => $post_object->post_title,
				'description'                 => $post_object->post_excerpt,
				'status'                      => $post_object->post_status,
				'date_created'                => $this->string_to_timestamp( $post_object->post_date_gmt ),
				'date_modified'               => $this->string_to_timestamp( $post_object->post_modified_gmt ),
				'date_expires'                => metadata_exists( 'post', $coupon_id, 'date_expires' ) ? get_post_meta( $coupon_id, 'date_expires', true ) : get_post_meta( $coupon_id, 'expiry_date', true ), // @todo: Migrate expiry_date meta to date_expires in upgrade routine.
				'discount_type'               => get_post_meta( $coupon_id, 'discount_type', true ),
				'amount'                      => get_post_meta( $coupon_id, 'coupon_amount', true ),
				'usage_count'                 => get_post_meta( $coupon_id, 'usage_count', true ),
				'individual_use'              => 'yes' === get_post_meta( $coupon_id, 'individual_use', true ),
				'product_ids'                 => $this->get_coupon_meta_as_array( $coupon_id, 'product_ids' ),
				'excluded_product_ids'        => $this->get_coupon_meta_as_array( $coupon_id, 'exclude_product_ids' ),
				'usage_limit'                 => get_post_meta( $coupon_id, 'usage_limit', true ),
				'usage_limit_per_user'        => get_post_meta( $coupon_id, 'usage_limit_per_user', true ),
				'limit_usage_to_x_items'      => $limit_usage_to_x_items > 0 ? $limit_usage_to_x_items : null,
				'free_shipping'               => 'yes' === get_post_meta( $coupon_id, 'free_shipping', true ),
				'product_categories'          => array_filter( (array) get_post_meta( $coupon_id, 'product_categories', true ) ),
				'excluded_product_categories' => array_filter( (array) get_post_meta( $coupon_id, 'exclude_product_categories', true ) ),
				'exclude_sale_items'          => 'yes' === get_post_meta( $coupon_id, 'exclude_sale_items', true ),
				'minimum_amount'              => get_post_meta( $coupon_id, 'minimum_amount', true ),
				'maximum_amount'              => get_post_meta( $coupon_id, 'maximum_amount', true ),
				'email_restrictions'          => array_filter( (array) get_post_meta( $coupon_id, 'customer_email', true ) ),
			)
		);
		$coupon->read_meta_data();
		$coupon->set_object_read( true );
		do_action( 'woocommerce_coupon_loaded', $coupon );
	}

	/**
	 * Get a metadata value that is stored as either a string consisting of a comma-separated list of values
	 * or as a serialized array.
	 *
	 * WooCommerce always stores the coupon product ids as a comma-separated string, but it seems that
	 * some plugins mistakenly change these to an array.
	 *
	 * @param int    $coupon_id The coupon id.
	 * @param string $meta_key The meta key to get.
	 * @return array The metadata value as an array, with empty values removed.
	 */
	private function get_coupon_meta_as_array( $coupon_id, string $meta_key ) {
		$meta_value = get_post_meta( $coupon_id, $meta_key, true );
		return array_filter(
			is_array( $meta_value ) ? $meta_value : explode( ',', $meta_value )
		);
	}

	/**
	 * Updates a coupon in the database.
	 *
	 * @since 3.0.0
	 * @param WC_Coupon $coupon Coupon object.
	 */
	public function update( &$coupon ) {
		$coupon->save_meta_data();

		$changes = $coupon->get_changes();

		if ( array_intersect( array( 'code', 'description', 'date_created', 'date_modified', 'status' ), array_keys( $changes ) ) ) {
			$post_data = array(
				'post_title'        => $coupon->get_code( 'edit' ),
				'post_excerpt'      => $coupon->get_description( 'edit' ),
				'post_status'       => $coupon->get_status( 'edit' ),
				'post_modified'     => isset( $changes['date_modified'] ) ? gmdate( 'Y-m-d H:i:s', $coupon->get_date_modified( 'edit' )->getOffsetTimestamp() ) : current_time( 'mysql' ),
				'post_modified_gmt' => isset( $changes['date_modified'] ) ? gmdate( 'Y-m-d H:i:s', $coupon->get_date_modified( 'edit' )->getTimestamp() ) : current_time( 'mysql', 1 ),
			);

			if ( $coupon->get_date_created( 'edit' ) ) {
				$post_data['post_date']     = gmdate( 'Y-m-d H:i:s', $coupon->get_date_created( 'edit' )->getOffsetTimestamp() );
				$post_data['post_date_gmt'] = gmdate( 'Y-m-d H:i:s', $coupon->get_date_created( 'edit' )->getTimestamp() );
			}

			/**
			 * When updating this object, to prevent infinite loops, use $wpdb
			 * to update data, since wp_update_post spawns more calls to the
			 * save_post action.
			 *
			 * This ensures hooks are fired by either WP itself (admin screen save),
			 * or an update purely from CRUD.
			 */
			if ( doing_action( 'save_post' ) ) {
				$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, $post_data, array( 'ID' => $coupon->get_id() ) );
				clean_post_cache( $coupon->get_id() );
			} else {
				wp_update_post( PostDataSlashing::slash( array_merge( array( 'ID' => $coupon->get_id() ), $post_data ) ) );
			}
			$coupon->read_meta_data( true ); // Refresh internal meta data, in case things were hooked into `save_post` or another WP hook.
		}
		$this->update_post_meta( $coupon );
		$coupon->apply_changes();
		delete_transient( 'rest_api_coupons_type_count' );

		/*
		 * The `coupon_id_from_code` entry in the object cache must not exist when the coupon is not
		 * published, otherwise the coupon will remain available for use.
		 *
		 * This is not made redundant by CouponCodeLookupInvalidator's `transition_post_status`
		 * listener. The `doing_action( 'save_post' )` branch above writes the status with $wpdb
		 * directly, so that write fires no transition. Core already transitioned the post to the
		 * status it saved just before `save_post`, but the CRUD can write a different one here (a
		 * `save_post` callback setting the coupon to draft, say), and this covers the difference.
		 *
		 * The edit context is the code that was written to `post_title` above, and the one the
		 * hooks invalidate from. The view context would run it through the
		 * `woocommerce_coupon_get_code` filter and could point the delete at another key.
		 */
		if ( 'publish' !== $coupon->get_status() ) {
			wc_get_container()->get( CouponCodeLookupInvalidator::class )->invalidate( (string) $coupon->get_code( 'edit' ) );
		}

		do_action( 'woocommerce_update_coupon', $coupon->get_id(), $coupon );
	}

	/**
	 * Deletes a coupon from the database.
	 *
	 * @since 3.0.0
	 *
	 * @param WC_Coupon $coupon Coupon object.
	 * @param array     $args Array of args to pass to the delete method.
	 */
	public function delete( &$coupon, $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'force_delete' => false,
			)
		);

		$id = $coupon->get_id();

		if ( ! $id ) {
			return;
		}

		if ( $args['force_delete'] ) {
			wp_delete_post( $id );

			/*
			 * The `deleted_post` listener of CouponCodeLookupInvalidator covers this for the core
			 * data store, but it only invalidates published coupons, the only status that store
			 * caches. A custom data store that resolves further statuses caches those too and skips
			 * the read-time check, so this delete is what keeps its force deletes covered.
			 *
			 * The edit context is the code that was written to `post_title`, and the one the hooks
			 * invalidate from. The view context would run it through the
			 * `woocommerce_coupon_get_code` filter and could point the delete at another key.
			 */
			wc_get_container()->get( CouponCodeLookupInvalidator::class )->invalidate( (string) $coupon->get_code( 'edit' ) );

			$coupon->set_id( 0 );
			do_action( 'woocommerce_delete_coupon', $id );
		} else {
			wp_trash_post( $id );
			$coupon->set_status( 'trash' );
			do_action( 'woocommerce_trash_coupon', $id );
		}
	}

	/**
	 * Helper method that updates all the post meta for a coupon based on it's settings in the WC_Coupon class.
	 *
	 * @param WC_Coupon $coupon Coupon object.
	 * @since 3.0.0
	 */
	private function update_post_meta( &$coupon ) {
		$updated_props = array();

		$meta_key_to_props = array(
			'discount_type'              => 'discount_type',
			'coupon_amount'              => 'amount',
			'individual_use'             => 'individual_use',
			'product_ids'                => 'product_ids',
			'exclude_product_ids'        => 'excluded_product_ids',
			'usage_limit'                => 'usage_limit',
			'usage_limit_per_user'       => 'usage_limit_per_user',
			'limit_usage_to_x_items'     => 'limit_usage_to_x_items',
			'usage_count'                => 'usage_count',
			'date_expires'               => 'date_expires',
			'free_shipping'              => 'free_shipping',
			'product_categories'         => 'product_categories',
			'exclude_product_categories' => 'excluded_product_categories',
			'exclude_sale_items'         => 'exclude_sale_items',
			'minimum_amount'             => 'minimum_amount',
			'maximum_amount'             => 'maximum_amount',
			'customer_email'             => 'email_restrictions',
		);

		$props_to_update = $this->get_props_to_update( $coupon, $meta_key_to_props );
		foreach ( $props_to_update as $meta_key => $prop ) {
			$value = $coupon->{"get_$prop"}( 'edit' );
			$value = is_string( $value ) ? wp_slash( $value ) : $value;
			switch ( $prop ) {
				case 'individual_use':
				case 'free_shipping':
				case 'exclude_sale_items':
					$value = wc_bool_to_string( $value );
					break;
				case 'product_ids':
				case 'excluded_product_ids':
					$value = implode( ',', array_filter( array_map( 'intval', $value ) ) );
					break;
				case 'product_categories':
				case 'excluded_product_categories':
					$value = array_filter( array_map( 'intval', $value ) );
					break;
				case 'email_restrictions':
					$value = array_filter( array_map( 'sanitize_email', $value ) );
					break;
				case 'date_expires':
					$value = $value ? $value->getTimestamp() : null;
					break;
			}

			$updated = $this->update_or_delete_post_meta( $coupon, $meta_key, $value );

			if ( $updated ) {
				$this->updated_props[] = $prop;
				$updated_props[]       = $prop;
			}
		}

		if ( $this->update_used_by( $coupon ) ) {
			$this->updated_props[] = 'used_by';
			$updated_props[]       = 'used_by';
		}

		/**
		 * Fires after a coupon's properties have been updated, with its historical
		 * payload: the properties written by every save performed through this data
		 * store instance, accumulated with duplicates and never reset.
		 *
		 * @param WC_Coupon $coupon        Coupon object.
		 * @param string[]  $updated_props Properties updated by all saves through this data store instance, with duplicates.
		 *
		 * @since 3.0.0
		 * @deprecated 11.1.0 Use woocommerce_coupon_updated_props, which reports only the current save's properties.
		 */
		do_action_deprecated(
			'woocommerce_coupon_object_updated_props',
			array( $coupon, $this->updated_props ),
			'11.1.0',
			'woocommerce_coupon_updated_props'
		);

		/**
		 * Fires after a coupon's properties have been updated.
		 *
		 * @param WC_Coupon $coupon        Coupon object.
		 * @param string[]  $updated_props Properties updated by the current save.
		 *
		 * @since 11.1.0
		 */
		do_action( 'woocommerce_coupon_updated_props', $coupon, $updated_props );
	}

	/**
	 * Persist explicitly replaced usage records, keeping one meta row per use.
	 *
	 * @param WC_Coupon $coupon Coupon object.
	 * @return bool Whether any usage records changed.
	 * @throws WC_Data_Exception If a usage record cannot be written.
	 */
	private function update_used_by( $coupon ) {
		if ( $coupon->get_object_read() && ! array_key_exists( 'used_by', $coupon->get_changes() ) ) {
			return false;
		}

		try {
			$updated = DatabaseTransaction::run( fn() => $this->reconcile_used_by( $coupon ) );
			if ( is_wp_error( $updated ) ) {
				throw new WC_Data_Exception( 'coupon_usage_update_failed', $updated->get_error_message() );
			}
		} finally {
			// A database rollback does not restore metadata caches.
			$this->refresh_coupon_data( $coupon );
		}

		$coupon->read_used_by();

		return $updated;
	}

	/**
	 * Reconcile usage rows and email associations within the caller's transaction.
	 *
	 * @param WC_Coupon $coupon Coupon object.
	 * @return bool Whether any usage records changed.
	 * @throws WC_Data_Exception If a usage record or email association cannot be written.
	 */
	private function reconcile_used_by( $coupon ) {
		// Requested usage values, normalized for storage.
		$values = array_values( array_map( 'strtolower', array_map( 'strval', $coupon->get_used_by( 'edit' ) ) ) );
		// Stored usage rows, including their metadata IDs.
		$records = $this->get_used_by_records( $coupon->get_id() );
		// Stored values used to reconcile email records.
		$previous = array_column( $records, 'meta_value' );
		// Occurrences still needed after matching stored rows.
		$to_add = array_count_values( $values );
		// Metadata IDs of surplus rows to remove.
		$to_delete = array();

		foreach ( $records as $record ) {
			if ( ! empty( $to_add[ $record->meta_value ] ) ) {
				--$to_add[ $record->meta_value ];
			} else {
				$to_delete[] = $record->meta_id;
			}
		}

		if ( ! $to_delete && ! array_filter( $to_add ) ) {
			return false;
		}

		foreach ( $to_delete as $meta_id ) {
			if ( ! delete_metadata_by_mid( 'post', $meta_id ) ) {
				throw new WC_Data_Exception( 'coupon_usage_update_failed', esc_html__( 'Unable to remove coupon usage records.', 'woocommerce' ) );
			}
		}

		foreach ( $values as $value ) {
			if ( empty( $to_add[ $value ] ) ) {
				continue;
			}
			if ( ! add_post_meta( $coupon->get_id(), '_used_by', wp_slash( $value ) ) ) {
				throw new WC_Data_Exception( 'coupon_usage_update_failed', esc_html__( 'Unable to add a coupon usage record.', 'woocommerce' ) );
			}
			--$to_add[ $value ];
		}

		foreach ( array_unique( array_diff( $values, $previous ) ) as $value ) {
			if ( ! $this->add_used_by_emails( $coupon, $value ) ) {
				throw new WC_Data_Exception( 'coupon_usage_update_failed', esc_html__( 'Unable to add a coupon usage record.', 'woocommerce' ) );
			}
		}

		foreach ( array_unique( array_diff( $previous, $values ) ) as $value ) {
			if ( ! $this->maybe_remove_used_by_emails( $coupon, $value ) ) {
				throw new WC_Data_Exception( 'coupon_usage_update_failed', esc_html__( 'Unable to remove coupon usage records.', 'woocommerce' ) );
			}
		}

		return true;
	}

	/**
	 * Get usage records with their metadata IDs so duplicates can be removed individually.
	 *
	 * @param int $coupon_id Coupon ID.
	 * @return stdClass[] Usage records with meta_id and meta_value properties.
	 */
	private function get_used_by_records( $coupon_id ) {
		global $wpdb;

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_id, meta_value FROM $wpdb->postmeta WHERE post_id = %d AND meta_key = '_used_by' ORDER BY meta_id;",
				$coupon_id
			)
		);
	}

	/**
	 * Increase usage count for current coupon.
	 *
	 * @since 3.0.0
	 * @param WC_Coupon $coupon           Coupon object.
	 * @param string    $used_by          Either user ID or billing email.
	 * @param WC_Order  $order (Optional) If passed, clears the hold record associated with order.

	 * @return int New usage count.
	 */
	public function increase_usage_count( &$coupon, $used_by = '', $order = null ) {
		$coupon_held_key_for_user = '';
		if ( $order instanceof WC_Order ) {
			$coupon_held_key_for_user = $order->get_data_store()->get_coupon_held_keys_for_users( $order, $coupon->get_id() );
		}

		$new_count = $this->update_usage_count_meta( $coupon, 'increase' );

		if ( $used_by ) {
			$this->add_coupon_used_by( $coupon, $used_by, $coupon_held_key_for_user );
			$this->add_used_by_emails( $coupon, $used_by, $order );
			$coupon->read_used_by();
		}

		do_action( 'woocommerce_increase_coupon_usage_count', $coupon, $new_count, $used_by );

		return $new_count;
	}

	/**
	 * Helper function to add a `_used_by` record to track coupons used by the user.
	 *
	 * @param WC_Coupon $coupon           Coupon object.
	 * @param string    $used_by          Either user ID or billing email.
	 * @param string    $coupon_held_key (Optional) Update meta key to `_used_by` instead of adding a new record.
	 */
	private function add_coupon_used_by( $coupon, $used_by, $coupon_held_key ) {
		global $wpdb;
		if ( $coupon_held_key && '' !== $coupon_held_key ) {
			// Looks like we added a tentative record for this coupon getting used.
			// Lets change the tentative record to a permanent one.
			$result = $wpdb->query(
				$wpdb->prepare(
					"
					UPDATE $wpdb->postmeta SET meta_key = %s, meta_value = %s WHERE meta_key = %s LIMIT 1",
					'_used_by',
					$used_by,
					$coupon_held_key
				)
			);
			if ( ! $result ) {
				// If no rows were updated, then insert a `_used_by` row manually to maintain consistency.
				add_post_meta( $coupon->get_id(), '_used_by', strtolower( $used_by ) );
			}
		} else {
			add_post_meta( $coupon->get_id(), '_used_by', strtolower( $used_by ) );
		}

		$this->refresh_coupon_data( $coupon );
	}

	/**
	 * Record the emails behind a use counted under a user ID, as `<user id>:<email>` rows.
	 *
	 * A use by a logged in customer is stored as their user ID only. Recording the account email and the
	 * order's billing email at the time of the use lets per-user limits still find it after the customer
	 * edits either one.
	 *
	 * @param WC_Coupon     $coupon  Coupon object.
	 * @param string|int    $used_by User ID or billing email the use was counted under.
	 * @param WC_Order|null $order   Order the use belongs to, if known.
	 * @return bool Whether all email associations were saved successfully.
	 */
	private function add_used_by_emails( $coupon, $used_by, $order = null ) {
		$user_id = is_numeric( $used_by ) ? (int) $used_by : 0;
		if ( 0 >= $user_id || 0 >= $coupon->get_usage_limit_per_user() ) {
			return true;
		}

		$emails = array();
		$user   = get_userdata( $user_id );
		if ( $user ) {
			$emails[] = $user->user_email;
		}
		if ( $order instanceof WC_Order ) {
			$emails[] = $order->get_billing_email();
		}
		$emails = array_unique( array_filter( array_map( 'strtolower', array_map( 'sanitize_email', $emails ) ) ) );

		$existing = (array) get_post_meta( $coupon->get_id(), '_used_by_email', false );
		foreach ( $emails as $email ) {
			$value = $user_id . ':' . $email;
			if ( ! in_array( $value, $existing, true ) && ! add_post_meta( $coupon->get_id(), '_used_by_email', $value ) ) {
				return false;
			}
		}

		$this->refresh_coupon_data( $coupon );

		return true;
	}

	/**
	 * Remove the email records of a user once none of their uses remain on the coupon.
	 *
	 * @param WC_Coupon  $coupon  Coupon object.
	 * @param string|int $used_by User ID or billing email the use was counted under.
	 * @return bool Whether email associations were retained or removed successfully.
	 */
	private function maybe_remove_used_by_emails( $coupon, $used_by ) {
		global $wpdb;

		$user_id = is_numeric( $used_by ) ? (int) $used_by : 0;
		if ( 0 >= $user_id ) {
			return true;
		}

		$remaining_uses = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT( meta_id ) FROM $wpdb->postmeta WHERE post_id = %d AND meta_key = '_used_by' AND meta_value = %s;",
				$coupon->get_id(),
				(string) $user_id
			)
		);
		if ( null === $remaining_uses ) {
			return false;
		}
		if ( 0 < (int) $remaining_uses ) {
			return true;
		}

		$removed = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM $wpdb->postmeta WHERE post_id = %d AND meta_key = '_used_by_email' AND meta_value LIKE %s;",
				$coupon->get_id(),
				$wpdb->esc_like( $user_id . ':' ) . '%'
			)
		);
		$this->refresh_coupon_data( $coupon );

		return false !== $removed;
	}

	/**
	 * Add the user IDs whose recorded uses of the coupon were tied to any of the emails in a list of aliases.
	 *
	 * @since 11.4.0
	 * @param WC_Coupon $coupon  Coupon object.
	 * @param array     $aliases User IDs and emails.
	 * @return array The aliases plus any recorded user IDs, without duplicates.
	 */
	public function add_recorded_user_ids_to_aliases( $coupon, array $aliases ): array {
		global $wpdb;

		$emails = array_values(
			array_unique(
				array_filter(
					array_map(
						fn( $alias ) => strtolower( sanitize_email( (string) $alias ) ),
						array_filter( $aliases, fn( $alias ) => ! is_numeric( $alias ) )
					)
				)
			)
		);
		if ( ! $emails || ! $coupon->get_id() ) {
			return array_values( array_unique( array_filter( $aliases ) ) );
		}

		// LIKE instead of SUBSTRING_INDEX keeps this portable to the SQLite integration.
		$conditions = implode( ' OR ', array_fill( 0, count( $emails ), 'meta_value LIKE %s' ) );
		$patterns   = array_map( fn( $email ) => '%:' . $wpdb->esc_like( $email ), $emails );
		$records    = $wpdb->get_col(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The condition list is built from the count of emails.
				"SELECT meta_value FROM $wpdb->postmeta WHERE post_id = %d AND meta_key = '_used_by_email' AND ( $conditions );",
				array_merge( array( $coupon->get_id() ), $patterns )
			)
		);

		foreach ( $records as $record ) {
			list( $user_id, $email ) = array_pad( explode( ':', (string) $record, 2 ), 2, '' );
			if ( 0 < (int) $user_id && in_array( $email, $emails, true ) ) {
				$aliases[] = (int) $user_id;
			}
		}

		return array_values( array_unique( array_filter( $aliases ) ) );
	}

	/**
	 * Remove the email records of a person from all coupons.
	 *
	 * Removes records holding the email, and all records of the user ID when one is given.
	 *
	 * @since 11.4.0
	 * @param string $email   Email address.
	 * @param int    $user_id User ID, or 0 when the email has no account.
	 * @return int Number of records removed.
	 */
	public function remove_used_by_email_records( string $email, int $user_id = 0 ): int {
		global $wpdb;

		$email    = strtolower( sanitize_email( $email ) );
		$patterns = array();
		if ( $email ) {
			$patterns[] = '%:' . $wpdb->esc_like( $email );
		}
		if ( 0 < $user_id ) {
			$patterns[] = $wpdb->esc_like( $user_id . ':' ) . '%';
		}
		if ( ! $patterns ) {
			return 0;
		}

		$conditions = implode( ' OR ', array_fill( 0, count( $patterns ), 'meta_value LIKE %s' ) );
		$records    = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The condition list is built from the count of patterns.
				"SELECT meta_id, post_id, meta_value FROM $wpdb->postmeta WHERE meta_key = '_used_by_email' AND ( $conditions );",
				$patterns
			)
		);

		$removed = 0;
		foreach ( $records as $record ) {
			list( $record_user_id, $record_email ) = array_pad( explode( ':', (string) $record->meta_value, 2 ), 2, '' );
			$matches_user                          = 0 < $user_id && (int) $record_user_id === $user_id;
			$matches_email                         = $email && strtolower( $record_email ) === $email;
			if ( ( $matches_user || $matches_email ) && delete_metadata_by_mid( 'post', (int) $record->meta_id ) ) {
				wp_cache_delete( WC_Data::generate_meta_cache_key( (int) $record->post_id, 'coupons' ), 'coupons' );
				++$removed;
			}
		}

		return $removed;
	}

	/**
	 * Get the number of uses and current holds of a coupon by a list of user IDs and emails.
	 *
	 * Emails also match uses counted under a user ID when that use was recorded with the email.
	 *
	 * @since 11.4.0
	 * @param WC_Coupon $coupon  Coupon object.
	 * @param array     $aliases User IDs and emails.
	 * @return int
	 */
	public function get_usage_by_aliases( $coupon, array $aliases ): int {
		global $wpdb;

		$aliases = array_map( 'strval', $this->add_recorded_user_ids_to_aliases( $coupon, $aliases ) );
		if ( ! $aliases ) {
			return 0;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $aliases ), '%s' ) );
		$usage_count  = (int) $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The placeholder list is built from the count of aliases.
				"SELECT COUNT( meta_id ) FROM $wpdb->postmeta WHERE post_id = %d AND meta_key = '_used_by' AND meta_value IN ( $placeholders );",
				array_merge( array( $coupon->get_id() ), $aliases )
			)
		);

		return $usage_count + (int) $this->get_tentative_usages_for_user( $coupon->get_id(), $aliases );
	}

	/**
	 * Decrease usage count for current coupon.
	 *
	 * @since 3.0.0
	 * @param WC_Coupon $coupon Coupon object.
	 * @param string    $used_by Either user ID or billing email.
	 * @return int New usage count.
	 */
	public function decrease_usage_count( &$coupon, $used_by = '' ) {
		global $wpdb;
		$new_count = $this->update_usage_count_meta( $coupon, 'decrease' );
		if ( $used_by ) {
			/**
			 * We're doing this the long way because `delete_post_meta( $id, $key, $value )` deletes.
			 * all instances where the key and value match, and we only want to delete one.
			 */
			$meta_id = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT meta_id FROM $wpdb->postmeta WHERE meta_key = '_used_by' AND meta_value = %s AND post_id = %d LIMIT 1;",
					$used_by,
					$coupon->get_id()
				)
			);
			if ( $meta_id ) {
				delete_metadata_by_mid( 'post', $meta_id );
				$this->maybe_remove_used_by_emails( $coupon, $used_by );
				$coupon->read_used_by();
				$this->refresh_coupon_data( $coupon );
			}
		}

		do_action( 'woocommerce_decrease_coupon_usage_count', $coupon, $new_count, $used_by );

		return $new_count;
	}

	/**
	 * Increase or decrease the usage count for a coupon by 1.
	 *
	 * @since 3.0.0
	 * @param WC_Coupon $coupon Coupon object.
	 * @param string    $operation 'increase' or 'decrease'.
	 * @return int New usage count
	 */
	private function update_usage_count_meta( &$coupon, $operation = 'increase' ) {
		global $wpdb;
		$id       = $coupon->get_id();
		$operator = ( 'increase' === $operation ) ? '+' : '-';

		add_post_meta( $id, 'usage_count', $coupon->get_usage_count( 'edit' ), true );
		$wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"UPDATE $wpdb->postmeta SET meta_value = meta_value {$operator} 1 WHERE meta_key = 'usage_count' AND post_id = %d;",
				$id
			)
		);

		$this->refresh_coupon_data( $coupon );

		// Get the latest value direct from the DB, instead of possibly the WP meta cache.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM $wpdb->postmeta WHERE meta_key = 'usage_count' AND post_id = %d;", $id ) );
	}

	/**
	 * Returns tentative usage count for coupon.
	 *
	 * @param int $coupon_id Coupon ID.
	 *
	 * @return int Tentative usage count.
	 */
	public function get_tentative_usage_count( $coupon_id ) {
		global $wpdb;
		return $wpdb->get_var(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$this->get_tentative_usage_query( $coupon_id )
		);
	}

	/**
	 * Get the number of uses for a coupon by user ID.
	 *
	 * @since 3.0.0
	 * @param WC_Coupon $coupon Coupon object.
	 * @param int       $user_id User ID.
	 * @return int
	 */
	public function get_usage_by_user_id( &$coupon, $user_id ) {
		global $wpdb;
		$usage_count           = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT( meta_id ) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_used_by' AND meta_value = %s;",
				$coupon->get_id(),
				$user_id
			)
		);
		$tentative_usage_count = $this->get_tentative_usages_for_user( $coupon->get_id(), array( $user_id ) );
		return $tentative_usage_count + $usage_count;
	}

	/**
	 * Get the number of uses for a coupon by email address
	 *
	 * @since 3.6.4
	 * @param WC_Coupon $coupon Coupon object.
	 * @param string    $email Email address.
	 * @return int
	 */
	public function get_usage_by_email( &$coupon, $email ) {
		global $wpdb;
		$usage_count           = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT( meta_id ) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_used_by' AND meta_value = %s;",
				$coupon->get_id(),
				$email
			)
		);
		$tentative_usage_count = $this->get_tentative_usages_for_user( $coupon->get_id(), array( $email ) );
		return $tentative_usage_count + $usage_count;
	}

	/**
	 * Get tentative coupon usages for user.
	 *
	 * @param int   $coupon_id    Coupon ID.
	 * @param array $user_aliases Array of user aliases to check tentative usages for.
	 *
	 * @return string|null
	 */
	public function get_tentative_usages_for_user( $coupon_id, $user_aliases ) {
		global $wpdb;
		return $wpdb->get_var(
			$this->get_tentative_usage_query_for_user( $coupon_id, $user_aliases )
		); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated subquery is returned by a helper that prepares all values.
	}

	/**
	 * Get held time for resources before cancelling the order.
	 * It will use `woocommerce_coupon_hold_minutes` filter to get the value, defaulting to `woocommerce_hold_stock_minutes` option if set, with a 1-minute minimum if set to 0.
	 * Note that the filter `woocommerce_coupon_hold_minutes` only support minutes because it's getting used elsewhere as well, however this function returns in seconds.
	 *
	 * @return int
	 */
	private function get_tentative_held_time() {
		$default_hold_time_minutes = (int) get_option( 'woocommerce_hold_stock_minutes', 1 );

		if ( 0 >= $default_hold_time_minutes ) {
			// Held time is at least 1 minute if `woocommerce_hold_stock_minutes` is set to 0.
			$default_hold_time_minutes = 1;
		}

		/**
		 * Filter the tentative hold time in minutes for a coupon before it expires.
		 *
		 * @since 3.7.0
		 *
		 * @param int $default_hold_time_minutes The default hold time for coupons in minutes.
		 */
		return (int) apply_filters( 'woocommerce_coupon_hold_minutes', $default_hold_time_minutes ) * 60;
	}

	/**
	 * Check and records coupon usage tentatively for short period of time so that counts validation is correct. Returns early if there is no limit defined for the coupon.
	 *
	 * @param WC_Coupon $coupon Coupon object.
	 *
	 * @return bool|int|string|null Returns meta key if coupon was held, null if returned early.
	 */
	public function check_and_hold_coupon( $coupon ) {
		global $wpdb;

		$usage_limit = $coupon->get_usage_limit();

		if ( 0 >= $usage_limit ) {
			return null;
		}

		$held_time = $this->get_tentative_held_time();

		if ( 0 >= $held_time ) {
			return null;
		}

		// Make sure we have usage_count meta key for this coupon because it's required for `$query_for_usages`.
		// We are not directly modifying `$query_for_usages` to allow for `usage_count` not present only keep that query simple.
		if ( ! metadata_exists( 'post', $coupon->get_id(), 'usage_count' ) ) {
			$coupon->set_usage_count( $coupon->get_usage_count() ); // Use `get_usage_count` here to write default value, which may changed by a filter.
			$coupon->save();
		}

		$query_for_usages = $wpdb->prepare(
			"
			SELECT meta_value from $wpdb->postmeta
			WHERE {$wpdb->postmeta}.meta_key = 'usage_count'
			AND {$wpdb->postmeta}.post_id = %d
			LIMIT 1
			FOR UPDATE
			",
			$coupon->get_id()
		);

		$query_for_tentative_usages = $this->get_tentative_usage_query( $coupon->get_id() );
		$db_timestamp               = $wpdb->get_var( 'SELECT UNIX_TIMESTAMP() FROM ' . $wpdb->posts . ' LIMIT 1' );

		$coupon_usage_key = '_coupon_held_' . ( (int) $db_timestamp + $held_time ) . '_' . wp_generate_password( 6, false );

		$insert_statement = $wpdb->prepare(
			"
			INSERT INTO $wpdb->postmeta ( post_id, meta_key, meta_value )
			SELECT %d, %s, %s FROM $wpdb->posts
			WHERE ( $query_for_usages ) + ( $query_for_tentative_usages ) < %d
			LIMIT 1",
			$coupon->get_id(),
			$coupon_usage_key,
			'',
			$usage_limit
		); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The embedded subqueries and outer values are prepared before interpolation.

		/**
		 * In some cases, specifically when there is a combined index on post_id,meta_key, the insert statement above could end up in a deadlock.
		 * We will try to insert 3 times before giving up to recover from deadlock.
		 */
		for ( $count = 0; $count < 3; $count++ ) {
			$result = $wpdb->query( $insert_statement ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared before entering the deadlock-retry loop.
			if ( false !== $result ) {
				// Clear meta cache.
				$this->refresh_coupon_data( $coupon );
				break;
			}
		}

		return $result > 0 ? $coupon_usage_key : $result;
	}

	/**
	 * Generate query to calculate tentative usages for the coupon.
	 *
	 * @param int $coupon_id Coupon ID to get tentative usage query for.
	 *
	 * @return string Query for tentative usages.
	 */
	private function get_tentative_usage_query( $coupon_id ) {
		global $wpdb;
		return $wpdb->prepare(
			"
			SELECT COUNT(meta_id) FROM $wpdb->postmeta
			WHERE {$wpdb->postmeta}.meta_key like %s
			AND {$wpdb->postmeta}.meta_key > %s
			AND {$wpdb->postmeta}.post_id = %d
			FOR UPDATE
			",
			array(
				'_coupon_held_%',
				'_coupon_held_' . time(),
				$coupon_id,
			)
		);  // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The coupon ID and aliases are prepared; only the trusted postmeta table name is interpolated.
	}

	/**
	 * Check and records coupon usage tentatively for passed user aliases for short period of time so that counts validation is correct. Returns early if there is no limit per user for the coupon.
	 *
	 * @param WC_Coupon $coupon       Coupon object.
	 * @param array     $user_aliases Emails or Ids to check for user.
	 * @param string    $user_alias   Email/ID to use as `used_by` value.
	 *
	 * @return null|false|int
	 */
	public function check_and_hold_coupon_for_user( $coupon, $user_aliases, $user_alias ) {
		global $wpdb;
		$limit_per_user = $coupon->get_usage_limit_per_user();

		if ( 0 >= $limit_per_user ) {
			// This coupon do not have any restriction for usage per customer. No need to check further, lets bail.
			return null;
		}

		$held_time = $this->get_tentative_held_time();

		if ( 0 >= $held_time ) {
			// This coupon has held time set to zero. No need to check further, lets bail.
			return null;
		}

		$format = implode( "','", array_fill( 0, count( $user_aliases ), '%s' ) );

		$query_for_usages = $wpdb->prepare(
			"
				SELECT COUNT(*) FROM $wpdb->postmeta
				WHERE {$wpdb->postmeta}.meta_key = '_used_by'
				AND {$wpdb->postmeta}.meta_value IN ('$format')
				AND {$wpdb->postmeta}.post_id = %d
				FOR UPDATE
				",
			array_merge(
				$user_aliases,
				array( $coupon->get_id() )
			)
		); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The placeholder list is generated locally and all values are prepared.

		$query_for_tentative_usages = $this->get_tentative_usage_query_for_user( $coupon->get_id(), $user_aliases );
		$db_timestamp               = $wpdb->get_var( 'SELECT UNIX_TIMESTAMP() FROM ' . $wpdb->posts . ' LIMIT 1' );

		$coupon_used_by_meta_key = '_maybe_used_by_' . ( (int) $db_timestamp + $held_time ) . '_' . wp_generate_password( 6, false );
		$insert_statement        = $wpdb->prepare(
			"
			INSERT INTO $wpdb->postmeta ( post_id, meta_key, meta_value )
			SELECT %d, %s, %s FROM $wpdb->posts
			WHERE ( $query_for_usages ) + ( $query_for_tentative_usages ) < %d
			LIMIT 1",
			$coupon->get_id(),
			$coupon_used_by_meta_key,
			$user_alias,
			$limit_per_user
		); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The embedded subqueries and outer values are prepared before interpolation.

		// This query can potentially be deadlocked if a combined index on post_id and meta_key is present and there is
		// high concurrency, in which case DB will abort the query which has done less work to resolve deadlock.
		// We will try up to 3 times before giving up.
		for ( $count = 0; $count < 3; $count++ ) {
			$result = $wpdb->query( $insert_statement ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared before entering the deadlock-retry loop.
			if ( false !== $result ) {
				// Clear meta cache.
				$this->refresh_coupon_data( $coupon );
				break;
			}
		}

		return $result > 0 ? $coupon_used_by_meta_key : $result;
	}

	/**
	 * Generate query to calculate tentative usages for the coupon by the user.
	 *
	 * @param int   $coupon_id    Coupon ID.
	 * @param array $user_aliases List of user aliases to check for usages.
	 *
	 * @return string Tentative usages query.
	 */
	private function get_tentative_usage_query_for_user( $coupon_id, $user_aliases ) {
		global $wpdb;

		$format = implode( "','", array_fill( 0, count( $user_aliases ), '%s' ) );

		// Note that if you are debugging, `_maybe_used_by_%` will be converted to `_maybe_used_by_{...very long str...}` to very long string. This is expected, and is automatically corrected while running the insert query.
		return $wpdb->prepare(
			"
				SELECT COUNT( meta_id ) FROM $wpdb->postmeta
				WHERE {$wpdb->postmeta}.meta_key like %s
				AND {$wpdb->postmeta}.meta_key > %s
				AND {$wpdb->postmeta}.post_id = %d
				AND {$wpdb->postmeta}.meta_value IN ('$format')
				FOR UPDATE
				",
			array_merge(
				array(
					'_maybe_used_by_%',
					'_maybe_used_by_' . time(),
					$coupon_id,
				),
				$user_aliases
			)
		); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The placeholder list is generated locally and all values are prepared.
	}

	/**
	 * This function clears coupon data from the WP cache after certain operations which, for performance reasons,
	 * are done via SQL queries.
	 *
	 * @param \WC_Coupon $coupon The coupon object.
	 * @return void
	 */
	private function refresh_coupon_data( &$coupon ) {
		wp_cache_delete( $coupon->get_meta_cache_key(), 'coupons' );
		wp_cache_delete( $coupon->get_id(), 'post_meta' );
	}

	/**
	 * Return a coupon code for a specific ID.
	 *
	 * @since 3.0.0
	 * @param int $id Coupon ID.
	 * @return string Coupon Code
	 */
	public function get_code_by_id( $id ) {
		global $wpdb;
		return $wpdb->get_var(
			$wpdb->prepare(
				"SELECT post_title
				FROM $wpdb->posts
				WHERE ID = %d
				AND post_type = 'shop_coupon'
				AND post_status = 'publish'",
				$id
			)
		);
	}

	/**
	 * Return an array of IDs for for a specific coupon code.
	 * Can return multiple to check for existence.
	 *
	 * @since 3.0.0
	 * @param string $code Coupon code.
	 * @return array Array of IDs.
	 */
	public function get_ids_by_code( $code ) {
		global $wpdb;
		return $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM $wpdb->posts WHERE LOWER(post_title) = LOWER(%s) AND post_type = 'shop_coupon' AND post_status = 'publish' ORDER BY post_date DESC",
				wc_sanitize_coupon_code( $code )
			)
		);
	}
}
