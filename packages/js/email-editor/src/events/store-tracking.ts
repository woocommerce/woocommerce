/**
 * External dependencies
 */
import { use, select } from '@wordpress/data';
import { store as preferencesStore } from '@wordpress/preferences';
import { store as editorStore } from '@wordpress/editor';
import { store as blockEditorStore } from '@wordpress/block-editor';
import {
	isUnmodifiedDefaultBlock,
	type BlockInstance,
} from '@wordpress/blocks';
import { __ } from '@wordpress/i18n';
/**
 * Internal dependencies
 */
import { recordEvent, isEventTrackingEnabled } from './event-pipeline';

/**
 * Handler functions for tracking individual events recorder by the listening to store actions.
 */
const trackSetDeviceType = ( deviceType: string ) => {
	recordEvent(
		`header_preview_dropdown_${ deviceType.toLowerCase() }_selected`
	);
};

const trackSetPreference = ( scope, name, value ) => {
	const valueBeforeToggle = select( preferencesStore ).get( scope, name );
	if ( valueBeforeToggle === value ) {
		return;
	}
	const trackedPreferences = {
		focusMode: 'focus_mode_toggle',
		fullscreenMode: 'full_screen_mode_toggle',
		distractionFree: 'distraction_free_toggle',
		fixedToolbar: 'fixed_toolbar_toggle',
	};
	if ( trackedPreferences[ name ] ) {
		recordEvent( trackedPreferences[ name ], { isEnabled: value } );
	}
};

// We are a bit guessing here that user uses the inserter that is opened.
const getOpenedInserter = () => {
	if ( select( editorStore ).isInserterOpened() ) {
		return 'inserter_sidebar';
	}
	if (
		document.getElementsByClassName(
			'block-editor-inserter__quick-inserter'
		).length
	) {
		return 'quick_inserter';
	}
	return null;
};

// Inserter search and the pattern explorer pass the bare pattern name instead of `{ patternName }` before Gutenberg #86745.
const getPatternName = (
	meta: string | { patternName?: string } | null | undefined
) => ( typeof meta === 'string' ? meta : meta?.patternName );

const trackBlockAndPatternInsertion = ( ...args ) => {
	const source = getOpenedInserter() ?? 'other_inserter';
	const blockData = args[ 0 ];
	const patternName = getPatternName( args[ 5 ] );

	// Single block insertion
	if (
		Array.isArray( blockData ) === false &&
		typeof blockData === 'object'
	) {
		recordEvent( `${ source }_library_block_selected`, {
			blockName: blockData.name,
		} );
	}

	// Patter inserted
	if ( Array.isArray( blockData ) && patternName ) {
		recordEvent( `${ source }_library_pattern_selected`, {
			patternName,
		} );
	}
};

// The types miss the `role` argument. With 'content', an empty paragraph that only has styles set still counts, as in Gutenberg's inserter.
const isUnmodifiedDefaultBlockWithRole = isUnmodifiedDefaultBlock as (
	block: Pick< BlockInstance, 'name' | 'attributes' >,
	role?: string
) => boolean;

/**
 * Gutenberg replaces the selected block, instead of inserting after it, when the inserter
 * adds to an empty paragraph and when a block is picked from the "/" list.
 * Other replaces (transforms, pastes) are not inserts and return null.
 */
const getReplacingInserter = (
	clientIds: string | string[],
	initialPosition?: number | null
) => {
	const ids = Array.isArray( clientIds ) ? clientIds : [ clientIds ];
	const { getBlock, getSelectedBlockClientId } = select( blockEditorStore );
	if ( ids.length !== 1 || ids[ 0 ] !== getSelectedBlockClientId() ) {
		return null;
	}
	if (
		document.getElementsByClassName( 'block-editor-autocompleters__block' )
			.length
	) {
		return 'slash_inserter';
	}
	// Pastes into an empty paragraph replace it with caret position -1; the inserter never passes -1.
	if ( initialPosition === -1 ) {
		return null;
	}
	const inserter = getOpenedInserter();
	const block = getBlock( ids[ 0 ] );
	return inserter &&
		block &&
		isUnmodifiedDefaultBlockWithRole( block, 'content' )
		? inserter
		: null;
};

