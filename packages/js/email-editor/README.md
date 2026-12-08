# WooCommerce Email Editor

This is the WooCommerce Email Editor package - a JavaScript library for building and customizing email templates. While currently integrated with WooCommerce, this package is designed to be used as an independent library in other projects.

You can try the email editor in [the WordPress Playground](https://playground.wordpress.net/?blueprint-url=https://raw.githubusercontent.com/woocommerce/woocommerce/refs/heads/trunk/packages/js/email-editor/blueprint.json).

This JavaScript package is designed to work in conjunction with its PHP counterpart, which can be found in the same repository at `packages/php/email-editor`. Both packages are required for full functionality.

## Requirements

-   WordPress 7.0 or newer

## Initializing the editor

> **Note:** The `initializeEditor` function is currently experimental and its API is subject to change in future releases. Please be aware that breaking changes may occur.

To use the email editor in your project, you'll need to initialize it using the `initializeEditor` function. The editor requires certain data to be set on the global `window.WooCommerceEmailEditor` object before initialization:

```javascript
// First, set up the required data on the window object
window.WooCommerceEmailEditor = {
    current_post_type: '', // The post type of the current post
    current_post_id: '', // The ID of the current post
    current_wp_user_email: '', // The email of the current user
    editor_settings: {
        // Standard block editor settings, plus email-editor-specific options.
        // See the "Editor settings" section below for available options.
    },
    editor_theme: {}, // The block editor theme
    user_theme_post_id: '', // The ID of the user theme post
    urls: {
        listings: '', // optional: The URL for the listings page
        send: '', // optional: The URL for the send button
        back: '', // optional: The URL for the back button (top left corner)
    },
};

// Then initialize the editor with the HTML element ID
import { initializeEditor } from '@woocommerce/email-editor';
initializeEditor( 'email-editor-container' );
```

The `initializeEditor` function accepts a single parameter:

-   `htmlId` (required): The ID of the HTML element where the editor will be mounted

Make sure to set up the required data on `window.WooCommerceEmailEditor` before calling `initializeEditor`.

### Editor settings

The `editor_settings` object (or `config.editorSettings` when using `ExperimentalEmailEditor`) accepts all standard WordPress block editor settings plus the following email-editor-specific options:

| Setting                      | Type      | Default | Description                                                                                                                                                                                                                                                   |
| ---------------------------- | --------- | ------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `isFullScreenForced`         | `boolean` | `false` | When `true`, the editor is always rendered in fullscreen mode and the user cannot toggle it off. The "More menu" is hidden and a back button is shown in the header.                                                                                          |
| `displaySendEmailButton`     | `boolean` | `false` | When `true`, a "Send" button is displayed in the editor header, allowing users to publish/send the email directly from the editor.                                                                                                                            |
| `disableSnackbarNotices`     | `boolean` | `false` | When `true`, the editor does not render its own snackbar notices. Pinned and validation notices are unaffected.                                                                                                                                               |
| `readOnlySiteIdentityBlocks` | `boolean` | `false` | When `true`, the Site Title and Site Logo blocks show the site's title and logo but can't change them, so saving an email never changes site settings. Users can transform them into a Heading or Image block to use a different title or image in the email. |

## Exports

### Components

#### `ExperimentalEmailEditor`

A React component alternative to `initializeEditor`. Renders the email editor inline instead of mounting it to a DOM element by ID. Accepts a `config` prop directly, removing the need for `window.WooCommerceEmailEditor`. Cleans up global editor settings on unmount.

> **Note:** This component is experimental and its API is subject to change.

```jsx
import { ExperimentalEmailEditor } from '@woocommerce/email-editor';

<ExperimentalEmailEditor
    postId="123"
    postType="email"
    config={ {
        editorSettings: {
            // Standard block editor settings, plus email-editor-specific
            // options. See the "Editor settings" section for details.
        },
        theme: {
            /* ... */
        },
        urls: { listings: '/emails', back: '/' },
        userEmail: 'user@example.com',
        globalStylesPostId: 456,
    } }
/>;
```

#### `SendPreviewEmail`

A modal component for sending test emails. Provides email validation, sending status feedback, error handling, and success confirmation. Integrates with the email editor store to manage modal state.

> Requires the store to be initialized via `createStore()`, `initializeEditor`, or `ExperimentalEmailEditor`.

```jsx
import { createStore, SendPreviewEmail } from '@woocommerce/email-editor';

createStore();
// ...
<SendPreviewEmail />;
```

#### `RichTextWithButton`

A WordPress `RichText` input enhanced with a button for inserting personalization tags (e.g., customer name, order details) into email content.

> Requires the store to be initialized via `createStore()`, `initializeEditor`, or `ExperimentalEmailEditor`.

```jsx
import { createStore, RichTextWithButton } from '@woocommerce/email-editor';

createStore();
// ...
<RichTextWithButton
    label="Email Subject"
    placeholder="Enter email subject..."
    attributeName="subject"
    attributeValue={ currentSubject }
    updateProperty={ ( name, value ) => setEmailProperty( name, value ) }
/>;
```

### Hooks

#### `useIsEmailEditor`

Returns `true` when the current context is the email editor. Checks the email editor store and compares the current post ID/type against the editor's configuration. Returns `false` if the store is not initialized.

> Requires the store to be initialized for meaningful results.

```js
import { createStore, useIsEmailEditor } from '@woocommerce/email-editor';

createStore();
// ...
const isEmailEditor = useIsEmailEditor();
```

#### `usePreviewTemplates`

Generates preview data for email templates by merging template layouts with content. Optionally includes recent email posts.

> Requires the store to be initialized.

```js
import { createStore, usePreviewTemplates } from '@woocommerce/email-editor';

createStore();
// ...
const [ templates, recentPosts, hasRecentPosts ] = usePreviewTemplates();
```

#### `useEmailCss`

Generates complete CSS styles for the email editor by merging editor theme settings, user customizations, and layout configurations.

> Requires the store to be initialized.

```js
import { createStore, useEmailCss } from '@woocommerce/email-editor';

createStore();
// ...
const [ styles ] = useEmailCss();
```

### Store

#### `storeName`

The store identifier: `'email-editor/editor'`. Use with `@wordpress/data` `select()` and `dispatch()` calls.

#### `createStore`

Registers the email editor Redux store with `@wordpress/data`. Safe to call multiple times; returns the existing store if already registered.

```js
import { createStore } from '@woocommerce/email-editor';

createStore();
```

### Event tracking

#### `recordEvent`, `recordEventOnce`, `debouncedRecordEvent`

Analytics tracking utilities. Events are prefixed with `email_editor_events_` and only recorded when tracking is enabled. `recordEventOnce` deduplicates per session. `debouncedRecordEvent` waits 700ms to batch rapid actions.

```js
import {
    recordEvent,
    recordEventOnce,
    debouncedRecordEvent,
} from '@woocommerce/email-editor';

recordEvent( 'button_clicked', { buttonType: 'save' } );
recordEventOnce( 'editor_loaded' );
debouncedRecordEvent( 'content_typed', { length: 42 } );
```

#### `isEventTrackingEnabled`

Returns whether event tracking is currently enabled.

```js
import { isEventTrackingEnabled } from '@woocommerce/email-editor';

if ( isEventTrackingEnabled() ) {
    // perform tracking work
}
```

## Workflow Commands

We use `pnpm` run scripts to run the commands. You can run them using `pnpm run <command>`.
Please start with `pnpm install`.

```bash
pnpm run build                              # runs the build command
pnpm run start                              # starts the webpack development server
pnpm run lint:css                           # runs stylelint on all .scss files
pnpm run lint:css-fix                       # fixes errors reported by `pnpm run lint:css`
pnpm run lint:js                            # runs eslint on all js and ts files (including the .jsx and .tsx versions)
pnpm run lint:js-fix                        # fixes errors reported by `pnpm run lint:js`
pnpm run lint:lang:types                    # runs type check on all typescript files
pnpm run format                             # runs prettier on files. This uses WordPress coding standards.
pnpm run test:js                            # runs JS component test using Jest
```

## Development

### Main parts

**Email Editor** – JS application. Custom editor built with WordPress (`@wordpress`) JS packages. Most important ones are `@wordpress/block-editor`, `@wordpress/editor`, `@wordpress/data` and `@wordpress/components`. There is also some PHP code to bootstrap the editor.
**Storage** – we store email content as custom post-type + we use templates (a couple of dummy hardcoded templates) to carry shared parts of the content (header, footer) and style settings. Currently, we store complete style settings per template.
**Renderer** – responsible for converting saved HTML from Gutenberg editor to HTML for email clients.
**Theme Controller** – The theme controller is used to generate settings and styles for the editor. We can define which features for working with content are available in settings. The styles are also used in the Render.

### Dependencies

#### Text domain

Translation function calls (`__()`, `_x()`, `_n()`, `_nx()`) in this package use the `__i18n_text_domain__` identifier as their text domain argument rather than a hardcoded string literal, so each consumer plugin can extract and translate strings under its own text domain.

If the identifier is not substituted at bundle time, the package falls back to `'woocommerce'` at runtime so the editor still loads — strings then resolve under the `woocommerce` text domain (matching the package's pre-1.11 behaviour, where the domain was hardcoded). To extract and translate strings under a different text domain, consumers should substitute the identifier at bundle time, typically with [`webpack.DefinePlugin`](https://webpack.js.org/plugins/define-plugin/):

```js
// consumer webpack.config.js
const webpack = require( 'webpack' );

module.exports = {
    // …
    plugins: [
        new webpack.DefinePlugin( {
            __i18n_text_domain__: JSON.stringify( 'your-text-domain' ),
        } ),
    ],
};
```

For Jest (or any non-webpack test runner), the runtime fallback applies, so unit tests will see strings under the `woocommerce` domain by default. Set the identifier on the global in the consumer's test setup file to override:

```js
globalThis.__i18n_text_domain__ = 'your-text-domain';
```

#### Packages that must be bundled

The email editor package depends on a few `@wordpress/*` packages that are **not enqueued by WordPress core**. Unlike most `@wordpress/*` packages, they are not available globally in WordPress environments and must be bundled:

-   `@wordpress/global-styles-engine` (since 1.4.3)
-   `@wordpress/ui` (since 2.5.0)
-   `@wordpress/dataviews` (since 3.0.0)
-   `@wordpress/kebab-case` and `@wordpress/react-inert-value` (since 3.0.0, imported by `@wordpress/dataviews`)

**Impact**: If your build configuration marks all `@wordpress/*` packages as externals (common in webpack configs), you will encounter runtime errors such as `"Cannot find module '@wordpress/global-styles-engine'"`.

**Solution**: Configure your webpack dependency extraction plugin to bundle these packages instead of treating them as externals:

```javascript
new DependencyExtractionWebpackPlugin( {
    requestToExternal( request ) {
        if (
            request === '@wordpress/global-styles-engine' ||
            request === '@wordpress/ui' ||
            request === '@wordpress/dataviews' ||
            request === '@wordpress/kebab-case' ||
            request === '@wordpress/react-inert-value'
        ) {
            // Return null to bundle this package instead of treating it as external
            return null;
        }
        // ... handle other dependencies
    },
} );
```

### Email Editor

-   Bootstrapped in the plugin in the [email editor controller](https://github.com/mailpoet/mailpoet/blob/13bf305aeb29bbadd0695ee02a3735e62cc4f21f/mailpoet/lib/EmailEditor/Integrations/MailPoet/EmailEditor.php)
-   **Components folder** - basically the whole UI of the editor. Most of Gutenberg's blocks magic happens in block-editor folder.
-   **Hooks folder** – several custom hooks mostly to help us pass around data and process data from the store or combine them from multiple stores.
-   **Store folder** – classic `wordpress/data` store. We try to use stores from packages we build on as much as possible, but sometimes we need to add an action etc.
-   **Layouts folder** – contains one layout. Gutenberg support flex, grid but these can't be used because email clients don't support them. Flex-email is restricted layout that supports some features from flex. It is used for buttons.
-   **Blocks folder** – when we add support for block, we usually need to do some adjustments and hide some styling options. This is done via Blocks API and save in this folder.
-   **Lock-unlock** – key to open the Pandora box with private components from WP packages
-   **.sccs files** – we don't write much CSS. We load styles for the post editor (this is done in page controller) but sometimes we need some adjustments of have a custom ui
-   **Custom blocks** - MailPoet custom blocks should be built in [mailpoet-custom-email-editor-blocks folder](https://github.com/mailpoet/mailpoet/tree/13bf305aeb29bbadd0695ee02a3735e62cc4f21f/mailpoet/assets/js/src/mailpoet-custom-email-editor-blocks)

## Email clients

### WEB CLIENTS

| Client                  | Platform | Versions to Support                            | Rendering Engine | Percentage (Litmus) | Litmus Check | Note                                                                            |
| ----------------------- | -------- | ---------------------------------------------- | ---------------- | ------------------- | ------------ | ------------------------------------------------------------------------------- |
| Gmail.com               | Browser  | Latest: Chrome, Firefox, Edge, Safari + mobile | WebKit/Gecko     | -/-                 | Yes          | Combined with apps it is around 30%. Mobile Web is not covered by Litmus tests. |
| Yahoo! Mail             | Browser  | Latest: Chrome, Firefox, Edge, Safari          | WebKit/Gecko     | 3.37/2.89           | Yes          |                                                                                 |
| Outlook.com + Office365 | Browser  | Latest: Chrome, Firefox, Edge, Safari          | WebKit/Gecko     | -/0.67              | Yes          |                                                                                 |
| Web.de                  | Browser  | Latest: Chrome, Firefox, Edge, Safari          | WebKit/Gecko     | -/-                 | Yes          | Combined usage 0.07% App + web                                                  |
| Orange.fr               | Browser  | Latest: Chrome, Firefox, Edge, Safari          | WebKit/Gecko     | -/-                 | No           | Combined usage 0.07% App + web                                                  |
| Windows Live Mail       | Browser  | Latest: Chrome, Firefox, Edge, Safari          | WebKit/Gecko     | -/0.06              | No           |                                                                                 |

### APPLICATION CLIENTS

| Client         | Platform              | Versions to Support  | Rendering Engine | Percentage (Litmus) | Litmus Check          | Note                                                                                                                                                                                                     |
| -------------- | --------------------- | -------------------- | ---------------- | ------------------- | --------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Gmail App      | iOS                   | Latest               | Proprietary      | -/-                 | Yes                   |                                                                                                                                                                                                          |
| Gmail App      | Android               | Android 7.0 - Latest | Proprietary      | -/-                 | Partially (up to 8.1) | Android 6 market share is 1.7%. Android 7 starts 4.4%                                                                                                                                                    |
| Apple Mail     | iOS                   | Latest               | WebKit           | -/-                 | Yes                   | No exact data about usage but combined iOS and desktop has almost 60% on Litmus                                                                                                                          |
| Apple Mail     | macOS                 | Latest               | WebKit           | -/-                 | Yes                   |                                                                                                                                                                                                          |
| Outlook        | Windows               | 2021, 2019, 2016     | Word             | 2.2/4.21            | Yes                   | 2006 still has 0.04% opens but 2013 officially lost support in April 2023. Not sure what user agents are used in 2021 and 2019. Maybe they report as 2016. They both still use Word as rendering engine. |
| Outlook        | macOS                 | Latest               | WebKit           | -/-                 | Yes (2016)            |                                                                                                                                                                                                          |
| Google Android | Android               | Android 7.0 - Latest | ?                | -/1.48              | Yes (only 6)          | Android 6 market share is 1.7%. Android 7 starts 4.4%                                                                                                                                                    |
| Samsung Mail   | Android               | Android 7.0 - Latest | ?                | 0.014/0.17          | Yes (Android 7)       | Android 6 market share is 1.7%. Android 7 starts 4.4%                                                                                                                                                    |
| Web.de         | iOS/Android           | Latest               | ?                | -/0.07              | No                    | Combined usage 0.07% App + web                                                                                                                                                                           |
| Orange.fr      | iOS/Android           | Latest               | ?                | -/0.07              | No                    |                                                                                                                                                                                                          |
| Thunderbird    | Windows, macOS, Linux | Latest               | Gecko            | -/0.61              | Yes                   | It uses bundled rendering engine so it should be enough to test on one platform                                                                                                                          |
| Windows Mail   | Windows               | 10, 11               | Word             | -/-                 | Yes                   | Default Client in Windows. Market share should be over 6% in desktop clients                                                                                                                             |

## Actions and Filters

These actions and filters are currently **Work-in-progress**.
We may add, update and delete any of them.

**Please use with caution**.

### Actions

| Name                              | Argument           | Description         |
| --------------------------------- | ------------------ | ------------------- |
| `woocommerce_email_editor_events` | `EventData.detail` | Email editor events |

### Filters

| Name                                                               | Argument                                              | Return                                     | Description                                                                                                                    |
| ------------------------------------------------------------------ | ----------------------------------------------------- | ------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------ |
| `woocommerce_email_editor_events_tracking_enabled`                 | `boolean` (false-default)                             | `boolean`                                  | Used to enable the email editor events tracking and collection                                                                 |
| `woocommerce_email_editor_wrap_editor_component`                   | `JSX.Element` Editor                                  | `JSX.Element` Editor                       | The main editor component. Custom component can wrap the editor and provide additional functionality                           |
| `woocommerce_email_editor_send_button_label`                       | `string` 'Send'                                       | `string` 'Send' (default)                  | Email editor send button label. The `Send` text can be updated using this filter                                               |
| `woocommerce_email_editor_send_action_callback`                    | `function` sendAction                                 | `function` sendAction                      | Action to perform when the Send button is clicked                                                                              |
| `woocommerce_email_editor_send_button_disabled`                    | `boolean` isDisabled, `object` flags                  | `boolean` isDisabled                       | Override the send button disabled state. The flags object contains `hasEmptyContent`, `isEmailSent`, and `isDirty` booleans    |
| `woocommerce_email_editor_content_validation_rules`                | `array` rules                                         | `EmailContentValidationRule[]` rules       | Email editor content validation rules. The validation is done on `send button` click and revalidated on `save draft`           |
| `woocommerce_email_editor_check_sending_method_configuration_link` | `string` link (`''` default), `string` postType       | `string` link                              | Link in the test email error message. An empty link hides that line                                                            |
| `woocommerce_email_editor_send_preview_enabled`                    | `boolean` (true-default), `string` postType           | `boolean`                                  | Return `false` to remove the “Send a test email” menu item and its modal                                                       |
| `woocommerce_email_editor_send_preview_api_path`                   | `string` path, `string` postType, `number` postId     | `string` path                              | REST path for test emails, posted `email` and `postId`. On failure, respond with an `error` or a WP REST error `message`       |
| `woocommerce_email_editor_send_preview_help_items`                 | `array` items (`[]` default), `string` postType       | `array` items                              | Extra items listed in the test email error message. Each item is a string or a React element; others are skipped               |
| `woocommerce_email_editor_setting_sidebar_extension_component`     | `JSX.Element` RichTextWithButton                      | `JSX.Element` Sidebar extension component  | Add components to the Email settings sidebar                                                                                   |
| `woocommerce_email_editor_preferred_template_title`                | `string` '', `Post` post                              | `string` custom (preferred) template title | Custom title for Email preset template selector                                                                                |
| `woocommerce_email_editor_sidebar_email_type_info_icon`            | none                                                  | `JSX.Element` icon component               | Return an icon from @wordpress/icons e.g. () => <Icon icon={ postContent } />                                                  |
| `woocommerce_email_editor_sidebar_email_type_info_content`         | none                                                  | `JSX.Element` info content                 | Return a React component containing information about the current template or content                                          |
| `woocommerce_email_editor_trash_modal_should_permanently_delete`   | `boolean` (false-default)                             | `boolean`                                  | Controls the action of the trash modal. Returning `true` will ensure the modal permanently deletes the email (skipping trash). |
| `woocommerce_email_editor_entity_actions`                          | `Record< string, object >` actions (`{}` default)     | `Record< string, object >` actions         | WordPress 7.2+: JS parts (`RenderModal`, `isEligible`, …) of entity actions registered in PHP, keyed by action id              |
| `woocommerce_email_editor_iframe_stylesheet_should_remove`         | `boolean` (false-default), `CSSStyleSheet` stylesheet | `boolean`                                  | Controls whether the iframe stylesheet should be removed. Returning `true` will remove the iframe stylesheet.                  |
| `woocommerce_email_editor_close_action_callback`                   | `function` backAction                                 | `function` backAction                      | Action to perform when the close (back) button is clicked                                                                      |
| `woocommerce_email_editor_close_content`                           | `React.ComponentType` DefaultBackButtonContent        | `React.ComponentType` Back button content  | Custom component for the back button content in the editor header                                                              |
| `woocommerce_email_editor_create_coupon_handler`                   | `() => void` handler                                  | `() => void` handler                       | Handler function called when user clicks "Create new coupon". Should open the coupon creation UI.                              |
| `woocommerce_email_editor_recent_emails_query`                     | `RecentEmailsQuery` query, `string` postType          | `RecentEmailsQuery` query                  | Query used to load the emails listed in the `Recent` category of the template selection modal. Statuses must be registered.    |
