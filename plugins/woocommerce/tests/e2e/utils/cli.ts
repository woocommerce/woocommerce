/**
 * External dependencies
 */
import { promisify } from 'util';
import { exec, execFile } from 'child_process';
import { request } from '@playwright/test';

type CommandResult = { stdout: string; stderr: string };

type BridgeResponse = {
	ok: () => boolean;
	status: () => number;
	text: () => Promise< string >;
};

type BridgeRequestContext = {
	post: (
		url: string,
		options: { data: { command: string } | { args: string[] } }
	) => Promise< BridgeResponse >;
	dispose: () => Promise< void >;
};

type WpCLIDependencies = {
	env: Record< string, string | undefined >;
	runShellCommand: ( command: string ) => Promise< CommandResult >;
	runFile: ( file: string, args: string[] ) => Promise< CommandResult >;
	newRequestContext: ( options: {
		baseURL: string;
		extraHTTPHeaders: Record< string, string >;
	} ) => Promise< BridgeRequestContext >;
};

const runThroughWpEnv = async (
	command: string | string[],
	{ runShellCommand, runFile }: WpCLIDependencies
) => {
	const { stdout, stderr } = Array.isArray( command )
		? await runFile( 'pnpm', [
				'exec',
				'wp-env',
				'--config',
				'.wp-env.e2e.json',
				'run',
				'cli',
				'--',
				...command,
			] )
		: await runShellCommand(
				`pnpm exec wp-env --config .wp-env.e2e.json run cli -- ${ command }`
			);

	return { stdout, stderr };
};

const parseJson = ( text: string ) => {
	try {
		return JSON.parse( text );
	} catch {
		return undefined;
	}
};

/**
 * Sends the command to the `e2e-cli` REST bridge (`envs/qit/mu-plugins/wp-cli-bridge.php`): on QIT, WP-CLI only runs
 * during `qit-test.json` globalSetup and Playwright runs outside the site's container.
 */
const runThroughQitBridge = async (
	command: string | string[],
	{ env, newRequestContext }: WpCLIDependencies
) => {
	const { BASE_URL, ADMIN_USER, ADMIN_PASSWORD } = env;
	if ( ! BASE_URL || ! ADMIN_USER || ! ADMIN_PASSWORD ) {
		throw new Error(
			'IS_QIT needs BASE_URL, ADMIN_USER and ADMIN_PASSWORD; envs/qit/bin/run-playwright.php sets them from the QIT site.'
		);
	}

	const commandLine = Array.isArray( command )
		? command.join( ' ' )
		: command;
	const fail = ( cause: string ) =>
		new Error( `wpCLI failed for "${ commandLine }": ${ cause }` );

	const context = await newRequestContext( {
		baseURL: `${ BASE_URL }/`.replace( /\/+$/, '/' ),
		extraHTTPHeaders: {
			Authorization: `Basic ${ Buffer.from(
				`${ ADMIN_USER }:${ ADMIN_PASSWORD }`
			).toString( 'base64' ) }`,
			cookie: '',
		},
	} ).catch( ( error: Error ) => {
		throw fail( error.message );
	} );

	try {
		let response: BridgeResponse;
		let text: string;
		try {
			response = await context.post( './wp-json/e2e-cli/run', {
				data: Array.isArray( command )
					? { args: command }
					: { command },
			} );
			text = await response.text();
		} catch ( error ) {
			throw fail( ( error as Error ).message );
		}

		const body = parseJson( text );

		if ( ! response.ok() ) {
			throw fail(
				`HTTP ${ response.status() } ${ body?.message ?? text }`
			);
		}

		if ( typeof body?.exit_code !== 'number' ) {
			throw fail( `unexpected bridge response: ${ text }` );
		}

		if ( body.exit_code !== 0 ) {
			throw fail( `exit code ${ body.exit_code }: ${ body.stderr }` );
		}

		return { stdout: body.stdout as string, stderr: body.stderr as string };
	} finally {
		await context.dispose();
	}
};

export const createWpCLI =
	( dependencies: WpCLIDependencies ) =>
	async ( command: string | string[] ): Promise< CommandResult > =>
		dependencies.env.IS_QIT === 'true'
			? runThroughQitBridge( command, dependencies )
			: runThroughWpEnv( command, dependencies );

/**
 * Runs a command in the E2E CLI container, or through the QIT site's `e2e-cli` REST bridge when `IS_QIT` is `true`. Use an argument array when the command contains dynamic values.
 *
 * Await each call before starting the next, never through `Promise.all`: wp-env rewrites its cache file without locking, and two overlapping calls can drop its `runtime` key so every later wp-env command fails with "Environment not initialized".
 */
const wpCLI = createWpCLI( {
	env: process.env,
	runShellCommand: promisify( exec ),
	runFile: promisify( execFile ),
	newRequestContext: ( options ) => request.newContext( options ),
} );

export { wpCLI };
