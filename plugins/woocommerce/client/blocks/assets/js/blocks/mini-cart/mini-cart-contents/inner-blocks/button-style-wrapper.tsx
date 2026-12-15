/**
 * External dependencies
 */
import { useInstanceId } from '@wordpress/compose';
import {
	useBlockEditContext,
	getTypographyClassesAndStyles,
} from '@wordpress/block-editor';
import { store as blocksStore, registerBlockStyle } from '@wordpress/blocks';
import { useSelect } from '@wordpress/data';
import { useEffect } from '@wordpress/element';
import { applyFilters } from '@wordpress/hooks';
import clsx from 'clsx';
import type { ComponentType, ReactNode } from 'react';

type StyleWrapperProps = {
	name: string;
	clientId: string;
	attributes: { className: string };
	wrapperProps?: { className?: string };
	children: ReactNode;
};

// Reuse Core's editor block-support filters to generate the variation class and theme CSS together.
const CoreButtonStyleWrapper = applyFilters(
	'editor.BlockListBlock',
	( { attributes, wrapperProps, children }: StyleWrapperProps ) => (
		<div
			className={ clsx(
				'wp-block-button',
				attributes.className,
				wrapperProps?.className
			) }
			style={ { display: 'contents' } }
		>
			{ children }
		</div>
	)
) as ComponentType< StyleWrapperProps >;

export const getButtonStyleClassName = (
	className = '',
	defaultStyle = ''
): string =>
	className
		.split( /\s+/ )
		.filter( ( name ) => name.startsWith( 'is-style-' ) )
		.join( ' ' ) || defaultStyle;

export const getButtonWrapperClassName = (
	className: string,
	buttonStyleClassName: string,
	attributes: Record< string, unknown >
): string => {
	const supportClasses = new Set(
		clsx(
			buttonStyleClassName,
			getTypographyClassesAndStyles( attributes, {} ).className
		).split( /\s+/ )
	);
	const customClasses = new Set(
		typeof attributes.className === 'string'
			? attributes.className.split( /\s+/ )
			: []
	);

	return className
		.split( /\s+/ )
		.filter(
			( name ) =>
				! supportClasses.has( name ) || customClasses.has( name )
		)
		.join( ' ' );
};

const ButtonStyleWrapper = ( {
	className,
	children,
}: {
	className: string;
	children: ReactNode;
} ) => {
	const instanceId = useInstanceId( ButtonStyleWrapper );
	const { name } = useBlockEditContext();
	const { getBlockStyles } = useSelect( blocksStore );
	const buttonStyles = useSelect(
		( select ) => select( blocksStore ).getBlockStyles( 'core/button' ),
		[]
	);

	useEffect( () => {
		if ( ! name?.startsWith( 'woocommerce/mini-cart-' ) ) {
			return;
		}
		const registeredStyles = getBlockStyles( name );
		for ( const style of buttonStyles ) {
			if (
				! registeredStyles.some(
					( registered ) => registered.name === style.name
				)
			) {
				registerBlockStyle( name, { ...style, isDefault: false } );
			}
		}
	}, [ name, buttonStyles, getBlockStyles ] );

	return (
		<CoreButtonStyleWrapper
			name="core/button"
			clientId={ `mini-cart-button-style-${ instanceId }` }
			attributes={ { className } }
		>
			{ children }
		</CoreButtonStyleWrapper>
	);
};

export default ButtonStyleWrapper;
