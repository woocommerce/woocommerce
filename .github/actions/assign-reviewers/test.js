/**
 * Checks for assign.js. Plain node, no dependencies:
 *   node .github/actions/assign-reviewers/test.js
 *
 * The glob cases below were all confirmed against minimatch 3.1.2 with
 * { dot: true }, the call the replaced shufo/auto-assign-reviewer-by-files
 * action made. Run this on Linux: path.matchesGlob() is case-insensitive on
 * macOS and Windows, so a case-sensitive pattern passes there when it should
 * not.
 */

const assert = require( 'assert' );
const fs = require( 'fs' );
const os = require( 'os' );
const path = require( 'path' );

const { assignReviewers, undot, matchesAny } = require( './assign.js' );

const workspace = fs.mkdtempSync( path.join( os.tmpdir(), 'assign-reviewers-' ) );
let configs = 0;
const configFile = ( contents ) => {
	const file = path.join( workspace, `config-${ ( configs += 1 ) }.json` );
	fs.writeFileSync( file, JSON.stringify( contents ) );

	return file;
};

const matches = ( pattern, file ) => matchesAny( pattern, [ undot( file ) ] );

const ran = [];
const check = ( name, run ) => ran.push( { name, run } );

/* Glob matching. */

check( 'a wildcard matches a dotfile leaf, as minimatch did with { dot: true }', () => {
	assert.ok( matches( 'packages/js/**/*', 'packages/js/components/.npmrc' ) );
	assert.ok( matches( 'docs/**/*', 'docs/_docu-tools/static/.nojekyll' ) );
} );

check( 'a dot opening a brace alternative still matches', () => {
	// Regression: renaming dots after `{` and `,` broke this pattern.
	const pattern = 'plugins/woocommerce/{.wordpress-org,i18n}/**/*';
	assert.ok( matches( pattern, 'plugins/woocommerce/.wordpress-org/icon-128x128.png' ) );
	assert.ok( matches( pattern, 'plugins/woocommerce/i18n/states.php' ) );
} );

check( 'a brace group of extensions is not treated as a segment boundary', () => {
	// Regression: the fix for the case above must not break this one.
	assert.ok( matches( 'src/**/*{.js,.ts}', 'src/a.js' ) );
	assert.ok( matches( 'src/**/*{.js,.ts}', 'src/.hidden.js' ) );
	assert.ok( ! matches( 'src/**/*{.js,.ts}', 'src/a.css' ) );
} );

check( 'a single star does not cross a directory boundary', () => {
	assert.ok( matches( 'plugins/woocommerce/templates/*', 'plugins/woocommerce/templates/a.php' ) );
	assert.ok( ! matches( 'plugins/woocommerce/templates/*', 'plugins/woocommerce/templates/cart/a.php' ) );
} );

check( 'a double star matches at any depth, including none', () => {
	assert.ok( matches( 'a/**/*', 'a/b' ) );
	assert.ok( matches( 'a/**/*', 'a/b/c/d' ) );
	assert.ok( ! matches( 'a/**/*', 'a' ) );
} );

check( 'nested brace groups expand', () => {
	assert.ok( matches( 'a/{b,{c,d}}/*', 'a/d/e.php' ) );
	assert.ok( ! matches( 'a/{b,{c,d}}/*', 'a/e/f.php' ) );
} );

check( 'the shipped configs still parse and name reviewers', () => {
	const community = path.join( __dirname, '../../project-community-pr-assigner.json' );
	const teams = path.join( __dirname, '../../automate-team-review-assignment-config.json' );

	for ( const file of [ community, teams ] ) {
		const config = JSON.parse( fs.readFileSync( file, 'utf8' ) );
		assert.ok( Object.keys( config ).length, `${ file } is empty` );

		for ( const [ key, value ] of Object.entries( config ) ) {
			for ( const owner of [].concat( value ) ) {
				assert.ok( typeof owner === 'string' && owner, `${ key } does not name a reviewer` );
			}
		}
	}
} );

