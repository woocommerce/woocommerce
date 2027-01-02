# Theme.json for the email editor

We use theme.json to define settings and styles for the email editor and we reuse the definitions also in the rendering engine.
The theme is used in combination with the [core's theme.json](https://github.com/WordPress/WordPress/blob/master/wp-includes/theme.json). We load the core's theme.json first and then we merge the email editor's theme.json on top of it.

In this file we want to document settings and styles that are specific to the email editor.

## Settings

- **color**: We disable gradients, because they are not supported in many email clients. We may add the support later.
- **layout**: We set content width to 660px, because it's the most common width for emails. This is meant as a default value.
- **background**: We turn background images off and allow them only on the blocks whose renderer supports them. See the block settings below.
- **spacing**: We allow only px units, because they are the most reliable in email clients. We may add the support for other units later with some sort of conversion to px. We also disable margins because they are not supported in our renderer (margin collapsing might be tricky).
- **border**: We want to allow all types of borders and border styles.
- **shadow**: We turn off the default presets. The shadow control needs at least one preset, so this hides it. Our renderer does not support shadows.
- **typography**: We enable fontWeight, fontStyle, and letterSpacing because they are supported by our renderer. We disable the dropCap appearance setting because it is not supported. We also define a set of basic font families that are safe to use with emails. The list was copied from the battle-tested legacy editor.
- **custom.fontWeights**: The font weights the editor offers for each font family, keyed by the font family slug, as a comma-separated string (values in `custom` must be strings, numbers or objects). The email does not load web fonts, so the reader sees the first font in the stack that their device has. Most of those fonts only come in regular and bold. Stacks that fall back to Helvetica Neue also have light and medium on Apple devices. Italic is offered for every weight. A font family with its own `fontFace` list uses that list instead. A font family with neither shows every weight.

## Block settings

Settings for single blocks (`settings.blocks`) are in [Integrations/Core/theme.json](../Integrations/Core/theme.json). Do not put them in `Engine/theme.json`. The theme controller can load that file before WordPress registers the blocks, and `WP_Theme_JSON` drops entries for blocks that are not registered.

- **Group, Columns, Column, Quote, Paragraph, Heading, List and Button**: We allow background images.
- **Group, Columns, Column, Quote and Content**: We turn off the color of inner buttons (`color.button`) because it does not reach the email. It stays on in the main settings, because the Styles sidebar uses it.
- **Image**: We turn off "Enlarge on click" (`lightbox.allowEditing`) because emails cannot open a lightbox.
- **Button**: We turn on the width control (`dimensions.width`) with the 25%, 50%, 75% and 100% presets. They use the same slugs as WordPress core, so the presets saved with a button resolve in the email.

To allow a background image on another block, set `settings.blocks.<block name>.background.backgroundImage` to `true` with the `woocommerce_email_editor_theme_json` filter. The core integration adds these block settings at priority 0, before other callbacks of the filter, so the callbacks can also change them.

## Styles

- **spacing**: We define default padding for the emails.
- **color**: We define default colors for text and background of the emails.
- **typography**: We define default font family and font size for the emails.
