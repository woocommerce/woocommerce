/**
 * Internal dependencies
 */
import { cases, getRecorded, haveSameInputs } from './helpers/parity';

// Jest runs in Node, whose APIs the blocks' types don't declare.
declare const __dirname: string;
const { readFileSync } = jest.requireActual< {
	readFileSync: ( path: string, encoding: 'utf8' ) => string;
} >( 'fs' );

const SECTIONS = {
	Covered: 'computed',
	"Can't tell": 'cant-tell',
} as const;

/**
 * The case IDs each section of the coverage statement lists.
 *
 * @return The IDs, by the expectation of the section that lists them.
 */
const getListedCases = (): Record< string, Set< string > > => {
	const listed: Record< string, Set< string > > = {
		computed: new Set(),
		'cant-tell': new Set(),
	};
	let section: string | undefined;
	for ( const line of readFileSync(
		`${ __dirname }/README.md`,
		'utf8'
	).split( '\n' ) ) {
		if ( line.startsWith( '## ' ) ) {
			section = SECTIONS[ line.slice( 3 ) as keyof typeof SECTIONS ];
		}
		const ids = line.match( /^- .*Cases: (.*)$/ )?.[ 1 ];
		if ( section && ids ) {
			for ( const [ , id ] of ids.matchAll( /`([^`]+)`/g ) ) {
				listed[ section ].add( id );
			}
		}
	}
	return listed;
};

describe( 'the coverage statement', () => {
	const listed = getListedCases();

	it( 'lists each case in the section of its expectation, and only there', () => {
		for ( const { id, expect: expectation } of cases ) {
			expect( {
				id,
				computed: listed.computed.has( id ),
				'cant-tell': listed[ 'cant-tell' ].has( id ),
			} ).toEqual( {
				id,
				computed: expectation === 'computed',
				'cant-tell': expectation === 'cant-tell',
			} );
		}
	} );

	it( "lists no case the case file doesn't have", () => {
		const ids = new Set( cases.map( ( { id } ) => id ) );
		expect(
			[ ...listed.computed, ...listed[ 'cant-tell' ] ].filter(
				( id ) => ! ids.has( id )
			)
		).toEqual( [] );
	} );

	it( "has each case that can't tell expect a value the logic can't tell", () => {
		expect(
			cases
				.filter(
					( parityCase ) =>
						parityCase.expect === 'cant-tell' &&
						! parityCase.changes.some( ( { cantTell } ) =>
							cantTell.some( ( name ) => name !== 'items' )
						)
				)
				.map( ( { id } ) => id )
		).toEqual( [] );
	} );

	it( 'has the cases of a group give the logic the same inputs', () => {
		expect(
			cases
				.filter( ( parityCase ) => {
					const first = cases.find(
						( other ) =>
							parityCase.group !== undefined &&
							other.group === parityCase.group
					);
					return (
						first !== undefined &&
						! haveSameInputs(
							getRecorded( first ),
							getRecorded( parityCase ),
							0,
							parityCase.changes.length
						)
					);
				} )
				.map( ( { id } ) => id )
		).toEqual( [] );
	} );
} );
