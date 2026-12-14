/**
 * External dependencies
 */
import { useBlockProps } from '@wordpress/block-editor';
import EditableButton from '@woocommerce/editor-components/editable-button';
import { useStyleProps } from '@woocommerce/base-hooks';
import clsx from 'clsx';
import type { JSX } from 'react';

/**
 * Internal dependencies
 */
import { defaultCartButtonLabel } from './constants';
import { getVariant } from '../utils';

export const Edit = ( {
	attributes,
	setAttributes,
}: {
	attributes: {
		cartButtonLabel: string;
	};
	setAttributes: ( attributes: Record< string, unknown > ) => void;
} ): JSX.Element => {
	const blockProps = useBlockProps( {
		className: 'wc-block-mini-cart__footer-cart',
	} );
	const buttonStyleProps = useStyleProps( attributes );
	const isOutline =
		getVariant( blockProps.className, 'outlined' ) === 'outlined';
	const { cartButtonLabel } = attributes;

	return (
		<div { ...blockProps } style={ undefined }>
			<EditableButton
				variant={ getVariant( blockProps.className, 'outlined' ) }
				className={ clsx(
					'wc-block-mini-cart__footer-cart',
					buttonStyleProps.className,
					{ 'is-style-outline': isOutline }
				) }
				value={ cartButtonLabel }
				placeholder={ defaultCartButtonLabel }
				onChange={ ( content ) => {
					setAttributes( {
						cartButtonLabel: content,
					} );
				} }
				style={ buttonStyleProps.style }
			/>
		</div>
	);
};

export const Save = (): JSX.Element => {
	return <div { ...useBlockProps.save() }></div>;
};
