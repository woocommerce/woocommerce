/**
 * External dependencies
 */
import { InspectorControls } from '@wordpress/block-editor';
import { __, sprintf } from '@wordpress/i18n';
import { closeSmall, moreVertical, plus } from '@wordpress/icons';
import { getCurrency } from '@woocommerce/price-format';
import {
	DisplayStyleSwitcher,
	resetDisplayStyleBlock,
} from '@woocommerce/editor-components/display-style-switcher';
import {
	BaseControl,
	Button,
	DropdownMenu,
	FlexBlock,
	ToggleControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis, @wordpress/use-recommended-components -- @wordpress/ui is not bundled for blocks.
	__experimentalHStack as HStack,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalItem as Item,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalItemGroup as ItemGroup,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis, @wordpress/use-recommended-components -- @wordpress/ui is not bundled for blocks.
	__experimentalText as Text,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis, @wordpress/use-recommended-components -- @wordpress/ui is not bundled for blocks.
	__experimentalVStack as VStack,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalNumberControl as NumberControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalInputControlPrefixWrapper as InputControlPrefixWrapper,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalInputControlSuffixWrapper as InputControlSuffixWrapper,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToolsPanel as ToolsPanel,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToolsPanelItem as ToolsPanelItem,
} from '@wordpress/components';

/**
 * Internal dependencies
 */
import type { EditProps } from './types';
import {
	formatWholePrice,
	getPriceRanges,
	nextSplitPoint,
	suggestSplitPoints,
} from './utils';
import './editor.scss';

export const SLIDER_DISPLAY_STYLE = 'woocommerce/product-filter-price-slider';
const DISPLAY_STYLE_CONTEXT_KEYS = [
	'woocommerce/rangeInput',
	'woocommerce/selectableItems',
];

type InspectorProps = EditProps & {
	catalogMin: number;
	catalogMax: number;
};

/**
 * Keep whole, positive, unique split points in ascending order.
 */
function cleanSplitPoints( points: number[] ): number[] {
	const ranges = getPriceRanges( points );
	return ranges.slice( 0, -1 ).map( ( range ) => range.max );
}

const PriceRangesControl = ( {
	priceRanges,
	onChange,
	onSuggest,
}: {
	priceRanges: number[];
	onChange: ( points: number[] ) => void;
	onSuggest: () => void;
} ) => {
	const lastPoint = cleanSplitPoints( priceRanges ).at( -1 ) ?? 0;
	const { prefix, suffix } = getCurrency();

	const addRange = () =>
		onChange( [
			...cleanSplitPoints( priceRanges ),
			nextSplitPoint( lastPoint ),
		] );

	return (
		<VStack spacing={ 3 } className="wc-block-product-filter-price__ranges">
			<HStack>
				<BaseControl.VisualLabel>
					{ __( 'Price ranges', 'woocommerce' ) }
				</BaseControl.VisualLabel>
				<HStack spacing={ 1 } expanded={ false }>
					<Button
						icon={ plus }
						size="small"
						label={ __( 'Add range', 'woocommerce' ) }
						onClick={ addRange }
					/>
					<DropdownMenu
						icon={ moreVertical }
						label={ __( 'Price range options', 'woocommerce' ) }
						toggleProps={ { size: 'small' } }
						controls={ [
							{
								title: __(
									'Suggest from catalog',
									'woocommerce'
								),
								onClick: onSuggest,
							},
						] }
					/>
				</HStack>
			</HStack>
			<ItemGroup isBordered isSeparated size="small">
				{ priceRanges.map( ( point, index ) => (
					<Item key={ index }>
						<HStack spacing={ 2 }>
							<FlexBlock>
								<Text className="wc-block-product-filter-price__range-start">
									{ index === 0
										? __( 'Up to', 'woocommerce' )
										: sprintf(
												/* translators: %s is the formatted price where the range starts. */
												__( '%s to', 'woocommerce' ),
												formatWholePrice(
													priceRanges[ index - 1 ]
												)
											) }
								</Text>
							</FlexBlock>
							<NumberControl
								className="wc-block-product-filter-price__range-input"
								size="compact"
								hideLabelFromVision
								label={ sprintf(
									/* translators: %d is the range number. */
									__( 'Range %d ends at', 'woocommerce' ),
									index + 1
								) }
								value={ point }
								min={ 1 }
								step={ 1 }
								spinControls="none"
								prefix={
									prefix ? (
										<InputControlPrefixWrapper>
											{ prefix.trim() }
										</InputControlPrefixWrapper>
									) : undefined
								}
								suffix={
									suffix ? (
										<InputControlSuffixWrapper>
											{ suffix.trim() }
										</InputControlSuffixWrapper>
									) : undefined
								}
								onChange={ ( value: string | undefined ) => {
									const next = [ ...priceRanges ];
									next[ index ] = Number( value );
									onChange( next );
								} }
								onBlur={ () =>
									onChange( cleanSplitPoints( priceRanges ) )
								}
							/>
							<Button
								icon={ closeSmall }
								size="small"
								label={ sprintf(
									/* translators: %s is the formatted price where two ranges meet. */
									__(
										'Remove the split at %s',
										'woocommerce'
									),
									formatWholePrice( point )
								) }
								disabled={ priceRanges.length < 2 }
								onClick={ () =>
									onChange(
										priceRanges.filter(
											( _, i ) => i !== index
										)
									)
								}
							/>
						</HStack>
					</Item>
				) ) }
				{ lastPoint > 0 && (
					<Item>
						<Text className="wc-block-product-filter-price__range-start">
							{ sprintf(
								/* translators: %s is the formatted price where the last range starts. */
								__( 'From %s', 'woocommerce' ),
								formatWholePrice( lastPoint )
							) }
						</Text>
					</Item>
				) }
			</ItemGroup>
			<Text variant="muted" size={ 12 }>
				{ __(
					'Each price is where one range ends and the next starts. Ranges with no products are hidden.',
					'woocommerce'
				) }
			</Text>
		</VStack>
	);
};

