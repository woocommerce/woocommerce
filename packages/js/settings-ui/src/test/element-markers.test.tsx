/**
 * External dependencies
 */
import { createElement } from '@wordpress/element';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import type { Root } from 'react-dom/client';
import type { ReactNode } from 'react';

jest.mock( '@wordpress/admin-ui', () => ( {
	NavigableRegion: ( {
		children,
		className,
	}: {
		children: ReactNode;
		className?: string;
	} ) => <div className={ className }>{ children }</div>,
} ) );

/**
 * Internal dependencies
 */
import {
	FIELD_ID_ATTRIBUTE,
	GROUP_ID_ATTRIBUTE,
	markSettingsElements,
} from '../element-markers';
import { SettingsUIPage } from '../settings-ui-page';
import type { SettingsUISchema } from '../types';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const createForm = ( fieldsPerGroup: number[] ) => {
	const container = document.createElement( 'div' );
	container.innerHTML = fieldsPerGroup
		.map(
			( count ) =>
				`<div class="dataforms-layouts-card__field">${ '<div class="dataforms-layouts-regular__field"></div>'.repeat(
					count
				) }</div>`
		)
		.join( '' );
	return container;
};

const getIds = ( container: Element, attribute: string ) =>
	Array.from( container.querySelectorAll( `[${ attribute }]` ) ).map(
		( element ) => element.getAttribute( attribute )
	);

describe( 'markSettingsElements', () => {
	it( 'marks the groups and their fields in the order they are drawn', () => {
		const container = createForm( [ 2, 1 ] );

		markSettingsElements( container, [
			{ id: 'first', fieldIds: [ 'option_a', 'option_b' ] },
			{ id: 'second', fieldIds: [ 'option_c' ] },
		] );

		expect( getIds( container, GROUP_ID_ATTRIBUTE ) ).toEqual( [
			'first',
			'second',
		] );
		expect( getIds( container, FIELD_ID_ATTRIBUTE ) ).toEqual( [
			'option_a',
			'option_b',
			'option_c',
		] );
	} );

	it( 'leaves a group unmarked, and removes its old marks, when its fields do not add up', () => {
		const container = createForm( [ 2, 1 ] );
		markSettingsElements( container, [
			{ id: 'first', fieldIds: [ 'option_a', 'option_b' ] },
			{ id: 'second', fieldIds: [ 'option_c' ] },
		] );

		markSettingsElements( container, [
			{ id: 'first', fieldIds: [ 'option_a' ] },
			{ id: 'second', fieldIds: [ 'option_c' ] },
		] );

		expect( getIds( container, GROUP_ID_ATTRIBUTE ) ).toEqual( [
			'second',
		] );
		expect( getIds( container, FIELD_ID_ATTRIBUTE ) ).toEqual( [
			'option_c',
		] );
	} );

	it( 'marks nothing when the number of groups does not match', () => {
		const container = createForm( [ 1, 1 ] );

		markSettingsElements( container, [
			{ id: 'first', fieldIds: [ 'option_a' ] },
		] );

		expect( getIds( container, GROUP_ID_ATTRIBUTE ) ).toEqual( [] );
		expect( getIds( container, FIELD_ID_ATTRIBUTE ) ).toEqual( [] );
	} );

	it( 'does not count the fields of a form drawn inside a field', () => {
		const container = createForm( [ 1 ] );
		container
			.querySelector( '.dataforms-layouts-regular__field' )
			?.insertAdjacentHTML(
				'beforeend',
				'<div class="dataforms-layouts-regular__field"></div>'
			);

		markSettingsElements( container, [
			{ id: 'first', fieldIds: [ 'option_a' ] },
		] );

		expect( getIds( container, FIELD_ID_ATTRIBUTE ) ).toEqual( [
			'option_a',
		] );
	} );
} );

describe( 'SettingsUIPage element markers', () => {
	const createSchema = ( isToggleOn: boolean ): SettingsUISchema => ( {
		id: 'test-page',
		title: 'Test page',
		section: 'default',
		save: { adapter: 'none' },
		groups: {
			store: {
				id: 'store',
				title: 'Store',
				fields: [
					{
						id: 'option_toggle',
						label: 'Toggle',
						type: 'checkbox',
						value: isToggleOn,
					},
					{
						id: 'option_dependent',
						label: 'Dependent',
						type: 'text',
						value: '',
						visibility: {
							controller: 'option_toggle',
							value: true,
						},
					},
					{
						id: 'option_name',
						label: 'Name',
						type: 'text',
						value: '',
					},
				],
			},
			other: {
				id: 'other',
				title: 'Other',
				fields: [
					{
						id: 'option_other',
						label: 'Other',
						type: 'text',
						value: '',
					},
				],
			},
		},
	} );

	const rendered: { root: Root; container: HTMLElement }[] = [];

	const renderPage = ( isToggleOn: boolean ) => {
		const container = document.createElement( 'div' );
		document.body.appendChild( container );
		const root = createRoot( container );
		rendered.push( { root, container } );
		act( () => {
			root.render(
				<SettingsUIPage schema={ createSchema( isToggleOn ) } />
			);
		} );
		return container;
	};

	afterEach( () => {
		rendered.splice( 0 ).forEach( ( { root, container } ) => {
			act( () => root.unmount() );
			container.remove();
		} );
	} );

	it( 'puts the ids of the visible groups and fields on their elements', () => {
		const container = renderPage( false );

		expect( getIds( container, GROUP_ID_ATTRIBUTE ) ).toEqual( [
			'store',
			'other',
		] );
		expect( getIds( container, FIELD_ID_ATTRIBUTE ) ).toEqual( [
			'option_toggle',
			'option_name',
			'option_other',
		] );
		expect(
			container.querySelector( `[${ FIELD_ID_ATTRIBUTE }="option_name"]` )
				?.textContent
		).toContain( 'Name' );
	} );

	it( 'includes the fields that another setting makes visible', () => {
		const container = renderPage( true );

		expect( getIds( container, FIELD_ID_ATTRIBUTE ) ).toEqual( [
			'option_toggle',
			'option_dependent',
			'option_name',
			'option_other',
		] );
	} );

	it( 'marks the fields again when a setting makes another one visible', () => {
		const container = renderPage( false );
		const toggle = container.querySelector< HTMLInputElement >(
			`[${ FIELD_ID_ATTRIBUTE }="option_toggle"] input[type="checkbox"]`
		);
		expect( toggle ).not.toBeNull();

		act( () => {
			toggle?.click();
		} );

		expect( getIds( container, FIELD_ID_ATTRIBUTE ) ).toEqual( [
			'option_toggle',
			'option_dependent',
			'option_name',
			'option_other',
		] );
		expect(
			container.querySelector(
				`[${ FIELD_ID_ATTRIBUTE }="option_dependent"]`
			)?.textContent
		).toContain( 'Dependent' );
	} );
} );
