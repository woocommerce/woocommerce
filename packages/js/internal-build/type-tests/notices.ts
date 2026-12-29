/**
 * External dependencies
 */
import { dispatch, select } from '@wordpress/data';

/**
 * Internal dependencies
 */
import type { Equal, Expect } from './assertions';

// The block notice helpers look up notices by context and remove them by ID.
const context = 'wc/cart';
export const noticeIds = select( 'core/notices' )
	.getNotices( context )
	.map( ( notice ) => notice.id );
const { removeNotice } = dispatch( 'core/notices' );
void removeNotice( 'cart-error', context );

// @ts-expect-error Notice IDs are strings.
void removeNotice( 123, context );

export type NoticesTypeTest = Expect< Equal< typeof noticeIds, string[] > >;
