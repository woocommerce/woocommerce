/**
 * Uses the GitHub API to find the previous version of a given version.
 *
 * @param {string} version
 * @param {{ github: Octokit, context: { repo: { owner: string, repo: string } } }} options
 * @returns {Promise<string> | null} The previous version.
 */
const findPreviousVersion = async ( version, { github, context } ) => {
  if ( version.endsWith( '-dev' ) || version.endsWith( '-beta.1' ) ) {
    throw new Error( `Version '${ version }' is the first version in the cycle.` );
  }

  // Match all versions in cycle.
  const matchingRef = version.replace( /\.\d+(-.*)?$/, '' );
  var allTags = (
    await github.request(
      'GET /repos/{owner}/{repo}/git/matching-refs/tags/{ref}', {
        owner: context.repo.owner,
        repo: context.repo.repo,
        ref: matchingRef,
      }
    )
  ).data.map( ( t ) => t.ref.replace( 'refs/tags/', '' ) );

  // Filter out unnecessary tags.
  allTags = allTags.filter(
    ( t ) => {
      // If version is -rc.1 or a beta we want betas.
      if ( version.endsWith( '-rc.1' ) || version.includes( '-beta' ) ) {
        return t.includes( '-beta' );
      }

      // If version is .0 (stable) or an RC we want RCs.
      if ( version.endsWith( '.0' ) || version.includes( '-rc' ) ) {
        return t.includes( '-rc' );
      }

      return ! t.includes( '-' );
    }
  );

  if ( 0 === allTags.length) {
    return null;
  }

  // Insert current version in array when necessary.
  if ( ! version.endsWith( '-rc.1' ) && ! version.endsWith( '.0' ) && ! allTags.includes( version ) ) {
    allTags.push( version );
  }

  // Sort tags.
  allTags.sort( (a, b) => Number( a.split( '.' ).at( -1 ) ) - Number( b.split( '.' ).at( -1 ) ) );

  return ( version.endsWith( '-rc.1' ) || version.endsWith( '.0' ) )
    ? allTags.at( -1 )
    : allTags.at( allTags.indexOf( version ) - 1 );
};

/**
 * Reads the `$db_updates` array from a file.
 * @param {string} path
 * @returns {Map<string, string[]>} The `$db_updates` array with version as key and set of callbacks.
 */
