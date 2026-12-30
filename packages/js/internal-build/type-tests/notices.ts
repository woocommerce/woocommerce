/**
 * External dependencies
 */
import { dispatch, select, useDispatch, useRegistry } from '@wordpress/data';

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

export function useNoticeDispatchTypes() {
	const registry = useRegistry();
	const dispatchStore = useDispatch();
	const registryNotices = registry.dispatch( 'core/notices' );
	const hookNotices = dispatchStore( 'core/notices' );

	void registryNotices.removeNotice( 'cart-error', context );
	void hookNotices.removeNotice( 'cart-error', context );

	// @ts-expect-error Registry dispatch must reject numeric notice IDs.
	void registryNotices.removeNotice( 123, context );
	// @ts-expect-error useDispatch() must also reject numeric notice IDs.
	void hookNotices.removeNotice( 123, context );
}

export type NoticesTypeTest = Expect< Equal< typeof noticeIds, string[] > >;
