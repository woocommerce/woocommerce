/**
 * External dependencies
 */
import { ComponentProps } from 'react';
import { ExternalLink, Notice } from '@wordpress/components';
import { useReducedMotion } from '@wordpress/compose';
import { useSelect } from '@wordpress/data';
import { useEffect, useRef } from '@wordpress/element';

/**
 * Internal dependencies
 */
import Alert from '../../assets/images/alert.svg';
import { NoticeAction, Notice as NoticeType } from '../../contexts/types';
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

const opensInNewTab = (
	action: NoticeAction
): action is NoticeAction & { url: string } =>
	!! action.url && !! action.openInNewTab;

// The admin bar and the sticky marketplace header (the wc-admin header is off on this page) would cover a notice at the top.
const getFixedHeaderBottom = () =>
	Math.max(
		0,
		...Array.from(
			document.querySelectorAll(
				'#wpadminbar, .woocommerce-marketplace__header-container'
			),
			( element ) => element.getBoundingClientRect().bottom
		)
	);

export default function Notices() {
	const notices: NoticeType[] = useSelect(
		( select ) => select( noticeStore ).notices(),
		[]
	);
	const containerRef = useRef< HTMLDivElement >( null );
	const renderedKeys = useRef< string[] | null >( null );
	const isReducedMotion = useReducedMotion();

	// Row actions sit far below the notices, so bring a new error into view.
	useEffect( () => {
		const keys = notices.map( ( notice ) => notice.productKey );
		const previousKeys = renderedKeys.current;
		renderedKeys.current = keys;

		if ( ! previousKeys ) {
			return;
		}

		const index = keys.findIndex(
			( key ) => ! previousKeys.includes( key )
		);
		const element = containerRef.current?.children[ index ];
		if ( ! element ) {
			return;
		}

		const headerBottom = getFixedHeaderBottom();
		const { top, bottom } = element.getBoundingClientRect();
		if ( top >= headerBottom && bottom <= window.innerHeight ) {
			return;
		}

		window.scrollBy( {
			top: top - headerBottom - 16,
			behavior: isReducedMotion ? 'auto' : 'smooth',
		} );
	}, [ notices, isReducedMotion ] );

	const errorNotices = [];
	for ( const notice of notices ) {
		const actions = notice.options?.actions ?? [];
		const newTabActions = actions.filter( opensInNewTab );

		errorNotices.push(
			<Notice
				className="woocommerce-marketplace__notice--error"
				status={ notice.status }
				onRemove={ () => removeNotice( notice.productKey ) }
				key={ notice.productKey }
				actions={ actions
					.filter( ( action ) => ! opensInNewTab( action ) )
					.map( toNoticeAction ) }
			>
				<img src={ Alert } alt="" width={ 24 } height={ 24 } />
				{ notice.message }
				{ newTabActions.length > 0 && (
					<div className="components-notice__actions">
						{ newTabActions.map( ( { label, url } ) => (
							<ExternalLink
								key={ label }
								href={ url }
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
	return <div ref={ containerRef }>{ errorNotices }</div>;
}
