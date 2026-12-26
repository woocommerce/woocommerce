/**
 * Internal dependencies
 */
import { getFocusTargetAfterRemoval } from '../focus';

// jsdom has no layout, so mark the elements that would be shown.
function markRendered( element: Element | null ) {
	Object.defineProperty( element, 'offsetParent', {
		get: () => document.body,
	} );
}

function renderDrawer( rowCount: number, hiddenIndex?: number ) {
	document.body.innerHTML = `
		<div class="wc-block-mini-cart__drawer">
			<button class="wc-block-components-drawer__close">Close</button>
			<table>
				<tbody>
					${ Array.from(
						{ length: rowCount },
						( _, index ) => `
						<tr class="wc-block-cart-items__row" tabindex="-1">
							<td>
								<button class="wc-block-cart-item__remove-link" ${
									index === hiddenIndex ? 'hidden' : ''
								}>Remove ${ index }</button>
							</td>
						</tr>`
					).join( '' ) }
				</tbody>
			</table>
		</div>
	`;
	document.querySelectorAll( 'button:not([hidden])' ).forEach( markRendered );

	return {
		closeButton: document.querySelector< HTMLElement >(
			'.wc-block-components-drawer__close'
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

	it( 'returns the next item remove button', () => {
		const { removeButtons } = renderDrawer( 3 );

		expect( getFocusTargetAfterRemoval( removeButtons[ 1 ] ) ).toBe(
			removeButtons[ 2 ]
		);
	} );

	it( 'returns the previous item remove button when the last item is removed', () => {
		const { removeButtons } = renderDrawer( 3 );

		expect( getFocusTargetAfterRemoval( removeButtons[ 2 ] ) ).toBe(
			removeButtons[ 1 ]
		);
	} );

	it( 'skips items whose remove button is hidden', () => {
		const { removeButtons } = renderDrawer( 3, 1 );

		expect( getFocusTargetAfterRemoval( removeButtons[ 0 ] ) ).toBe(
			removeButtons[ 2 ]
		);
	} );

	it( 'returns the first focusable element of the drawer when the only item is removed', () => {
		const { closeButton, removeButtons } = renderDrawer( 1 );

		expect( getFocusTargetAfterRemoval( removeButtons[ 0 ] ) ).toBe(
			closeButton
		);
	} );

	it( 'returns the first focusable element of the drawer when no other item can be removed', () => {
		const { closeButton, removeButtons } = renderDrawer( 2, 1 );

		expect( getFocusTargetAfterRemoval( removeButtons[ 0 ] ) ).toBe(
			closeButton
		);
	} );

	it( 'returns nothing outside a drawer', () => {
		const button = document.createElement( 'button' );
		document.body.append( button );
		markRendered( button );

		expect( getFocusTargetAfterRemoval( button ) ).toBeUndefined();
		expect( getFocusTargetAfterRemoval( null ) ).toBeUndefined();
	} );
} );
