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
import { SettingsPanel } from '../components/sidebar/settings-panel';
import { TemplateSettingsPanel } from '../components/sidebar/template-settings-panel';
import { TemplateAreaEditingMode } from '../components/template-areas';
import { useEmailCss, useIsEmailEditor } from '../hooks';

/**
 * Keeps the email styles and allowed blocks in the editor settings.
 * The post editor sends its own settings again whenever they change, so the
 * email settings are applied again each time they are replaced.
 */
function useEmailEditorSettings() {
	const [ styles ] = useEmailCss();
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
				allowedBlockTypes?: unknown;
				responsiveEditingEnabled?: boolean;
			};
			return (
				settings.styles === styles &&
				settings.allowedBlockTypes === allowedBlockTypes &&
				settings.responsiveEditingEnabled === false
			);
		},
		[ styles, allowedBlockTypes ]
	);

	const { updateEditorSettings } = useDispatch( editorStore );
	useEffect( () => {
		if ( isApplied ) {
			return;
		}
		void updateEditorSettings( {
			styles,
			allowedBlockTypes,
			// WordPress 7.1 responsive styles produce media-query-based styles
			// that the email renderer cannot inline, so keep the feature off.
			responsiveEditingEnabled: false,
		} as Parameters< typeof updateEditorSettings >[ 0 ] );
	}, [ isApplied, styles, allowedBlockTypes, updateEditorSettings ] );
}

function EmailEditorPluginContent() {
	useEmailEditorSettings();
	const isTemplate = useSelect(
		( select ) =>
			select( editorStore ).getCurrentPostType() === 'wp_template',
		[]
	);

	return (
		<>
			{ isTemplate ? <TemplateSettingsPanel /> : <SettingsPanel /> }
			<TemplateAreaEditingMode />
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
