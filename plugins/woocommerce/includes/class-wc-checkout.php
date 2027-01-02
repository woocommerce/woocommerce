<?php
/**
 * Checkout functionality
 *
 * The WooCommerce checkout class handles the checkout process, collecting user data and processing the payment.
 *
 * @package WooCommerce\Classes
 * @version 3.4.0
 */

use Automattic\WooCommerce\Enums\OrderItemType;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Enums\ProductTaxStatus;
use Automattic\WooCommerce\Enums\ProductType;
use Automattic\WooCommerce\Internal\Checkout\PaymentRecovery;
use Automattic\WooCommerce\Internal\CostOfGoodsSold\CogsAwareTrait;
use Automattic\WooCommerce\Internal\ProductVariations\SelectedVariationName;
use Automattic\WooCommerce\Internal\Tax\EnteredLinePrice;
use Automattic\WooCommerce\Internal\Tax\TaxRateDataStore;
use Automattic\WooCommerce\StoreApi\Utilities\OrderController;
use Automattic\WooCommerce\Utilities\ShippingUtil;
use Automattic\WooCommerce\StoreApi\Utilities\CartController;
use Automattic\WooCommerce\StoreApi\Utilities\ValidationUtils;

defined( 'ABSPATH' ) || exit;

/**
 * Checkout class.
 */
class WC_Checkout {

	use CogsAwareTrait;

	/**
	 * Core checkout field types that hold a single string value, as rendered by woocommerce_form_field().
	 *
	 * @var string[]
	 */
	private const SINGLE_VALUE_FIELD_TYPES = array( 'country', 'state', 'textarea', 'text', 'password', 'datetime', 'datetime-local', 'date', 'month', 'time', 'week', 'number', 'email', 'url', 'tel', 'hidden', 'select', 'radio' );

	/**
	 * Checkout/order-level shipping fields that should not be persisted as generic meta.
	 *
	 * @var string[]
	 */
	private const SHIPPING_FIELDS_EXCLUDED_FROM_META = array(
		'shipping_method',
		'shipping_total',
		'shipping_tax',
	);

	/**
	 * Error code create_order() returns when the submit repeats one for an order that moved past payment.
	 *
	 * @var string
	 */
	private const ORDER_ALREADY_PLACED_ERROR = 'checkout-order-already-placed';

	/**
	 * Shipping address fields that checkout.js fills with the billing address while "Ship to a different address?" is
	 * unticked. WC_AJAX::update_order_review() stores them on the session customer.
	 *
	 * @var string[]
	 */
	private const SHIPPING_FIELDS_COPIED_FROM_BILLING = array( 'country', 'state', 'postcode', 'city', 'address_1', 'address_2' );

	/**
	 * The single instance of the class.
	 *
	 * @var WC_Checkout|null
	 */
	protected static $instance = null;

	/**
	 * Checkout fields are stored here.
	 *
	 * @var array|null
	 */
	protected $fields = null;

	/**
	 * Holds posted data for backwards compatibility.
	 *
	 * @var array
	 */
	protected $legacy_posted_data = array();

	/**
	 * Caches customer object.
	 *
	 * @see WC_Checkout::get_value()
	 *
	 * @var WC_Customer
	 */
	private $logged_in_customer = null;

	/**
	 * Caches the logged-in customer as saved to their account, without session changes.
	 *
	 * @see WC_Checkout::get_saved_customer_for_shipping_field()
	 *
	 * @var WC_Customer|null
	 */
	private $saved_customer = null;

	/**
	 * Order item types that set_data_from_cart() creates from the cart.
	 *
	 * @var string[]
	 */
	private const CART_ORDER_ITEM_TYPES = array(
		OrderItemType::LINE_ITEM,
		OrderItemType::FEE,
		OrderItemType::SHIPPING,
		OrderItemType::TAX,
		OrderItemType::COUPON,
	);

	/**
	 * Order meta that stores a hash of each cart section and a fingerprint of each item the cart created, so a resumed
	 * order can keep the items that haven't changed since checkout.
	 */
	private const CART_ORDER_ITEMS_SNAPSHOT_META_KEY = '_cart_order_items_snapshot';

	/**
	 * Item types that create_order() kept on a resumed order, so set_data_from_cart() doesn't add them again.
	 *
	 * @var string[]
	 */
	private $kept_order_item_types = array();

	/**
	 * Gets the main WC_Checkout Instance.
	 *
	 * @since 2.1
	 * @static
	 * @return WC_Checkout Main instance
	 */
	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();

			// Hook in actions once.
			add_action( 'woocommerce_checkout_billing', array( self::$instance, 'checkout_form_billing' ) );
			add_action( 'woocommerce_checkout_shipping', array( self::$instance, 'checkout_form_shipping' ) );

