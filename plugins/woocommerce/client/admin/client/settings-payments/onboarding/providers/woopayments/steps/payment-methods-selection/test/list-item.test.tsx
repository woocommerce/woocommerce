/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';
import { type RecommendedPaymentMethod } from '@woocommerce/data';
import { type ReactElement, type ReactNode } from 'react';

type MockComponentProps = {
	children?: ReactNode;
	className?: string;
	href?: string;
	intent?: string;
	openInNewTab?: boolean;
	rel?: string;
	spokenMessage?: string;
	'data-testid'?: string;
};

jest.mock( '@wordpress/components', () => ( {
	ToggleControl: ( {
		checked,
		disabled,
		label,
	}: {
		checked?: boolean;
		disabled?: boolean;
		label?: ReactNode;
	} ) => {
		// Unique per render, so a test with several items gets no duplicate ids.
		const id = jest.requireActual( 'react' ).useId();
		return (
			<>
				<input
					id={ id }
					type="checkbox"
					checked={ checked }
					disabled={ disabled }
					readOnly
				/>
				<label htmlFor={ id }>{ label }</label>
			</>
		);
	},
} ) );

jest.mock( '@wordpress/ui', () => ( {
	VisuallyHidden: ( { children }: MockComponentProps ) => (
		<span data-testid="visually-hidden">{ children }</span>
	),
	Notice: {
		Root: ( {
			children,
			className,
			intent,
			spokenMessage,
			'data-testid': testId,
		}: MockComponentProps ) => (
			<div
				className={ className }
				data-intent={ intent }
				data-spoken-message={ spokenMessage }
				data-testid={ testId }
			>
				{ children }
			</div>
		),
		Description: ( { children }: MockComponentProps ) => (
			<span>{ children }</span>
		),
		Actions: ( { children }: MockComponentProps ) => (
			<div>{ children }</div>
		),
		ActionLink: ( {
			children,
			href,
			openInNewTab,
			rel,
		}: MockComponentProps ) => (
			// eslint-disable-next-line react/jsx-no-target-blank -- The mock forwards rel so tests can assert the component contract.
			<a
				href={ href }
				rel={ rel }
				target={ openInNewTab ? '_blank' : undefined }
			>
				{ children }
			</a>
		),
	},
	Tooltip: {
		Root: ( { children }: MockComponentProps ) => <>{ children }</>,
		// Renders the `render` element, as the real trigger does.
		Trigger: ( {
			render: renderElement,
			children,
			...props
		}: MockComponentProps & {
			render: ReactElement;
			[ key: string ]: unknown;
		} ) =>
			jest
				.requireActual( 'react' )
				.cloneElement( renderElement, props, children ),
		Popup: ( { children }: MockComponentProps ) => (
			<div data-testid="tooltip-popup">{ children }</div>
		),
	},
} ) );

/**
 * Internal dependencies
 */
import { PaymentMethodListItem } from '../list-item';

const createMethod = (
	overrides: Partial< RecommendedPaymentMethod > = {}
): RecommendedPaymentMethod => ( {
	id: 'test_method',
	_order: 0,
	title: 'Test Method',
	description: 'A test payment method.',
	icon: 'https://example.com/icon.png',
	enabled: false,
	extraTitle: '',
	extraDescription: '',
	extraIcon: '',
	...overrides,
} );

const defaultProps = {
	paymentMethodsState: { test_method: false } as Record< string, boolean >,
	setPaymentMethodsState: jest.fn(),
	isExpanded: true,
	initialVisibilityStatus: true,
};

