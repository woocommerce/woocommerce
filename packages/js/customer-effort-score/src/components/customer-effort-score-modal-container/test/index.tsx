/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';
import { useSelect } from '@wordpress/data';
import { createElement } from '@wordpress/element';
import { optionsStore, userStore } from '@woocommerce/data';

/**
 * Internal dependencies
 */
import { CustomerEffortScoreModalContainer } from '..';
import store from '../../../store';

jest.mock( '@wordpress/data', () => ( {
	...jest.requireActual( '@wordpress/data' ),
	useDispatch: jest.fn().mockReturnValue( {} ),
	useSelect: jest.fn(),
} ) );

jest.mock( '../../customer-feedback-modal', () => ( {
	CustomerFeedbackModal: ( { title }: { title: string } ) => title,
} ) );

const mockSelect = (
	capabilities: Record< string, boolean >,
	getOption: jest.Mock
) => {
	( useSelect as jest.Mock ).mockImplementation( ( mapSelect ) =>
		mapSelect( ( storeName: unknown ) => {
			if ( storeName === userStore ) {
				return { getCurrentUser: () => ( { id: 1, capabilities } ) };
			}
			if ( storeName === optionsStore ) {
				return { getOption, hasFinishedResolution: () => true };
			}
			if ( storeName === store ) {
				return {
					getVisibleCESModalData: () => ( { title: 'Survey' } ),
				};
			}
			return {};
		} )
	);
};

describe( 'CustomerEffortScoreModalContainer', () => {
	it( 'shows the survey without reading the install timestamp for users without manage_woocommerce', () => {
		const getOption = jest.fn();
		mockSelect( { read: true }, getOption );

		render( <CustomerEffortScoreModalContainer /> );

		expect( getOption ).not.toHaveBeenCalled();
		expect( screen.getByText( 'Survey' ) ).toBeInTheDocument();
	} );

	it( 'reads the install timestamp for users with manage_woocommerce', () => {
		const getOption = jest.fn().mockReturnValue( 1700000000 );
		mockSelect( { manage_woocommerce: true }, getOption );

		render( <CustomerEffortScoreModalContainer /> );

		expect( getOption ).toHaveBeenCalledWith(
			'woocommerce_admin_install_timestamp'
		);
		expect( screen.getByText( 'Survey' ) ).toBeInTheDocument();
	} );
} );
