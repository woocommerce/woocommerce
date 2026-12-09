interface Window {
	_wpCollaborationEnabled?: boolean;
	_wpLoadBlockEditor?: Promise< unknown >;
	wp: {
		editPost: {
			initializeEditor: (
				id: string,
				postType: string,
				postId: string,
				settings: unknown,
				initialEdits: Record< string, unknown >
			) => unknown;
		};
	};
	WooCommerceEmailEditor: {
		current_wp_user_email: string;
		user_theme_post_id: number;
		urls: {
			listings: string;
			send: string;
		};
		editor_settings: unknown; // Can't import type in global.d.ts. Typed in getEditorSettings() in store/settings.ts
		editor_theme: unknown; // Can't import type in global.d.ts. Typed in getEditorTheme() in store/settings.ts
		current_post_type: string;
		current_post_id: string;
		post_editor_settings?: Record< string, unknown >; // Set on pages that start the post editor with the email editor plugin.
	};
	__i18n_text_domain__?: string;
}

// Text domain used by `__()`, `_x()`, `_n()`, `_nx()` calls inside this package.
// Consumers should replace this identifier with their own text domain string
// at bundle time via `webpack.DefinePlugin` (or an equivalent). See
// `development.md` for a build configuration example. When the substitution
// is not configured, the package falls back to `'woocommerce'` at runtime
// (see `src/index.ts`).
declare const __i18n_text_domain__: string;
