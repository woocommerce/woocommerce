# Countries and Subdivisions

If you are interested in making changes to the list of countries or subdivisions, please first read the guidance in our [developer documentation](../../../docs/contribution/contributing/string-localisation-guidelines.md#countries-and-subdivisions). WooCommerce tries to follow the [Unicode CLDR](https://cldr.unicode.org/) standard for these codes and names.

## Regulatory fields

`regulatory-fields.php` lists the checkout fields a country's rules require a store to collect with an order, keyed by country code. Brazil's CPF/CNPJ is the first one. WooCommerce core owns this list, and it has no extension point.