check( 'Admin Features files route to their feature owners', () => {
	const community = path.join( __dirname, '../../project-community-pr-assigner.json' );
	const config = JSON.parse( fs.readFileSync( community, 'utf8' ) );
	const owners = ( file ) => {
		const matched = Object.keys( config )
			.filter( ( pattern ) => matches( pattern, file ) )
			.flatMap( ( pattern ) => [].concat( config[ pattern ] ) );
		return [ ...new Set( matched ) ];
	};

	const source = 'plugins/woocommerce/src/Admin/Features';
	const tests = 'plugins/woocommerce/tests/php/src/Admin/Features';
	const cases = [
		[ `${ source }/Blueprint/Init.php`, 'somewherewarm' ],
		[ `${ source }/MarketingRecommendations/Init.php`, 'ballade' ],
		[ `${ source }/Navigation/RemovedDeprecated.php`, 'somewherewarm' ],
		[ `${ source }/OnboardingTasks/Init.php`, 'rubik' ],
		[ `${ source }/PaymentGatewaySuggestions/Init.php`, 'moltres' ],
		[ `${ source }/ProductBlockEditor/ProductTemplates/SectionInterface.php`, 'kirigami' ],
		[ `${ source }/ShippingPartnerSuggestions/ShippingPartnerSuggestions.php`, 'escargot' ],
		[ `${ source }/Fulfillments/FulfillmentsController.php`, 'escargot' ],
		[ `${ source }/Fulfillments/deep/Nested.php`, 'escargot' ],
		[ `${ source }/Features.php`, 'rubik' ],
		[ `${ source }/LaunchYourStore.php`, 'rubik' ],
		[ `${ source }/Onboarding.php`, 'rubik' ],
		[ `${ source }/TransientNotices.php`, 'somewherewarm' ],
		[ `${ tests }/Analytics/FeatureEnabledTest.php`, 'ventures' ],
		[ `${ tests }/Blueprint/InitTest.php`, 'somewherewarm' ],
		[ `${ tests }/OnboardingTasks/DeprecatedExtendedTaskTest.php`, 'rubik' ],
		[ `${ tests }/ShippingPartnerSuggestions/DefaultShippingPartnersTest.php`, 'escargot' ],
		[ `${ tests }/Fulfillments/FulfillmentsControllerTest.php`, 'escargot' ],
	];

	for ( const [ file, owner ] of cases ) {
		assert.deepStrictEqual( owners( file ), [ owner ], `${ file } should route only to ${ owner }` );
	}
} );

check( 'UCP and Abilities files route to big-ocean, the rest of the Store API to rubik', () => {
	const community = path.join( __dirname, '../../project-community-pr-assigner.json' );
	const config = JSON.parse( fs.readFileSync( community, 'utf8' ) );
	const owners = ( file ) => {
		const matched = Object.keys( config )
			.filter( ( pattern ) => matches( pattern, file ) )
			.flatMap( ( pattern ) => [].concat( config[ pattern ] ) );
		return [ ...new Set( matched ) ];
	};

	const source = 'plugins/woocommerce/src';
	const tests = 'plugins/woocommerce/tests/php/src';
	const cases = [
		[ `${ source }/StoreApi/Routes/V1/Ucp/Carts.php`, 'big-ocean' ],
		[ `${ source }/StoreApi/Schemas/V1/Ucp/UcpCartSchema.php`, 'big-ocean' ],
		[ `${ source }/StoreApi/Utilities/Ucp/CartMapper.php`, 'big-ocean' ],
		[ `${ source }/StoreApi/Utilities/UcpUtils.php`, 'big-ocean' ],
		[ `${ source }/Internal/Ucp/Bootstrap.php`, 'big-ocean' ],
		[ `${ source }/Abilities/AbilitiesRegistry.php`, 'big-ocean' ],
		[ `${ source }/Internal/Abilities/REST/Controller.php`, 'big-ocean' ],
		[ `${ source }/Internal/AbilitiesApi/AbilitiesClient.php`, 'big-ocean' ],
		[ `${ source }/StoreApi/StoreApi.php`, 'rubik' ],
		[ `${ source }/StoreApi/Exceptions/RouteException.php`, 'rubik' ],
		[ `${ source }/StoreApi/Routes/RouteInterface.php`, 'rubik' ],
		[ `${ source }/StoreApi/Routes/V1/Cart.php`, 'rubik' ],
		[ `${ source }/StoreApi/Routes/V1/AI/Middleware.php`, 'rubik' ],
		[ `${ source }/StoreApi/Schemas/V1/CartSchema.php`, 'rubik' ],
		[ `${ source }/StoreApi/Utilities/CartController.php`, 'rubik' ],
		[ `${ tests }/Internal/Ucp/BootstrapTest.php`, 'big-ocean' ],
		[ `${ tests }/Internal/AbilitiesApi/AbilitiesClientTest.php`, 'big-ocean' ],
	];

	for ( const [ file, owner ] of cases ) {
		assert.deepStrictEqual( owners( file ), [ owner ], `${ file } should route only to ${ owner }` );
	}

	// Every Blocks test also routes to kirigami.
	const blocksCases = [
		[ `${ tests }/Blocks/StoreApi/Routes/UcpCatalog.php`, 'big-ocean' ],
		[ `${ tests }/Blocks/StoreApi/Routes/Ucp/CatalogReachabilityTest.php`, 'big-ocean' ],
		[ `${ tests }/Blocks/StoreApi/Routes/Cart.php`, 'rubik' ],
		[ `${ tests }/Blocks/StoreApi/Formatters/MoneyFormatter.php`, 'rubik' ],
	];

	for ( const [ file, owner ] of blocksCases ) {
		assert.deepStrictEqual( owners( file ).sort(), [ owner, 'kirigami' ].sort(), `${ file } should route to ${ owner } and kirigami` );
	}
} );

