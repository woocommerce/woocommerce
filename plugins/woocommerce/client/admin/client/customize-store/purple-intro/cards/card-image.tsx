/**
 * External dependencies
 */
import { useState } from '@wordpress/element';

type CardImageProps = {
	src: string;
	alt?: string;
};

/**
 * An image that disappears if it can't load, leaving the card's plain background.
 */
export const CardImage = ( { src, alt = '' }: CardImageProps ) => {
	const [ hasFailed, setHasFailed ] = useState( false );

	if ( hasFailed ) {
		return null;
	}

	return (
		<img src={ src } alt={ alt } onError={ () => setHasFailed( true ) } />
	);
};
