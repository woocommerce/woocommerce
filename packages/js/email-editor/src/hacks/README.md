# Email Editor Hacks

We intentionally call these "hacks" because they are workarounds for missing upstream APIs in WordPress/Gutenberg. **Our goal is to work upstream with the WordPress and Gutenberg teams to get proper APIs added so we can remove these workarounds.**

Each hack below represents functionality that should ideally be supported through official WordPress/Gutenberg APIs.

## Current Hacks

### 1. Notices Slot ([notices-slot.tsx](notices-slot.tsx))

**Purpose:** Renders a portal for displaying notices before the visual editor.

**Missing Upstream API:** There is currently no API to add notices with custom context to the content area in the block editor.

**What it does:** Creates a DOM portal that inserts a container as the first child of the visual editor, allowing notices to be rendered in a custom location.

**Upstream solution needed:** An official API for registering custom notice contexts and controlling notice placement within the editor.

---

### 2. Publish/Save Button Management ([publish-save.tsx](publish-save.tsx))

**Purpose:** Conditionally hides the default publish button and adds a custom "Send" button for email posts.

**Missing Upstream API:** No official way to customize or replace the publish button behavior based on specific post type requirements.

**What it does:**

- Uses DOM manipulation and MutationObserver to hide/show the default publish button
- Creates a portal to render a custom "Send" button next to the publish button
- Determines visibility based on whether changes are in the post, template, or both

**Upstream solution needed:** An official API for customizing or replacing the publish button, including the ability to register custom save actions for specific post types.

---

### 3. Move to Trash Action ([move-to-trash.tsx](move-to-trash.tsx))

**Purpose:** Replaces the default "Move to Trash" action with a custom implementation for email posts.

**Missing Upstream API:** While entity actions can be registered, there's no clean way to customize the built-in trash behavior without unregistering and re-registering.

**What it does:**

- Unregisters the default `move-to-trash` action
- Registers a custom trash action specific to email posts
- Hooks into `core.registerPostTypeSchema`, which fires when the editor registers the post type's actions

**Upstream solution needed:** A filter or configuration option to customize built-in entity actions without needing to unregister and re-register them.

**WordPress 7.2+:** Entity actions are registered on the server (`wp_entity_actions_api_init`) and `core.registerPostTypeSchema` no longer fires in the email editor, so this hack has no effect. `Email_Editor::register_entity_actions()` in the PHP package replaces core's action instead for post types that opt in with the `woocommerce_email_editor_replace_trash_action` PHP filter (other post types keep core's "Trash…"), and the `@woocommerce/email-editor/entity-actions` script module reads its JavaScript parts from the `woocommerce_email_editor_entity_actions` filter ([entity-actions.ts](../entity-actions.ts)). This hack can be removed once WordPress 7.2 is the minimum.

---

### 4. Template Actions Modification ([modify-template-actions.tsx](modify-template-actions.tsx))

**Purpose:** Adapts template actions for email templates to work around the "Active Templates" feature introduced in WordPress/Gutenberg.

**What it does:**

- Removes the default "Duplicate" action (not needed for email templates)
- Removes the default Gutenberg "Reset" action
- Registers a custom reset template action that maintains previous behavior
- Applies modifications only to `wp_template` post type

**WordPress 7.2+:** Like the trash hack, this has no effect. Core's "Reset" action resets email templates correctly, and core no longer offers "Duplicate" for templates.

**Solution needed:** We need to find out how to align the email editor with the Active Templates feature. We should aim to integrate with the Site editor to add support for email templates and that way we could support the template management and new actions introduced in the Active Templates feature.

---

### 5. Post Lock ([post-lock.tsx](post-lock.tsx))

**Purpose:** Keeps the email's post lock while the email is open, releases it as soon as the person leaves the editor, and sends "Exit editor" in the "already being edited" dialog to the email listing.

**Missing Upstream API:** Core's editor releases the lock on `beforeunload` with the lock it had when the dialog mounted, refreshes the lock of whichever post is current (the template, after "Edit template"), and links "Exit editor" to the WordPress post list.

**What it does:**

- Releases the lock on `pagehide`, which fires only when the page is really left, unless the page goes into the back/forward cache. The lock taken on load comes in the `initialActivePostLock` editor setting, so core's editor never gets it to release on `beforeunload`, which also fires when the person cancels the "Leave site?" prompt.
- Puts the email's ID in the heartbeat's `wp-refresh-post-lock` data, so the email stays locked while its template is edited.
- Sends a click on the post list link in `.editor-post-locked-modal` to `urls.listings`.

**Upstream solution needed:** A setting for the post list URL of the lock dialog, and a release that runs only when the page is left and uses the current lock and the post the lock belongs to.

---