/* Requesting the reviews. */

const run = async ( { config, mode = 'changed-files', changed = [], requestReviewers, membership = {}, hiddenTeams = [] } ) => {
	const calls = [], warnings = [];
	let failed = null;

	process.env.CONFIG_FILE = config;
	process.env.MODE = mode;

	const github = {
		paginate: async () => changed.map( ( filename ) => ( { filename } ) ),
		rest: {
			pulls: {
				listFiles() {},
				requestReviewers: async ( body ) => {
					calls.push( { reviewers: body.reviewers, team_reviewers: body.team_reviewers } );

					if ( requestReviewers ) {
						await requestReviewers( body );
					}
				},
			},
			teams: {
				// `membership` maps a team slug to the state the API reports, or to a
				// status code the lookup should fail with. An absent slug is a 404.
				getMembershipForUserInOrg: async ( { team_slug: team } ) => {
					const state = membership[ team ];

					if ( typeof state !== 'string' ) {
						reject( state ?? 404, `lookup says ${ state ?? 404 }` );
					}

					return { data: { state } };
				},
				getByName: async ( { team_slug: team } ) => {
					if ( hiddenTeams.includes( team ) ) {
						reject( 404, 'Not Found' );
					}
				},
			},
		},
	};

	await assignReviewers( {
		github,
		context: {
			repo: { owner: 'woocommerce', repo: 'woocommerce' },
			payload: { pull_request: { number: 1, user: { login: 'alice' } } },
		},
		core: { info() {}, warning: ( m ) => warnings.push( m ), setFailed: ( m ) => { failed = m; } },
	} );

	return { calls, warnings, failed };
};

const reject = ( status, message ) => {
	const error = new Error( message );
	error.status = status;

	throw error;
};

const routing = configFile( { 'a/**/*': [ 'rubik', '@Alice' ], 'b/**/*': 'ballade' } );

check( 'a key may name several reviewers, and the author is never one of them', async () => {
	// `@Alice` is the author `alice`; GitHub logins are case-insensitive.
	const { calls, failed } = await run( { config: routing, changed: [ 'a/x.js' ] } );
	assert.deepStrictEqual( calls, [ { reviewers: [], team_reviewers: [ 'rubik' ] } ] );
	assert.strictEqual( failed, null );
} );

check( 'nothing matched asks for nothing and does not fail', async () => {
	const { calls, failed } = await run( { config: routing, changed: [ 'unrouted/z.txt' ] } );
	assert.strictEqual( calls.length, 0 );
	assert.strictEqual( failed, null );
} );

check( 'a rejected batch is retried one reviewer at a time', async () => {
	const { calls, failed } = await run( {
		config: routing,
		changed: [ 'a/x.js', 'b/y.js' ],
		requestReviewers: ( { team_reviewers: requested } ) =>
			requested.length > 1 && reject( 422, 'batch rejected' ),
	} );

	assert.deepStrictEqual( calls.slice( 1 ), [
		{ reviewers: undefined, team_reviewers: [ 'rubik' ] },
		{ reviewers: undefined, team_reviewers: [ 'ballade' ] },
	] );
	assert.strictEqual( failed, null, 'both retries landed, so stay green' );
} );

