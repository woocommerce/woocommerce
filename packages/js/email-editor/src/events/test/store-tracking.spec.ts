/**
 * External dependencies
 */
import { select, use } from '@wordpress/data';
import {
	createBlock,
	registerBlockType,
	setDefaultBlockName,
	type BlockInstance,
} from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import { initStoreTracking } from '../store-tracking';
import { recordEvent } from '../event-pipeline';

jest.mock( '../event-pipeline', () => ( {
	recordEvent: jest.fn(),
	isEventTrackingEnabled: () => true,
} ) );

jest.mock( '@wordpress/data', () => ( {
	...jest.requireActual( '@wordpress/data' ),
	select: jest.fn(),
	use: jest.fn(),
} ) );

jest.mock( '@wordpress/editor', () => ( { store: 'core/editor' } ) );
jest.mock( '@wordpress/preferences', () => ( { store: 'core/preferences' } ) );
jest.mock( '@wordpress/block-editor', () => ( {
	store: 'core/block-editor',
} ) );

// store-tracking.ts keeps the first original action it sees, so the same mocks serve every test.
const originalActions = {
	insertBlock: jest.fn(),
	insertBlocks: jest.fn(),
	replaceBlocks: jest.fn(),
};

const QUICK_INSERTER =
	'<div class="block-editor-inserter__quick-inserter"></div>';
// The "/" block list as rendered by the components Autocomplete popover.
const SLASH_INSERTER_LIST = `
	<div class="components-autocomplete__results" role="listbox">
		<button type="button" role="option" class="components-autocomplete__result block-editor-autocompleters__block">Heading</button>
	</div>`;

// Inserter search and the pattern explorer pass the bare name before Gutenberg #86745.
const PATTERN_META = [
	[ 'object', { patternName: 'woocommerce/email-footer' } ],
	[ 'string', 'woocommerce/email-footer' ],
];

let blockEditorActions: typeof originalActions;
let isInserterOpened: boolean;
let blocksById: Record< string, BlockInstance >;
let selectedClientId: string | null;

function selectParagraph( attributes = {} ) {
	const paragraph = createBlock( 'core/paragraph', attributes );
	blocksById[ paragraph.clientId ] = paragraph;
	selectedClientId = paragraph.clientId;
	return paragraph;
}

const heading = () =>
	( { name: 'core/heading', attributes: {}, innerBlocks: [] } ) as never;

