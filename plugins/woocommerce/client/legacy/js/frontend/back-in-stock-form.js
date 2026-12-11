;(function ( $, document ) {

	/**
	 * Back in stock form manager.
	 *
	 * @param jQuery $form The form element.
	 */
	var BISFormManager = function( $variationsForm ) {

		// Properties.
		var self               = this;
		self.$variationsForm   = $variationsForm;
		self.product_id        = self.$variationsForm.data( 'product_id' );

		// The prompt renders after each variations form. A form drives only the prompt right after it,
		// wherever themes wrap them, so it can't drive the prompt of another form of the product on the page.
		var formSelector       = '.variations_form[data-product_id="' + self.product_id + '"]';
		var promptSelector     = '.wc_bis_form[data-bis-product-id="' + self.product_id + '"]';

		// jQuery keeps selections in document order, so the prompt is the element right after the form.
		var $both              = $( formSelector + ', ' + promptSelector );
		self.$formContainer    = $both.eq( $both.index( self.$variationsForm ) + 1 ).filter( promptSelector );

		// A prompt before every form, e.g. moved by a theme, belongs to the first form.
		if ( ! self.$formContainer.length && self.$variationsForm.is( $( formSelector ).first() ) ) {
			self.$formContainer = $both.first().filter( promptSelector );
		}

		if ( ! self.$formContainer.length ) {
			return;
		}

		self.$form             = self.$formContainer.find( 'form' );
		self.$formProductInput = self.$formContainer.find( 'input[name="wc_bis_product_id"]' );

		// The prompt's "already joined" notices are the ones right after it, up to the next form or prompt.
		var noticeSelector     = '.wc_bis_already_signed_up[data-bis-product-id="' + self.product_id + '"]';
		var $all               = $( formSelector + ', ' + promptSelector + ', ' + noticeSelector );
		var $after             = $all.slice( $all.index( self.$formContainer ) + 1 );
		var noticesEnd         = $after.index( $after.not( noticeSelector ).first() );
		self.$signedUpNotices  = noticesEnd === -1 ? $after : $after.slice( 0, noticesEnd );
		self.signedUpVariationIds = self.$formContainer.data( 'bis-signed-up-variations' ) || [];

		// Variation Events.
		self.$variationsForm.off( '.wc-bis-form' );
		self.$variationsForm.on( 'found_variation.wc-bis-form', { bisForm: self }, self.onFoundVariation );
		self.$variationsForm.on( 'show_variation.wc-bis-form', { bisForm: self }, self.onShowVariation );
		self.$variationsForm.on( 'reset_data.wc-bis-form', { bisForm: self }, self.onAnnounceReset );

		// Form Events.
		self.$form.off( '.wc-bis-form' );
		self.$form.on( 'submit.wc-bis-form', { bisForm: self }, self.onSendForm );
	};

	/**
	 * Handle found variation.
	 *
	 * @param {Event} event The event object.
	 * @param {Object} variation The variation object.
	 */
	BISFormManager.prototype.onFoundVariation = function( event, variation ) {
		var form = event.data.bisForm;
		if ( variation.is_in_stock && variation.is_purchasable ) {
			return;
		}

		if ( ! variation.variation_is_active || ! variation.variation_is_visible ) {
			return;
		}

		form.$formProductInput.val( variation.variation_id ).trigger( 'change' );
	};

	/**
	 * Handle show variation.
	 *
	 * @param {Event} event The event object.
	 * @param {Object} variation The variation object.
	 */
	BISFormManager.prototype.onShowVariation = function( event, variation ) {
		var form = event.data.bisForm;
		form.$signedUpNotices.prop( 'hidden', true );

		if ( variation.is_in_stock && variation.is_purchasable ) {
			form.$formContainer.prop( 'hidden', true );
			return;
		}

		if ( ! variation.variation_is_active || ! variation.variation_is_visible ) {
			form.$formContainer.prop( 'hidden', true );
			return;
		}

		// The shopper already signed up for this variation.
		if ( form.signedUpVariationIds.indexOf( variation.variation_id ) !== -1 ) {
			form.$formContainer.prop( 'hidden', true );
			form.$signedUpNotices.filter( '[data-bis-variation-id="' + variation.variation_id + '"]' ).prop( 'hidden', false );
			return;
		}

		form.$formContainer.prop( 'hidden', false );
	};

	/**
	 * Handle announce reset.
	 *
	 * @param {Event} event The event object.
	 */
	BISFormManager.prototype.onAnnounceReset = function( event ) {
		var form = event.data.bisForm;
		form.$signedUpNotices.prop( 'hidden', true );
		form.$formProductInput.val( form.product_id ).trigger( 'change' );
		form.$formContainer.prop( 'hidden', true );
	};

	/**
	 * Handle send form.
	 *
	 * @param {Event} event The event object.
	 */
	BISFormManager.prototype.onSendForm = function( event ) {

		var form = event.data.bisForm;
		if ( ! form.$variationsForm.length ) {
			return;
		}

		var $attributes = form.$variationsForm.find( '.variations select' );
		if ( $attributes.length ) {

			// Build dynamic hidden form fields.
			$attributes.each( function( index, el ) {

				var $attribute_field = $( el )
				var $input = $( '<input/>' );
				$input.val( $attribute_field.val() );
				$input.prop( 'name', $attribute_field.attr( 'name' ) );
				$input.prop( 'type', 'hidden' );
				if ( ! form.$form.find( 'input[name="' + $input.prop( 'name' ) + '"]' ).length ) {
					form.$form.append( $input );
				}
			} );
		}
	};

	/**
	 * Extend jQuery.
	 */
	$.fn.extend( {
		wc_back_in_stock_form: function() {
			return this.each( function() {
				new BISFormManager( $( this ) );
			} );
		}
	} );

	// Initialize the form manager on DOM ready.
	$( function() {
		$( '.variations_form' ).wc_back_in_stock_form();
	});

})( jQuery, document );
