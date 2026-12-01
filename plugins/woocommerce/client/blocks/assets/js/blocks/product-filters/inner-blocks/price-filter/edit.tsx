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
import { useMemo } from '@wordpress/element';
import type { SelectableItemsContext } from '@woocommerce/types';

/**
 * Internal dependencies
 */
import { getAllowedBlocks } from '../../utils/get-allowed-blocks';
import {
	getPriceFilterData,
	getPriceRanges,
	getPriceRangeLabel,
} from './utils';
import { InitialDisabled } from '../../components/initial-disabled';
import { Inspector } from './inspector';
import type { EditProps } from './types';
import type { FilterItemFields } from '../../types';

const Edit = ( props: EditProps ) => {
	const blockProps = useBlockProps();
	const { priceRanges } = props.attributes;

	const { data, isLoading } = useCollectionData( {
		queryPrices: true,
		queryState: {},
		isEditor: true,
	} );
	const priceData = getPriceFilterData( data );

	const items = useMemo(
		() =>
			getPriceRanges( priceRanges ).map( ( range, index ) => {
				const label = getPriceRangeLabel( range );
				const value = `${ range.min || '' }|${ range.max || '' }`;
				return {
					id: `price-${ value.replace( '|', '-' ) }`,
					label,
					ariaLabel: label,
					value,
					selected: index === 0,
					type: 'price',
				};
			} ),
		[ priceRanges ]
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
