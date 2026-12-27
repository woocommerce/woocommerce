# WooCommerce extension tooling

Install `@woocommerce/extension-tooling` as a development dependency in the extension.

## Extension configuration

The reader uses Bash and `jq` to validate `config.woo` in the extension's `package.json` and apply defaults. Run it from the extension root.

```sh
pnpm exec woo-extension-config
pnpm exec woo-extension-config '.zip.root'
```

Use `--github-output` to write the normalized JSON to `GITHUB_OUTPUT` under `json`. Use `--phpunit-matrix` to get the selected PHPUnit legs for the current extension. Set `SUITE=integration` for integration legs (the default is `unit`), or `SCHEDULED=true` to include scheduled legs. `REQUESTED_WP`, `REQUESTED_WC` and `REQUESTED_PHP` set version overrides, and `PREVIOUS_WP` supplies the version for `previous` WordPress legs.

Use `test:php` for the WordPress and WooCommerce suite and `test:php:isolated` for tooling. To opt in to running `test:php` in the matrix, set `"test:php:unit": "@test:php"` in Composer's `scripts`. This keeps older readers working. Without that alias the reader defaults to `test:php:unit`, so extensions that still use `test:php` for multiple suites keep running only their unit suite. An explicit leg `script` always takes precedence.

To run the reader before installing dependencies, get `bin/woo-config.sh` and `bin/woo-config.schema.json` from the same reviewed commit of this package. Keep the files in the same directory and run `bash /path/to/woo-config.sh` from the extension root.

## Packaging and test commands

Run `pnpm exec woo-extension-tooling <command> [args]` from the extension root. Call the same command without `pnpm exec` inside package scripts. Existing build steps, ZIP excludes, hooks, and environment scripts stay in the extension.

| Command                                                    | Use                                                                                                                                                              |
| ---------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `build-zip [commit]`                                       | Run the configured build and write `deploy/<slug>.zip`. A commit argument selects committed files when the build step is empty.                                  |
| `makepot`                                                  | Generate `languages/<slug>.pot` from the extension's translation settings with WP-CLI.                                                                           |
| `e2e <mode> [args]`                                        | Keep the existing `prepare`, `start`, `setup`, `reset`, `run`, and `with-env` modes. `prepare` extracts the ZIP and calls the extension's `bin/link_plugins.js`. |
| `check-wp-env-plugins <wp-env-config>`                      | Check that WooCommerce, WooCommerce Gateway Dummy, and the extension are active on a single-site wp-env installation.                                          |
| `phpunit [setup\|run\|help] [args]`                        | Provision the wp-env test site or run its PHPUnit suite. Use `phpunit direct <config> [args]` for an extension that already provisions the site separately.      |
| `phplint [paths]`, `phpcs [args]`, `phpcs-baseline [args]` | Check PHP syntax, report PHPCS findings outside the baseline, or generate a baseline with the extension's Composer tools.                                        |
| `phpcompat [archive]`                                      | Check the supplied production ZIP, or run the extension's `build:zip` script first.                                                                              |

Choose a single folder name for `config.woo.zip.root`. When `build-zip` receives a commit, it runs that commit's staging hook from the archived source directory. The checkout's `package.json` must match the selected commit. If it differs, check out the commit and run `build-zip` there.

`e2e setup` uses the extension's `build:zip` script unless `E2E_PLUGIN_ZIP` supplies a ZIP. It calls `bin/link_plugins.js` to write `.wp-env.e2e.json`, `wp-env:e2e` to manage the site, and `env:test:e2e:seed` to seed it. `e2e with-env` also calls `test:e2e` to run the suite.

In `bin/link_plugins.js`, call the shared site setup after any local preparation hook has gathered its fixtures.

```js
const path = require( 'node:path' );
const writeE2ESiteConfig = require( '@woocommerce/extension-tooling/e2e-site-config' );

writeE2ESiteConfig( {
	root: path.resolve( __dirname, '..' ),
	pluginPath: './deploy/e2e-plugin/your-extension',
} );
```

