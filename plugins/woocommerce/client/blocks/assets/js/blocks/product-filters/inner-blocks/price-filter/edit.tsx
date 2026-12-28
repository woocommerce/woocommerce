/**
 * External dependencies
 */
import {
	BlockContextProvider,
	useBlockProps,
	InnerBlocks,
	store as blockEditorStore,
} from '@wordpress/block-editor';
import { useDispatch } from '@wordpress/data';
import { useCollectionData } from '@woocommerce/base-context/hooks';
import { __ } from '@wordpress/i18n';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { useCurrentDisplayStyle } from '@woocommerce/editor-components/display-style-switcher';
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import { getCurrency } from '@woocommerce/price-format';
import type { SelectableItemsContext } from '@woocommerce/types';

/**
 * Internal dependencies
 */
import { getAllowedBlocks } from '../../utils/get-allowed-blocks';
import {
	getPriceFilterData,
	getPriceRanges,
	getPriceRangeValue,
	getPriceRangeLabel,
	MAX_PRICE_RANGES,
	suggestSplitPoints,
} from './utils';
import { InitialDisabled } from '../../components/initial-disabled';
import { Inspector } from './inspector';
import type { EditProps } from './types';
import type { FilterItemFields } from '../../types';

const Edit = ( props: EditProps ) => {
	const blockProps = useBlockProps();
	const { attributes, setAttributes, clientId } = props;
	const { priceRanges, showCounts } = attributes;
	const [ counts, setCounts ] = useState< Record< string, number > >( {} );

	// Ranges are only for blocks that read them, such as a List or Dropdown.
	const isRangeStyle = !! useCurrentDisplayStyle( clientId );
	const { __unstableMarkNextChangeAsNotPersistent } =
		useDispatch( blockEditorStore );

	const { data, isLoading } = useCollectionData( {
		queryPrices: true,
		queryState: {},
		isEditor: true,
	} );
	const priceData = getPriceFilterData( data );

	// A List or Dropdown needs ranges, also when added from the inserter instead of Display Style.
	useEffect( () => {
		if ( ! isRangeStyle || priceRanges?.length || isLoading ) {
			return;
		}
		const points = suggestSplitPoints( priceData.min, priceData.max );
		// Saving an empty list again would rerun this effect forever.
		if ( points.length ) {
			// Part of the style change, so Undo goes back to the old style instead of stopping here.
			__unstableMarkNextChangeAsNotPersistent();
			setAttributes( { priceRanges: points } );
		}
	}, [
		isRangeStyle,
		priceRanges,
		isLoading,
		priceData.min,
		priceData.max,
		setAttributes,
		__unstableMarkNextChangeAsNotPersistent,
	] );

	// Count the products in each range, to show in the editor preview.
	useEffect( () => {
		if ( ! showCounts || ! isRangeStyle ) {
			return;
		}
		let current = true;
		const unit = 10 ** getCurrency().minorUnit;
		Promise.all(
			getPriceRanges( priceRanges, MAX_PRICE_RANGES ).map(
				async ( range ) => {
					const response = ( await apiFetch( {
						path: addQueryArgs( '/wc/store/v1/products', {
							per_page: 1,
							_fields: 'id',
							...( range.min
								? { min_price: range.min * unit }
								: {} ),
							...( range.max
								? { max_price: range.max * unit }
								: {} ),
						} ),
						parse: false,
					} ) ) as Response;
					return [
						getPriceRangeValue( range ),
						parseInt(
							response.headers.get( 'X-WP-Total' ) || '0',
							10
						),
					] as const;
				}
			)
		)
			.then( ( entries ) => {
				if ( current ) {
					setCounts( Object.fromEntries( entries ) );
				}
			} )
			.catch( () => {} );
		return () => {
			current = false;
		};
	}, [ isRangeStyle, priceRanges, showCounts ] );

	const items = useMemo(
		() =>
			getPriceRanges( priceRanges, MAX_PRICE_RANGES ).map(
				( range, index ) => {
					const label = getPriceRangeLabel( range );
					const value = getPriceRangeValue( range );
					return {
						id: `price-${ value.replace( '|', '-' ) }`,
						label,
						ariaLabel: label,
						value,
						selected: index === 0,
						type: 'price',
						...( showCounts && value in counts
							? { count: counts[ value ] }
							: {} ),
					};
				}
			),
		[ priceRanges, showCounts, counts ]
	);

	return (
		<div { ...blockProps }>
			<Inspector
				{ ...props }
				isRangeStyle={ isRangeStyle }
				catalogMin={ priceData.min }
				catalogMax={ priceData.max }
			/>
			<InitialDisabled>
				<BlockContextProvider
					value={ {
						'woocommerce/rangeInput': {
							...priceData,
							isLoading,
						},
						'woocommerce/selectableItems': {
							items,
							selectionMode: 'single' as const,
							storeNamespace: 'woocommerce/product-filters',
							isLoading,
						} satisfies SelectableItemsContext< FilterItemFields >,
					} }
				>
					<InnerBlocks
						allowedBlocks={ getAllowedBlocks() }
						template={ [
							[
								'core/heading',
								{
									level: 3,
									content: __( 'Price', 'woocommerce' ),
									style: {
										spacing: {
											margin: {
												bottom: '0.625rem',
												top: '0',
											},
										},
									},
								},
							],
							[ 'woocommerce/product-filter-price-slider', {} ],
						] }
					/>
				</BlockContextProvider>
			</InitialDisabled>
		</div>
	);
};

export default Edit;
