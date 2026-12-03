<?php
/**
 * Mock WC_Order class for testing.
 *
 * @package automattic/woocommerce-analytics
 */

if ( ! class_exists( 'WC_Order' ) ) {
	/**
	 * Mock WC_Order class for testing.
	 */
	class WC_Order {
		/**
		 * Order ID.
		 *
		 * @var int
		 */
		private $id = 123;

		/**
		 * Order items.
		 *
		 * @var array
		 */
		private $items = array();

		/**
		 * Order coupons.
		 *
		 * @var array
		 */
		private $coupons = array();

		/**
		 * Order meta, by key.
		 *
		 * @var array
		 */
		private $meta = array();

		/**
		 * Number of save_meta_data() calls.
		 *
		 * @var int
		 */
		public $meta_saves = 0;

		/**
		 * For each save_meta_data() call, whether HPOS's save-after-meta-change filter returned false.
		 *
		 * @var bool[]
		 */
		public $meta_saves_skipping_order_save = array();

		/**
		 * Number of save() calls.
		 *
		 * @var int
		 */
		public $saves = 0;

		/**
		 * Exception that stops save(), for testing.
		 *
		 * @var \Exception|null
		 */
		public $save_error = null;

		/**
		 * Order type.
		 *
		 * @var string
		 */
		private $type = 'shop_order';

		/**
		 * Refunds.
		 *
		 * @var array
		 */
		private $refunds = array();

		/**
		 * Set the order type for testing, such as `shop_subscription`.
		 *
		 * @param string $type Order type.
		 */
		public function set_type( $type ) {
			$this->type = $type;
		}

		/**
		 * Get the order type.
		 *
		 * @return string
		 */
		public function get_type() {
			return $this->type;
		}

		/**
		 * Set refunds for testing.
		 *
		 * @param array $refunds Refunds.
		 */
		public function set_refunds( $refunds ) {
			$this->refunds = $refunds;
		}

		/**
		 * Get refunds.
		 *
		 * @return array
		 */
		public function get_refunds() {
			return $this->refunds;
		}

		/**
		 * Set order ID for testing.
		 *
		 * @param int $id Order ID.
		 */
		public function set_id( $id ) {
			$this->id = $id;
		}

		/**
		 * Get a meta value, filtered in view context as WC_Data::get_meta() does.
		 *
		 * @param string $key     Meta key.
		 * @param bool   $single  Unused; always single.
		 * @param string $context 'view' or 'edit'.
		 * @return mixed
		 */
		public function get_meta( $key, $single = true, $context = 'view' ) { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
			$value = $this->meta[ $key ] ?? '';

			return 'view' === $context ? apply_filters( 'woocommerce_order_get_' . $key, $value, $this ) : $value;
		}

		/**
		 * Whether a meta key is set.
		 *
		 * @param string $key Meta key.
		 * @return bool
		 */
		public function meta_exists( $key ) {
			return array_key_exists( $key, $this->meta );
		}

		/**
		 * Set a meta value.
		 *
		 * @param string $key   Meta key.
		 * @param mixed  $value Meta value.
		 */
		public function update_meta_data( $key, $value ) {
			$this->meta[ $key ] = $value;
		}

		/**
		 * Delete a meta value.
		 *
		 * @param string $key Meta key.
		 */
		public function delete_meta_data( $key ) {
			unset( $this->meta[ $key ] );
		}

		/**
		 * Count meta saves.
		 */
		public function save_meta_data() {
			++$this->meta_saves;
			$this->meta_saves_skipping_order_save[] = false === apply_filters( 'woocommerce_orders_table_datastore_should_save_after_meta_change', true );
		}

		/**
		 * Count full saves.
		 */
		public function save() {
			++$this->saves;
		}

		/**
		 * The exception set in `$save_error`, as WooCommerce keeps the one that stopped the last save().
		 *
		 * @return \Exception|null
		 */
		public function get_last_save_error() {
			return $this->save_error;
		}

		/**
		 * Get order ID.
		 *
		 * @return int
		 */
		public function get_id() {
			return $this->id;
		}

		/**
		 * Get payment method.
		 *
		 * @return string
		 */
		public function get_payment_method() {
			return 'stripe';
		}

		/**
		 * Get payment method title.
		 *
		 * @return string
		 */
		public function get_payment_method_title() {
			return 'Credit Card';
		}

		/**
		 * Get user.
		 *
		 * @return object|false
		 */
		public function get_user() {
			return false;
		}

		/**
		 * Get created via.
		 *
		 * @return string
		 */
		public function get_created_via() {
			return 'checkout';
		}

		/**
		 * Get items.
		 *
		 * @return array
		 */
		public function get_items() {
			return $this->items;
		}

		/**
		 * Set items for testing.
		 *
		 * @param array $items Items to set.
		 */
		public function set_items( $items ) {
			$this->items = $items;
		}

		/**
		 * Get customer ID.
		 *
		 * @return int
		 */
		public function get_customer_id() {
			return 0;
		}

		/**
		 * Get customer note.
		 *
		 * @return string
		 */
		public function get_customer_note() {
			return '';
		}

		/**
		 * Get shipping method.
		 *
		 * @return string
		 */
		public function get_shipping_method() {
			return '';
		}

		/**
		 * Get coupons.
		 *
		 * @return array
		 */
		public function get_coupons() {
			return $this->coupons;
		}

		/**
		 * Get order number.
		 *
		 * @return string
		 */
		public function get_order_number() {
			return '123';
		}

		/**
		 * Get subtotal.
		 *
		 * @return float
		 */
		public function get_subtotal() {
			return 100.00;
		}

		/**
		 * Get total.
		 *
		 * @return float
		 */
		public function get_total() {
			return 110.00;
		}

		/**
		 * Get discount total.
		 *
		 * @return float
		 */
		public function get_discount_total() {
			return 0.00;
		}

		/**
		 * Get total tax.
		 *
		 * @return float
		 */
		public function get_total_tax() {
			return 10.00;
		}

		/**
		 * Get shipping total.
		 *
		 * @return float
		 */
		public function get_shipping_total() {
			return 5.00;
		}
	}
}