describe( 'PaymentMethodListItem', () => {
	beforeEach( () => {
		jest.clearAllMocks();
	} );

	describe( 'Required payment method', () => {
		it( 'locks a required method with an accessible explanation', () => {
			const method = createMethod( {
				id: 'card',
				enabled: true,
				required: true,
			} );

			render(
				<PaymentMethodListItem
					{ ...defaultProps }
					method={ method }
					paymentMethodsState={ { card: true } }
				/>
			);

			expect( screen.getByTestId( 'tooltip-popup' ) ).toHaveTextContent(
				'Test Method is required and can’t be turned off.'
			);
			const toggle = screen.getByRole( 'checkbox' );
			expect( toggle ).toBeChecked();
			expect( toggle ).toBeDisabled();
			// The disabled toggle can't take focus, so its labelled wrapper must,
			// and the label names the method for screen reader users.
			const anchor = screen.getByRole( 'group', {
				name: 'Test Method is required and can’t be turned off.',
			} );
			expect( anchor ).toHaveAttribute( 'tabindex', '0' );
			// The "on" styling for required methods hangs off this wrapper.
			expect( anchor ).toHaveClass(
				'woocommerce-list__item-required-toggle'
			);
			expect( anchor ).toContainElement( toggle );
		} );

		it.each( [
			[ 'idle', false ],
			[ 'saving', true ],
		] )(
			'does not mark an optional method as required while %s',
			( _state, isLoading ) => {
				const method = createMethod( { required: false } );

				render(
					<PaymentMethodListItem
						{ ...defaultProps }
						method={ method }
						isLoading={ isLoading }
					/>
				);

				expect(
					screen.queryByTestId( 'tooltip-popup' )
				).not.toBeInTheDocument();
				const toggle = screen.getByRole( 'checkbox' );
				expect( toggle.disabled ).toBe( isLoading );
				expect(
					toggle.closest( '.woocommerce-list__item-required-toggle' )
				).toBeNull();
			}
		);
	} );

	describe( 'Notice badge', () => {
		it( 'renders a badge chip when notice.badge is set', () => {
			const method = createMethod( {
				notice: {
					badge: 'Verification required',
					message: '',
					link_text: '',
					link_url: '',
				},
			} );

			render(
				<PaymentMethodListItem { ...defaultProps } method={ method } />
			);

			expect(
				screen.getByText( 'Verification required' )
			).toBeInTheDocument();
		} );

		it( 'does not render a badge chip when notice.badge is empty', () => {
			const method = createMethod( {
				notice: {
					badge: '',
					message: 'Some warning.',
					link_text: '',
					link_url: '',
				},
			} );

			render(
				<PaymentMethodListItem { ...defaultProps } method={ method } />
			);

			expect(
				screen.queryByTestId( 'payment-method-notice-badge' )
			).not.toBeInTheDocument();
		} );

		it( 'does not render a badge chip when notice is not provided', () => {
			const method = createMethod();

			render(
				<PaymentMethodListItem { ...defaultProps } method={ method } />
			);

			expect(
				screen.queryByTestId( 'payment-method-notice-badge' )
			).not.toBeInTheDocument();
		} );
	} );

	describe( 'Payment method notice', () => {
		it( 'renders a notice when method is enabled and notice.message is set', () => {
			const method = createMethod( {
				id: 'p24',
				notice: {
					badge: 'Verification required',
					message: 'Strict requirements &amp; eligibility apply.',
					link_text: 'Review requirements &amp; terms',
					link_url: 'https://example.com/docs',
				},
			} );

			render(
				<PaymentMethodListItem
					{ ...defaultProps }
					method={ method }
					paymentMethodsState={ { p24: true } }
				/>
			);

			const notice = screen.getByTestId( 'payment-method-notice-info' );
			expect( notice ).toHaveAttribute( 'data-intent', 'info' );
			expect( notice ).toHaveAttribute(
				'data-spoken-message',
				'Strict requirements & eligibility apply.'
			);
			expect( notice ).toHaveTextContent(
				'Strict requirements & eligibility apply.'
			);
			const requirementsLink = screen.getByRole( 'link', {
				name: /review requirements & terms/i,
			} );
			expect( requirementsLink ).toHaveAttribute(
				'href',
				'https://example.com/docs'
			);
			expect( requirementsLink ).toHaveAttribute( 'target', '_blank' );
			expect( requirementsLink ).toHaveAttribute(
				'rel',
				'noopener noreferrer'
			);
		} );

		it( 'does not render a notice when method is disabled', () => {
			const method = createMethod( {
				id: 'p24',
				notice: {
					badge: 'Verification required',
					message: 'Strict requirements apply.',
					link_text: 'Review requirements',
					link_url: 'https://example.com/docs',
				},
			} );

			render(
				<PaymentMethodListItem
					{ ...defaultProps }
					method={ method }
					paymentMethodsState={ { p24: false } }
				/>
			);

			expect(
				screen.queryByText( 'Strict requirements apply.' )
			).not.toBeInTheDocument();
		} );

		it( 'does not render a notice when notice.message is empty', () => {
			const method = createMethod( {
				notice: {
					badge: 'Verification required',
					message: '',
					link_text: '',
					link_url: '',
				},
			} );

			render(
				<PaymentMethodListItem
					{ ...defaultProps }
					method={ method }
					paymentMethodsState={ { test_method: true } }
				/>
			);

			expect(
				screen.queryByTestId( 'payment-method-notice-info' )
			).not.toBeInTheDocument();
		} );

		it( 'shows notice after rerender with enabled state', () => {
			const method = createMethod( {
				id: 'p24',
				notice: {
					badge: 'Verification required',
					message: 'Strict requirements apply.',
					link_text: '',
					link_url: '',
				},
			} );

			const { rerender } = render(
				<PaymentMethodListItem
					{ ...defaultProps }
					method={ method }
					paymentMethodsState={ { p24: false } }
				/>
			);

			expect(
				screen.queryByTestId( 'payment-method-notice-info' )
			).not.toBeInTheDocument();

			rerender(
				<PaymentMethodListItem
					{ ...defaultProps }
					method={ method }
					paymentMethodsState={ { p24: true } }
				/>
			);

			expect(
				screen.getByTestId( 'payment-method-notice-info' )
			).toBeInTheDocument();
		} );

		it( 'renders notice without link when link_url is empty', () => {
			const method = createMethod( {
				id: 'p24',
				notice: {
					badge: '',
					message: 'Warning message.',
					link_text: 'Click here',
					link_url: '',
				},
			} );

			render(
				<PaymentMethodListItem
					{ ...defaultProps }
					method={ method }
					paymentMethodsState={ { p24: true } }
				/>
			);

			expect(
				screen.getByText( 'Warning message.' )
			).toBeInTheDocument();
			expect(
				screen.queryByRole( 'link', { name: /click here/i } )
			).not.toBeInTheDocument();
		} );
	} );

	describe( 'Toggle accessible name', () => {
		it.each( [
			[ 'a single method', {}, 'Test Method' ],
			[
				'the combined Apple Pay and Google Pay row',
				{
					id: 'apple_google',
					title: 'Apple Pay',
					extraTitle: 'Google Pay',
				},
				'Apple Pay and Google Pay',
			],
			[
				'the combined row with no Google Pay title',
				{ id: 'apple_google', title: 'Apple Pay', extraTitle: '' },
				'Apple Pay',
			],
			[
				'another method that has an extra title',
				{ extraTitle: 'Other Method' },
				'Test Method',
			],
			[
				'a title with an HTML entity',
				{ title: 'Pay &amp; Go' },
				'Pay & Go',
			],
			[
				'the combined row with HTML entities',
				{
					id: 'apple_google',
					title: 'Apple&#8217;s Pay',
					extraTitle: 'Google &amp; Co Pay',
				},
				'Apple’s Pay and Google & Co Pay',
			],
		] )( 'names the switch for %s', ( _case, overrides, expectedName ) => {
			render(
				<PaymentMethodListItem
					{ ...defaultProps }
					method={ createMethod( overrides ) }
				/>
			);

			expect(
				screen.getByRole( 'checkbox', { name: expectedName } )
			).toBeInTheDocument();
		} );

		it( 'keeps the switch name out of sight', () => {
			render(
				<PaymentMethodListItem
					{ ...defaultProps }
					method={ createMethod() }
				/>
			);

			// The role query above also passes with a visible label, so this
			// is the check that the name stays inside VisuallyHidden.
			expect( screen.getByTestId( 'visually-hidden' ) ).toHaveTextContent(
				'Test Method'
			);
		} );
	} );
} );
