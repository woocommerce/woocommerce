/**
 * External dependencies
 */
import { useCallback } from '@wordpress/element';
import { dispatch, useSelect } from '@wordpress/data';
import { store as noticesStore } from '@wordpress/notices';
import type {
	NoticeAction,
	NoticeListProps,
} from '@wordpress/components/build-types/notice/types';

type StoreNoticeActions = ReturnType<
	ReturnType< typeof noticesStore.instantiate >[ 'getActions' ]
>;
type StoreNoticeOptions = NonNullable<
	Parameters< StoreNoticeActions[ 'createNotice' ] >[ 2 ]
>;

export type { NoticeAction };
export type Notice = NoticeListProps[ 'notices' ][ number ];

export type ValidationNoticesData = {
	notices: Notice[];
	hasValidationNotice: ( noticeId?: string ) => boolean;
	addValidationNotice: (
		noticeId: string,
		message: string,
		actions?: NoticeAction[]
	) => void;
	removeValidationNotice: ( noticeId: string ) => void;
};

export const useValidationNotices = (): ValidationNoticesData => {
	const context = 'email-validation';
	const notices = useSelect(
		( mapSelect ) => mapSelect( noticesStore ).getNotices( context ),
		[]
	);

	return {
		notices,
		hasValidationNotice: useCallback(
			( noticeId?: string ): boolean => {
				if ( ! noticeId ) {
					return notices?.length > 0;
				}

				return (
					notices.find( ( notice ) => notice.id === noticeId ) !==
					undefined
				);
			},
			[ notices ]
		),
		addValidationNotice: useCallback(
			(
				noticeId: string,
				message: string,
				actions: NoticeAction[] = []
			): void => {
				void dispatch( noticesStore ).createNotice( 'error', message, {
					id: noticeId,
					isDismissible: false,
					// The renderer supplies the click event to stored handlers.
					actions: actions as StoreNoticeOptions[ 'actions' ],
					context,
				} );
			},
			[ context ]
		),
		removeValidationNotice: useCallback(
			( noticeId: string ): void => {
				void dispatch( noticesStore ).removeNotice( noticeId, context );
			},
			[ context ]
		),
	};
};