			/**
			 * Runs once when the WC_Checkout class is first instantiated.
			 *
			 * @since 3.0.0 or earlier
			 */
			do_action( 'woocommerce_checkout_init', self::$instance );
		}
		return self::$instance;
	}

	/**
	 * See if variable is set. Used to support legacy public variables which are no longer defined.
	 *
	 * @param string $key Key.
	 * @return bool
	 */
	public function __isset( $key ) {
		return in_array(
			$key,
			array(
				'enable_signup',
				'enable_guest_checkout',
				'must_create_account',
				'checkout_fields',
				'posted',
				'shipping_method',
				'payment_method',
				'customer_id',
				'shipping_methods',
			),
			true
		);
	}

	/**
	 * Sets the legacy public variables for backwards compatibility.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 */
	public function __set( $key, $value ) {
		switch ( $key ) {
			case 'enable_signup':
				$bool_value = wc_string_to_bool( $value );

				if ( $bool_value !== $this->is_registration_enabled() ) {
					remove_filter( 'woocommerce_checkout_registration_enabled', '__return_true', 0 );
					remove_filter( 'woocommerce_checkout_registration_enabled', '__return_false', 0 );
					add_filter( 'woocommerce_checkout_registration_enabled', $bool_value ? '__return_true' : '__return_false', 0 );
				}
				break;
			case 'enable_guest_checkout':
				$bool_value = wc_string_to_bool( $value );

				if ( $bool_value === $this->is_registration_required() ) {
					remove_filter( 'woocommerce_checkout_registration_required', '__return_true', 0 );
					remove_filter( 'woocommerce_checkout_registration_required', '__return_false', 0 );
					add_filter( 'woocommerce_checkout_registration_required', $bool_value ? '__return_false' : '__return_true', 0 );
				}
				break;
			case 'checkout_fields':
				$this->fields = $value;
				break;
			case 'shipping_methods':
				WC()->session->set( 'chosen_shipping_methods', $value );
				break;
			case 'posted':
				$this->legacy_posted_data = $value;
				break;
		}
	}

	/**
	 * Gets the legacy public variables for backwards compatibility.
	 *
	 * @param string $key Key.
	 * @return array|string
	 */
	public function __get( $key ) {
		if ( in_array( $key, array( 'posted', 'shipping_method', 'payment_method' ), true ) && empty( $this->legacy_posted_data ) ) {
			$this->legacy_posted_data = $this->get_posted_data();
		}

		switch ( $key ) {
			case 'enable_signup':
				return $this->is_registration_enabled();
			case 'enable_guest_checkout':
				return ! $this->is_registration_required();
			case 'must_create_account':
				return $this->is_registration_required() && ! is_user_logged_in();
			case 'checkout_fields':
				return $this->get_checkout_fields();
			case 'posted':
				wc_doing_it_wrong( 'WC_Checkout->posted', 'Use $_POST directly.', '3.0.0' );
				return $this->legacy_posted_data;
			case 'shipping_method':
				return $this->legacy_posted_data['shipping_method'];
			case 'payment_method':
				return $this->legacy_posted_data['payment_method'];
			case 'customer_id':
				/**
				 * Provides an opportunity to modify the customer ID associated with the current checkout process.
				 *
				 * @since 3.0.0 or earlier
				 *
				 * @param int The current user's ID (this may be 0 if no user is logged in).
				 */
				return apply_filters( 'woocommerce_checkout_customer_id', get_current_user_id() );
			case 'shipping_methods':
				return (array) WC()->session->get( 'chosen_shipping_methods' );
		}
	}

	/**
	 * Cloning is forbidden.
	 */
	public function __clone() {
		wc_doing_it_wrong( __FUNCTION__, 'Cloning is forbidden.', '2.1' );
	}

	/**
	 * Unserializing instances of this class is forbidden.
	 */
	public function __wakeup() {
		wc_doing_it_wrong( __FUNCTION__, 'Unserializing instances of this class is forbidden.', '2.1' );
	}

	/**
	 * Is registration required to checkout?
	 *
	 * @since  3.0.0
	 * @return boolean
	 */
	public function is_registration_required() {
		/**
		 * Controls if registration is required in order for checkout to be completed.
		 *
		 * @since 3.0.0
		 *
		 * @param bool $checkout_registration_required If customers must be registered to checkout.
		 */
		return apply_filters( 'woocommerce_checkout_registration_required', 'yes' !== get_option( 'woocommerce_enable_guest_checkout' ) );
	}

	/**
	 * Is registration enabled on the checkout page?
	 *
	 * @since  3.0.0
	 * @return boolean
	 */
	public function is_registration_enabled() {
		/**
		 * Determines if customer registration is enabled during checkout.
		 *
		 * @since 3.0.0
		 *
		 * @param bool $checkout_registration_enabled If checkout registration is enabled.
		 */
		return apply_filters( 'woocommerce_checkout_registration_enabled', 'yes' === get_option( 'woocommerce_enable_signup_and_login_from_checkout' ) );
	}

	/**
	 * Initialize the checkout fields.
	 */
	protected function initialize_checkout_fields() {
		// Fields are based on billing/shipping country. Grab those values but ensure they are valid for the store before using.
		$billing_country   = $this->get_value( 'billing_country' );
		$billing_country   = empty( $billing_country ) || ! is_string( $billing_country ) ? WC()->countries->get_base_country() : $billing_country;
		$allowed_countries = WC()->countries->get_allowed_countries();

		if ( ! array_key_exists( $billing_country, $allowed_countries ) ) {
			$billing_country = current( array_keys( $allowed_countries ) );
		}

		$shipping_country  = $this->get_value( 'shipping_country' );
		$shipping_country  = empty( $shipping_country ) || ! is_string( $shipping_country ) ? WC()->countries->get_base_country() : $shipping_country;
		$allowed_countries = WC()->countries->get_shipping_countries();

		if ( ! array_key_exists( $shipping_country, $allowed_countries ) ) {
			$shipping_country = current( array_keys( $allowed_countries ) );
		}

		$this->fields = array(
			'billing'  => WC()->countries->get_address_fields(
				$billing_country,
				'billing_'
			),
			'shipping' => WC()->countries->get_address_fields(
				$shipping_country,
				'shipping_'
			),
			'account'  => array(),
			'order'    => array(),
		);

		/**
		 * Controls whether the order notes field is added to the checkout.
		 *
		 * @since 2.1.0
		 *
		 * @param bool $enabled Whether the order notes field is enabled.
		 */
		if ( apply_filters( 'woocommerce_enable_order_notes_field', 'yes' === get_option( 'woocommerce_enable_order_comments', 'yes' ) ) ) {
			$this->fields['order']['order_comments'] = array(
				'type'        => 'textarea',
				'class'       => array( 'notes' ),
				'label'       => __( 'Order notes', 'woocommerce' ),
				'placeholder' => esc_attr__(
					'Notes about your order, e.g. special notes for delivery.',
					'woocommerce'
				),
			);
		}

		if ( 'no' === get_option( 'woocommerce_registration_generate_username' ) ) {
			$this->fields['account']['account_username'] = array(
				'type'         => 'text',
				'label'        => __( 'Account username', 'woocommerce' ),
				'required'     => true,
				'placeholder'  => esc_attr__( 'Username', 'woocommerce' ),
				'autocomplete' => 'username',
			);
		}

		if ( 'no' === get_option( 'woocommerce_registration_generate_password' ) ) {
			$this->fields['account']['account_password'] = array(
				'type'         => 'password',
				'label'        => __( 'Create account password', 'woocommerce' ),
				'required'     => true,
				'placeholder'  => esc_attr__( 'Password', 'woocommerce' ),
				'autocomplete' => 'new-password',
			);
		}

		/**
		 * Sets the fields used during checkout.
		 *
		 * @since 3.0.0 or earlier
		 *
		 * @param array[] $checkout_fields
		 */
		$this->fields = apply_filters( 'woocommerce_checkout_fields', $this->fields );

		foreach ( $this->fields as $field_type => $fields ) {
			// Sort each of the checkout field sections based on priority.
			uasort( $this->fields[ $field_type ], 'wc_checkout_fields_uasort_comparison' );

			// Add accessibility labels to fields that have placeholders.
			foreach ( $fields as $single_field_type => $field ) {
				if ( empty( $field['label'] ) && ! empty( $field['placeholder'] ) ) {
					$this->fields[ $field_type ][ $single_field_type ]['label']       = $field['placeholder'];
					$this->fields[ $field_type ][ $single_field_type ]['label_class'] = array( 'screen-reader-text' );
				}
			}
		}
	}

	/**
	 * Get an array of checkout fields.
	 *
	 * @param  string $fieldset to get.
	 * @return array
	 */
	public function get_checkout_fields( $fieldset = '' ) {
		if ( is_null( $this->fields ) ) {
			$this->initialize_checkout_fields();
		}

		// If a fieldset is specified, return only the fields for that fieldset, or array if the field set does not exist.
		if ( $fieldset ) {
			return $this->fields[ $fieldset ] ?? array();
		}

		return $this->fields;
	}

	/**
	 * When we process the checkout, lets ensure cart items are rechecked to prevent checkout.
	 */
	public function check_cart_items() {
		/**
		 * Provides an opportunity to check cart items before checkout. This generally occurs during checkout validation.
		 *
		 * @see WC_Checkout::validate_checkout()
		 * @since 3.0.0 or earlier
		 */
		do_action( 'woocommerce_check_cart_items' );
	}

	/**
	 * Output the billing form.
	 */
	public function checkout_form_billing() {
		wc_get_template( 'checkout/form-billing.php', array( 'checkout' => $this ) );
	}

	/**
	 * Output the shipping form.
	 */
	public function checkout_form_shipping() {
		wc_get_template( 'checkout/form-shipping.php', array( 'checkout' => $this ) );
	}

	/**
	 * Create an order. Error codes:
	 *      520 - Cannot insert order into the database.
	 *      521 - Cannot get order after creation.
	 *      522 - Cannot update order.
	 *      525 - Cannot create line item.
	 *      526 - Cannot create fee item.
	 *      527 - Cannot create shipping item.
	 *      528 - Cannot create tax item.
	 *      529 - Cannot create coupon item.
	 *
	 * @throws Exception When checkout validation fails.
	 * @param  array $data Posted data.
	 * @return int|WP_ERROR
	 */
	public function create_order( $data ) {
		/**
		 * Gives plugins an opportunity to create a new order themselves.
		 *
		 * @since 3.0.0 or earlier
		 *
		 * @param int|null    $order_id Can be set to an order ID to short-circuit the default order creation process.
		 * @param WC_Checkout $checkout Reference to the current WC_Checkout instance.
		 */
		$order_id = apply_filters( 'woocommerce_create_order', null, $this );
		if ( $order_id ) {
			return $order_id;
		}

		$order          = null;
		$is_order_saved = false;

		try {
			$order_id = absint( WC()->session->get( 'order_awaiting_payment' ) );
			if ( $order_id && ! OrderController::lock_order( $order_id ) ) {
				throw new Exception( esc_html( OrderController::get_order_lock_error_message() ) );
			}

			$cart_hash          = WC()->cart->get_cart_hash();
			$cart_hashes        = $this->get_cart_section_hashes();
			$available_gateways = WC()->payment_gateways->get_available_payment_gateways();
			$order              = $order_id ? wc_get_order( $order_id ) : null;

			// The gateway moved this order on but something died before the cart was
			// emptied, so this submit is a repeat: a new order would charge the shopper twice.
			$session_order = PaymentRecovery::get_session_order_moved_past_payment( $order_id );
			if ( $session_order ) {
				return new WP_Error(
					self::ORDER_ALREADY_PLACED_ERROR,
					__( 'This order has already been placed.', 'woocommerce' ),
					array( 'order_id' => $session_order->get_id() )
				);
			}

			/**
			 * If there is an order pending payment, we can resume it here so
			 * long as it has not changed. If the order has changed, i.e.
			 * different items or cost, create a new order. We use a hash to
			 * detect changes which is based on cart items + order total.
			 */
			if ( $order && $order->has_cart_hash( $cart_hash ) && $order->has_status( array( OrderStatus::PENDING, OrderStatus::FAILED ) ) ) {
				/**
				 * Indicates that we are resuming checkout for an existing order (which is pending payment, and which
				 * has not changed since it was added to the current shopping session).
				 *
				 * @since 3.0.0 or earlier
				 *
				 * @param int $order_id The ID of the order being resumed.
				 */
				do_action( 'woocommerce_resume_order', $order_id );

				/**
				 * Filters whether a resumed classic checkout order keeps the items that haven't changed, so their IDs
				 * stay the same. Orders with item creation or removal callbacks always rebuild their items for compatibility.
				 * Return false to rebuild items even when those hooks have no callbacks.
				 *
				 * @since 11.4.0
				 *
				 * @param bool              $keep_items Whether to keep unchanged items. Default true.
				 * @param WC_Abstract_Order $order      The resumed order.
				 */
				$keep_items = apply_filters( 'woocommerce_checkout_keep_order_items_on_resume', true, $order );

				if ( true === $keep_items && $order instanceof WC_Order && ! $this->has_order_item_callbacks() ) {
					// The rest of the items are added again from the cart later.
					$this->kept_order_item_types = $this->remove_changed_order_items( $order, $cart_hashes );
				} else {
					$order->remove_order_items();
				}
			} else {
				$order = new WC_Order();
			}

			$fields_prefix = array(
				'shipping' => true,
				'billing'  => true,
			);

			foreach ( $data as $key => $value ) {
				if ( is_callable( array( $order, "set_{$key}" ) ) ) {
					$order->{"set_{$key}"}( $value );
					// Store custom fields prefixed with either shipping_ or billing_. This is for backwards compatibility with 2.6.x.
				} elseif (
					isset( $fields_prefix[ current( explode( '_', $key ) ) ] )
					&& ! in_array( $key, self::SHIPPING_FIELDS_EXCLUDED_FROM_META, true )
				) {
					$order->update_meta_data( '_' . $key, $value );
				}
			}

			if ( isset( $data['billing_email'] ) ) {
				$order->hold_applied_coupons( $data['billing_email'] );
			}

			$order->set_created_via( 'checkout' );
			$order->set_cart_hash( $cart_hash );
			/**
			 * This action is documented in woocommerce/includes/class-wc-checkout.php
			 *
			 * @since 3.0.0 or earlier
			 */
			$order->set_customer_id( apply_filters( 'woocommerce_checkout_customer_id', get_current_user_id() ) );
			$order->set_currency( get_woocommerce_currency() );
			$order->set_prices_include_tax( wc_prices_include_tax() );
			$order->set_customer_ip_address( WC_Geolocation::get_ip_address() );
			$order->set_customer_user_agent( wc_get_user_agent() );
			$order->set_customer_note( isset( $data['order_comments'] ) ? $data['order_comments'] : '' );
			$order->set_payment_method( isset( $available_gateways[ $data['payment_method'] ] ) ? $available_gateways[ $data['payment_method'] ] : $data['payment_method'] );
			$this->set_data_from_cart( $order );

			if ( $order->has_cogs() && $this->cogs_is_enabled() ) {
				$order->calculate_cogs_total_value();
			}

			// Captured before woocommerce_checkout_create_order, so items extensions add or change there can be told apart.
			$cart_order_items = array_map(
				fn( WC_Order_Item $item ) => array( $item, $this->get_order_item_fingerprint( $item ) ),
				$order->get_items( self::CART_ORDER_ITEM_TYPES )
			);

			/**
			 * Action hook to adjust order before save.
			 *
			 * @since 3.0.0
			 */
			do_action( 'woocommerce_checkout_create_order', $order, $data );

			// Save the order.
			$order_id = $order->save();

			if ( null !== $order->get_last_save_error() ) {
				throw new Exception( esc_html__( 'Your order could not be saved. Please try again.', 'woocommerce' ) );
			}

			$is_order_saved = true;

			// This acquires the lock for a new order, or confirms ownership of a resumed order.
			if ( ! OrderController::lock_order( $order_id ) ) {
				throw new Exception( esc_html( OrderController::get_order_lock_error_message() ) );
			}

			// Defense-in-depth: if the cart still has items but the persisted order has none,
			// the save silently dropped every line item (e.g. a $wpdb->insert() returning false
			// in save_items()). Re-read the order from the data store so we check DB state, not
			// the in-memory copy that save_items() populated. Bail out so the caller can retry
			// rather than completing a paid-but-empty order.
			//
			// This is intentionally narrow: it catches the catastrophic "no items at all" case,
			// not partial item loss where some inserts succeed and some fail. Wider parity checks
			// would need to reconcile quantities across products, bundles, fees, shipping, etc.,
			// which is out of scope for the silent-failure guard.
			if ( WC()->cart->get_cart_contents_count() > 0 ) {
				$persisted_order = wc_get_order( $order_id );
				if ( ! $persisted_order || 0 === count( $persisted_order->get_items() ) ) {
					throw new Exception( __( 'Order items could not be saved. Please try again.', 'woocommerce' ) );
				}

				$order->update_meta_data( self::CART_ORDER_ITEMS_SNAPSHOT_META_KEY, $this->get_cart_order_items_snapshot( $persisted_order, $cart_order_items, $cart_hashes ) );
				$order->save_meta_data();
			}

			/**
			 * Action hook fired after an order is created used to add custom meta to the order.
			 *
			 * @since 3.0.0
			 */
			do_action( 'woocommerce_checkout_update_order_meta', $order_id, $data );

			/**
			 * Action hook fired after an order is created.
			 *
			 * @since 4.3.0
			 */
			do_action( 'woocommerce_checkout_order_created', $order );

			return $order_id;
		} catch ( Exception $e ) {
			if ( $order instanceof WC_Order ) {
				// Until it is saved, the order holds this attempt's changes, such as a resumed order's staged item removals.
				// Saving its meta would write them on HPOS, so release the coupon holds without saving the order.
				wc_release_coupons_for_order( $order, $is_order_saved );
				/**
				 * Action hook fired when an order is discarded due to Exception.
				 *
				 * @since 4.3.0
				 */
				do_action( 'woocommerce_checkout_order_exception', $order );
			}
			return new WP_Error( 'checkout-error', $e->getMessage() );
		} finally {
			// Reset on every path, including Errors, so a later set_data_from_cart() call adds every item type.
			$this->kept_order_item_types = array();
		}
	}

	/**
	 * Copy line items, tax, totals data from cart to order.
	 *
	 * @param WC_Order $order Order object.
	 *
	 * @throws Exception When unable to create order.
	 */
	public function set_data_from_cart( &$order ) {
		$order_vat_exempt = WC()->cart->get_customer()->get_is_vat_exempt() ? 'yes' : 'no';
		$order->add_meta_data( 'is_vat_exempt', $order_vat_exempt, true );
		$order->set_shipping_total( WC()->cart->get_shipping_total() );
		$order->set_discount_total( WC()->cart->get_discount_total() );
		$order->set_discount_tax( WC()->cart->get_discount_tax() );
		$order->set_cart_tax( WC()->cart->get_cart_contents_tax() + WC()->cart->get_fee_tax() );
		$order->set_shipping_tax( WC()->cart->get_shipping_tax() );
		$order->set_total( WC()->cart->get_total( 'edit' ) );
		if ( $this->should_add_order_items( OrderItemType::LINE_ITEM ) ) {
			$this->create_order_line_items( $order, WC()->cart );
		}
		if ( $this->should_add_order_items( OrderItemType::FEE ) ) {
			$this->create_order_fee_lines( $order, WC()->cart );
		}
		if ( $this->should_add_order_items( OrderItemType::SHIPPING ) ) {
			$this->create_order_shipping_lines( $order, WC()->session->get( 'chosen_shipping_methods' ), WC()->shipping()->get_packages() );
		}
		if ( $this->should_add_order_items( OrderItemType::TAX ) ) {
			$this->create_order_tax_lines( $order, WC()->cart );
		}
		if ( $this->should_add_order_items( OrderItemType::COUPON ) ) {
			$this->create_order_coupon_lines( $order, WC()->cart );
		}
	}

	/**
	 * Whether callbacks require the original item creation and removal hooks on a checkout retry.
	 *
	 * @return bool
	 */
	private function has_order_item_callbacks(): bool {
		global $wp_filter;

		$hooks = array(
			'woocommerce_checkout_create_order_line_item_object',
			'woocommerce_checkout_create_order_line_item',
			'woocommerce_checkout_create_order_fee_item',
			'woocommerce_checkout_create_order_shipping_item',
			'woocommerce_checkout_create_order_tax_item',
			'woocommerce_checkout_create_order_coupon_item',
			'woocommerce_remove_order_items',
			'woocommerce_removed_order_items',
		);
		foreach ( $hooks as $hook ) {
			if ( has_filter( $hook ) ) {
				return true;
			}
		}

		// Core always registers a forwarder; only its legacy listeners require a rebuild.
		foreach ( $wp_filter['woocommerce_new_order_item']->callbacks ?? array() as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$function = $callback['function'];
				$handler  = is_array( $function ) ? ( $function[0] ?? null ) : null;
				if (
					! $handler instanceof WC_Deprecated_Action_Hooks ||
					WC_Deprecated_Action_Hooks::class !== get_class( $handler ) ||
					'maybe_handle_deprecated_hook' !== ( $function[1] ?? null )
				) {
					return true;
				}

				foreach ( $handler->get_old_hooks( 'woocommerce_new_order_item' ) as $hook ) {
					if ( has_action( $hook ) ) {
						return true;
					}
				}
			}
		}

		return false;
	}

	/**
	 * Whether set_data_from_cart() should add items of a type, or keep the ones create_order() kept on a resumed order.
	 *
	 * @param string $item_type Order item type.
	 * @return bool
	 */
	private function should_add_order_items( string $item_type ): bool {
		return ! in_array( $item_type, $this->kept_order_item_types, true );
	}

	/**
	 * Hashes each cart section that creates an order item type, using the Store API's cart hashes for fees, taxes and
	 * coupons. Line items hash the cart's contents instead of the filterable cart hash, and shipping hashes the filtered
	 * rate values that create_order_shipping_lines() copies, so filters can't hide a change to either.
	 *
	 * @return array<string, string> Hashes keyed by order item type.
	 */
	private function get_cart_section_hashes(): array {
		$hashes         = ( new CartController() )->get_cart_hashes();
		$shipping_rates = array_map(
			fn( $rate ) => $rate instanceof WC_Shipping_Rate ? array( $rate->get_id(), $rate->get_label(), $rate->get_cost(), $rate->get_taxes(), $rate->get_meta_data() ) : $rate,
			(array) WC()->cart->get_shipping_methods()
		);

		return array(
			OrderItemType::LINE_ITEM => md5( (string) wp_json_encode( WC()->cart->get_cart_for_session() ) ),
			OrderItemType::FEE       => $hashes['fees'],
			OrderItemType::SHIPPING  => md5( (string) wp_json_encode( array( $shipping_rates, WC()->session->get( 'chosen_shipping_methods' ) ) ) ),
			OrderItemType::TAX       => $hashes['taxes'],
			OrderItemType::COUPON    => $hashes['coupons'],
		);
	}

	/**
	 * Builds the snapshot create_order() stores: the cart section hashes, and a fingerprint of each item the cart created,
	 * read back from the saved order. An item that wasn't saved, or that an extension changed in
	 * woocommerce_checkout_create_order, gets an empty fingerprint, so its type is rebuilt on resume.
	 *
	 * @param WC_Abstract_Order     $persisted_order  The order, read again after it was saved.
	 * @param array[]               $cart_order_items Each item set_data_from_cart() added or kept, with its fingerprint before the hook.
	 * @param array<string, string> $cart_hashes      Hashes from get_cart_section_hashes().
	 * @return array{hashes: array<string, string>, items: array<string, array<int, string>>}
	 */
	private function get_cart_order_items_snapshot( WC_Abstract_Order $persisted_order, array $cart_order_items, array $cart_hashes ): array {
		$persisted_items = $persisted_order->get_items( self::CART_ORDER_ITEM_TYPES );
		$items           = array();
		foreach ( $cart_order_items as list( $item, $fingerprint ) ) {
			$persisted_item = $persisted_items[ $item->get_id() ] ?? null;
			$is_unchanged   = $persisted_item && $fingerprint === $this->get_order_item_fingerprint( $item );

			$items[ $item->get_type() ][ $item->get_id() ] = $is_unchanged ? $this->get_order_item_fingerprint( $persisted_item ) : '';
		}

		return array(
			'hashes' => $cart_hashes,
			'items'  => $items,
		);
	}

	/**
	 * Hashes an item's stored amounts and properties. Names and meta are left out, so renaming an item or adding meta
	 * to it, as gateways do, doesn't count as a change.
	 *
	 * @param WC_Order_Item $item The order item.
	 * @return string
	 */
	private function get_order_item_fingerprint( WC_Order_Item $item ): string {
		// Include unsaved changes, so an item can be compared before and after it's saved.
		$data = array_replace_recursive( $item->get_data(), $item->get_changes() );
		unset( $data['id'], $data['order_id'], $data['name'], $data['meta_data'] );

		return md5( (string) wp_json_encode( $this->sort_keys_recursively( $data ) ) );
	}

	/**
	 * Sorts an array's keys at every level, since saving an item can reorder nested keys such as its taxes.
	 *
	 * @param array $data The array to sort.
	 * @return array
	 */
	private function sort_keys_recursively( array $data ): array {
		ksort( $data );
		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) ) {
				$data[ $key ] = $this->sort_keys_recursively( $value );
			}
		}

		return $data;
	}

	/**
	 * Removes the items of a resumed order that changed, and returns the item types it kept.
	 *
	 * A type is kept when its cart section hash matches the snapshot and every item the cart created is still there with
	 * the same fingerprint. Other items of a kept type, such as ones extensions add at checkout, are removed so they
	 * aren't duplicated.
	 *
	 * @param WC_Order              $order       The resumed order.
	 * @param array<string, string> $cart_hashes Hashes from get_cart_section_hashes().
	 * @return string[] The kept item types.
	 */
	private function remove_changed_order_items( WC_Order $order, array $cart_hashes ): array {
		global $wpdb;

		$snapshot = $order->get_meta( self::CART_ORDER_ITEMS_SNAPSHOT_META_KEY );
		if ( ! is_array( $snapshot ) || ! is_array( $snapshot['hashes'] ?? null ) || ! is_array( $snapshot['items'] ?? null ) ) {
			$order->remove_order_items();
			return array();
		}

		$kept_types = array();
		foreach ( self::CART_ORDER_ITEM_TYPES as $item_type ) {
			$cart_section_unchanged = ( $snapshot['hashes'][ $item_type ] ?? '' ) === $cart_hashes[ $item_type ];
			$order_items            = $cart_section_unchanged ? $order->get_items( $item_type ) : array();
			$snapshot_items         = (array) ( $snapshot['items'][ $item_type ] ?? array() );

			if ( ! $cart_section_unchanged || ! $this->order_items_match_snapshot( $order_items, $snapshot_items ) ) {
				$order->remove_order_items( $item_type );
				continue;
			}

			$kept_types[] = $item_type;
			foreach ( array_keys( array_diff_key( $order_items, $snapshot_items ) ) as $item_id ) {
				$order->remove_item( $item_id );
			}
		}

		// Read the types directly: get_items() only finds types registered with woocommerce_order_type_to_group, so it would miss some extension items.
		$persisted_types = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT order_item_type FROM {$wpdb->prefix}woocommerce_order_items WHERE order_id = %d",
				$order->get_id()
			)
		);
		foreach ( array_diff( $persisted_types, self::CART_ORDER_ITEM_TYPES ) as $item_type ) {
			$order->remove_order_items( $item_type );
		}

		return $kept_types;
	}

	/**
	 * Whether every item in the snapshot is still on the order with the same fingerprint.
	 *
	 * @param WC_Order_Item[]    $order_items    The order's items of one type, keyed by ID.
	 * @param array<int, string> $snapshot_items Fingerprints of the items the cart created, keyed by ID.
	 * @return bool
	 */
	private function order_items_match_snapshot( array $order_items, array $snapshot_items ): bool {
		foreach ( $snapshot_items as $item_id => $fingerprint ) {
			if ( ! isset( $order_items[ $item_id ] ) || (string) $fingerprint !== $this->get_order_item_fingerprint( $order_items[ $item_id ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Add line items to the order.
	 *
	 * @param WC_Order $order Order instance.
	 * @param WC_Cart  $cart  Cart instance.
	 */
	public function create_order_line_items( &$order, $cart ) {
		foreach ( $cart->get_cart() as $cart_item_key => $values ) {
			$variation = is_array( $values['variation'] ?? null ) ? $values['variation'] : array();

			/**
			 * Filter hook to get initial item object.
			 *
			 * @since 3.1.0
			 */
			$item                       = apply_filters( 'woocommerce_checkout_create_order_line_item_object', new WC_Order_Item_Product(), $cart_item_key, $values, $order );
			$product                    = $values['data'];
			$item->legacy_values        = $values; // @deprecated 4.4.0 For legacy actions.
			$item->legacy_cart_item_key = $cart_item_key; // @deprecated 4.4.0 For legacy actions.
			$item->set_props(
				array(
					'quantity'     => $values['quantity'],
					'variation'    => $variation,
					'subtotal'     => $values['line_subtotal'],
					'total'        => $values['line_total'],
					'subtotal_tax' => $values['line_subtotal_tax'],
					'total_tax'    => $values['line_tax'],
					'taxes'        => $values['line_tax_data'],
					// Order model compositions: set the order instance (early one, for `set_backorder_meta`).
					'order'        => $order,
				)
			);

			if ( $product ) {
				$item->set_props(
					array(
						'name'         => wc_get_container()->get( SelectedVariationName::class )->get_product_name( $product, $variation ),
						'tax_class'    => $product->get_tax_class(),
						'product_id'   => $product->is_type( ProductType::VARIATION ) ? $product->get_parent_id() : $product->get_id(),
						'variation_id' => $product->is_type( ProductType::VARIATION ) ? $product->get_id() : 0,
					)
				);
			}

			// Keep the cart's whole amounts and the price they were split from, so recalculating the order splits it again.
			if ( $item instanceof WC_Order_Item_Product ) {
				wc_get_container()->get( EnteredLinePrice::class )->record_cart_line( $item, $values, $product instanceof WC_Product ? $product : null );
			}

			$item->set_backorder_meta();

			/**
			 * Action hook to adjust item before save.
			 *
			 * @since 3.0.0
			 */
			do_action( 'woocommerce_checkout_create_order_line_item', $item, $cart_item_key, $values, $order );

			// Add item to order and save.
			$order->add_item( $item );
		}
	}

	/**
	 * Add fees to the order.
	 *
	 * @param WC_Order $order Order instance.
	 * @param WC_Cart  $cart  Cart instance.
	 */
	public function create_order_fee_lines( &$order, $cart ) {
		foreach ( $cart->get_fees() as $fee_key => $fee ) {
			$item                 = new WC_Order_Item_Fee();
			$item->legacy_fee     = $fee; // @deprecated 4.4.0 For legacy actions.
			$item->legacy_fee_key = $fee_key; // @deprecated 4.4.0 For legacy actions.
			$item->set_props(
				array(
					'name'       => $fee->name,
					'tax_class'  => $fee->taxable ? $fee->tax_class : '',
					'tax_status' => $fee->taxable ? ProductTaxStatus::TAXABLE : ProductTaxStatus::NONE,
					'amount'     => $fee->amount,
					'total'      => $fee->total,
					'total_tax'  => $fee->tax,
					'taxes'      => array(
						'total' => $fee->tax_data,
					),
				)
			);

			/**
			 * Action hook to adjust item before save.
			 *
			 * @since 3.0.0
			 */
			do_action( 'woocommerce_checkout_create_order_fee_item', $item, $fee_key, $fee, $order );

			// Add item to order and save.
			$order->add_item( $item );
		}
	}

	/**
	 * Add shipping lines to the order.
	 *
	 * @param WC_Order $order                   Order Instance.
	 * @param array    $chosen_shipping_methods Chosen shipping methods.
	 * @param array    $packages                Packages.
	 */
	public function create_order_shipping_lines( &$order, $chosen_shipping_methods, $packages ) {
		foreach ( $packages as $package_key => $package ) {
			if ( isset( $chosen_shipping_methods[ $package_key ], $package['rates'][ $chosen_shipping_methods[ $package_key ] ] ) ) {
				$shipping_rate            = $package['rates'][ $chosen_shipping_methods[ $package_key ] ];
				$item                     = new WC_Order_Item_Shipping();
				$item->legacy_package_key = $package_key; // @deprecated 4.4.0 For legacy actions.
				$item->set_props(
					array(
						'method_title' => $shipping_rate->label,
						'method_id'    => $shipping_rate->method_id,
						'instance_id'  => $shipping_rate->instance_id,
						'total'        => wc_format_decimal( $shipping_rate->cost ),
						'taxes'        => array(
							'total' => $shipping_rate->taxes,
						),
						'tax_status'   => $shipping_rate->tax_status,
					)
				);

				foreach ( $shipping_rate->get_meta_data() as $key => $value ) {
					$item->add_meta_data( $key, $value, true );
				}

				/**
				 * Action hook to adjust item before save.
				 *
				 * @since 3.0.0
				 */
				do_action( 'woocommerce_checkout_create_order_shipping_item', $item, $package_key, $package, $order );

				// Add item to order and save.
				$order->add_item( $item );
			}
		}
	}

	/**
	 * Add tax lines to the order.
	 *
	 * @param WC_Order $order Order instance.
	 * @param WC_Cart  $cart  Cart instance.
	 */
	public function create_order_tax_lines( &$order, $cart ) {
		$tax_rate_ids     = array_keys( $cart->get_cart_contents_taxes() + $cart->get_shipping_taxes() + $cart->get_fee_taxes() );
		$tax_rate_objects = wc_get_container()->get( TaxRateDataStore::class )->get_rate_objects_for_ids( $tax_rate_ids );

		foreach ( $tax_rate_ids as $tax_rate_id ) {
			/**
			 * Controls the zero rate tax ID.
			 *
			 * An order item tax will not be created for this ID (which by default is 'zero-rated').
			 *
			 * @since 3.0.0 or earlier
			 *
			 * @param string $tax_rate_id The ID of the zero rate tax.
			 */
			if ( $tax_rate_id && apply_filters( 'woocommerce_cart_remove_taxes_zero_rate_id', 'zero-rated' ) !== $tax_rate_id ) {
				$tax_rate_object_or_id = $tax_rate_objects[ $tax_rate_id ] ?? $tax_rate_id;
				$item                  = new WC_Order_Item_Tax();
				$item->set_props(
					array(
						'rate_id'            => $tax_rate_id,
						'tax_total'          => $cart->get_tax_amount( $tax_rate_id ),
						'shipping_tax_total' => $cart->get_shipping_tax_amount( $tax_rate_id ),
						'rate_code'          => WC_Tax::get_rate_code( $tax_rate_object_or_id ),
						'label'              => WC_Tax::get_rate_label( $tax_rate_object_or_id ),
						'compound'           => WC_Tax::is_compound( $tax_rate_object_or_id ),
						'rate_percent'       => WC_Tax::get_rate_percent_value( $tax_rate_object_or_id ),
					)
				);

				/**
				 * Action hook to adjust item before save.
				 *
				 * @since 3.0.0
				 */
				do_action( 'woocommerce_checkout_create_order_tax_item', $item, $tax_rate_id, $order );

				// Add item to order and save.
				$order->add_item( $item );
			}
		}
	}

	/**
	 * Add coupon lines to the order.
	 *
	 * @param WC_Order $order Order instance.
	 * @param WC_Cart  $cart  Cart instance.
	 */
	public function create_order_coupon_lines( &$order, $cart ) {
		foreach ( $cart->get_coupons() as $code => $coupon ) {
			$item = new WC_Order_Item_Coupon();
			$item->set_props(
				array(
					'code'         => $code,
					'discount'     => $cart->get_coupon_discount_amount( $code ),
					'discount_tax' => $cart->get_coupon_discount_tax_amount( $code ),
				)
			);

			$coupon_info = $coupon->get_short_info();
			$item->add_meta_data( 'coupon_info', $coupon_info );

			/**
			 * Action hook to adjust item before save.
			 *
			 * @since 3.0.0
			 */
			do_action( 'woocommerce_checkout_create_order_coupon_item', $item, $code, $coupon, $order );

			// Add item to order and save.
			$order->add_item( $item );
		}
	}

	/**
	 * See if a fieldset should be skipped.
	 *
	 * @since 3.0.0
	 * @param string $fieldset_key Fieldset key.
	 * @param array  $data         Posted data.
	 * @return bool
	 */
	protected function maybe_skip_fieldset( $fieldset_key, $data ) {
		if ( 'shipping' === $fieldset_key && ( ! $data['ship_to_different_address'] || ! WC()->cart->needs_shipping_address() ) ) {
			return true;
		}

		if ( 'account' === $fieldset_key && ( is_user_logged_in() || ( ! $this->is_registration_required() && empty( $data['createaccount'] ) ) ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Whether a shipping field has a billing field to mirror it when the shipping address is the billing address.
	 *
	 * When "ship to a different address" is off, shipping fields are copied from billing and skipped in
	 * validation, because the billing twin is already collected and validated. A shipping field with no
	 * billing twin (for example a custom shipping_email added after billing_email was removed) has nothing
	 * to mirror from, so its posted value is the only source and it still needs validating.
	 *
	 * @since 11.5.0
	 * @param string $key            Shipping field key, e.g. shipping_email.
	 * @param array  $billing_fields Billing checkout fields.
	 * @return bool
	 */
	private function shipping_field_has_billing_twin( $key, $billing_fields ) {
		return isset( $billing_fields[ 'billing_' . substr( $key, strlen( 'shipping_' ) ) ] );
	}

	/**
	 * Get posted data from the checkout form.
	 *
	 * @since  3.1.0
	 * @return array of data.
	 */
	public function get_posted_data() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$data = array(
			'terms'                              => (int) isset( $_POST['terms'] ),
			'terms-field'                        => (int) isset( $_POST['terms-field'] ),
			'createaccount'                      => (int) ( $this->is_registration_enabled() ? ! empty( $_POST['createaccount'] ) : false ),
			'payment_method'                     => isset( $_POST['payment_method'] ) && is_string( $_POST['payment_method'] ) ? wc_clean( wp_unslash( $_POST['payment_method'] ) ) : '',
			'shipping_method'                    => isset( $_POST['shipping_method'] ) ? wc_clean( wp_unslash( $_POST['shipping_method'] ) ) : '',
			'ship_to_different_address'          => ! empty( $_POST['ship_to_different_address'] ) && ! wc_ship_to_billing_address_only(),
			'woocommerce_checkout_update_totals' => isset( $_POST['woocommerce_checkout_update_totals'] ),
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$skipped        = array();
		$form_was_shown = isset( $_POST['woocommerce-process-checkout-nonce'] ); // phpcs:disable WordPress.Security.NonceVerification.Missing

		foreach ( $this->get_checkout_fields() as $fieldset_key => $fieldset ) {
			if ( $this->maybe_skip_fieldset( $fieldset_key, $data ) ) {
				$skipped[] = $fieldset_key;

				// The shipping address mirrors billing, so fields with a billing twin are copied
				// from billing below. A shipping field with no billing twin has nothing to mirror
				// from, so keep reading its posted value instead of dropping it.
				if ( 'shipping' === $fieldset_key && ( WC()->cart->needs_shipping_address() || wc_ship_to_billing_address_only() ) ) {
					$billing_fields = $this->get_checkout_fields( 'billing' );

					foreach ( $fieldset as $key => $field ) {
						if ( $this->shipping_field_has_billing_twin( $key, $billing_fields ) ) {
							unset( $fieldset[ $key ] );
						}
					}

					if ( empty( $fieldset ) ) {
						continue;
					}
				} else {
					continue;
				}
			}

			foreach ( $fieldset as $key => $field ) {
				$type = sanitize_title( isset( $field['type'] ) ? $field['type'] : 'text' );

				if ( isset( $_POST[ $key ] ) && '' !== $_POST[ $key ] ) { // phpcs:disable WordPress.Security.NonceVerification.Missing
					$value = wp_unslash( $_POST[ $key ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				} elseif ( isset( $field['default'] ) && 'checkbox' !== $type && ! $form_was_shown ) {
					$value = $field['default'];
				} else {
					$value = '';
				}

				// Core single-value fields can't take an array, so treat one as empty. Custom field types may take arrays.
				if ( is_array( $value ) && in_array( $type, self::SINGLE_VALUE_FIELD_TYPES, true ) ) {
					$value = '';
				}

				if ( '' !== $value ) {
					switch ( $type ) {
						case 'checkbox':
							$value = 1;
							break;
						case 'multiselect':
							$value = implode( ', ', wc_clean( $value ) );
							break;
						case 'textarea':
							$value = wc_sanitize_textarea( $value );
							break;
						case 'password':
							if ( $data['createaccount'] && 'account_password' === $key ) {
								$value = wp_slash( $value ); // Passwords are encrypted with slashes on account creation, so we need to slash here too.
							}
							break;
						default:
							$value = wc_clean( $value );
							break;
					}
				}

				$data[ $key ] = apply_filters( 'woocommerce_process_checkout_' . $type . '_field', apply_filters( 'woocommerce_process_checkout_field_' . $key, $value ) );
			}
		}

		if ( in_array( 'shipping', $skipped, true ) && ( WC()->cart->needs_shipping_address() || wc_ship_to_billing_address_only() ) ) {
			foreach ( $this->get_checkout_fields( 'shipping' ) as $key => $field ) {
				$billing_key = 'billing_' . substr( $key, 9 );

				if ( isset( $data[ $billing_key ] ) ) {
					$data[ $key ] = $data[ $billing_key ];
				} elseif ( ! isset( $data[ $key ] ) ) {
					$data[ $key ] = '';
				}
			}
		}

		// Totals are calculated from this data before validate_posted_data() runs, and shipping zones and tax rates
		// match on state codes, so convert state names (e.g. "Hawaii") to their codes here.
		$validation_utils = new ValidationUtils();

		foreach ( $this->get_checkout_fields() as $fieldset_key => $fieldset ) {
			foreach ( $fieldset as $key => $field ) {
				if ( empty( $data[ $key ] ) || ! is_string( $data[ $key ] ) || ! in_array( 'state', (array) ( $field['validate'] ?? array() ), true ) ) {
					continue;
				}

				$data[ $key ] = $validation_utils->format_state( $data[ $key ], $this->get_fieldset_country( $fieldset_key, $data ) );
			}
		}

		// BW compatibility.
		$this->legacy_posted_data = $data;

		return apply_filters( 'woocommerce_checkout_posted_data', $data );
	}

	/**
	 * Get the country to validate a fieldset's fields against.
	 *
	 * Uses the posted country when the fieldset has one. Only 'billing' and 'shipping' have a customer
	 * country to fall back on, and only once the customer object is set up, so every other fieldset,
	 * including those registered through the 'woocommerce_checkout_fields' filter, is validated without
	 * country specific rules instead of fataling on an undefined method.
	 *
	 * @param  string $fieldset_key Fieldset key.
	 * @param  array  $data         An array of posted data.
	 * @return string Country code, or an empty string when it can't be determined.
	 */
	private function get_fieldset_country( $fieldset_key, $data ) {
		if ( isset( $data[ $fieldset_key . '_country' ] ) ) {
			return $data[ $fieldset_key . '_country' ];
		}

		if ( ! WC()->customer instanceof WC_Customer ) {
			return '';
		}

		switch ( $fieldset_key ) {
			case 'shipping':
				return WC()->customer->get_shipping_country();
			case 'billing':
				return WC()->customer->get_billing_country();
			default:
				return '';
		}
	}

	/**
	 * Validates the posted checkout data based on field properties.
	 *
	 * @since  3.0.0
	 * @param  array    $data   An array of posted data.
	 * @param  WP_Error $errors Validation error.
	 */
	protected function validate_posted_data( &$data, &$errors ) {
		$billing_fields = $this->get_checkout_fields( 'billing' );

		foreach ( $this->get_checkout_fields() as $fieldset_key => $fieldset ) {
			$validate_fieldset = true;
			if ( $this->maybe_skip_fieldset( $fieldset_key, $data ) ) {
				$validate_fieldset = false;
			}

			foreach ( $fieldset as $key => $field ) {
				if ( ! isset( $data[ $key ] ) ) {
					continue;
				}
				$required    = ! empty( $field['required'] ) && true !== ( $field['hidden'] ?? false );
				$format      = array_filter( isset( $field['validate'] ) ? (array) $field['validate'] : array() );
				$field_label = isset( $field['label'] ) ? $field['label'] : '';

				// When the shipping address mirrors billing, fields with a billing twin are validated
				// as billing fields. A shipping field with no billing twin has nothing to mirror from,
				// so validate it on its own instead of skipping it with the rest of the fieldset.
				$validate_field = $validate_fieldset;
				if ( ! $validate_field && 'shipping' === $fieldset_key && ( WC()->cart->needs_shipping_address() || wc_ship_to_billing_address_only() ) ) {
					$validate_field = ! $this->shipping_field_has_billing_twin( $key, $billing_fields );
				}

				if ( $validate_field &&
					( isset( $field['type'] ) && 'country' === $field['type'] && '' !== $data[ $key ] ) &&
					! WC()->countries->country_exists( $data[ $key ] ) ) {
						/* translators: ISO 3166-1 alpha-2 country code */
						$errors->add( $key . '_validation', sprintf( __( "'%s' is not a valid country code.", 'woocommerce' ), $data[ $key ] ) );
				}

				switch ( $fieldset_key ) {
					case 'shipping':
						/* translators: %s: field name */
						$field_label = sprintf( _x( 'Shipping %s', 'checkout-validation', 'woocommerce' ), $field_label );
						break;
					case 'billing':
						/* translators: %s: field name */
						$field_label = sprintf( _x( 'Billing %s', 'checkout-validation', 'woocommerce' ), $field_label );
						break;
				}

				if ( in_array( 'postcode', $format, true ) ) {
					$country      = $this->get_fieldset_country( $fieldset_key, $data );
					$data[ $key ] = wc_format_postcode( $data[ $key ], $country );

					if ( $validate_field && '' !== $data[ $key ] && ! WC_Validation::is_postcode( $data[ $key ], $country ) ) {
						switch ( $country ) {
							case 'IE':
								/* translators: %1$s: field name, %2$s finder.eircode.ie URL */
								$postcode_validation_notice = sprintf( __( '%1$s is not valid. You can look up the correct Eircode <a target="_blank" href="%2$s">here</a>.', 'woocommerce' ), '<strong>' . esc_html( $field_label ) . '</strong>', 'https://finder.eircode.ie' );
								break;
							default:
								/* translators: %s: field name */
								$postcode_validation_notice = sprintf( __( '%s is not a valid postcode / ZIP.', 'woocommerce' ), '<strong>' . esc_html( $field_label ) . '</strong>' );
						}
						$errors->add( $key . '_validation', apply_filters( 'woocommerce_checkout_postcode_validation_notice', $postcode_validation_notice, $country, $data[ $key ] ), array( 'id' => $key ) );
					}
				}

				if ( in_array( 'phone', $format, true ) ) {
					$country = $this->get_fieldset_country( $fieldset_key, $data );
					// This is a safe sanitize to prevent copy-paste issues with invisible chars. Won't ensure validation.
					$data[ $key ] = wc_remove_non_displayable_chars( $data[ $key ] );

					if ( $validate_field && '' !== $data[ $key ] && ! WC_Validation::is_phone( $data[ $key ], $country ) ) {
						/* translators: %s: phone number */
						$errors->add( $key . '_validation', sprintf( __( '%s is not a valid phone number.', 'woocommerce' ), '<strong>' . esc_html( $field_label ) . '</strong>' ), array( 'id' => $key ) );
					}
				}

				if ( in_array( 'email', $format, true ) && '' !== $data[ $key ] ) {
					$email_is_valid = is_email( $data[ $key ] );
					$data[ $key ]   = sanitize_email( $data[ $key ] );

					if ( $validate_field && ! $email_is_valid ) {
						/* translators: %s: email address */
						$errors->add( $key . '_validation', sprintf( __( '%s is not a valid email address.', 'woocommerce' ), '<strong>' . esc_html( $field_label ) . '</strong>' ), array( 'id' => $key ) );
						continue;
					}
				}

				if ( '' !== $data[ $key ] && in_array( 'state', $format, true ) ) {
					$country      = $this->get_fieldset_country( $fieldset_key, $data );
					$valid_states = WC()->countries->get_states( $country );

					if ( ! empty( $valid_states ) && is_array( $valid_states ) && count( $valid_states ) > 0 ) {
						$valid_state_values = array_map( 'wc_strtoupper', array_flip( array_map( 'wc_strtoupper', $valid_states ) ) );
						$data[ $key ]       = wc_strtoupper( $data[ $key ] );

						if ( isset( $valid_state_values[ $data[ $key ] ] ) ) {
							// With this part we consider state value to be valid as well, convert it to the state key for the valid_states check below.
							$data[ $key ] = $valid_state_values[ $data[ $key ] ];
						}

						if ( $validate_field && ! in_array( $data[ $key ], $valid_state_values, true ) ) {
							/* translators: 1: state field 2: valid states */
							$errors->add( $key . '_validation', sprintf( __( '%1$s is not valid. Please enter one of the following: %2$s', 'woocommerce' ), '<strong>' . esc_html( $field_label ) . '</strong>', implode( ', ', $valid_states ) ), array( 'id' => $key ) );
						}
					}
				}

				if ( $validate_field && $required && '' === $data[ $key ] ) {
					/* translators: %s: field name */
					$errors->add( $key . '_required', apply_filters( 'woocommerce_checkout_required_field_notice', sprintf( __( '%s is a required field.', 'woocommerce' ), '<strong>' . esc_html( $field_label ) . '</strong>' ), $field_label, $key ), array( 'id' => $key ) );
				}
			}
		}
	}

	/**
	 * Validates that the checkout has enough info to proceed.
	 *
	 * @since  3.0.0
	 * @param  array    $data   An array of posted data.
	 * @param  WP_Error $errors Validation errors.
	 */
	protected function validate_checkout( &$data, &$errors ) {
		$this->validate_posted_data( $data, $errors );
		$this->check_cart_items();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( empty( $data['woocommerce_checkout_update_totals'] ) && empty( $data['terms'] ) && ! empty( $data['terms-field'] ) ) {
			$errors->add( 'terms', __( 'Please read and accept the terms and conditions to proceed with your order.', 'woocommerce' ), array( 'id' => 'terms' ) );
		}

		// With nothing to ship the billing country is the taxable address, so a value that isn't a country the
		// store sells to is refused here rather than skipped. A field filter can remove or re-type
		// billing_country, which is the case validate_posted_data() doesn't reach.
		$billing_country = $this->get_fieldset_country( 'billing', $data );

		if ( ! $errors->get_error_messages( 'billing_country_validation' ) && ! $errors->get_error_messages( 'billing_country_required' ) ) {
			if ( ! is_string( $billing_country ) || '' === $billing_country ) {
				// An empty value is copied onto the customer by update_session(), which leaves the order with no
				// taxable country, so it is refused even where the store made the field optional or hidden.
				$country_field = $this->get_checkout_fields( 'billing' )['billing_country'] ?? null;
				$can_be_edited = is_array( $country_field )
					&& true !== ( $country_field['hidden'] ?? false )
					&& 'hidden' !== ( $country_field['type'] ?? '' );

				// Only ask for the country where the form still has a field to enter it in.
				$message = $can_be_edited
					? __( 'Please enter a billing country.', 'woocommerce' )
					: __( 'This store cannot accept your order without a billing country.', 'woocommerce' );

				$errors->add( 'billing_country_validation', $message, array( 'id' => 'billing_country' ) );
			} elseif ( ! WC()->countries->country_exists( $billing_country ) ) {
				$errors->add(
					'billing_country_validation',
					/* translators: ISO 3166-1 alpha-2 country code */
					sprintf( __( "'%s' is not a valid country code.", 'woocommerce' ), $billing_country ),
					array( 'id' => 'billing_country' )
				);
			} elseif ( ! array_key_exists( $billing_country, (array) WC()->countries->get_allowed_countries() ) ) {
				$countries = WC()->countries->get_countries();
				$errors->add(
					'billing_country_not_allowed',
					sprintf(
						/* translators: %s: billing country name */
						__( 'Sorry, we do not allow orders from the provided country (%s)', 'woocommerce' ),
						$countries[ $billing_country ]
					),
					array( 'id' => 'billing_country' )
				);
			}
		}

		if ( WC()->cart->needs_shipping() ) {
			$shipping_country = isset( $data['shipping_country'] ) ? $data['shipping_country'] : WC()->customer->get_shipping_country();

			if ( empty( $shipping_country ) && ! $errors->get_error_data( 'billing_country_required' ) && ! $errors->get_error_data( 'billing_country_validation' ) ) {
				$errors->add( 'shipping', __( 'Please enter an address to continue.', 'woocommerce' ) );
			} elseif ( ! in_array( $shipping_country, array_keys( WC()->countries->get_shipping_countries() ), true ) ) {
				if ( WC()->countries->country_exists( $shipping_country ) ) {
					$countries             = WC()->countries->get_countries();
					$shipping_country_name = $countries[ $shipping_country ] ?? $shipping_country;
					$errors->add(
						'shipping',
						sprintf(
							/* translators: %1$s: shipping location prefix 'to' or 'to the', %2$s: shipping location country name */
							__( 'Unfortunately, <strong>we do not ship %1$s %2$s</strong>. Please enter an alternative shipping address.', 'woocommerce' ),
							WC()->countries->shipping_to_prefix( $shipping_country ),
							$shipping_country_name
						)
					);
				}
			} elseif ( $this->is_shipping_withheld_for_missing_address() ) {
				$errors->add( 'shipping', __( 'Please enter an address to continue.', 'woocommerce' ) );
			} else {
				$chosen_shipping_methods = WC()->session->get( 'chosen_shipping_methods' );

				foreach ( WC()->shipping()->get_packages() as $i => $package ) {
					if ( ! isset( $chosen_shipping_methods[ $i ], $package['rates'][ $chosen_shipping_methods[ $i ] ] ) ) {
						$errors->add( 'shipping', __( 'No shipping method has been selected. Please double check your address, or contact us if you need any help.', 'woocommerce' ) );
					}
				}
			}
		}

		if ( WC()->cart->needs_payment() ) {
			$available_gateways = WC()->payment_gateways->get_available_payment_gateways();

			if ( empty( $data['payment_method'] ) && ! empty( $available_gateways ) ) {
				$errors->add( 'payment', __( 'Please select a payment method.', 'woocommerce' ) );
			} elseif ( ! isset( $available_gateways[ $data['payment_method'] ] ) ) {
				$errors->add( 'payment', __( 'Invalid payment method.', 'woocommerce' ) );
			} else {
				$available_gateways[ $data['payment_method'] ]->validate_fields();
			}
		}

		do_action( 'woocommerce_after_checkout_validation', $data, $errors );
	}

	/**
	 * Check whether shipping was left out because "Hide shipping costs until an address is entered" found the address incomplete.
	 *
	 * Without this check an order could be saved with no shipping line, for example when a store removes billing
	 * address fields and the empty values are copied over the shipping address. Stores that turn off shipping
	 * calculation through the woocommerce_cart_ready_to_calc_shipping filter are left alone.
	 *
	 * @return bool
	 */
	private function is_shipping_withheld_for_missing_address(): bool {
		if ( 'yes' !== get_option( 'woocommerce_shipping_cost_requires_address' ) || WC()->cart->has_calculated_shipping() ) {
			return false;
		}

		/**
		 * This filter is documented in includes/class-wc-cart.php.
		 *
		 * @since 2.7.0
		 */
		return (bool) apply_filters( 'woocommerce_cart_ready_to_calc_shipping', true );
	}

	/**
	 * Set address field for customer.
	 *
	 * @since 3.0.7
	 * @param string $field String to update.
	 * @param string $key   Field key.
	 * @param array  $data  Array of data to get the value from.
	 */
	protected function set_customer_address_fields( $field, $key, $data ) {
		$billing_value  = null;
		$shipping_value = null;

		if ( isset( $data[ "billing_{$field}" ] ) && is_callable( array( WC()->customer, "set_billing_{$field}" ) ) ) {
			$billing_value  = $data[ "billing_{$field}" ];
			$shipping_value = $data[ "billing_{$field}" ];
		}

		if ( isset( $data[ "shipping_{$field}" ] ) && is_callable( array( WC()->customer, "set_shipping_{$field}" ) ) ) {
			$shipping_value = $data[ "shipping_{$field}" ];
		}

		if ( ! is_null( $billing_value ) && is_callable( array( WC()->customer, "set_billing_{$field}" ) ) ) {
			WC()->customer->{"set_billing_{$field}"}( $billing_value );
		}

		if ( ! is_null( $shipping_value ) && is_callable( array( WC()->customer, "set_shipping_{$field}" ) ) ) {
			WC()->customer->{"set_shipping_{$field}"}( $shipping_value );
		}
	}

	/**
	 * Update customer and session data from the posted checkout data.
	 *
	 * @since 3.0.0
	 * @param array $data Posted data.
	 */
	protected function update_session( $data ) {
		// Update both shipping and billing to the passed billing address first if set.
		$address_fields = array(
			'first_name',
			'last_name',
			'company',
			'email',
			'phone',
			'address_1',
			'address_2',
			'city',
			'postcode',
			'state',
			'country',
		);

		array_walk( $address_fields, array( $this, 'set_customer_address_fields' ), $data );
		WC()->customer->save();

		// Calculate the rates for the posted address, so the posted choices are checked against them.
		WC()->cart->calculate_shipping();

		// Update customer shipping and payment method to posted method.
		$chosen_shipping_methods = WC()->session->get( 'chosen_shipping_methods' );

		if ( is_array( $data['shipping_method'] ) ) {
			foreach ( $data['shipping_method'] as $i => $value ) {
				if ( ! is_string( $value ) || ! ShippingUtil::is_shipping_rate_listed( $i, $value ) ) {
					continue;
				}
				$chosen_shipping_methods[ $i ] = $value;
			}
		}

		WC()->session->set( 'chosen_shipping_methods', $chosen_shipping_methods );
		WC()->session->set( 'chosen_payment_method', $data['payment_method'] );

		// Update cart totals now we have customer address.
		WC()->cart->calculate_totals();
	}


	/**
	 * Process an order that does require payment.
	 *
	 * @since 3.0.0
	 * @throws Exception When another request owns the order lock.
	 * @param int    $order_id       Order ID.
	 * @param string $payment_method Payment method.
	 */
	protected function process_order_payment( $order_id, $payment_method ) {
		if ( ! OrderController::lock_order( absint( $order_id ), 0 ) ) {
			throw new Exception( esc_html( OrderController::get_order_lock_error_message() ) );
		}

		$available_gateways = WC()->payment_gateways->get_available_payment_gateways();

		if ( ! isset( $available_gateways[ $payment_method ] ) ) {
			return;
		}

		// Store Order ID in session, so it can be re-used after payment failure.
		WC()->session->set( 'order_awaiting_payment', $order_id );
		PaymentRecovery::remember_order_sent_to_gateway( (int) $order_id );

		// We save the session early because if the payment gateway hangs
		// the request will never finish, thus the session data will never be saved,
		// and this can lead to duplicate orders if the user submits the order again.
		WC()->session->save_data();

		// Process Payment.
		$result = $available_gateways[ $payment_method ]->process_payment( $order_id );

		// Redirect to success/confirmation/payment page.
		if ( isset( $result['result'] ) && 'success' === $result['result'] ) {
			$result['order_id'] = $order_id;

			$result = apply_filters( 'woocommerce_payment_successful_result', $result, $order_id );

			wc_log_order_step(
				'[Shortcode #6A] Order payment processed successfully',
				array(
					'order_id'       => $order_id,
					'payment_method' => $payment_method,
					'redirected'     => ! wp_doing_ajax() ? 'yes' : 'no',
				),
				true
			);

			if ( ! wp_doing_ajax() ) {
				// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
				wp_redirect( $result['redirect'] );
				exit;
			}

			// Using wp_send_json will gracefully handle any problem encoding data.
			wp_send_json( $result );
		}
	}

	/**
	 * Process an order that doesn't require payment.
	 *
	 * @since 3.0.0
	 * @throws Exception If another request owns the order lock, the order is missing, or a cancelled unpaid order would be marked paid.
	 * @param int $order_id Order ID.
	 */
	protected function process_order_without_payment( $order_id ) {
		if ( ! OrderController::lock_order( absint( $order_id ), 0 ) ) {
			throw new Exception( esc_html( OrderController::get_order_lock_error_message() ) );
		}

		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			throw new Exception( esc_html__( 'Unable to process this order. Please try again.', 'woocommerce' ) );
		}

		// Another request, an extension, or a stale cache read can move the order on before this runs. Never mark it paid without payment.
		$is_unpaid = 0 < $order->get_total() && ! $order->is_paid();

		if ( $is_unpaid && $order->has_status( OrderStatus::CANCELLED ) ) {
			throw new Exception( esc_html__( 'This order cannot be completed without payment. Please try again.', 'woocommerce' ) );
		}

		// An unpaid on-hold order is placed as it is, the same as an offline gateway would leave it.
		if ( ! ( $is_unpaid && $order->has_status( OrderStatus::ON_HOLD ) ) ) {
			$order->payment_complete();
		}

		wc_empty_cart();

		wc_log_order_step(
			'[Shortcode #6B] Order processed without payment',
			array(
				'order_object' => $order,
				'redirected'   => ! wp_doing_ajax() ? 'yes' : 'no',
			),
			true
		);

		if ( ! wp_doing_ajax() ) {
			wp_safe_redirect(
				apply_filters( 'woocommerce_checkout_no_payment_needed_redirect', $order->get_checkout_order_received_url(), $order )
			);
			exit;
		}

		wp_send_json(
			array(
				'result'   => 'success',
				'redirect' => apply_filters( 'woocommerce_checkout_no_payment_needed_redirect', $order->get_checkout_order_received_url(), $order ),
			)
		);
	}

	/**
	 * Answer a repeat submit for an order that already moved past payment.
	 *
	 * The shopper is sent to the order received page, where wc_clear_cart_after_payment()
	 * empties the cart the gateway left behind, instead of being charged for a second order.
	 *
	 * @since 11.4.0
	 * @param WC_Order $order The order the session was awaiting payment for.
	 */
	protected function send_repeat_submit_response( WC_Order $order ): void {
		PaymentRecovery::record_repeat_submit( $order );

		wc_log_order_step(
			'[Shortcode #6C] Repeat submit for an order that moved past payment, sending to the order received page',
			array(
				'order_object' => $order,
				'redirected'   => ! wp_doing_ajax() ? 'yes' : 'no',
			),
			true
		);

		$this->send_order_received_response( $order );
	}

	/**
	 * Record a failure raised after the gateway moved the order on and send the shopper to the order received page.
	 *
	 * Reporting a failure would send them back to place the order again, and every retry
	 * pays for another order. PaymentRecovery empties the cart rather than leaving it to the
	 * received page: after payment_complete() nothing in the session points at the order, so
	 * if the shopper never lands there, a submit from the still-open form would build a new one.
	 *
	 * @since 11.4.0
	 * @param WC_Order  $order The order, re-read after the failure.
	 * @param Throwable $error The failure raised after the gateway ran.
	 */
	protected function recover_order_that_moved_past_payment( WC_Order $order, Throwable $error ): void {
		PaymentRecovery::record_failure_after_payment( $order, $error, 'checkout' );

		wc_log_order_step(
			'[Shortcode #6D] Order moved past payment before a failure, sending to the order received page',
			array(
				'order_object' => $order,
				'error'        => get_class( $error ) . ': ' . $error->getMessage(),
				'redirected'   => ! wp_doing_ajax() ? 'yes' : 'no',
			),
			true
		);

		$this->send_order_received_response( $order );
	}

	/**
	 * End the request by sending the shopper to the order received page: a redirect for the form post, JSON for the checkout JS.
	 *
	 * @param WC_Order $order Order object.
	 */
	private function send_order_received_response( WC_Order $order ): void {
		if ( ! wp_doing_ajax() ) {
			wp_safe_redirect( $order->get_checkout_order_received_url() );
			exit;
		}

		wp_send_json(
			array(
				'result'   => 'success',
				'redirect' => $order->get_checkout_order_received_url(),
			)
		);
	}

	/**
	 * Create a new customer account if needed.
	 *
	 * @throws Exception When not able to create customer.
	 * @param array $data Posted data.
	 */
	protected function process_customer( $data ) {
		/**
		 * This action is documented in woocommerce/includes/class-wc-checkout.php
		 *
		 * @since 3.0.0 or earlier
		 */
		$customer_id = apply_filters( 'woocommerce_checkout_customer_id', get_current_user_id() );

		if ( ! is_user_logged_in() && ( $this->is_registration_required() || ! empty( $data['createaccount'] ) ) ) {
			$username    = ! empty( $data['account_username'] ) ? $data['account_username'] : '';
			$password    = ! empty( $data['account_password'] ) ? $data['account_password'] : '';
			$customer_id = wc_create_new_customer(
				$data['billing_email'],
				$username,
				$password,
				array(
					'first_name' => ! empty( $data['billing_first_name'] ) ? $data['billing_first_name'] : '',
					'last_name'  => ! empty( $data['billing_last_name'] ) ? $data['billing_last_name'] : '',
				)
			);

			if ( is_wp_error( $customer_id ) ) {
				if ( 'registration-error-email-exists' === $customer_id->get_error_code() ) {
					/**
					 * Filter the notice shown when a customer tries to register with an existing email address.
					 *
					 * @since 3.3.0
					 * @param string $message The notice.
					 * @param string $email   The email address.
					 */
					throw new Exception( apply_filters( 'woocommerce_registration_error_email_exists', __( 'An account is already registered with your email address. <a href="#" class="showlogin">Please log in.</a>', 'woocommerce' ), $data['billing_email'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				}
				throw new Exception( $customer_id->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}

			// Save the posted choices, because the login loads the session again from the database.
			if ( is_callable( array( WC()->session, 'save_data' ) ) ) {
				WC()->session->save_data();
			}

			wc_set_customer_auth_cookie( $customer_id );

			// As we are now logged in, checkout will need to refresh to show logged in data.
			WC()->session->set( 'reload_checkout', true );

			// Also, recalculate cart totals to reveal any role-based discounts that were unavailable before registering.
			WC()->cart->calculate_totals();
		}

		// On multisite, ensure user exists on current site, if not add them before allowing login.
		if ( $customer_id && is_multisite() && is_user_logged_in() && ! is_user_member_of_blog() ) {
			add_user_to_blog( get_current_blog_id(), $customer_id, 'customer' );
		}

		// Add customer info from other fields.
		if ( $customer_id && apply_filters( 'woocommerce_checkout_update_customer_data', true, $this ) ) {
			$customer = new WC_Customer( $customer_id );

			if ( ! empty( $data['billing_first_name'] ) && '' === $customer->get_first_name() ) {
				$customer->set_first_name( $data['billing_first_name'] );
			}

			if ( ! empty( $data['billing_last_name'] ) && '' === $customer->get_last_name() ) {
				$customer->set_last_name( $data['billing_last_name'] );
			}

			// If the display name is an email, update to the user's full name.
			if ( is_email( $customer->get_display_name() ) ) {
				$customer->set_display_name( $customer->get_first_name() . ' ' . $customer->get_last_name() );
			}

			foreach ( $data as $key => $value ) {
				// Use setters where available.
				if ( is_callable( array( $customer, "set_{$key}" ) ) ) {
					$customer->{"set_{$key}"}( $value );

					// Store custom fields prefixed with either shipping_ or billing_.
				} elseif (
					( 0 === stripos( $key, 'billing_' ) || 0 === stripos( $key, 'shipping_' ) )
					&& ! in_array( $key, self::SHIPPING_FIELDS_EXCLUDED_FROM_META, true )
				) {
					$customer->update_meta_data( $key, $value );
				}
			}

			/**
			 * Action hook to adjust customer before save.
			 *
			 * @since 3.0.0
			 */
			do_action( 'woocommerce_checkout_update_customer', $customer, $data );

			$customer->save();
		}

		do_action( 'woocommerce_checkout_update_user_meta', $customer_id, $data );
	}

	/**
	 * If checkout failed during an AJAX call, send failure response.
	 */
	protected function send_ajax_failure_response() {
		if ( wp_doing_ajax() ) {
			// Only print notices if not reloading the checkout, otherwise they're lost in the page reload.
			if ( ! isset( WC()->session->reload_checkout ) ) {
				$messages = wc_print_notices( true );
			}

			$response = array(
				'result'   => 'failure',
				'messages' => isset( $messages ) ? $messages : '',
				'refresh'  => isset( WC()->session->refresh_totals ),
				'reload'   => isset( WC()->session->reload_checkout ),
			);

			unset( WC()->session->refresh_totals, WC()->session->reload_checkout );

			wp_send_json( $response );
		}
	}

	/**
	 * Process the checkout after the confirm order button is pressed.
	 *
	 * @throws Exception When validation fails.
	 * @throws Throwable When a gateway fails before it moved the order on; only an Error escapes, as before, since an Exception is caught below.
	 */
	public function process_checkout() {
		try {
			$nonce_value    = wc_get_var( $_REQUEST['woocommerce-process-checkout-nonce'], wc_get_var( $_REQUEST['_wpnonce'], '' ) ); // phpcs:ignore
			$expiry_message = sprintf(
				/* translators: %s: shop cart url */
				__( 'Sorry, your session has expired. <a href="%s" class="wc-backward">Return to shop</a>', 'woocommerce' ),
				esc_url( wc_get_page_permalink( 'shop' ) )
			);

			if ( empty( $nonce_value ) || ! wp_verify_nonce( $nonce_value, 'woocommerce-process_checkout' ) ) {
				// If the cart is empty, the nonce check failed because of session expiry.
				if ( WC()->cart->is_empty() ) {
					throw new Exception( $expiry_message );
				}

				WC()->session->set( 'refresh_totals', true );
				throw new Exception( __( 'We were unable to process your order, please try again.', 'woocommerce' ) );
			}

			wc_maybe_define_constant( 'WOOCOMMERCE_CHECKOUT', true );
			wc_set_time_limit( 0 );

			do_action( 'woocommerce_before_checkout_process' );

			// Runs after the attempt hook, which extensions use to detect checkout requests, and before any processing or session work.
			if ( ! is_user_logged_in() && ! $this->is_registration_enabled() && $this->is_registration_required() ) {
				/**
				 * This filter is documented in the Store API checkout route.
				 *
				 * @since 9.4.3
				 */
				$message = apply_filters( 'woocommerce_checkout_must_be_logged_in_message', __( 'You must be logged in to checkout.', 'woocommerce' ) );
				throw new Exception( esc_html( is_string( $message ) ? $message : __( 'You must be logged in to checkout.', 'woocommerce' ) ) );
			}

			if ( WC()->cart->is_empty() ) {
				throw new Exception( $expiry_message );
			}

			wc_log_order_step( '[Shortcode #1] Place Order flow initiated', null, false, true );

			do_action( 'woocommerce_checkout_process' );

			$errors      = new WP_Error();
			$posted_data = $this->get_posted_data();

			try {
				// Update session for customer and totals.
				$this->update_session( $posted_data );
			} catch ( WC_Data_Exception $e ) {
				// Billing email will be validated later down in validate_posted_data. Skip it, throw other errors.
				if ( 'customer_invalid_billing_email' !== $e->getErrorCode() ) {
					throw new Exception( $e->getMessage(), $e->getCode(), $e->getPrevious() );
				}
			}

			wc_log_order_step( '[Shortcode #2] Session updated with checkout data and totals calculated' );

			// Answer a repeat submit before validation: the first order may have taken the last
			// units, and the stock check would then turn the shopper away from an order they placed.
			$session_order = PaymentRecovery::get_session_order_moved_past_payment( absint( WC()->session->get( 'order_awaiting_payment' ) ) );
			if ( $session_order ) {
				$this->send_repeat_submit_response( $session_order );
			}

			// Validate posted data and cart items before proceeding.
			$this->validate_checkout( $posted_data, $errors );

			if ( ! is_user_logged_in() && ! $this->is_registration_enabled() && $this->is_registration_required() ) {
				/**
				 * This filter is documented in the Store API checkout route.
				 *
				 * @since 9.4.3
				 */
				$message = apply_filters( 'woocommerce_checkout_must_be_logged_in_message', __( 'You must be logged in to checkout.', 'woocommerce' ) );
				$errors->add( 'registration_disabled', esc_html( is_string( $message ) ? $message : __( 'You must be logged in to checkout.', 'woocommerce' ) ) );
			}

			if ( empty( $errors->errors ) ) {
				wc_log_order_step( '[Shortcode #3] Checkout posted data validated', array( 'payment_method' => $posted_data['payment_method'] ) );
			}

			foreach ( $errors->errors as $code => $messages ) {
				$data = $errors->get_error_data( $code );
				foreach ( $messages as $message ) {
					wc_add_notice( $message, 'error', $data );
				}
			}

			if ( empty( $posted_data['woocommerce_checkout_update_totals'] ) && 0 === wc_notice_count( 'error' ) ) {
				$this->process_customer( $posted_data );
				$order_id = $this->create_order( $posted_data );
				$order    = wc_get_order( $order_id );

				if ( is_wp_error( $order_id ) && self::ORDER_ALREADY_PLACED_ERROR === $order_id->get_error_code() ) {
					$session_order = wc_get_order( $order_id->get_error_data()['order_id'] ?? 0 );

					if ( $session_order instanceof WC_Order ) {
						$this->send_repeat_submit_response( $session_order );
					}
				}

				if ( is_wp_error( $order_id ) ) {
					throw new Exception( $order_id->get_error_message() );
				}

				if ( ! $order ) {
					throw new Exception( __( 'Unable to create order.', 'woocommerce' ) );
				}

				wc_log_order_step(
					'[Shortcode #4] Validated/Created customer and created order object',
					array( 'order_object' => $order )
				);

				/**
				 * Fires after the checkout creates the order, but before payment is processed.
				 *
				 * Do not use this action for payment-completion logic or to call WC_Order::payment_complete().
				 * Use woocommerce_payment_complete or woocommerce_order_status_completed instead.
				 *
				 * @since 1.1.0
				 *
				 * @param int                      $order_id    Order ID.
				 * @param array                    $posted_data Posted checkout data.
				 * @param WC_Order|WC_Order_Refund $order       Order object.
				 */
				do_action( 'woocommerce_checkout_order_processed', $order_id, $posted_data, $order );

				wc_log_order_step(
					'[Shortcode #5] woocommerce_checkout_order_processed hook ran successfully',
					array( 'order_object' => $order )
				);

				/**
				 * Note that woocommerce_cart_needs_payment is only used in
				 * WC_Checkout::process_checkout() to keep backwards compatibility.
				 * Use woocommerce_order_needs_payment instead.
				 *
				 * Note that at this point you can't rely on the Cart Object anymore,
				 * since it could be empty see:
				 * https://github.com/woocommerce/woocommerce/issues/24631
				 */

				if ( apply_filters( 'woocommerce_cart_needs_payment', $order->needs_payment(), WC()->cart ) ) {
					try {
						$this->process_order_payment( $order_id, $posted_data['payment_method'] );
					} catch ( Throwable $e ) {
						// The gateway may have moved the order on already, say when a post-payment
						// integration throws inside the status transition. Re-read it: the gateway
						// changed the status on its own instance, so $order is stale.
						$refreshed_order = wc_get_order( $order_id );

						if ( ! $refreshed_order instanceof WC_Order || ! PaymentRecovery::order_moved_past_payment( $refreshed_order ) ) {
							throw $e;
						}

						$this->recover_order_that_moved_past_payment( $refreshed_order, $e );
					}
				} else {
					// No gateway runs, but payment_complete() still runs the status change a plugin can die in.
					PaymentRecovery::remember_order_sent_to_gateway( (int) $order_id );
					$this->process_order_without_payment( $order_id );
				}
			}
		} catch ( Exception $e ) {
			// Step logs the exception. If nothing abnormal occurred during the process_checkout flow, the log is removed.
			wc_log_order_step( '[Shortcode #EXPECTEDFAIL] ' . $e->getMessage(), array( 'error_code' => $e->getCode() ), true );
			wc_add_notice( $e->getMessage(), 'error' );
		}
		$this->send_ajax_failure_response();
	}

	/**
	 * Get a posted address field after sanitization and validation.
	 *
	 * @param string $key  Field key.
	 * @param string $type Type of address; 'billing' or 'shipping'.
	 * @return string
	 */
	public function get_posted_address_data( $key, $type = 'billing' ) {
		if ( 'billing' === $type || false === $this->legacy_posted_data['ship_to_different_address'] ) {
			$return = isset( $this->legacy_posted_data[ 'billing_' . $key ] ) ? $this->legacy_posted_data[ 'billing_' . $key ] : '';
		} else {
			$return = isset( $this->legacy_posted_data[ 'shipping_' . $key ] ) ? $this->legacy_posted_data[ 'shipping_' . $key ] : '';
		}
		return $return;
	}

	/**
	 * Whether a checkout field holds a single value, judged by its type in the already loaded checkout fields.
	 *
	 * @param string $key Field key, e.g. order_comments.
	 * @return bool False when the field is unknown or its fields are not loaded yet.
	 */
	private function is_single_value_field( string $key ): bool {
		if ( ! is_array( $this->fields ) ) {
			return false;
		}

		foreach ( $this->fields as $fieldset ) {
			if ( is_array( $fieldset ) && isset( $fieldset[ $key ] ) ) {
				$type = sanitize_title( $fieldset[ $key ]['type'] ?? 'text' );
				return in_array( $type, self::SINGLE_VALUE_FIELD_TYPES, true );
			}
		}

		return false;
	}

	/**
	 * Gets the value either from POST, or from the customer object. Sets the default values in checkout fields.
	 *
	 * @param string $input Name of the input we want to grab data for. e.g. billing_country.
	 * @return string The default value.
	 */
	public function get_value( $input ) {
		// If the form was posted, get the posted value. This will only tend to happen when JavaScript is disabled client side.
		if ( ! empty( $_POST[ $input ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$value = wc_clean( wp_unslash( $_POST[ $input ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

			// The form is printed again after a failed non-AJAX submission, and single-value fields can't print an array.
			return is_array( $value ) && $this->is_single_value_field( $input ) ? '' : $value;
		}

		// Allow 3rd parties to short circuit the logic and return their own default value.
		$value = apply_filters( 'woocommerce_checkout_get_value', null, $input );

		if ( ! is_null( $value ) ) {
			return $value;
		}

		$customer_object = false;

		if ( is_user_logged_in() ) {
			// Load customer object, but keep it cached to avoid reloading it multiple times.
			if ( is_null( $this->logged_in_customer ) ) {
				// Read through the session, so changes made earlier in the session and defaults such as the billing email prefill the form.
				$this->logged_in_customer = new WC_Customer( get_current_user_id(), true );
			}
			$customer_object = $this->get_saved_customer_for_shipping_field( $input ) ?? $this->logged_in_customer;
		}

		if ( ! $customer_object ) {
			$customer_object = WC()->customer;
		}

		if ( is_callable( array( $customer_object, "get_$input" ) ) ) {
			$value = $customer_object->{"get_$input"}();
		} elseif ( is_callable( array( $customer_object, 'meta_exists' ) ) && $customer_object->meta_exists( $input ) ) {
			$value = $customer_object->get_meta( $input, true );
		}

		if ( '' === $value ) {
			$value = null;
		}

		return apply_filters( 'default_checkout_' . $input, $value, $input );
	}

	/**
	 * Get the saved customer to prefill a shipping field from, when the session's shipping address is the billing copy.
	 *
	 * Prefilling from that copy would hide the shipping address saved to the account. Once the copy is detected, every
	 * shipping field comes from the saved record, so the name and address shown belong together. A session address that
	 * differs from billing still wins; one the customer typed to match billing looks the same as the copy.
	 *
	 * @param string $input Name of the input we want to grab data for, e.g. shipping_city.
	 * @return WC_Customer|null The customer as saved to their account, or null to read the session.
	 */
	private function get_saved_customer_for_shipping_field( $input ): ?WC_Customer {
		if ( 0 !== strpos( $input, 'shipping_' ) ) {
			return null;
		}

		foreach ( self::SHIPPING_FIELDS_COPIED_FROM_BILLING as $field ) {
			if ( $this->logged_in_customer->{"get_shipping_$field"}( 'edit' ) !== $this->logged_in_customer->{"get_billing_$field"}( 'edit' ) ) {
				return null;
			}
		}

		if ( is_null( $this->saved_customer ) ) {
			$this->saved_customer = new WC_Customer( get_current_user_id() );
		}

		// A record without a country is not an address the customer can ship to, e.g. one holding only a name.
		return '' !== $this->saved_customer->get_shipping_country( 'edit' ) ? $this->saved_customer : null;
	}
}
