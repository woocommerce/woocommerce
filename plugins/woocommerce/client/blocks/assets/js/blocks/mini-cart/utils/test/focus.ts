/**
 * Internal dependencies
 */
import { getFocusTargetAfterRemoval } from '../focus';

function renderDrawer( rowCount: number, hiddenIndex?: number ) {
	document.body.innerHTML = `
		<div class="wc-block-mini-cart__drawer">
			<button class="wc-block-components-drawer__close">Close</button>
			<table>
				<tbody>
					<template></template>
					${ Array.from(
						{ length: rowCount },
						( _, index ) => `
						<tr class="wc-block-cart-items__row" tabindex="-1" ${
							index === hiddenIndex ? 'hidden' : ''
						}>
							<td>
								<button class="wc-block-cart-item__remove-link">Remove ${ index }</button>
							</td>
						</tr>`
					).join( '' ) }
				</tbody>
			</table>
		</div>
	`;

	const closeButton = document.querySelector< HTMLElement >(
		'.wc-block-components-drawer__close'
	);
	// jsdom has no layout, so mark the close button as shown.
	Object.defineProperty( closeButton, 'offsetParent', {
		get: () => document.body,
	} );

	return {
		closeButton,
		rows: Array.from(
			document.querySelectorAll< HTMLElement >(
				'.wc-block-cart-items__row'
			)
		),
		removeButtons: Array.from(
			document.querySelectorAll< HTMLElement >(
				'.wc-block-cart-item__remove-link'
			)
		),
	};
}

describe( 'getFocusTargetAfterRemoval', () => {
	afterEach( () => {
		document.body.innerHTML = '';
	} );

	it( 'returns the next item row', () => {
		const { rows, removeButtons } = renderDrawer( 3 );

		expect( getFocusTargetAfterRemoval( removeButtons[ 1 ] ) ).toBe(
			rows[ 2 ]
		);
	} );

	it( 'returns the previous item row when the last item is removed', () => {
		const { rows, removeButtons } = renderDrawer( 3 );

		expect( getFocusTargetAfterRemoval( removeButtons[ 2 ] ) ).toBe(
			rows[ 1 ]
		);
	} );

	it( 'skips hidden rows', () => {
		const { rows, removeButtons } = renderDrawer( 3, 1 );

		expect( getFocusTargetAfterRemoval( removeButtons[ 0 ] ) ).toBe(
			rows[ 2 ]
		);
		expect( getFocusTargetAfterRemoval( removeButtons[ 2 ] ) ).toBe(
			rows[ 0 ]
		);
	} );

	it( 'returns the first focusable element of the drawer when the only item is removed', () => {
		const { closeButton, removeButtons } = renderDrawer( 1 );

		expect( getFocusTargetAfterRemoval( removeButtons[ 0 ] ) ).toBe(
			closeButton
		);
	} );

	it( 'returns the first focusable element of the drawer when the other rows are hidden', () => {
		const { closeButton, removeButtons } = renderDrawer( 2, 1 );

		expect( getFocusTargetAfterRemoval( removeButtons[ 0 ] ) ).toBe(
			closeButton
		);
	} );

	it( 'returns nothing outside a drawer', () => {
		const button = document.createElement( 'button' );
		document.body.append( button );

		expect( getFocusTargetAfterRemoval( button ) ).toBeUndefined();
		expect( getFocusTargetAfterRemoval( null ) ).toBeUndefined();
	} );
} );
