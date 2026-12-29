/**
 * @jest-environment jest-fixed-jsdom
 */

function TestFormData( form ) {
	this.form = form;
}

describe( 'Review Order frontend behavior', () => {
	let originalFetch;
	let originalGlobalFetch;
	let originalFormData;
	let originalWcOrderReview;
	let originalReadyState;

	function initializeReviewOrder() {
		originalReadyState = Object.getOwnPropertyDescriptor(
			document,
			'readyState'
		);
		Object.defineProperty( document, 'readyState', {
			configurable: true,
			value: 'complete',
		} );

		jest.resetModules();
		require( '../order-review' );

		if ( originalReadyState ) {
			Object.defineProperty( document, 'readyState', originalReadyState );
		} else {
			delete document.readyState;
		}
	}

	beforeEach( () => {
		originalFetch = window.fetch;
		originalGlobalFetch = global.fetch;
		originalFormData = window.FormData;
		originalWcOrderReview = window.wcOrderReview;
	} );

	afterEach( () => {
		document.body.replaceChildren();
		jest.resetModules();
		jest.restoreAllMocks();
		window.fetch = originalFetch;
		global.fetch = originalGlobalFetch;
		window.FormData = originalFormData;

		if ( undefined === originalWcOrderReview ) {
			delete window.wcOrderReview;
		} else {
			window.wcOrderReview = originalWcOrderReview;
		}
	} );

	test( 'dismisses disabled-products notice with the production hidden class', () => {
		// No tabindex on the heading, as an older theme override would have.
		document.body.innerHTML = `
			<div class="woocommerce-review-order">
				<h1 class="woocommerce-review-order__title">Review your order</h1>
				<div class="woocommerce-review-order__notice">
					<button class="woocommerce-review-order__notice-dismiss" type="button">Dismiss</button>
				</div>
			</div>
		`;

		initializeReviewOrder();

		const notice = document.querySelector(
			'.woocommerce-review-order__notice'
		);
		notice
			.querySelector( '.woocommerce-review-order__notice-dismiss' )
			.click();

		expect(
			notice.classList.contains(
				'woocommerce-review-order__notice--hidden'
			)
		).toBe( true );
		expect( document.activeElement ).toBe(
			document.querySelector( '.woocommerce-review-order__title' )
		);
	} );

	test( 'blocks a text-only review until a rating is selected', async () => {
		const ajaxUrl = 'https://example.test/wp-admin/admin-ajax.php';
		const ratingRequired = 'A rating is required before submitting.';
		window.wcOrderReview = {
			i18n: { rating_required: ratingRequired },
		};
		window.fetch = jest.fn( () =>
			Promise.resolve( {
				json: () =>
					Promise.resolve( { success: true, data: { results: {} } } ),
			} )
		);
		global.fetch = window.fetch;
		window.FormData = TestFormData;
		document.body.innerHTML = `
			<form class="woocommerce-review-order__form" data-ajax-url="${ ajaxUrl }">
				<div class="woocommerce-review-order__item" data-initial-rating="0" data-initial-text="">
					<h3 class="woocommerce-review-order__item-title">Product</h3>
					<p id="rating-error-1" class="woocommerce-review-order__item-rating-error"></p>
					<div class="woocommerce-star-rating" aria-describedby="rating-caption-1">
						<input class="woocommerce-star-rating__input" name="rating" type="radio" value="5" data-label="Perfect" />
						<input class="woocommerce-star-rating__input" name="rating" type="radio" value="4" data-label="Good" />
						<input class="woocommerce-star-rating__input" name="rating" type="radio" value="3" data-label="Average" />
						<input class="woocommerce-star-rating__input" name="rating" type="radio" value="2" data-label="Not that bad" />
						<input class="woocommerce-star-rating__input" name="rating" type="radio" value="1" data-label="Very poor" />
						<span id="rating-caption-1" class="woocommerce-star-rating__caption"></span>
					</div>
					<textarea class="woocommerce-review-order__item-review-textarea" name="review"></textarea>
				</div>
				<button class="woocommerce-review-order__submit" type="submit">Submit</button>
			</form>
		`;

		initializeReviewOrder();

		const form = document.querySelector(
			'.woocommerce-review-order__form'
		);
		const rating = document.querySelector(
			'.woocommerce-star-rating__input[value="5"]'
		);
		const textarea = form.querySelector(
			'.woocommerce-review-order__item-review-textarea'
		);
		const submit = form.querySelector(
			'.woocommerce-review-order__submit'
		);

		expect( submit.getAttribute( 'aria-disabled' ) ).toBe( 'true' );

		textarea.value = 'Text-only review';
		textarea.dispatchEvent( new Event( 'input', { bubbles: true } ) );

		expect( submit.getAttribute( 'aria-disabled' ) ).toBe( 'false' );
		submit.click();

		const message = form.querySelector(
			'.woocommerce-review-order__item-rating-error'
		);
		expect( message.textContent ).toBe( ratingRequired );
		expect( window.fetch ).not.toHaveBeenCalled();
		// The element the template rendered, not a new one.
		expect( message.id ).toBe( 'rating-error-1' );
		expect( message.hasAttribute( 'role' ) ).toBe( false );

		// Reachable from the radio that takes focus, not from the wrapper.
		const lowest = form.querySelector(
			'.woocommerce-star-rating__input[value="1"]'
		);
		expect( lowest.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( lowest.getAttribute( 'aria-describedby' ) ).toContain(
			message.id
		);
		expect( document.activeElement ).toBe( lowest );

		rating.checked = true;
		rating.dispatchEvent( new Event( 'change', { bubbles: true } ) );

		// Kept in the DOM and reused for the next message.
		expect(
			form.querySelectorAll(
				'.woocommerce-review-order__item-rating-error'
			)
		).toHaveLength( 1 );
		expect( message.textContent ).toBe( '' );
		expect( lowest.hasAttribute( 'aria-invalid' ) ).toBe( false );
		expect( lowest.getAttribute( 'aria-describedby' ) || '' ).not.toContain(
			message.id
		);
		expect( submit.getAttribute( 'aria-disabled' ) ).toBe( 'false' );

		submit.click();

		expect( window.fetch ).toHaveBeenCalledTimes( 1 );
		expect( window.fetch ).toHaveBeenCalledWith(
			ajaxUrl,
			expect.objectContaining( { method: 'POST' } )
		);

		await Promise.resolve();
	} );

	test.each( [
		[ 'optional', '<input class="woocommerce-star-rating__input" name="rating" type="radio" value="5" />', '0' ],
		// The stored rating must not count as an edit when there are no stars.
		[ 'turned off', '', '5' ],
	] )(
		'submits a review without a rating when ratings are %s',
		async ( setting, stars, initialRating ) => {
			window.wcOrderReview = { review_rating_required: 'no' };
			window.fetch = jest.fn( () => Promise.reject( new Error() ) );
			global.fetch = window.fetch;
			window.FormData = TestFormData;
			document.body.innerHTML = `
				<form class="woocommerce-review-order__form" data-ajax-url="https://example.test/">
					<div class="woocommerce-review-order__item" data-initial-rating="${ initialRating }" data-initial-text="">
						<div class="woocommerce-star-rating">${ stars }</div>
						<textarea class="woocommerce-review-order__item-review-textarea"></textarea>
					</div>
					<button class="woocommerce-review-order__submit" type="submit">Submit</button>
				</form>
			`;
			initializeReviewOrder();
			const submit = document.querySelector( 'button' );
			expect( submit.getAttribute( 'aria-disabled' ) ).toBe( 'true' );

			const textarea = document.querySelector( 'textarea' );
			textarea.value = 'Works well.';
			textarea.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			submit.click();
			await new Promise( ( resolve ) => setTimeout( resolve ) );

			expect( window.fetch ).toHaveBeenCalledTimes( 1 );
			expect(
				document.querySelector( '.woocommerce-review-order__form-error' )
			).not.toBeNull();
		}
	);

	test.each( [
		[ 'https://example.test/wp-admin/admin-ajax.php', '/?wc-ajax=save' ],
		[ 'https://example.test/theme', 'https://example.test/theme' ],
		[
			'https://example.test/wp-admin/admin-ajax.php?action=theme',
			'https://example.test/wp-admin/admin-ajax.php?action=theme',
		],
	] )( 'a template with the URL %s posts to %s', ( templateUrl, expected ) => {
		window.wcOrderReview = { ajax_url: '/?wc-ajax=save' };
		window.fetch = jest.fn( () => new Promise( () => {} ) );
		global.fetch = window.fetch;
		window.FormData = TestFormData;
		document.body.innerHTML = `
			<form class="woocommerce-review-order__form" data-ajax-url="${ templateUrl }">
				<div class="woocommerce-review-order__item">
					<input class="woocommerce-star-rating__input" name="rating" type="radio" value="5" />
				</div>
				<button class="woocommerce-review-order__submit" type="submit">Submit</button>
			</form>
		`;
		initializeReviewOrder();

		document.querySelector( 'input' ).click();
		document.querySelector( 'button' ).click();

		expect( window.fetch.mock.calls[ 0 ][ 0 ] ).toBe( expected );
	} );

	test( 'keeps the submit button reachable while gating it', () => {
		const ajaxUrl = 'https://example.test/wp-admin/admin-ajax.php';
		window.fetch = jest.fn();
		global.fetch = window.fetch;
		window.FormData = TestFormData;
		document.body.innerHTML = `
			<form class="woocommerce-review-order__form" data-ajax-url="${ ajaxUrl }">
				<div class="woocommerce-review-order__item" data-initial-rating="0" data-initial-text="">
					<div class="woocommerce-star-rating">
						<input class="woocommerce-star-rating__input" name="rating" type="radio" value="5" data-label="5 stars" />
					</div>
				</div>
				<button class="woocommerce-review-order__submit" type="submit">Submit</button>
			</form>
		`;

		initializeReviewOrder();

		const submit = document.querySelector(
			'.woocommerce-review-order__submit'
		);

		// `disabled` would drop it out of the tab order with no explanation.
		expect( submit.disabled ).toBe( false );
		expect( submit.getAttribute( 'aria-disabled' ) ).toBe( 'true' );

		submit.click();

		expect( window.fetch ).not.toHaveBeenCalled();
	} );

	test( 'blocks a gated submit on a form the AJAX handler skipped', () => {
		// No `data-ajax-url`, so `initAjaxSubmit` bails and the gate's own
		// handler is all that stands between a dimmed button and a POST.
		document.body.innerHTML = `
			<form class="woocommerce-review-order__form" method="post" action="https://example.test/wp-admin/admin-ajax.php">
				<div class="woocommerce-review-order__item" data-initial-rating="0" data-initial-text="">
					<div class="woocommerce-star-rating">
						<input class="woocommerce-star-rating__input" name="rating" type="radio" value="5" data-label="Perfect" />
					</div>
				</div>
				<button class="woocommerce-review-order__submit" type="submit">Submit</button>
			</form>
		`;

		initializeReviewOrder();

		const form = document.querySelector(
			'.woocommerce-review-order__form'
		);
		const submit = form.querySelector(
			'.woocommerce-review-order__submit'
		);
		// Records whether the gate cancelled first, then cancels so jsdom
		// does not try to navigate.
		const preventedByGate = [];
		const submitted = jest.fn( ( event ) => {
			preventedByGate.push( event.defaultPrevented );
			event.preventDefault();
		} );
		form.addEventListener( 'submit', submitted );

		expect( submit.getAttribute( 'aria-disabled' ) ).toBe( 'true' );
		submit.click();
		expect( submitted ).not.toHaveBeenCalled();

		// Once the gate opens the form submits as it always did.
		const rating = form.querySelector( '.woocommerce-star-rating__input' );
		rating.checked = true;
		rating.dispatchEvent( new Event( 'change', { bubbles: true } ) );

		expect( submit.getAttribute( 'aria-disabled' ) ).toBe( 'false' );
		submit.click();
		expect( submitted ).toHaveBeenCalledTimes( 1 );
		expect( preventedByGate ).toEqual( [ false ] );
	} );

	test( 'blocks a gated requestSubmit, which raises no click', () => {
		document.body.innerHTML = `
			<form class="woocommerce-review-order__form" method="post" action="https://example.test/wp-admin/admin-ajax.php">
				<div class="woocommerce-review-order__item" data-initial-rating="0" data-initial-text="">
					<div class="woocommerce-star-rating">
						<input class="woocommerce-star-rating__input" name="rating" type="radio" value="5" data-label="Perfect" />
					</div>
				</div>
				<button class="woocommerce-review-order__submit" type="submit">Submit</button>
			</form>
		`;

		initializeReviewOrder();

		const form = document.querySelector(
			'.woocommerce-review-order__form'
		);
		const submit = form.querySelector(
			'.woocommerce-review-order__submit'
		);
		const prevented = [];
		form.addEventListener( 'submit', ( event ) => {
			prevented.push( event.defaultPrevented );
			event.preventDefault();
		} );

		expect( submit.getAttribute( 'aria-disabled' ) ).toBe( 'true' );
		form.requestSubmit();

		// The click guard cannot see this path, so the form's own guard is
		// what has to cancel it.
		expect( prevented ).toEqual( [ true ] );

		const rating = form.querySelector( '.woocommerce-star-rating__input' );
		rating.checked = true;
		rating.dispatchEvent( new Event( 'change', { bubbles: true } ) );

		form.requestSubmit();
		expect( prevented ).toEqual( [ true, false ] );
	} );

	test( 'registers both row regions up front for an override that drops them', () => {
		// A row template override that renders neither paragraph.
		document.body.innerHTML = `
			<form class="woocommerce-review-order__form" method="post" action="https://example.test/wp-admin/admin-ajax.php">
				<div class="woocommerce-review-order__item" data-row-index="0" data-initial-rating="0" data-initial-text="">
					<p class="woocommerce-review-order__item-title">CRR Product</p>
					<div class="woocommerce-star-rating">
						<input class="woocommerce-star-rating__input" name="rating" type="radio" value="5" data-label="Perfect" />
					</div>
					<textarea class="woocommerce-review-order__item-review-textarea"></textarea>
				</div>
				<button class="woocommerce-review-order__submit" type="submit">Submit</button>
			</form>
		`;

		initializeReviewOrder();

		const row = document.querySelector(
			'.woocommerce-review-order__item'
		);
		const status = row.querySelector(
			'.woocommerce-review-order__item-status'
		);
		const error = row.querySelector(
			'.woocommerce-review-order__item-rating-error'
		);

		// A live region first created when its text is written is not
		// announced, so both have to exist and be empty before any write.
		expect( status.getAttribute( 'role' ) ).toBe( 'status' );
		expect( status.textContent ).toBe( '' );
		expect( error ).not.toBeNull();
		expect( error.textContent ).toBe( '' );
		// The error text is deliberately not announced on its own, so the
		// paragraph must carry no role at all.
		expect( error.hasAttribute( 'role' ) ).toBe( false );
	} );

	test.each( [
		[ 'no role', '', 'status' ],
		// An empty token list leaves the element without a role.
		[ 'an empty role', ' role=""', 'status' ],
		[ 'a blank role', ' role=" "', 'status' ],
		[ 'the shipped role', ' role="status"', 'status' ],
		[ 'its own role', ' role="alert"', 'alert' ],
	] )(
		'announces an override status paragraph that ships with %s',
		( label, roleAttr, expected ) => {
			document.body.innerHTML = `
				<form class="woocommerce-review-order__form" method="post" action="https://example.test/wp-admin/admin-ajax.php">
					<div class="woocommerce-review-order__item" data-row-index="0" data-initial-rating="0" data-initial-text="">
						<div class="woocommerce-star-rating">
							<input class="woocommerce-star-rating__input" name="rating" type="radio" value="5" data-label="Perfect" />
						</div>
						<p class="woocommerce-review-order__item-status"${ roleAttr }></p>
					</div>
					<button class="woocommerce-review-order__submit" type="submit">Submit</button>
				</form>
			`;

			initializeReviewOrder();

			const regions = document.querySelectorAll(
				'.woocommerce-review-order__item-status'
			);
			// Reused, not duplicated beside the override's own.
			expect( regions ).toHaveLength( 1 );
			expect( regions[ 0 ].getAttribute( 'role' ) ).toBe( expected );
		}
	);

	test( 'explains a gated submit with a hint the button points at', () => {
		window.wcOrderReview = {
			i18n: { submit_hint: 'Rate or review something first.' },
		};
		document.body.innerHTML = `
			<form class="woocommerce-review-order__form" method="post" action="https://example.test/wp-admin/admin-ajax.php">
				<div class="woocommerce-review-order__item" data-initial-rating="0" data-initial-text="">
					<div class="woocommerce-star-rating">
						<input class="woocommerce-star-rating__input" name="rating" type="radio" value="5" data-label="Perfect" />
					</div>
				</div>
				<div class="woocommerce-review-order__actions">
					<button class="woocommerce-review-order__submit" type="submit">Submit</button>
				</div>
			</form>
		`;

		initializeReviewOrder();

		const form = document.querySelector(
			'.woocommerce-review-order__form'
		);
		const submit = form.querySelector(
			'.woocommerce-review-order__submit'
		);
		const hint = form.querySelector(
			'.woocommerce-review-order__submit-hint'
		);

		expect( hint.parentElement ).toBe( submit.parentElement );
		expect( hint.textContent ).toBe( 'Rate or review something first.' );
		expect( hint.hidden ).toBe( false );
		expect(
			submit.getAttribute( 'aria-describedby' ).split( /\s+/ )
		).toContain( hint.id );

		const rating = form.querySelector( '.woocommerce-star-rating__input' );
		rating.checked = true;
		rating.dispatchEvent( new Event( 'change', { bubbles: true } ) );

		// Nothing left to explain once the button works.
		expect( hint.hidden ).toBe( true );
		expect( submit.hasAttribute( 'aria-describedby' ) ).toBe( false );
	} );

	test( 'keeps the hint quiet on an override that renders no rows', () => {
		document.body.innerHTML = `
			<form class="woocommerce-review-order__form" method="post" action="https://example.test/wp-admin/admin-ajax.php">
				<button class="woocommerce-review-order__submit" type="submit">Submit</button>
			</form>
		`;

		initializeReviewOrder();

		const form = document.querySelector(
			'.woocommerce-review-order__form'
		);
		const submit = form.querySelector(
			'.woocommerce-review-order__submit'
		);
		const hint = form.querySelector(
			'.woocommerce-review-order__submit-hint'
		);

		// Nothing to add, so the gate stays shut and the hint must
		// not name an action the page does not offer.
		expect( submit.getAttribute( 'aria-disabled' ) ).toBe( 'true' );
		expect( hint.hidden ).toBe( true );
		expect( submit.hasAttribute( 'aria-describedby' ) ).toBe( false );
	} );

	test( 'moves focus into the thank-you view once the form is hidden', async () => {
		const ajaxUrl = 'https://example.test/wp-admin/admin-ajax.php';
		window.fetch = jest.fn( () =>
			Promise.resolve( {
				json: () =>
					Promise.resolve( {
						success: true,
						// The fixture has no approval note, as in an older theme override.
						data: {
							results: { 0: { status: 'pending_moderation' } },
						},
					} ),
			} )
		);
		global.fetch = window.fetch;
		window.FormData = TestFormData;
		document.body.innerHTML = `
			<div class="woocommerce-review-order">
				<form class="woocommerce-review-order__form" data-ajax-url="${ ajaxUrl }">
					<div class="woocommerce-review-order__item" data-row-index="0" data-initial-rating="0" data-initial-text="">
						<div class="woocommerce-star-rating">
							<input class="woocommerce-star-rating__input" name="rating" type="radio" value="5" data-label="5 stars" />
						</div>
						<p id="row-status-1" class="woocommerce-review-order__item-status" role="status"></p>
					</div>
					<button class="woocommerce-review-order__submit" type="submit">Submit</button>
				</form>
				<div class="woocommerce-review-order__success" hidden>
					<h1 class="woocommerce-review-order__empty-title">Thank you</h1>
				</div>
			</div>
		`;

		initializeReviewOrder();

		const rating = document.querySelector(
			'.woocommerce-star-rating__input'
		);
		rating.checked = true;
		rating.dispatchEvent( new Event( 'change', { bubbles: true } ) );

		document.querySelector( '.woocommerce-review-order__submit' ).click();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

		const success = document.querySelector(
			'.woocommerce-review-order__success'
		);
		expect( success.hidden ).toBe( false );
		// The heading, not the unnamed container. The fixture leaves the
		// tabindex off, as an older theme override would.
		expect( document.activeElement ).toBe( success.querySelector( 'h1' ) );

		// The region the template rendered: a replaced node would be a fresh
		// live region and go unannounced.
		const status = document.querySelector(
			'.woocommerce-review-order__item-status'
		);
		expect( status.id ).toBe( 'row-status-1' );
		expect( status.textContent ).not.toBe( '' );
	} );

	test.each( [
		[ 'ok', true ],
		[ 'pending_moderation', false ],
	] )( 'after a retry, a first review saved as %s sets the approval note to hidden=%s', async ( first, hidden ) => {
		const responses = [
			{ 0: { status: first }, 1: { status: 'error' } },
			{ 1: { status: 'ok' } },
		];
		window.fetch = jest.fn( () =>
			Promise.resolve( {
				json: async () => ( {
					success: true,
					data: { results: responses.shift() },
				} ),
			} )
		);
		global.fetch = window.fetch;
		window.FormData = TestFormData;
		document.body.innerHTML = `
			<div class="woocommerce-review-order">
				<form class="woocommerce-review-order__form" data-ajax-url="https://example.test/">
					<div class="woocommerce-review-order__item" data-row-index="0" data-initial-rating="0" data-initial-text="">
						<input class="woocommerce-star-rating__input" name="rating-0" type="radio" value="5" />
					</div>
					<div class="woocommerce-review-order__item" data-row-index="1" data-initial-rating="0" data-initial-text="">
						<input class="woocommerce-star-rating__input" name="rating-1" type="radio" value="5" />
					</div>
					<button class="woocommerce-review-order__submit" type="submit">Submit</button>
				</form>
				<div class="woocommerce-review-order__success" hidden>
					<h1>Thank you</h1>
					<p class="woocommerce-review-order__pending" hidden>Awaiting approval</p>
				</div>
			</div>
		`;
		initializeReviewOrder();
		document
			.querySelectorAll( '[type="radio"]' )
			.forEach( ( star ) => star.click() );

		const submit = document.querySelector( 'button' );
		submit.click();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
		submit.click();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

		expect(
			document.querySelector( '.woocommerce-review-order__success' ).hidden
		).toBe( false );
		const note = document.querySelector(
			'.woocommerce-review-order__pending'
		);
		expect( note.hidden ).toBe( hidden );
		expect( document.activeElement.tagName ).toBe( 'H1' );
		expect(
			document.activeElement.getAttribute( 'aria-describedby' )
		).toBe( hidden ? null : note.id );
	} );

	test( 'sends one request for a double click and reopens the gate after a failure', async () => {
		const ajaxUrl = 'https://example.test/wp-admin/admin-ajax.php';
		let reject;
		window.fetch = jest.fn(
			() =>
				new Promise( ( resolve, rejectFn ) => {
					reject = rejectFn;
				} )
		);
		global.fetch = window.fetch;
		window.FormData = TestFormData;
		document.body.innerHTML = `
			<form class="woocommerce-review-order__form" data-ajax-url="${ ajaxUrl }">
				<div class="woocommerce-review-order__item" data-row-index="0" data-initial-rating="0" data-initial-text="">
					<div class="woocommerce-star-rating">
						<input class="woocommerce-star-rating__input" name="rating" type="radio" value="5" data-label="Perfect" />
					</div>
				</div>
				<button class="woocommerce-review-order__submit" type="submit">Submit</button>
			</form>
		`;

		initializeReviewOrder();

		const form = document.querySelector(
			'.woocommerce-review-order__form'
		);
		const submit = form.querySelector(
			'.woocommerce-review-order__submit'
		);
		const rating = form.querySelector( '.woocommerce-star-rating__input' );
		rating.checked = true;
		rating.dispatchEvent( new Event( 'change', { bubbles: true } ) );

		submit.click();
		submit.click();
		expect( window.fetch ).toHaveBeenCalledTimes( 1 );
		expect( submit.getAttribute( 'aria-disabled' ) ).toBe( 'true' );
		expect( rating.closest( '[inert]' ) ).not.toBeNull();

		reject( new Error( 'network' ) );
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
		expect( rating.closest( '[inert]' ) ).toBeNull();

		// A failed request has to leave the customer able to try again.
		expect( submit.getAttribute( 'aria-disabled' ) ).toBe( 'false' );
		expect(
			document.querySelector( '.woocommerce-review-order__form-error' )
				.textContent
		).toBe( 'Something went wrong, please try again.' );
	} );

	test.each( [
		[
			'the message of a refused request',
			() => ( {
				success: false,
				data: { message: 'This page has expired.' },
			} ),
			'This page has expired.',
		],
		[
			'the generic message for an unreadable response',
			() => {
				throw new SyntaxError( 'Unexpected token' );
			},
			'Something went wrong, please try again.',
		],
	] )( 'shows %s once above the form', async ( label, json, message ) => {
		window.fetch = jest.fn( () =>
			Promise.resolve( { json: async () => json() } )
		);
		global.fetch = window.fetch;
		window.FormData = TestFormData;
		document.body.innerHTML = `
			<form class="woocommerce-review-order__form" data-ajax-url="https://example.test/">
				${ [ 0, 1 ]
					.map(
						( index ) => `
				<div class="woocommerce-review-order__item" data-row-index="${ index }">
					<input class="woocommerce-star-rating__input" name="rating-${ index }" type="radio" value="5" />
					<p class="woocommerce-review-order__item-status"></p>
				</div>`
					)
					.join( '' ) }
				<button class="woocommerce-review-order__submit" type="submit">Submit</button>
			</form>
		`;
		initializeReviewOrder();
		const submit = document.querySelector( 'button' );
		const errors = () =>
			document.querySelectorAll( '.woocommerce-review-order__form-error' );

		document.querySelectorAll( 'input' ).forEach( ( star ) => star.click() );
		submit.click();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

		expect( errors() ).toHaveLength( 1 );
		expect( errors()[ 0 ].textContent ).toBe( message );
		expect( errors()[ 0 ].nextElementSibling ).toBe(
			document.querySelector( 'form' )
		);
		expect( document.activeElement ).toBe( errors()[ 0 ] );
		document
			.querySelectorAll( '.woocommerce-review-order__item-status' )
			.forEach( ( status ) => expect( status.textContent ).toBe( '' ) );

		// The next attempt starts without the old message.
		submit.click();
		expect( errors() ).toHaveLength( 0 );
	} );

	test( 'locks saved and already reviewed rows, leaving the failed one open', async () => {
		window.fetch = jest.fn( () =>
			Promise.resolve( {
				json: () =>
					Promise.resolve( {
						success: true,
						data: {
							results: {
								0: { status: 'ok' },
								1: {
									status: 'error',
									error: 'already_reviewed',
									message: 'Already reviewed.',
								},
								2: { status: 'error', error: 'insert_failed' },
							},
						},
					} ),
			} )
		);
		global.fetch = window.fetch;
		window.FormData = TestFormData;
		const row = ( index ) => `
			<div class="woocommerce-review-order__item" data-row-index="${ index }">
				<div class="woocommerce-star-rating">
					<input class="woocommerce-star-rating__input" name="rating-${ index }" type="radio" value="5" />
				</div>
				<textarea class="woocommerce-review-order__item-review-textarea"></textarea>
				<p class="woocommerce-review-order__item-status"></p>
				<div class="theme-inert" inert></div>
			</div>`;
		document.body.innerHTML = `
			<form class="woocommerce-review-order__form" data-ajax-url="https://example.test/">
				${ row( 0 ) }${ row( 1 ) }${ row( 2 ) }
				<button class="woocommerce-review-order__submit" type="submit">Submit</button>
			</form>
		`;
		// Theme copies of the row may wrap its content.
		const wrapped = document.querySelector( '[data-row-index="0"]' );
		wrapped.innerHTML = `<div>${ wrapped.innerHTML }</div>`;
		initializeReviewOrder();

		const stars = [
			...document.querySelectorAll( '.woocommerce-star-rating__input' ),
		];
		const submit = document.querySelector( 'button' );
		stars.forEach( ( star ) => star.click() );
		stars[ 0 ].focus();
		submit.click();
		expect( document.activeElement ).toBe( submit );
		document
			.querySelectorAll( 'input, textarea' )
			.forEach( ( field ) =>
				expect( field.closest( '[inert]' ) ).not.toBeNull()
			);
		// Screen readers only announce results in a region that stayed exposed.
		document
			.querySelectorAll( '.woocommerce-review-order__item-status' )
			.forEach( ( status ) =>
				expect( status.closest( '[inert]' ) ).toBeNull()
			);
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
		// Only what the theme made inert itself stays so.
		expect(
			[ ...document.querySelectorAll( '[inert]' ) ].map(
				( el ) => el.className
			)
		).toEqual( [ 'theme-inert', 'theme-inert', 'theme-inert' ] );

		expect( stars.map( ( star ) => star.disabled ) ).toEqual( [
			true,
			true,
			false,
		] );
		expect(
			document.querySelectorAll( '.woocommerce-review-order__item-status' )[ 1 ]
				.textContent
		).toBe( 'Already reviewed.' );
		expect( submit.getAttribute( 'aria-disabled' ) ).toBe( 'false' );

		expect( document.activeElement ).toBe( submit );

		// Without the failed row there is nothing left to send.
		stars[ 2 ].checked = false;
		stars[ 2 ].dispatchEvent( new Event( 'change', { bubbles: true } ) );
		expect( submit.getAttribute( 'aria-disabled' ) ).toBe( 'true' );
	} );

	test.each( [
		'already_reviewed',
		'invalid_row',
		'reviews_not_open',
	] )( 'locks a row refused with %s and hides the hint', async ( code ) => {
		window.fetch = jest.fn( () =>
			Promise.resolve( {
				json: () =>
					Promise.resolve( {
						success: true,
						data: {
							results: {
								0: {
									status: 'error',
									error: code,
								},
							},
						},
					} ),
			} )
		);
		global.fetch = window.fetch;
		window.FormData = TestFormData;
		document.body.innerHTML = `
			<form class="woocommerce-review-order__form" data-ajax-url="https://example.test/">
				<div class="woocommerce-review-order__item" data-row-index="0">
					<input class="woocommerce-star-rating__input" name="rating" type="radio" value="5" />
				</div>
				<button class="woocommerce-review-order__submit" type="submit">Submit</button>
			</form>
		`;
		initializeReviewOrder();

		document.querySelector( 'input' ).click();
		document.querySelector( 'button' ).click();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

		expect(
			document.querySelector( '.woocommerce-review-order__submit-hint' )
				.hidden
		).toBe( true );
		expect( document.querySelector( 'input' ).disabled ).toBe( true );
	} );

	test( 'shows the message the server sends for a row, or the default without one', async () => {
		window.fetch = jest.fn( () =>
			Promise.resolve( {
				json: () =>
					Promise.resolve( {
						success: true,
						data: {
							results: {
								0: {
									status: 'error',
									error: 'text_required',
									message: 'Please write a review.',
								},
								1: { status: 'error', error: 'insert_failed' },
								2: {
									status: 'error',
									error: 'text_required',
									message: 'Please write a review.',
								},
							},
						},
					} ),
			} )
		);
		global.fetch = window.fetch;
		window.FormData = TestFormData;
		const row = ( index ) => `
			<div class="woocommerce-review-order__item" data-row-index="${ index }">
				<div class="woocommerce-star-rating">
					<input class="woocommerce-star-rating__input" name="rating-${ index }" type="radio" value="5" />
				</div>
				<textarea class="woocommerce-review-order__item-review-textarea" aria-describedby="theme-help"></textarea>
				<p id="status-${ index }" class="woocommerce-review-order__item-status"></p>
			</div>`;
		document.body.innerHTML = `
			<form class="woocommerce-review-order__form" data-ajax-url="https://example.test/">
				${ row( 0 ) }${ row( 1 ) }${ row( 2 ) }
				<button class="woocommerce-review-order__submit" type="submit">Submit</button>
			</form>
		`;
		initializeReviewOrder();

		document.querySelector( 'input' ).click();
		document.querySelector( 'button' ).click();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

		expect(
			[
				...document.querySelectorAll(
					'.woocommerce-review-order__item-status'
				),
			].map( ( status ) => status.textContent )
		).toEqual( [
			'Please write a review.',
			'Something went wrong, please try again.',
			'Please write a review.',
		] );

		const textareas = [ ...document.querySelectorAll( 'textarea' ) ];
		const errorLinks = () =>
			textareas.map( ( textarea ) => [
				textarea.getAttribute( 'aria-invalid' ),
				textarea.getAttribute( 'aria-describedby' ),
			] );
		expect( document.activeElement ).toBe( textareas[ 0 ] );
		expect( errorLinks() ).toEqual( [
			[ 'true', 'theme-help status-0' ],
			[ null, 'theme-help' ],
			[ 'true', 'theme-help status-2' ],
		] );

		textareas[ 0 ].value = 'Works well.';
		textareas[ 0 ].dispatchEvent( new Event( 'input', { bubbles: true } ) );
		expect( errorLinks() ).toEqual( [
			[ null, 'theme-help' ],
			[ null, 'theme-help' ],
			[ 'true', 'theme-help status-2' ],
		] );
		const statuses = document.querySelectorAll(
			'.woocommerce-review-order__item-status'
		);
		expect( statuses[ 0 ].textContent ).toBe( '' );

		// The server's answer counts, even when the field has text by now.
		document.querySelector( 'button' ).click();
		textareas[ 0 ].value = '';
		textareas[ 2 ].value = 'Also works well.';
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
		expect( errorLinks() ).toEqual( [
			[ 'true', 'theme-help status-0' ],
			[ null, 'theme-help' ],
			[ 'true', 'theme-help status-2' ],
		] );
		expect( statuses[ 2 ].textContent ).toBe( 'Please write a review.' );

		// A later answer clears a row that is still marked.
		window.fetch.mockResolvedValueOnce( {
			json: () =>
				Promise.resolve( {
					success: true,
					data: {
						results: {
							1: { status: 'error', error: 'insert_failed' },
							2: { status: 'ok' },
						},
					},
				} ),
		} );
		// No event here: an `input` event would clear the row first.
		document.querySelector( '[name="rating-2"]' ).checked = true;
		document.querySelector( 'button' ).click();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
		expect( errorLinks()[ 2 ] ).toEqual( [ null, 'theme-help' ] );
		expect( statuses[ 2 ].textContent ).toBe(
			'Thanks, your review is live.'
		);
	} );

	test.each( [
		[ 'required', 'required', 0 ],
		[ 'optional', '', 1 ],
	] )( 'with a %s name, an empty one sends %s requests', ( label, attribute, requests ) => {
		window.fetch = jest.fn( () => new Promise( () => {} ) );
		global.fetch = window.fetch;
		window.FormData = TestFormData;
		document.body.innerHTML = `
			<form class="woocommerce-review-order__form" data-ajax-url="https://example.test/" novalidate>
				<div class="woocommerce-review-order__item" data-row-index="0">
					<input class="woocommerce-star-rating__input" name="rating" type="radio" value="5" />
				</div>
				<input class="woocommerce-review-order__name-input" type="text" ${ attribute } />
				<p id="name-error" class="woocommerce-review-order__name-error"></p>
				<button class="woocommerce-review-order__submit" type="submit">Submit</button>
			</form>
		`;
		initializeReviewOrder();
		const name = document.querySelector( '[type="text"]' );
		const error = document.querySelector( '#name-error' );
		const submit = document.querySelector( 'button' );

		document.querySelector( '[type="radio"]' ).click();
		submit.click();
		expect( window.fetch ).toHaveBeenCalledTimes( requests );
		if ( requests ) {
			return;
		}

		expect( document.activeElement ).toBe( name );
		expect( name.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( name.getAttribute( 'aria-describedby' ) ).toBe( 'name-error' );
		expect( error.textContent ).toBe( 'Please enter your name.' );

		name.value = 'Jane';
		name.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		expect( error.textContent ).toBe( '' );
		submit.click();
		expect( window.fetch ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'shows a name the server refused at the name field, after a missing rating', async () => {
		window.fetch = jest.fn( () =>
			Promise.resolve( {
				json: async () => ( {
					success: false,
					data: {
						error: 'invalid_name',
						message: 'Your name is too long.',
					},
				} ),
			} )
		);
		global.fetch = window.fetch;
		window.FormData = TestFormData;
		document.body.innerHTML = `
			<form class="woocommerce-review-order__form" data-ajax-url="https://example.test/" novalidate>
				<div class="woocommerce-review-order__item" data-row-index="0">
					<div class="woocommerce-star-rating">
						<input class="woocommerce-star-rating__input" name="rating" type="radio" value="5" />
					</div>
					<textarea class="woocommerce-review-order__item-review-textarea"></textarea>
				</div>
				<input class="woocommerce-review-order__name-input" type="text" required />
				<button class="woocommerce-review-order__submit" type="submit">Submit</button>
			</form>
		`;
		initializeReviewOrder();
		const name = document.querySelector( '[type="text"]' );
		const star = document.querySelector( '[type="radio"]' );
		const text = document.querySelector( 'textarea' );
		const submit = document.querySelector( 'button' );

		// Both problems show at once, and the first one gets the focus.
		text.value = 'Good.';
		text.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		submit.click();
		// The fixture leaves the paragraph out, as a theme override might.
		const error = document.querySelector(
			'.woocommerce-review-order__name-error'
		);
		expect( error.textContent ).toBe( 'Please enter your name.' );
		expect( document.activeElement ).toBe( star );
		expect( window.fetch ).not.toHaveBeenCalled();

		star.click();
		name.value = 'A name';
		submit.click();
		expect( name.readOnly ).toBe( true );
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
		expect( name.readOnly ).toBe( false );

		expect( error.textContent ).toBe( 'Your name is too long.' );
		expect( document.activeElement ).toBe( name );
		expect(
			document.querySelector( '.woocommerce-review-order__form-error' )
		).toBeNull();

		// A field the theme made read-only stays that way.
		name.readOnly = true;
		submit.click();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
		expect( window.fetch ).toHaveBeenCalledTimes( 2 );
		expect( name.readOnly ).toBe( true );
	} );

	test( 'keeps the gate shut while a request is in flight', () => {
		const ajaxUrl = 'https://example.test/wp-admin/admin-ajax.php';
		window.fetch = jest.fn( () => new Promise( () => {} ) );
		global.fetch = window.fetch;
		window.FormData = TestFormData;
		document.body.innerHTML = `
			<form class="woocommerce-review-order__form" data-ajax-url="${ ajaxUrl }">
				<div class="woocommerce-review-order__item" data-row-index="0" data-initial-rating="0" data-initial-text="">
					<div class="woocommerce-star-rating">
						<input class="woocommerce-star-rating__input" name="rating" type="radio" value="5" data-label="Perfect" />
					</div>
					<textarea class="woocommerce-review-order__item-review-textarea"></textarea>
				</div>
				<button class="woocommerce-review-order__submit" type="submit">Submit</button>
			</form>
		`;

		initializeReviewOrder();

		const form = document.querySelector(
			'.woocommerce-review-order__form'
		);
		const submit = form.querySelector(
			'.woocommerce-review-order__submit'
		);
		const rating = form.querySelector( '.woocommerce-star-rating__input' );
		const textarea = form.querySelector( 'textarea' );
		rating.checked = true;
		rating.dispatchEvent( new Event( 'change', { bubbles: true } ) );

		submit.click();
		expect( window.fetch ).toHaveBeenCalledTimes( 1 );

		// The dirty check alone would reopen the gate on this keystroke and
		// advertise a button that the AJAX handler goes on refusing.
		textarea.value = 'Still typing.';
		textarea.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		expect( submit.getAttribute( 'aria-disabled' ) ).toBe( 'true' );

		// The row is edited, so the hint would name the wrong reason here.
		expect(
			form.querySelector( '.woocommerce-review-order__submit-hint' )
				.hidden
		).toBe( true );
	} );

	describe( 'with CAPTCHA plugins', () => {
		const flush = () => new Promise( ( resolve ) => setTimeout( resolve ) );
		let form;

		beforeEach( () => {
			document.body.innerHTML = `
				<div class="woocommerce-review-order">
					<form class="woocommerce-review-order__form" data-ajax-url="/?wc-ajax=save">
						<ul>
							<li class="woocommerce-review-order__item" data-row-index="0">
								<textarea class="woocommerce-review-order__item-review-textarea" name="reviews[0][text]"></textarea>
							</li>
						</ul>
						<input type="hidden" name="cf-turnstile-response" id="cf-chl-widget-ab1_response" value="spent" />
						<textarea name="g-recaptcha-response" id="g-recaptcha-response">spent</textarea>
						<textarea name="g-recaptcha-response" id="g-recaptcha-response-2">spent</textarea>
						<input type="hidden" name="g-recaptcha-response" value="spent" />
						<textarea name="h-captcha-response" id="h-captcha-response-0xyz">spent</textarea>
						<button type="submit" class="woocommerce-review-order__submit">Submit</button>
					</form>
				</div>
			`;
			window.FormData = TestFormData;
			window.wcOrderReview = { review_rating_required: 'no' };
			window.turnstile = { reset: jest.fn() };
			window.grecaptcha = {
				reset: jest.fn( () => {
					throw new Error( 'Not ready.' );
				} ),
			};
			window.hcaptcha = { reset: jest.fn() };
			form = document.querySelector( 'form' );
			initializeReviewOrder();
			const textarea = form.querySelector( 'textarea' );
			textarea.value = 'Good.';
			textarea.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );

		afterEach( () => {
			delete window.turnstile;
			delete window.grecaptcha;
			delete window.hcaptcha;
		} );

		function respond( status ) {
			window.fetch = jest.fn().mockResolvedValue( {
				json: () =>
					Promise.resolve( {
						success: true,
						data: { results: { 0: { status } } },
					} ),
			} );
		}

		test( 'waits for a plugin that stops the submit and then sends the form itself', () => {
			respond( 'ok' );
			const stop = ( event ) => event.preventDefault();
			document.addEventListener( 'submit', stop );

			form.requestSubmit();
			document.removeEventListener( 'submit', stop );
			expect( window.fetch ).not.toHaveBeenCalled();

			form.submit();
			expect( window.fetch ).toHaveBeenCalledTimes( 1 );
		} );

		test( 'sends when a plugin clicks form.submit, as on the product form', () => {
			respond( 'ok' );
			form.submit.click();
			expect( window.fetch ).toHaveBeenCalledTimes( 1 );
		} );

		test( 'still sends when a plugin adds a control named submit', () => {
			respond( 'ok' );
			const wrapper = form.parentNode;
			const copy = form.cloneNode( true );
			copy.querySelector( 'button' ).name = 'submit';
			wrapper.replaceChildren( copy );
			// jsdom lets the assignment through, unlike browsers.
			Object.defineProperty( copy, 'submit', {
				get: () => copy.querySelector( 'button' ),
			} );
			initializeReviewOrder();
			const textarea = copy.querySelector( 'textarea' );
			textarea.value = 'Good.';
			textarea.dispatchEvent( new Event( 'input', { bubbles: true } ) );

			copy.submit.click();
			expect( window.fetch ).toHaveBeenCalledTimes( 1 );
		} );

		test( 'keeps a copy of the button in step, and sends through the original', () => {
			respond( 'ok' );
			const original = form.querySelector( 'button' );
			original.setAttribute( 'aria-disabled', 'true' );
			const copy = original.cloneNode( true );
			form.insertBefore( copy, original );
			form.querySelector( 'textarea' ).dispatchEvent(
				new Event( 'input', { bubbles: true } )
			);
			expect( copy.getAttribute( 'aria-disabled' ) ).toBe( 'false' );

			// A copy made while the button was off does not block the original.
			copy.setAttribute( 'aria-disabled', 'true' );
			const active = copy.cloneNode( true );
			active.setAttribute( 'aria-disabled', 'false' );
			form.insertBefore( active, copy );
			original.click();
			expect( window.fetch ).toHaveBeenCalledTimes( 1 );
			expect( active.getAttribute( 'aria-disabled' ) ).toBe( 'true' );
		} );

		test( 'asks for new codes when a review still has to be sent again', async () => {
			respond( 'error' );
			form.setAttribute( 'data-captcha-valid', 'yes' );
			form.requestSubmit();
			await flush();

			expect( form.hasAttribute( 'data-captcha-valid' ) ).toBe( false );
			expect( window.turnstile.reset.mock.calls ).toEqual( [
				[ 'cf-chl-widget-ab1' ],
			] );
			expect( window.grecaptcha.reset.mock.calls ).toEqual( [
				[ 0 ],
				[ '2' ],
			] );
			expect( window.hcaptcha.reset.mock.calls ).toEqual( [
				[ '0xyz' ],
			] );
			form.querySelectorAll( '[name$="-response"]' ).forEach(
				( field ) => expect( field.value ).toBe( '' )
			);
		} );

		test( 'leaves the codes alone once everything is saved', async () => {
			respond( 'ok' );
			form.requestSubmit();
			await flush();

			expect( window.turnstile.reset ).not.toHaveBeenCalled();
		} );
	} );

	test.each( [
		[ 'ltr', '4' ],
		[ 'rtl', '2' ],
	] )(
		'follows the visual star order for ArrowRight in %s',
		( direction, expected ) => {
			document.body.innerHTML = `
				<div class="woocommerce-star-rating" style="direction: ${ direction };">
					<input class="woocommerce-star-rating__input" name="rating" type="radio" value="5" data-label="Perfect" />
					<input class="woocommerce-star-rating__input" name="rating" type="radio" value="4" data-label="Good" />
					<input class="woocommerce-star-rating__input" name="rating" type="radio" value="3" data-label="Average" />
					<input class="woocommerce-star-rating__input" name="rating" type="radio" value="2" data-label="Not that bad" />
					<input class="woocommerce-star-rating__input" name="rating" type="radio" value="1" data-label="Very poor" />
				</div>
			`;

			initializeReviewOrder();

			// DOM order is 5..1, and RTL flips the row again.
			const third = document.querySelector(
				'.woocommerce-star-rating__input[value="3"]'
			);
			third.checked = true;
			third.focus();
			third.dispatchEvent(
				new window.KeyboardEvent( 'keydown', {
					key: 'ArrowRight',
					bubbles: true,
				} )
			);

			expect(
				document.querySelector(
					'.woocommerce-star-rating__input:checked'
				).value
			).toBe( expected );
		}
	);
} );
