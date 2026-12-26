<?php
/**
 * The marketplace suggestions tab HTML in the product tabs
 *
 * @package WooCommerce\Classes
 * @since   3.6.0
 * @version 11.5.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( WC_Marketplace_Suggestions::is_product_tab_test() ) :
	$browse_url     = add_query_arg(
		array(
			'utm_source'   => 'editproduct',
			'utm_campaign' => 'marketplacesuggestions',
			'utm_medium'   => 'product',
			'utm_term'     => WC_Marketplace_Suggestions::get_product_tab_variation(),
		),
		WC_Admin_Addons::add_in_app_purchase_url_params( 'https://woocommerce.com/product-category/woocommerce-extensions/' )
	);
	$extensions_url = admin_url( 'admin.php?page=wc-admin&tab=extensions&path=/extensions' );
	$settings_url   = admin_url( 'admin.php?page=wc-settings&tab=advanced&section=woocommerce_com' );
	?>
<div id="marketplace_suggestions" class="panel woocommerce_options_panel hidden marketplace-suggestions-tab-test">
	<div class="marketplace-suggestions-tab-test__header">
		<h3><?php esc_html_e( 'More ways to sell', 'woocommerce' ); ?></h3>
		<div class="marketplace-suggestions-tab-test__menu">
			<button type="button" class="marketplace-suggestions-tab-test__menu-toggle" aria-haspopup="true" aria-expanded="false" aria-controls="marketplace-suggestions-tab-menu">
				<span class="dashicons dashicons-ellipsis" aria-hidden="true"></span>
				<span class="screen-reader-text"><?php esc_html_e( 'More options', 'woocommerce' ); ?></span>
			</button>
			<div id="marketplace-suggestions-tab-menu" class="marketplace-suggestions-tab-test__menu-items" role="menu" hidden>
				<button type="button" role="menuitem" tabindex="-1" class="marketplace-suggestions-dismiss-all"><?php esc_html_e( 'Dismiss all', 'woocommerce' ); ?></button>
				<a role="menuitem" tabindex="-1" class="marketplace-suggestion-manage-link" data-source="menu" href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Suggestion settings', 'woocommerce' ); ?></a>
			</div>
		</div>
	</div>
	<?php WC_Marketplace_Suggestions::render_suggestions_container( 'product-edit-meta-tab-body' ); ?>
	<div class="marketplace-suggestions-tab-test__footer">
		<a href="<?php echo esc_url( $extensions_url ); ?>" target="_blank" class="marketplace-suggestions-browse-link" data-slug="product-edit-meta-tab-footer-browse-all" data-context="product-edit-meta-tab-footer"><?php esc_html_e( 'Browse the Marketplace', 'woocommerce' ); ?></a>
	</div>
	<div class="marketplace-suggestions-metabox-nosuggestions-placeholder hidden">
		<img src="https://woocommerce.com/wp-content/plugins/wccom-plugins/marketplace-suggestions/icons/get_more_options.svg" class="marketplace-suggestion-icon" width="48" height="48" alt="">
		<div class="marketplace-suggestion-placeholder-content">
			<h4><?php esc_html_e( 'No suggestions to show', 'woocommerce' ); ?></h4>
			<p><?php esc_html_e( 'Find extensions for bundles, subscriptions, custom pricing, and more in the Marketplace.', 'woocommerce' ); ?></p>
		</div>
		<a href="<?php echo esc_url( $browse_url ); ?>" target="_blank" class="button marketplace-suggestions-browse-link" data-slug="product-edit-empty-footer-browse-all" data-context="product-edit-meta-tab-empty"><?php esc_html_e( 'Browse the Marketplace', 'woocommerce' ); ?></a>
		<a class="marketplace-suggestion-manage-link" data-source="empty_state" href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Suggestion settings', 'woocommerce' ); ?></a>
	</div>
</div>
<?php else : ?>
<div id="marketplace_suggestions" class="panel woocommerce_options_panel hidden">
	<?php
		WC_Marketplace_Suggestions::render_suggestions_container( 'product-edit-meta-tab-header' );
		WC_Marketplace_Suggestions::render_suggestions_container( 'product-edit-meta-tab-body' );
		WC_Marketplace_Suggestions::render_suggestions_container( 'product-edit-meta-tab-footer' );
	?>
	<div class="marketplace-suggestions-metabox-nosuggestions-placeholder hidden">
		<img src="https://woocommerce.com/wp-content/plugins/wccom-plugins/marketplace-suggestions/icons/get_more_options.svg" class="marketplace-suggestion-icon">
		<div class="marketplace-suggestion-placeholder-content">
			<h4><?php esc_html_e( 'Enhance your products', 'woocommerce' ); ?></h4>
			<p><?php esc_html_e( 'Extensions can add new functionality to your product pages that make your store stand out', 'woocommerce' ); ?></p>
		</div>
		<a href="https://woocommerce.com/product-category/woocommerce-extensions/?utm_source=editproduct&amp;utm_campaign=marketplacesuggestions&amp;utm_medium=product" target="blank" class="button"><?php esc_html_e( 'Browse the Marketplace', 'woocommerce' ); ?></a><br />
		<a class="marketplace-suggestion-manage-link" href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=advanced&section=woocommerce_com' ) ); ?>"><?php esc_html_e( 'Manage suggestions', 'woocommerce' ); ?></a>
	</div>
</div>
<?php endif; ?>