export const Inspector = ( {
	attributes,
	setAttributes,
	clientId,
	catalogMin,
	catalogMax,
}: InspectorProps ) => {
	const { displayStyle, priceRanges, showCounts } = attributes;
	const currentStyle = displayStyle || SLIDER_DISPLAY_STYLE;
	const isRangeStyle = currentStyle !== SLIDER_DISPLAY_STYLE;
	const suggest = () => suggestSplitPoints( catalogMin, catalogMax );

	const resetDisplayStyle = () => {
		setAttributes( { displayStyle: undefined } );
		resetDisplayStyleBlock(
			clientId,
			SLIDER_DISPLAY_STYLE,
			undefined,
			DISPLAY_STYLE_CONTEXT_KEYS
		);
	};

	return (
		<InspectorControls>
			<ToolsPanel
				label={ __( 'Display Settings', 'woocommerce' ) }
				resetAll={ () => {
					setAttributes( {
						priceRanges: undefined,
						showCounts: undefined,
					} );
					resetDisplayStyle();
				} }
			>
				<ToolsPanelItem
					label={ __( 'Display Style', 'woocommerce' ) }
					hasValue={ () => isRangeStyle }
					isShownByDefault={ true }
					onDeselect={ resetDisplayStyle }
				>
					<DisplayStyleSwitcher
						clientId={ clientId }
						currentStyle={ currentStyle }
						contextKey={ DISPLAY_STYLE_CONTEXT_KEYS }
						onChange={ ( value ) =>
							setAttributes( {
								displayStyle: value,
								...( value !== SLIDER_DISPLAY_STYLE &&
									! priceRanges?.length && {
										priceRanges: suggest(),
									} ),
							} )
						}
					/>
				</ToolsPanelItem>
				{ isRangeStyle && (
					<ToolsPanelItem
						label={ __( 'Price ranges', 'woocommerce' ) }
						hasValue={ () => true }
						isShownByDefault={ true }
						onDeselect={ () =>
							setAttributes( { priceRanges: suggest() } )
						}
					>
						<PriceRangesControl
							priceRanges={ priceRanges ?? [] }
							onChange={ ( points ) =>
								setAttributes( { priceRanges: points } )
							}
							onSuggest={ () =>
								setAttributes( { priceRanges: suggest() } )
							}
						/>
					</ToolsPanelItem>
				) }
				{ isRangeStyle && (
					<ToolsPanelItem
						label={ __( 'Product counts', 'woocommerce' ) }
						hasValue={ () => !! showCounts }
						isShownByDefault={ true }
						onDeselect={ () =>
							setAttributes( { showCounts: undefined } )
						}
					>
						<ToggleControl
							label={ __( 'Product counts', 'woocommerce' ) }
							checked={ !! showCounts }
							onChange={ ( value: boolean ) =>
								setAttributes( { showCounts: value } )
							}
						/>
					</ToolsPanelItem>
				) }
			</ToolsPanel>
		</InspectorControls>
	);
};