The helper reads `.wp-env.test.json`, mounts the unpacked ZIP in place of `.` and maps a separate debug log. It applies the E2E runner's `WP_VERSION` and `WC_VERSION`. Set `E2E_PHP_VERSION` to a major and minor version such as `8.4` to override the browser site's PHP version. The debug log mount is set after `configure( config )`. WooCommerce overrides replace the `woocommerce.latest-stable.zip` or `woocommerce.zip` entry from `downloads.wordpress.org`. Use `configure( config )` to add local plugins or mappings, and pass `woocommerce.latest` or `woocommerce.nightly` when an integration requires a specific WooCommerce mount.

`phpcs-baseline` uses the scan paths set by the extension's PHPCS ruleset. Declare at least one `<file>` entry in the ruleset.

For hosts with Composer and no Node.js, check out this package's `bin` directory from a reviewed WooCommerce commit and run its Bash files directly. Install the tools used by the selected command, such as `jq` for configuration, `rsync` and `zip` for packaging, `unzip` for ZIP checks, `git` for syntax checks, and WP-CLI for POT generation. Keep `woo-config.sh` and `woo-config.schema.json` alongside the commands that read extension configuration. For example, from the extension root:

```sh
bash "$EXTENSION_TOOLING_BIN/install.sh" wordpress_test root root 127.0.0.1 7.0 11.2.0
bash "$EXTENSION_TOOLING_BIN/phplint.sh" .
bash "$EXTENSION_TOOLING_BIN/phpcs.sh" .
bash "$EXTENSION_TOOLING_BIN/phpcompat.sh" deploy/example-extension.zip
```

Set `EXTENSION_TOOLING_BIN` to the absolute path of that `bin` directory. The installer uses Git, Subversion, curl or wget, and a MySQL client to reset and provision the selected test database and directories. It accepts a numeric WordPress release, `latest`, or `nightly`, and a WooCommerce tag, `latest`, or `trunk`. WordPress `nightly` tracks trunk. WordPress `latest` uses the same resolved release for the core and test library. The installer resolves relative `WP_TESTS_DIR`, `WP_CORE_DIR`, and `WC_CORE_DIR` paths from the invocation directory.

The Bash ZIP command works without Node.js when `config.woo.zip.build` is empty and the extension's staging hook and Composer scripts, if present, also work on that host.

## Local CI

The shared PR workflows and `gh local-ci` use the same job names. From the extension root, `woo-extension-tooling local-ci-plan --base-ref <merge-base-sha> --base-sha <pr-base-sha>` prints the supported jobs for the committed diff. Omit the ref arguments to list all eligible jobs. The planner uses `.github/paths-filter.yml` and the normalized `config.woo`. Changes in the `workflows` category run entirely in GitHub Actions. Install the tooling before invoking it with `pnpm exec`, or use `pnpm dlx --package=@woocommerce/extension-tooling@<pinned-version> woo-extension-tooling` on a clean checkout.

Use a flat list of glob strings for each path filter category. The `php` and `workflows` categories are required. The planner treats omitted `frontend` and `docs` categories as unchanged. A YAML alias can stand for a whole list. Nested lists and status-qualified patterns such as `added|modified` leave the checks to GitHub Actions.

Use the JSON output format in `.github/local-ci.json`. Each job has `name`, `type`, `project`, `path`, and `command`, plus `phpVersion` for jobs that require PHP. Map `phpVersion` to `/phpVersion` in `plan.fields.attributes` and match it in the rules for each PHP runtime.

Put `woo-extension-tooling local-ci-prepare <job-type> [PHP major.minor]` in each rule's `prepare.steps`. For example, the coding standards rule for PHP 8.4 calls `local-ci-prepare php-lint 8.4`. Preparation checks the toolchain and installs dependencies. If it fails, `gh local-ci` lets GitHub Actions run the checks. Set each rule's `run` to an array that passes the planner's `{command}` as one argument to `woo-extension-tooling local-ci-run`.

