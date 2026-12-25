# Changelog 

This project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [3.0.2](https://www.npmjs.com/package/@woocommerce/email-editor/v/3.0.2) - 2026-12-11 

-   Patch - Fix the email editor crash on WordPress 7.2 when editing an image from the media library. [#72101]
-   Patch - Keep the standard trash action for items that are not emails, such as media, while the email editor is open. [#72101]

## [3.0.1](https://www.npmjs.com/package/@woocommerce/email-editor/v/3.0.1) - 2026-12-10 

-   Patch - Keep an email locked while its template is edited, and send "Exit editor" to the email list. [#71818]

## [3.0.0](https://www.npmjs.com/package/@woocommerce/email-editor/v/3.0.0) - 2026-12-07 

-   Patch - In the email editor on WordPress 7.2, hide the site’s Styles panel, the Preferences item and the template panel’s Create new button. [#71438]
-   Patch - Keep email style values set to 0, false or a number, and drop empty ones without an error, when the email editor saves styles. [#71312]
-   Patch - Prevent the email editor from failing when an email has no content field or a template has no post types. [#71312]
-   Patch - Show the background image notice only on blocks that offer a background image. Shadow is now turned off in the email editor PHP package, so update both packages together. [#71718]
-   Patch - Track block and pattern inserts that replace an empty paragraph, blocks added with "/" (new slash_inserter source), and patterns picked from inserter search. [#71605]
-   Patch - Wrap personalization tag categories onto more rows in the Personalization Tags modal so none are hidden. [#70931]
-   Minor - Add the `readOnlySiteIdentityBlocks` editor setting, which stops Site Title and Site Logo blocks from changing site settings. [#71323]
-   Minor - Add filters to hide or redirect “Send a test email” and add help to its error; remove the MailPoet defaults from that error. [#71357]
-   Minor - Make the email template easier to find, with an Edit template option in the email canvas and in the sidebar. [#71534]
-   Minor - Use Stack, Text, Card and Link from @wordpress/ui in the email editor’s Styles sidebar and dialogs, and the @wordpress/components Notice on the template picker’s Recent tab. [#70916]
-   Major [ **BREAKING CHANGE** ] - Require WordPress 7.0 or newer and remove the code that kept the editor working on WordPress 6.7 and 6.8. [#71322]

## [2.6.0](https://www.npmjs.com/package/@woocommerce/email-editor/v/2.6.0) - 2026-11-11 

-   Patch - Keep the cursor after a personalization tag typed by hand in the email editor. [#70784]
-   Patch - Only offer font weights and styles in the email editor Appearance list that the selected font can show. [#70047]
-   Patch - Support WordPress 7.2: return to the email list after trashing an email and keep editor telemetry working. [#70140]
-   Minor - Show the email editor's delete action instead of core's "Trash…" on WordPress 7.2 for email post types that opt in. [#70177]
-   Minor - Convert personalization tags typed into the Preformatted block in the email editor. [#70784]
-   Minor - Keep the Separator block styles (Default, Wide Line, Dots) in the email editor. [#70573]

## [2.5.1](https://www.npmjs.com/package/@woocommerce/email-editor/v/2.5.1) - 2026-10-22 

-   Patch - Insert personalization tags at the cursor instead of the end of the text, and edit the tag you clicked, including in captions and button text. [#69794]
-   Patch - Save the italic Appearance options in the email editor Styles sidebar instead of silently reverting to the non-italic equivalent. [#70006]
-   Patch - Show the template area toolbar divider in the email editor canvas on the correct side in right-to-left languages. [#69604]
-   Patch - Use the admin color scheme for the template area outline in the email editor canvas. [#69604]

## [2.5.0](https://www.npmjs.com/package/@woocommerce/email-editor/v/2.5.0) - 2026-10-05 

-   Patch - Add space between the Background panel’s color option and the email client compatibility warning. [#69366]
-   Patch - Hide the “Content” section in the Email tab of the email editor sidebar, as it only listed the email body. [#69337]
-   Patch - Limit the email Styles sidebar font sizes to px, so the sizes you pick show correctly in email clients. [#68978]
-   Patch - Remove the view-post link from the notice shown after saving an email in the email editor [#68944]
-   Patch - Report the same wording when saving the email design from either the editor or the template itself [#68944]
-   Patch - Show "Email design updated." when saving an email template opened from inside the email editor [#69035]
-   Patch - Show the email editor save notice in the site language instead of the untranslated post wording [#68944]
-   Patch - Remove the duplicated personalization tag chip styles from the sidebar stylesheet. [#68501]
-   Minor - Fix the template selector layout with Gutenberg 23.9+ by giving it its own styles and using Tabs from @wordpress/ui for the category list [#68551]
-   Minor - Move react and react-dom from direct dependencies to peer and dev dependencies. [#69171]

## [2.4.1](https://www.npmjs.com/package/@woocommerce/email-editor/v/2.4.1) - 2026-09-03 

-   Patch - Render the compact back button on WordPress 7.1 again, where the header sizes the back button column by its content [#68017]
-   Patch - Restore the Personalization Tags toolbar button on the Button block by registering the shortcode format as non-interactive [#68217]

## [2.4.0](https://www.npmjs.com/package/@woocommerce/email-editor/v/2.4.0) - 2026-08-21 

-   Minor - Add the `woocommerce_email_editor_recent_emails_query` filter so integrations can change which emails the "Recent" category of the template selection modal lists. [#67859]
-   Patch - Update npm dependencies that resolve high-severity security advisories. [#67844]

## [2.3.0](https://www.npmjs.com/package/@woocommerce/email-editor/v/2.3.0) - 2026-08-12 

-   Minor - Add optional customSaveButton prop to Editor/ExperimentalEmailEditor (threaded to the Gutenberg editor header, skipped in template mode) and extend the editor-save notice override to also match "Post published." and "Draft saved." for integrations whose save button publishes in the background. [#67025]
-   Minor - Restore text and background color controls in the styles sidebar on WordPress 7.1+ — text color moves to the typography panel and background color to a new Background screen, matching where WordPress 7.1 places them. [#67467]
-   Minor - Disable the WordPress 7.1 responsive styles feature in the email editor [#67444]
-   Minor - Render the editor back button as a compact chevron on WordPress 7.1+ to match the redesigned header, keeping the fullscreen-style button on older versions. The close button's default action now navigates only to http(s) back URLs (`urls.back`); non-web schemes no longer navigate. Integrations needing a custom scheme can provide their own callback via the `woocommerce_email_editor_close_action_callback` filter. [#67470]

## [2.2.1](https://www.npmjs.com/package/@woocommerce/email-editor/v/2.2.1) - 2026-07-30 

-   Patch - Stop regenerating the global styles stylesheet and re-filtering personalization tags on every render, which made typing in the editor canvas sluggish. [#67031]

## [2.2.0](https://www.npmjs.com/package/@woocommerce/email-editor/v/2.2.0) - 2026-07-28 

-   Patch - Fix crash when opening the typography styles panel in the email editor for elements without typography styles defined. [#65613]
-   Patch - Memoize the regularized entity record so the global styles and template selectors return a stable reference, preventing an infinite re-render loop (React error #185) for users who lack the edit_theme_options capability. [#65684]
-   Patch - Restore the "Preview in new tab" unsaved-changes guard and its telemetry event on WordPress 7.1, which dropped the editor-preview-dropdown__button-external class the code matched on. [#66736]
-   Patch - Show full-width blocks as full width in the email editor canvas to match the rendered email. [#66235]
-   Patch - Add void to intentionally-unawaited promises for the new no-floating-promises lint rule [#66795]
-   Patch - Declare webpack as a devDependency so the bundle build works without relying on hoisted packages. [#64861]
-   Patch - Move the CommonJS build to prepack so day-to-day development only builds the ESM output. [#64876]
-   Patch - Move TypeScript type-checking from the build to a new `lint:lang:types` script. Builds now emit types and JS without type-checking. [#65168]
-   Patch - Replaced wireit + tsc package build pipeline with a per-package esbuild script. [#65210]
-   Patch - Update the e2e test path in the writing-e2e-tests doc after the core e2e directory rename. [#65844]
-   Minor - Enable the embed block for supported video providers in the email editor and improve embed rendering in emails. [#66968]

## [2.1.0](https://www.npmjs.com/package/@woocommerce/email-editor/v/2.1.0) - 2026-05-15 

-   Minor - Add a canvas affordance for editing the email template from email content mode. [#64703]

## [2.0.0](https://www.npmjs.com/package/@woocommerce/email-editor/v/2.0.0) - 2026-04-29 

-   Minor - Add full-width alignment support for product image block [#63839]
-   Minor - Improve build time for email-editor by using webpack filesystem cache. [#64082]
-   Minor - Let consumers replace the `__i18n_text_domain__` identifier at bundle time (e.g. via `webpack.DefinePlugin`) so translation strings extract and translate under the consumer's own text domain. Falls back to `'woocommerce'` at runtime when the identifier isn't substituted, preserving the package's pre-1.11 behaviour. [#64356]
-   Major [ **BREAKING CHANGE** ] - Remove block-editor, editor, and core-data augmentation blocks from wordpress-modules.ts (now covered by native types). Remove unused @ts-expect-error directives for newly exported symbols. [#64114]
-   Major [ **BREAKING CHANGE** ] - Update `@wordpress/*` dependencies to wp-6.8 minimum. Remove `@types/wordpress__editor` and `@types/wordpress__media-utils` (native types at wp-6.8). [#64114]
-   Patch - Monorepo: refresh DependencyExtractionWebpackPlugin for compatibility with filesystem cache, admin build cleanup. [#64111]

## [1.10.1](https://www.npmjs.com/package/@woocommerce/email-editor/v/1.10.1) - 2026-04-06 

-   Patch - Disable Real-time Collaboration in the email editor [#63770]
-   Patch - Fix template-select modal not appearing on WordPress 7.0 due to hasEdits() returning true on fresh posts [#64026]
-   Patch - Fix useSelect instability warning for notices in the email editor [#63943]
-   Patch - Replaced patched `@wordpress/data` types with opt-in internal package types. [#63483]

## [1.10.0](https://www.npmjs.com/package/@woocommerce/email-editor/v/1.10.0) - 2026-03-18 

-   Minor - Add `woocommerce_email_editor_send_button_disabled` filter to allow overriding the send button disabled state [#63722]

## [1.9.0](https://www.npmjs.com/package/@woocommerce/email-editor/v/1.9.0) - 2026-03-12 

-   Minor - Add emailBlocks getter to pattern enhancement for inserting dynamic email content blocks [#63612]
-   Minor - Export registerEntityAction, unregisterEntityAction and PostWithPermissions from the email editor package public API. [#63558]

## [1.8.0](https://www.npmjs.com/package/@woocommerce/email-editor/v/1.8.0) - 2026-03-02 

-   Minor - Removed custom RichText package, which was needed for WordPress < 6.8 [#63289]
-   Minor - Rework snackbar notices by using the `EditorSnackbars` component from `@wordpress/editor` to render notices, removing the `email-editor` context snackbar notices renderer, and adding a `disableSnackbarNotices` setting to the email editor component [#63451]

## [1.7.1](https://www.npmjs.com/package/@woocommerce/email-editor/v/1.7.1) - 2026-02-20 

-   Patch - Export EditTemplateModal and SelectTemplateModal from the email editor package for extensibility. [#63374]

## [1.7.0](https://www.npmjs.com/package/@woocommerce/email-editor/v/1.7.0) - 2026-02-17 

-   Patch - Add memoization for the getEmailTemplates selector [#63200]
-   Patch - Fix blank modal when using swap template action in email editor [#63229]
-   Patch - Add `customSavePanel` prop to the Email Editor component and pass it down to the Gutenberg Editor component [#63323]
-   Minor - Add EmailActionsFill allowing extenders to add custom email actions to the sidebar [#63269]
-   Minor - Move TemplateSelection to EmailActionsFill slot and export TemplateSelection component for extensibility [#63277]

## [1.6.0](https://www.npmjs.com/package/@woocommerce/email-editor/v/1.6.0) - 2026-02-04 

-   Minor - Ensure reset template action for email templates [#62984]
-   Minor - Add post_id context support and cache invalidation for personalization tags [#63103]

## [1.5.2](https://www.npmjs.com/package/@woocommerce/email-editor/v/1.5.2) - 2026-01-29 

-   Patch - Fix infinite loop when selecting a template in the email design selector modal [#63000]

## [1.5.1](https://www.npmjs.com/package/@woocommerce/email-editor/v/1.5.1) - 2026-01-16 

-   Patch - Fix buttons block layout controls initialization [#62708]
-   Patch - Unify loading indicator with the site editor [#62729]

## [1.5.0](https://www.npmjs.com/package/@woocommerce/email-editor/v/1.5.0) - 2025-12-15 

-   Patch - Handle missing layout settings in the editor settings [#61471]
-   Patch - Add optional createCoupon URL to EmailEditorUrls type for coupon creation integration
-   Patch - Improve UX for tax-inclusive pricing configuration by adding validation notice and clearer setting description when base tax rate is not configured. [#61471]
-   Minor - Add category tabs navigation to email template selection modal. The TemplateCategory type is now a string to support dynamic categories loaded from block patterns. [#62441]

## [1.4.3](https://www.npmjs.com/package/@woocommerce/email-editor/v/1.4.3) - 2025-12-11 

-   Patch - Compatibility update for Gutenberg 22.0. useEmailCss now returns styles correctly with Gutenberg 22.0+. [#61964]

## [1.4.2](https://www.npmjs.com/package/@woocommerce/email-editor/v/1.4.2) - 2025-12-04 

-   Patch - Handle missing layout settings in the editor settings [#62237]

## [1.4.1](https://www.npmjs.com/package/@woocommerce/email-editor/v/1.4.1) - 2025-11-25 

-   Patch - Remove unnecessary hook for media library [#62127]

## [1.4.0](https://www.npmjs.com/package/@woocommerce/email-editor/v/1.4.0) - 2025-11-12 

-   Patch - Prevent crashes with Gutenberg 22.0 [#61925]

## [1.3.0](https://www.npmjs.com/package/@woocommerce/email-editor/v/1.3.0) - 2025-11-05 

-   Minor - Add setEmailPostType action and export email editor hooks and utilities for template previews and styling [#61804]

## [1.2.1](https://www.npmjs.com/package/@woocommerce/email-editor/v/1.2.1) - 2025-11-04 

-   Patch - Export the personalization tags RichTextWithButton component and other email editor methods. [#61748]

## [1.2.0](https://www.npmjs.com/package/@woocommerce/email-editor/v/1.2.0) - 2025-10-31 

-   Patch - Ensure the Command palette is functional in WordPress 6.9 beta and above. [#61672]
-   Minor - Add 'woocommerce-email-editor' plugin area [#61666]

## [1.1.3](https://www.npmjs.com/package/@woocommerce/email-editor/v/1.1.3) - 2025-10-27 

-   Patch - Fix for email preview to fit into the container in the preview column [#61442]
-   Patch - Refactor personalization tags fetching to use core entities [#61467]
-   Patch - Add support for a custom back button component [#61535]

## [1.1.2](https://www.npmjs.com/package/@woocommerce/email-editor/v/1.1.2) - 2025-10-09 

-   Patch - Export hook isEmailEditor from the package. [#60941]

## [1.1.1](https://www.npmjs.com/package/@woocommerce/email-editor/v/1.1.1) - 2025-09-26 

-   Patch - Allow passing editor configuration to ExperimentalEmailEditor via props [#60974]

## [1.1.0](https://www.npmjs.com/package/@woocommerce/email-editor/v/1.1.0) - 2025-09-09 

-   Minor - Export `SendPreviewEmail` component and `createStore` [#60796]
-   Minor - Bump jest package dependency to 29.5.x [#60324]
-   Minor - Add support for contentRef property to the experimental editor component [#60821]
-   Minor - Refactor usage of hooks and global Gutenberg functions to support preserving and restoring the original state [#60741]
-   Patch - Display warning message when user clicks on "Preview in new tab" without saving the edited changes [#60307]

## [1.0.4](https://www.npmjs.com/package/@woocommerce/email-editor/v/1.0.4) - 2025-08-21 

-   Patch - Filter unnecessary stylesheets from Editor iframe [#60354]
-   Patch - Fix site logo not rendered properly. In the email editor if the site logo was in a group block the right alignment didn't work. [#60290]
-   Patch - Ensure the email editor obtains and utilizes the site theme styles as part of its default values. [#60465]

## [1.0.3](https://www.npmjs.com/package/@woocommerce/email-editor/v/1.0.3) - 2025-08-11 

-   Patch - Fixed a possible infinite loading of templates when editing emails. [#60196]

## [1.0.2](https://www.npmjs.com/package/@woocommerce/email-editor/v/1.0.2) - 2025-08-01 

-   Patch - Fix backward compatibility when personalization tag post types are not set. [#60134]

## [1.0.1](https://www.npmjs.com/package/@woocommerce/email-editor/v/1.0.1) - 2025-07-31 

-   Patch - Email Editor: show “Send” button when editing a new (unsaved) email draft. [#59931]
-   Patch - Email Editor: validation now correctly runs when both the email body and its template are modified, preventing silent skips of template-only edits. [#59903]
-   Patch - Fix block theme styles interference with the email editor by removing all unsupported block styles. [#60024]
-   Patch - Fix crash of the post content block in the email editor [#59791]
-   Patch - Fix errors with using block theme styles in the email editor. [#59757]
-   Patch - Register a custom variation for the site logo block to set the email editor required attributes. [#59624]
-   Patch - Add filtering email patterns by the email postType. [#60015]
-   Patch - Add filtering personalization tags by the email post type. [#60072]
-   Patch - Use ToolsPanel component instead of PanelBody component [#59632]

## [1.0.0](https://www.npmjs.com/package/@woocommerce/email-editor/v/1.0.0) - 2025-07-09 

-   Patch - Add fallback for Navigator component to the email editor [#58083]
-   Patch - Fix an error with the Email Editor not loading Global Styles for non-admin WordPress users and ensure permissions are correctly checked when required. [#56261]
-   Patch - Fix crash in the email editor when a third-party sidebar component throws an error [#58459]
-   Patch - Fix WordPress 6.8 compatibility [#56820]
-   Patch - Resolve event handler stacking in `useContentValidation()`. [#58247]
-   Patch - Add a warning about border units to the email editor. [#58169]
-   Patch - Remove "Swap template" from email editor [#56829]
-   Patch - Rename the details panel in the sidebar to settings [#57330]
-   Patch - Add email editor files to the Woo Monorepo [#55598]
-   Patch - Add landingPage and block_email_editor feature flag [#55955]
-   Patch - Align email editor js package with Woo Monorepo configs [#56161]
-   Patch - Bump wireit dependency version to latest. [#57299]
-   Patch - Monorepo: build RAM usage optimization. [#58861]
-   Patch - Monorepo: complete migration from `classnames` package to `clsx`. [#58699]
-   Patch - Monorepo: consolidate packages licenses to `GPL-2.0-or-later`. [#58941]
-   Patch - Monorepo: used babel transforms cleanup. [#56486]
-   Patch - Monorepo: watch startup time optimization. [#59166]
-   Patch - Monorepo: Webpack deps review and consolidation and a bit of deps grooming [#56746]
-   Patch - Update package json. Move copy assets commands to the @woocommerce/plugin-woocommerce package. The command will run when required. [#55754]
-   Patch - Add new filters for updating Email settings sidebar info content [#56365]
-   Patch - Move const with allowed blocks back to the PHP package. [#59070]
-   Minor - Add filter to remove the alignment controls for core/quote block [#57280]
-   Minor - Add loading allowed blocks in the email editor by metadata `supports.email`. [#58966]
-   Minor - Allow using Personalization Tags as button text or URL [#57958]
-   Minor - Enable Social Link block in the Email Editor. [#58194]
-   Minor - The trash model now supports permanent deletion option. Returning `true` for filter `woocommerce_email_editor_trash_modal_should_permanently_delete` will activate the permanent delete option (Skipping trash which is the default) [#57827]
-   Minor - Remove hardcoded post type and ID from constants in email editor store. This change is made to dynamically retrieve these values, enhancing flexibility and maintainability. [#59186]
-   Minor - This adds a back button to the WooCommerce Email Editor, allowing navigation back to the email listings page from the editor. The back button appears when the editor is in full-screen mode, which is now enforced by default. [#58154]
-   Minor - Update editor to support editing only email template without a content post [#57246]
-   Minor - Update email editor email preview, switch to template modal and style preview componets [#58078]
-   Minor - Update telemetry tracking to restore events removed by refactoring components [#58294]
-   Minor - Added email status toggle in the email editor sidebar. Added the ability to enable/disable transactional emails directly from the email editor [#57953]

[See legacy changelogs for previous versions](https://github.com/woocommerce/woocommerce/blob/68581955106947918d2b17607a01bdfdf22288a9/packages/js/email-editor/CHANGELOG.md).
