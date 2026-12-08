/**
 * External dependencies
 */
import { useState } from '@wordpress/element';

type CardImageProps = {
	src: string;
	alt?: string;
	onError?: () => void;
};

/**
 * An image that disappears if it can't load, leaving the background behind it.
 */
export const CardImage = ( { src, alt = '', onError }: CardImageProps ) => {
	const [ hasFailed, setHasFailed ] = useState( false );

	if ( hasFailed ) {
		return null;
	}

	return (
		<img
			src={ src }
			alt={ alt }
			onError={ () => {
				setHasFailed( true );
				onError?.();
			} }
		/>
	);
};
