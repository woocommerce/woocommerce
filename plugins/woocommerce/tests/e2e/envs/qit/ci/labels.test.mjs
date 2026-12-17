/**
 * External dependencies
 */
import assert from 'node:assert/strict';
import { execFileSync, spawnSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, symlinkSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { test } from 'node:test';

/**
 * Internal dependencies
 */
import { computeLabels, VERSION_FLOOR } from './labels.mjs';

const SHA = '0123abcdef4567890123abcdef4567890123abcd';
const TRUNK = 'refs/heads/trunk';

const release = ( version ) => `refs/heads/release/${ version }`;
const tag = ( version ) => `refs/tags/${ version }`;

test( 'the floor is 11.5', () => {
	assert.equal( VERSION_FLOOR, '11.5' );
} );

test( 'trunk publishes nightly and ignores the stable version', () => {
	for ( const stableVersion of [
		undefined,
		'',
		'not a version',
		'11.5.2',
	] ) {
		assert.deepEqual(
			computeLabels( {
				ref: TRUNK,
				sha: SHA,
				packageVersion: '11.6.0-dev',
				stableVersion,
			} ),
			[ 'nightly' ]
		);
	}
} );

// The Manager resolves a beta or RC such as 11.5.0-rc.1 to 11.5 and falls back to nightly when 11.5 is missing.
test( 'before its line has a final tag, a release branch also moves x.y, whatever the stable version', () => {
	for ( const lineRelease of [ undefined, '' ] ) {
		for ( const stableVersion of [ undefined, '11.4.3', '11.6.0' ] ) {
			assert.deepEqual(
				computeLabels( {
					ref: release( '11.5' ),
					sha: SHA,
					packageVersion: '11.5.0',
					stableVersion,
					lineRelease,
				} ),
				[ '11.5-rc-0123abc', '11.5' ]
			);
		}
	}
} );

test( 'once its line has a final tag, a release branch publishes only its candidate', () => {
	for ( const lineRelease of [ '11.5.0', '11.5.3', '11.5.10' ] ) {
		assert.deepEqual(
			computeLabels( {
				ref: release( '11.5' ),
				sha: SHA,
				packageVersion: '11.5.1',
				stableVersion: '11.5.0',
				lineRelease,
			} ),
			[ '11.5-rc-0123abc' ]
		);
	}
} );

test( 'a release tag ignores the line release, which only release branches read', () => {
	assert.deepEqual(
		computeLabels( {
			ref: tag( '11.5.2' ),
			sha: SHA,
			packageVersion: '11.5.2',
			stableVersion: '11.4.3',
			lineRelease: 'not a tag',
		} ),
		[ '11.5' ]
	);
} );

test( 'a release branch ignores a prerelease suffix in package.json', () => {
	assert.deepEqual(
		computeLabels( {
			ref: release( '11.6' ),
			sha: SHA,
			packageVersion: '11.6.0-rc.1',
		} ),
		[ '11.6-rc-0123abc', '11.6' ]
	);
} );

test( 'a release tag publishes x.y', () => {
	assert.deepEqual(
		computeLabels( {
			ref: tag( '11.5.0' ),
			sha: SHA,
			packageVersion: '11.5.0',
			stableVersion: '11.4.3',
		} ),
		[ '11.5' ]
	);
} );

test( 'a release tag of the stable line also publishes latest', () => {
	assert.deepEqual(
		computeLabels( {
			ref: tag( '11.6.2' ),
			sha: SHA,
			packageVersion: '11.6.2',
			stableVersion: '11.6.2',
		} ),
		[ '11.6', 'latest' ]
	);
} );

// Point releases often tag a commit whose package.json still has the previous patch (11.1.3 has 11.1.2).
test( 'a release tag publishes its line when package.json lags a patch behind', () => {
	assert.deepEqual(
		computeLabels( {
			ref: tag( '11.6.3' ),
			sha: SHA,
			packageVersion: '11.6.2',
			stableVersion: '11.6.3',
		} ),
		[ '11.6', 'latest' ]
	);
} );

test( 'a release tag older than the stable line does not publish latest', () => {
	assert.deepEqual(
		computeLabels( {
			ref: tag( '11.5.4' ),
			sha: SHA,
			packageVersion: '11.5.4',
			stableVersion: '11.6.0',
		} ),
		[ '11.5' ]
	);
} );

test( 'versions compare numerically: 11.10 is above 11.9 and the floor', () => {
	assert.deepEqual(
		computeLabels( {
			ref: tag( '11.10.0' ),
			sha: SHA,
			packageVersion: '11.10.0',
			stableVersion: '11.9.2',
		} ),
		[ '11.10' ]
	);
	assert.deepEqual(
		computeLabels( {
			ref: tag( '11.10.0' ),
			sha: SHA,
			packageVersion: '11.10.0',
			stableVersion: '11.10.0',
		} ),
		[ '11.10', 'latest' ]
	);
	assert.deepEqual(
		computeLabels( {
			ref: release( '11.10' ),
			sha: SHA,
			packageVersion: '11.10.0',
			lineRelease: '11.10.0',
		} ),
		[ '11.10-rc-0123abc' ]
	);
	assert.deepEqual(
		computeLabels( {
			ref: TRUNK,
			sha: SHA,
			packageVersion: '11.10.0-dev',
		} ),
		[ 'nightly' ]
	);
} );

test( 'the stable line matches on major.minor, not as a prefix', () => {
	assert.deepEqual(
		computeLabels( {
			ref: tag( '11.10.0' ),
			sha: SHA,
			packageVersion: '11.10.0',
			stableVersion: '11.1.0',
		} ),
		[ '11.10' ]
	);
} );

test( 'a new major is above the floor though its minor is below 5', () => {
	assert.deepEqual(
		computeLabels( {
			ref: tag( '12.0.0' ),
			sha: SHA,
			packageVersion: '12.0.0',
			stableVersion: '12.0.0',
		} ),
		[ '12.0', 'latest' ]
	);
	assert.deepEqual(
		computeLabels( {
			ref: TRUNK,
			sha: SHA,
			packageVersion: '12.0.0-dev',
		} ),
		[ 'nightly' ]
	);
} );

test( 'the stable line matches on the major too', () => {
	assert.deepEqual(
		computeLabels( {
			ref: tag( '11.6.0' ),
			sha: SHA,
			packageVersion: '11.6.0',
			stableVersion: '12.6.0',
		} ),
		[ '11.6' ]
	);
} );

const refusals = [
	[
		'a branch other than trunk or release/x.y',
		{ ref: 'refs/heads/feature/qit' },
		/refs\/heads\/feature\/qit/,
	],
	[
		'a pre-release tag',
		{ ref: tag( '11.6.0-rc.1' ), packageVersion: '11.6.0' },
		/refs\/tags\/11\.6\.0-rc\.1/,
	],
	[
		'a tag without a patch',
		{ ref: tag( '11.6' ), packageVersion: '11.6.0' },
		/refs\/tags\/11\.6"/,
	],
	[
		'a tag on another line than package.json',
		{ ref: tag( '11.7.0' ), packageVersion: '11.6.2' },
		/refs\/tags\/11\.7\.0.*11\.6\.2/,
	],
	[
		'a tag below the floor',
		{
			ref: tag( '11.4.3' ),
			packageVersion: '11.4.3',
			stableVersion: '11.5.0',
		},
		/11\.4.*11\.5/,
	],
	[
		'a tag run without the stable version',
		{ ref: tag( '11.6.0' ), stableVersion: undefined },
		/stable version/,
	],
	[
		'a tag run with an empty stable version',
		{ ref: tag( '11.6.0' ), stableVersion: '' },
		/stable version/,
	],
	[
		'a stable version jq printed as null',
		{ ref: tag( '11.6.0' ), stableVersion: 'null' },
		/null/,
	],
	[
		'a stable version without a minor',
		{ ref: tag( '11.6.0' ), stableVersion: '11' },
		/"11"/,
	],
	[ 'a pull request ref', { ref: 'refs/pull/1/merge' }, /refs\/pull/ ],
	[
		'a release branch without a minor',
		{ ref: release( '11' ) },
		/release\/11/,
	],
	[
		'a release branch with a patch',
		{ ref: release( '11.6.1' ) },
		/release\/11\.6\.1/,
	],
	[ 'a missing ref', { ref: undefined }, /ref/ ],
	[
		'a release branch whose x.y is not package.json’s',
		{ ref: release( '11.6' ), packageVersion: '11.7.0' },
		/release\/11\.6.*11\.7\.0/,
	],
	[
		'a missing package version',
		{ packageVersion: undefined },
		/package version/,
	],
	[
		'a package version without a patch',
		{ packageVersion: '11.6' },
		/11\.6/,
	],
	[
		'a package version that is not a version',
		{ packageVersion: 'trunk' },
		/trunk/,
	],
	[
		'trunk below the floor',
		{ ref: TRUNK, packageVersion: '11.4.0-dev' },
		/11\.4.*11\.5/,
	],
	[
		'a release branch below the floor',
		{
			ref: release( '11.4' ),
			packageVersion: '11.4.1',
			stableVersion: '11.5.0',
		},
		/11\.4.*11\.5/,
	],
	[
		'10.99, below the floor though its minor is above 5',
		{ ref: release( '10.99' ), packageVersion: '10.99.0' },
		/10\.99.*11\.5/,
	],
	[
		'a release branch of another major',
		{ ref: release( '12.6' ), packageVersion: '11.6.0' },
		/release\/12\.6.*11\.6\.0/,
	],
	[
		'a line release of another line',
		{ lineRelease: '11.5.2' },
		/11\.5\.2.*11\.6/,
	],
	[
		'a line release of another major',
		{ lineRelease: '12.6.0' },
		/12\.6\.0.*11\.6/,
	],
	[
		'a line release of another line with the same prefix',
		{ lineRelease: '11.60.0' },
		/11\.60\.0/,
	],
	[
		'a pre-release as the line release',
		{ lineRelease: '11.6.0-rc.1' },
		/11\.6\.0-rc\.1/,
	],
	[
		'a line release given as a ref',
		{ lineRelease: 'refs/tags/11.6.0' },
		/refs\/tags\/11\.6\.0/,
	],
	[ 'a sha that is not hex', { sha: 'zzzzzzz123' }, /zzzzzzz123/ ],
	[ 'a sha shorter than 7', { sha: 'abc1234'.slice( 0, 6 ) }, /abc123/ ],
	[ 'a missing sha', { sha: undefined }, /sha/ ],
];

for ( const [ name, input, message ] of refusals ) {
	test( `refuses ${ name }`, () => {
		assert.throws(
			() =>
				computeLabels( {
					ref: release( '11.6' ),
					sha: SHA,
					packageVersion: '11.6.0',
					stableVersion: '11.5.2',
					...input,
				} ),
			message
		);
	} );
}

const LABELS_CLI = path.join( import.meta.dirname, 'labels.mjs' );

test( 'the CLI prints the labels for this branch’s package.json', () => {
	const output = execFileSync( process.execPath, [ LABELS_CLI, TRUNK, SHA ], {
		encoding: 'utf-8',
	} );
	assert.equal( output, 'nightly\n' );
} );

test( 'the CLI prints a release branch’s labels, before and after its line has a final tag', () => {
	const { version } = JSON.parse(
		readFileSync(
			path.resolve( import.meta.dirname, '../../../../../package.json' ),
			'utf-8'
		)
	);
	const line = version.split( '.' ).slice( 0, 2 ).join( '.' );
	const before = execFileSync(
		process.execPath,
		[ LABELS_CLI, release( line ), SHA, '', '' ],
		{ encoding: 'utf-8' }
	);
	assert.equal( before, `${ line }-rc-0123abc\n${ line }\n` );
	const after = execFileSync(
		process.execPath,
		[ LABELS_CLI, release( line ), SHA, '', `${ line }.0` ],
		{ encoding: 'utf-8' }
	);
	assert.equal( after, `${ line }-rc-0123abc\n` );
} );

test( 'the CLI refuses through a symlinked path too', () => {
	const linkDir = mkdtempSync( path.join( tmpdir(), 'qit-labels-test-' ) );
	try {
		const linkPath = path.join( linkDir, 'labels.mjs' );
		symlinkSync( LABELS_CLI, linkPath );
		const result = spawnSync(
			process.execPath,
			[ linkPath, 'refs/heads/feature/qit', SHA ],
			{ encoding: 'utf-8' }
		);
		assert.equal( result.status, 1 );
		assert.match( result.stderr, /labels: .*refs\/heads\/feature\/qit/ );
	} finally {
		rmSync( linkDir, { recursive: true, force: true } );
	}
} );

test( 'the CLI exits non-zero with the reason on a refusal', () => {
	const result = spawnSync(
		process.execPath,
		[ LABELS_CLI, 'refs/heads/feature/qit', SHA ],
		{ encoding: 'utf-8' }
	);
	assert.equal( result.status, 1 );
	assert.equal( result.stdout, '' );
	assert.match( result.stderr, /labels: .*refs\/heads\/feature\/qit/ );
} );