describe( 'initStoreTracking', () => {
	beforeAll( () => {
		const fakeSelectors: Record< string, object > = {
			'core/editor': {
				isInserterOpened: () => isInserterOpened,
			},
			'core/block-editor': {
				getBlock: ( clientId: string ) => blocksById[ clientId ],
				getSelectedBlockClientId: () => selectedClientId,
			},
		};
		// @wordpress/blocks reads its own store through the same `select`.
		const { select: actualSelect } =
			jest.requireActual( '@wordpress/data' );
		jest.mocked( select ).mockImplementation(
			( store ) =>
				fakeSelectors[ store as string ] ?? actualSelect( store )
		);

		registerBlockType( 'core/paragraph', {
			apiVersion: 3,
			title: 'Paragraph',
			category: 'text',
			attributes: {
				content: { type: 'rich-text', role: 'content' },
				dropCap: { type: 'boolean', default: false },
				align: { type: 'string' },
			},
			save: () => null,
		} as never );
		setDefaultBlockName( 'core/paragraph' );

		initStoreTracking();
		const plugin = jest.mocked( use ).mock.calls[ 0 ][ 0 ];
		const registry = {
			dispatch: () => ( { ...originalActions } ),
		};
		blockEditorActions = plugin( registry as never ).dispatch(
			'core/block-editor'
		);
	} );

	beforeEach( () => {
		jest.clearAllMocks();
		document.body.innerHTML = '';
		isInserterOpened = false;
		blocksById = {};
		selectedClientId = null;
	} );

	describe( 'replaceBlocks', () => {
		it( 'tracks a block the inserter sidebar puts in place of an empty paragraph', () => {
			isInserterOpened = true;
			const paragraph = selectParagraph();
			const block = heading();

			blockEditorActions.replaceBlocks(
				paragraph.clientId,
				block,
				null,
				0
			);

			expect( recordEvent ).toHaveBeenCalledTimes( 1 );
			expect( recordEvent ).toHaveBeenCalledWith(
				'inserter_sidebar_library_block_selected',
				{ blockName: 'core/heading' }
			);
			expect( originalActions.replaceBlocks ).toHaveBeenCalledWith(
				paragraph.clientId,
				block,
				null,
				0
			);
		} );

		it( 'tracks a block the quick inserter puts in place of an empty paragraph', () => {
			document.body.innerHTML = QUICK_INSERTER;
			const paragraph = selectParagraph();

			blockEditorActions.replaceBlocks(
				paragraph.clientId,
				heading(),
				null,
				null
			);

			expect( recordEvent ).toHaveBeenCalledTimes( 1 );
			expect( recordEvent ).toHaveBeenCalledWith(
				'quick_inserter_library_block_selected',
				{ blockName: 'core/heading' }
			);
		} );

		it.each( PATTERN_META )(
			'tracks a pattern the inserter puts in place of an empty paragraph (meta: %s)',
			( _shape, meta ) => {
				isInserterOpened = true;
				const paragraph = selectParagraph();

				blockEditorActions.replaceBlocks(
					paragraph.clientId,
					[ heading() ],
					null,
					0,
					meta
				);

				expect( recordEvent ).toHaveBeenCalledTimes( 1 );
				expect( recordEvent ).toHaveBeenCalledWith(
					'inserter_sidebar_library_pattern_selected',
					{ patternName: 'woocommerce/email-footer' }
				);
				expect( originalActions.replaceBlocks ).toHaveBeenCalledWith(
					paragraph.clientId,
					expect.any( Array ),
					null,
					0,
					meta
				);
			}
		);

		it( 'tracks a block picked from the "/" list', () => {
			document.body.innerHTML = SLASH_INSERTER_LIST;
			// The "/" list wins even when the inserter sidebar is open too.
			isInserterOpened = true;
			const paragraph = selectParagraph( { content: '/heading' } );

			blockEditorActions.replaceBlocks(
				[ paragraph.clientId ],
				[ heading() ],
				undefined,
				undefined
			);

			expect( recordEvent ).toHaveBeenCalledTimes( 1 );
			expect( recordEvent ).toHaveBeenCalledWith(
				'slash_inserter_library_block_selected',
				{ blockName: 'core/heading' }
			);
		} );

		it( 'tracks an empty paragraph that only has style attributes set', () => {
			isInserterOpened = true;
			const paragraph = selectParagraph( { align: 'center' } );

			blockEditorActions.replaceBlocks( paragraph.clientId, heading() );

			expect( recordEvent ).toHaveBeenCalledWith(
				'inserter_sidebar_library_block_selected',
				{ blockName: 'core/heading' }
			);
		} );

		it( 'ignores a transform of a paragraph with text while the inserter is open', () => {
			isInserterOpened = true;
			const paragraph = selectParagraph( { content: 'Hello' } );

			blockEditorActions.replaceBlocks(
				[ paragraph.clientId ],
				[ heading() ]
			);

			expect( recordEvent ).not.toHaveBeenCalled();
			expect( originalActions.replaceBlocks ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'ignores a replace of an empty paragraph when no inserter is open', () => {
			const paragraph = selectParagraph();

			blockEditorActions.replaceBlocks(
				[ paragraph.clientId ],
				[ heading() ]
			);

			expect( recordEvent ).not.toHaveBeenCalled();
			expect( originalActions.replaceBlocks ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'ignores a paste into an empty paragraph while the inserter is open', () => {
			isInserterOpened = true;
			const paragraph = selectParagraph();

			// Rich text and block paste both replace with this selection position.
			blockEditorActions.replaceBlocks(
				[ paragraph.clientId ],
				[ heading() ],
				0,
				-1
			);

			expect( recordEvent ).not.toHaveBeenCalled();
			expect( originalActions.replaceBlocks ).toHaveBeenCalledTimes( 1 );
		} );

		it.each( [
			[
				'the inserter sidebar is open',
				() => ( isInserterOpened = true ),
			],
			[
				'the "/" list is open',
				() => ( document.body.innerHTML = SLASH_INSERTER_LIST ),
			],
		] )(
			'ignores a replace of a block other than the selected one when %s',
			( _case, openInserter ) => {
				openInserter();
				const paragraph = selectParagraph();
				selectedClientId = 'another-block';

				blockEditorActions.replaceBlocks(
					paragraph.clientId,
					heading()
				);

				expect( recordEvent ).not.toHaveBeenCalled();
			}
		);
	} );

	describe( 'insertBlocks and insertBlock', () => {
		it( 'tracks a block inserted from the inserter sidebar', () => {
			isInserterOpened = true;

			blockEditorActions.insertBlock( heading() );

			expect( recordEvent ).toHaveBeenCalledWith(
				'inserter_sidebar_library_block_selected',
				{ blockName: 'core/heading' }
			);
			expect( originalActions.insertBlock ).toHaveBeenCalledTimes( 1 );
		} );

		it.each( PATTERN_META )(
			'tracks a pattern inserted with no inserter open as other_inserter (meta: %s)',
			( _shape, meta ) => {
				blockEditorActions.insertBlocks(
					[ heading() ],
					0,
					undefined,
					true,
					0,
					meta
				);

				expect( recordEvent ).toHaveBeenCalledWith(
					'other_inserter_library_pattern_selected',
					{ patternName: 'woocommerce/email-footer' }
				);
				expect( originalActions.insertBlocks ).toHaveBeenCalledTimes(
					1
				);
			}
		);

		it( 'tracks a block inserted from the quick inserter', () => {
			document.body.innerHTML = QUICK_INSERTER;

			blockEditorActions.insertBlocks( heading() );

			expect( recordEvent ).toHaveBeenCalledWith(
				'quick_inserter_library_block_selected',
				{ blockName: 'core/heading' }
			);
		} );
	} );
} );
