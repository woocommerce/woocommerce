/**
 * External dependencies
 */
import { ComponentProps } from 'react';
import { ExternalLink, Notice } from '@wordpress/components';
import { usePrevious, useReducedMotion } from '@wordpress/compose';
import { useSelect } from '@wordpress/data';
import { useEffect, useRef } from '@wordpress/element';

/**
 * Internal dependencies
 */
import Alert from '../../assets/images/alert.svg';
import {
	NoticeAction,
	NoticeStatus,
	Notice as NoticeType,
} from '../../contexts/types';
import { noticeStore } from '../../contexts/notice-store';
import { removeNotice } from '../../utils/functions';

type WPNoticeAction = NonNullable<
	ComponentProps< typeof Notice >[ 'actions' ]
>[ number ];

// Notice renders any `url` it gets, even an empty one, as a link, so onClick-only actions must not pass one.
const toNoticeAction = ( {
	label,
	url,
	onClick,
}: NoticeAction ): WPNoticeAction => {
	const common = { label, variant: 'link', className: 'is-link' } as const;

	if ( url ) {
		return { ...common, url };
	}

	return { ...common, onClick: () => onClick?.() };
};

const SUBSCRIPTIONS_TABLE = '.woocommerce-marketplace__my-subscriptions__table';

const opensInNewTab = (
	action: NoticeAction
): action is NoticeAction & { url: string } =>
	!! action.url && !! action.openInNewTab;

export default function Notices() {
	const notices: NoticeType[] = useSelect(
		( select ) => select( noticeStore ).notices(),
		[]
	);
	const containerRef = useRef< HTMLDivElement >( null );
	const previousNotices = usePrevious( notices );
	const isReducedMotion = useReducedMotion();

	// Row actions sit far below the notices, so bring a new notice into view, clear of the sticky marketplace header.
	useEffect( () => {
		if ( ! previousNotices ) {
			return;
		}

		const index = notices.findIndex(
			( notice ) => ! previousNotices.includes( notice )
		);
		const element = containerRef.current?.children[ index ];
		if ( index === -1 || ! ( element instanceof HTMLElement ) ) {
			return;
		}

		// WordPress already pads scrolling for the admin bar, so only the header's own height is added.
		const headerHeight =
			document
				.querySelector( '.woocommerce-marketplace__header-container' )
				?.getBoundingClientRect().height ?? 0;
		element.style.scrollMarginTop = `${ headerHeight + 16 }px`;
		// After a row action, move focus too, or the next Tab jumps back down to the row. Other notices (page load, refresh) leave focus alone.
		if (
			element.ownerDocument.activeElement?.closest( SUBSCRIPTIONS_TABLE )
		) {
			element.tabIndex = -1;
			element.addEventListener(
				'blur',
				() => element.removeAttribute( 'tabindex' ),
				{ once: true }
			);
			element.focus( { preventScroll: true } );
		}
		element.scrollIntoView( {
			block: 'nearest',
			behavior: isReducedMotion ? 'auto' : 'smooth',
		} );
	}, [ notices, previousNotices, isReducedMotion ] );

	const noticeElements = [];
	for ( const notice of notices ) {
		const actions = notice.options?.actions ?? [];
		const newTabActions = actions.filter( opensInNewTab );

		noticeElements.push(
			<Notice
				className="woocommerce-marketplace__my-subscriptions__notice"
				status={ notice.status }
				onRemove={ () => removeNotice( notice.productKey ) }
				key={ notice.productKey }
				actions={ actions
					.filter( ( action ) => ! opensInNewTab( action ) )
					.map( toNoticeAction ) }
			>
				{ notice.status === NoticeStatus.Error && (
					<img src={ Alert } alt="" width={ 24 } height={ 24 } />
				) }
				{ notice.message }
				{ newTabActions.length > 0 && (
					<div className="components-notice__actions">
						{ newTabActions.map( ( { label, url, onClick } ) => (
							<ExternalLink
								key={ label }
								href={ url }
								onClick={ onClick }
								className="components-button components-notice__action is-link is-next-40px-default-size"
							>
								{ label }
							</ExternalLink>
						) ) }
					</div>
				) }
			</Notice>
		);
	}
	return <div ref={ containerRef }>{ noticeElements }</div>;
}
