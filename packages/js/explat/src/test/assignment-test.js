// Define that tracking is enabled before import
// so that assignments can get the correct value.
global.wcTracks.isEnabled = true;

/**
 * External dependencies
 */
import { addFilter } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import {
	fetchExperimentAssignment,
	fetchExperimentAssignmentWithAuth,
	fetchExperimentAssignmentWithDefaultVariationName,
} from '../assignment';
global.fetch = jest.fn().mockImplementation( () =>
	Promise.resolve( {
		json: () => Promise.resolve( {} ),
		ok: true,
		status: 200,
	} )
);

const fetchMock = jest.spyOn( global, 'fetch' );

describe( 'fetchExperimentAssignment', () => {
	it( 'applies woocommerce_explat_request_args before constructing the full URL', async () => {
		addFilter(
			'woocommerce_explat_request_args',
			'test',
			function ( args ) {
				args.test = 'test';
				return args;
			}
		);

		const fetchPromise = fetchExperimentAssignment( {
			experimentName: '123',
			anonId: 'abc',
		} );

		expect( fetchMock ).toHaveBeenCalledWith(
			'https://public-api.wordpress.com/wpcom/v2/experiments/0.1.0/assignments/woocommerce?experiment_name=123&anon_id=abc&test=test'
		);
		await fetchPromise;
	} );

	it( 'should throw error when anonId is empty', async () => {
		const fetchPromise = fetchExperimentAssignment( {
			experimentName: '123',
			anonId: null,
		} );
		await expect( fetchPromise ).rejects.toThrow();
	} );

	it( 'should throw error when experiment_name is empty', async () => {
		const fetchPromise = fetchExperimentAssignment( {
			experimentName: '',
			anonId: null,
		} );
		await expect( fetchPromise ).rejects.toThrow();
	} );

	it( 'should throw error when experiment_name is invalid', async () => {
		const fetchPromise = fetchExperimentAssignment( {
			experimentName: '',
			anonId: null,
		} );
		await expect( fetchPromise ).rejects.toThrow();
	} );

	it( 'should return .json response', async () => {
		const data = {
			variations: { woocommerce_test: null },
			ttl: 60,
			debug: { backend_aa_result: 'request not sampled' },
		};
		window.fetch.mockImplementation( () =>
			Promise.resolve( {
				json: () => Promise.resolve( data ),
				ok: true,
				status: 200,
			} )
		);

		const assignment = await fetchExperimentAssignment( {
			experimentName: 'woocommerce_test',
			anonId: '1234',
		} );
		await expect( assignment ).toEqual( data );
	} );

	it( 'adds woo_wcadmin_install_timestamp to request args', async () => {
		const filterArgs = { args: {} };
		addFilter(
			'woocommerce_explat_request_args',
			'woo_wcadmin_install_timestamp_test',
			function ( args ) {
				filterArgs.args = args;
				return args;
			}
		);

		const fetchPromise = fetchExperimentAssignmentWithAuth( {
			experimentName: '123',
			anonId: 'abc',
		} );

		expect( filterArgs.args ).toHaveProperty(
			'woo_wcadmin_install_timestamp'
		);
		await fetchPromise;
	} );
} );

describe( 'fetchExperimentAssignmentWithDefaultVariationName', () => {
	it.each( [
		[
			'returns the default variation by name',
			{ woocommerce_test: null },
			{ woocommerce_test: { variation: 'control' } },
			{ woocommerce_test: 'control' },
		],
		[
			'keeps a non-default variation',
			{ woocommerce_test: 'treatment' },
			{ woocommerce_test: { variation: 'treatment' } },
			{ woocommerce_test: 'treatment' },
		],
		[
			'keeps null when the traffic ramp leaves the store out',
			{ woocommerce_test: null },
			{ woocommerce_test: { variation: null } },
			{ woocommerce_test: null },
		],
		[
			'keeps null when the assignment entry is null',
			{ woocommerce_test: null },
			{ woocommerce_test: null },
			{ woocommerce_test: null },
		],
		[ 'keeps the response when the experiment is not running', {}, {}, {} ],
	] )( '%s', async ( _case, variations, assignments, expected ) => {
		window.fetch.mockImplementation( () =>
			Promise.resolve( {
				json: () =>
					Promise.resolve( { variations, assignments, ttl: 60 } ),
				ok: true,
				status: 200,
			} )
		);

		const response =
			await fetchExperimentAssignmentWithDefaultVariationName( {
				experimentName: 'woocommerce_test',
				anonId: '1234',
			} );

		expect( response.variations ).toEqual( expected );
	} );
} );

describe( 'fetchExperimentAssignmentWithAuth', () => {
	it( 'applies woocommerce_explat_request_args before constructing the full URL', async () => {
		fetchMock.mockClear();
		addFilter(
			'woocommerce_explat_request_args',
			'test',
			function ( args ) {
				args.test = 'test';
				return args;
			}
		);

		const fetchPromise = fetchExperimentAssignmentWithAuth( {
			experimentName: '123',
			anonId: 'abc',
		} );

		// This covers the client request only: the route does not forward `test` to WordPress.com.
		expect( fetchMock ).toHaveBeenCalledWith(
			'/wc-admin/experiments/assignment?experiment_name=123&anon_id=abc&test=test&_locale=user',
			{
				body: undefined,
				credentials: 'include',
				headers: { Accept: 'application/json, */*;q=0.1' },
			}
		);
		await fetchPromise;
	} );

	it( 'adds woo_wcadmin_install_timestamp to request args', async () => {
		const filterArgs = { args: {} };
		addFilter(
			'woocommerce_explat_request_args',
			'woo_wcadmin_install_timestamp_test',
			function ( args ) {
				filterArgs.args = args;
				return args;
			}
		);

		const fetchPromise = fetchExperimentAssignmentWithAuth( {
			experimentName: '123',
			anonId: 'abc',
		} );

		expect( filterArgs.args ).toHaveProperty(
			'woo_wcadmin_install_timestamp'
		);
		await fetchPromise;
	} );
} );
