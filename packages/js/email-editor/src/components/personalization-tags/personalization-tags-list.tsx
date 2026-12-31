/**
 * External dependencies
 */
import { Popover } from '@wordpress/components';
import { DataViews, filterSortAndPaginate } from '@wordpress/dataviews';
import type { Action, Field, View } from '@wordpress/dataviews';
import { __ } from '@wordpress/i18n';
import { useMemo, useState } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';
import { store as blockEditorStore } from '@wordpress/block-editor';

/**
 * Internal dependencies
 */
import { recordEvent, recordEventOnce } from '../../events';
import type { PersonalizationTag } from '../../store';

const POPOVER_SLOT_NAME = 'woocommerce-personalization-tags-popovers';
const NO_SELECTION: string[] = [];

const getCategoryFilter = ( view: View ): string[] =>
	view.filters?.find( ( filter ) => filter.field === 'category' )?.value ??
	[];

const getActiveCategory = ( view: View ): string | null => {
	const categories = getCategoryFilter( view );
	return categories.length === 1 ? categories[ 0 ] : null;
};

const PersonalizationTagsList = ( {
	tags,
	onInsert,
	canInsertLink,
	closeCallback,
	openLinkModal,
	openedBy,
}: {
	tags: PersonalizationTag[];
	onInsert: ( tag: string ) => void;
	canInsertLink: boolean;
	closeCallback: () => void;
	openLinkModal: ( tag: PersonalizationTag ) => void;
	openedBy: string;
} ) => {
	const [ view, setView ] = useState< View >( {
		type: 'list',
		search: '',
		filters: [],
		sort: { field: 'category', direction: 'asc' },
		titleField: 'name',
		descriptionField: 'valueToInsert',
		fields: [ 'category' ],
		layout: { density: 'compact' },
		// Most sites have far fewer tags, so only very long lists get split into pages.
		page: 1,
		perPage: 100,
	} );

	const { updateBlockAttributes } = useDispatch( blockEditorStore );
	const { selectedBlockId, selectedBlockName } = useSelect( ( select ) => {
		const { getSelectedBlockClientId, getBlockName } =
			select( blockEditorStore );
		const clientId = getSelectedBlockClientId();
		return {
			selectedBlockId: clientId,
			selectedBlockName: clientId ? getBlockName( clientId ) : null,
		};
	}, [] );
	const canSetURL = selectedBlockName === 'core/button';

	const fields: Field< PersonalizationTag >[] = useMemo(
		() => [
			{
				id: 'name',
				label: __( 'Name', __i18n_text_domain__ ),
				enableGlobalSearch: true,
				enableHiding: false,
				filterBy: false,
			},
			{
				id: 'valueToInsert',
				label: __( 'Tag', __i18n_text_domain__ ),
				enableGlobalSearch: true,
				filterBy: false,
				render: ( { item } ) => (
					<code className="woocommerce-personalization-tags-modal-tag">
						{ item.valueToInsert }
					</code>
				),
			},
			// Not displayed. Keeps a tag findable by its token when the inserted text adds attributes.
			{
				id: 'token',
				enableGlobalSearch: true,
				filterBy: false,
			},
			{
				id: 'category',
				label: __( 'Category', __i18n_text_domain__ ),
				elements: [
					...new Set( tags.map( ( tag ) => tag.category ) ),
				].map( ( category ) => ( {
					value: category,
					label: category,
				} ) ),
				filterBy: { operators: [ 'isAny' ] },
			},
		],
		[ tags ]
	);

	const { data, paginationInfo } = useMemo(
		() => filterSortAndPaginate( tags, view, fields ),
		[ tags, view, fields ]
	);

	const insertTag = ( tag: PersonalizationTag ) => {
		onInsert( tag.valueToInsert );
		recordEvent( 'personalization_tags_modal_tag_insert_button_clicked', {
			insertedTag: tag.valueToInsert,
			activeCategory: getActiveCategory( view ),
			openedBy,
		} );
	};

	const actions: Action< PersonalizationTag >[] = [
		{
			id: 'insert',
			label: __( 'Insert', __i18n_text_domain__ ),
			isPrimary: true,
			callback: ( [ tag ] ) => insertTag( tag ),
		},
		{
			id: 'insert-as-link',
			label: __( 'Insert as link', __i18n_text_domain__ ),
			isEligible: ( tag ) =>
				canInsertLink &&
				tag.category === __( 'Link', __i18n_text_domain__ ),
			callback: ( [ tag ] ) => {
				closeCallback();
				openLinkModal( tag );
				recordEvent(
					'personalization_tags_modal_tag_insert_as_link_clicked',
					{
						tag: tag.valueToInsert,
						activeCategory: getActiveCategory( view ),
						openedBy,
					}
				);
			},
		},
		{
			id: 'set-as-url',
			label: __( 'Set as URL', __i18n_text_domain__ ),
			// Tags don't declare what they return, so URL tags are detected by their token.
			isEligible: ( tag ) => canSetURL && /\burl\b/.test( tag.token ),
			callback: ( [ tag ] ) => {
				void updateBlockAttributes( selectedBlockId, {
					url: tag.valueToInsert,
				} );
				closeCallback();
				recordEvent(
					'personalization_tags_modal_tag_set_as_url_clicked',
					{
						tag: tag.valueToInsert,
						activeCategory: getActiveCategory( view ),
						openedBy,
					}
				);
			},
		},
	];

	const onChangeView = ( newView: View ) => {
		if ( newView.search !== view.search ) {
			recordEventOnce(
				'personalization_tags_modal_search_control_input_updated',
				{ openedBy }
			);
		}
		const categories = getCategoryFilter( newView ).join( ',' );
		if ( categories !== getCategoryFilter( view ).join( ',' ) ) {
			recordEvent( 'personalization_tags_modal_category_filter_changed', {
				categories,
				openedBy,
			} );
		}
		setView( newView );
	};

	return (
		// The block toolbar points popovers at its own slot in the canvas, which sits under this modal.
		// Give DataViews popovers (e.g. the category filter) a slot inside the modal instead.
		<Popover.__unstableSlotNameProvider value={ POPOVER_SLOT_NAME }>
			<DataViews
				data={ data }
				fields={ fields }
				view={ view }
				onChangeView={ onChangeView }
				actions={ actions }
				paginationInfo={ paginationInfo }
				defaultLayouts={ { list: {} } }
				getItemId={ ( tag ) => tag.token }
				// A click on a list row selects it. Selecting inserts the tag, so the selection stays empty.
				selection={ NO_SELECTION }
				onChangeSelection={ ( [ token ] ) => {
					const tag = tags.find( ( item ) => item.token === token );
					if ( tag ) {
						insertTag( tag );
					}
				} }
			>
				<div className="woocommerce-personalization-tags-modal-toolbar">
					<DataViews.Search
						label={ __( 'Search tags', __i18n_text_domain__ ) }
					/>
					<DataViews.FiltersToggle />
				</div>
				<DataViews.FiltersToggled />
				<DataViews.Layout />
				<DataViews.Footer />
			</DataViews>
			<Popover.Slot name={ POPOVER_SLOT_NAME } />
		</Popover.__unstableSlotNameProvider>
	);
};

export { PersonalizationTagsList };
