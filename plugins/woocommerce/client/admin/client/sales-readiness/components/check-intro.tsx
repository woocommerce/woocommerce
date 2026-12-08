/**
 * External dependencies
 */
/* eslint-disable @wordpress/use-recommended-components -- The design asks for these @wordpress/ui components; this chunk bundles the package. */
import { Card, Text } from '@wordpress/ui';
/* eslint-enable @wordpress/use-recommended-components */
import { Icon, globe, search, tag } from '@wordpress/icons';
import { Path, SVG } from '@wordpress/primitives';
import { __ } from '@wordpress/i18n';

// The cart icon from @wordpress/icons 11.8; the version bundled here (11.0) has none.
const cart = (
	<SVG xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24">
		<Path d="M8.5 17c-.8 0-1.5.7-1.5 1.5S7.7 20 8.5 20s1.5-.7 1.5-1.5S9.3 17 8.5 17Zm7 0c-.8 0-1.5.7-1.5 1.5s.7 1.5 1.5 1.5 1.5-.7 1.5-1.5-.7-1.5-1.5-1.5Zm-6-3.8h5.1c1.2 0 2.2-.7 2.6-1.8l1.3-3.5c.3-.8-.3-1.7-1.2-1.7h-10l-.8-2h-3v1.5h2l2.7 6.7-.6 1.3c-.6 1.2.3 2.5 1.6 2.5h8.4v-1.5H9.2c-.2 0-.3-.2-.2-.4l.6-1.1ZM7.9 7.8h9L15.7 11c-.2.5-.6.8-1.2.8H9.4l-1.6-4Z" />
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