check( 'a retry that fails for another reason still fails the job', async () => {
	// The first retry landing must not hide the second one being dropped.
	let attempts = 0;

	const { failed } = await run( {
		config: routing,
		changed: [ 'a/x.js', 'b/y.js' ],
		requestReviewers: () => {
			attempts += 1;

			if ( attempts === 1 ) {
				reject( 422, 'batch rejected' );
			}

			if ( attempts === 3 ) {
				reject( 403, 'rate limited' );
			}
		},
	} );

	assert.match( failed, /ballade/ );
} );

check( 'a reviewer the API will not accept fails the job and is named', async () => {
	const { failed } = await run( {
		config: routing,
		changed: [ 'b/y.js' ],
		requestReviewers: () => reject( 422, 'no such team' ),
	} );

	assert.match( failed, /ballade/ );
	assert.match( failed, /check the config/ );
} );

check( 'a batch failure that is not a rejected reviewer is not asked again', async () => {
	// Only a 422 can be narrowed down to one entry. Asking again after a 403
	// spends the rate limit to be told the same thing once per reviewer.
	let attempts = 0;

	await assert.rejects(
		() => run( {
			config: routing,
			changed: [ 'a/x.js', 'b/y.js' ],
			requestReviewers: () => {
				attempts += 1;
				reject( 403, 'rate limited' );
			},
		} ),
		/rate limited/
	);

	assert.strictEqual( attempts, 1, 'only the batch is attempted' );
} );

const teamRouting = configFile( { rubik: 'rubik', ballade: 'ballade' } );

check( 'author-team asks the teams the author belongs to', async () => {
	const { calls, failed } = await run( {
		config: teamRouting,
		mode: 'author-team',
		membership: { rubik: 'active' },
	} );

	assert.deepStrictEqual( calls, [ { reviewers: [], team_reviewers: [ 'rubik' ] } ] );
	assert.strictEqual( failed, null );
} );

check( 'a pending team membership is not a membership', async () => {
	const { calls, failed } = await run( {
		config: teamRouting,
		mode: 'author-team',
		membership: { rubik: 'pending' },
	} );

	assert.strictEqual( calls.length, 0 );
	assert.strictEqual( failed, null );
} );

check( 'a membership lookup that fails for any other reason fails the job', async () => {
	// An expired token answers 401 to every team, which used to look exactly
	// like an author who is on none of them.
	const { calls, failed } = await run( {
		config: teamRouting,
		mode: 'author-team',
		membership: { rubik: 401, ballade: 401 },
	} );

	assert.strictEqual( calls.length, 0 );
	assert.match( failed, /Could not read alice's membership/ );
} );

check( 'an author on none of the teams asks for nothing and does not fail', async () => {
	const { calls, failed } = await run( { config: teamRouting, mode: 'author-team' } );

	assert.strictEqual( calls.length, 0 );
	assert.strictEqual( failed, null );
} );

check( 'a team the token cannot see fails the job', async () => {
	const { failed } = await run( {
		config: teamRouting,
		mode: 'author-team',
		membership: { rubik: 'active' },
		hiddenTeams: [ 'ballade' ],
	} );

	assert.match( failed, /Could not read the team ballade/ );
} );

check( 'a config that is not an object map is refused', async () => {
	const file = path.join( workspace, 'not-a-map.json' );

	for ( const contents of [ '"rubik"', '[ "rubik" ]', 'null', '42' ] ) {
		fs.writeFileSync( file, contents );

		await assert.rejects(
			() => run( { config: file, changed: [ 'a/x.js' ] } ),
			/must be a JSON object/,
			`${ contents } should be rejected`
		);
	}
} );

check( 'a malformed config value names the offending key', async () => {
	for ( const value of [ null, '', [], { team: 'rubik' } ] ) {
		await assert.rejects(
			() => run( { config: configFile( { 'a/**/*': value } ), changed: [ 'a/x.js' ] } ),
			/Config key 'a\/\*\*\/\*' does not name a reviewer/,
			`${ JSON.stringify( value ) } should be rejected`
		);
	}
} );

/* Runner. */

( async () => {
	let failures = 0;

	for ( const { name, run: body } of ran ) {
		try {
			await body();
			console.log( `ok    ${ name }` );
		} catch ( error ) {
			failures += 1;
			console.log( `FAIL  ${ name }\n      ${ error.message.split( '\n' )[ 0 ] }` );
		}
	}

	fs.rmSync( workspace, { recursive: true, force: true } );
	console.log( failures ? `\n${ failures } of ${ ran.length } failed` : `\nall ${ ran.length } checks passed` );
	process.exit( failures ? 1 : 0 );
} )();
