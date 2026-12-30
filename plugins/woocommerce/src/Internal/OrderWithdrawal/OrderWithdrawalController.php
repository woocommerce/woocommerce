<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\OrderWithdrawal;

use Automattic\WooCommerce\Internal\Features\FeaturesController;
use Automattic\WooCommerce\Internal\OrderWithdrawal\Emails\OrderWithdrawalEmailPreview;
use Automattic\WooCommerce\Internal\RegisterHooksInterface;
use Automattic\WooCommerce\Utilities\FeaturesUtil;

/**
 * Registers the order withdrawal endpoint and related feature-gated UI.
 *
 * @internal Just for internal use.
 */
final class OrderWithdrawalController implements RegisterHooksInterface {

	private const FEATURE_ID = 'order_withdrawal';

	/**
	 * Form processor.
	 *
	 * @var OrderWithdrawalFormProcessor
	 */
	private OrderWithdrawalFormProcessor $form_processor;

	/**
	 * Form view.
	 *
	 * @var OrderWithdrawalFormView
	 */
	private OrderWithdrawalFormView $form_view;

	/**
	 * Feature highlight notification.
	 *
	 * @var OrderWithdrawalFeatureHighlightNotification
	 */
	private OrderWithdrawalFeatureHighlightNotification $feature_highlight_notification;

	/**
	 * Email preview handler.
	 *
	 * @var OrderWithdrawalEmailPreview
	 */
	private OrderWithdrawalEmailPreview $email_preview;

	/**
	 * Order withdrawal endpoint.
	 *
	 * @var OrderWithdrawalEndpoint
	 */
	private OrderWithdrawalEndpoint $endpoint;

	/**
	 * Initialize dependencies.
	 *
	 * @param OrderWithdrawalFormProcessor                $form_processor                 Form processor.
	 * @param OrderWithdrawalFormView                     $form_view                      Form view.
	 * @param OrderWithdrawalFeatureHighlightNotification $feature_highlight_notification Feature highlight notification.
	 * @param OrderWithdrawalEmailPreview                 $email_preview                  Email preview handler.
	 * @param OrderWithdrawalEndpoint                     $endpoint                       Order withdrawal endpoint.
	 * @internal
	 *
	 * @since 11.1.0
	 */
	final public function init( OrderWithdrawalFormProcessor $form_processor, OrderWithdrawalFormView $form_view, OrderWithdrawalFeatureHighlightNotification $feature_highlight_notification, OrderWithdrawalEmailPreview $email_preview, OrderWithdrawalEndpoint $endpoint ): void { // phpcs:ignore Generic.CodeAnalysis.UnnecessaryFinalModifier.Found -- Required by WooCommerce injection method rules.
		$this->form_processor                 = $form_processor;
		$this->form_view                      = $form_view;
		$this->feature_highlight_notification = $feature_highlight_notification;
		$this->email_preview                  = $email_preview;
		$this->endpoint                       = $endpoint;
	}

	/**
	 * Register hooks.
	 *
	 * @since 11.1.0
	 */
	public function register(): void {
		add_action( FeaturesController::FEATURE_ENABLED_CHANGED_ACTION, array( $this, 'maybe_flush_rewrite_rules' ), 10, 1 );
		add_action( FeaturesController::FEATURE_ENABLED_CHANGED_ACTION, array( $this->feature_highlight_notification, 'possibly_add_enabled_note' ), 10, 2 );
		add_action( 'init', array( $this, 'register_feature_hooks' ), 0, 0 );
	}

