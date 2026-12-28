/**
 * External dependencies
 */
import { InspectorControls } from '@wordpress/block-editor';
import { __, sprintf } from '@wordpress/i18n';
import { closeSmall, moreVertical, plus } from '@wordpress/icons';
import { useEffect, useRef, useState } from '@wordpress/element';
import { getCurrency } from '@woocommerce/price-format';
import {
	DisplayStyleSwitcher,
	resetDisplayStyleBlock,
} from '@woocommerce/editor-components/display-style-switcher';
import {
	Button,
	DropdownMenu,
	ToggleControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis, @wordpress/use-recommended-components -- @wordpress/ui is not bundled for blocks.
	__experimentalHStack as HStack,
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
	isPricePoint,
	MAX_PRICE_RANGES,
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
 * Clean up the range ends: keep whole prices above 0, drop repeats, and sort
 * them from low to high.
 */
function cleanSplitPoints( points: number[] ): number[] {
	const ranges = getPriceRanges( points );
	return ranges.slice( 0, -1 ).map( ( range ) => range.max );
}

export const PriceRangesControl = ( {
	priceRanges: savedRanges,
	onChange,
	onSuggest,
}: {
	priceRanges: number[];
	onChange: ( points: number[] ) => void;
	onSuggest: () => void;
} ) => {
	// Skip saved entries that aren't prices, so hand-edited markup can't break the sidebar.
	const priceRanges = savedRanges.filter( ( point ) =>
		isPricePoint( point )
	);
	const points = cleanSplitPoints( priceRanges );
	const lastPoint = points.at( -1 ) ?? 0;
	// N range ends make N + 1 ranges.
	const isFull = points.length + 1 >= MAX_PRICE_RANGES;
	const { prefix, suffix } = getCurrency();
	// How many times each price box was reset, so a box left with a price below 1 shows the saved price again.
	const [ resetCounts, setResetCounts ] = useState< number[] >( [] );
	// After a change, focus goes back to the price that had it: the typed one after Enter or an arrow key, or the one the merchant clicked.
	const inputs = useRef< ( HTMLInputElement | null )[] >( [] );
	const refocusIndex = useRef< number | null >( null );
	useEffect( () => {
		if ( refocusIndex.current !== null ) {
			inputs.current[ refocusIndex.current ]?.focus();
			refocusIndex.current = null;
		}
	} );

	const addRange = () =>
		onChange( [ ...points, nextSplitPoint( lastPoint ) ] );

	return (
		<VStack spacing={ 3 } className="wc-block-product-filter-price__ranges">
			<HStack>
				<Text weight={ 500 }>
					{ __( 'Price ranges', 'woocommerce' ) }
				</Text>
				<HStack spacing={ 1 } expanded={ false }>
					<Button
						icon={ plus }
						size="small"
						label={
							isFull
								? sprintf(
										/* translators: %d is the most price ranges a filter can have. */
										__(
											'You can add up to %d ranges',
											'woocommerce'
										),
										MAX_PRICE_RANGES
									)
								: __( 'Add range', 'woocommerce' )
						}
						disabled={ isFull }
						accessibleWhenDisabled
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
			<VStack spacing={ 2 }>
				{ priceRanges.map( ( point, index ) => (
					<HStack
						key={ index }
						spacing={ 2 }
						className="wc-block-product-filter-price__range-row"
					>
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
						<NumberControl
							// A new price draws a new box, so a box never keeps a number typed before the ranges were sorted again.
							key={ `${ resetCounts[ index ] ?? 0 }-${ point }` }
							ref={ ( input: HTMLInputElement | null ) => {
								inputs.current[ index ] = input;
							} }
							className="wc-block-product-filter-price__range-input"
							__next40pxDefaultSize
							hideLabelFromVision
							label={ sprintf(
								/* translators: %d is the range number. */
								__( 'Range %d ends at', 'woocommerce' ),
								index + 1
							) }
							value={ point }
							step={ 1 }
							spinControls="none"
							// Dragging would change the price on every step and sort the boxes under the pointer.
							isDragEnabled={ false }
							isPressEnterToChange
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
							// Runs when the merchant leaves the box, presses Enter or uses the arrow keys.
							onChange={ (
								value: string | undefined,
								{
									event,
								}: {
									event?: {
										type: string;
										relatedTarget?: EventTarget | null;
									};
								} = {}
							) => {
								if ( ! ( Number( value ) >= 1 ) ) {
									const next = [ ...resetCounts ];
									next[ index ] = ( next[ index ] ?? 0 ) + 1;
									setResetCounts( next );
									refocusIndex.current =
										event?.type === 'keydown'
											? index
											: null;
									return;
								}
								const next = [ ...priceRanges ];
								next[ index ] = Number( value );
								const sorted = cleanSplitPoints( next );
								const focusedPrice =
									event?.type === 'keydown'
										? Math.trunc( Number( value ) )
										: priceRanges[
												inputs.current.indexOf(
													event?.relatedTarget as HTMLInputElement
												)
											];
								refocusIndex.current =
									sorted.indexOf( focusedPrice );
								onChange( sorted );
							} }
						/>
						<Button
							icon={ closeSmall }
							size="small"
							label={ sprintf(
								/* translators: %s is the formatted price where the range ends. */
								__(
									'Remove the range that ends at %s',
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
				) ) }
				{ lastPoint > 0 && (
					<HStack className="wc-block-product-filter-price__range-row">
						<Text className="wc-block-product-filter-price__range-start">
							{ sprintf(
								/* translators: %s is the formatted price where the last range starts. */
								__( 'From %s', 'woocommerce' ),
								formatWholePrice( lastPoint )
							) }
						</Text>
					</HStack>
				) }
			</VStack>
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
					<>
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
						<ToolsPanelItem
							label={ __( 'Show product counts', 'woocommerce' ) }
							hasValue={ () => !! showCounts }
							isShownByDefault={ true }
							onDeselect={ () =>
								setAttributes( { showCounts: undefined } )
							}
						>
							<ToggleControl
								label={ __(
									'Show product counts',
									'woocommerce'
								) }
								checked={ !! showCounts }
								onChange={ ( value: boolean ) =>
									setAttributes( { showCounts: value } )
								}
							/>
						</ToolsPanelItem>
					</>
				) }
			</ToolsPanel>
		</InspectorControls>
	);
};
