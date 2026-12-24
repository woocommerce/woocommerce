/**
 * Computes the labels CI publishes the QIT test packages under, in publish order.
 *
 * Usage, from anywhere: node labels.mjs <ref> <sha> [<WordPress.org stable version>] [<newest final tag of the line>]
 * Only release tags read the stable version, and only release branches the newest final tag (empty when none).
 * Prints one label per line, or exits non-zero with the reason.
 */

/**
 * External dependencies
 */
import { readFileSync, realpathSync } from 'node:fs';
import path from 'node:path';

// The oldest WooCommerce line CI publishes for. Raise it when QIT stops running an older line from these packages.
export const VERSION_FLOOR = '11.5';

const PACKAGE_JSON_PATH = path.resolve(
	import.meta.dirname,
	'../../../../../package.json'
);

const NUMBER = '(0|[1-9]\\d*)';
const RELEASE_REF = new RegExp(
	`^refs/heads/release/${ NUMBER }\\.${ NUMBER }$`
);
const PACKAGE_VERSION = new RegExp(
	`^${ NUMBER }\\.${ NUMBER }\\.${ NUMBER }(-[0-9A-Za-z.-]+)?$`
);
const RELEASE_TAG = new RegExp(
	`^refs/tags/${ NUMBER }\\.${ NUMBER }\\.${ NUMBER }$`
);
const RELEASE_VERSION = new RegExp(
	`^${ NUMBER }\\.${ NUMBER }\\.${ NUMBER }$`
);
const STABLE_VERSION = new RegExp(
	`^${ NUMBER }\\.${ NUMBER }(\\.${ NUMBER })?$`
);
const SHA = /^[0-9a-f]{7,64}$/;

const quote = ( value ) => JSON.stringify( value ) ?? String( value );

const toLine = ( major, minor ) => ( {
	major: Number( major ),
	minor: Number( minor ),
	name: `${ major }.${ minor }`,
} );

const isSameLine = ( a, b ) => a.major === b.major && a.minor === b.minor;

const isBelow = ( line, floor ) =>
	line.major < floor.major ||
	( line.major === floor.major && line.minor < floor.minor );

/**
 * The labels to publish, in order: `nightly` for trunk; `x.y-rc-<sha7>` for `release/x.y`, then `x.y` until the line
 * has a final tag; `x.y`, then `latest` when x.y is the WordPress.org stable line, for the release tag `x.y.z`.
 * Pre-release tags publish nothing.
 *
 * @param {Object} input
 * @param {string} input.ref            The Git ref the run is on.
 * @param {string} input.sha            The commit the packages were built from.
 * @param {string} input.packageVersion The `version` in plugins/woocommerce/package.json.
 * @param {string} input.stableVersion  WooCommerce's stable version on WordPress.org; only release tags read it.
 * @param {string} input.lineRelease    The newest final `x.y.z` tag of the branch's line, or empty when it has none;
 *                                      only release branches read it.
 * @return {string[]} The labels.
 * @throws {Error} When nothing may be published.
 */
export const computeLabels = ( {
	ref,
	sha,
	packageVersion,
	stableVersion,
	lineRelease,
} ) => {
	const releaseMatch = RELEASE_REF.exec( ref ?? '' );
	const tagMatch = RELEASE_TAG.exec( ref ?? '' );
	if ( ref !== 'refs/heads/trunk' && ! releaseMatch && ! tagMatch ) {
		throw new Error(
			`publishes only from refs/heads/trunk, refs/heads/release/<x.y> or a release tag refs/tags/<x.y.z>, not ref ${ quote( ref ) }.`
		);
	}
	if ( ! SHA.test( sha ?? '' ) ) {
		throw new Error(
			`the sha must be at least 7 lowercase hex characters, not ${ quote( sha ) }.`
		);
	}

	const versionMatch = PACKAGE_VERSION.exec( packageVersion ?? '' );
	if ( ! versionMatch ) {
		throw new Error(
			`the package version must be X.Y.Z with an optional suffix, not ${ quote( packageVersion ) }.`
		);
	}
	const line = toLine( versionMatch[ 1 ], versionMatch[ 2 ] );

	// Only the line must match: point-release tags often keep the previous patch in package.json.
	const refMatch = releaseMatch ?? tagMatch;
	if (
		refMatch &&
		! isSameLine( toLine( refMatch[ 1 ], refMatch[ 2 ] ), line )
	) {
		throw new Error(
			`${ ref } does not match the package version ${ packageVersion }.`
		);
	}

	const [ floorMajor, floorMinor ] = VERSION_FLOOR.split( '.' );
	if ( isBelow( line, toLine( floorMajor, floorMinor ) ) ) {
		throw new Error(
			`${ line.name } is below the floor ${ VERSION_FLOOR }: CI publishes nothing for it.`
		);
	}

	if ( releaseMatch ) {
		const candidate = `${ line.name }-rc-${ sha.slice( 0, 7 ) }`;
		if ( ! lineRelease ) {
			return [ candidate, line.name ];
		}
		const lineReleaseMatch = RELEASE_VERSION.exec( lineRelease );
		if (
			! lineReleaseMatch ||
			! isSameLine(
				toLine( lineReleaseMatch[ 1 ], lineReleaseMatch[ 2 ] ),
				line
			)
		) {
			throw new Error(
				`the line's newest release ${ quote( lineRelease ) } is not a final ${ line.name }.Z tag.`
			);
		}
		return [ candidate ];
	}
	if ( ! tagMatch ) {
		return [ 'nightly' ];
	}

	const stableMatch = STABLE_VERSION.exec( stableVersion ?? '' );
	if ( ! stableMatch ) {
		throw new Error(
			`the WordPress.org stable version must be X.Y or X.Y.Z, not ${ quote( stableVersion ) }.`
		);
	}

	const labels = [ line.name ];
	if ( isSameLine( line, toLine( stableMatch[ 1 ], stableMatch[ 2 ] ) ) ) {
		labels.push( 'latest' );
	}
	return labels;
};

const readPackageVersion = () =>
	JSON.parse( readFileSync( PACKAGE_JSON_PATH, 'utf-8' ) ).version;

// Node resolves symlinks in import.meta.filename but not in argv, so compare real paths or a symlinked run does nothing.
if (
	process.argv[ 1 ] &&
	realpathSync( process.argv[ 1 ] ) === import.meta.filename
) {
	const [ ref, sha, stableVersion, lineRelease ] = process.argv.slice( 2 );
	try {
		const labels = computeLabels( {
			ref,
			sha,
			packageVersion: readPackageVersion(),
			stableVersion,
			lineRelease,
		} );
		process.stdout.write( `${ labels.join( '\n' ) }\n` );
	} catch ( error ) {
		console.error( `labels: ${ error.message }` );
		process.exit( 1 );
	}
}
