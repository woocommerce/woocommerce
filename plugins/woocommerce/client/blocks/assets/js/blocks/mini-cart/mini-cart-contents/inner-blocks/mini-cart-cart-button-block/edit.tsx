/**
 * External dependencies
 */
import { RichText, useBlockProps } from '@wordpress/block-editor';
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
		className: 'wp-block-button wc-block-mini-cart__footer-cart',
	} );
	const buttonStyleProps = useStyleProps( attributes );
	const isOutline =
		getVariant( blockProps.className, 'outlined' ) === 'outlined';
	const { cartButtonLabel } = attributes;

	return (
		<div
			{ ...blockProps }
			className={ clsx( blockProps.className, {
				'is-style-outline': isOutline,
			} ) }
			style={ undefined }
		>
			<RichText
				tagName="a"
				className={ clsx(
					'wc-block-components-button wp-block-button__link wp-element-button wc-block-mini-cart__footer-cart',
					buttonStyleProps.className
				) }
				value={ cartButtonLabel }
				placeholder={ defaultCartButtonLabel }
				onChange={ ( content ) => {
					setAttributes( {
						cartButtonLabel: content,
					} );
				} }
				style={ buttonStyleProps.style }
				multiline={ false }
				allowedFormats={ [] }
			/>
		</div>
	);
};

export const Save = (): JSX.Element => {
	return <div { ...useBlockProps.save() }></div>;
};
