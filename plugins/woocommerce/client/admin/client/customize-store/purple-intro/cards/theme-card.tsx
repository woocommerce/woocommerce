/**
 * External dependencies
 */
import type { ComponentProps, ReactNode } from 'react';
// eslint-disable-next-line @wordpress/use-recommended-components -- The design asks for the @wordpress/ui button.
import { Button, Card } from '@wordpress/ui';
import clsx from 'clsx';

type ThemeCardProps = {
	media: ReactNode;
	className?: string;
	children: ReactNode;
};

export const ThemeCard = ( { media, className, children }: ThemeCardProps ) => (
	<Card.Root className={ clsx( 'woocommerce-purple-intro-card', className ) }>
		<Card.Content className="woocommerce-purple-intro-card__content">
			<div className="woocommerce-purple-intro-card__media">
				{ media }
			</div>
			<div className="woocommerce-purple-intro-card__body">
				{ children }
			</div>
		</Card.Content>
	</Card.Root>
);

type LinkButtonProps = Pick<
	ComponentProps< typeof Button >,
	'variant' | 'tone' | 'disabled' | 'onClick' | 'children'
> & { href: string };

export const LinkButton = ( {
	href,
	disabled,
	onClick,
	...props
}: LinkButtonProps ) => {
	// A link can't be disabled, so show a disabled button instead.
	if ( disabled ) {
		return <Button { ...props } disabled />;
	}

	return (
		<Button
			{ ...props }
			className="woocommerce-purple-intro-link-button"
			nativeButton={ false }
			role="link"
			onClick={ onClick }
			// eslint-disable-next-line jsx-a11y/anchor-has-content -- Button renders its children into the link.
			render={ <a href={ href } /> }
		/>
	);
};