PHP coding standards need a full checkout with the PR base and any lint baseline commits. The default Docker checkout fetches at depth 1, so leave coding standards to GitHub Actions when using that checkout.

The planner emits `.` for the project path. For a standalone extension, this makes preparation run for every push by default. With a `gh local-ci` version that supports `prepare.inputs`, a standalone JavaScript rule can reuse its pnpm install after a source-only change. Declare the lockfile and every config file pnpm reads as inputs, record `node_modules/.modules.yaml` as an output, and use `local-ci-prepare js --check-only` in `prepare.checks` to verify Node.js and pnpm before running a job with reused dependencies.

```json
{
	"inputs": [ ".nvmrc", ".npmrc", ".pnpmfile.cjs", "package.json", "pnpm-lock.yaml", "pnpm-workspace.yaml", "patches" ],
	"outputs": [ "node_modules/.modules.yaml" ],
	"checks": [ [ "woo-extension-tooling", "local-ci-prepare", "js", "--check-only" ] ],
	"steps": [ [ "woo-extension-tooling", "local-ci-prepare", "js" ] ]
}
```

Composer rules sharing one checkout must use the same locked dependencies and compatible install hooks because every rule prepares before any job runs.

Enable a rule only when its job environment has the required tools, using a pinned Docker image for PHP matrices with different versions. JavaScript preparation requires a full Node.js version in `.nvmrc` and the pnpm version pinned in `package.json`. A Node major version or LTS alias leaves the checks to GitHub Actions. Spelling requires typos 1.51.1. PHPStan jobs stay in Actions when the stub manifest configures a repository other than the public Packagist endpoint.

Frontend jobs that run JavaScript unit tests stay in GitHub Actions by default so they can publish coverage. For a test suite that produces no coverage report, set `config.wooLocalCi.jsCoverage` to `false` in `package.json` to allow local receipts. Docs-only jobs and frontend lint without unit tests can run locally without this setting.

### QIT packages and PHPUnit

The optional `qit-package` rule uses `local-ci-prepare qit-package` and the usual `local-ci-run` command. It runs the shared package checker from the `woocommerce/.github` commit that the plugin's PR workflow pins, so local and Actions results use the same checks. It runs in a temporary clone so its dependency install cannot race other jobs. It requires Bash, Git, curl, jq, zip, unzip, Node.js, npm and pnpm. It checks Playwright discovery and the generated reports without starting a store or signing in to QIT.

For PHPUnit, configure a named image per PHP version in `docker.images` and use `gh local-ci run --docker`. The image must run as a non-root user and provide the matching PHP CLI and extensions, Composer, WP-CLI, MySQL 8 server and clients, SVN, Git, Bash, jq, curl, tar and the Node.js and pnpm versions used by the launcher. Each job installs the committed plugin in a temporary clone and starts a fresh socket-only MySQL server. The installer only recreates its own database. For example, with a `php84` image and the plugin's tooling launcher, add this rule to `eligible`:

```json
{
	"id": "phpunit-84",
	"type": "phpunit",
	"image": "php84",
	"match": { "phpVersion": "8.4" },
	"sampleRate": 10,
	"prepare": { "steps": [ [ "bash", "bin/extension-tooling.sh", "local-ci-prepare", "phpunit", "8.4" ] ] },
	"run": [ "bash", "bin/extension-tooling.sh", "local-ci-run", "{command}" ]
}
```

The planner uses the shared PHPUnit matrix and preserves each leg's versions, environment, Composer script and post-test hook. If a leg requests the previous WordPress release, the planner consults the WordPress stable version API. An unavailable version leaves that leg in Actions. Custom provisioning, private plugin versions, coverage reports and PR version overrides stay in Actions. Only enable new rules after pinning a shared PR workflow that accepts them. Keep coding standards out of the shallow Docker checkout.

## Playwright configuration defaults

Use the shared defaults in `tests/e2e/playwright.config.js` with the extension's installed Playwright. The helper supplies the browser site URL, CI retries, focused-test checks, failure artifacts, timeouts, and reporters. Pass paths relative to your Playwright config or absolute paths. Omit `jsonReport` for suites that produce only HTML reports.