	/**
	 * Register hooks for the current feature state.
	 *
	 * @since 11.1.0
	 */
	public function register_feature_hooks(): void {
		add_action( 'woocommerce_before_delete_order', array( $this->form_processor, 'delete_order_withdrawal_inbox_note_for_order' ), 10, 1 );
		add_action( 'before_delete_post', array( $this->form_processor, 'delete_order_withdrawal_inbox_note_for_order' ), 10, 1 );
		add_action( 'woocommerce_privacy_remove_order_personal_data', array( $this->form_processor, 'delete_order_withdrawal_inbox_note_for_order' ), 10, 1 );

		if ( ! $this->is_enabled() ) {
			$this->feature_highlight_notification->register();
			return;
		}

		add_filter( 'woocommerce_get_query_vars', array( $this, 'add_query_var' ), 10, 1 );
		add_filter( 'woocommerce_endpoint_' . OrderWithdrawalEndpoint::ENDPOINT_KEY . '_title', array( $this, 'get_endpoint_title' ), 10, 1 );
		add_action( 'parse_request', array( $this, 'handle_parse_request' ), 1 );
		add_filter( 'woocommerce_settings_pages', array( $this, 'add_endpoint_setting' ), 10, 1 );
		add_action( 'woocommerce_account_' . OrderWithdrawalEndpoint::ENDPOINT_KEY . '_endpoint', array( $this, 'render_view' ) );

		$this->email_preview->register();
	}

	/**
	 * Whether order withdrawal is enabled.
	 *
	 * @since 11.1.0
	 */
	public function is_enabled(): bool {
		return FeaturesUtil::feature_is_enabled( self::FEATURE_ID );
	}

	/**
	 * Whether the current My Account request is for the public order withdrawal endpoint.
	 *
	 * @since 11.1.0
	 */
	public function is_endpoint_request(): bool {
		global $wp;

		return $this->is_enabled()
			&& isset( $wp->query_vars[ OrderWithdrawalEndpoint::ENDPOINT_KEY ] )
			&& OrderWithdrawalEndpoint::ENDPOINT_KEY === WC()->query->get_current_endpoint();
	}

	/**
	 * Only accept the withdrawal endpoint without a trailing value.
	 *
	 * @internal
	 *
	 * @param \WP $wp Current WordPress environment.
	 *
	 * @since 11.5.0
	 */
	public function handle_parse_request( $wp ): void {
		if ( ! $wp instanceof \WP || is_admin() || ! empty( $wp->query_vars['rest_route'] ) ) {
			return;
		}

		$query = WC()->query;
		if ( ! $query instanceof \WC_Query ) {
			return;
		}

		$query_vars = $query->get_query_vars();
		$slug       = is_array( $query_vars ) ? ( $query_vars[ OrderWithdrawalEndpoint::ENDPOINT_KEY ] ?? null ) : null;
		if ( ! is_string( $slug ) || '' === $slug ) {
			return;
		}

		// Request parameters can hide a trailing path in the parsed query vars.
		parse_str( $wp->matched_query, $matched_query_vars );

		// WC_Query also maps native WordPress query vars to endpoint keys outside My Account.
		if ( in_array( $slug, ( new \WP() )->public_query_vars, true ) ) {
			$account_page_id   = wc_get_page_id( 'myaccount' );
			$account_page_path = $account_page_id > 0 ? get_page_uri( $account_page_id ) : null;
			$is_account_page   = false;
			foreach ( array( $matched_query_vars, $wp->query_vars ) as $vars ) {
				if (
					$account_page_id > 0 &&
					( (int) ( $vars['page_id'] ?? 0 ) === $account_page_id ||
						( $account_page_path && ( $vars['pagename'] ?? '' ) === $account_page_path ) )
				) {
					$is_account_page = true;
					break;
				}
			}

			if ( ! $is_account_page ) {
				return;
			}
		}

		foreach ( array_unique( array( OrderWithdrawalEndpoint::ENDPOINT_KEY, $slug ) ) as $var ) {
			$values = array(
				$matched_query_vars[ $var ] ?? '',
				$wp->query_vars[ $var ] ?? '',
			);

			foreach ( $values as $value ) {
				if ( '' !== $value ) {
					// Clear page and endpoint vars so neither dispatch nor canonical redirects can recover the host page.
					$wp->query_vars = array( 'error' => '404' );
					add_filter( 'do_redirect_guess_404_permalink', '__return_false' );
					return;
				}
			}
		}
	}

