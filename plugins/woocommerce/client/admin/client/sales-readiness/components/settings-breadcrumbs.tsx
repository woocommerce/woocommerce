/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import { Link, Stack, Text } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import { safeHref } from '../safe-href';
import type { ViewLink } from '../types';
import './settings-breadcrumbs.scss';

/**
 * The trail back to AI tools, as the admin-ui Breadcrumbs draws it. Breadcrumbs itself links
 * through the admin router, which settings pages don't have.
 */
export const SettingsBreadcrumbs = ( {
	parent,
	title,
}: {
	parent: ViewLink;
	title: string;
} ) => (
	<nav aria-label={ __( 'Breadcrumbs', 'woocommerce' ) }>
		<Stack
			render={ <ul /> }
			direction="row"
			align="center"
			className="wc-ai-shopping-breadcrumbs"
		>
			<li>
				<Text
					variant="body-lg"
					render={
						<Link tone="neutral" href={ safeHref( parent.href ) } />
					}
				>
					{ parent.text }
				</Text>
				<Text
					variant="body-lg"
					aria-hidden="true"
					className="wc-ai-shopping-breadcrumbs__separator"
				>
					/
				</Text>
			</li>
			<li>
				<Text variant="heading-lg" render={ <h1 /> }>
					{ title }
				</Text>
			</li>
		</Stack>
	</nav>
);
