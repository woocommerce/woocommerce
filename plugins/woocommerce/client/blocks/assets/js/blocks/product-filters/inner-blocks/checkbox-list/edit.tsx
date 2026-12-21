/**
 * External dependencies
 */
import clsx from 'clsx';
import { __ } from '@wordpress/i18n';
import { Disabled } from '@wordpress/components';
import { useMemo } from '@wordpress/element';
import { useInstanceId } from '@wordpress/compose';
import { decodeHtmlEntities } from '@woocommerce/utils';
import { useBlockProps } from '@wordpress/block-editor';

/**
 * Internal dependencies
 */
import './style.scss';
import './editor.scss';
import { EditProps } from './types';
import {
	getVisualAttributeTermStyle,
	isVisualAttributeTermEmpty,
} from '../../../../base/utils/visual-attribute-terms';

const CheckboxListEdit = ( props: EditProps ): JSX.Element => {
	const { context } = props;
	const selectableItems = context?.[ 'woocommerce/selectableItems' ] ?? {};
	const isLoading = selectableItems.isLoading ?? false;
	const isSingle = selectableItems.selectionMode === 'single';
	// Unique per block, so two lists in the editor don't repeat input IDs.
	const inputId = useInstanceId(
		CheckboxListEdit,
		'interactive-checkbox'
	) as string;
	const allInputId = `${ inputId }-all`;
	const items = Array.isArray( selectableItems.items )
		? selectableItems.items
		: [];

	const blockProps = useBlockProps( {
		className: clsx( 'wc-block-product-filter-checkbox-list', {
			'is-loading': isLoading,
		} ),
	} );

	const loadingState = useMemo( () => {
		return [ ...Array( 5 ) ].map( ( x, i ) => (
			<div
				className="wc-block-product-filter-checkbox-list__item"
				key={ i }
				style={ {
					/* stylelint-disable */
					width: Math.floor( Math.random() * 75 ) + '%',
				} }
			>
				&nbsp;
			</div>
		) );
	}, [] );

	const threshold = 15;
	const isLongList = items.length > threshold;

	return (
		<>
			<div { ...blockProps }>
				<Disabled>
					<div className="wc-block-product-filter-checkbox-list__items">
						{ isLoading && loadingState }
						{ ! isLoading && isSingle && (
							<div className="wc-block-product-filter-checkbox-list__item">
								<label
									htmlFor={ allInputId }
									className="wc-block-product-filter-checkbox-list__label"
									aria-label={ __( 'All', 'woocommerce' ) }
								>
									<span className="wc-block-product-filter-checkbox-list__input-wrapper">
										<input
											id={ allInputId }
											name={ inputId }
											type="radio"
											className="wc-block-product-filter-checkbox-list__input"
											defaultChecked={
												! items.some(
													( item ) => item.selected
												)
											}
										/>
									</span>
									<span className="wc-block-product-filter-checkbox-list__text-wrapper">
										<span className="wc-block-product-filter-checkbox-list__text">
											{ __( 'All', 'woocommerce' ) }
										</span>
									</span>
								</label>
							</div>
						) }
						{ ! isLoading &&
							( isLongList
								? items.slice( 0, threshold )
								: items
							).map( ( item, index ) => (
								<div
									key={ index }
									className={ clsx(
										'wc-block-product-filter-checkbox-list__item',
										{
											[ `has-depth-${ item?.depth }` ]:
												item?.depth,
										}
									) }
								>
									<label
										htmlFor={ `${ inputId }-${ index }` }
										className=" wc-block-product-filter-checkbox-list__label"
									>
										<span className="wc-block-product-filter-checkbox-list__input-wrapper">
											<input
												id={ `${ inputId }-${ index }` }
												name={
													isSingle
														? inputId
														: `${ inputId }-${ index }`
												}
												type={
													isSingle
														? 'radio'
														: 'checkbox'
												}
												className="wc-block-product-filter-checkbox-list__input"
												defaultChecked={
													!! item.selected
												}
											/>
										</span>
										<span className="wc-block-product-filter-checkbox-list__text-wrapper">
											{ item.visual !== undefined && (
												<span
													className={ clsx(
														'wc-block-product-filter-checkbox-list__color-swatch',
														{
															'is-empty':
																isVisualAttributeTermEmpty(
																	item.visual
																),
														}
													) }
													style={ getVisualAttributeTermStyle(
														item.visual
													) }
													aria-hidden="true"
												/>
											) }
											<span className="wc-block-product-filter-checkbox-list__text">
												{ typeof item.label === 'string'
													? decodeHtmlEntities(
															item.label
														)
													: item.label }
											</span>
											{ item.count !== undefined && (
												<span className="wc-block-product-filter-checkbox-list__count">
													{ ` (${ item.count })` }
												</span>
											) }
										</span>
									</label>
								</div>
							) ) }
					</div>
					{ ! isLoading && isLongList && (
						<button className="wc-block-product-filter-checkbox-list__show-more">
							{ __( 'Show more…', 'woocommerce' ) }
						</button>
					) }
				</Disabled>
			</div>
		</>
	);
};

export default CheckboxListEdit;
