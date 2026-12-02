/**
 * External dependencies
 */
import type { IncomingMessage } from 'node:http';
import { get } from 'node:https';
import { Stream } from 'node:stream';

/**
 * Internal dependencies
 */
import { parseTestEnvConfig } from '../test-environment';

jest.mock( 'node:https' );

function mockWordPressAPI(
	stableCheckResponse: any,
	versionCheckResponse: any
) {
	jest.mocked( get ).mockImplementation( ( url, callback: any ) => {
		const getStream = new Stream();
		callback( getStream as IncomingMessage );

		if ( url === 'https://api.wordpress.org/core/stable-check/1.0/' ) {
			getStream.emit( 'data', JSON.stringify( stableCheckResponse ) );
		} else if (
			url
				.toString()
				.includes( 'https://api.wordpress.org/core/version-check/1.7' )
		) {
			getStream.emit( 'data', JSON.stringify( versionCheckResponse ) );
		} else {
			throw new Error( 'Invalid URL' );
		}

		getStream.emit( 'end' );
		return jest.fn() as any;
	} );
}

describe( 'Test Environment', () => {
	describe( 'parseTestEnvConfig', () => {
		it( 'should parse empty configs', async () => {
			const envVars = await parseTestEnvConfig( {} );

			expect( envVars ).toEqual( {} );
		} );

		describe( 'wpVersion', () => {
			// We're going to mock an implementation of the request to the WordPress.org API.
			// This simulates what happens when we call https.get() for it.
			mockWordPressAPI(
				{
					'5.9': 'insecure',
					'6.0': 'insecure',
					'6.0.1': 'insecure',
					'6.1': 'insecure',
					'6.1.1': 'insecure',
					'6.1.2': 'outdated',
					'6.2': 'latest',
				},
				{
					offers: [
						{
							response: 'development',
							version: '6.3-beta1',
							download:
								'https://wordpress.org/wordpress-6.3-beta1.zip',
						},
					],
				}
			);

			it( 'should parse "master" and "trunk" branches', async () => {
				let envVars = await parseTestEnvConfig( {
					wpVersion: 'master',
				} );

				expect( envVars ).toEqual( {
					WP_ENV_CORE: 'WordPress/WordPress#master',
					WP_VERSION: 'master',
				} );

				envVars = await parseTestEnvConfig( {
					wpVersion: 'trunk',
				} );

				expect( envVars ).toEqual( {
					WP_ENV_CORE: 'WordPress/WordPress#master',
					WP_VERSION: 'master',
				} );
			} );

			it( 'should parse nightlies', async () => {
				const envVars = await parseTestEnvConfig( {
					wpVersion: 'nightly',
				} );

				expect( envVars ).toEqual( {
					WP_ENV_CORE:
						'https://wordpress.org/nightly-builds/wordpress-latest.zip',
					WP_VERSION: 'nightly',
				} );
			} );

			it( 'should parse latest', async () => {
				const envVars = await parseTestEnvConfig( {
					wpVersion: 'latest',
				} );

				expect( envVars ).toEqual( {
					WP_ENV_CORE: 'https://wordpress.org/latest.zip',
					WP_VERSION: 'latest',
				} );
			} );

			it( 'should parse specific minor version', async () => {
				const envVars = await parseTestEnvConfig( {
					wpVersion: '5.9.0',
				} );

				expect( envVars ).toEqual( {
					WP_ENV_CORE: 'https://wordpress.org/wordpress-5.9.zip',
					WP_VERSION: '5.9',
				} );
			} );

			it( 'should parse specific patch version', async () => {
				const envVars = await parseTestEnvConfig( {
					wpVersion: '6.0.1',
				} );

				expect( envVars ).toEqual( {
					WP_ENV_CORE: 'https://wordpress.org/wordpress-6.0.1.zip',
					WP_VERSION: '6.0.1',
				} );
			} );

			it( 'should throw for version that does not exist', async () => {
				const expectation = () =>
					parseTestEnvConfig( {
						wpVersion: '1.0',
					} );

				await expect( expectation ).rejects.toThrow(
					/Failed to parse WP version/
				);
			} );

			it( 'should parse latest offset', async () => {
				const envVars = await parseTestEnvConfig( {
					wpVersion: 'latest-1',
				} );

				expect( envVars ).toEqual( {
					WP_ENV_CORE: 'https://wordpress.org/wordpress-6.1.2.zip',
					WP_VERSION: '6.1.2',
				} );
			} );

			it( 'should throw for latest offset that does not exist', async () => {
				const expectation = () =>
					parseTestEnvConfig( {
						wpVersion: 'latest-10',
					} );

				await expect( expectation ).rejects.toThrow(
					/Failed to parse WP version/
				);
			} );

			it( 'should parse the prerelease offer', async () => {
				const envVars = await parseTestEnvConfig( {
					wpVersion: 'prerelease',
				} );

				expect( envVars ).toEqual( {
					WP_ENV_CORE:
						'https://wordpress.org/wordpress-6.3-beta1.zip',
					WP_VERSION: '6.3-beta1',
				} );
			} );

			it( 'should not create env vars if no prerelease is offered', async () => {
				mockWordPressAPI(
					{
						'6.1.1': 'insecure',
						'6.1.2': 'outdated',
						'6.2': 'latest',
					},
					{
						offers: [
							{
								response: 'latest',
								version: '6.2',
								download:
									'https://wordpress.org/wordpress-6.2.zip',
							},
						],
					}
				);

				const envVars = await parseTestEnvConfig( {
					wpVersion: 'prerelease',
				} );

				expect( envVars ).toEqual( {} );
			} );

			it( 'should accept a prerelease download from downloads.wordpress.org', async () => {
				mockWordPressAPI(
					{
						'6.2': 'latest',
					},
					{
						offers: [
							{
								response: 'development',
								version: '6.3-beta1',
								download:
									'https://downloads.wordpress.org/release/wordpress-6.3-beta1.zip',
							},
						],
					}
				);

				const envVars = await parseTestEnvConfig( {
					wpVersion: 'prerelease',
				} );

				expect( envVars ).toEqual( {
					WP_ENV_CORE:
						'https://downloads.wordpress.org/release/wordpress-6.3-beta1.zip',
					WP_VERSION: '6.3-beta1',
				} );
			} );

			it.each( [
				'https://example.com/wordpress-6.3-beta1.zip',
				'https://wordpress.org.example.com/wordpress-6.3-beta1.zip',
				'http://wordpress.org/wordpress-6.3-beta1.zip',
			] )(
				'should not create env vars if the prerelease download is %s',
				async ( download ) => {
					mockWordPressAPI(
						{
							'6.2': 'latest',
						},
						{
							offers: [
								{
									response: 'development',
									version: '6.3-beta1',
									download,
								},
							],
						}
					);

					const envVars = await parseTestEnvConfig( {
						wpVersion: 'prerelease',
					} );

					expect( envVars ).toEqual( {} );
				}
			);
		} );
	} );
} );
