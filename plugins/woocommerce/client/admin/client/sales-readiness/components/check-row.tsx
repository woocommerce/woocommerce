/**
 * External dependencies
 */
import { Badge, Icon, Link, Stack, Text, VisuallyHidden } from '@wordpress/ui';
import { Button } from '@wordpress/components';
import { useInstanceId } from '@wordpress/compose';
import { Path, SVG } from '@wordpress/primitives';
import { createInterpolateElement } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import type { ReactNode } from 'react';

/**
 * Internal dependencies
 */
import { safeHref } from '../safe-href';
import type {
	CheckRow as CheckRowData,
	TextLink,
	ViewBadge,
	ViewLink,
} from '../types';
import { trackReadiness, type Surface } from '../tracks';

/**
 * A shared button text such as "Edit page" keeps its accessible name, so voice control finds it by what
 * it shows (WCAG 2.5.3); screen readers also hear which policy it is for, as its description.
 *
 * @param sr The button's full action, such as "Edit your refund and returns policy page", or none.
 */
export const useSrDescription = ( sr?: string ) => {
	const id = useInstanceId( useSrDescription, 'wc-sales-readiness-sr' );
	return sr
		? {
				props: { 'aria-describedby': id },
				description: <VisuallyHidden id={ id }>{ sr }</VisuallyHidden>,
			}
		: { props: {}, description: null };
};

/**
 * Where to fix it: an outline button when it has a URL, plain text otherwise.
 */
export const RowLink = ( {
	link,
	onClick,
}: {
	link: ViewLink;
	onClick?: () => void;
} ) => {
	const href = safeHref( link.href );
	const sr = useSrDescription( link.sr );
	return href ? (
		<>
			<Button
				variant="secondary"
				size="compact"
				href={ href }
				onClick={ onClick }
				{ ...sr.props }
			>
				{ link.text }
			</Button>
			{ sr.description }
		</>
	) : (
		<Text variant="body-sm" className="wc-sales-readiness__muted">
			{ link.text }
		</Text>
	);
};

// The swatch icon, a dashed circle, from the WordPress icons package from version 18 on.
// This package pins an older version that doesn't have it.
const dashedCircle = (
	<SVG
		xmlns="http://www.w3.org/2000/svg"
		viewBox="0 0 24 24"
		fill="none"
		stroke="currentColor"
		strokeWidth="1.5"
	>
		<Path d="M11.0537 4.81202C11.6819 4.72933 12.3181 4.72933 12.9463 4.81202M14.7744 5.30187C15.3598 5.54434 15.9109 5.86249 16.4135 6.24819M17.7518 7.58648C18.1375 8.08914 18.4557 8.64019 18.6981 9.22555M19.188 11.0537C19.2707 11.6819 19.2707 12.3181 19.188 12.9463M18.6981 14.7744C18.4557 15.3598 18.1375 15.9109 17.7518 16.4135M16.4135 17.7518C15.9109 18.1375 15.3598 18.4557 14.7744 18.6981M12.9463 19.188C12.3181 19.2707 11.6819 19.2707 11.0537 19.188M9.22555 18.6981C8.64019 18.4557 8.08914 18.1375 7.58648 17.7518M6.24819 16.4135C5.86249 15.9109 5.54434 15.3598 5.30187 14.7744M4.81202 12.9463C4.72933 12.3181 4.72933 11.6819 4.81202 11.0537M5.30187 9.22555C5.54434 8.64019 5.86249 8.08914 6.24819 7.58648M7.58648 6.24819C8.08914 5.86249 8.64019 5.54434 9.22555 5.30187" />
	</SVG>
);

// The circled check, as in the design: a passed check or a found item.
const circledCheck = (
	<SVG
		xmlns="http://www.w3.org/2000/svg"
		viewBox="0 0 24 24"
		fill="none"
		stroke="currentColor"
		strokeWidth="1.5"
	>
		<Path
			d="M12 19.25C16.0041 19.25 19.25 16.0041 19.25 12C19.25 7.99594 16.0041 4.75 12 4.75C7.99594 4.75 4.75 7.99594 4.75 12C4.75 16.0041 7.99594 19.25 12 19.25Z"
			strokeLinejoin="round"
		/>
		<Path d="M9 12L11 14L15 10" />
	</SVG>
);

/**
 * The marker before a row: a dashed circle for something to do, a circled check for something passed.
 */
export const RowMarker = ( {
	done,
	muted = false,
}: {
	done: boolean;
	muted?: boolean;
} ) => (
	<Icon
		icon={ done ? circledCheck : dashedCircle }
		size={ 24 }
		className={
			'wc-sales-readiness-row__marker' +
			( muted ? ' wc-sales-readiness-row__marker--muted' : '' )
		}
	/>
);

interface RowProps {
	done?: boolean;
	/** A grey marker, for a check that couldn't run. */
	muted?: boolean;
	title: string;
	badge?: ViewBadge | null;
	/** Where to fix it, at the end of the row. */
	action?: ReactNode;
	children?: ReactNode;
	srState?: string;
}

