# WooCommerce Playwright End-to-End Tests

This is the documentation for the e2e testing setup based on Playwright and `wp-env`.

## Table of contents

- [Pre-requisites](#pre-requisites)
- [Introduction](#introduction)
- [About the Environment](#test-environment)
- [Guide for writing e2e tests](#writing-e2e-tests)
- [Guide for using test reports](#test-reports)
- [Debugging tests](#debugging-tests)

## Pre-requisites

- Go through
  the [WooCommerce Monorepo prerequisites](https://github.com/woocommerce/woocommerce/blob/trunk/README.md#prerequisites)
  first, including the commands to get everything working.
- Install Docker and Docker Compose ([Installation instructions](https://docs.docker.com/engine/install/)).

Note, that if you are on Mac and you install Docker through other methods such as homebrew, for example, your steps to
set it up might be different. The commands listed in steps below may also vary.

If you are using Windows, we recommend
using [Windows Subsystem for Linux (WSL)](https://docs.microsoft.com/en-us/windows/wsl/) for running E2E tests. Follow
the [WSL Setup Instructions](./WSL_SETUP_INSTRUCTIONS.md) first before proceeding with the steps below.

## Introduction

End-to-end tests are powered by Playwright. By default, the test site is spun up using `wp-env`.

**Running tests for the first time:**

Start in the repository root folder:

- `pnpm install` (installs dependencies; PNPM uses the pinned Node version automatically)
- `pnpm --filter='@woocommerce/plugin-woocommerce' build` (builds WooCommerce locally)
- `cd plugins/woocommerce` (changes into the WooCommerce plugin folder)
- `pnpm env:e2e` (starts the `wp-env` based E2E test environment)
- `pnpm test:e2e` (runs all the tests in headless mode)

To re-create the environment for a fresh state:

`pnpm env:e2e:restart` (resets and restarts the E2E test environment)

Core and Blocks tests share the same E2E `wp-env` database but expect different fixture profiles. `pnpm env:start:blocks` seeds the Blocks profile on top of whatever the database already holds, and `pnpm test:e2e:*` runs against the environment's current state. The Blocks seed resets the shipping zones, tax classes, and tax settings it relies on, so running it after Core tests is safe for those. Other state a Core run leaves behind can still leak into the Blocks profile. If Blocks tests fail after Core tests ran on the same environment, run `pnpm env:e2e:restart` and then `pnpm env:start:blocks`. To go back to Core tests after Blocks, run `pnpm env:e2e:restart`.

You can refer to the pnpm scripts in the `package.json` file for more commands. Check out the `env:some-command` scripts
for managing the `wp-env` environment.

Other ways of running tests (make sure you are in the `plugins/woocommerce` folder):

- `pnpm test:e2e` (usual, headless run)
- `pnpm test:e2e --headed` (headed -- displaying browser window and test interactions)
- `pnpm test:e2e --debug` (runs tests in debug mode)
- `pnpm test:e2e page-loads.spec.ts` (runs a single test file - `page-loads.spec.ts` in this case)
- `pnpm test:e2e ./tests/e2e/tests/merchant` (runs all tests that are found in the `merchant` folder)
- `pnpm test:e2e --ui` (open tests in [Playwright UI mode](https://playwright.dev/docs/test-ui-mode)).

To see all the Playwright options, make sure you are in the `plugins/woocommerce` folder and
run `pnpm playwright test --help`

> [!TIP]
> 
> If you're looking on how to run the API tests (which are part of the same suite as the classic e2e tests), 
> they can be run as you would run any other tests folder in the suite. 
> Keep in mind that from a tool point of view they are only a folder in the main e2e tests project as any other folder.
> 
> For convenience, a `test:api` command is offered that will run all the tests in the `api-tests` folder against the 
> default environment, but this may change. You can always find the setup by checking the `package.json` scripts section and the `playwright.config.js`.
>

## Fast E2E environment

`pnpm --filter=@woocommerce/plugin-woocommerce env:e2e` is plain `wp-env start`.
The provisioning hook (`tests/e2e/bin/env-provision.sh`) captures the seeded
store the first time it runs and restores it on every later start, so bringing
the environment up is fast and **the database and uploads are reset to the
seeded baseline every time**.

- The first start provisions and captures a baseline; later starts restore it in
  a single container call instead of re-running the ~10-step provisioning.
- `pnpm env:e2e:rebuild` forces a fresh provision and recaptures the baseline.
  Editing `env-provision.sh` does the same automatically, and so does any change
  wp-env itself notices (WordPress core, plugin zips, PHP version, ports): its
  self-heal wipes the web root, taking the baseline with it.
- Only the DB and `wp-content/uploads` are reset; other filesystem changes are not.
- For interactive development (no auto-reset), use `pnpm env:dev` instead.
- wp-env counts `--debug` as part of its configuration, so alternating between
  `pnpm env:e2e` and `pnpm env:e2e --debug` re-provisions each time you switch.
  Pick one for a given environment and stick with it.

### Starting the environment from the test run

The Playwright config declares the environment as its `webServer`, so running the
suite starts it when it is not already up — no separate step:

```sh
pnpm playwright test --config=tests/e2e/playwright.config.ts --project=core-parallel
```

When the environment *is* already running, Playwright reuses it and does not
re-run the start command, which means the store is **not** reset for that run.
Run `pnpm env:e2e` first when you want a clean store.

### Ports

Each checkout gets its own port, derived from its path by
`tests/e2e/bin/find-port.mjs`, so several worktrees can run at once — wp-env
keys its instance directory off the config file path, so the environments are
already isolated from one another. The port is derived rather than probed
because it has to stay *stable*: wp-env folds it into its own config checksum,
so starting on a different port would reconfigure the environment and force a
re-provision every run.

Both `pnpm env:e2e` and the Playwright config resolve the port through that same
script, so starting the environment by hand and letting the test run start it
agree on where it lives.

Under `CI` the configured port in `.wp-env.e2e.json` is used instead: each job
has a runner to itself, and the k6 and metrics suites read the port in a separate
process that would not see a derived one.

Override it when a port is taken by something else:

```sh
export WP_ENV_PORT=8186
```

Setting `BASE_URL` (directly or in `tests/e2e/.env`) points the suite at a site
it does not manage — an external host, or a wp-env you started yourself — and
disables both the port derivation and the automatic start.

## Test environment

The e2e test environment configuration can be found in the `.wp-env.e2e.json` file in the `plugins/woocommerce`
folder (the `.wp-env.json` file configures the separate dev environment, and `.wp-env.test.json` the lean PHP-unit environment).

### PHP coverage in CI

See the [PHP version guidelines](https://github.com/woocommerce/woocommerce/blob/trunk/docs/contribution/testing/php-version-coverage.md) for how to choose PHP versions and where they are covered by E2E and PHP unit tests.

The policy lives in `config.ci.tests` in `plugins/woocommerce/package.json`, using each job's `events` and `testEnv.config.phpVersion`. PHP 7.4 and 8.5 have separate nightly entries and report names; the existing report names represent PHP 8.3. When updating the policy, keep the routine version aligned with store usage and update the latest nightly version as WooCommerce adopts a newer PHP release.

Custom on-demand triggers run their selected jobs with the configured PHP version; `core-e2e-php-8.5` remains available for PHP 8.5. Tests against existing hosted sites also keep the host's PHP version. Local E2E environments continue to use `.wp-env.e2e.json`; set `WP_ENV_PHP_VERSION=8.3` when starting the environment to reproduce routine CI coverage.

For more information on how to configure the test environment for `wp-env`, please check out
the official [documentation](https://github.com/WordPress/gutenberg/tree/trunk/packages/env).

### Alternate environments

The test site URL and the credentials can be set via environment variables. If no variables are set, the defaults will be used,
as configured in the `test-data/data.js` file.

If you'd like to overwrite the default values to run against a different environment (external host for
example), you can create a `.env` file in `tests/e2e/`:

```bash
BASE_URL='https://www.example.com'
ADMIN_USER='admin.username'
ADMIN_PASSWORD='admin.password'
CUSTOMER_USER='customer.username'
CUSTOMER_PASSWORD='customer.password'
```

> [!WARNING]
> Running the tests using the `test:e2e` command will overwrite the `.env` file! If you want to use your own custom `.env` 
> file you should read further on how to create an alternative env, or you should run the tests using the raw Playwright 
> command: `pnpm playwright ...`

There are some pre-defined environments set in the `tests/e2e/envs` path.
Each folder represents an environment, and contains a setup script, a `playwright.config.js` file and optionally an
encrypted `.env` file.
Running the tests with one of these environments will first decrypt the `.env.enc` file if it exists, execute the setup 
script and then run the tests using the configuration in the `playwright.config.js` file.

To run the tests using one of these environment, you can use the `test:e2e:with-env` script. Some examples:

```bash
# Runs the tests using the gutenberg-stable environment, 
# which is set up to run a subset of relevant tests against a wp-env instance with the latest stable version of the Gutenberg plugin
pnpm test:e2e:with-env gutenberg-stable

# Runs the tests using the default-pressable environment, 
# which is an external site configured to run the tests against a permanent environment. 
# The envs/default-pressable/.env.enc file will be decrypted into .env and used to set the required environment variables
pnpm test:e2e:with-env default-pressable

# Runs all the tests with the default environment. `pnpm test:e2e` already does that, but only runs e2e, ignoring the API tests.
pnpm test:e2e:with-env default 
```

To decrypt the .env file, the `E2E_ENV_KEY` environment variable must be set.
If you're an a11n you can find the key in the Secret Store.
Run with the `E2E_ENV_KEY` environment variable set:

```bash
E2E_ENV_KEY='your-key' pnpm test:e2e:with-env default-pressable
```

### Creating an alternate environment

If you need to create a new pre-defined environment, you can follow these steps:

- create a new folder in the `tests/e2e/envs` directory with the name of the environment.
  Example: `tests/e2e/envs/my-new-env`
- create an `env-setup.sh` file in the new folder. This file should contain any setup steps for the environment. This
  will run before any test execution.
- create a `playwright.config.ts` file in the new folder. This file should contain the configuration for the
  environment.
  It's recommended that the config extends the default configuration and only updates the necessary values.

> [!NOTE]
> If you previously created a custom environment with a `playwright.config.js` file, it will still work — the test runner falls back to `.js` when no `.ts` config is found. However, new environments should use `.ts`.

- if you need to store an encrypted `.env` file, first create the `.env` file in the `tests/e2e` folder, then
  run `E2E_ENV_KEY='your-key' ./tests/e2e/bin/dotenv.sh -e my-new-env`. This script command will encrypt the `.env`
  file into `tests/e2e/envs/my-new-env/.env.enc`.

> [!TIP]
> Creating an environment directory starting with `_local` will make it ignored by git, so you can store your local environment configurations without worrying about accidentally committing them.
> Example: _local_my-own-jn-testing-site

### QIT environment

`tests/e2e/envs/qit` builds the `woocommerce/core-e2e-tests` and `woocommerce/core-api-tests` test packages that [QIT](https://qit.woo.com/) runs against extensions. The WooCommerce team maintains it: the spec lists, the mu-plugins, the runner and the package manifests.

- `e2e-specs.txt` and `api-specs.txt` list the specs each package runs, one path per line, relative to `tests/e2e`. A spec runs on QIT only when it is in a list. The packages copy the listed specs unchanged.
- `playwright.config.ts` defines the `qit-e2e` and `qit-api` projects from those lists. It excludes tests tagged `@skip-on-qit` (`tags.SKIP_ON_QIT`) or `@skip-on-external-env`.
- `bin/run-playwright.php` is what QIT runs. It maps the QIT site's URL and admin credentials to `BASE_URL`, `ADMIN_USER` and `ADMIN_PASSWORD`, and sets `IS_QIT=true`.
- With `IS_QIT=true`, `wpCLI()` sends commands to the site's REST bridge (`mu-plugins/wp-cli-bridge.php`) instead of `wp-env`, because QIT sites have no `wp-env`. The bridge supports only the commands the listed specs use and rejects any other.

Tag a test `@skip-on-qit` when it is in a listed spec but can't pass on a QIT site, for example because it needs a WP-CLI command the bridge doesn't support or a site set up the way `wp-env` sets it up. When you add a spec to a list, check that its `wpCLI()` calls are ones the bridge supports, and add any it needs. Tag a test that uses `setFilterValue()` (`utils/filters.ts`) too: QIT sites don't read the `e2e-filters` cookie, so its filters wouldn't take effect.

To check which tests a list selects, against the local E2E environment (there is no `env-setup.sh`, so pass `-x`):

```bash
pnpm test:e2e:with-env -x qit --project=qit-e2e --list
```

To build both packages from this branch into a directory, from `plugins/woocommerce`:

```bash
node tests/e2e/envs/qit/build-packages.mjs "$(mktemp -d)"
```

The build fails before copying anything if a list has a blank, repeated or missing entry, or a path outside `tests/`.

The `QIT test packages` workflow (`.github/workflows/qit-test-packages.yml`) builds both packages, checks their manifests with the QIT CLI's parser and zips them on every pull request that touches the files they are built from. In `woocommerce/woocommerce` it also publishes them: both zips under each label in turn, then `package:show` must return each zip's checksum, and the run stops at the first failure.

- Each time the `Nightly builds` workflow succeeds, `trunk` publishes `nightly` from the commit that run built, which it records in its `nightly-commit-<attempt>` artifact. When it fails or doesn't run, `nightly` stays where it is. A recorded commit that isn't in the history of `trunk`, or that GitHub can't compare to it, fails the run and isn't published.
- A push to `release/x.y` publishes `x.y-rc-<7-character commit SHA>`, and `x.y` too until the line has its first final tag `x.y.0`: QIT resolves a beta or RC store to `x.y`, and falls back to `nightly` while no `x.y` exists. A push that is no longer the branch head when its publish starts skips its label.
- Publishing a GitHub release for the tag `x.y.z` moves `x.y`, and `latest` too when x.y is the line of the stable version on WordPress.org. Beta and RC releases publish nothing themselves.

A manual run on `trunk`, a release branch or a release tag publishes the same labels; on `trunk` it builds the commit `Nightly builds` recorded last. Publishes from release branches and tags wait for each other in one queue, and `nightly` publishes in another. The publish job works out the labels when it starts. A commit that is no longer the latest successful nightly's, a tag that is no longer the newest of its line, or a release branch commit that is no longer the branch head publishes nothing, so a re-run never moves a label back. On `trunk`, that check runs `ci/nightly-commit.sh` from the workflow's commit, so the build it checks can't change it.

QIT runs a store on 11.5.2 against the `11.5` tests, so once the line has a final tag they follow its last release tag, not fixes still on the release branch. When a release of a new line is published before the stable tag moves to that line, `latest` stays on the previous line and the run says so. When `Release: Update stable tag` moves the stable tag to a new line whose release is already published, it starts a run from that line's newest release tag, which moves `latest`. A release published after the stable tag moves `latest` from its own run.

The workflow alerts Slack #qit when a build or publish from `trunk`, a release branch or a tag fails or is cancelled, and when a `Nightly builds` run on `trunk` doesn't succeed. `Release: Update stable tag` alerts there too when it moves the stable tag but doesn't start the run a new stable line needs, or fails before it knows whether one is needed. Nothing alerts for a nightly, a release branch push or a published release whose run GitHub never creates, for example because the workflow is disabled. Both alerts need the `QIT_SLACK_CHANNEL` repository secret, with the channel's ID, and the bot behind `E2E_SLACK_TOKEN` must be able to post in that channel. Otherwise the alert's Slack step fails.

When a later run publishes `nightly` from `trunk`, it replies in the thread of each `trunk` alert it fixes. The alert for a `Nightly builds` run that left no record of its commit, as when its build fails, stays open until a nightly that started after it is published. Each alert is kept as a `qit-nightly-alert-<nightly>-<timestamp>` artifact, with the `Nightly builds` run and attempt that led to it (or `manual`) and its Slack timestamp, and the answered ones in `qit-nightly-closed-alerts-<attempt>`; if the second isn't uploaded, or is deleted, its alerts are answered again. To retry a run, use "Re-run failed jobs": "Re-run all jobs" can drop the artifacts of the run's earlier attempts, so its own alert gets no reply and the ones it answered can be answered again. If a reply fails, the publish still succeeds and the next one tries again, for alerts of the last 31 days. Alerts from release branches, tags and `Release: Update stable tag` get no reply.

CI publishes nothing for a line below `VERSION_FLOOR` in `ci/labels.mjs`. Raise it when QIT stops running an older line from these packages.

Run the packaging tests from `plugins/woocommerce`, after `pnpm install`. `ci/workflow.test.mjs` reads the workflow file, evaluates the condition that starts a build with GitHub's expression library, pins the checkouts of the publish job, and runs its check that a nightly, a release branch or a tag is still the newest. The manifest tests need a checkout of [the QIT CLI](https://github.com/woocommerce/qit-cli) at the commit the workflow pins, with `composer install --no-dev` run in its `src/`. Without `QIT_CLI_SRC` they are skipped, or fail when `CI` is set.

```bash
QIT_CLI_SRC=/path/to/qit-cli/src node --test tests/e2e/envs/qit/ci/*.test.mjs
vendor/bin/phpunit --no-configuration tests/e2e/envs/qit/tests/RunPlaywrightTest.php
```

## Writing e2e tests

There are no hard rules for writing tests, but use your common sense when it comes to code duplication and layers of
abstractions. The tests should be easy to read and maintain.
We think that Playwright offers a good balance between simplicity and power, so we recommend using it as it is.

Still, here's a few tips to get you started:

- create isolated tests
- use fixtures for common setup steps
- create utils for common actions
- use web first assertions
- when locating elements, prioritize user-facing attributes

Playwright's Best Practices guide is a good
read: [Playwright Best Practices](https://playwright.dev/docs/best-practices).

### Parallel, locked, and serial specs

Core and Blocks specs each run in two Playwright projects on one shared site. The parallel project runs specs in several workers at the same time. The serial project runs them one at a time, in one worker.

| Project | Specs | Workers | After each test | Command |
| --- | --- | --- | --- | --- |
| `core-parallel` | Core specs not in `serialRunSpecs` | Several | Nothing | `pnpm test:e2e:core-parallel` |
| `core-serial` | Core specs in `serialRunSpecs` | 1 | Nothing | `pnpm test:e2e:core-serial` |
| `blocks-parallel` | Blocks specs not in `blocksSerialSpecs` | Several | Nothing | `pnpm test:e2e:blocks:parallel` |
| `blocks-serial` | Blocks specs in `blocksSerialSpecs` | 1 | Database reset | `pnpm test:e2e:blocks:serial` |

Both lists are in `playwright.config.ts`. A spec that is not on a list runs in the parallel project.

Run one project at a time, as CI does: each project runs in its own CI jobs. A serial spec changes state that parallel specs read, and the `blocks-serial` database reset deletes the data of the tests that run in parallel. `pnpm test:e2e:blocks` runs `blocks-parallel` first, then `blocks-serial`.

Put each new spec in the first of these three types that works for it:

1. **Parallel.** The spec does not change site-wide state. It makes its own products, orders, customers, pages, and templates, with unique names, and does not change shared settings. It cleans up what it makes, because `core-parallel` and `blocks-parallel` do not reset the database.
2. **Parallel with a lock.** The spec changes a site-wide option, but only specs that change the same option read it. Give all those specs the same [test lock](https://playwright.dev/docs/test-parallel#test-locks) from `locks` in `fixtures/fixtures.ts`. Specs that share a lock never run at the same time, in any worker or project. Add a new entry to `locks` if none fits. Set the option back in `afterEach` or `afterAll`.

    ```ts
    import { test, locks } from '../../fixtures/fixtures';

    test.describe( 'Email settings', { lock: locks.EMAIL_FEATURE_FLAGS }, () => {
    	// ...
    } );
    ```

    The projects do not use `fullyParallel`, so one worker runs a whole spec file. A lock on one test holds for the whole file, including `beforeAll` and `afterAll`. Blocks specs import `locks` from the same file.

3. **Serial.** Use this type only when the first two cannot work: the spec changes a setting that many other specs read, such as tax, store address, permalinks, the active theme, or a site-wide template. A lock cannot help here, because the specs that read the setting do not take the lock. Add the spec to `serialRunSpecs` or `blocksSerialSpecs`, under the comment that gives the reason.

A spec that changes a setting only for itself can often use its own data instead, for example its own tax class, customer, product, or template. Each serial spec makes the serial project slower and adds to the CI time of every pull request.

### Gotchas

- **Never run two wp-env commands at once.** Await each `wpCLI` call (or any other helper that shells out to `wp-env`, such as `getInstalledWordPressVersion`) before starting the next, and keep them out of `Promise.all`. Every wp-env command rewrites `wp-env-cache.json` in the environment's work directory without locking, so two overlapping commands can drop its `runtime` key. From then on every wp-env command, `run` and `destroy` included, fails with "Environment not initialized. Run `wp-env start` first." until the environment starts again, so one overlap breaks every later spec in the CI job. Overlapping a single `wpCLI` call with browser work such as `page.goto` is fine, since that doesn't start wp-env.

## Test helper plugins

Some E2E suites need fixture mechanisms that can't be expressed cleanly with REST or WP-CLI alone — for example, filter-driven content overrides, server-side event mirroring, or synchronous triggers for normally-scheduled jobs. These ship as small PHP plugins under `tests/e2e/test-plugins/`.

### Convention

Every always-on or externally downloaded helper is a **self-contained folder** at `tests/e2e/test-plugins/<slug>/<slug>.php` (the main file matches the folder name), with a full plugin header (`Plugin Name`, `Description`, `Version`, `Requires PHP`, `Author`). Never bind-mount an individual `.php` file — mount a folder or download a zip. The per-test block plugins under `blocks/` are single files, but their whole parent folder is mounted at once (see below).

Keep `Requires PHP` at the **lowest PHP version any E2E environment runs** (currently `7.4`, the same floor as WooCommerce itself) and keep the helper's code compatible with it. WordPress silently refuses to load a plugin whose `Requires PHP` is higher than the running version: it still reports as active, but none of its hooks run and its REST routes return `rest_no_route` (404).

How a helper is wired up depends on when it needs to be active:

- **Always-on helpers** are listed in `.wp-env.e2e.json`'s `plugins` array, which mounts the folder **and auto-activates** it. Do not add a manual `wp plugin activate …` line for these. Current always-on helpers:
    - `woocommerce-e2e-test-helper` — the general-purpose helper bundle, covering four concerns in one plugin:
        - **Filter setter** — registers WordPress filters from an `e2e-filters` cookie so tests can override filtered values on the fly.
        - **Process waiting actions** — runs the Action Scheduler queue synchronously when a request carries the `?process-waiting-actions` query param (used by the analytics suite so order data lands in reports immediately).
        - **Test helper REST API** — endpoints (`e2e-feature-flags`, `e2e-options`, `e2e-theme`) for toggling feature flags, setting/deleting options and switching themes during a test.
        - **Timing overrides** — fixed filters removing production delays and throttles that only slow tests down or make them flaky: WordPress' comment flood protection, and the 1-minute wait before the first Back in Stock Notifications batch. Unconditional rather than cookie-driven, because they must also apply to REST requests made outside the browser.
    - `wc-email-template-sync-test-helper` — see below (email template sync fixtures for RSM-146).
- **Per-test block plugins** live in `tests/e2e/test-plugins/blocks/`, mounted (not auto-activated) via the `woocommerce-blocks-test-plugins` mapping. They change store behavior, so they must not act for every test.
    - The plugins in `COOKIE_GATED_TEST_PLUGINS` (`utils/blocks/test-plugins.ts`) are activated once by `blocks setup`. Each one acts only on requests that send a cookie named after its slug. A spec turns one on for its own browser context with `enableTestPlugin( context, '<plugin>' )`, so the spec can run in `blocks-parallel`.
    - To change a store option for one spec, call `overrideOptions( context, { <option>: <value> } )` instead of writing the option. The `option-override` plugin then changes the option only for that browser context. Add new options to the allowed list in `option-override.php`.
    - The other plugins are activated and deactivated by the spec that needs them (e.g. `wp plugin activate woocommerce-blocks-test-plugins/<file>.php`). Specs that do this are serial, because the plugin acts for all workers and `activatePlugin` races other specs on the `active_plugins` option.

`woocommerce-cleanup` also lives under `test-plugins/`, but it is **not** in the wp-env `plugins` array — it's an on-demand site-reset tool installed only by the external (non-wp-env) setup path, `bin/test-env-setup-external.sh`.

### `wc-email-template-sync-test-helper`

Powers the `tests/email-editor/update-propagation/` suite (RSM-146). Exposes:

- An option-driven filter override for `woocommerce_email_block_template_html`.
- REST endpoints under `/wp-json/wc-email-test-helper/v1/` for seeding posts, triggering sweeps synchronously, reading post content and canonical hashes, and writing typed option values.

The plugin is dormant when its driving options are empty. It has a `WP_DEBUG` plus `X-Playwright` header safety rail to prevent accidental activation outside test contexts.

If a test fails with `404` on a `/wp-json/wc-email-test-helper/v1/` route, the plugin isn't loaded — run `pnpm env:e2e:restart`.

The PR-tier subset of these tests can be run locally with:

```sh
pnpm test:e2e:email-update-propagation:pr
```

To run the full suite (the PR-tier plus nightly-only scenarios):

```sh
pnpm test:e2e:email-update-propagation:nightly
```

In CI, the full suite runs as part of the existing "E2E tests: parallel" jobs — no separate workflow entry is required.

## Test reports

The tests generate these reports after the run:

- A Playwright JSON report.
- A [CTRF](https://ctrf.io/) JSON report.
- A Playwright HTML report, on local runs only.
- A JUnit report, in CI only.

By default, they are saved inside the `test-results` folder.

### Viewing the Playwright HTML report

Use the `playwright show-report $PATH_TO_PLAYWRIGHT_HTML_REPORT` command to open the report. For example, assuming that
you're at the root of the WooCommerce monorepo, and that you did not specify a custom location for the report, you would
use the following commands:

```bash
cd plugins/woocommerce
pnpm exec playwright show-report tests/e2e/test-results/playwright-report
```

For more details about the Playwright HTML report, see
their [HTML Reporter](https://playwright.dev/docs/test-reporters#html-reporter) documentation.

## Debugging tests

For Playwright debugging, follow [Playwright's documentation](https://playwright.dev/docs/debug).
