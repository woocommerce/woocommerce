# WooCommerce Enumerators <!-- omit in toc -->

This directory contains enumerators used in the WooCommerce plugin. Enumerators are used to define a set of named constants, which can be used to represent a set of possible values.

The enum classes make it easier to reference string values and avoid typos. They also make the code stricter, make it easier to find the usage of the possible values, centralize them, improve their documentation, and many other advantages that should help developers create related code.

## Available Enumerators

- [ActionSchedulerFeature](./ActionSchedulerFeature.php) - Enumerates the Action Scheduler features WooCommerce core relies on, probed on the loaded copy.
- [CatalogSortOrder](./CatalogSortOrder.php) - Enumerates the possible values of the `woocommerce_default_catalog_orderby` option.
- [CatalogVisibility](./CatalogVisibility.php) - Enumerates the possible catalog visibility options for a product.
- [CurrencyPosition](./CurrencyPosition.php) - Enumerates the possible values of the `woocommerce_currency_pos` option.
- [DefaultCustomerAddress](./DefaultCustomerAddress.php) - Enumerates the possible values of the `woocommerce_default_customer_address` option.
- [DimensionUnit](./DimensionUnit.php) - Enumerates the possible values of the `woocommerce_dimension_unit` option.
- [MarketingChannelSection](./MarketingChannelSection.php) - Enumerates the sections available to marketing channels in the Marketing overview.
- [OrderInternalStatus](./OrderInternalStatus.php) - Enumerates the possible internal statuses of an order (when stored in the database).
- [OrderItemType](./OrderItemType.php) - Enumerates the possible types of an order line item.
- [OrderStatus](./OrderStatus.php) - Enumerates the possible statuses of an order.
- [PaymentGatewayFeatures](./PaymentGatewayFeatures.php) - Enumerates the possible features of a payment gateway.
- [PaymentMode](./PaymentMode.php) - Enumerates the payment modes a payment gateway can record on an order.
- [ProductStatus](./ProductStatus.php) - Enumerates the possible statuses of a product.
- [ProductStockStatus](./ProductStockStatus.php) - Enumerates the possible stock statuses of a product.
- [ProductType](./ProductType.php) - Enumerates the possible types of a product.
- [SettingsSearchFilterLinks](./SettingsSearchFilterLinks.php) - Enumerates the possible values of the `woocommerce_settings_search_filter_links` option (a native PHP enum).
- [SettingsSearchLayout](./SettingsSearchLayout.php) - Enumerates the possible values of the `woocommerce_settings_search_layout` option (a native PHP enum).
- [SettingsSearchResultKind](./SettingsSearchResultKind.php) - Enumerates the kinds of things that the settings search finds (a native PHP enum).
- [SettingsSearchHighlights](./SettingsSearchHighlights.php) - Enumerates how a settings search returns the places where the searched words were found (a native PHP enum).
- [SettingsSearchScope](./SettingsSearchScope.php) - Enumerates the parts of the settings that a settings search can be limited to (a native PHP enum).
- [StockDisplayFormat](./StockDisplayFormat.php) - Enumerates the possible values of the `woocommerce_stock_format` option.
- [TaxBasedOn](./TaxBasedOn.php) - Enumerates the possible values of the `woocommerce_tax_based_on` option.
- [TaxDisplayMode](./TaxDisplayMode.php) - Enumerates the possible values of the `woocommerce_tax_display_shop` and `woocommerce_tax_display_cart` options.
- [WeightUnit](./WeightUnit.php) - Enumerates the possible values of the `woocommerce_weight_unit` option.

## Contributing

The WooCommerce plugin contains many string values that still need to be converted to enumerators. Feel free to contribute by creating new classes.
