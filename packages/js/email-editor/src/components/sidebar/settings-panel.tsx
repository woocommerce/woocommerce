/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import { applyFilters } from '@wordpress/hooks';
import { useMemo } from '@wordpress/element';
import { createSlotFill } from '@wordpress/components';
import { ErrorBoundary, PluginDocumentSettingPanel } from '@wordpress/editor';

/**
 * Internal dependencies
 */
import { RichTextWithButton } from '../personalization-tags/rich-text-with-button';
import {
	recordEvent,
	recordEventOnce,
	debouncedRecordEvent,
} from '../../events';

const tracking = {
	recordEvent,
	recordEventOnce,
	debouncedRecordEvent,
};

/**
 * A slot fill for the email actions section of the email editor.
 *
 * This component is used to render the email actions section of the email editor.
 */
const { Fill: EmailActionsFill, Slot } = createSlotFill(
	'WooCommerceEmailEditorPostSummarySection'
);

export { EmailActionsFill };

export function SettingsPanel() {
	const SidebarExtensionComponent = useMemo(
		() =>
			applyFilters(
				'woocommerce_email_editor_setting_sidebar_extension_component',
				RichTextWithButton,
				tracking
			) as () => JSX.Element,
		[]
	);

	return (
		<PluginDocumentSettingPanel
			name="email-settings-panel"
			title={ __( 'Settings', __i18n_text_domain__ ) }
			className="woocommerce-email-editor__settings-panel"
		>
			<Slot />
			{ /* @ts-expect-error ErrorBoundary might not accept children of type JSX.Element */ }
			<ErrorBoundary canCopyContent>
				{ <SidebarExtensionComponent /> }
			</ErrorBoundary>
		</PluginDocumentSettingPanel>
	);
}
