# Development

## Local Development

There are two ways to develop this package as a part of the WooCommerce plugin:

### 1. Using wp-env Mappings

You can extend your `.wp-env.override.json` file to map this package directly to have your changes up to date:

```json
{
  ...
  "env": {
    "development": {
      "mappings": {
        ...
        "wp-content/plugins/woocommerce/packages/email-editor": "../../packages/php/email-editor"
      }
    }
  }
}
```

### 2. Using Build and Watch Commands

Alternatively, you can use the watch command within the WooCommerce plugin to keep your changes synchronized during development:

Run the following command. It will watch for changes, rebuild assets if necessary, and sync the package files automatically:

```bash
  pnpm --filter='@woocommerce/plugin-woocommerce' watch:build:admin
```

Press `Ctrl+C` in the terminal to stop watching.

Using the watch command is particularly useful when you don't want to restart `wp-env` after making modifications to this package.

## Package Version in WooCommerce

WooCommerce and other plugins, such as MailPoet, can each include a copy of this package. The Jetpack autoloader loads the copy with the highest version.

A WooCommerce release includes the package code from the monorepo, which can be newer than the last package release. For this reason, `plugins/woocommerce/composer.json` declares the bundled copy as the last released version plus a fourth digit, for example `2.20.1.1`. This is higher than `2.20.1` and lower than `2.20.2`.

The [Prepare package release](https://github.com/woocommerce/woocommerce/actions/workflows/prepare-package-release.yml) workflow updates this version. Do not add the fourth digit to the `composer.json` of this package, because that is the version released to Packagist.

Development builds of WooCommerce declare a much higher version (for example `1011.5.0.0`), so they always load the WooCommerce copy. To test which copy a store loads, use a release zip.

## Running Tests

We use [wp-env](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-env/) to setup test environment in Docker.
Please install `wp-env` by running `npm install -g @wordpress/env` if you haven't already.

1. Run `composer run env:start` to run wp-env.
2. Run `composer run test:unit` to run unit tests.
3. Run `composer run test:integration` to run integration tests.
4. Run `composer run env:stop` to stop wp-env.

More detailed guide for writing tests can be found at [writing-tests.md](writing-tests.md)

Guide for writing E2E tests can be found at [packages/js/email-editor/writing-e2e-tests.md](../../../packages/js/email-editor/writing-e2e-tests.md)
