/**
 * External dependencies
 */
import { useDispatch, useSelect } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import { useEffect, useMemo } from '@wordpress/element';
import { PluginArea } from '@wordpress/plugins';

/**
 * Internal dependencies
 */
import { getAllowedBlockNames } from '../blocks';
import { SendPreview } from '../components/preview';
import { BlockCompatibilityWarnings } from '../components/sidebar';
import { SettingsPanel } from '../components/sidebar/settings-panel';
import { TemplateSettingsPanel } from '../components/sidebar/template-settings-panel';
import { TemplateAreaEditingMode } from '../components/template-areas';
import { TemplateCanvasAffordance } from '../components/template-canvas-affordance';
import { TemplateSelection } from '../components/template-select';
import {
	useContentValidation,
	useEmailCss,
	useIsEmailEditor,
	useNoticeOverrides,
	useRemoveSavingFailedNotices,
} from '../hooks';
import { storeName } from '../store';

// The post editor shows notices only from the default context.
const POST_EDITOR_NOTICES_CONTEXT = 'global';

/**
 * Keeps the email styles, theme settings and allowed blocks in the editor settings.
 * The post editor sends its own settings again whenever they change, and with a
 * block theme it replaces the theme settings with the site's, so the email
 * settings are applied again each time they are replaced.
 */
function useEmailEditorSettings() {
	const [ styles ] = useEmailCss();
	const features = useSelect(
		( select ) =>
			select( storeName ).getInitialEditorSettings()
				?.__experimentalFeatures,
		[]
	);
	const blockTypes = useSelect(
		// The blocks store types don't include its selectors.
		( select ) => select( 'core/blocks' ).getBlockTypes() as unknown[],
		[]
	);
	// getAllowedBlockNames() reads the block registry, so recompute it when the registry changes.
	const allowedBlockTypes = useMemo(
		() => getAllowedBlockNames(),
		// eslint-disable-next-line react-hooks/exhaustive-deps
		[ blockTypes ]
	);

	const isApplied = useSelect(
		( select ) => {
			const settings = select( editorStore ).getEditorSettings() as {
				styles?: unknown;
				__experimentalFeatures?: unknown;
				allowedBlockTypes?: unknown;
				responsiveEditingEnabled?: boolean;
			};
			return (
				settings.styles === styles &&
				settings.__experimentalFeatures === features &&
				settings.allowedBlockTypes === allowedBlockTypes &&
				settings.responsiveEditingEnabled === false
			);
		},
		[ styles, features, allowedBlockTypes ]
	);

	const { updateEditorSettings } = useDispatch( editorStore );
	useEffect( () => {
		if ( isApplied ) {
			return;
		}
		void updateEditorSettings( {
			styles,
			__experimentalFeatures: features,
			allowedBlockTypes,
			// WordPress 7.1 responsive styles produce media-query-based styles
			// that the email renderer cannot inline, so keep the feature off.
			responsiveEditingEnabled: false,
		} as Parameters< typeof updateEditorSettings >[ 0 ] );
	}, [
		isApplied,
		styles,
		features,
		allowedBlockTypes,
		updateEditorSettings,
	] );
}

function EmailEditorPluginContent() {
	useEmailEditorSettings();
	useContentValidation( POST_EDITOR_NOTICES_CONTEXT );
	useNoticeOverrides();
	useRemoveSavingFailedNotices();

	const { removeEditorPanel } = useDispatch( editorStore );
	useEffect( () => {
		// The email settings panel shows the status and template, so hide core's rows for posts.
		void removeEditorPanel( 'post-status' );
	}, [ removeEditorPanel ] );

	const isTemplate = useSelect(
		( select ) =>
			select( editorStore ).getCurrentPostType() === 'wp_template',
		[]
	);

	return (
		<>
			<TemplateSelection />
			<TemplateAreaEditingMode />
			<TemplateCanvasAffordance />
			<SendPreview />
			{ isTemplate ? <TemplateSettingsPanel /> : <SettingsPanel /> }
			<BlockCompatibilityWarnings />
			<PluginArea scope="woocommerce-email-editor" />
		</>
	);
}

export function EmailEditorPlugin() {
	const isEmailEditor = useIsEmailEditor();
	if ( ! isEmailEditor ) {
		return null;
	}
	return <EmailEditorPluginContent />;
}
