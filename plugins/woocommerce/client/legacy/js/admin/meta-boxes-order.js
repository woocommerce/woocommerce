// eslint-disable-next-line max-len
/*global woocommerce_admin_meta_boxes, woocommerce_admin, accounting, woocommerce_admin_meta_boxes_order, wcSetClipboard, wcClearClipboard, wc_enhanced_select_params */

jQuery( function ( $ ) {

	// Stand-in wcTracks.recordEvent in case tracks is not available (for any reason).
	window.wcTracks = window.wcTracks || {};
	window.wcTracks.recordEvent = window.wcTracks.recordEvent  || function() { };

	/**
	 * Order Data Panel
	 */
	var wc_meta_boxes_order = {
		states: null,
		init: function() {
			if (
				! (
					typeof woocommerce_admin_meta_boxes_order === 'undefined' ||
					typeof woocommerce_admin_meta_boxes_order.countries === 'undefined'
				)
			) {
				/* State/Country select boxes */
				this.states = JSON.parse( woocommerce_admin_meta_boxes_order.countries.replace( /&quot;/g, '"' ) );
			}

			$( '.js_field-country' ).selectWoo().on( 'change', this.change_country );
			$( '.js_field-country' ).trigger( 'change', [ true ] );
			$( document.body ).on( 'change', 'select.js_field-state', this.change_state );
			$( '#woocommerce-order-actions input, #woocommerce-order-actions a' ).on( 'click', function() {
				window.onbeforeunload = '';
			});
			$( 'a.edit_address' ).on( 'click', this.edit_address );
			$( 'a.billing-same-as-shipping' ).on( 'click', this.copy_billing_to_shipping );
			$( 'a.load_customer_billing' ).on( 'click', this.load_billing );
			$( 'a.load_customer_shipping' ).on( 'click', this.load_shipping );
			$( '#customer_user' ).on( 'change', this.change_customer_user );
			// The order edit form is form#order with HPOS and form#post with posts storage.
			$( document.body ).on(
				'submit',
				'form#order, form#post',
				this.prevent_double_submit
			);
			$( window ).on( 'pageshow', this.reset_double_submit );
		},

		/**
		 * Ignore repeat submissions of the order form, e.g. from a double-click on Update. The server
		 * runs the selected order action on every submission it receives, so only the first may go through.
		 *
		 * Bound to the body so handlers on the form itself run first and can still cancel the submission.
		 */
		prevent_double_submit: function ( e ) {
			var $form = $( this ),
				$buttons;

			if ( $form.data( 'wc-order-submitting' ) ) {
				e.preventDefault();
				return;
			}

			if ( e.isDefaultPrevented() ) {
				return;
			}

			// Skip buttons that are already disabled, so unlocking leaves them as they were.
			$buttons = $form
				.find( '#woocommerce-order-actions :submit' )
				.not( '.disabled, [aria-disabled="true"]' )
				.addClass( 'disabled' )
				.attr( 'aria-disabled', 'true' );
			$form.data( 'wc-order-submitting', $buttons );

			// Handlers further up the page run after this one and can still cancel the submission.
			setTimeout( function () {
				if (
					e.isDefaultPrevented() ||
					( e.originalEvent && e.originalEvent.defaultPrevented )
				) {
					wc_meta_boxes_order.unlock_order_form( $form );
				}
			} );
		},

		/**
		 * Unlock the order form when the browser restores the page from its back/forward cache.
		 */
		reset_double_submit: function ( e ) {
			if ( ! e.originalEvent.persisted ) {
				return;
			}

			$( 'form#order, form#post' ).each( function () {
				wc_meta_boxes_order.unlock_order_form( $( this ) );
			} );
		},

		/**
		 * Restore the Order actions buttons that were disabled when the form was locked, and clear the lock.
		 */
		unlock_order_form: function ( $form ) {
			var $buttons = $form.data( 'wc-order-submitting' );

			if ( $buttons ) {
				$buttons
					.removeClass( 'disabled' )
					.removeAttr( 'aria-disabled' );
				$form.removeData( 'wc-order-submitting' );
			}
		},

		change_country: function( e, stickValue ) {
			// Check for stickValue before using it
			if ( typeof stickValue === 'undefined' ){
				stickValue = false;
			}

			// Prevent if we don't have the metabox data
			if ( wc_meta_boxes_order.states === null ){
				return;
			}

			var $this = $( this ),
				country = $this.val(),
				$state = $this.parents( 'div.edit_address' ).find( ':input.js_field-state' ),
				$parent = $state.parent(),
				stateValue = $state.val(),
				input_name = $state.attr( 'name' ),
				input_id = $state.attr( 'id' ),
				value = $this.data( 'woocommerce.stickState-' + country ) ? $this.data( 'woocommerce.stickState-' + country ) : stateValue,
				placeholder = $state.attr( 'placeholder' ),
				$newstate;

			if ( stickValue ){
				$this.data( 'woocommerce.stickState-' + country, value );
			}

			// Remove the previous DOM element
			$parent.show().find( '.select2-container' ).remove();

			if ( ! $.isEmptyObject( wc_meta_boxes_order.states[ country ] ) ) {
				var state = wc_meta_boxes_order.states[ country ],
					$defaultOption = $( '<option value=""></option>' )
						.text( woocommerce_admin_meta_boxes_order.i18n_select_state_text );

				$newstate = $( '<select></select>' )
					.prop( 'id', input_id )
					.prop( 'name', input_name )
					.prop( 'placeholder', placeholder )
					.addClass( 'js_field-state select short' )
					.append( $defaultOption );

				$.each( state, function( index ) {
					var $option = $( '<option></option>' )
						.prop( 'value', index )
						.text( state[ index ] );
					if ( index === stateValue ) {
						$option.prop( 'selected' );
					}
					$newstate.append( $option );
				} );

				$newstate.val( value );

				$state.replaceWith( $newstate );

				$newstate.show().selectWoo().hide().trigger( 'change' );
			} else {
				$newstate = $( '<input type="text" />' )
					.prop( 'id', input_id )
					.prop( 'name', input_name )
					.prop( 'placeholder', placeholder )
					.addClass( 'js_field-state' )
					.val( stateValue );
				$state.replaceWith( $newstate );
			}

			// This event has a typo - deprecated in 2.5.0
			$( document.body ).trigger( 'contry-change.woocommerce', [country, $( this ).closest( 'div' )] );
			$( document.body ).trigger( 'country-change.woocommerce', [country, $( this ).closest( 'div' )] );
		},

		change_state: function() {
			// Here we will find if state value on a select has changed and stick it to the country data
			var $this = $( this ),
				state = $this.val(),
				$country = $this.parents( 'div.edit_address' ).find( ':input.js_field-country' ),
				country = $country.val();

			$country.data( 'woocommerce.stickState-' + country, state );
		},

		init_tiptip: function() {
			$( '#tiptip_holder' ).removeAttr( 'style' );
			$( '#tiptip_arrow' ).removeAttr( 'style' );
			$( '.tips' ).tipTip({
				'attribute': 'data-tip',
				'fadeIn': 50,
				'fadeOut': 50,
				'delay': 200,
				'keepAlive': true
			});
		},

		edit_address: function( e ) {
			e.preventDefault();

			var $this          = $( this ),
				$wrapper       = $this.closest( '.order_data_column' ),
				$edit_address  = $wrapper.find( 'div.edit_address' ),
				$address       = $wrapper.find( 'div.address' ),
				$country_input = $edit_address.find( '.js_field-country' ),
				$state_input   = $edit_address.find( '.js_field-state' ),
				is_billing     = Boolean( $edit_address.find( 'input[name^="_billing_"]' ).length );

			$address.hide();
			$this.parent().find( 'a' ).toggle();

			if ( ! $country_input.val() ) {
				$country_input.val( woocommerce_admin_meta_boxes_order.default_country ).trigger( 'change' );
				$state_input.val( woocommerce_admin_meta_boxes_order.default_state ).trigger( 'change' );
			}

			$edit_address.show();

			var event_name = is_billing ? 'order_edit_billing_address_click' : 'order_edit_shipping_address_click';
			window.wcTracks.recordEvent( event_name, {
				order_id: woocommerce_admin_meta_boxes.post_id,
				status: $( '#order_status' ).val()
			} );
		},

		change_customer_user: function() {
			if ( ! $( '#_billing_country' ).val() ) {
				$( 'a.edit_address' ).trigger( 'click' );
				wc_meta_boxes_order.load_billing( true );
				wc_meta_boxes_order.load_shipping( true );
			}
		},

		load_billing: function( force ) {
			if ( true === force || window.confirm( woocommerce_admin_meta_boxes.load_billing ) ) {

				// Get user ID to load data for
				var user_id = $( '#customer_user' ).val();

				if ( ! user_id ) {
					window.alert( woocommerce_admin_meta_boxes.no_customer_selected );
					return false;
				}

				var data = {
					user_id : user_id,
					action  : 'woocommerce_get_customer_details',
					security: woocommerce_admin_meta_boxes.get_customer_details_nonce
				};

				$( this ).closest( 'div.edit_address' ).block({
					message: null,
					overlayCSS: {
						background: '#fff',
						opacity: 0.6
					}
				});

				$.ajax({
					url: woocommerce_admin_meta_boxes.ajax_url,
					data: data,
					type: 'POST',
					success: function( response ) {
						if ( response && response.billing ) {
							$.each( response.billing, function( key, data ) {
								$( ':input#_billing_' + key ).val( data ).trigger( 'change' );
							});
						}
						$( 'div.edit_address' ).unblock();
					}
				});
			}
			return false;
		},

		load_shipping: function( force ) {
			if ( true === force || window.confirm( woocommerce_admin_meta_boxes.load_shipping ) ) {

				// Get user ID to load data for
				var user_id = $( '#customer_user' ).val();

				if ( ! user_id ) {
					window.alert( woocommerce_admin_meta_boxes.no_customer_selected );
					return false;
				}

				var data = {
					user_id:      user_id,
					action:       'woocommerce_get_customer_details',
					security:     woocommerce_admin_meta_boxes.get_customer_details_nonce
				};

				$( this ).closest( 'div.edit_address' ).block({
					message: null,
					overlayCSS: {
						background: '#fff',
						opacity: 0.6
					}
				});

				$.ajax({
					url: woocommerce_admin_meta_boxes.ajax_url,
					data: data,
					type: 'POST',
					success: function( response ) {
						if ( response && response.billing ) {
							$.each( response.shipping, function( key, data ) {
								$( ':input#_shipping_' + key ).val( data ).trigger( 'change' );
							});
						}
						$( 'div.edit_address' ).unblock();
					}
				});
			}
			return false;
		},

		copy_billing_to_shipping: function() {
			if ( window.confirm( woocommerce_admin_meta_boxes.copy_billing ) ) {
				$('.order_data_column :input[name^="_billing_"]').each( function() {
					var input_name = $(this).attr('name');
					input_name     = input_name.replace( '_billing_', '_shipping_' );
					$( ':input#' + input_name ).val( $(this).val() ).trigger( 'change' );
				});
			}
			return false;
		}
	};

	/**
	 * Order Items Panel
	 */
	var wc_meta_boxes_order_items = {
		init: function() {
			this.stupidtable.init();

			$( '#woocommerce-order-items' )
				.on( 'click', 'button.add-line-item', this.add_line_item )
				.on( 'click', 'button.add-coupon', this.add_coupon )
				.on( 'click', 'a.remove-coupon', this.remove_coupon )
				.on( 'click', 'button.refund-items', this.refund_items )
				.on( 'click', '.cancel-action', this.cancel )
				.on( 'click', '.refund-actions .cancel-action', this.track_cancel )
				.on( 'click', 'button.add-order-item', this.add_item )
				.on( 'click', 'button.add-order-fee', this.add_fee )
				.on( 'click', 'button.add-order-shipping', this.add_shipping )
				.on( 'click', 'button.add-order-tax', this.add_tax )
				.on( 'click', 'button.save-action', this.save_line_items )
				.on( 'click', 'a.delete-order-tax', this.delete_tax )
				.on( 'click', 'button.calculate-action', this.recalculate )
				.on( 'click', 'a.edit-order-item', this.edit_item )
				.on( 'click', '.wc-order-item-thumbnail img', this.show_thumbnail )
				.on( 'click', 'a.delete-order-item', this.delete_item )
				.on( 'change', 'select.shipping_method', this.shipping_method_changed )

				// Refunds
				.on( 'click', '.delete_refund', this.refunds.delete_refund )
				.on( 'click', 'button.do-api-refund, button.do-manual-refund', this.refunds.do_refund )
				.on( 'change', '.refund input.refund_line_total, .refund input.refund_line_tax', this.refunds.input_changed )
				.on( 'change keyup', '.wc-order-refund-items #refund_amount', this.refunds.amount_changed )
				.on( 'change', 'input.refund_order_item_qty', this.refunds.refund_quantity_changed )
				.on( 'input', 'input.refund_order_item_qty', this.refunds.update_restock_checkbox )
				.on( 'change', '#restock_refunded_items', this.refunds.update_restock_checkbox )

				// Qty
				.on( 'change', 'input.quantity', this.quantity_changed )

				// Subtotal/total
				.on( 'keyup change', '.split-input :input', function() {
					var $subtotal = $( this ).parent().prev().find(':input');
					if ( $subtotal && ( $subtotal.val() === '' || $subtotal.is( '.match-total' ) ) ) {
						$subtotal.val( $( this ).val() ).addClass( 'match-total' );
					}
				})

				.on( 'keyup', '.split-input :input', function() {
					$( this ).removeClass( 'match-total' );
				})

				// Meta
				.on( 'click', 'button.add_order_item_meta', this.item_meta.add )
				.on( 'click', 'button.remove_order_item_meta', this.item_meta.remove )

				// Reload items
				.on( 'wc_order_items_reload', this.reload_items )
				.on( 'wc_order_items_reloaded', this.reloaded_items );

			$( document.body )
				.on( 'wc_backbone_modal_loaded', this.backbone.init )
				.on( 'wc_backbone_modal_before_response', this.backbone.validate_response )
				.on( 'wc_backbone_modal_response', this.backbone.response );
		},

		/**
		 * Opens the image of an order item thumbnail, as output by the
		 * woocommerce_admin_order_item_thumbnail filter, full size in a lightbox.
		 *
		 * @param {Event} event Click event.
		 */
		show_thumbnail: function( event ) {
			var thumbnail = event.currentTarget;
			var src       = thumbnail.getAttribute( 'src' );

			// Leave images wrapped in a link to the extension that added it.
			// Skip if a lightbox is already open, e.g. when init() has bound this handler twice.
			if ( ! src || $( thumbnail ).closest( 'a' ).length || document.querySelector( '.wc-order-item-lightbox' ) ) {
				return;
			}

			var previousFocus = document.activeElement;
			var overlay       = document.createElement( 'div' );
			var image         = document.createElement( 'img' );

			overlay.className = 'wc-order-item-lightbox';
			overlay.tabIndex  = -1;
			overlay.setAttribute( 'role', 'dialog' );
			overlay.setAttribute( 'aria-modal', 'true' );
			image.alt         = thumbnail.getAttribute( 'alt' ) || '';
			// Unfiltered thumbnails carry the full-size URL; filtered ones keep their own src.
			// Fall back to the displayed image if the full-size URL does not load.
			var fullSrc = thumbnail.parentNode.getAttribute( 'data-full-src' );
			if ( fullSrc ) {
				image.onerror = function() {
					image.onerror = null;
					image.src     = src;
				};
			}
			image.src = fullSrc || src;
			overlay.appendChild( image );

			var close = function( e ) {
				if ( e.type === 'keydown' && e.key !== 'Escape' ) {
					// Keep focus on the overlay so the page behind it can't be reached.
					if ( e.key === 'Tab' ) {
						e.preventDefault();
					}
					return;
				}
				document.removeEventListener( 'keydown', close );
				overlay.remove();
				if ( previousFocus && document.body.contains( previousFocus ) ) {
					previousFocus.focus();
				}
			};

			overlay.addEventListener( 'click', function( e ) {
				if ( e.target === overlay ) {
					close( e );
				}
			} );
			document.addEventListener( 'keydown', close );
			document.body.appendChild( overlay );
			overlay.focus();
		},

		block: function() {
			$( '#woocommerce-order-items' ).block({
				message: null,
				overlayCSS: {
					background: '#fff',
					opacity: 0.6
				}
			});
		},

		unblock: function() {
			$( '#woocommerce-order-items' ).unblock();
		},

		filter_data: function( handle, data ) {
			const filteredData = $( '#woocommerce-order-items' )
				.triggerHandler(
					`woocommerce_order_meta_box_${handle}_ajax_data`,
					[ data ]
				);

			if ( filteredData ) {
				return filteredData;
			}

			return data;
		},

		reload_items: function() {
			var data = {
				order_id: woocommerce_admin_meta_boxes.post_id,
				action:   'woocommerce_load_order_items',
				security: woocommerce_admin_meta_boxes.order_item_nonce
			};

			data = wc_meta_boxes_order_items.filter_data( 'reload_items', data );

			wc_meta_boxes_order_items.block();

			$.ajax({
				url:  woocommerce_admin_meta_boxes.ajax_url,
				data: data,
				type: 'POST',
				success: function( response ) {
					$( '#woocommerce-order-items' ).find( '.inside' ).empty();
					$( '#woocommerce-order-items' ).find( '.inside' ).append( response );
					wc_meta_boxes_order_items.reloaded_items();
					wc_meta_boxes_order_items.unblock();
				}
			});
		},

		reloaded_items: function() {
			wc_meta_boxes_order.init_tiptip();
			wc_meta_boxes_order_items.stupidtable.init();
		},

		shipping_method_changed: function() {
			var $select       = $( this );
			var $name         = $select.closest( 'tr.shipping' ).find( 'input.shipping_method_name' );
			var title         = $select.find( 'option:selected' ).text();
			var previousTitle = $select.data( 'selected-title' ) || $select.find( 'option' ).filter( function() {
				return this.defaultSelected;
			} ).text();
			var currentTitle  = $name.val();
			var defaultTitle  = $name.data( 'default-shipping-title' );
			var nextTitle     = defaultTitle;

			if (
				currentTitle
				&& currentTitle !== defaultTitle
				&& currentTitle !== previousTitle
			) {
				nextTitle = currentTitle;
			} else if ( $select.val() && 'other' !== $select.val() ) {
				nextTitle = title;
			}

			$select.data( 'selected-title', title );

			if ( currentTitle !== nextTitle ) {
				$name.val( nextTitle ).trigger( 'change' );
			}
		},

		// When the qty is changed, increase or decrease costs
		quantity_changed: function() {
			var $row          = $( this ).closest( 'tr.item' );
			var qty           = $( this ).val();
			var o_qty         = $( this ).attr( 'data-qty' );
			var line_total    = $( 'input.line_total', $row );
			var line_subtotal = $( 'input.line_subtotal', $row );

			// Totals
			var unit_total = accounting.unformat( line_total.attr( 'data-total' ), woocommerce_admin.mon_decimal_point ) / o_qty;
			line_total.val(
				parseFloat( accounting.formatNumber( unit_total * qty, woocommerce_admin_meta_boxes.rounding_precision, '' ) )
					.toString()
					.replace( '.', woocommerce_admin.mon_decimal_point )
			);

			var unit_subtotal = accounting.unformat( line_subtotal.attr( 'data-subtotal' ), woocommerce_admin.mon_decimal_point ) / o_qty;
			line_subtotal.val(
				parseFloat( accounting.formatNumber( unit_subtotal * qty, woocommerce_admin_meta_boxes.rounding_precision, '' ) )
					.toString()
					.replace( '.', woocommerce_admin.mon_decimal_point )
			);

			// Taxes
			$( 'input.line_tax', $row ).each( function() {
				var $line_total_tax    = $( this );
				var tax_id             = $line_total_tax.data( 'tax_id' );
				var unit_total_tax     = accounting.unformat(
					$line_total_tax.attr( 'data-total_tax' ),
					woocommerce_admin.mon_decimal_point
				) / o_qty;
				var $line_subtotal_tax = $( 'input.line_subtotal_tax[data-tax_id="' + tax_id + '"]', $row );
				var unit_subtotal_tax  = accounting.unformat(
					$line_subtotal_tax.attr( 'data-subtotal_tax' ),
					woocommerce_admin.mon_decimal_point
				) / o_qty;

				if ( 0 < unit_total_tax ) {
					$line_total_tax.val(
						parseFloat( accounting.formatNumber( unit_total_tax * qty, woocommerce_admin_meta_boxes.rounding_precision, '' ) )
							.toString()
							.replace( '.', woocommerce_admin.mon_decimal_point )
					);
				}

				if ( 0 < unit_subtotal_tax ) {
					$line_subtotal_tax.val(
						parseFloat( accounting.formatNumber(
							unit_subtotal_tax * qty,
							woocommerce_admin_meta_boxes.rounding_precision,
							''
						) )
							.toString()
							.replace( '.', woocommerce_admin.mon_decimal_point )
					);
				}
			});

			$( this ).trigger( 'quantity_changed' );
		},

		add_line_item: function() {
			$( 'div.wc-order-add-item' ).slideDown();
			$( 'div.wc-order-data-row-toggle' ).not( 'div.wc-order-add-item' ).slideUp();

			window.wcTracks.recordEvent( 'order_edit_add_items_click', {
				order_id: woocommerce_admin_meta_boxes.post_id,
				status: $( '#order_status' ).val()
			} );

			return false;
		},

		add_coupon: function() {
			window.wcTracks.recordEvent( 'order_edit_add_coupon_click', {
				order_id: woocommerce_admin_meta_boxes.post_id,
				status: $( '#order_status' ).val()
			} );

			var value = window.prompt( woocommerce_admin_meta_boxes.i18n_apply_coupon );

			if ( null == value ) {
				window.wcTracks.recordEvent( 'order_edit_add_coupon_cancel', {
					order_id: woocommerce_admin_meta_boxes.post_id,
					status: $( '#order_status' ).val()
				} );
			} else {
				wc_meta_boxes_order_items.block();

				var user_id    = $( '#customer_user' ).val();
				var user_email = $( '#_billing_email' ).val();

				var data = $.extend( {}, wc_meta_boxes_order_items.get_taxable_address(), {
					action     : 'woocommerce_add_coupon_discount',
					dataType   : 'json',
					order_id   : woocommerce_admin_meta_boxes.post_id,
					security   : woocommerce_admin_meta_boxes.order_item_nonce,
					coupon     : value,
					user_id    : user_id,
					user_email : user_email
				} );

				data = wc_meta_boxes_order_items.filter_data( 'add_coupon', data );

				$.ajax( {
					url:     woocommerce_admin_meta_boxes.ajax_url,
					data:    data,
					type:    'POST',
					success: function( response ) {
						if ( response.success ) {
							$( '#woocommerce-order-items' ).find( '.inside' ).empty();
							$( '#woocommerce-order-items' ).find( '.inside' ).append( response.data.html );

							// Update notes.
							wc_meta_boxes_order_notes.load_notes( 1 );

							wc_meta_boxes_order_items.reloaded_items();
							wc_meta_boxes_order_items.unblock();
						} else {
							window.alert( response.data.error );
						}
						wc_meta_boxes_order_items.unblock();
					},
					complete: function() {
						window.wcTracks.recordEvent( 'order_edit_added_coupon', {
							order_id: data.order_id,
							status: $( '#order_status' ).val()
						} );
					}
				} );
			}
			return false;
		},

		remove_coupon: function() {
			var $this = $( this );
			wc_meta_boxes_order_items.block();

			var data = $.extend( {}, wc_meta_boxes_order_items.get_taxable_address(), {
				action : 'woocommerce_remove_order_coupon',
				paginate_notes: true,
				dataType : 'json',
				order_id : woocommerce_admin_meta_boxes.post_id,
				security : woocommerce_admin_meta_boxes.order_item_nonce,
				coupon : $this.data( 'code' )
			} );

			data = wc_meta_boxes_order_items.filter_data( 'remove_coupon', data );

			$.post( woocommerce_admin_meta_boxes.ajax_url, data, function( response ) {
				if ( response.success ) {
					$( '#woocommerce-order-items' ).find( '.inside' ).empty();
					$( '#woocommerce-order-items' ).find( '.inside' ).append( response.data.html );

					// Update notes.
					if ( response.data.notes_html ) {
						wc_meta_boxes_order_notes.load_notes( 1 );
					}

					wc_meta_boxes_order_items.reloaded_items();
					wc_meta_boxes_order_items.unblock();
				} else {
					window.alert( response.data.error );
				}
				wc_meta_boxes_order_items.unblock();
			});
		},

		refund_items: function() {
			$( 'div.wc-order-refund-items' ).slideDown();
			$( 'div.wc-order-data-row-toggle' ).not( 'div.wc-order-refund-items' ).slideUp();
			$( 'div.wc-order-totals-items' ).slideUp();
			$( '#woocommerce-order-items' ).find( 'div.refund' ).show();
			$( '.wc-order-edit-line-item .wc-order-edit-line-item-actions' ).hide();
			wc_meta_boxes_order_items.refunds.update_restock_checkbox();

			window.wcTracks.recordEvent( 'order_edit_refund_button_click', {
				order_id: woocommerce_admin_meta_boxes.post_id,
				status: $( '#order_status' ).val()
			} );

			return false;
		},

		cancel: function() {
			$( 'div.wc-order-data-row-toggle' ).not( 'div.wc-order-bulk-actions' ).slideUp();
			$( 'div.wc-order-bulk-actions' ).slideDown();
			$( 'div.wc-order-totals-items' ).slideDown();
			$( '#woocommerce-order-items' ).find( 'div.refund' ).hide();
			$( '.wc-order-edit-line-item .wc-order-edit-line-item-actions' ).show();

			// Reload the items
			if ( 'true' === $( this ).attr( 'data-reload' ) ) {
				wc_meta_boxes_order_items.reload_items();
			}

			window.wcTracks.recordEvent( 'order_edit_add_items_cancelled', {
				order_id: woocommerce_admin_meta_boxes.post_id,
				status: $( '#order_status' ).val()
			} );

			return false;
		},

		track_cancel: function() {
			window.wcTracks.recordEvent( 'order_edit_refund_cancel', {
				order_id: woocommerce_admin_meta_boxes.post_id,
				status: $( '#order_status' ).val()
			} );
		},

		add_item: function() {
			$( this ).WCBackboneModal({
				template: 'wc-modal-add-products'
			});

			return false;
		},

		add_fee: function() {
			window.wcTracks.recordEvent( 'order_edit_add_fee_click', {
				order_id: woocommerce_admin_meta_boxes.post_id,
				status: $( '#order_status' ).val()
			} );

			var value = window.prompt( woocommerce_admin_meta_boxes.i18n_add_fee );

			if ( null == value ) {
				window.wcTracks.recordEvent( 'order_edit_add_fee_cancel', {
					order_id: woocommerce_admin_meta_boxes.post_id,
					status: $( '#order_status' ).val()
				} );
			} else {
				wc_meta_boxes_order_items.block();

				var data = $.extend( {}, wc_meta_boxes_order_items.get_taxable_address(), {
					action  : 'woocommerce_add_order_fee',
					dataType: 'json',
					order_id: woocommerce_admin_meta_boxes.post_id,
					security: woocommerce_admin_meta_boxes.order_item_nonce,
					amount  : value
				} );

				data = wc_meta_boxes_order_items.filter_data( 'add_fee', data );

				$.post( woocommerce_admin_meta_boxes.ajax_url, data, function( response ) {
					if ( response.success ) {
						$( '#woocommerce-order-items' ).find( '.inside' ).empty();
						$( '#woocommerce-order-items' ).find( '.inside' ).append( response.data.html );
						wc_meta_boxes_order_items.reloaded_items();
						wc_meta_boxes_order_items.unblock();
						window.wcTracks.recordEvent( 'order_edit_added_fee', {
							order_id: woocommerce_admin_meta_boxes.post_id,
							status: $( '#order_status' ).val()
						} );
					} else {
						window.alert( response.data.error );
					}
					wc_meta_boxes_order.init_tiptip();
					wc_meta_boxes_order_items.unblock();
				});
			}
			return false;
		},

		add_shipping: function() {
			wc_meta_boxes_order_items.block();

			var data = {
				action   : 'woocommerce_add_order_shipping',
				order_id : woocommerce_admin_meta_boxes.post_id,
				security : woocommerce_admin_meta_boxes.order_item_nonce,
				dataType : 'json'
			};

			data = wc_meta_boxes_order_items.filter_data( 'add_shipping', data );

			$.post( woocommerce_admin_meta_boxes.ajax_url, data, function( response ) {
				if ( response.success ) {
					$( 'table.woocommerce_order_items tbody#order_shipping_line_items' ).append( response.data.html );
					window.wcTracks.recordEvent( 'order_edit_add_shipping', {
						order_id: woocommerce_admin_meta_boxes.post_id,
						status: $( '#order_status' ).val()
					} );
				} else {
					window.alert( response.data.error );
				}
				wc_meta_boxes_order.init_tiptip();
				wc_meta_boxes_order_items.unblock();
			});

			return false;
		},

		add_tax: function() {
			$( this ).WCBackboneModal({
				template: 'wc-modal-add-tax'
			});
			return false;
		},

		/**
		 * Return the first of the given inputs whose value is below its min
		 * attribute, or null when none is. Only the minimum (rangeUnderflow)
		 * is checked; other constraints are deliberately ignored so they keep
		 * their previous behaviour.
		 *
		 * @param {NodeList|jQuery} inputs Quantity inputs to check.
		 * @return {HTMLInputElement|null} First input below its minimum.
		 */
		find_input_with_qty_below_min: function( inputs ) {
			return Array.prototype.find.call( inputs, function( input ) {
				return input.validity.rangeUnderflow;
			} ) || null;
		},

		/**
		 * Check the quantity inputs in the items panel against their minimum
		 * and their step, revealing and reporting the first one that fails.
		 *
		 * @return {boolean} True when every quantity input meets its minimum and step.
		 */
		validate_quantity_inputs: function() {
			var input = Array.prototype.find.call(
				document.querySelectorAll( '#woocommerce-order-items input.quantity' ),
				function( quantity_input ) {
					return quantity_input.validity.rangeUnderflow || quantity_input.validity.stepMismatch;
				}
			);

			if ( ! input ) {
				return true;
			}

			var row = $( input ).closest( 'tr' );
			row.find( '.view' ).hide();
			row.find( '.edit' ).show();
			input.reportValidity();
			return false;
		},

		edit_item: function() {
			$( this ).closest( 'tr' ).find( '.view' ).hide();
			$( this ).closest( 'tr' ).find( '.edit' ).show();
			$( this ).hide();
			$( 'button.add-line-item' ).trigger( 'click' );
			$( 'button.cancel-action' ).attr( 'data-reload', true );
			window.wcTracks.recordEvent( 'order_edit_edit_item_click', {
				order_id: woocommerce_admin_meta_boxes.post_id,
				status: $( '#order_status' ).val()
			} );
			return false;
		},

		delete_item: function() {
			var notice = woocommerce_admin_meta_boxes.remove_item_notice;

			if ( $( this ).parents( 'tbody#order_fee_line_items' ).length ) {
				notice = woocommerce_admin_meta_boxes.remove_fee_notice;
			}

			if ( $( this ).parents( 'tbody#order_shipping_line_items' ).length ) {
				notice = woocommerce_admin_meta_boxes.remove_shipping_notice;
			}

			var answer = window.confirm( notice );

			if ( answer ) {
				var $item         = $( this ).closest( 'tr.item, tr.fee, tr.shipping' );
				var order_item_id = $item.attr( 'data-order_item_id' );

				wc_meta_boxes_order_items.block();

				var data = $.extend( {}, wc_meta_boxes_order_items.get_taxable_address(), {
					order_id      : woocommerce_admin_meta_boxes.post_id,
					order_item_ids: order_item_id,
					action        : 'woocommerce_remove_order_item',
					paginate_notes: true,
					security      : woocommerce_admin_meta_boxes.order_item_nonce
				} );

				// Check if items have changed, if so pass them through so we can save them before deleting.
				if ( 'true' === $( 'button.cancel-action' ).attr( 'data-reload' ) ) {
					data.items = $( 'table.woocommerce_order_items :input[name], .wc-order-totals-items :input[name]' ).serialize();
				}

				data = wc_meta_boxes_order_items.filter_data( 'delete_item', data );

				$.ajax({
					url:     woocommerce_admin_meta_boxes.ajax_url,
					data:    data,
					type:    'POST',
					success: function( response ) {
						if ( response.success ) {
							$( '#woocommerce-order-items' ).find( '.inside' ).empty();
							$( '#woocommerce-order-items' ).find( '.inside' ).append( response.data.html );

							// Update notes.
							wc_meta_boxes_order_notes.load_notes( 1 );

							wc_meta_boxes_order_items.reloaded_items();
							wc_meta_boxes_order_items.unblock();
						} else {
							window.alert( response.data.error );
						}
						wc_meta_boxes_order_items.unblock();
					},
					complete: function() {
						window.wcTracks.recordEvent( 'order_edit_remove_item', {
							order_id: woocommerce_admin_meta_boxes.post_id,
							status: $( '#order_status' ).val()
						} );
					}
				});
			}
			return false;
		},

		delete_tax: function() {
			if ( window.confirm( woocommerce_admin_meta_boxes.i18n_delete_tax ) ) {
				wc_meta_boxes_order_items.block();

				var data = {
					action:   'woocommerce_remove_order_tax',
					rate_id:  $( this ).attr( 'data-rate_id' ),
					order_id: woocommerce_admin_meta_boxes.post_id,
					security: woocommerce_admin_meta_boxes.order_item_nonce
				};

				data = wc_meta_boxes_order_items.filter_data( 'delete_tax', data );

				$.ajax({
					url:  woocommerce_admin_meta_boxes.ajax_url,
					data: data,
					type: 'POST',
					success: function( response ) {
						if ( response.success ) {
							$( '#woocommerce-order-items' ).find( '.inside' ).empty();
							$( '#woocommerce-order-items' ).find( '.inside' ).append( response.data.html );
							wc_meta_boxes_order_items.reloaded_items();
							wc_meta_boxes_order_items.unblock();
						} else {
							window.alert( response.data.error );
						}
						wc_meta_boxes_order_items.unblock();
					},
					complete: function() {
						window.wcTracks.recordEvent( 'order_edit_delete_tax', {
							order_id: data.order_id,
							status: $( '#order_status' ).val()
						} );
					}
				});
			} else {
				window.wcTracks.recordEvent( 'order_edit_delete_tax_cancel', {
					order_id: woocommerce_admin_meta_boxes.post_id,
					status: $( '#order_status' ).val()
				} );
			}
			return false;
		},

		get_taxable_address: function() {
			var country          = '';
			var state            = '';
			var postcode         = '';
			var city             = '';

			if ( 'shipping' === woocommerce_admin_meta_boxes.tax_based_on ) {
				country  = $( '#_shipping_country' ).val();
				state    = $( '#_shipping_state' ).val();
				postcode = $( '#_shipping_postcode' ).val();
				city     = $( '#_shipping_city' ).val();
			}

			if ( 'billing' === woocommerce_admin_meta_boxes.tax_based_on || ! country ) {
				country  = $( '#_billing_country' ).val();
				state    = $( '#_billing_state' ).val();
				postcode = $( '#_billing_postcode' ).val();
				city     = $( '#_billing_city' ).val();
			}

			return {
				country:  country,
				state:    state,
				postcode: postcode,
				city:     city
			};
		},

		recalculate: function() {
			if ( window.confirm( woocommerce_admin_meta_boxes.calc_totals ) ) {
				wc_meta_boxes_order_items.block();

				var data = $.extend( {}, wc_meta_boxes_order_items.get_taxable_address(), {
					action:   'woocommerce_calc_line_taxes',
					order_id: woocommerce_admin_meta_boxes.post_id,
					items:    $( 'table.woocommerce_order_items :input[name], .wc-order-totals-items :input[name]' ).serialize(),
					security: woocommerce_admin_meta_boxes.calc_totals_nonce
				} );

				data = wc_meta_boxes_order_items.filter_data( 'recalculate', data );

				$( document.body ).trigger( 'order-totals-recalculate-before', data );

				$.ajax({
					url:  woocommerce_admin_meta_boxes.ajax_url,
					data: data,
					type: 'POST',
					success: function( response ) {
						$( '#woocommerce-order-items' ).find( '.inside' ).empty();
						$( '#woocommerce-order-items' ).find( '.inside' ).append( response );
						wc_meta_boxes_order_items.reloaded_items();
						wc_meta_boxes_order_items.unblock();

						$( document.body ).trigger( 'order-totals-recalculate-success', response );
					},
					complete: function( response ) {
						$( document.body ).trigger( 'order-totals-recalculate-complete', response );

						window.wcTracks.recordEvent( 'order_edit_recalc_totals', {
							order_id: woocommerce_admin_meta_boxes.post_id,
							ok_cancel: 'OK',
							status: $( '#order_status' ).val()
						} );
					}
				});
			} else {
				window.wcTracks.recordEvent( 'order_edit_recalc_totals', {
					order_id: woocommerce_admin_meta_boxes.post_id,
					ok_cancel: 'cancel',
					status: $( '#order_status' ).val()
				} );
			}

			return false;
		},

		save_line_items: function() {
			if ( ! wc_meta_boxes_order_items.validate_quantity_inputs() ) {
				return false;
			}

			var data = {
				order_id: woocommerce_admin_meta_boxes.post_id,
				items:    $( 'table.woocommerce_order_items :input[name], .wc-order-totals-items :input[name]' ).serialize(),
				action:   'woocommerce_save_order_items',
				paginate_notes: true,
				security: woocommerce_admin_meta_boxes.order_item_nonce
			};

			data = wc_meta_boxes_order_items.filter_data( 'save_line_items', data );

			wc_meta_boxes_order_items.block();

			$.ajax({
				url:  woocommerce_admin_meta_boxes.ajax_url,
				data: data,
				type: 'POST',
				success: function( response ) {
					if ( response.success ) {
						$( '#woocommerce-order-items' ).find( '.inside' ).empty();
						$( '#woocommerce-order-items' ).find( '.inside' ).append( response.data.html );

						// Update notes.
						if ( response.data.notes_html ) {
							wc_meta_boxes_order_notes.load_notes( 1 );
						}

						wc_meta_boxes_order_items.reloaded_items();
						wc_meta_boxes_order_items.unblock();
					} else {
						wc_meta_boxes_order_items.unblock();
						window.alert( response.data.error );
					}
				},
				complete: function() {
					window.wcTracks.recordEvent( 'order_edit_save_line_items', {
						order_id: woocommerce_admin_meta_boxes.post_id,
						status: $( '#order_status' ).val()
					} );
				}
			});

			$( this ).trigger( 'items_saved' );

			return false;
		},

		refunds: {

			do_refund: function() {
				wc_meta_boxes_order_items.block();

				var confirm_message = wc_meta_boxes_order_items.refunds.has_amount_without_quantity() ?
					woocommerce_admin_meta_boxes.i18n_do_refund_without_quantity :
					woocommerce_admin_meta_boxes.i18n_do_refund;

				if ( window.confirm( confirm_message ) ) {
					var refund_amount  = $( 'input#refund_amount' ).val();
					var refund_reason   = $( 'input#refund_reason' ).val();
					var refunded_amount = $( 'input#refunded_amount' ).val();

					// Get line item refunds
					var line_item_qtys       = {};
					var line_item_totals     = {};
					var line_item_tax_totals = {};

					$( '.refund input.refund_order_item_qty' ).each(function( index, item ) {
						if ( $( item ).closest( 'tr' ).data( 'order_item_id' ) ) {
							if ( item.value ) {
								line_item_qtys[ $( item ).closest( 'tr' ).data( 'order_item_id' ) ] = item.value;
							}
						}
					});

					$( '.refund input.refund_line_total' ).each(function( index, item ) {
						if ( $( item ).closest( 'tr' ).data( 'order_item_id' ) ) {
							line_item_totals[ $( item ).closest( 'tr' ).data( 'order_item_id' ) ] = accounting.unformat(
								item.value,
								woocommerce_admin.mon_decimal_point
							);
						}
					});

					$( '.refund input.refund_line_tax' ).each(function( index, item ) {
						if ( $( item ).closest( 'tr' ).data( 'order_item_id' ) ) {
							var tax_id = $( item ).data( 'tax_id' );

							if ( ! line_item_tax_totals[ $( item ).closest( 'tr' ).data( 'order_item_id' ) ] ) {
								line_item_tax_totals[ $( item ).closest( 'tr' ).data( 'order_item_id' ) ] = {};
							}

							line_item_tax_totals[ $( item ).closest( 'tr' ).data( 'order_item_id' ) ][ tax_id ] = accounting.unformat(
								item.value,
								woocommerce_admin.mon_decimal_point
							);
						}
					});

					var data = {
						action                : 'woocommerce_refund_line_items',
						order_id              : woocommerce_admin_meta_boxes.post_id,
						refund_amount         : refund_amount,
						refunded_amount       : refunded_amount,
						refund_reason         : refund_reason,
						line_item_qtys        : JSON.stringify( line_item_qtys, null, '' ),
						line_item_totals      : JSON.stringify( line_item_totals, null, '' ),
						line_item_tax_totals  : JSON.stringify( line_item_tax_totals, null, '' ),
						api_refund            : $( this ).is( '.do-api-refund' ),
						restock_refunded_items: $( '#restock_refunded_items:checked' ).length ? 'true': 'false',
						security              : woocommerce_admin_meta_boxes.order_item_nonce
					};

					data = wc_meta_boxes_order_items.filter_data( 'do_refund', data );

					$.ajax( {
						url:     woocommerce_admin_meta_boxes.ajax_url,
						data:    data,
						type:    'POST',
						success: function( response ) {
							if ( true === response.success ) {
								// Redirect to same page for show the refunded status
								window.location.reload();
							} else {
								window.alert( response.data.error );
								wc_meta_boxes_order_items.reload_items();
								wc_meta_boxes_order_items.unblock();
							}
						},
						complete: function() {
							window.wcTracks.recordEvent( 'order_edit_refunded', {
								order_id: data.order_id,
								status: $( '#order_status' ).val(),
								api_refund: data.api_refund,
								has_reason: Boolean( data.refund_reason.length ),
								restock: 'true' === data.restock_refunded_items
							} );
						}
					} );
				} else {
					wc_meta_boxes_order_items.unblock();
				}
			},

			// Whether any item has a refund amount or tax but no quantity, while it still has a quantity left to refund.
			has_amount_without_quantity: function() {
				return $( '.woocommerce_order_items tr.item' ).toArray().some( function( row ) {
					var $qty = $( row ).find( 'input.refund_order_item_qty' );

					if ( parseFloat( $qty.val() ) || 0 === parseFloat( $qty.attr( 'max' ) ) ) {
						return false;
					}

					return $( row ).find( 'input.refund_line_total, input.refund_line_tax' ).toArray().some( function( input ) {
						return 0 !== accounting.unformat( input.value, woocommerce_admin.mon_decimal_point );
					} );
				} );
			},

			delete_refund: function() {
				if ( window.confirm( woocommerce_admin_meta_boxes.i18n_delete_refund ) ) {
					var $refund   = $( this ).closest( 'tr.refund' );
					var refund_id = $refund.attr( 'data-order_refund_id' );

					wc_meta_boxes_order_items.block();

					var data = {
						action:    'woocommerce_delete_refund',
						refund_id: refund_id,
						security:  woocommerce_admin_meta_boxes.order_item_nonce
					};

					data = wc_meta_boxes_order_items.filter_data( 'delete_refund', data );

					$.ajax({
						url:     woocommerce_admin_meta_boxes.ajax_url,
						data:    data,
						type:    'POST',
						success: function() {
							wc_meta_boxes_order_items.reload_items();
						}
					});
				}
				return false;
			},

			input_changed: function() {
				var refund_amount     = 0;
				var $items            = $( '.woocommerce_order_items' ).find( 'tr.item, tr.fee, tr.shipping' );
				var round_at_subtotal = 'yes' === woocommerce_admin_meta_boxes.round_at_subtotal;

				$items.each(function() {
					var $row               = $( this );
					var refund_cost_fields = $row.find( '.refund input:not(.refund_order_item_qty)' );

					refund_cost_fields.each(function( index, el ) {
						var field_amount = accounting.unformat( $( el ).val() || 0, woocommerce_admin.mon_decimal_point );
						refund_amount += parseFloat( round_at_subtotal ?
							field_amount :
							accounting.formatNumber( field_amount, woocommerce_admin_meta_boxes.currency_format_num_decimals, '' ) );
					});
				});

				$( '#refund_amount' )
					.val( accounting.formatNumber(
						refund_amount,
						woocommerce_admin_meta_boxes.currency_format_num_decimals,
						'',
						woocommerce_admin.mon_decimal_point
					) )
					.trigger( 'change' );
			},

			amount_changed: function() {
				var total = accounting.unformat( $( this ).val(), woocommerce_admin.mon_decimal_point );

				$( 'button .wc-order-refund-amount .amount' ).text( accounting.formatMoney( total, {
					symbol:    woocommerce_admin_meta_boxes.currency_format_symbol,
					decimal:   woocommerce_admin_meta_boxes.currency_format_decimal_sep,
					thousand:  woocommerce_admin_meta_boxes.currency_format_thousand_sep,
					precision: woocommerce_admin_meta_boxes.currency_format_num_decimals,
					format:    woocommerce_admin_meta_boxes.currency_format
				} ) );
			},

			// When the refund qty is changed, increase or decrease costs
			refund_quantity_changed: function() {
				var $row              = $( this ).closest( 'tr.item' );
				var qty               = parseFloat( $row.find( 'input.quantity' ).val() );
				var refund_qty        = parseFloat( $( this ).val() ) || 0;
				var line_total        = $( 'input.line_total', $row );
				var refund_line_total = $( 'input.refund_line_total', $row );
				var $refund_taxes     = $( '.refund_line_tax', $row );
				var line_tax_amount   = function( $refund_tax ) {
					return accounting.unformat(
						$( 'input.line_tax[data-tax_id="' + $refund_tax.data( 'tax_id' ) + '"]', $row ).data( 'total_tax' ),
						woocommerce_admin.mon_decimal_point
					);
				};
				var set_amount        = function( $field, amount ) {
					$field.val( amount.toString().replace( '.', woocommerce_admin.mon_decimal_point ) ).trigger( 'change' );
				};
				var line_amount       = accounting.unformat( line_total.attr( 'data-total' ), woocommerce_admin.mon_decimal_point );
				var line_taxes        = $refund_taxes.map( function() {
					return line_tax_amount( $( this ) );
				} ).get();

				// Refund each share as all units refunded so far less those already refunded, in whole minor units, so
				// refunding a line in parts adds up to the line.
				var refunded_qty  = parseFloat( $( this ).data( 'refunded_qty' ) ) || 0;
				var includes_tax  = 'yes' === woocommerce_admin_meta_boxes.order_prices_include_tax;
				var money_power   = Math.pow( 10, woocommerce_admin_meta_boxes.currency_format_num_decimals );
				var tax_power     = 'yes' === woocommerce_admin_meta_boxes.round_at_subtotal ?
					Math.pow( 10, woocommerce_admin_meta_boxes.rounding_precision ) :
					money_power;
				// A line tax stored unrounded was charged rounded half down if that is the tax rounding mode (2).
				var round_tax     = 2 === parseInt( woocommerce_admin_meta_boxes.tax_rounding_mode, 10 ) ?
					function( value ) {
						return Math.ceil( value - 0.5 );
					} :
					Math.round;
				// An amount in whole minor units, rounded as the line is. Like PHP, round off float noise first so it can't
				// decide a half (1.005 * 100 is 100.49999999999999).
				var units         = function( amount, power, round ) {
					return round( parseFloat( ( amount * power ).toFixed( 4 ) ) );
				};
				var part          = function( amount, power, round, count ) {
					return Math.round( units( amount, power, round ) * count / qty );
				};
				var share         = function( amount, power, round ) {
					return ( part( amount, power, round, refunded_qty + refund_qty ) - part( amount, power, round, refunded_qty ) ) / power;
				};
				var refunded      = function( $field, key ) {
					return accounting.unformat( $field.data( key ) || 0, woocommerce_admin.mon_decimal_point );
				};
				var refunded_tax  = $refund_taxes.map( function() {
					return refunded( $( this ), 'refunded_tax' );
				} ).get();
				var refunded_net  = refunded( refund_line_total, 'refunded_total' );
				// When this refund takes the last units and money was refunded on the line before, refund what is left of
				// each rounded amount, so a refund typed by hand earlier can't leave a penny behind.
				var refunded_all  = refunded_tax.reduce( function( sum, tax ) {
					return sum + tax;
				}, refunded_net );
				var takes_rest    = 0 < qty && 0 < refund_qty && refunded_qty + refund_qty >= qty && 0 < refunded_all;
				var refund_tax    = 0;
				var full_tax      = 0;

				$refund_taxes.each( function( index ) {
					var tax_share = 0;

					if ( 0 !== line_taxes[ index ] ) {
						var tax_units = units( line_taxes[ index ], tax_power, round_tax );

						full_tax += tax_units / tax_power;
						tax_share = takes_rest ?
							( tax_units - Math.round( refunded_tax[ index ] * tax_power ) ) / tax_power :
							share( line_taxes[ index ], tax_power, round_tax );
					}

					refund_tax += tax_share;
					set_amount( $( this ), tax_share );
				});

				var line_price = line_taxes.reduce( function( sum, tax ) {
					return sum + tax;
				}, line_amount );
				var price_units = parseFloat( ( line_price * money_power ).toFixed( 4 ) );
				var whole_price = includes_tax && price_units === Math.round( price_units );
				var refund_net  = share( line_amount, tax_power, Math.round );

				if ( takes_rest ) {
					// What is left of the line as it was charged, less this refund's taxes. The price before tax that the line
					// rounds to is the line price less its rounded taxes, when prices include tax.
					var full_net = whole_price ?
						units( line_price, money_power, Math.round ) / money_power - full_tax :
						units( line_amount, tax_power, Math.round ) / tax_power;

					refund_net = Math.round( ( full_net + full_tax - refunded_all - refund_tax ) * tax_power ) / tax_power;
				} else if ( whole_price ) {
					refund_net = share( line_price, money_power, Math.round ) - refund_tax;
				}

				set_amount( refund_line_total, parseFloat( refund_net.toFixed( woocommerce_admin_meta_boxes.rounding_precision ) ) );

				wc_meta_boxes_order_items.refunds.update_restock_checkbox();

				$( this ).trigger( 'refund_quantity_changed' );
			},

			// Only enable restocking once a line that holds stock has a refund quantity, and say what will happen.
			update_restock_checkbox: function() {
				var $checkbox          = $( '#restock_refunded_items' );
				var restock_qty        = 0;
				var has_restockable    = false;
				var has_other_quantity = false;
				var last_checked;
				var message;

				if ( ! $checkbox.length ) {
					return;
				}

				$( '.woocommerce_order_items input.refund_order_item_qty' ).each( function() {
					var can_restock = 'yes' === $( this ).attr( 'data-can-restock' );
					var qty         = parseFloat( $( this ).val() ) || 0;

					has_restockable = has_restockable || can_restock;

					if ( qty <= 0 ) {
						return;
					}

					if ( can_restock ) {
						restock_qty += qty;
					} else {
						has_other_quantity = true;
					}
				});

				// Strip floating point noise from decimal quantities without rounding small values to zero.
				restock_qty = parseFloat( restock_qty.toPrecision( 12 ) );

				if ( restock_qty > 0 ) {
					// Restore the merchant's last choice, or the woocommerce_restock_refunded_items default the first time.
					if ( $checkbox.prop( 'disabled' ) ) {
						last_checked = $checkbox.data( 'restock-checked' );
						$checkbox
							.prop( 'disabled', false )
							.prop( 'checked', undefined === last_checked ? $checkbox.prop( 'defaultChecked' ) : last_checked );
					}

					if ( ! $checkbox.prop( 'checked' ) ) {
						message = woocommerce_admin_meta_boxes.i18n_restock_none;
					} else {
						message = wp.i18n.sprintf(
							/* translators: %s: number of items that will be returned to stock. */
							wp.i18n._n( '%s item will be restocked', '%s items will be restocked', restock_qty, 'woocommerce' ),
							restock_qty
						);
					}
				} else {
					if ( ! $checkbox.prop( 'disabled' ) ) {
						$checkbox.data( 'restock-checked', $checkbox.prop( 'checked' ) );
					}

					$checkbox.prop( 'disabled', true ).prop( 'checked', false );

					if ( ! has_restockable ) {
						message = woocommerce_admin_meta_boxes.i18n_restock_order_not_reduced;
					} else if ( has_other_quantity ) {
						message = woocommerce_admin_meta_boxes.i18n_restock_items_not_reduced;
					} else {
						message = woocommerce_admin_meta_boxes.i18n_restock_enter_quantity;
					}
				}

				$( '#restock_refunded_items_description' ).text( message );
			}
		},

		item_meta: {

			add: function() {
				var $button = $( this );
				var $item = $button.closest( 'tr.item, tr.shipping' );
				var $items = $item.find('tbody.meta_items');
				var index  = $items.find('tr').length + 1;
				var $row   = '<tr data-meta_id="0">' +
					'<td>' +
					'<input type="text" maxlength="255" placeholder="' +
					woocommerce_admin_meta_boxes_order.placeholder_name +
					'" name="meta_key[' + $item.attr( 'data-order_item_id' ) +
					'][new-' + index + ']" />' +
					'<textarea placeholder="' +
					woocommerce_admin_meta_boxes_order.placeholder_value +
					'" name="meta_value[' +
					$item.attr( 'data-order_item_id' ) +
					'][new-' +
					index +
					']"></textarea>' +
					'</td>' +
					'<td width="1%"><button class="remove_order_item_meta button">&times;</button></td>' +
					'</tr>';
				$items.append( $row );

				return false;
			},

			remove: function() {
				if ( window.confirm( woocommerce_admin_meta_boxes.remove_item_meta ) ) {
					var $row = $( this ).closest( 'tr' );
					$row.find( ':input' ).val( '' );
					$row.hide();
				}
				return false;
			}
		},

		backbone: {

			/**
			 * Cancel the add products modal response when a quantity is below its
			 * minimum, reporting it on the input so the modal stays open.
			 */
			validate_response: function( e, target, $modal ) {
				if ( 'wc-modal-add-products' !== target || ! $modal || ! $modal.length ) {
					return;
				}

				var qtyInputBelowMin = wc_meta_boxes_order_items.find_input_with_qty_below_min(
					$modal[ 0 ].querySelectorAll( 'input[name="item_qty"]' )
				);

				if ( qtyInputBelowMin ) {
					qtyInputBelowMin.reportValidity();
					e.preventDefault();
				}
			},

			init: function( e, target ) {
				if ( 'wc-modal-add-products' === target ) {
					$( document.body ).trigger( 'wc-enhanced-select-init' );

					var $productSearch = $( '#wc-backbone-modal-dialog' )
						.find( '.wc-product-search' )
						.first();

					if ( $productSearch.length ) {
						$productSearch.selectWoo( 'open' );
					}

					$( this ).on( 'change', '.wc-product-search', function() {
						if ( ! $( this ).closest( 'tr' ).is( ':last-child' ) ) {
							return;
						}
						var item_table      = $( this ).closest( 'table.widefat' ),
							item_table_body = item_table.find( 'tbody' ),
							index           = item_table_body.find( 'tr' ).length,
							row             = item_table_body.data( 'row' ).replace( /\[0\]/g, '[' + index + ']' );

						item_table_body.append( '<tr>' + row + '</tr>' );
						$( document.body ).trigger( 'wc-enhanced-select-init' );
					} );
				}

				if ( 'wc-modal-add-tax' === target ) {
					wc_meta_boxes_order_items.backbone.init_tax_rate_modal(
						$( '#wc-backbone-modal-dialog' ).find( '.wc-backbone-modal.wc-modal-add-tax' )
					);
				}
			},

			init_tax_rate_modal: function( modal ) {
				var form       = modal.find( 'form' ).first(),
					search     = modal.find( 'input[type="search"][data-wc-tax-rate-search]' ),
					summary    = modal.find( '[data-wc-tax-rate-search-summary]' ),
					results    = modal.find( 'table[data-wc-tax-rate-results]' ),
					pagination = modal.find( '[data-wc-tax-rate-pagination]' ),
					load_tax_rates;

				modal.data( 'wc-existing-tax-rate-ids', $( '.order-tax-id' ).map( function() {
					return String( $( this ).val() );
				} ).get() );

				if ( ! modal.data( 'wc-selected-tax-rate-id' ) ) {
					modal.data( 'wc-selected-tax-rate-id', modal.data( 'wc-existing-tax-rate-ids' )[ 0 ] || '' );
				}

				// The modal template is filterable, so only wire the controls up when the
				// elements this code depends on are actually present.
				if ( ! form.length || ! search.length || ! results.length || ! pagination.length ) {
					return;
				}

				load_tax_rates = function( page, is_search ) {
					wc_meta_boxes_order_items.backbone.search_tax_rates( modal, page, is_search );
				};

				form.on( 'submit', function( event ) {
					event.preventDefault();
					load_tax_rates( 1, true );
				} );

				search.on( 'input search', function() {
					if ( ! ( $( this ).val() || '' ).trim().length ) {
						load_tax_rates( 1, false );
					}
				} );

				// The clear button is rendered with the results summary, so delegate from its container.
				summary.on( 'click', '[data-wc-tax-rate-clear-search]', function( event ) {
					event.preventDefault();
					search.val( '' );
					load_tax_rates( 1, false );
				} );

				pagination.on( 'click', '.first-page', function() {
					load_tax_rates( 1 );
				} );

				pagination.on( 'keydown', '.first-page, .prev-page, .next-page, .last-page', function( event ) {
					if ( 13 !== event.which ) {
						return;
					}

					event.preventDefault();
					event.stopPropagation();
					$( this ).trigger( 'click' );
				} );

				pagination.on( 'click', '.prev-page', function() {
					var current_page = parseInt( pagination.data( 'page' ), 10 ) || 1;
					load_tax_rates( Math.max( 1, current_page - 1 ) );
				} );

				pagination.on( 'click', '.next-page', function() {
					var current_page = parseInt( pagination.data( 'page' ), 10 ) || 1;
					load_tax_rates( current_page + 1 );
				} );

				pagination.on( 'click', '.last-page', function() {
					var total_pages = parseInt( pagination.data( 'total-pages' ), 10 ) || 1;
					load_tax_rates( total_pages );
				} );

				pagination.on( 'keydown', '.current-page', function( event ) {
					if ( 13 !== event.which ) {
						return;
					}

					event.preventDefault();

					var total_pages = parseInt( pagination.data( 'total-pages' ), 10 ) || 1,
						page        = parseInt( $( this ).val(), 10 ) || 1;

					load_tax_rates( Math.min( Math.max( 1, page ), total_pages ) );
				} );

				// Rows are re-rendered on every search, so delegate from the results table.
				results.on( 'change', 'input[type="radio"][name="add_order_tax"]', function() {
					modal.data( 'wc-selected-tax-rate-id', $( this ).val() );
					wc_meta_boxes_order_items.backbone.update_tax_rate_add_button( modal );
				} );

				results.on( 'keydown', 'input[type="radio"][name="add_order_tax"]', function( event ) {
					wc_meta_boxes_order_items.backbone.handle_tax_rate_result_tab_navigation( modal, event );
				} );

				results.on( 'keydown', '[data-wc-tax-rate-settings]', function( event ) {
					if ( 13 !== event.which && 32 !== event.which ) {
						return;
					}

					event.stopPropagation();

					if ( 32 === event.which ) {
						event.preventDefault();
						this.click();
					}
				} );

				load_tax_rates( 1 );
			},

			handle_tax_rate_result_tab_navigation: function( modal, event ) {
				if ( 9 !== event.which || event.altKey || event.ctrlKey || event.metaKey ) {
					return;
				}

				var radios = modal[ 0 ].querySelectorAll( 'input[type="radio"][name="add_order_tax"]' ),
					current_index = Array.prototype.indexOf.call( radios, event.target ),
					next_index = current_index + ( event.shiftKey ? -1 : 1 );

				if ( -1 === current_index || next_index < 0 || next_index >= radios.length ) {
					return;
				}

				event.preventDefault();
				radios[ next_index ].focus();
			},

			search_tax_rates: function( modal, page, is_search ) {
				var table      = modal.find( '[data-wc-tax-rate-results]' ),
					table_body = table.find( 'tbody' ),
					pagination = modal.find( '[data-wc-tax-rate-pagination]' ),
					term       = ( modal.find( '[data-wc-tax-rate-search]' ).val() || '' ).trim(),
					per_page   = parseInt( table.data( 'per_page' ), 10 ) || 10,
					request_id = Date.now() + '-' + Math.random(),
					status     = is_search && term.length
						? wc_enhanced_select_params.i18n_searching
						: wc_enhanced_select_params.i18n_loading_tax_rates;

				modal.data( 'wc-tax-rate-request-id', request_id );
				table_body.css( 'height', table_body.height() );

				// Replacing the rows drops any visible selection, so re-evaluate the Add button
				// before the request starts rather than leaving it enabled with no checked input.
				table_body.html( wc_meta_boxes_order_items.backbone.tax_rate_status_row( status ) );
				wc_meta_boxes_order_items.backbone.update_tax_rate_add_button( modal );
				pagination.find( '.button, .current-page' ).prop( 'disabled', true );
				wc_meta_boxes_order_items.backbone.announce_tax_rate_status( status );

				$.ajax( {
					url:      woocommerce_admin_meta_boxes.ajax_url,
					dataType: 'json',
					type:     'GET',
					data:     {
						action:   'woocommerce_json_search_tax_rates',
						security: wc_enhanced_select_params.search_tax_rates_nonce,
						term:     term,
						page:     page,
						per_page: per_page
					},
					success: function( response ) {
						if ( request_id !== modal.data( 'wc-tax-rate-request-id' ) ) {
							return;
						}

						wc_meta_boxes_order_items.backbone.render_tax_rate_results( modal, response, term );
					},
					error: function() {
						if ( request_id !== modal.data( 'wc-tax-rate-request-id' ) ) {
							return;
						}

						table_body.html(
							wc_meta_boxes_order_items.backbone.tax_rate_status_row(
								wc_enhanced_select_params.i18n_ajax_error
							)
						);
						table_body.css( 'height', '' );
						wc_meta_boxes_order_items.backbone.announce_tax_rate_status( wc_enhanced_select_params.i18n_ajax_error );
						wc_meta_boxes_order_items.backbone.reset_tax_rate_pagination( pagination );
					}
				} );
			},

			reset_tax_rate_pagination: function( pagination ) {
				pagination.data( 'page', 1 );
				pagination.data( 'total-pages', 1 );
				pagination.find( '.displaying-num' ).text( '' );
				pagination.find( '.total-pages' ).text( 1 );
				pagination.find( '.current-page' ).val( 1 ).prop( 'disabled', false );
				pagination.find( '.first-page, .prev-page, .next-page, .last-page' ).prop( 'disabled', true );
			},

			update_tax_rate_add_button: function( modal ) {
				var checked_rate_id = modal.find( 'input[name="add_order_tax"]:checked' ).val(),
					existing_tax_rate_ids = modal.data( 'wc-existing-tax-rate-ids' ) || [];

				modal.find( '#btn-ok' ).prop(
					'disabled',
					! checked_rate_id || -1 !== $.inArray( String( checked_rate_id ), existing_tax_rate_ids )
				);
			},

			update_tax_rate_empty_state_controls: function( modal, is_empty_state ) {
				modal.find( '[data-wc-tax-rate-search-box]' ).prop( 'hidden', is_empty_state );
				modal.find( '[data-wc-tax-rate-pagination-container]' ).prop( 'hidden', is_empty_state );
				wc_meta_boxes_order_items.backbone.update_tax_rate_add_button( modal );
			},

			announce_tax_rate_status: function( message ) {
				if ( message && window.wp && window.wp.a11y && 'function' === typeof window.wp.a11y.speak ) {
					window.wp.a11y.speak( message, 'polite' );
				}
			},

			tax_rate_status_row: function( message ) {
				return $( '<tr class="no-items"></tr>' ).append(
					$( '<td class="colspanchange wc-tax-rate-status" colspan="5"></td>' ).text( message )
				);
			},

			tax_rate_empty_state_row: function() {
				return $( '<tr class="no-items"></tr>' ).append(
					$( '<td class="colspanchange wc-tax-rate-empty" colspan="5"></td>' ).append(
						$( '<p class="wc-tax-rate-empty-title"></p>' ).text( wc_enhanced_select_params.i18n_no_tax_rates ),
						$( '<p class="wc-tax-rate-empty-description"></p>' ).text( wc_enhanced_select_params.i18n_no_tax_rates_help ),
						$( '<p class="wc-tax-rate-empty-action"></p>' ).append(
							$( '<a></a>', {
								class: 'woocommerce-BlankState-cta button',
								href:  wc_enhanced_select_params.tax_rates_settings_url,
								'data-wc-tax-rate-settings': true
							} ).text( wc_enhanced_select_params.i18n_tax_settings )
						)
					)
				);
			},

			tax_rate_result_row: function( rate ) {
				var input_id       = 'add_order_tax_' + rate.id,
					description_id = input_id + '_description',
					description    = wc_enhanced_select_params.i18n_tax_rate_details
						.replace( '%1$s', rate.tax_class || '' )
						.replace( '%2$s', rate.rate_code || '' )
						.replace( '%3$s', rate.rate_percent || '' ),
						radio          = $( '<input />', {
							type:               'radio',
							id:                 input_id,
							name:               'add_order_tax',
							value:              rate.id,
							'aria-describedby': description_id
						} );

				return $( '<tr></tr>' ).append(
					$( '<td></td>' ).append(
						radio,
						$( '<span></span>', {
							class: 'screen-reader-text',
							id:    description_id
						} ).text( description )
					),
					$( '<td></td>' ).append( $( '<label></label>', { 'for': input_id } ).text( rate.label ) ),
					$( '<td></td>' ).text( rate.tax_class ),
					$( '<td></td>' ).text( rate.rate_code ),
					$( '<td></td>' ).text( rate.rate_percent )
				);
			},

			restore_selected_tax_rate: function( modal ) {
				var selected_rate_id = modal.data( 'wc-selected-tax-rate-id' ),
					selected_input;

				if ( ! selected_rate_id ) {
					return;
				}

				selected_input = modal.find( 'input[name="add_order_tax"][value="' + selected_rate_id + '"]' );

				if ( selected_input.length ) {
					selected_input.prop( 'checked', true );
					wc_meta_boxes_order_items.backbone.update_tax_rate_add_button( modal );
				}
			},

			update_tax_rate_search_summary: function( modal, search_term ) {
				var summary = modal.find( '[data-wc-tax-rate-search-summary]' );

				summary.empty();

				if ( ! search_term.length ) {
					summary.prop( 'hidden', true );
					return;
				}

				summary
					.prop( 'hidden', false )
					.append(
						$( '<span></span>' ).text(
							wc_enhanced_select_params.i18n_tax_rate_search_results.replace( '%s', search_term )
						),
						' ',
						$( '<button></button>', {
							type:  'button',
							class: 'button-link',
							'data-wc-tax-rate-clear-search': true
						} ).text( wc_enhanced_select_params.i18n_clear_tax_rate_search )
					);
			},

			render_tax_rate_results: function( modal, response, search_term ) {
				var table_body   = modal.find( '[data-wc-tax-rate-results] tbody' ),
					pagination   = modal.find( '[data-wc-tax-rate-pagination]' ),
					count        = pagination.find( '.displaying-num' ),
					results      = response.results || [],
					meta         = response.pagination || {},
					total        = parseInt( meta.total, 10 ) || 0,
					total_pages  = parseInt( meta.total_pages, 10 ) || 1,
					current_page = parseInt( meta.page, 10 ) || 1,
					is_empty_state = false,
					announcement = '';

				search_term = ( search_term || '' ).trim();
				is_empty_state = ! search_term.length && 0 === total && ! results.length;

				table_body.empty();
				wc_meta_boxes_order_items.backbone.update_tax_rate_search_summary( modal, search_term );
				wc_meta_boxes_order_items.backbone.update_tax_rate_empty_state_controls( modal, is_empty_state );

				if ( ! results.length ) {
					if ( is_empty_state ) {
						table_body.append( wc_meta_boxes_order_items.backbone.tax_rate_empty_state_row() );
						announcement = wc_enhanced_select_params.i18n_no_tax_rates + ' ' +
							wc_enhanced_select_params.i18n_no_tax_rates_help;
					} else {
						table_body.append(
							wc_meta_boxes_order_items.backbone.tax_rate_status_row(
								wc_enhanced_select_params.i18n_no_matches
							)
						);
						announcement = wc_enhanced_select_params.i18n_no_matches;
					}
				} else {
					$.each( results, function( index, rate ) {
						table_body.append( wc_meta_boxes_order_items.backbone.tax_rate_result_row( rate ) );
					} );
					wc_meta_boxes_order_items.backbone.restore_selected_tax_rate( modal );
					announcement = meta.displaying_num || '';
				}

				table_body.css( 'height', '' );

				pagination.data( 'page', current_page );
				pagination.data( 'total-pages', total_pages );
				pagination.find( '.current-page' ).val( current_page ).prop( 'disabled', false );
				pagination.find( '.total-pages' ).text( total_pages );
				pagination.find( '.first-page, .prev-page' ).prop( 'disabled', ! meta.has_prev );
				pagination.find( '.next-page, .last-page' ).prop( 'disabled', ! meta.has_next );
				count.text( total ? meta.displaying_num : '' );
				wc_meta_boxes_order_items.backbone.announce_tax_rate_status( announcement );
			},

			response: function( e, target, data ) {
				if ( 'wc-modal-add-tax' === target ) {
					var rate_id = data.add_order_tax;
					var manual_rate_id = '';

					if ( data.manual_tax_rate_id ) {
						manual_rate_id = data.manual_tax_rate_id;
					}

					wc_meta_boxes_order_items.backbone.add_tax( rate_id, manual_rate_id );
				}
				if ( 'wc-modal-add-products' === target ) {
					// Build array of data.
					var item_table      = $( this ).find( 'table.widefat' ),
						item_table_body = item_table.find( 'tbody' ),
						rows            = item_table_body.find( 'tr' ),
						add_items       = [];

					$( rows ).each( function() {
						var item_id = $( this ).find( ':input[name="item_id"]' ).val(),
							item_qty = $( this ).find( ':input[name="item_qty"]' ).val();

						add_items.push( {
							'id' : item_id,
							'qty': item_qty ? item_qty: 1
						} );
					} );

					return wc_meta_boxes_order_items.backbone.add_items( add_items );
				}
			},

			add_items: function( add_items ) {
				wc_meta_boxes_order_items.block();

				var data = $.extend( {}, wc_meta_boxes_order_items.get_taxable_address(), {
					action   : 'woocommerce_add_order_item',
					paginate_notes: true,
					order_id : woocommerce_admin_meta_boxes.post_id,
					security : woocommerce_admin_meta_boxes.order_item_nonce,
					data     : add_items
				} );

				// Check if items have changed, if so pass them through so we can save them before adding a new item.
				if ( 'true' === $( 'button.cancel-action' ).attr( 'data-reload' ) ) {
					data.items = $( 'table.woocommerce_order_items :input[name], .wc-order-totals-items :input[name]' ).serialize();
				}

				data = wc_meta_boxes_order_items.filter_data( 'add_items', data );

				$.ajax({
					type: 'POST',
					url: woocommerce_admin_meta_boxes.ajax_url,
					data: data,
					success: function( response ) {
						if ( response.success ) {
							$( '#woocommerce-order-items' ).find( '.inside' ).empty();
							$( '#woocommerce-order-items' ).find( '.inside' ).append( response.data.html );

							// Update notes.
							wc_meta_boxes_order_notes.load_notes( 1 );

							wc_meta_boxes_order_items.reloaded_items();
							wc_meta_boxes_order_items.unblock();
						} else {
							wc_meta_boxes_order_items.unblock();
							window.alert( response.data.error );
						}
					},
					complete: function() {
						window.wcTracks.recordEvent( 'order_edit_add_products', {
							order_id: woocommerce_admin_meta_boxes.post_id,
							status: $( '#order_status' ).val()
						} );
					},
					dataType: 'json'
				});
			},

			add_tax: function( rate_id, manual_rate_id ) {
				if ( manual_rate_id ) {
					rate_id = manual_rate_id;
				}

				if ( ! rate_id ) {
					return false;
				}

				var rates = $( '.order-tax-id' ).map( function() {
					return $( this ).val();
				}).get();

				// Test if already exists
				if ( -1 === $.inArray( rate_id, rates ) ) {
					wc_meta_boxes_order_items.block();

					var data = {
						action:   'woocommerce_add_order_tax',
						rate_id:  rate_id,
						order_id: woocommerce_admin_meta_boxes.post_id,
						security: woocommerce_admin_meta_boxes.order_item_nonce
					};

					data = wc_meta_boxes_order_items.filter_data( 'add_tax', data );

					$.ajax({
						url      : woocommerce_admin_meta_boxes.ajax_url,
						data     : data,
						dataType : 'json',
						type     : 'POST',
						success  : function( response ) {
							if ( response.success ) {
								$( '#woocommerce-order-items' ).find( '.inside' ).empty();
								$( '#woocommerce-order-items' ).find( '.inside' ).append( response.data.html );
								wc_meta_boxes_order_items.reloaded_items();
							} else {
								window.alert( response.data.error );
							}
							wc_meta_boxes_order_items.unblock();
						},
						complete: function() {
							window.wcTracks.recordEvent( 'order_edit_add_tax', {
								order_id: woocommerce_admin_meta_boxes.post_id,
								status: $( '#order_status' ).val()
							} );
						}
					});
				} else {
					window.alert( woocommerce_admin_meta_boxes.i18n_tax_rate_already_exists );
				}
			}
		},

		stupidtable: {
			init: function() {
				$( '.woocommerce_order_items' ).stupidtable();
				$( '.woocommerce_order_items' ).on( 'aftertablesort', this.add_arrows );
			},

			add_arrows: function( event, data ) {
				var th    = $( this ).find( 'th' );
				var arrow = data.direction === 'asc' ? '&uarr;' : '&darr;';
				var index = data.column;
				th.find( '.wc-arrow' ).remove();
				th.eq( index ).append( '<span class="wc-arrow">' + arrow + '</span>' );
			}
		}
	};

	/**
	 * Order Notes Panel
	 */
	var wc_meta_boxes_order_notes = {
		loading: false,
		pending_page: null,

		init: function() {
			$( '#woocommerce-order-notes' )
				.on( 'click', 'button.add_note', this.add_order_note )
				.on( 'click', 'a.delete_note', this.delete_order_note )
				.on( 'change', 'select#order_note_type', this.update_note_type_ui );

			// Sync the CTA + helper link to reflect the current select state on load.
			$( 'select#order_note_type' ).trigger( 'change' );

			var panel = document.getElementById( 'woocommerce-order-notes' );
			if ( ! panel || panel.dataset.paginationInitialized ) {
				return;
			}
			panel.dataset.paginationInitialized = 'true';

			panel.addEventListener( 'click', function( event ) {
				if ( event.target.closest( '.order-notes-retry' ) ) {
					wc_meta_boxes_order_notes.load_notes( Number( panel.querySelector( '.order-notes-error' ).dataset.page ) );
					return;
				}
				var button = event.target.closest( '[data-page-action]' );
				if ( ! button || button.disabled ) {
					return;
				}
				var pagination = button.closest( '.order-notes-pagination' );
				var currentPage = Number( pagination.dataset.page );
				var pages = {
					first: 1,
					previous: currentPage - 1,
					next: currentPage + 1,
					last: Number( pagination.dataset.totalPages )
				};
				wc_meta_boxes_order_notes.load_notes( pages[ button.dataset.pageAction ] );
			} );

			panel.addEventListener( 'change', function( event ) {
				if ( event.target.id === 'order-notes-page' ) {
					wc_meta_boxes_order_notes.change_page( event.target );
				}
			} );
			panel.addEventListener( 'keydown', function( event ) {
				if ( event.target.id === 'order-notes-page' && event.key === 'Enter' ) {
					event.preventDefault();
					wc_meta_boxes_order_notes.change_page( event.target );
				}
			} );
		},

		change_page: function( input ) {
			var pagination = input.closest( '.order-notes-pagination' );
			var currentPage = Number( pagination.dataset.page );
			var requestedPage = Number( input.value );
			var page = Number.isFinite( requestedPage )
				? Math.max( 1, Math.min( Math.trunc( requestedPage ), Number( input.max ) ) )
				: currentPage;
			input.value = page;
			if ( page !== currentPage ) {
				wc_meta_boxes_order_notes.load_notes( page );
			}
		},

		load_notes: function( page ) {
			var panel = document.getElementById( 'woocommerce-order-notes' );
			var list = panel && panel.querySelector( '.order-notes-list' );
			if ( ! list ) {
				return;
			}
			if ( wc_meta_boxes_order_notes.loading ) {
				wc_meta_boxes_order_notes.pending_page = page || Number( panel.querySelector( '.order-notes-pagination' ).dataset.page );
				return;
			}

			var pagination = panel.querySelector( '.order-notes-pagination' );
			var activeElement = document.activeElement;
			var restoreFocus = !! activeElement && pagination.contains( activeElement );
			var pageAction = activeElement && activeElement.dataset ? activeElement.dataset.pageAction : undefined;
			var error = panel.querySelector( '.order-notes-error' );
			var requestedPage = page || Number( pagination.dataset.page );
			var show_error = function() {
				error.dataset.page = requestedPage;
				error.hidden = false;
				panel.querySelector( '#order-notes-page' ).value = pagination.dataset.page;
			};
			error.hidden = true;
			list.setAttribute( 'aria-busy', 'true' );
			wc_meta_boxes_order_notes.loading = true;
			$( panel ).block( {
				message: null,
				overlayCSS: { background: '#fff', opacity: 0.6 }
			} );

			$.ajax( {
				url: woocommerce_admin_meta_boxes.ajax_url,
				type: 'POST',
				dataType: 'json',
				data: {
					action: 'woocommerce_get_order_notes',
					order_id: woocommerce_admin_meta_boxes.post_id,
					page: requestedPage,
					security: woocommerce_admin_meta_boxes.get_order_notes_nonce
				},
				success: function( response ) {
					if ( ! response || ! response.success || ! response.data || typeof response.data.html !== 'string' ) {
						show_error();
						return;
					}
					list.innerHTML = response.data.html;
					if ( window.wp && window.wp.a11y && typeof window.wp.a11y.speak === 'function' ) {
						var announcement = list.querySelector( '.order-notes-page-announcement' ).textContent.trim();
						var count = list.querySelector( '.order-notes-count' ).textContent.trim();
						window.wp.a11y.speak( announcement + ' ' + count, 'polite' );
					}
				},
				error: show_error,
				complete: function() {
					wc_meta_boxes_order_notes.loading = false;
					list.removeAttribute( 'aria-busy' );
					$( panel ).unblock();
					if ( restoreFocus && ( document.activeElement === document.body || document.activeElement === activeElement ) ) {
						var button = pageAction && list.querySelector( '[data-page-action="' + pageAction + '"]' );
						var target = button && ! button.disabled ? button : list.querySelector( '#order-notes-page' );
						target.focus();
					}
					if ( wc_meta_boxes_order_notes.pending_page !== null ) {
						var nextPage = wc_meta_boxes_order_notes.pending_page;
						wc_meta_boxes_order_notes.pending_page = null;
						wc_meta_boxes_order_notes.load_notes( nextPage );
					}
				}
			} );
		},

		update_note_type_ui: function() {
			var $option      = $( this ).find( ':selected' );
			// Fallback: extension-injected options may lack data-button-label.
			// Default to the first option's label so the button never shows stale text.
			var defaultLabel = $( this ).find( 'option:first' ).data( 'button-label' );
			var label        = $option.data( 'button-label' ) || defaultLabel;
			var isCustomer   = 'customer' === $( this ).val();
			if ( label ) {
				$( '#woocommerce-order-notes button.add_note' ).text( label );
			}
			$( '#woocommerce-order-notes .add_note_email_settings' ).prop( 'hidden', ! isCustomer );
		},

		add_order_note: function() {
			if ( ! $( 'textarea#add_order_note' ).val() ) {
				return;
			}

			$( '#woocommerce-order-notes' ).block({
				message: null,
				overlayCSS: {
					background: '#fff',
					opacity: 0.6
				}
			});

			var data = {
				action:    'woocommerce_add_order_note',
				post_id:   woocommerce_admin_meta_boxes.post_id,
				note:      $( 'textarea#add_order_note' ).val(),
				note_type: $( 'select#order_note_type' ).val(),
				security:  woocommerce_admin_meta_boxes.add_order_note_nonce
			};

			$.post( woocommerce_admin_meta_boxes.ajax_url, data, function( response ) {
				if ( ! response || '-1' === response.trim() ) {
					$( '#woocommerce-order-notes' ).unblock();
					return;
				}
				wc_meta_boxes_order_notes.load_notes( 1 );
				$( '#add_order_note' ).val( '' );

				// Announce the result to screen readers (WCAG 4.1.3).
				if ( window.wp && window.wp.a11y && 'function' === typeof window.wp.a11y.speak ) {
					var message = 'customer' === data.note_type
						? woocommerce_admin_meta_boxes.i18n_customer_order_note_added
						: woocommerce_admin_meta_boxes.i18n_order_note_added;
					if ( message ) {
						window.wp.a11y.speak( message, 'polite' );
					}
				}

				window.wcTracks.recordEvent( 'order_edit_add_order_note', {
					order_id: woocommerce_admin_meta_boxes.post_id,
					note_type: data.note_type || 'private',
					status: $( '#order_status' ).val()
				} );
			}).fail( function() {
				$( '#woocommerce-order-notes' ).unblock();
			} );

			return false;
		},

		delete_order_note: function() {
			var note = $( this ).closest( 'li.note' );
			var message = note.hasClass( 'customer-note' )
				? woocommerce_admin_meta_boxes.i18n_delete_customer_note
				: woocommerce_admin_meta_boxes.i18n_delete_note;

			if ( window.confirm( message ) ) {

				$( note ).block({
					message: null,
					overlayCSS: {
						background: '#fff',
						opacity: 0.6
					}
				});

				var data = {
					action:   'woocommerce_delete_order_note',
					note_id:  $( note ).attr( 'rel' ),
					security: woocommerce_admin_meta_boxes.delete_order_note_nonce
				};

				$.post( woocommerce_admin_meta_boxes.ajax_url, data, function( response ) {
					$( note ).unblock();
					if ( '-1' === String( response ).trim() ) {
						return;
					}
					if ( window.wcTracks && window.wcTracks.recordEvent ) {
						var noteType = note.hasClass( 'customer-note' ) ? 'customer' : 'private';
						var dateStr  = note.find( '.exact-date' ).attr( 'title' );
						var addedAt  = dateStr ? new Date( dateStr.replace( ' ', 'T' ) ) : null;
						var seconds  = ( addedAt && ! isNaN( addedAt.valueOf() ) )
							? Math.round( ( Date.now() - addedAt.getTime() ) / 1000 )
							: null;
						window.wcTracks.recordEvent( 'order_edit_delete_order_note', {
							order_id:            woocommerce_admin_meta_boxes.post_id,
							note_type:           noteType,
							status:              $( '#order_status' ).val(),
							seconds_since_added: seconds
						} );
					}
					wc_meta_boxes_order_notes.load_notes();
				}).fail( function() {
					$( note ).unblock();
				} );
			}

			return false;
		}
	};

	/**
	 * Order Downloads Panel
	 */
	var wc_meta_boxes_order_downloads = {
		init: function() {
			$( '.order_download_permissions' )
				.on( 'click', 'button.grant_access', this.grant_access )
				.on( 'click', 'button.revoke_access', this.revoke_access )
				.on( 'click', '#copy-download-link', this.copy_link )
				.on( 'aftercopy', '#copy-download-link', this.copy_success )
				.on( 'aftercopyfailure', '#copy-download-link', this.copy_fail );

			// Work around WP's callback for '.handlediv' hiding the containing WP metabox instead of just the WC one.
			$( '.order_download_permissions .wc-metabox .handlediv' ).on( 'click', function( e ) {
				e.stopImmediatePropagation();
				$( this ).closest( 'h3' ).trigger( 'click' );
			} );
		},

		grant_access: function() {
			var products = $( '#grant_access_id' ).val();

			if ( ! products || 0 === products.length ) {
				return;
			}

			$( '.order_download_permissions' ).block({
				message: null,
				overlayCSS: {
					background: '#fff',
					opacity: 0.6
				}
			});

			var data = {
				action:      'woocommerce_grant_access_to_download',
				product_ids: products,
				loop:        $('.order_download_permissions .wc-metabox').length,
				order_id:    woocommerce_admin_meta_boxes.post_id,
				security:    woocommerce_admin_meta_boxes.grant_access_nonce
			};

			$.post( woocommerce_admin_meta_boxes.ajax_url, data, function( response ) {
				if ( response && -1 !== parseInt( response ) ) {
					var existingDownloads = {};
					var $newPermissions = $( response ).filter( '.wc-metabox' );

					$( '.order_download_permissions .revoke_access' ).each( function() {
						existingDownloads[ $( this ).attr( 'rel' ) ] = true;
					} );

					$newPermissions = $newPermissions.filter( function() {
						var downloadKey = $( this ).find( '.revoke_access' ).attr( 'rel' );

						if ( existingDownloads[ downloadKey ] ) {
							return false;
						}

						existingDownloads[ downloadKey ] = true;
						return true;
					} );

					$( '.order_download_permissions .wc-metaboxes' ).append( $newPermissions );
				} else {
					window.alert( woocommerce_admin_meta_boxes.i18n_download_permission_fail );
				}

				$( document.body ).trigger( 'wc-init-datepickers' );
				$( '#grant_access_id' ).val( '' ).trigger( 'change' );
				$( '.order_download_permissions' ).unblock();
			});

			return false;
		},

		revoke_access: function () {
			if ( window.confirm( woocommerce_admin_meta_boxes.i18n_permission_revoke ) ) {
				var el            = $( this ).parent().parent();
				var product       = $( this ).attr( 'rel' ).split( ',' )[0];
				var file          = $( this ).attr( 'rel' ).split( ',' )[1];
				var permission_id = $( this ).data( 'permission_id' );

				if ( product > 0 ) {
					$( el ).block({
						message: null,
						overlayCSS: {
							background: '#fff',
							opacity: 0.6
						}
					});

					var data = {
						action:        'woocommerce_revoke_access_to_download',
						product_id:    product,
						download_id:   file,
						permission_id: permission_id,
						order_id:      woocommerce_admin_meta_boxes.post_id,
						security:      woocommerce_admin_meta_boxes.revoke_access_nonce
					};

					$.post( woocommerce_admin_meta_boxes.ajax_url, data, function() {
						// Success
						$( el ).fadeOut( '300', function () {
							$( el ).remove();
						});
					});

				} else {
					$( el ).fadeOut( '300', function () {
						$( el ).remove();
					});
				}
			}
			return false;
		},

		/**
		 * Copy download link.
		 *
		 * @param {Object} evt Copy event.
		 */
		copy_link: function( evt ) {
			wcClearClipboard();
			wcSetClipboard( $( this ).attr( 'href' ), $( this ) );
			evt.preventDefault();
		},

		/**
		 * Display a "Copied!" tip when success copying
		 */
		copy_success: function() {
			$( this ).tipTip({
				'attribute':  'data-tip',
				'activation': 'focus',
				'fadeIn':     50,
				'fadeOut':    50,
				'delay':      0
			}).trigger( 'focus' );
		},

		/**
		 * Displays the copy error message when failure copying.
		 */
		copy_fail: function() {
			$( this ).tipTip({
				'attribute':  'data-tip-failed',
				'activation': 'focus',
				'fadeIn':     50,
				'fadeOut':    50,
				'delay':      0
			}).trigger( 'focus' );
		}
	};

	/**
	 * Configures ajax request for custom metadata box in order edit screen.
	 */
	var wc_meta_boxes_order_custom_meta = {
		init: function() {
			let select2_args;
			let metakey_select;

			if ( ! $('#order_custom').length ) {
				return;
			}

			$( '#order_custom #the-list' ).wpList( {
				/**
				 * Add order id and action to the request.
				 */
				addBefore: function( settings ) {
					settings.data += "&order_id=" + woocommerce_admin_meta_boxes.post_id + "&action=woocommerce_order_add_meta";
					return settings;
				},

				addAfter: function() {
					$('table#list-table').show();
				},

				delBefore: function( settings, el ) {
					if (typeof select2_args.ajax == 'undefined') {
						// If the list of meta keys have already loaded, prepend the deleted key to the list if it isn't already present.
						let meta_key = $(el).find('#meta-' + settings.data.id + '-key').val();
						if (metakey_select.find('option[value=\'' + meta_key + '\']').length === 0) {
							let newOption = new Option(meta_key, meta_key, false, false);
							metakey_select.prepend(newOption);
						}
					}
					settings.data.order_id = woocommerce_admin_meta_boxes.post_id;
					settings.data.action   = 'woocommerce_order_delete_meta';
					return settings;
				},

			});

			$( '#order_custom #metakeyselect').filter( function() {
				metakey_select = $(this);
				if(metakey_select.hasClass('enhanced)')) {
					return;
				}

				select2_args = {
					allowClear: !!metakey_select.data('allow_clear'),
					placeholder: metakey_select.data('placeholder'),
					ajax: {
						url: wc_enhanced_select_params.ajax_url,
						dataType: 'json',
						delay: 500,
						data: function (params) {
							return {
								order_id: metakey_select.data('order_id'),
								action: 'woocommerce_json_search_order_metakeys',
								security: wc_enhanced_select_params.search_order_metakeys_nonce
							};
						},
						success: function (data) {
							let terms = [];
							if (data) {
								$.each(data, function (id, term) {
									terms.push({
										id: term,
										text: term,
									});
								});
							}
							// Reinitialize with the loaded data to avoid continued ajax requests when searching since
							// we are not using the search term to filter the list on the backend.
							select2_args.data = terms;
							delete select2_args.ajax;
							metakey_select.selectWoo(select2_args).select2('open');
							return false;
						},
						cache: true
					},
					language: {
						errorLoading: function () {
							// SelectWoo also reports aborted requests as load errors, so show the searching text.
							return wc_enhanced_select_params.i18n_searching;
						},
						inputTooLong: function (args) {
							var overChars = args.input.length - args.maximum;

							if (1 === overChars) {
								return wc_enhanced_select_params.i18n_input_too_long_1;
							}

							return wc_enhanced_select_params.i18n_input_too_long_n.replace('%qty%', overChars);
						},
						inputTooShort: function (args) {
							var remainingChars = args.minimum - args.input.length;

							if (1 === remainingChars) {
								return wc_enhanced_select_params.i18n_input_too_short_1;
							}

							return wc_enhanced_select_params.i18n_input_too_short_n.replace('%qty%', remainingChars);
						},
						loadingMore: function () {
							return wc_enhanced_select_params.i18n_load_more;
						},
						maximumSelected: function (args) {
							if (args.maximum === 1) {
								return wc_enhanced_select_params.i18n_selection_too_long_1;
							}

							return wc_enhanced_select_params.i18n_selection_too_long_n.replace('%qty%', args.maximum);
						},
						noResults: function () {
							return wc_enhanced_select_params.i18n_no_matches;
						},
						searching: function () {
							return wc_enhanced_select_params.i18n_searching;
						}
					}

				};

				// Work around to deal with the lack of responsive support from Select2 until a better replacement can be integrated.
				let resizeTimer;
				$( window ).on( 'resize', function () {
					cancelAnimationFrame( resizeTimer );
					resizeTimer = requestAnimationFrame( function () {
						metakey_select.selectWoo( select2_args );
					} );
				});

				metakey_select.selectWoo(select2_args).addClass('enhanced');
			});
		}
	};

	wc_meta_boxes_order.init();
	wc_meta_boxes_order_items.init();
	wc_meta_boxes_order_notes.init();
	wc_meta_boxes_order_downloads.init();
	wc_meta_boxes_order_custom_meta.init();

	/**
	 * Event listeners to allow third-party plugins to reinitialize WooCommerce order meta boxes
	 * after dynamically modifying their content.
	 *
	 * Usage Example:
	 *
	 * // Reinitialize the Order Data Panel:
	 * window.dispatchEvent(new CustomEvent("wc_meta_boxes_order_init"));
	 *
	 * // Reinitialize Order Items Panel:
	 * window.dispatchEvent(new CustomEvent("wc_meta_boxes_order_items_init"));
	 *
	 * These events ensure that order meta boxes can be dynamically updated
	 * and properly reinitialized as needed.
	 */
	window.addEventListener('wc_meta_boxes_order_init', (e) => {
		wc_meta_boxes_order.init()
	});
	window.addEventListener('wc_meta_boxes_order_items_init', (e) => {
		wc_meta_boxes_order_items.init()
	});
	window.addEventListener('wc_meta_boxes_order_notes_init', (e) => {
		wc_meta_boxes_order_notes.init()
	});
	window.addEventListener('wc_meta_boxes_order_downloads_init', (e) => {
		wc_meta_boxes_order_downloads.init()
	});
	window.addEventListener('wc_meta_boxes_order_custom_meta_init', (e) => {
		wc_meta_boxes_order_custom_meta.init()
	});
});
