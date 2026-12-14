/**
 * External dependencies
 */
import type { ReactElement } from 'react';
import clsx from 'clsx';

/**
 * Match core Button selectors without adding a layout box around flex or grid items.
 */
const withGlobalStyles = ( button: ReactElement, className?: string ) => (
	<div
		className={ clsx( 'wp-block-button', className ) }
		style={ { display: 'contents' } }
	>
		{ button }
	</div>
);

export default withGlobalStyles;
