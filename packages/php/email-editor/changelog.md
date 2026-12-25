# Changelog 

This project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [3.2.0](https://github.com/woocommerce/email-editor/releases/tag/3.2.0) - 2026-12-10 

-   Patch - Align embed captions in emails like image captions, or as the caption itself sets, instead of always centering them. [#71944]
-   Patch - Show blocks set to Align left or right as ordinary blocks in emails, instead of aligning their text to that side. [#72058]
-   Patch - Show pullquotes full width in emails, without the extra side margins that squeezed them into a narrow column on phones. [#72073]
-   Patch - Show Query Loop posts in list layout without bullets or an indent in emails, and keep their images within the email width. [#71951]
-   Patch - Show reversed numbered lists in the right order in Gmail and Outlook. [#72057]
-   Patch - Show video thumbnails in emails whole and sharp, including core/video posters, and keep videos that have no poster. [#71823]
-   Minor - Add Post_Lock, which an integration can call to lock an email when the email editor opens. [#71818]
-   Minor - Pass the email post to the preview personalizer context filter and document the preview context and hooks. [#71618]

## [3.1.0](https://github.com/woocommerce/email-editor/releases/tag/3.1.0) - 2026-12-07 

-   Minor - Offer background images only on Group, Columns, Column and Quote, and hide options that have no effect in emails. Other blocks can turn background images on with the `woocommerce_email_editor_theme_json` filter. [#71718]
-   Patch - Show Group and Column background images at the size set in the editor (Contain, Tile or Cover) in emails. [#71886]

## [3.0.0](https://github.com/woocommerce/email-editor/releases/tag/3.0.0) - 2026-12-03 

-   Patch - Add space between paragraphs from the Classic editor, Custom HTML blocks, and shortcodes in emails. [#71386]
-   Patch - Add space between the first and second paragraphs of Classic editor posts in emails. [#71675]
-   Patch - Cap images resized wider than their column at the column width, so Columns blocks keep their split in emails. [#71676]
-   Patch - Fit Columns blocks whose column widths add up to more than 100% within the email, instead of rendering too wide. [#71063]
-   Patch - Fix emails using the first site's styles when several sites of a network render emails in one request. [#71500]
-   Patch - Honor the Gallery block’s Crop images to fit setting for mixed-shape rows in emails. The `woocommerce_email_editor_gallery_cropped_image_url` filter now also runs for those rows, with a ratio taken from the row’s tallest image (such as `683/1024`). It skips rows where fewer than two image ratios can be read, or where the ratios differ by 1% or less. [#71511]
-   Patch - In block email product collections, hide catalog-hidden products, apply exclusions to picked products, and use current sales. [#70856]
-   Patch - Keep emails out of the /random/ link that WordPress 7.2 adds, so visitors are not sent to an email page. [#71496]
-   Patch - Keep Media & Text images within their column so emails no longer render too wide or with tiny text in Gmail on Android. [#71054]
-   Patch - Keep the text after a “<” in email preheaders. [#70817]
-   Patch - Leave out email blocks that show nothing, such as Custom HTML holding only a style tag, so they add no blank gap. [#71285]
-   Patch - Pass tag attribute values with quotes, ampersands or brackets correctly. HTML tags in HTML content still get them escaped for HTML. [#70904]
-   Patch - Render emails containing a block whose style attribute is a string, such as a Calendly embed, instead of failing. [#71388]
-   Patch - Show personalization tags that return HTML as plain text in plain-text emails, subjects and preheaders. Value interceptors receive the converted text. [#70817]
-   Patch - Stop a PHP warning when block settings without a block name reach the email editor's block settings filter. [#70907]
-   Patch - Use the email’s own colors when a site theme color is one email clients can’t show, such as Twenty Twenty-Five’s Accent 6. [#70869]
-   Patch - Wrap long lines in code, verse and table blocks, and give table columns an equal share of the width, so an email no longer scrolls sideways. [#70892]
-   Patch - Outline the template blocks around the email content in purple on hover and selection in the editor. [#71534]
-   Minor - Add a filter that lets image CDNs serve cropped files for Image blocks in emails. [#71064]
-   Minor - Add Personalizer::personalize_rich_text_as_plain_text() to personalize a rich-text subject or preheader as plain text. [#70817]
-   Minor - Stop applying element styles from the legacy `woocommerce_email_theme` post meta, and deprecate `Email_Editor::extend_email_theme_styles()` and `Email_Editor::WOOCOMMERCE_EMAIL_META_THEME_TYPE`. [#71319]
-   Major [ **BREAKING CHANGE** ] - Require WordPress 7.0 or newer: Dependency_Check::are_dependencies_met() now returns false on older versions. [#71322]

## [2.20.1](https://github.com/woocommerce/email-editor/releases/tag/2.20.1) - 2026-11-11 

-   Patch - Keep an image's aspect ratio in Outlook when the email shrinks it to fit the content width. [#70867]
-   Patch - Keep personalization tags in plain-text emails, including links, mark bold text, and leave a failing tag empty. [#70819]

## [2.20.0](https://github.com/woocommerce/email-editor/releases/tag/2.20.0) - 2026-11-11 

-   Patch - Apply a caption color chosen in the email design to image, gallery, table and embed captions in the sent email. [#70339]
-   Patch - Fix link colors set for individual email blocks, including colors selected from the theme palette. [#70571]
-   Patch - Keep fixed font sizes in emails when the site theme uses fluid typography, which many email clients can’t read. [#70573]
-   Patch - Keep paragraphs and headings in emails when their only content is a personalization tag. [#70454]
-   Patch - Prevent block emails with a coupon from failing or showing a wrong code when another plugin changes the coupon code filter value. [#70807]
-   Patch - Remove web-only image attributes such as lazy loading from emails, so images load in Apple Mail. [#70774]
-   Patch - Show bold text as bold in the email editor and in sent emails when the email uses a light text weight. [#70784]
-   Patch - Show serif, monospace and cursive site fonts in emails as Georgia, Courier New and Comic Sans MS instead of Arial, and stop the Tahoma, Verdana and Arvo fonts falling back to the mail app's default font. [#70096]
-   Patch - Show the right prices in block emails for grouped products, variable products on sale, and unpriced products. [#70807]
-   Patch - Use a parent Group’s font size for paragraphs in the sent email, as the editor does. [#70573]
-   Patch - List the font weights each email font can show in the email theme.json, under `settings.custom.fontWeights`. [#70047]
-   Minor - Show the email editor's delete action instead of core's "Trash…" on WordPress 7.2 for email post types that opt in with the woocommerce_email_editor_replace_trash_action filter. [#70177]
-   Minor - Add the Preformatted block to the email editor, keeping line breaks and indentation in sent emails. [#70784]
-   Minor - Add the Separator block to the email editor, with its Default, Wide Line and Dots styles and color. [#70573]

## [2.19.0](https://github.com/woocommerce/email-editor/releases/tag/2.19.0) - 2026-10-14 

-   Patch - Fall back to the email's theme color when a block's saved color is not in the email's palette, instead of showing no color. Where a theme and WordPress both define a palette color with the same name, the theme's color now applies. [#69617]
-   Patch - Fix the plain-text version of emails corrupting every personalization tag after the tenth. [#69006]
-   Patch - Match personalization tag chips in the email editor canvas to the admin color scheme, as in the sidebar. [#69604]
-   Minor - translate_slug_to_color() on Theme_Controller, Settings_Controller and Rendering_Context now returns an empty string for a slug the palette does not define, rather than the slug itself. Callers should treat an empty string as "omit the declaration". [#69766]

## [2.18.0](https://github.com/woocommerce/email-editor/releases/tag/2.18.0) - 2026-10-05 

-   Minor - Add the woocommerce_email_editor_render_end action, fired when rendering an email has finished, so integrations can restore state they changed for the render. [#69003]
-   Patch - Move the personalization tag chip styles to a single flattened stylesheet loaded into both the editor iframe and the admin document. [#68501]

## [2.17.2](https://github.com/woocommerce/email-editor/releases/tag/2.17.2) - 2026-09-09 

-   Patch - Keep Media & Text blocks in normal document flow so a button placed after one no longer paints its background across it. The wrapper table's align="left" rendered as a float in email clients, pulling the block out of flow so the following block failed to clear it. Alignment is preserved via the existing text-align CSS. [#68443]

## [2.17.1](https://github.com/woocommerce/email-editor/releases/tag/2.17.1) - 2026-09-07 

-   Patch - Restrict the send preview email endpoint to posts of registered email post types. [#68414]

## [2.17.0](https://github.com/woocommerce/email-editor/releases/tag/2.17.0) - 2026-09-03 

-   Patch - Ensure pill-shaped social link padding uses locale-independent decimal formatting in rendered emails. [#67790]
-   Patch - Guard against non-array return values from the woocommerce_email_editor_preload_rest_api_routes filter. [#68021]
-   Patch - Preload the recent emails used by the template selection modal, and add the woocommerce_email_editor_preload_rest_api_routes filter. [#67911]
-   Patch - Render spacing between Social Links icons in emails and match pill-shape icon padding with the editor. [#67642]
-   Patch - Render the email editor HTML only once per request — a plugin calling WP_Screen::get() from admin_enqueue_scripts (e.g. Yoast SEO Premium) re-fires the replace_editor filter mid-render and echoed a second editor container that broke the editor [#68150]
-   Minor - Add a value-interception extension point to the Personalizer. [#66874]

## [2.16.1](https://github.com/woocommerce/email-editor/releases/tag/2.16.1) - 2026-08-14 

-   Patch - Render a block's background color once instead of twice, which made a translucent palette color appear darker than intended. [#67673]

## [2.16.0](https://github.com/woocommerce/email-editor/releases/tag/2.16.0) - 2026-08-12 

-   Patch - Center table header cells in rendered emails when no alignment is set, so they match the editor canvas instead of falling back to left. [#67443]
-   Patch - Prevent inline button wrapper tables from leaving extra baseline space below buttons in rendered block emails. [#67466]
-   Patch - Prevent long unbreakable words in paragraph, heading, and site title blocks from expanding the wrapping table and breaking the rendered email layout. [#67519]
-   Patch - Update PHP development dependencies to versions that resolve reported security advisories. [#67595]
-   Minor - Add Renderer::render_from_content() for rendering block markup that has no backing post, such as file-based templates. See docs/rendering.md. [#67025]
-   Minor - Add rendering context awareness to the Personalizer: personalize_content() accepts a text/html rendering context which is exposed to tag callbacks, Personalization_Tag supports an optional text value type with automatic escaping in HTML content, and tags embedded inside larger link URLs are now replaced correctly. [#66937]
-   Minor - Allow integrations to authorize and handle send-preview requests without a backing post [#67025]

## [2.15.1](https://github.com/woocommerce/email-editor/releases/tag/2.15.1) - 2026-07-30 

-   Patch - Ensure block captions keep only the allowed formatting tags and attributes, including when the authored caption markup is malformed. [#67079]
-   Patch - Update wp-coding-standards/wpcs to 3.4.1 (security release). [#67034]

## [2.15.0](https://github.com/woocommerce/email-editor/releases/tag/2.15.0) - 2026-07-28 

-   Minor - Enable the embed block for supported video providers in the email editor and improve embed rendering in emails. [#66968]
-   Patch - Render a Query Loop's post-template grid as an email-safe table of columns. Grid layouts (e.g. a 3-column sponsor logo grid) previously collapsed to a single stacked column in email clients because CSS grid isn't supported; the post-template's items are now re-flowed into table columns matching the author's column count. [#66993]

## [2.14.2](https://github.com/woocommerce/email-editor/releases/tag/2.14.2) - 2026-07-24 

-   Patch - Clamp an oversized raw image width in email galleries down to the cell it renders in (scaling height to keep the aspect ratio), so wide originals no longer blow out the layout in Outlook, and drop the web-only class the sanitizer preserves. [#66824]
-   Patch - Ensure emails render global font weight, style, and letter spacing. [#66620]
-   Patch - For image blocks without a set width, only detect the width for local uploads images and fall back to the max width for external images. [#66729]
-   Patch - Keep email galleries in normal document flow so the block after a gallery (e.g. a heading) keeps its vertical spacing. The gallery wrapper table's align="left" rendered as a float in email clients, pulling the gallery out of flow so the following block failed to clear it. Alignment is preserved via the existing text-align CSS. [#66833]
-   Patch - Limit the front end email preview to published emails or users who can read the post, so unpublished emails are no longer shown to logged out visitors. [#66727]
-   Patch - Wrap overflowing button/navigation rows in emails instead of stretching the layout. When auto-width buttons don't fit on one line, they now wrap (Gmail, Apple Mail, webmail) or stack vertically (Outlook) rather than pushing the email past its content width. [#66891]
-   Patch - Render email galleries with the same number of columns the block author chose (up to 8) instead of clamping to 5. Clamping wide galleries forced extra partial rows whose trailing images stretched to a size the author never set. [#66801]

## [2.14.1](https://github.com/woocommerce/email-editor/releases/tag/2.14.1) - 2026-07-16 

-   Patch - Fix email gallery aspect-ratio crop misclassifying images whose src contains a query-string ampersand (e.g. CDN URLs) as server-cropped, which stamped distorting fixed dimensions on uncropped images. The renderer now detects a server crop by comparing the filter result to the original URL before escaping. [#66739]
-   Patch - Honor the gallery block aspect ratio (crop) when rendering emails. Cropped images now fall back to CSS cropping and expose the `woocommerce_email_editor_gallery_cropped_image_url` filter so integrations can serve server-side-cropped images that render the crop in every email client. [#66570]
-   Patch - Improve email editor layout rendering for better parity with the editor: include padding and borders in inner (e.g. image) width calculations so bordered columns no longer overflow, nest a padded group's root and container padding instead of stacking them on each block, and stop using the global vertical block spacing as a horizontal gap between columns. [#66165]
-   Patch - Preserve percentage widths for email editor columns in previews and rendered emails. [#65868]
-   Patch - Update Composer dev dependencies. [#65999]

## [2.14.0](https://github.com/woocommerce/email-editor/releases/tag/2.14.0) - 2026-06-15 

-   Patch - Block email editor: render every child block of a quote, render the citation only once, and stop emitting a quote-within-a-quote. [#64746]
-   Patch - Email Editor: fix media-text RTL renderer test assertion. [#65215]
-   Minor - Add support for Vimeo, TikTok, and Dailymotion embeds in the Email Editor package. [#65502]

## [2.13.0](https://github.com/woocommerce/email-editor/releases/tag/2.13.0) - 2026-05-04 

-   Minor - Add RTL direction support to the PHP email renderer. [#64500]

## [2.12.0](https://github.com/woocommerce/email-editor/releases/tag/2.12.0) - 2026-04-27 

-   Patch - Fix button border-radius mismatch between email editor preview and rendered output. [#64060]
-   Patch - Fix email editor styling regressions: logo/title font competition, inconsistent bold in order totals, and incorrect content indentation in block emails. [#63974]
-   Patch - Resolve preset variable references in Spacing_Preprocessor container padding to fix padding mismatch for template-level blocks in email previews. Extract shared Preset_Variable_Resolver utility to eliminate duplicated resolution logic across Content_Renderer, Blocks_Width_Preprocessor, Spacing_Preprocessor, and Theme_Controller. [#64071]
-   Minor - Add auto-generation mode to the coupon code email block, allowing users to configure coupon rules that generate unique codes at send time. [#64342]
-   Minor - Add full-width alignment support for product image block, enable wide/full alignment options in editor settings, and fix invalid align="full" HTML attribute in image renderers [#63839]

## [2.11.0](https://github.com/woocommerce/email-editor/releases/tag/2.11.0) - 2026-04-06 

-   Patch - Fix double margin-top applied to buttons and list blocks in rendered emails. [#63790]
-   Patch - Fix `register_post_types_to_api()` to verify view context availability before skipping field registration on WordPress 7.0+ [#64023]
-   Minor - Email Editor: update default font [#63622]

## [2.10.0](https://github.com/woocommerce/email-editor/releases/tag/2.10.0) - 2026-03-20 

-   Patch - Apply root horizontal padding uniformly to all blocks in the email rendering pipeline, fixing missing padding for blocks using render_email_callback without Abstract_Block_Renderer. [#63682]
-   Patch - Prevent hook accumulation in email editor Initializer by guarding against duplicate hook registration. [#63666]
-   Minor - Add rendering support for full-width blocks to break out of template group padding in emails, distributing container padding per-block so alignfull blocks can span the full contentSize. [#63752]

## [2.9.2](https://github.com/woocommerce/email-editor/releases/tag/2.9.2) - 2026-03-12 

-   Patch - Add rich cards for WordPress embeds in emails with excerpt, site icon, and a performance cap of 5 per email. [#63542]
-   Patch - Distribute root horizontal padding to individual block wrappers for future alignfull support. [#63359]

## [2.9.1](https://github.com/woocommerce/email-editor/releases/tag/2.9.1) - 2026-03-08 

-   Patch - Add woocommerce_email_editor_send_preview_email_subject filter to allow customizing the preview email subject. [#63504]
-   Patch - Email Editor: consolidate redundant CSS inlining into a single pass for improved rendering performance. [#63454]

## [2.9.0](https://github.com/woocommerce/email-editor/releases/tag/2.9.0) - 2026-02-23 

-   Patch - Verify user can edit post in send preview email endpoint permission check [#63413]
-   Minor - Removed enqueuing of custom RichText package that was needed for WordPress < 6.8 [#63289]

## [2.8.1](https://github.com/woocommerce/email-editor/releases/tag/2.8.1) - 2026-02-20 

-   Patch - Fix unbounded static cache memory leaks in vendor-prefixed CSS inlining dependencies (emogrifier and symfony/css-selector) for long-running processes. [#63365]

## [2.8.0](https://github.com/woocommerce/email-editor/releases/tag/2.8.0) - 2026-02-17 

-   Minor - Fix spacing issues in email editor product collection rendering. [#63177]

## [2.7.0](https://github.com/woocommerce/email-editor/releases/tag/2.7.0) - 2026-02-12 

-   Patch - Fix YouTube URL truncation in subscription emails when video IDs contain underscores. [#63252]
-   Minor - Add two-column grid layout support for Product Collection block in email rendering. [#63122]

## [2.6.0](https://github.com/woocommerce/email-editor/releases/tag/2.6.0) - 2026-02-04 

-   Minor - Add post_id parameter and action hook for context-aware personalization tags [#63103]

## [2.5.0](https://github.com/woocommerce/email-editor/releases/tag/2.5.0) - 2026-01-29 

-   Minor - Fix image alignment by adding alignment to the inner cell when rendered.  Fix image border alignment by adding a border wrapper. [#62899]
-   Minor - Add action hooks for customizing preview email sending: woocommerce_email_editor_send_preview_email_before_wp_mail and woocommerce_email_editor_send_preview_email_after_wp_mail. [#62936]
-   Minor - Add support for VideoPress embeds in the Email Editor package. [#62870]
-   Patch - Improved extraction of style values from site theme [#62911]

## [2.4.0](https://github.com/woocommerce/email-editor/releases/tag/2.4.0) - 2026-01-21 

-   Minor - Add woocommerce_email_editor_site_theme filter to allow overriding the site theme used when syncing global styles for the email editor. [#62889]
-   Minor - Email editor: Add support for horizontal blockGap settings on columns. [#62838]
-   Minor - Prevent rendering of CSS margins in email HTML output [#62794]

## [2.3.1](https://github.com/woocommerce/email-editor/releases/tag/2.3.1) - 2026-01-16 

-   Patch - Fix personalization tag attributes not being processed in email links [#62822]

## [2.3.0](https://github.com/woocommerce/email-editor/releases/tag/2.3.0) - 2026-01-05 

-   Patch - Email Editor: prevent fatal type errors in Blocks_Width_Preprocessor [#62524]
-   Minor - Email editor: Add text alignment for has-text-align-* classes. [#62588]

## [2.2.0](https://github.com/woocommerce/email-editor/releases/tag/2.2.0) - 2025-12-15 

-   Minor - Add category tabs navigation to email template selection modal. [#62441]
-   Minor - Renderer for the coupon code block

## [2.1.1](https://github.com/woocommerce/email-editor/releases/tag/2.1.1) - 2025-12-11 

-   Patch - Update email editor core default styles. [#62051]

## [2.1.0](https://github.com/woocommerce/email-editor/releases/tag/2.1.0) - 2025-11-30 

-   Minor - Email Editor: retrieve image width in a more efficient manner. [#62118]

## [2.0.1](https://github.com/woocommerce/email-editor/releases/tag/2.0.1) - 2025-11-25 

-   Patch - Swap core/post-content render callback only during email rendering to prevent conflicts with other plugins like MailPoet. [#61874]
-   Patch - Add support for conditional "Finish checkout" button text in cart collections for email rendering [#61822]
-   Patch - Improve email editor preview in new tab functionality by adding post context to the rendered data filter. [#62010]

## [2.0.0](https://github.com/woocommerce/email-editor/releases/tag/2.0.0) - 2025-11-07 

-   Patch - Fix core/post-content block rendering empty on second email in batch processing by overriding WordPress render callback with stateless version [#61546]
-   Minor - Extend Rendering_Context with email-specific context support (user_id, order_id, recipient_email), add woocommerce_email_editor_rendering_email_context filter [#61546]

## [1.9.0](https://github.com/woocommerce/email-editor/releases/tag/1.9.0) - 2025-10-31 

-   Patch - Add type validation for fontSize and textColor attributes in Typography_Preprocessor to prevent errors from third-party blocks with incompatible attribute types [#61687]
-   Patch - Remove the unused package class from the email editor and add the LICENSE file for prefixed third-party packages to the build output. [#61673]
-   Minor - Add unregister method to Personalization_Tags_Registry [#61679]

## [1.8.1](https://github.com/woocommerce/email-editor/releases/tag/1.8.1) - 2025-10-27 

-   Patch - Refactor personalization tags fetching to use core entities [#61467]

## [1.8.0](https://github.com/woocommerce/email-editor/releases/tag/1.8.0) - 2025-10-09 

-   Patch - Allow fetching core blocks' styles in the editor's iframe for blocks that support emails [#61306]
-   Patch - Fix an error where group blocks with margin styles were causing the editor to crash. [#61309]
-   Patch - Fixed image block link removal. [#61329]
-   Patch - Fixed type errors caused by passing int to Styles_Helper::parse_value. [#61339]
-   Patch - Prevent callback replacement attacks via __unserialize() [#61335]
-   Patch - Add CssInliner library and ensure packages are prefixed to prevent package conflicts. [#61210]
-   Patch - Angle brackets are now encoded in hex when rendered in a `<script>` tag via `json_encode()`. [#61245]
-   Minor - Add email rendering instructions for the woocommerce/product-collection block. [#60941]

## [1.7.0](https://github.com/woocommerce/email-editor/releases/tag/1.7.0) - 2025-09-26 

-   Patch - Fix Fatal error when reading site styles for some themes [#60967]
-   Minor - Add email rendering instructions for the core/video block and YouTube embeds. [#60957]

## [1.6.0](https://github.com/woocommerce/email-editor/releases/tag/1.6.0) - 2025-09-18 

-   Patch - Downgrade Emogrifier dependency to avoid conflict [#60994]
-   Minor - Add email rendering instructions for the core/audio and core/embed blocks. [#60813]
-   Minor - Add email rendering instructions for the core/cover block. [#60837]
-   Minor - Add email rendering instructions for the core/gallery block. [#60775]

## [1.5.0](https://github.com/woocommerce/email-editor/releases/tag/1.5.0) - 2025-09-09 

-   Patch - Add type check when extracting vars from theme style values in email editor [#60538]
-   Patch - Upgrade pelago/emogrifier to v8.0 [#60489]
-   Patch - Use a more robust way to post-process the style attribute values within the Email Editor. [#60764]
-   Minor - Add email block renderer for the Table core block. [#60514]
-   Minor - Add email rendering instructions for the core/media-text block. [#60752]
-   Minor - Remove `block_preview_url` from `WooCommerceEmailEditor` object [#60603]

## [1.4.2](https://github.com/woocommerce/email-editor/releases/tag/1.4.2) - 2025-08-21 

-   Patch - Filter unnecessary stylesheets from iframe assets [#60354]
-   Patch - Fix Email editor conflict with the site editor. [#60465]
-   Patch - Fix horizontal scrolling issue in the email editor on mobile devices. [#60355]
-   Patch - Use custom log filepath defined in WP_DEBUG_LOG when specified. [#60255]

## [1.4.1](https://github.com/woocommerce/email-editor/releases/tag/1.4.1) - 2025-08-08 

-   Patch - Introduce new class Assets_Manager to simplify integration. [#60165]

## [1.4.0](https://github.com/woocommerce/email-editor/releases/tag/1.4.0) - 2025-07-31 

-   Minor - Enable Site Logo and Site Title blocks for the Email Editor [#59624]
-   Patch - Add filtering personalization tags by the email post type. [#60072]
-   Patch - Add the new post_types property to the Abstract_Pattern class. [#60015]

## [1.3.0](https://github.com/woocommerce/email-editor/releases/tag/1.3.0) - 2025-07-24 

-   Patch - Integrate the convert class from the external HTML to Text library and remove the library dependency from the Email Editor package. [#59859]
-   Minor - Add functionality to sync block theme styles to the email editor. [#59757]
-   Minor - Add licensing and security policy. [#59859]

## [1.2.0](https://github.com/woocommerce/email-editor/releases/tag/1.2.0) - 2025-07-23 

-   Patch - Fix color inheritance in Paragraph and Heading blocks. [#59732]
-   Patch - Add documentation for block registration in the WooCommerce Email Editor [#59541]
-   Minor - Add `Styles_Helper` methods to generate inline styles from block attributes, and refactor blocks to utilize them. [#59678]

## [1.1.0](https://github.com/woocommerce/email-editor/releases/tag/1.1.0) - 2025-07-16 

-   Minor - Add Table_Wrapper_Helper utility class. [#59264]
-   Minor - Preserve personalization tags in email text version
-   Patch - Mark the emogrifier package a production dependency
-   Patch - Add documentation for Personalization Tags [#59226]

## [1.0.0](https://github.com/woocommerce/email-editor/releases/tag/1.0.0) - 2025-06-27 

-   Patch - Address PHP 8.4 deprecation warnings. [#57722]
-   Patch - Fix default rendering mode for WordPress 6.8 [#56820]
-   Patch - Fixed parsing empty argument values in personalization tags. [#58500]
-   Patch - Fix tiny rendering issues with image borders, list padding when the background color is set, and top margin for cite in the quote block. [#58796]
-   Patch - Sending correct email when user create an account after placing an order. [#57689]
-   Patch - Refactor Email Editor Container to use email editor container instead of Blocks registry container for better library export compatibility. [#59209]
-   Patch - Add command for PHP static analysis. [#58135]
-   Patch - Add email editor files to the Woo Monorepo [#55598]
-   Patch - Introduce a new Rendering_Context class that replaces Settings_Controller in renderer classes [#58796]
-   Patch - Monorepo: consolidate packages licenses to `GPL-2.0-or-later`. [#58941]
-   Patch - Remove unused Codeception config file for the email-editor package [#55971]
-   Patch - Remove usage of `settings.allowedBlockTypes` from the email editor configuration. [#58966]
-   Patch - Update package.json commands [#56161]
-   Patch - Add possibility to get current context to for personalization [#57330]
-   Patch - Fixed social links block styling by adding explicit margin-right:0 to prevent unwanted spacing on social icon images [#59188]
-   Patch - Add theme color pallete to base theme and remove the default heading color and use text color as fallback [#58078]
-   Patch - Ensure "Preview in new tab" shows the lastest editor saved content. [#58481]
-   Patch - Use email templates registry when listing allowed templates for association with an email post [#56110]
-   Minor - Add autosave timeout and disable code editor in editor settings [#57775]
-   Minor - Add email block renderer for the Quote core block. [#57280]
-   Minor - Add support for rendering Social Link and Social Links block in the Email Editor. [#58194]
-   Minor - Add Woo email content to the preview in the email editor [#57337]
-   Minor - Add `woocommerce_email_editor_send_preview_email_personalizer_context` filter to modify the personalizer context data for the send preview email function [#57795]
-   Minor - Handle Personalization Tags in href attributes [#57958]
-   Minor - Implement logging support in the email editor [#58607]
-   Minor - Add support for a block custom callback render_email_callback and remove Blocks_Registry class. [#59070]
-   Minor - Update package for publishing to Packagist [#59058]