```js
const { defineConfig } = require( '@playwright/test' );
const playwrightDefaults = require( '@woocommerce/extension-tooling/playwright-defaults' );

module.exports = defineConfig( playwrightDefaults( {
	htmlReport: './test-results/playwright-report',
	jsonReport: './test-results/results.json',
} ), {
	testDir: './specs',
	workers: 1,
} );
```

Use the second config to set suite-specific projects, worker limits, storage state, and overrides.

### Wait for cart and checkout updates

Call `await waitForCheckoutUpdates( page )` using `@woocommerce/extension-tooling/wait-for-checkout-updates` to wait for active jQuery requests and pending WooCommerce cart and checkout store updates. For actions that schedule a later update, wait for the expected response or UI change in the test.

### Filter PHP debug logs

Use `@woocommerce/extension-tooling/php-warning-filter` with the log text and the path fragments for the tested plugins. The filter returns matching PHP errors, warnings, notices and deprecations. The extension reads the log and checks the result in its warnings project.

For suites that verify the debug log is connected to WordPress, map `./node_modules/@woocommerce/extension-tooling/bin/e2e-log-marker.php` to `wp-content/mu-plugins/e2e-log-marker.php` in the browser test environment. A request with `?e2e_log_marker=test-id` writes `e2e-log-marker-test-id` to the PHP log. Install the marker only on test sites.

## Webpack

Import the helpers from the extension's webpack configuration. Keep the entry paths, output paths and match patterns in that configuration.

```js
const includeScripts = require( '@woocommerce/extension-tooling/webpack-text-includes' );
const minifyBundleCopies = require( '@woocommerce/extension-tooling/webpack-dist-minify' );
```

- `includeScripts( [ [ source, destination ] ] )` expands classic scripts that use `include( 'relative/file.js' );`. It emits the regular asset and a `.min.js` copy for the caller's webpack minimizer. Limit the minimizer to `.min.js` files, for example `new TerserPlugin( { test: /\.min\.js$/ } )`, to keep the regular asset readable. Each `include()` must be on its own line; the build fails on any other `include()` line.
- `minifyBundleCopies( [ 'admin/*.js' ], [ 'frontend/**/*.js' ] )` emits minified copies of bundles matching the first list after dependency metadata is generated. Match only JavaScript assets in either list. The optional second list minifies matching assets in place, including `.min.js` assets, and takes precedence when both lists match. Copy mode skips a bundle that already has a `.min.js` asset, such as an `includeScripts` destination.

## Translation checks

Call the helper from a file run by `node --test`. Pass the extension root and its text domain. The helper uses `vendor/bin/phpcs` and `tools/i18n.xml` in that root. Set `<arg name="ignore-annotations"/>` in the ruleset so annotation comments cannot bypass the translation checks.

The helper checks that the ruleset rejects wrong text domains, using generated fixtures. It does not scan the extension's own files. Run `vendor/bin/phpcs --standard=tools/i18n.xml` on the extension source to check those.

```js
const path = require( 'node:path' );
const checkI18n = require( '@woocommerce/extension-tooling/check-i18n' );

checkI18n( {
	root: path.resolve( __dirname, '..' ),
	domain: 'your-extension',
} );
```

## Test and development environments

In the extension's `package.json`, use `woo-extension-env-start` for `env:test:start` and `woo-extension-env-dev-reset` for `env:dev:reset`. The extension supplies its existing `wp-env:test` and `env:dev:seed` scripts.

Add this mapping alongside the extension's existing `wp-content/bin` mapping in `.wp-env.json`.

```json
{
	"mappings": {
		"./wp-content/woo-extension-tooling": "./node_modules/@woocommerce/extension-tooling/bin"
	}
}
```

