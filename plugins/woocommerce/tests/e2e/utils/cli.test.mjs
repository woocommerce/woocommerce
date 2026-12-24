/**
 * External dependencies
 */
import assert from 'node:assert/strict';
import { test } from 'node:test';

/**
 * Internal dependencies
 */
import { createWpCLI, wpCLI } from './cli.ts';

const createRecorder = () => {
	const calls = [];
	const output = { stdout: 'command output\n', stderr: '' };

	return {
		calls,
		output,
		runShellCommand: async ( command ) => {
			calls.push( [ 'shell', command ] );
			return output;
		},
		runFile: async ( file, args ) => {
			calls.push( [ 'file', file, args ] );
			return output;
		},
		newRequestContext: async ( options ) => {
			calls.push( [ 'request context', options ] );
			throw new Error( 'The wp-env transport must not use HTTP.' );
		},
	};
};

test( 'without IS_QIT, a string command runs through wp-env in a shell', async () => {
	const recorder = createRecorder();
	const wpCLI = createWpCLI( { ...recorder, env: {} } );

	const result = await wpCLI( 'wp core version' );

	assert.deepEqual( recorder.calls, [
		[
			'shell',
			'pnpm exec wp-env --config .wp-env.e2e.json run cli -- wp core version',
		],
	] );
	assert.deepEqual( result, recorder.output );
} );

test( 'without IS_QIT, an argument array runs through wp-env without a shell', async () => {
	const recorder = createRecorder();
	const wpCLI = createWpCLI( { ...recorder, env: {} } );
	const args = [ 'wp', 'option', 'update', 'blogname', 'It\'s a "shop"' ];

	const result = await wpCLI( args );

	assert.deepEqual( recorder.calls, [
		[
			'file',
			'pnpm',
			[
				'exec',
				'wp-env',
				'--config',
				'.wp-env.e2e.json',
				'run',
				'cli',
				'--',
				...args,
			],
		],
	] );
	assert.deepEqual( result, recorder.output );
} );

test( 'without IS_QIT, a failing wp-env command rejects', async () => {
	const failure = new Error( 'Command failed with exit code 1' );
	const wpCLI = createWpCLI( {
		...createRecorder(),
		env: {},
		runShellCommand: async () => {
			throw failure;
		},
	} );

	await assert.rejects( wpCLI( 'wp option get missing' ), failure );
} );

const QIT_ENV = {
	IS_QIT: 'true',
	BASE_URL: 'http://qit-site.test:8080',
	ADMIN_USER: 'qit-admin',
	ADMIN_PASSWORD: 'not the default',
};

test( 'IS_QIT set to anything but "true" runs through wp-env', async () => {
	const recorder = createRecorder();
	const wpCLI = createWpCLI( {
		...recorder,
		env: { ...QIT_ENV, IS_QIT: 'false' },
	} );

	await wpCLI( 'wp core version' );

	assert.deepEqual( recorder.calls, [
		[
			'shell',
			'pnpm exec wp-env --config .wp-env.e2e.json run cli -- wp core version',
		],
	] );
} );

const jsonResponse = ( status, body ) => ( {
	ok: () => status >= 200 && status < 300,
	status: () => status,
	text: async () => JSON.stringify( body ),
} );

const createBridge = ( respond ) => {
	const recorder = createRecorder();
	const contexts = [];
	const posts = [];

	recorder.newRequestContext = async ( options ) => {
		const context = { options, disposed: false };
		context.post = async ( url, { data } ) => {
			posts.push( { url, data } );
			return respond( data );
		};
		context.dispose = async () => {
			context.disposed = true;
		};
		contexts.push( context );
		return context;
	};

	return {
		recorder,
		contexts,
		posts,
		wpCLI: createWpCLI( { ...recorder, env: QIT_ENV } ),
	};
};

test( 'with IS_QIT, a command goes to the e2e-cli bridge as the admin', async () => {
	const bridge = createBridge( () =>
		jsonResponse( 200, {
			stdout: 'WooCommerce Core E2E Test Suite\n',
			stderr: '',
			exit_code: 0,
		} )
	);

	const result = await bridge.wpCLI( 'wp option get blogname' );

	assert.deepEqual( result, {
		stdout: 'WooCommerce Core E2E Test Suite\n',
		stderr: '',
	} );
	assert.deepEqual( bridge.recorder.calls, [] );
	assert.equal( bridge.contexts.length, 1 );
	assert.equal(
		bridge.contexts[ 0 ].options.baseURL,
		'http://qit-site.test:8080/'
	);
	assert.equal(
		bridge.contexts[ 0 ].options.extraHTTPHeaders.Authorization,
		`Basic ${ Buffer.from( 'qit-admin:not the default' ).toString(
			'base64'
		) }`
	);
	assert.deepEqual( bridge.posts, [
		{
			url: './wp-json/e2e-cli/run',
			data: { command: 'wp option get blogname' },
		},
	] );
	assert.equal( bridge.contexts[ 0 ].disposed, true );
} );

