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
		 * Hash of the cart the order was made from.
		 *
		 * @var string
		 */
		private $cart_hash = '';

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
		 * Whether set_date_modified() was called. Before WooCommerce 11.4, saving that change rewrites the whole post.
		 *
		 * @var bool
		 */
		public $date_modified_set = false;

		/**
		 * Set the modified date.
		 *
		 * @param int $timestamp Timestamp.
		 */
		public function set_date_modified( $timestamp ) { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
			$this->date_modified_set = true;
		}

		/**
		 * Count full saves and fire the after-save hook, as WC_Order::save() does.
		 */
		public function save() {
			++$this->saves;
			do_action( 'woocommerce_after_order_object_save', $this, null );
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
		 * Get the hash of the cart the order was made from.
		 *
		 * @return string
		 */
		public function get_cart_hash() {
			return $this->cart_hash;
		}

		/**
		 * Set the hash of the cart the order was made from.
		 *
		 * @param string $cart_hash Cart hash.
		 */
		public function set_cart_hash( $cart_hash ) {
			$this->cart_hash = $cart_hash;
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
