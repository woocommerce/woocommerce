/**
 * External dependencies
 */
import { useEffect, useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { fetchSearchResults } from '~/marketplace/utils/functions';

/**
 * Images of four Marketplace themes. Empty until they load, or if they can't.
 */
export const useMarketplaceThumbnails = () => {
	const [ thumbnails, setThumbnails ] = useState< string[] >( [] );

	useEffect( () => {
		const controller = new AbortController();

		fetchSearchResults(
			new URLSearchParams( { category: 'themes' } ),
			controller.signal
		)
			.then( ( { products } ) => {
				if ( controller.signal.aborted ) {
					return;
				}
				setThumbnails(
					products
						.map( ( { image } ) => image )
						.filter( Boolean )
						.slice( 0, 4 )
				);
			} )
			// The images are decorative, so the card works without them.
			.catch( () => {} );

		return () => controller.abort();
	}, [] );

	return thumbnails;
};
