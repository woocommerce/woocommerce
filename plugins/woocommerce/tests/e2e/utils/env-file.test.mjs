/**
 * External dependencies
 */
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, test } from 'node:test';

/**
 * Internal dependencies
 */
import { loadEnvFile } from './env-file.ts';

const originalEnv = process.env;
let directory;

beforeEach( () => {
	directory = mkdtempSync( join( tmpdir(), 'wc-env-file-' ) );
	process.env = {};
} );

afterEach( () => {
	process.env = originalEnv;
	rmSync( directory, { recursive: true, force: true } );
} );

const load = ( contents ) => {
	const file = join( directory, '.env' );
	writeFileSync( file, contents );
	loadEnvFile( file );
	return { ...process.env };
};

test( 'keeps a # in unquoted values', () => {
	assert.deepEqual(
		load( 'PASSWORD=abc#123\nURL=http://localhost/#frag\nNOTE=a #b' ),
		{
			PASSWORD: 'abc#123',
			URL: 'http://localhost/#frag',
			NOTE: 'a #b',
		}
	);
} );

test( 'does not override variables that are already set, even when empty', () => {
	process.env.SET = 'original';
	process.env.EMPTY = '';

	assert.deepEqual( load( 'SET=file\nEMPTY=file\nNEW=file' ), {
		SET: 'original',
		EMPTY: '',
		NEW: 'file',
	} );
} );

test( 'uses the last value of a duplicate key', () => {
	assert.deepEqual( load( 'KEY=first\nKEY=last' ), { KEY: 'last' } );
} );

test( 'strips matching quotes and expands \\n only in double quotes', () => {
	assert.deepEqual(
		load( 'DOUBLE=" a\\nb "\nSINGLE=\' a\\nb \'\nUNMATCHED="a' ),
		{
			DOUBLE: ' a\nb ',
			SINGLE: ' a\\nb ',
			UNMATCHED: '"a',
		}
	);
} );

test( 'skips comments and blank lines, and handles CRLF and extra whitespace', () => {
	assert.deepEqual( load( '# comment\r\n\r\n A = one \r\nB=\r\nC=two\r\n' ), {
		A: 'one',
		B: '',
		C: 'two',
	} );
} );