test( 'with IS_QIT, a successful command keeps its stderr', async () => {
	const bridge = createBridge( () =>
		jsonResponse( 200, {
			stdout: "Success: Value passed for custom field 'k' is unchanged.\n",
			stderr: 'Warning: something to know.\n',
			exit_code: 0,
		} )
	);

	const result = await bridge.wpCLI( 'wp user meta update 1 k v' );

	assert.deepEqual( result, {
		stdout: "Success: Value passed for custom field 'k' is unchanged.\n",
		stderr: 'Warning: something to know.\n',
	} );
} );

test( 'with IS_QIT, an argument array reaches the bridge unchanged', async () => {
	const bridge = createBridge( () =>
		jsonResponse( 200, { stdout: '', stderr: '', exit_code: 0 } )
	);
	const args = [
		'wp',
		'option',
		'update',
		'woocommerce_onboarding_profile',
		'{"completed":true,"store_name":"Jane\'s \\"Shop\\" & co"}',
		'--format=json',
	];

	const sent = [ ...args ];

	await bridge.wpCLI( args );

	assert.deepEqual( bridge.posts, [
		{ url: './wp-json/e2e-cli/run', data: { args: sent } },
	] );
} );

test( 'with IS_QIT, an HTTP failure rejects naming the command', async () => {
	const bridge = createBridge( () => ( {
		ok: () => false,
		status: () => 500,
		text: async () => '<html>Internal Server Error</html>',
	} ) );

	await assert.rejects(
		bridge.wpCLI( 'wp option get blogname' ),
		/wp option get blogname.*500/s
	);
	assert.equal( bridge.contexts[ 0 ].disposed, true );
} );

test( 'with IS_QIT, a request that cannot be sent rejects naming the command', async () => {
	const bridge = createBridge( () => {
		throw new Error( 'connect ECONNREFUSED 127.0.0.1:8080' );
	} );

	await assert.rejects(
		bridge.wpCLI( [ 'wp', 'option', 'get', 'blogname' ] ),
		/wp option get blogname.*ECONNREFUSED/s
	);
} );

test( 'with IS_QIT, a command the bridge rejects rejects with its reason', async () => {
	const bridge = createBridge( () =>
		jsonResponse( 400, {
			message: 'Unsupported WP-CLI command: "wp eval \'echo 1;\'".',
		} )
	);

	await assert.rejects(
		bridge.wpCLI( "wp eval 'echo 1;'" ),
		/wp eval 'echo 1;'.*HTTP 400 Unsupported WP-CLI command/s
	);
} );

test( 'with IS_QIT, a failed command in a 200 response rejects like a non-zero exit', async () => {
	const bridge = createBridge( () =>
		jsonResponse( 200, {
			stdout: '',
			stderr: 'Error: Plugin file does not exist.\n',
			exit_code: 1,
		} )
	);

	await assert.rejects(
		bridge.wpCLI( 'wp plugin activate missing-plugin' ),
		/wp plugin activate missing-plugin.*exit code 1: Error: Plugin file does not exist/s
	);
} );

test( 'with IS_QIT, missing site credentials reject before any request', async () => {
	const recorder = createRecorder();
	const wpCLI = createWpCLI( {
		...recorder,
		env: { IS_QIT: 'true', BASE_URL: 'http://qit-site.test:8080' },
	} );

	await assert.rejects( wpCLI( 'wp core version' ), /ADMIN_USER/ );
	assert.deepEqual( recorder.calls, [] );
} );

test( 'with IS_QIT, a 200 response that is not the bridge rejects naming the command', async () => {
	const bridge = createBridge( () => ( {
		ok: () => true,
		status: () => 200,
		text: async () => '<html>Log In</html>',
	} ) );

	await assert.rejects(
		bridge.wpCLI( 'wp core version' ),
		/wp core version.*unexpected bridge response.*Log In/s
	);
	assert.equal( bridge.contexts[ 0 ].disposed, true );
} );

test( 'with IS_QIT, a request context that cannot be created rejects naming the command', async () => {
	const wpCLI = createWpCLI( {
		...createRecorder(),
		env: QIT_ENV,
		newRequestContext: async () => {
			throw new Error( 'Invalid URL' );
		},
	} );

	await assert.rejects(
		wpCLI( 'wp core version' ),
		/wpCLI failed for "wp core version".*Invalid URL/s
	);
} );

test( 'the exported wpCLI reads IS_QIT and the site credentials from process.env', async () => {
	const keys = [ 'IS_QIT', 'BASE_URL', 'ADMIN_USER', 'ADMIN_PASSWORD' ];
	const saved = Object.fromEntries(
		keys.map( ( key ) => [ key, process.env[ key ] ] )
	);
	process.env.IS_QIT = 'true';
	for ( const key of keys.slice( 1 ) ) {
		delete process.env[ key ];
	}

	try {
		await assert.rejects(
			wpCLI( 'wp core version' ),
			/IS_QIT needs BASE_URL, ADMIN_USER and ADMIN_PASSWORD/
		);
	} finally {
		for ( const key of keys ) {
			if ( saved[ key ] === undefined ) {
				delete process.env[ key ];
			} else {
				process.env[ key ] = saved[ key ];
			}
		}
	}
} );