const trackBlockAndPatternReplacement = (
	clientIds: string | string[],
	blocks: BlockInstance | BlockInstance[],
	_indexToSelect?: number | null,
	initialPosition?: number | null,
	meta?: string | { patternName?: string }
) => {
	const source = getReplacingInserter( clientIds, initialPosition );
	if ( ! source ) {
		return;
	}
	const patternName = getPatternName( meta );
	if ( patternName ) {
		recordEvent( `${ source }_library_pattern_selected`, {
			patternName,
		} );
		return;
	}
	const replacement = Array.isArray( blocks ) ? blocks : [ blocks ];
	if ( replacement.length === 1 ) {
		recordEvent( `${ source }_library_block_selected`, {
			blockName: replacement[ 0 ].name,
		} );
	}
};

const trackSetRenderingMode = ( renderingMode: string ) => {
	const currentRenderingMode = select( editorStore ).getRenderingMode();
	if ( currentRenderingMode === renderingMode ) {
		return;
	}
	const isPreviewDropdownOpened = !! document.querySelector(
		`[aria-label="${ __( 'View options' ) }"]`
	);
	// We want to track the event only from the dropdown.
	// The mode might also change when switching between an email content and template.
	if ( isPreviewDropdownOpened ) {
		recordEvent( 'preview_dropdown_rendering_mode_changed', {
			renderingMode,
		} );
	}
};

/**
 * List of store actions to be tracked.
 */
const TRACKED_STORE_EVENTS = {
	'core/editor': {
		autosave: 'editor_content_auto_saved',
		setDeviceType: trackSetDeviceType,
		setRenderingMode: trackSetRenderingMode,
	},
	'core/block-editor': {
		insertBlock: trackBlockAndPatternInsertion,
		insertBlocks: trackBlockAndPatternInsertion,
		replaceBlocks: trackBlockAndPatternReplacement,
	},
	'core/preferences': {
		set: trackSetPreference,
	},
	'core/commands': {
		open: 'command_menu_opened',
		close: 'command_menu_closed',
	},
};

const rewrittenActions = {};
const originalActions = {};

export const initStoreTracking = () => {
	if ( ! isEventTrackingEnabled() ) {
		return;
	}

	use( ( registry ) => ( {
		dispatch: ( namespace ) => {
			const storeName =
				typeof namespace === 'object' ? namespace.name : namespace;
			const actions = registry.dispatch( storeName );
			const trackers = TRACKED_STORE_EVENTS[ storeName ];

			if ( ! trackers ) {
				return actions;
			}

			// Initialize namespace level objects if not yet done.
			if ( ! rewrittenActions[ storeName ] ) {
				rewrittenActions[ storeName ] = {};
			}
			if ( ! originalActions[ storeName ] ) {
				originalActions[ storeName ] = {};
			}

			for ( const [ action, event ] of Object.entries( trackers ) ) {
				if ( ! originalActions[ storeName ][ action ] ) {
					originalActions[ storeName ][ action ] = actions[ action ];
					rewrittenActions[ storeName ][ action ] = ( ...args ) => {
						try {
							if ( typeof event === 'function' ) {
								event( ...args );
							} else if ( typeof event === 'string' ) {
								recordEvent( event );
							}
						} catch ( error ) {
							// eslint-disable-next-line no-console
							console.error( 'Error tracking event', error );
						}
						return originalActions[ storeName ][ action ](
							...args
						);
					};
				}
				actions[ action ] = rewrittenActions[ storeName ][ action ];
			}

			return actions;
		},
	} ) );
};