const readDbUpdatesFromString = ( fileContent ) => {
    const dbUpdatesMatch = fileContent.match( /\$db_updates\s*=\s*array\s*\((.*?)\);/s );
    const dbUpdatesContent = dbUpdatesMatch[1];

    const versionPattern = new RegExp( `['"](?<version>\\d+\\.\\d+\\.\\d+(?:-.*?)?)['"]\\s*=>\\s*array\\s*\\((?<callbacks>.*?)\\)`, 'gs' );
    const versionMatch = [ ...dbUpdatesContent.matchAll( versionPattern ) ];

    const dbUpdates = new Map();
    for ( const m of versionMatch ) {
        // Strip comments first so a comma inside one (or the comment text itself) isn't mistaken for a callback.
        // Matched in one pass so whichever delimiter occurs first in the text wins; two separate
        // passes would let either style's marker, appearing inside the other's text, eat past it.
        const callbacksWithoutComments = m.groups.callbacks
          .replace( /\/\*[\s\S]*?\*\/|\/\/.*$/gm, '' );

        dbUpdates.set(
          m.groups.version,
          callbacksWithoutComments
            .split( ',' )
            .map( c => c.replace( /['"]/g, '' ) )
            .map( c => c.trim() )
            .filter( c => c.length > 0 )
            .sort()
        );
    }

    return dbUpdates;
};

/**
 * Reads a file from a given ref.
 *
 * @param {string} ref
 * @param {string} path
 * @param {{ github: Octokit, context: { repo: { owner: string, repo: string } } }} options
 * @returns {Promise<string>} The file content.
 */
const readFileFromRef = async ( ref, path, { github, context } ) => {
    const file = await github.rest.repos.getContent(
        {
            owner: context.repo.owner,
            repo: context.repo.repo,
            path,
            ref
        }
    );

    return Buffer.from( file.data.content, 'base64' ).toString();
};

/**
 * Parses a db update key into its components.
 *
 * @param {string} key
 * @returns {{ mainVersion: number, patch: number, suffix: number }}
 */
const parseDbUpdateKey = ( key ) => {
  const m = key.match( /(?<main>\d+\.\d+)\.(?<patch>\d+)(-(?<suffix>\d+))?/ );

  if ( ! m ) {
    throw new Error( `Could not parse db update key '${ key }'.` );
  }

  return {
    mainVersion: Number( m.groups['main'] ),
    patch: parseInt( m.groups['patch'] || 0 ),
    suffix: parseInt( m.groups['suffix'] || 0 ),
  };
};

/**
 * Checks if a db update key is greater than another.
 *
 * @param {string} key1
 * @param {string} key2
 * @returns {boolean} True if key1 is greater than key2.
 */
const dbUpdateKeyGreaterThan = ( key1, key2 ) => {
  const v1 = parseDbUpdateKey( key1 );
  const v2 = parseDbUpdateKey( key2 );

  if ( v1.mainVersion !== v2.mainVersion ) {
    return v1.mainVersion > v2.mainVersion;
  }

  if ( v1.patch !== v2.patch ) {
    return v1.patch > v2.patch;
  }

  return v1.suffix > v2.suffix;
};

/**
 * Performs a check to ensure db updates are correct in a given ref.
 *
 * @param {string} currentRef
 * @param {{ github: Octokit, context: { repo: { owner: string, repo: string } } }} options
 * @returns {Promise<void>}
 */
const run = async ( currentRef, { github, context } ) => {
  // Find version number in ref.
  const version = (
    await readFileFromRef( currentRef, 'plugins/woocommerce/woocommerce.php', { github, context } )
  ).match( /(?<=Version: )(.+)/ )[0];

  if ( version.endsWith( '-dev' ) || version.endsWith( '-beta.1' ) ) {
    console.log( `Skipping db updates check for '-dev' or '-beta.1'.` );
    return;
  }

  // Previous version.
  const previousRef = await findPreviousVersion( version, { github, context } );
  if ( ! previousRef ) {
    console.log( `No previous version for '${ version }'. Skipping db updates check.` );
    return;
  }

  const previousFile = await readFileFromRef( previousRef, 'plugins/woocommerce/includes/class-wc-install.php', { github, context } );
  const previousDbUpdates = readDbUpdatesFromString( previousFile );

  // Read current wc-install.php.
  const currentFile = await readFileFromRef( currentRef, 'plugins/woocommerce/includes/class-wc-install.php', { github, context } );
  const currentDbUpdates = readDbUpdatesFromString( currentFile );

  console.log( `Comparing versions '${ previousRef }' and '${ version }'  (ref: '${ currentRef }').` );

  // Compare db updates.
  const key1 = Array.from( previousDbUpdates.keys() ).pop();
  const key2 = Array.from( currentDbUpdates.keys() ).pop();

  // key2 shouldn't be truly ahead of version.
  if ( dbUpdateKeyGreaterThan( key2.replace( /-.*$/, '' ), version.replace( /-.*$/, '' ) ) ) {
    throw new Error(
      `DB update key '${ key2 }' is ahead of the plugin version '${ version.replace( /-.*$/, '' ) }'.`
    );
  }

  // If the keys are identical, ensure no new callback was added. Removing callbacks is allowed.
  if ( key1 === key2 ) {
    const updates1 = previousDbUpdates.get( key1 );
    const updates2 = currentDbUpdates.get( key2 )

    const newCallbacks = updates2.filter( ( e ) => ! updates1.includes( e ) );

    if ( newCallbacks.length > 0 ) {
      const callbackList = newCallbacks.map( ( c ) => `  - ${ c }` ).join( '\n' );
      // Suggest the version itself when it's above the last key's base; a suffix bump would sort below patch releases shipped in between.
      const [ base1, suffix1 ] = key1.split( '-' );
      const versionBase = version.replace( /-.*$/, '' );
      const suggestedKey = dbUpdateKeyGreaterThan( versionBase, base1 ) ? versionBase : `${ base1 }-${ Number( suffix1 || 0 ) + 1 }`;
      throw new Error( `${ newCallbacks.length } new db update callback(s) were added under key '${ key1 }' in version '${ version }':\n${ callbackList }\nAdd them under a new key instead (e.g. '${ suggestedKey }').` );
    }

    return;
  }

  // If the keys are different, key2 must be > key1.
  if ( ! dbUpdateKeyGreaterThan( key2, key1 ) ) {
    throw new Error(
      `In order to preserve the correct order of db updates, an update key greater than '${ key1 }' is required in version '${ version }'. Found '${ key2 }' instead. An empty array is allowed to skip removed db updates.`
    );
  }

};

module.exports = { readDbUpdatesFromString, run };