/** Scripts that wrap between characters rather than at spaces: Chinese, Japanese and Korean. */
const CJK = /[\u3040-\u30ff\u3400-\u9fff\uac00-\ud7af\uf900-\ufaff]/;

/**
 * A title whose badge stays with its last word, so a long title wraps without leaving the badge on a
 * line of its own.
 */
const TitleWithBadge = ( {
	title,
	badge,
}: {
	title: string;
	badge: ViewBadge;
} ) => {
	// The last word stays with the badge. Text after the last space that has no spaces of its own, such
	// as one word or Japanese, keeps only its last character there, so the rest can still wrap.
	const afterSpace = title.lastIndexOf( ' ' ) + 1;
	const lastChar = title.length - ( Array.from( title ).pop()?.length ?? 0 );
	const split =
		afterSpace && ! CJK.test( title.slice( afterSpace ) )
			? afterSpace
			: lastChar;
	return (
		<>
			{ title.slice( 0, split ) }
			<span className="wc-sales-readiness-row__title-end">
				{ title.slice( split ) }
				<Badge intent={ badge.intent }>{ badge.text }</Badge>
			</span>
		</>
	);
};

/**
 * A row's frame: marker, title with its badge, whatever goes under the title, then the action.
 */
export const Row = ( {
	done = false,
	muted = false,
	title,
	badge,
	action,
	children,
	srState,
}: RowProps ) => (
	<Stack
		direction="row"
		gap="lg"
		align="center"
		render={ <li /> }
		className="wc-sales-readiness-row"
	>
		<RowMarker done={ done } muted={ muted } />
		<Stack direction="column" className="wc-sales-readiness-row__body">
			<Text variant="body-md" className="wc-sales-readiness-row__title">
				{ srState && <VisuallyHidden>{ srState } </VisuallyHidden> }
				{ badge ? (
					<TitleWithBadge title={ title } badge={ badge } />
				) : (
					title
				) }
			</Text>
			{ children }
		</Stack>
		{ action && (
			<div className="wc-sales-readiness-row__action">{ action }</div>
		) }
	</Stack>
);

/**
 * The text, with the link's name in it turned into the link.
 */
const TextWithLink = ( {
	text,
	link,
}: {
	text: string;
	link?: TextLink | null;
} ) => {
	// The server says where the name starts, so a name that also appears earlier isn't linked there.
	let at = link?.text ? text.indexOf( link.text ) : -1;
	if (
		link?.at !== undefined &&
		text.slice( link.at, link.at + link.text.length ) === link.text
	) {
		at = link.at;
	}
	if ( ! link || at < 0 ) {
		return <>{ text }</>;
	}
	return (
		<>
			{ text.slice( 0, at ) }
			<Link href={ safeHref( link.href ) } openInNewTab>
				{ link.text }
			</Link>
			{ text.slice( at + link.text.length ) }
		</>
	);
};

/**
 * One check. Failing: what to do, why it matters and what was found, the fix line when there is
 * one, and where to fix it. Passed: its title and why it matters.
 */
export const CheckRow = ( {
	row,
	section,
	surface = 'page',
}: {
	row: CheckRowData;
	section: string;
	surface?: Surface;
} ) => {
	const states: Record< CheckRowData[ 'state' ], string > = {
		open: __( 'Issue:', 'woocommerce' ),
		required: __( 'Issue:', 'woocommerce' ),
		unknown: row.waiting
			? __( 'Not checked yet:', 'woocommerce' )
			: __( 'Couldn’t check:', 'woocommerce' ),
		pass: __( 'Passed:', 'woocommerce' ),
	};
	return (
		<Row
			done={ row.state === 'pass' }
			muted={ row.state === 'unknown' }
			title={ row.title }
			srState={ states[ row.state ] }
			badge={ row.badge }
			action={
				row.link && (
					<RowLink
						link={ row.link }
						onClick={ () =>
							trackReadiness( 'link_clicked', {
								surface,
								area: 'section',
								section,
								check_id: row.id,
								state: row.state,
							} )
						}
					/>
				)
			}
		>
			{ row.text && (
				<Text variant="body-sm" className="wc-sales-readiness__muted">
					<TextWithLink text={ row.text } link={ row.text_link } />
				</Text>
			) }
			{ row.fix && (
				<Text variant="body-sm" className="wc-sales-readiness-row__fix">
					<TextWithLink text={ row.fix } link={ row.fix_link } />
				</Text>
			) }
			{ row.seen_at && (
				<Text variant="body-sm" className="wc-sales-readiness__muted">
					{ createInterpolateElement(
						sprintf(
							/* translators: %s: page title where the issue was found. */
							__( 'Found on <link>%s</link>', 'woocommerce' ),
							row.seen_at.text
						),
						{
							link: (
								<Link href={ safeHref( row.seen_at.href ) } />
							),
						}
					) }
				</Text>
			) }
		</Row>
	);
};
