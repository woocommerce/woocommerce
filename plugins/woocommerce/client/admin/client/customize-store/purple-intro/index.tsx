/**
 * External dependencies
 */
import { useEffect } from '@wordpress/element';
import { recordEvent } from '@woocommerce/tracks';

/**
 * Internal dependencies
 */
import { CurrentThemeCard } from './cards/current-theme-card';
import { MarketplaceCard } from './cards/marketplace-card';
import { PurpleCard } from './cards/purple-card';
import { TaskPage } from './task-page';
import './style.scss';

const PurpleIntro = () => {
	useEffect( () => {
		recordEvent( 'customize_your_store_intro_purple_view' );
	}, [] );

	return (
		<TaskPage>
			<PurpleCard />
			<MarketplaceCard />
			<CurrentThemeCard />
		</TaskPage>
	);
};

export default PurpleIntro;
