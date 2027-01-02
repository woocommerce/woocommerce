/**
 * External dependencies
 */
import {
	BlockContextProvider,
	useBlockProps,
	InnerBlocks,
} from '@wordpress/block-editor';
import { useCollectionData } from '@woocommerce/base-context/hooks';
import { __ } from '@wordpress/i18n';
import { useEffect, useMemo, useState } from '@wordpress/element';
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
} from './utils';
import { InitialDisabled } from '../../components/initial-disabled';
import { Inspector, SLIDER_DISPLAY_STYLE } from './inspector';
import type { EditProps } from './types';
import type { FilterItemFields } from '../../types';

const Edit = ( props: EditProps ) => {
	const blockProps = useBlockProps();
	const { displayStyle, priceRanges, showCounts } = props.attributes;
	const [ counts, setCounts ] = useState< Record< string, number > >( {} );

	const { data, isLoading } = useCollectionData( {
		queryPrices: true,
		queryState: {},
		isEditor: true,
	} );
	const priceData = getPriceFilterData( data );

	// Count the products in each range, to show in the editor preview.
	useEffect( () => {
		// The slider shows no counts, so it needs no requests.
		if (
			! showCounts ||
			! displayStyle ||
			displayStyle === SLIDER_DISPLAY_STYLE
		) {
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
	}, [ displayStyle, priceRanges, showCounts ] );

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
