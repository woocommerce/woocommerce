<?php
/**
 * Flat Rate Shipping Method.
 *
 * @version 2.6.0
 * @package WooCommerce\Classes\Shipping
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Enums\ShippingClassCostBehavior;
use Automattic\WooCommerce\Internal\Shipping\FlatRate\WeightPlaceholder;
use Automattic\WooCommerce\Utilities\NumberUtil;

/**
 * WC_Shipping_Flat_Rate class.
 */
class WC_Shipping_Flat_Rate extends WC_Shipping_Method {

	/**
	 * Cost passed to [fee] shortcode.
	 *
	 * @var string Cost.
	 */
	protected $fee_cost = '';

	/**
	 * Shipping method cost.
	 *
	 * @var string
	 */
	public $cost;

	/**
	 * Shipping method type.
	 *
	 * @var string
	 */
	public $type;

	/**
	 * Constructor.
	 *
	 * @param int $instance_id Shipping method instance ID.
	 */
	public function __construct( $instance_id = 0 ) {
		$this->id                 = 'flat_rate';
		$this->instance_id        = absint( $instance_id );
		$this->method_title       = __( 'Flat rate', 'woocommerce' );
		$this->method_description = __( 'Lets you charge a fixed rate for shipping.', 'woocommerce' );
		$this->supports           = array(
			'shipping-zones',
			'instance-settings',
			'instance-settings-modal',
		);
		$this->init();

		add_filter( 'woocommerce_shipping_flat_rate_instance_settings_values', array( self::class, 'handle_class_cost_settings' ), 10, 2 );
		add_action( 'woocommerce_update_options_shipping_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/**
	 * Init user set variables.
	 */
	public function init() {
		$this->instance_form_fields = include __DIR__ . '/includes/settings-flat-rate.php';
		$this->title                = $this->get_option( 'title' );
		$this->tax_status           = $this->get_option( 'tax_status' );
		$this->cost                 = $this->get_option( 'cost' );
		$this->type                 = $this->get_option( 'type', 'class' );
	}

	/**
	 * Get an option, deriving unset class behavior from its effective cost.
	 *
	 * @since 11.5.0
	 * @param string $key Option key.
	 * @param mixed  $empty_value Value to use when the option is empty.
	 * @return mixed
	 */
	public function get_option( $key, $empty_value = null ) {
		$value = parent::get_option( $key, $empty_value );
		if ( '' !== $value || ( 'no_class_cost_behavior' !== $key && 0 !== strpos( $key, 'class_cost_behavior_' ) ) ) {
			return $value;
		}

		$cost_key = 'no_class_cost_behavior' === $key ? 'no_class_cost' : str_replace( 'class_cost_behavior_', 'class_cost_', $key );
		$fields   = $this->get_instance_form_fields();
		// Resolve the legacy fallback before the option filter, as calculation does, then restore the stored
		// value so that responses built from the instance settings keep reporting the stored blank cost.
		if ( empty( $this->instance_settings ) ) {
			$this->init_instance_settings();
		}
		$has_stored = array_key_exists( $cost_key, $this->instance_settings );
		$stored     = $this->instance_settings[ $cost_key ] ?? null;
		$cost       = $this->get_option( $cost_key, $fields[ $cost_key ]['default'] ?? '' );
		if ( $has_stored ) {
			$this->instance_settings[ $cost_key ] = $stored;
		} else {
			unset( $this->instance_settings[ $cost_key ] );
		}

		return '' === $cost ? ShippingClassCostBehavior::NONE : ShippingClassCostBehavior::ADD;
	}

	/**
	 * Get the effective behavior of each shipping class setting, deriving unset choices from their costs.
	 *
	 * @internal
	 * @since 11.5.0
	 * @return array<string, string> Behaviors keyed by setting key.
	 */
	public function get_class_cost_behaviors(): array {
		$behaviors = array();
		foreach ( array_keys( $this->get_instance_form_fields() ) as $key ) {
			$key = (string) $key;
			if ( 'no_class_cost_behavior' === $key || 0 === strpos( $key, 'class_cost_behavior_' ) ) {
				$behaviors[ $key ] = $this->get_option( $key );
			}
		}

		return $behaviors;
	}

	/**
	 * Keep blank costs automatic so a later REST update or filter can supply a price.
	 * An existing zero is a free rate and must survive an unchanged settings save.
	 *
	 * @internal
	 * @since 11.5.0
	 * @param mixed $settings Submitted instance settings.
	 * @param mixed $method   Shipping method being saved.
	 * @return mixed
	 */
	public static function handle_class_cost_settings( $settings, $method ) {
		if ( ! is_array( $settings ) || ! $method instanceof self ) {
			return $settings;
		}

		$previous = get_option( $method->get_instance_option_key(), array() );
		$fields   = $method->get_instance_form_fields();
		foreach ( $settings as $key => $cost ) {
			if ( 'no_class_cost' === $key ) {
				$behavior_key = 'no_class_cost_behavior';
			} elseif ( preg_match( '/^class_cost_([0-9]+)$/', (string) $key, $matches ) ) {
				$behavior_key = 'class_cost_behavior_' . $matches[1];
			} else {
				continue;
			}

			$default  = $fields[ $key ]['default'] ?? '';
			$old_cost = $previous[ $key ] ?? '';
			$old_cost = '' === $old_cost ? $default : $old_cost;
			$behavior = $settings[ $behavior_key ] ?? '';

			if ( self::is_zero_cost( $cost ) && ! self::is_zero_cost( $old_cost ) ) {
				$settings[ $key ] = '';
			}

			if ( '' !== $settings[ $key ] || ShippingClassCostBehavior::UNAVAILABLE === $behavior ) {
				continue;
			}

			if ( ShippingClassCostBehavior::NONE === $behavior && ShippingClassCostBehavior::NONE === ( $previous[ $behavior_key ] ?? '' ) ) {
				continue;
			}

			// A blank cost would otherwise fall back to the pre-2.5 slug price.
			if ( '' !== $default && ( '' !== $cost || '' !== $behavior ) ) {
				$settings[ $behavior_key ] = ShippingClassCostBehavior::NONE;
			} else {
				unset( $settings[ $behavior_key ] );
			}
		}

		return $settings;
	}

	/**
	 * Match a literal zero, excluding formulas that may evaluate to zero.
	 *
	 * REST writes are not delocalised, so a zero may still use the store's decimal separator.
	 *
	 * @param mixed $cost Class cost.
	 * @return bool
	 */
	private static function is_zero_cost( $cost ): bool {
		if ( ! is_string( $cost ) && ! is_numeric( $cost ) ) {
			return false;
		}

		$cost = str_replace( array( wc_get_price_decimal_separator(), ',' ), '.', trim( (string) $cost ) );

		return is_numeric( $cost ) && 0.0 === (float) $cost;
	}

	/**
	 * Evaluate a cost from a sum/string.
	 *
	 * @param  string $sum Sum of shipping.
	 * @param  array  $args Args, must contain `cost` and `qty` keys, and may contain a numeric `weight` key (since 11.3.0), which defaults to 0. Having `array()` as default is for back compat reasons.
	 * @return string
	 */
	protected function evaluate_cost( $sum, $args = array() ) {
		// Add warning for subclasses.
		if ( ! is_array( $args ) || ! array_key_exists( 'qty', $args ) || ! array_key_exists( 'cost', $args ) ) {
			wc_doing_it_wrong( __FUNCTION__, '$args must contain `cost` and `qty` keys.', '4.0.1' );
		}

		include_once WC()->plugin_path() . '/includes/libraries/class-wc-eval-math.php';

		// Allow 3rd parties to process shipping cost arguments.
		$args           = apply_filters( 'woocommerce_evaluate_shipping_cost_args', $args, $sum, $this );
		$locale         = localeconv();
		$decimals       = array( wc_get_price_decimal_separator(), $locale['decimal_point'], $locale['mon_decimal_point'], ',' );
		$this->fee_cost = $args['cost'];

		// Expanded before the shortcodes below, since the weight is substituted rather than registered as one.
		$sum = $this->get_weight_placeholder()->expand( (string) $sum, $args['weight'] ?? null );

		// Expand shortcodes.
		add_shortcode( 'fee', array( $this, 'fee' ) );

		$sum = do_shortcode(
			str_replace(
				array(
					'[qty]',
					'[cost]',
				),
				array(
					$args['qty'],
					$args['cost'],
				),
				$sum
			)
		);

		remove_shortcode( 'fee' );

		// Remove whitespace from string.
		$sum = preg_replace( '/\s+/', '', $sum );

		// Remove locale from string.
		$sum = str_replace( $decimals, '.', $sum );

		// Trim invalid start/end characters.
		$sum = rtrim( ltrim( $sum, "\t\n\r\0\x0B+*/" ), "\t\n\r\0\x0B+-*/" );

		// Do the math.
		return $sum ? WC_Eval_Math::evaluate( $sum ) : 0;
	}

	/**
	 * Work out fee (shortcode).
	 *
	 * @param  array $atts Attributes.
	 * @return string
	 */
	public function fee( $atts ) {
		$atts = shortcode_atts(
			array(
				'percent' => '',
				'min_fee' => '',
				'max_fee' => '',
			),
			$atts,
			'fee'
		);

		// Merchants type these in the store's number format, so read its decimal separator as a dot.
		$atts = array_map(
			function ( $value ) {
				return str_replace( wc_get_price_decimal_separator(), '.', (string) $value );
			},
			$atts
		);

		$calculated_fee = 0;

		if ( $atts['percent'] ) {
			$calculated_fee = $this->fee_cost * ( floatval( $atts['percent'] ) / 100 );
			// Round at the store's price decimals first, as cart totals do, so a fee stored just below a half (15% of 16.90 is 2.53499…) still rounds up.
			// @see https://github.com/woocommerce/woocommerce/issues/70187.
			$calculated_fee = wc_remove_number_precision(
				NumberUtil::round(
					wc_add_number_precision( $calculated_fee )
				)
			);
		}

		if ( $atts['min_fee'] && $calculated_fee < $atts['min_fee'] ) {
			$calculated_fee = $atts['min_fee'];
		}

		if ( $atts['max_fee'] && $calculated_fee > $atts['max_fee'] ) {
			$calculated_fee = $atts['max_fee'];
		}

		return (string) $calculated_fee;
	}

	/**
	 * Get the [weight] placeholder handler.
	 *
	 * Private so that the placeholder adds no new subclassing surface.
	 *
	 * @return WeightPlaceholder
	 */
	private function get_weight_placeholder() {
		return wc_get_container()->get( WeightPlaceholder::class );
	}

	/**
	 * Calculate the shipping costs.
	 *
	 * @param array $package Package of items from cart.
	 */
	public function calculate_shipping( $package = array() ) {
		$rate = array(
			'id'      => $this->get_rate_id(),
			'label'   => $this->title,
			'cost'    => 0,
			'package' => $package,
		);

		// Calculate the costs.
		$has_costs = false; // True when a cost is set. False if all costs are blank strings.
		$cost      = $this->get_option( 'cost' );

		if ( '' !== $cost ) {
			$has_costs    = true;
			$rate['cost'] = $this->evaluate_cost(
				$cost,
				array(
					'qty'    => $this->get_package_item_qty( $package ),
					'cost'   => $package['contents_cost'],
					'weight' => $this->get_weight_placeholder()->get_for_package( $package ),
				)
			);
		}

		// Add shipping class costs.
		$shipping_classes = WC()->shipping()->get_shipping_classes();

		if ( ! empty( $shipping_classes ) ) {
			$found_shipping_classes = $this->find_shipping_classes( $package );
			$highest_class_cost     = 0;

			foreach ( $found_shipping_classes as $shipping_class => $products ) {
				// Also handles BW compatibility when slugs were used instead of ids.
				$shipping_class_term = get_term_by( 'slug', $shipping_class, 'product_shipping_class' );
				$class_cost_string   = $shipping_class_term && $shipping_class_term->term_id ? $this->get_option( 'class_cost_' . $shipping_class_term->term_id, $this->get_option( 'class_cost_' . $shipping_class, '' ) ) : $this->get_option( 'no_class_cost', '' );
				$behavior_key        = $shipping_class_term && $shipping_class_term->term_id ? 'class_cost_behavior_' . $shipping_class_term->term_id : 'no_class_cost_behavior';
				$behavior            = $this->get_option( $behavior_key );

				if ( ShippingClassCostBehavior::UNAVAILABLE === $behavior ) {
					return;
				}

				if ( ShippingClassCostBehavior::NONE === $behavior || '' === $class_cost_string ) {
					continue;
				}

				$has_costs  = true;
				$class_cost = $this->evaluate_cost(
					$class_cost_string,
					array(
						'qty'    => array_sum( wp_list_pluck( $products, 'quantity' ) ),
						'cost'   => array_sum( wp_list_pluck( $products, 'line_total' ) ),
						'weight' => $this->get_weight_placeholder()->get_for_items( $products ),
					)
				);

				if ( 'class' === $this->type ) {
					$rate['cost'] += $class_cost;
				} else {
					$highest_class_cost = $class_cost > $highest_class_cost ? $class_cost : $highest_class_cost;
				}
			}

			if ( 'order' === $this->type && $highest_class_cost ) {
				$rate['cost'] += $highest_class_cost;
			}
		}

		if ( $has_costs ) {
			$this->add_rate( $rate );
		}

		/**
		 * Developers can add additional flat rates based on this one via this action since @version 2.4.
		 *
		 * Previously there were (overly complex) options to add additional rates however this was not user.
		 * friendly and goes against what Flat Rate Shipping was originally intended for.
		 */
		do_action( 'woocommerce_' . $this->id . '_shipping_add_rate', $this, $rate );
	}

	/**
	 * Get items in package.
	 *
	 * @param  array $package Package of items from cart.
	 * @return int
	 */
	public function get_package_item_qty( $package ) {
		$total_quantity = 0;
		foreach ( $package['contents'] as $item_id => $values ) {
			if ( $values['quantity'] > 0 && $values['data']->needs_shipping() ) {
				$total_quantity += $values['quantity'];
			}
		}
		return $total_quantity;
	}

	/**
	 * Finds and returns shipping classes and the products with said class.
	 *
	 * @param mixed $package Package of items from cart.
	 * @return array
	 */
	public function find_shipping_classes( $package ) {
		$found_shipping_classes = array();

		foreach ( $package['contents'] as $item_id => $values ) {
			if ( $values['data']->needs_shipping() ) {
				$found_class = $values['data']->get_shipping_class();

				if ( ! isset( $found_shipping_classes[ $found_class ] ) ) {
					$found_shipping_classes[ $found_class ] = array();
				}

				$found_shipping_classes[ $found_class ][ $item_id ] = $values;
			}
		}

		return $found_shipping_classes;
	}

	/**
	 * Check if a value is a math expression.
	 *
	 * Matches two or more numeric operands separated by arithmetic operators.
	 *
	 * @param string $value Value to test.
	 * @return bool True if value is a well-formed math expression.
	 */
	protected function is_math_expression( string $value ): bool {
		$decimal_separator = wc_get_price_decimal_separator();

		// Use preg_quote() to safely escaping separator.
		$separator = preg_quote( $decimal_separator, '/' );

		// Breakdown:
		// [\d{sep}\s]+             - First operand: digits, separator, or spaces.
		// (                        - Begin repeating group:
		// [+\-*\/]               -   An arithmetic operator (+, -, *, /).
		// [\d{sep}\s]+           -   Next operand: digits, separator, or spaces.
		// )+                       - One or more operator+operand pairs (ensures no trailing operator).
		return (bool) preg_match(
			'/^[\d' . $separator . '\s]+([+\-*\/][\d' . $separator . '\s]+)+$/',
			trim( $value )
		);
	}

	/**
	 * Reject comma-grouped numbers in a cost formula, since evaluate_cost() reads every comma as a decimal point.
	 *
	 * @param string $value Cost formula.
	 * @return void
	 * @throws InvalidArgumentException If the formula contains a comma-grouped number such as 1,000.
	 */
	private function validate_formula_grouping( string $value ): void {
		$decimal_separator = wc_get_price_decimal_separator();

		// On comma-decimal stores, 1,000 is a decimal.
		if ( ',' === $decimal_separator ) {
			return;
		}

		// Check what evaluate_cost() reads: no whitespace, and only [fee] attributes are numbers (other shortcodes may hold lists like ids="1,2").
		$formula = (string) preg_replace( '/\s+/', '', (string) preg_replace( '/\[(?!fee(?![\w-]))[^\]]*\]/', '#', $value ) );

		// Two or more commas (1,00,000 or 1,000,00) can never be a decimal, and evaluate to 0.
		if ( preg_match( '/(?<![\d.,])\d+(?:,\d+){2,}(?![\d,])/', $formula, $matches ) && ! preg_match( '/^[1-9]\d{0,2}(?:,\d{3})+$/', $matches[0] ) ) {
			throw new InvalidArgumentException(
				sprintf(
					/* translators: %1$s: Cost formula. %2$s: Number with several commas, e.g. 1,00,000. %3$s: The store's decimal separator. */
					esc_html__( 'Cost formulas cannot contain thousands separators. In %1$s, enter %2$s without commas, using %3$s for decimals.', 'woocommerce' ),
					esc_html( $value ),
					esc_html( $matches[0] ),
					esc_html( $decimal_separator )
				)
			);
		}

		// A leading zero (0,125) or more than three leading digits (1234,567) can't be grouping, so those keep reading as decimals.
		$fraction = '(?<fraction>(?:\.|' . preg_quote( $decimal_separator, '/' ) . ')\d+)?';
		if ( ! preg_match( '/(?<![\d.,])[1-9]\d{0,2}(?:,\d{3})+(?![\d,])' . $fraction . '/', $formula, $matches ) ) {
			return;
		}

		$grouped   = $matches[0];
		$ungrouped = str_replace( ',', '', $grouped );

		// With a fraction (1,000.50) the comma can only be grouping, so offer one reading.
		if ( 1 === substr_count( $grouped, ',' ) && empty( $matches['fraction'] ) ) {
			throw new InvalidArgumentException(
				sprintf(
					/* translators: %1$s: Cost formula. %2$s: Number with a thousands separator, e.g. 1,500. %3$s: The number without it, e.g. 1500. %4$s: The number as a decimal, e.g. 1.500. */
					esc_html__( 'Cost formulas cannot contain thousands separators. In %1$s, enter %2$s as %3$s, or as %4$s if it is a decimal.', 'woocommerce' ),
					esc_html( $value ),
					esc_html( $grouped ),
					esc_html( $ungrouped ),
					esc_html( str_replace( ',', $decimal_separator, $grouped ) )
				)
			);
		}

		throw new InvalidArgumentException(
			sprintf(
				/* translators: %1$s: Cost formula. %2$s: Number with thousands separators, e.g. 1,234,567. %3$s: The number without them, e.g. 1234567. */
				esc_html__( 'Cost formulas cannot contain thousands separators. In %1$s, enter %2$s as %3$s.', 'woocommerce' ),
				esc_html( $value ),
				esc_html( $grouped ),
				esc_html( $ungrouped )
			)
		);
	}

	/**
	 * Sanitize the cost field.
	 *
	 * @since 3.4.0
	 * @param string $value Unsanitized value.
	 * @throws Exception Last error triggered.
	 * @return string
	 */
	public function sanitize_cost( $value ) {
		$value = is_null( $value ) ? '' : $value;
		$value = wp_kses_post( trim( wp_unslash( $value ) ) );
		$this->get_weight_placeholder()->validate( $value );
		$value = str_replace( array( get_woocommerce_currency_symbol(), html_entity_decode( get_woocommerce_currency_symbol() ) ), '', $value );

		$contains_shortcodes = false !== strpos( $value, '[' ) || false !== strpos( $value, ']' );

		if ( $contains_shortcodes ) {
			$this->validate_formula_grouping( $value );
		}

		if ( ! $contains_shortcodes && ! $this->is_math_expression( $value ) ) {
			$value = \Automattic\WooCommerce\Utilities\NumberUtil::sanitize_cost_in_current_locale( $value );
		}

		// Thrown an error on the front end if the evaluate_cost will fail.
		$dummy_cost = $this->evaluate_cost(
			$value,
			array(
				'cost'   => 1,
				'qty'    => 1,
				'weight' => 1,
			)
		);
		if ( false === $dummy_cost ) {
			throw new Exception( WC_Eval_Math::$last_error );
		}

		// A package weighs nothing when none of its items have a weight set, which is a common configuration.
		// Reject costs that can't be evaluated in that case, rather than silently offering the rate for free.
		$zero_weight_cost = $this->evaluate_cost(
			$value,
			array(
				'cost'   => 1,
				'qty'    => 1,
				'weight' => 0,
			)
		);
		if ( false === $zero_weight_cost ) {
			throw new Exception( esc_html__( 'This cost can\'t be calculated when no item in the cart has a weight. Use [weight min="1"] to set a minimum billable weight.', 'woocommerce' ) );
		}

		return $value;
	}

	/**
	 * Validate the shipping class behavior selected in method settings.
	 *
	 * @since 11.5.0
	 *
	 * @param mixed $value Submitted behavior.
	 * @return string
	 */
	public function sanitize_class_cost_behavior( $value ) {
		return in_array( $value, array( ShippingClassCostBehavior::ADD, ShippingClassCostBehavior::NONE, ShippingClassCostBehavior::UNAVAILABLE ), true ) ? $value : ShippingClassCostBehavior::ADD;
	}
}
