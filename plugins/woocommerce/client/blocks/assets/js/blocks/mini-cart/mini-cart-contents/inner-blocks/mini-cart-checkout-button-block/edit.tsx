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
import { defaultCheckoutButtonLabel } from './constants';
import { getVariant } from '../utils';

export const Edit = ( {
	attributes,
	setAttributes,
}: {
	attributes: {
		checkoutButtonLabel: string;
	};
	setAttributes: ( attributes: Record< string, unknown > ) => void;
} ): JSX.Element => {
	const blockProps = useBlockProps( {
		className: 'wc-block-mini-cart__footer-checkout',
	} );
	const buttonStyleProps = useStyleProps( attributes );
	const isOutline =
		getVariant( blockProps.className, 'contained' ) === 'outlined';
	const { checkoutButtonLabel } = attributes;

	return (
		<div { ...blockProps } style={ undefined }>
			<EditableButton
				variant={ getVariant( blockProps.className, 'contained' ) }
				className={ clsx(
					'wc-block-mini-cart__footer-checkout',
					buttonStyleProps.className,
					{ 'is-style-outline': isOutline }
				) }
				value={ checkoutButtonLabel }
				placeholder={ defaultCheckoutButtonLabel }
				onChange={ ( content ) => {
					setAttributes( {
						checkoutButtonLabel: content,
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
