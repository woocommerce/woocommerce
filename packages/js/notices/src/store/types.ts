/**
 * External dependencies
 */
import type { ActionCreatorsOf } from '@wordpress/data';
import type { store as coreNoticesStore } from '@wordpress/notices';

/**
 * Internal dependencies
 */
import type { createNotice } from './actions';

type CoreNoticeActions = ActionCreatorsOf< typeof coreNoticesStore >;
type CoreNoticeOptions = NonNullable<
	Parameters< CoreNoticeActions[ 'createNotice' ] >[ 2 ]
>;

export type NoticeAction = NonNullable<
	CoreNoticeOptions[ 'actions' ]
>[ number ];

export type Notices = Array< ReturnType< typeof createNotice >[ 'notice' ] >;

export type State = {
	[ context: string ]: Notices;
};
