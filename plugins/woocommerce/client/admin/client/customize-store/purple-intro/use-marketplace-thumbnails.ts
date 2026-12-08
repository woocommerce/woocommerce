/**
 * External dependencies
 */
import { useEffect, useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { fetchSearchResults } from '~/marketplace/utils/functions';

/**
 * The Marketplace themes shown in the card, picked by product.
 */
const THEME_SLUGS = [ 'organic-goodness', 'heim', 'luminate', 'astra-pro' ];

/**
 * Searches the Marketplace for one theme and returns its image, if it has one.
 */
const fetchThemeImage = async ( slug: string, signal: AbortSignal ) => {
	const { products } = await fetchSearchResults(
		new URLSearchParams( {
			category: 'themes',
			term: slug.replace( /-/g, ' ' ),
		} ),
		signal
	);
	return products.find( ( product ) => product.slug === slug )?.image;
};

/**
 * Images of the picked Marketplace themes, in order. A theme's slot stays
 * empty until its image loads, or if it can't be found.
 */
export const useMarketplaceThumbnails = () => {
	const [ thumbnails, setThumbnails ] = useState<
		Array< string | undefined >
	>( [] );

	useEffect( () => {
		const controller = new AbortController();

		void Promise.allSettled(
			THEME_SLUGS.map( ( slug ) =>
				fetchThemeImage( slug, controller.signal )
			)
		).then( ( results ) => {
			if ( controller.signal.aborted ) {
				return;
			}
			// The images are decorative, so a failed search just leaves a gray tile.
			setThumbnails(
				results.map( ( result ) =>
					result.status === 'fulfilled'
						? result.value || undefined
						: undefined
				)
			);
		} );

		return () => controller.abort();
	}, [] );

	return thumbnails;
};