Use `wp-env run cli bash wp-content/woo-extension-tooling/seed-dev.sh wp-content/bin/seed_dev_plugin.sh` for `env:dev:seed`. Pass the fixture hook's path inside the container. Include WooCommerce Gateway Dummy in the development site's plugin list to use the seeded dummy payment method.

### Set up disposable sites with WP-CLI 3

Add the compatibility mu-plugin to the mappings in `.wp-env.json` and `.wp-env.test.json`. It restores unlimited PHP memory for WP-CLI and skips the WooCommerce setup redirect during CLI commands. Browser requests still get the normal setup redirect.

```json
{
	"mappings": {
		"wp-content/mu-plugins/wp-cli-compatibility.php": "./node_modules/@woocommerce/extension-tooling/bin/wp-cli-compatibility.php"
	},
	"lifecycleScripts": {
		"afterStart": "pnpm exec woo-extension-tooling check-wp-env-plugins \"${WOO_EXTENSION_TOOLING_WP_ENV_CONFIG:-.wp-env.test.json}\"",
		"afterReset": "pnpm exec woo-extension-tooling check-wp-env-plugins \"${WOO_EXTENSION_TOOLING_WP_ENV_CONFIG:-.wp-env.test.json}\""
	}
}
```

For single-site setups with WooCommerce, WooCommerce Gateway Dummy and the extension, add the lifecycle scripts above to catch commands that exit successfully without activating a plugin. The hooks use a POSIX shell. Pass `.wp-env.json` as the argument in the development config. Use the quoted config argument exactly as shown in `.wp-env.test.json` so the browser test site generator can replace it with `.wp-env.e2e.json` in the generated hooks.

If the test config also mounts a repository directory at `wp-content/mu-plugins`, ignore `wp-cli-compatibility.php` in that directory. Docker creates an empty mount target there and loads the package's file in the container.

### Provision a browser test store

For suites that switch between shortcode and block checkout, add the same `./wp-content/woo-extension-tooling` mapping to the browser test site. After resetting the site, call the provisioner in place of `wp_env_config.sh`. Keep the extension-specific `wp_env_config_plugin.sh` as the next step.

```sh
pnpm run wp-env:e2e run cli bash wp-content/woo-extension-tooling/provision-e2e-store.sh
```

The site needs Storefront, WooCommerce, and the extension's `WC_Docker_Provision_Manager` test mu-plugin. The script configures the block pages, creates the shortcode pages, and calls the mu-plugin's `wp wc docker-e2e provision` importer once. A failed WP-CLI step stops provisioning. Pass `--metric-units` if the suite expects kilograms and centimeters, as Product Bundles does.

### Switch checkout modes in test fixtures

In a test mu-plugin, load `checkout-mode.php` from the tooling bin mount and use the `Automattic\WooCommerce\ExtensionTooling\Checkout_Mode` trait. The fixture defines `THEME_LEGACY` and `THEME_BLOCKS`, registers its filters and decides when a request may switch modes. Add the tooling bin mapping to every test site that loads the fixture.

The package test suite requires a PHP CLI on `PATH` to exercise the checkout fixture.

## Lint and analysis presets

If your Stylelint config already disables `selector-class-pattern` for legacy SCSS, extend the shared overlay after the WordPress preset. Keep any file-specific rules in your own config.

```json
{
	"extends": [
		"@wordpress/stylelint-config/scss-stylistic",
		"@woocommerce/extension-tooling/stylelint/legacy-scss"
	]
}
```

Add `configs/phpstan.neon` from the pinned tooling source as the last entry in PHPStan's `includes` list. To use analysis level 8 and a two-process cap, remove the local `level` and `parallel.maximumNumberOfProcesses` settings, which take precedence over included values. Composer-only jobs can read the file directly from the same checkout. Keep the PHP target version, paths, bootstrap, stubs, and baseline in your extension config.

For PHPCS, extend the `WooCommerce-Core` standard from `woocommerce/woocommerce-sniffs`. Define text domains, PHP compatibility checks, and exclusions in the extension's ruleset.

## License

GPL-3.0-or-later. The helpers originated in WooCommerce Composite Products.
