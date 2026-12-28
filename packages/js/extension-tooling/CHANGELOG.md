# Changelog 

This project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.7.0](https://www.npmjs.com/package/@woocommerce/extension-tooling/v/1.7.0) - 2026-12-27 

-   Patch - Defer coding standards on shallow checkouts to Actions and support PHP-only path filters in local CI. [#72314]
-   Patch - Describe the private dependencies broker instead of ORG_DOWNLOADS in the config.woo privatePlugins schema descriptions. [#72456]
-   Patch - Improve local CI diagnostics, support large pull request diffs, and run PHPStan with explicit public Packagist configuration. [#72315]
-   Patch - Reject PHPUnit leg environment names that would be ignored, and stop minimum WordPress legs with the latest WooCommerce from always failing. [#72491]
-   Minor - Run eligible PHPUnit jobs and QIT package checks locally before pushing extension changes. [#72491]

## [1.6.0](https://www.npmjs.com/package/@woocommerce/extension-tooling/v/1.6.0) - 2026-12-16 

-   Patch - Keep extension browser test setup from overriding environment variables in lifecycle hooks. [#71719]
-   Patch - Retry transient WooCommerce dependency downloads when setting up extension tests in GitHub Actions. [#72203]
-   Minor - Add shared local CI planning, toolchain validation, and check commands for WooCommerce extensions. [#72075]
-   Minor - Use test:php for extensions that opt in through a Composer alias and keep existing PHPUnit job names. [#72245]

## [1.5.0](https://www.npmjs.com/package/@woocommerce/extension-tooling/v/1.5.0) - 2026-12-02 

-   Minor - Keep WooCommerce extension wp-env setup working with WP-CLI 3 and check that required plugins activate. [#71695]

## [1.4.0](https://www.npmjs.com/package/@woocommerce/extension-tooling/v/1.4.0) - 2026-11-19 

-   Minor - Share the PHP debug log marker for browser test sites. [#71141]
-   Minor - Share the Playwright wait for cart and checkout updates. [#71140]

## [1.3.0](https://www.npmjs.com/package/@woocommerce/extension-tooling/v/1.3.0) - 2026-11-19 

-   Minor - Share checkout mode, theme, and page selection in extension browser tests. [#71126]
-   Minor - Share PHP warning filtering for extension browser test logs. [#71125]

## [1.2.0](https://www.npmjs.com/package/@woocommerce/extension-tooling/v/1.2.0) - 2026-11-19 

-   Minor - Share Playwright configuration defaults across extension suites. [#71114]
-   Minor - Share provisioning for extension test stores with classic and block checkout. [#71115]

## [1.1.0](https://www.npmjs.com/package/@woocommerce/extension-tooling/v/1.1.0) - 2026-11-18 

-   Minor - Add a shared Playwright site configuration helper for WooCommerce extensions. [#71098]

## [1.0.0](https://www.npmjs.com/package/@woocommerce/extension-tooling/v/1.0.0) - 2026-11-17 

-   Minor - Add shared packaging, test provisioning and PHP quality commands for WooCommerce extensions. [#71068]
-   Minor - Add shared webpack, translation-check and wp-env helpers for WooCommerce extensions. [#71040]
-   Minor - Add the woo-extension-config command to validate extension configuration and apply defaults. [#71060]
-   Minor - Share opt-in Stylelint and PHPStan presets for WooCommerce extensions. [#71059]
-   Minor - Support minifying webpack bundles in place. [#71071]

[See legacy changelogs for previous versions](https://github.com/woocommerce/woocommerce/blob/68581955106947918d2b17607a01bdfdf22288a9/packages/js/extension-tooling/CHANGELOG.md).