	/**
	 * Queue a rewrite rules flush when the feature is toggled.
	 *
	 * @param string $feature_id Feature being toggled.
	 *
	 * @since 11.1.0
	 */
	public function maybe_flush_rewrite_rules( string $feature_id ): void {
		if ( self::FEATURE_ID === $feature_id ) {
			update_option( 'woocommerce_queue_flush_rewrite_rules', 'yes' );
		}
	}

	/**
	 * Register the order withdrawal query var.
	 *
	 * @param array $query_vars Existing query vars keyed by endpoint key.
	 * @return array
	 *
	 * @since 11.1.0
	 */
	public function add_query_var( $query_vars ): array {
		if ( ! is_array( $query_vars ) ) {
			return array();
		}

		$endpoint = $this->endpoint->get_slug();

		if ( ! empty( $endpoint ) ) {
			$query_vars[ OrderWithdrawalEndpoint::ENDPOINT_KEY ] = $endpoint;
		}

		return $query_vars;
	}

	/**
	 * Order withdrawal endpoint page title.
	 *
	 * @param string $title Default title.
	 * @return string
	 *
	 * @since 11.1.0
	 */
	public function get_endpoint_title( $title ): string {
		return __( 'Withdraw from contract', 'woocommerce' );
	}

	/**
	 * Add the endpoint setting when the feature is enabled.
	 *
	 * @param array $settings Page settings.
	 * @return array
	 *
	 * @since 11.1.0
	 */
	public function add_endpoint_setting( $settings ): array {
		if ( ! is_array( $settings ) ) {
			return array();
		}

		$endpoint_setting = array(
			'title'    => __( 'Order withdrawal', 'woocommerce' ),
			'desc'     => __( 'Endpoint for the order withdrawal page.', 'woocommerce' ),
			'id'       => OrderWithdrawalEndpoint::ENDPOINT_OPTION,
			'type'     => 'text',
			'default'  => OrderWithdrawalEndpoint::ENDPOINT_SLUG,
			'desc_tip' => true,
		);

		$new_settings = array();
		$added        = false;

		foreach ( $settings as $key => $setting ) {
			if ( is_array( $setting ) && OrderWithdrawalEndpoint::ENDPOINT_OPTION === ( $setting['id'] ?? '' ) ) {
				return $settings;
			}

			if (
				! $added &&
				is_array( $setting ) &&
				'sectionend' === ( $setting['type'] ?? '' ) &&
				'account_endpoint_options' === ( $setting['id'] ?? '' )
			) {
				$new_settings[ OrderWithdrawalEndpoint::ENDPOINT_OPTION ] = $endpoint_setting;
				$added = true;
			}

			$new_settings[ $key ] = $setting;
		}

		if ( ! $added ) {
			$new_settings[ OrderWithdrawalEndpoint::ENDPOINT_OPTION ] = $endpoint_setting;
		}

		return $new_settings;
	}

	/**
	 * Render the order withdrawal view.
	 *
	 * @since 11.1.0
	 */
	public function render_view(): void {
		if ( ! $this->is_enabled() ) {
			return;
		}
		wc_get_template( 'myaccount/form-order-withdrawal.php', $this->get_template_args() );
	}

	/**
	 * Get template arguments for the order withdrawal form.
	 *
	 * @return array<string,mixed>
	 */
	private function get_template_args(): array {
		return $this->form_view->get_template_args(
			$this->form_processor->process_current_request(),
			$this->endpoint->get_url(),
			$this->get_shop_url()
		);
	}

	/**
	 * Get a safe shop URL for the confirmation link.
	 */
	private function get_shop_url(): string {
		$shop_url = wc_get_page_permalink( 'shop' );

		return $shop_url ? $shop_url : home_url( '/' );
	}
}
