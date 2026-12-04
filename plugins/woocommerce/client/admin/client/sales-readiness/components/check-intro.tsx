/**
 * External dependencies
 */
/* eslint-disable @wordpress/use-recommended-components -- The design asks for these @wordpress/ui components; this chunk bundles the package. */
import { Card, Text } from '@wordpress/ui';
/* eslint-enable @wordpress/use-recommended-components */
import { Icon, globe, search, tag } from '@wordpress/icons';
import { Path, SVG } from '@wordpress/primitives';
import { __ } from '@wordpress/i18n';

// @wordpress/icons has no cart.
const cart = (
	<SVG xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24">
		<Path d="M4 4.75h1.6l2 9.5h9.65l1.6-7H7.6l-.3-1.5h13.4l-2.3 10H6.4l-2-9.5H4v-1.5ZM9 20.5a1.25 1.25 0 1 0 0-2.5 1.25 1.25 0 0 0 0 2.5Zm7.5 0a1.25 1.25 0 1 0 0-2.5 1.25 1.25 0 0 0 0 2.5Z" />
	</SVG>
);

/**
 * Before the first results: the four questions the check answers.
 */
export const CheckIntro = () => {
	const items = [
		{
			icon: globe,
			title: __( 'Store access', 'woocommerce' ),
			text: __(
				'Can AI assistants open your pages and send shoppers to your checkout?',
				'woocommerce'
			),
		},
		{
			icon: search,
			title: __( 'Search and discovery', 'woocommerce' ),
			text: __(
				'Can AI assistants find all your products?',
				'woocommerce'
			),
		},
		{
			icon: tag,
			title: __( 'Product details', 'woocommerce' ),
			text: __(
				'Can AI assistants read your prices, stock, and images?',
				'woocommerce'
			),
		},
		{
			icon: cart,
			title: __( 'Buying through AI assistants', 'woocommerce' ),
			text: __(
				'Can shoppers learn your shipping and returns terms before they buy?',
				'woocommerce'
			),
		},
	];
	return (
		<Card.Root className="wc-sales-readiness-card">
			<Card.Content>
				<div className="wc-sales-readiness-intro">
					<Text variant="heading-xl" render={ <h2 /> }>
						{ __( 'What the check looks at', 'woocommerce' ) }
					</Text>
					<Text variant="body-lg">
						{ __(
							'When the check ends, you’ll see what to fix first.',
							'woocommerce'
						) }
					</Text>
					<ul className="wc-sales-readiness-intro__items">
						{ items.map( ( item ) => (
							<li key={ item.title }>
								<Icon icon={ item.icon } />
								<Text variant="heading-md" render={ <h3 /> }>
									{ item.title }
								</Text>
								<Text
									variant="body-sm"
									className="wc-sales-readiness__muted"
								>
									{ item.text }
								</Text>
							</li>
						) ) }
					</ul>
				</div>
			</Card.Content>
		</Card.Root>
	);
};
