/* global shippingZoneMethodsLocalizeScript, ajaxurl, WCNumberValidation, WCMaybeModifyDecimal */
( function( $, data, wp, ajaxurl ) {
	$( function() {
		var $table             = $( '.wc-shipping-zone-methods' ),
			$tbody             = $( '.wc-shipping-zone-method-rows' ),
			$save_button       = $( '.wc-shipping-zone-method-save' ),
			$add_method_button = $( '.wc-shipping-zone-add-method' ),
			$row_template      = wp.template( 'wc-shipping-zone-method-row' ),
			$blank_template    = wp.template( 'wc-shipping-zone-method-row-blank' ),

			// Backbone model
			ShippingMethod       = Backbone.Model.extend({
				changes: {},
				logChanges: function( changedRows ) {
					var changes = this.changes || {};

					_.each( changedRows.methods, function( row, id ) {
						changes.methods = changes.methods || { methods : {} };
						changes.methods[ id ] = _.extend( changes.methods[ id ] || { instance_id : id }, row );
					} );

					if ( typeof changedRows.zone_name !== 'undefined' ) {
						changes.zone_name = changedRows.zone_name;
					}

					if ( typeof changedRows.zone_locations !== 'undefined' ) {
						changes.zone_locations = changedRows.zone_locations;
					}

					if ( typeof changedRows.zone_postcodes !== 'undefined' ) {
						changes.zone_postcodes = changedRows.zone_postcodes;
					}

					this.changes = changes;
					this.trigger( 'change:methods' );
				},
				save: function() {
					// Keep what this request submits, so the response can tell it apart from an edit
					// made while the request was in flight.
					var model    = this,
						snapshot = _.clone( this.changes ),
						changes  = _.clone( this.changes );

					// Mark an operation in flight: lock the action controls (Save, Add method, and
					// the method rows via render()) so no other action can start mid-request.
					setRunning( this, true );

					// Special handling for an empty 'zone_locations' array, which jQuery filters out during $.post().
					if ( _.has( changes, 'zone_locations' ) && _.isEmpty( changes.zone_locations ) ) {
						changes.zone_locations = [''];
					}

					$.post(
						ajaxurl + ( ajaxurl.indexOf( '?' ) > 0 ? '&' : '?' ) + 'action=woocommerce_shipping_zone_methods_save_changes',
						{
							wc_shipping_zones_nonce : data.wc_shipping_zones_nonce,
							changes                 : changes,
							zone_id                 : data.zone_id
						},
						function( response, textStatus ) {
							model.onSaveResponse( response, textStatus, snapshot );
						},
						'json'
					).fail( function() {
						model.onSaveFailure();
					} );
				},
				onSaveFailure: function() {
					setRunning( shippingMethod, false );

					window.alert( data.strings.save_failed );

					// Nothing was saved, so redraw from the model, which releases the table.
					shippingMethod.trigger( 'rerender' );

					// A delete leaves a methods entry on a clean form and a toggle leaves the same
					// entry on a dirty one, so take either signal, but never an empty change set.
					var retryable = ! _.isEmpty( shippingMethod.changes ) && (
						! _.isEmpty( _.omit( shippingMethod.changes, 'methods' ) ) ||
						shippingMethodView.needsUnloadConfirm
					);

					if ( retryable ) {
						shippingMethod.trigger( 'change:methods' );
					} else {
						// Saving an empty change set would just fail again, and nothing is left to
						// lose, so clear the busy state and the unload warning.
						$save_button.removeClass( 'is-busy' );
						shippingMethodView.clearUnloadConfirmation();
					}
				},
				onSaveResponse: function( response, textStatus, snapshot ) {
					if (
						'success' !== textStatus ||
						! response ||
						! response.success ||
						! response.data
					) {
						shippingMethod.onSaveFailure();
						return;
					}

					setRunning( shippingMethod, false );

					if ( response.data.zone_id !== data.zone_id ) {
						data.zone_id = response.data.zone_id;
						if ( window.history.pushState ) {
							window.history.pushState(
								{},
								'',
								'admin.php?page=wc-settings&tab=shipping&zone_id=' + response.data.zone_id
							);
						}
					}
					shippingMethod.set( 'methods', response.data.methods );
					shippingMethod.trigger( 'change:methods' );

					// Clear what this request submitted. Only the zone fields are editable while the
					// table is blocked, so they are the only ones a mid-request edit can reach.
					shippingMethod.changes = _.omit( shippingMethod.changes, function( value, key ) {
						return 'methods' === key || _.isEqual( value, ( snapshot || {} )[ key ] );
					} );
					shippingMethod.trigger( 'saved:methods' );

					if ( _.isEmpty( shippingMethod.changes ) ) {
						// Overrides the onbeforeunload callback added by settings.js.
						window.onbeforeunload = null;
					} else {
						shippingMethod.trigger( 'change:methods' );
					}
				}
			} ),

			// Backbone view
			ShippingMethodView = Backbone.View.extend({
				rowTemplate: $row_template,
				initialize: function() {
					this.listenTo( this.model, 'change:methods', this.setUnloadConfirmation );
					this.listenTo( this.model, 'saved:methods', this.clearUnloadConfirmation );
					this.listenTo( this.model, 'saved:methods', this.render );
					this.listenTo( this.model, 'rerender', this.render );
					$tbody.on( 'change', { view: this }, this.updateModelOnChange );
					$tbody.on( 'sortupdate', { view: this }, this.updateModelOnSort );
					$( window ).on( 'beforeunload', { view: this }, this.unloadConfirmation );
					$save_button.on( 'click', { view: this }, this.onSubmit );

					$( document.body ).on(
						'input change',
						'#zone_name, #zone_locations, #zone_postcodes',
						{ view: this },
						this.onUpdateZone
					);
					$( document.body ).on( 'click', '.wc-shipping-zone-method-settings', { view: this }, this.onConfigureShippingMethod );
					$( document.body ).on( 'click', '.wc-shipping-zone-add-method', { view: this }, this.onAddShippingMethod );
					$( document.body ).on( 'wc_backbone_modal_before_response', this.onModalBeforeResponse );
					$( document.body ).on( 'wc_backbone_modal_response', this.onConfigureShippingMethodSubmitted );
					$( document.body ).on( 'wc_region_picker_update', this.onUpdateZoneRegionPicker );
					$( document.body ).on( 'wc_backbone_modal_next_response', this.onAddShippingMethodSubmitted );
					$( document.body ).on( 'wc_backbone_modal_before_remove', this.onCloseConfigureShippingMethod );
					$( document.body ).on( 'wc_backbone_modal_back_response', this.onConfigureShippingMethodBack );
					$( document.body ).on( 'click', '.wc-shipping-zone-postcodes-toggle', this.onTogglePostcodes );
					$( document.body ).on( 'wc_backbone_modal_validation', { view: this }, this.validateFormArguments );
					$( document.body ).on( 'wc_backbone_modal_loaded', { view: this }, this.onModalLoaded );
				},
				onUpdateZoneRegionPicker: function( event ) {
					var value = event.detail,
						attribute = 'zone_locations',
						changes   = {};

						changes[ attribute ] = value;
						shippingMethodView.model.set( attribute, value );
						shippingMethodView.model.logChanges( changes );
				},
				onUpdateZone: function( event ) {
					var view      = event.data.view,
						model     = view.model,
						value     = $( this ).val(),
						$target   = $( event.target ),
						attribute = $target.data( 'attribute' ),
						changes   = {};

					event.preventDefault();

					changes[ attribute ] = value;
					model.set( attribute, value );
					model.logChanges( changes );
					view.render();
				},
				block: function() {
					$( this.el ).block({
						message: null,
						overlayCSS: {
							background: '#fff',
							opacity: 0.6
						}
					});
				},
				unblock: function() {
					// Another operation is still running, so keep the rows blocked until it ends.
					if ( this.model.isRunning ) {
						return;
					}

					$( this.el ).unblock();
				},
				render: function() {
					var methods     = _.indexBy( this.model.get( 'methods' ), 'instance_id' ),
						zone_name   = this.model.get( 'zone_name' ),
						view        = this;

					// Set name.
					$('.wc-shipping-zone-name').text( zone_name ? zone_name : data.strings.default_zone_name );

					// Blank out the contents.
					this.$el.empty();
					this.$el.unblock();

					if ( _.size( methods ) ) {
						// Sort methods
						methods = _.sortBy( methods, function( method ) {
							return parseInt( method.method_order, 10 );
						} );

						// Populate $tbody with the current methods
						$.each( methods, function( id, rowData ) {
							if ( 'yes' === rowData.enabled ) {
								rowData.enabled_icon = '<span class="woocommerce-input-toggle woocommerce-input-toggle--enabled">' +
									data.strings.yes +
									'</span>';
							} else {
								rowData.enabled_icon = '<span class="woocommerce-input-toggle woocommerce-input-toggle--disabled">' +
									data.strings.no +
									'</span>';
							}

							view.$el.append( view.rowTemplate( rowData ) );

							var $tr = view.$el.find( 'tr[data-id="' + rowData.instance_id + '"]');

							if ( ! rowData.has_settings ) {
								$tr
									.find( '.wc-shipping-zone-method-title > a' )
									.replaceWith('<span>' + $tr.find( '.wc-shipping-zone-method-title > a' ).text() + '</span>' );
								var $del = $tr.find( '.wc-shipping-zone-method-delete' );
								$tr.find( '.wc-shipping-zone-method-title .row-actions' ).empty().html($del);
							}
						} );

						// Make the rows function
						this.$el.find( '.wc-shipping-zone-method-delete' ).on( 'click', { view: this }, this.onDeleteRow );
						this.$el.find( '.wc-shipping-zone-method-enabled a').on( 'click', { view: this }, this.onToggleEnabled );
					} else {
						view.$el.append( $blank_template );
					}

					this.initTooltips();

					// render() unblocks the rows; re-apply the block if an operation is still running.
					if ( this.model.isRunning ) {
						this.block();
					}
				},
				initTooltips: function() {
					$( '#tiptip_holder' ).removeAttr( 'style' );
					$( '#tiptip_arrow' ).removeAttr( 'style' );
					$( '.tips' ).tipTip({ 'attribute': 'data-tip', 'fadeIn': 50, 'fadeOut': 50, 'delay': 50 });
				},
				onSubmit: function( event ) {
					event.preventDefault();

					// Save is disabled while an operation runs, but a click queued just before that
					// can still arrive.
					if ( event.data.view.model.isRunning ) {
						return;
					}

					$save_button.addClass( 'is-busy' );
					event.data.view.block();
					event.data.view.model.save();
				},
				onDeleteRow: function( event ) {
					var view    = event.data.view,
						model   = view.model,
						instance_id = $( this ).closest( 'tr' ).data( 'id' );

					event.preventDefault();

					// The row overlay only blocks the mouse, so refuse the action while another
					// one is running.
					if ( model.isRunning ) {
						return;
					}

					if ( window.confirm( data.strings.delete_shipping_method_confirmation ) ) {
						shippingMethodView.block();
						setRunning( model, true );

						var onRemoveFailure = function() {
							setRunning( model, false );
							window.alert( data.strings.remove_method_failed );
							shippingMethodView.unblock();
							// Adding a method raises the unload warning on a clean form, so the change
							// set, not needsUnloadConfirm, says whether Save has anything to post.
							if ( ! _.isEmpty( model.changes ) && ! model.isRunning ) {
								$save_button.prop( 'disabled', false );
							}
						};

						// Add method to zone via ajax call
						$.post( {
							url: ajaxurl + ( ajaxurl.indexOf( '?' ) > 0 ? '&' : '?') + 'action=woocommerce_shipping_zone_remove_method',
							data: {
								wc_shipping_zones_nonce: data.wc_shipping_zones_nonce,
								instance_id: instance_id,
								zone_id: data.zone_id,
							},
							success: function( response, textStatus ) {
								// A refused delete still arrives as HTTP 200, so check the payload
								// before dropping the row.
								if ( 'success' !== textStatus || ! response || ! response.success || ! response.data ) {
									onRemoveFailure();
									return;
								}

								setRunning( model, false );
								applyMethodRemoval( model, view, response, instance_id );
								shippingMethodView.unblock();
							},
							error: onRemoveFailure,
							dataType: 'json'
						});
					}
				},
				onToggleEnabled: function( event ) {
					var view        = event.data.view,
						$target     = $( event.target ),
						model       = view.model,
						methods     = _.indexBy( model.get( 'methods' ), 'instance_id' ),
						instance_id = $target.closest( 'tr' ).data( 'id' ),
						enabled     = $target.closest( 'tr' ).data( 'enabled' ) === 'yes' ? 'no' : 'yes',
						changes     = {};

					event.preventDefault();

					// The row overlay only blocks the mouse, so refuse the action while another
					// one is running.
					if ( model.isRunning ) {
						return;
					}

					methods[ instance_id ].enabled = enabled;
					changes.methods = changes.methods || { methods : {} };
					changes.methods[ instance_id ] = _.extend( changes.methods[ instance_id ] || {}, { enabled : enabled } );
					model.set( 'methods', methods );
					model.logChanges( changes );
					view.render();
				},
				setUnloadConfirmation: function() {
					this.needsUnloadConfirm = true;

					// A mid-request edit must not re-enable the button, or it could start another
					// action while an operation is still running.
					if ( this.model.isRunning ) {
						return;
					}

					$save_button.prop( 'disabled', false );
					$save_button.removeClass( 'is-busy' );
				},
				clearUnloadConfirmation: function() {
					this.needsUnloadConfirm = false;
					$save_button.attr( 'disabled', 'disabled' );
				},
				unloadConfirmation: function( event ) {
					if ( event.data.view.needsUnloadConfirm ) {
						event.returnValue = data.strings.unload_confirmation_msg;
						window.event.returnValue = data.strings.unload_confirmation_msg;
						return data.strings.unload_confirmation_msg;
					}
				},
				updateModelOnChange: function( event ) {
					var model     = event.data.view.model,
						$target   = $( event.target ),
						instance_id   = $target.closest( 'tr' ).data( 'id' ),
						attribute = $target.data( 'attribute' ),
						value     = $target.val(),
						methods   = _.indexBy( model.get( 'methods' ), 'instance_id' ),
						changes = {};

					if ( methods[ instance_id ][ attribute ] !== value ) {
						changes.methods[ instance_id ] = {};
						changes.methods[ instance_id ][ attribute ] = value;
						methods[ instance_id ][ attribute ]   = value;
					}

					model.logChanges( changes );
				},
				updateModelOnSort: function( event ) {
					var view         = event.data.view,
						model        = view.model,
						methods        = _.indexBy( model.get( 'methods' ), 'instance_id' ),
						changes      = {};

					_.each( methods, function( method ) {
						var old_position = parseInt( method.method_order, 10 );
						var new_position = parseInt( $table.find( 'tr[data-id="' + method.instance_id + '"]').index() + 1, 10 );

						if ( old_position !== new_position ) {
							methods[ method.instance_id ].method_order = new_position;
							changes.methods = changes.methods || { methods : {} };
							changes.methods[ method.instance_id ] = _.extend(
								changes.methods[ method.instance_id ] || {}, { method_order : new_position }
							);
						}
					} );

					if ( _.size( changes ) ) {
						model.logChanges( changes );
					}
				},
				onConfigureShippingMethod: function( event ) {
					var instance_id = $( this ).closest( 'tr' ).data( 'id' ),
						model       = event.data.view.model,
						methods     = _.indexBy( model.get( 'methods' ), 'instance_id' ),
						method      = methods[ instance_id ];

					// Only load modal if supported.
					if ( ! method.settings_html ) {
						return true;
					}

					event.preventDefault();

					// The row overlay only blocks the mouse, so refuse the action while another
					// one is running.
					if ( model.isRunning ) {
						return;
					}

					// Reformat a copy, so reopening the modal does not reformat (and relocalise) the stored HTML again.
					var modalMethod = Object.assign( {}, method, {
						settings_html: shippingMethodView.reformatSettingsHTML( method.settings_html )
					} );

					$( this ).WCBackboneModal({
						template : 'wc-modal-shipping-method-settings',
						variable : {
							instance_id : instance_id,
							method      : modalMethod,
							status	    : 'existing'
						},
						data : {
							instance_id : instance_id,
							method      : modalMethod,
							status	    : 'existing'
						}
					});

					shippingMethodView.highlightOnFocus( '.wc-shipping-modal-price' );

					$( document.body ).trigger( 'init_tooltips' );
				},
				// Cost values need to be stripped of their thousandth separators and made sure
				// the decimal separator is a ".".
				unformatShippingMethodNumericValues: function( data ) {
					if ( ! window.wc.wcSettings.CURRENCY ) {
						return data;
					}

					const config = window.wc.wcSettings.CURRENCY ;
					const numericValuesFields = [
						'woocommerce_free_shipping_min_amount',
						'woocommerce_flat_rate_cost',
						'woocommerce_flat_rate_no_class_cost',
						'woocommerce_local_pickup_cost',
					];
					const flatRateClassCostIdPrefix = 'woocommerce_flat_rate_class_cost_';

					Object.keys( data ).forEach( ( key ) => {
						if ( numericValuesFields.includes( key ) || key.startsWith( flatRateClassCostIdPrefix ) ) {
							const formattedValue = data[ key ];

							// this method runs for every field in the model, so we may encounter empty fields because
							// the field may not be present in the form presented to the user.
							// we don't throw the error since we expect any validation error to be handled in the backend

							try {
								const unformattedValue = window.wc.currency.unformatLocalisedMonetaryValue( config, formattedValue );
								data[ key ] = unformattedValue;
							} catch ( error ) {
								return; // we leave the original data as-is by returning here
							}
						}
					} );

					return data;
				},
				onModalBeforeResponse: function( event, target, $modal ) {
					if ( 'wc-modal-shipping-method-settings' !== target ) {
						return;
					}

					// The modal closes itself once the response fires, so refuse the submit here to
					// keep the entered settings while another operation is running.
					if ( shippingMethod.isRunning ) {
						event.preventDefault();
						return;
					}

					// A disabled Save button can still be tapped on touch devices, so check prices here too.
					if ( $modal && $modal.find( '.wc-shipping-modal-price.wc-shipping-invalid-price' ).length ) {
						event.preventDefault();
					}
				},
				onConfigureShippingMethodSubmitted: function( event, target, posted_data ) {
					if ( 'wc-modal-shipping-method-settings' === target ) {
						shippingMethodView.block();
						setRunning( shippingMethod, true );

						// Save method settings via ajax call
						$.post(
							ajaxurl + ( ajaxurl.indexOf( '?' ) > 0 ? '&' : '?' ) + 'action=woocommerce_shipping_zone_methods_save_settings',
							{
								wc_shipping_zones_nonce : data.wc_shipping_zones_nonce,
								instance_id             : posted_data.instance_id,
								data                    : shippingMethodView.unformatShippingMethodNumericValues( posted_data )
							},
							function( response, textStatus ) {
								if ( 'success' === textStatus && response && response.success && response.data ) {
									$( 'table.wc-shipping-zone-methods' ).parent().find( '#woocommerce_errors' ).remove();

									// If there were errors, prepend the form.
									if ( ( response.data.errors || [] ).length > 0 ) {
										shippingMethodView.showErrors( response.data.errors );
									}

									// Method was saved. Re-render.
									if ( _.size( shippingMethodView.model.changes ) ) {
										// save() takes its own lock, so hand this one back first.
										setRunning( shippingMethod, false );
										shippingMethodView.model.save();
									} else {
										shippingMethodView.model.onSaveResponse( response, textStatus );
									}
								} else {
									shippingMethod.onSaveFailure();
								}
							},
							'json'
						).fail( function() {
							shippingMethod.onSaveFailure();
						} );
					}
				},
				onConfigureShippingMethodBack: function( event, target ) {
					if ( 'wc-modal-shipping-method-settings' === target ) {
						shippingMethodView.onAddShippingMethod( event );
					}
				},
				showErrors: function( errors ) {
					var error_html = '<div id="woocommerce_errors" class="error notice is-dismissible">';

					$( errors ).each( function( index, value ) {
						error_html = error_html + '<p>' + value + '</p>';
					} );
					error_html = error_html + '</div>';

					$( 'table.wc-shipping-zone-methods' ).before( error_html );
				},
				highlightOnFocus: function( query ) {
					const inputs = $( query );
					inputs.on( 'focus', function() {
						$( this ).select();
					} );
				},
				onAddShippingMethod: function( event ) {
					event.preventDefault();

					$( this ).WCBackboneModal({
						template : 'wc-modal-add-shipping-method',
						variable : {
							zone_id : data.zone_id
						}
					});

					$( '.wc-shipping-zone-method-selector select' ).trigger( 'change' );

					$('.wc-shipping-zone-method-input input').change( function() {
						const selected = $('.wc-shipping-zone-method-input input:checked');
						const id = selected.attr( 'id' );
						const description = $( `#${ id }-description` );
						const descriptions = $( '.wc-shipping-zone-method-input-help-text' );
						descriptions.css( 'display', 'none' );
						description.css( 'display', 'block' );
					});
				},
				/**
				 * The settings HTML is controlled and built by the settings api, so in order to refactor the
				 * markup, it needs to be manipulated here.
				 */
				reformatSettingsHTML: function( html ) {
					const formattingFunctions = [
						this.replaceHTMLTables,
						this.moveAdvancedCostsHelpTip,
						this.moveHTMLHelpTips,
						this.addCurrencySymbol
					];

					return formattingFunctions.reduce( ( formattedHTML, fn ) => {
						return fn( formattedHTML );
					}, html );
				},
				moveAdvancedCostsHelpTip: function( html ) {
					const htmlContent = $( html );
					const advancedCostsHelpTip = htmlContent.find( '#wc-shipping-advanced-costs-help-text' );
					advancedCostsHelpTip.addClass( 'wc-shipping-zone-method-fields-help-text' );

					const input = htmlContent.find( '#woocommerce_flat_rate_cost' );
					const fieldset = input.closest( 'fieldset' );
					advancedCostsHelpTip.appendTo( fieldset );

					return htmlContent.prop( 'outerHTML' );
				},
				addCurrencySymbol: function( html ) {
					if ( ! window.wc.wcSettings.CURRENCY || ! window.wc.currency.localiseMonetaryValue ) {
						return html;
					}
					const htmlContent = $( html );
					const priceInputs = htmlContent.find( '.wc-shipping-modal-price' );
					const config = window.wc.wcSettings.CURRENCY;
					const { symbol, symbolPosition } = config;

					priceInputs.addClass( `wc-shipping-currency-size-${ symbol.length }` );
					priceInputs.addClass( `wc-shipping-currency-position-${ symbolPosition }` );
					priceInputs.before(
						`<div class="wc-shipping-zone-method-currency wc-shipping-currency-position-${ symbolPosition }">${ symbol }</div>`
					);

					priceInputs.each( ( i ) => {
						const priceInput = $( priceInputs[ i ] );
						let value = priceInput.attr( 'value' );
						// Cost values are saved to the DB with thousands separators stripped and decimal separators converted to a dot.
						// If value is not a formula, then we need to check for incorrect decimal separator in the value returned
						// from the DB, and replace it with the correct one before passing it to the localiseMonetaryValue function.
						// Note: Negative flat rate shipping cost numbers are not supported.
						try {
							value = WCMaybeModifyDecimal.maybeModifyDecimal( value, config );
						} catch ( error ) {
							// There was an error modifying the decimal, so we leave the original value as-is.
							return;
						}
						// Keep any decimals beyond the store precision, so the stored cost is not rounded on display.
						// Cap at 15, the digits a double holds exactly. The formatter returns NaN above 20 decimals.
						const decimals = Math.min( WCNumberValidation.getDecimalCount( value, config ), 15 );
						const formatConfig = decimals > config.precision
							? Object.assign( {}, config, { precision: decimals } )
							: config;
						const formattedValue = window.wc.currency.localiseMonetaryValue( formatConfig, value );
						priceInput.attr( 'value', formattedValue );
					} );

					return htmlContent.prop( 'outerHTML' );
				},
				moveHTMLHelpTips: function( html ) {
					// These help tips aren't moved.
					const helpTipsToRetain = [
						'woocommerce_flat_rate_cost',
						'woocommerce_flat_rate_no_class_cost',
						'woocommerce_flat_rate_class_cost_'
					];

					const htmlContent = $( html );
					const labels = htmlContent.find( 'label' );
					labels.each( ( i ) => {
						const label = $( labels[ i ] );
						const helpTip = label.find( '.woocommerce-help-tip' );

						if ( helpTip.length === 0 ) {
							return;
						}

						const id = label.attr( 'for' );

						if ( helpTipsToRetain.some( ( tip ) => id.includes( tip ) ) ) {
							const helpTip = htmlContent.find( `label[for=${ id }] span.woocommerce-help-tip` );
							helpTip.addClass( 'wc-shipping-visible-help-text' );
							return;
						}

						// woocommerce_free_shipping_ignore_discounts gets a helpTip appended to its label.
						// Otherwise, add the text as the last element in the fieldset.
						if ( id === 'woocommerce_free_shipping_ignore_discounts' ) {
							const input = htmlContent.find( `#${ id }` );
							const fieldset = input.closest( 'fieldset' );
							const inputLabel = fieldset.find( 'label' );
							inputLabel.append( helpTip );
						} else {
							const text = helpTip.data( 'tip' );
							const input = htmlContent.find( `#${ id }` );
							const fieldset = input.closest( 'fieldset' );

							if ( fieldset.length && fieldset.find( '.wc-shipping-zone-method-fields-help-text' ).length === 0 ) {
								fieldset.append( `<div class="wc-shipping-zone-method-fields-help-text">${ text }</div>` );
							}
						}

						// Coupon discounts doesn't get a title on Free Shipping.
						if ( label.text().trim() === 'Coupons discounts' ) {
							label.text( '' );
						}

					} );

					return htmlContent.prop( 'outerHTML' );
				},
				replaceHTMLTables: function ( html ) {
					// Wrap the html content in a div
					const htmlContent = $( '<div>' + html + '</div>' );

					// `<table class="form-table" />` elements added by the Settings API need to be removed.
					// Modern browsers won't interpret other table elements like `td` not in a `table`, so
					// Removing the `table` is sufficient.
					const innerTables = htmlContent.find( 'table.form-table' );
					innerTables.each( ( i ) => {
						const table = $( innerTables[ i ] );
						const div = $( '<div class="wc-shipping-zone-method-fields" />' );
						div.html( table.html() );
						table.replaceWith( div );
					} );

					return htmlContent.prop('outerHTML');
				},
				onAddShippingMethodSubmitted: function( event, target, posted_data, closeModal ) {
					if ( 'wc-modal-add-shipping-method' === target ) {
						shippingMethodView.block();
						setRunning( shippingMethod, true );

						$('#btn-next').addClass( 'is-busy' );

						// Add method to zone via ajax call
						$.post( ajaxurl + ( ajaxurl.indexOf( '?' ) > 0 ? '&' : '?' ) + 'action=woocommerce_shipping_zone_add_method', {
							wc_shipping_zones_nonce : data.wc_shipping_zones_nonce,
							method_id               : posted_data.add_method_id,
							zone_id                 : data.zone_id
						}, function( response, textStatus ) {
							// An error response carries a message in place of the methods, so bail
							// before reading them.
							if (
								'success' !== textStatus ||
								! response ||
								! response.success ||
								! response.data
							) {
								$( '#btn-next' ).removeClass( 'is-busy' );
								shippingMethod.onSaveFailure();
								return;
							}

							if ( response.data.zone_id !== data.zone_id ) {
								data.zone_id = response.data.zone_id;
								if ( window.history.pushState ) {
									window.history.pushState(
										{},
										'',
										'admin.php?page=wc-settings&tab=shipping&zone_id=' + response.data.zone_id
									);
								}
							}

							// Avoid triggering a rerender here because we don't want to show the method
							// in the table in case merchant doesn't finish flow.

							shippingMethodView.model.set( 'methods', withPendingEdits( shippingMethodView.model, response.data.methods ) );

							// Setting 'methods' above marks the form dirty, which on the modal branch below
							// still has to warn about navigating away from unfinished settings, so only
							// the button is disabled here: an empty change set posts nothing and the
							// endpoint rejects it. A completed save clears the flag via 'saved:methods'.
							if ( _.isEmpty( shippingMethodView.model.changes ) ) {
								$save_button.attr( 'disabled', 'disabled' );
							}

							// Close original modal
							closeModal();

							var instance_id = response.data.instance_id,
							    method      = response.data.methods[ instance_id ];

							// The add request is done; any follow-up settings modal re-locks on its
							// own submit, so release here to avoid a stuck lock if it is cancelled.
							setRunning( shippingMethod, false );
							shippingMethodView.unblock();

							if ( method.settings_html ) {
								// Reformat a copy, so the method kept in the model holds the original HTML.
								var modalMethod = Object.assign( {}, method, {
									settings_html: shippingMethodView.reformatSettingsHTML( method.settings_html )
								} );

								// Pop up next modal
								$( this ).WCBackboneModal({
									template : 'wc-modal-shipping-method-settings',
									variable : {
										instance_id : instance_id,
										method      : modalMethod,
										status	    : 'new'
									},
									data : {
										instance_id : instance_id,
										method      : modalMethod,
										status	    : 'new'
									}
								});

								shippingMethodView.highlightOnFocus( '.wc-shipping-modal-price' );
							} else {
								// Non-modal methods are already added server-side; flush any pending zone edits and
								// re-render, mirroring the modal settings-save path so new zones keep their locations.
								if ( _.size( shippingMethodView.model.changes ) ) {
									// Block the methods table across the async save, as the modal path does.
									shippingMethodView.block();
									shippingMethodView.model.save();
								} else {
									// onSaveResponse releases a lock, so take one back for it.
									setRunning( shippingMethod, true );
									shippingMethodView.model.onSaveResponse( response, textStatus );
								}
							}

							$( document.body ).trigger( 'init_tooltips' );
						}, 'json' ).fail( function() {
							$( '#btn-next' ).removeClass( 'is-busy' );
							shippingMethod.onSaveFailure();
						} );
					}
				},
				// Free Shipping has hidden field elements depending on data values.
				possiblyHideFreeShippingRequirements: function( data ) {
					if ( Object.keys( data ).includes( 'woocommerce_free_shipping_requires' ) ) {
						const shouldHideRequirements = data.woocommerce_free_shipping_requires === null ||
							data.woocommerce_free_shipping_requires === '' ||
							data.woocommerce_free_shipping_requires === 'coupon';

						const select = $( '#woocommerce_free_shipping_requires' );
						const fieldset = select.closest( 'fieldset' );
						const allOtherLabelElementsAfter = fieldset.nextAll( 'label' );
						const allOtherFieldsetElementsAfter = fieldset.nextAll( 'fieldset' );

						allOtherLabelElementsAfter.each( ( i ) => {
							$( allOtherLabelElementsAfter[ i ] ).css( 'display', shouldHideRequirements ? 'none' : 'block' );
						} );

						allOtherFieldsetElementsAfter.each( ( i ) => {
							$( allOtherFieldsetElementsAfter[ i ] ).css( 'display', shouldHideRequirements ? 'none' : 'block' );
						} );
					}
				},
				onModalLoaded: function( event, target ) {
					if ( target === 'wc-modal-shipping-method-settings' ) {
						const updatePriceValidation = ( input ) => {
							const modal = input.closest( '.wc-backbone-modal-main' );
							const invalid = !! modal.querySelector( '.wc-shipping-invalid-price' );
							modal.querySelector( '#btn-ok' ).disabled = invalid;
							$( modal ).find( '.wc-shipping-method-add-class-costs' ).toggle( ! invalid );
						};
						document.querySelectorAll( '.wc-flat-rate-class-behavior' ).forEach( ( behavior ) => {
							const cost = document.getElementById( behavior.dataset.costId );
							if ( ! cost ) {
								return;
							}
							const behaviorLabel = document.querySelector( `label[for="${ behavior.id }"]` );
							const costLabel = document.querySelector( `label[for="${ cost.id }"]` );
							const behaviorFieldset = behavior.closest( 'fieldset' );
							const description = behaviorFieldset.querySelector( '.wc-flat-rate-unavailable-description' );
							if ( ! behaviorLabel || ! costLabel || ! description ) {
								return;
							}
							const row = document.createElement( 'div' );
							const behaviorColumn = document.createElement( 'div' );
							const costColumn = document.createElement( 'div' );
							row.className = 'wc-flat-rate-class-row';
							behaviorLabel.before( row );
							behaviorColumn.append( behaviorLabel, behaviorFieldset );
							costColumn.append( costLabel, cost.closest( 'fieldset' ) );
							row.append( behaviorColumn, costColumn );
							const updateClassCost = () => {
								costColumn.hidden = behavior.value !== 'add';
								if ( costColumn.hidden && cost.classList.contains( 'wc-shipping-invalid-price' ) ) {
									cost.value = cost.defaultValue;
									cost.dispatchEvent( new Event( 'input', { bubbles: true } ) );
								}
								description.hidden = false;
								description.parentElement.hidden = behavior.value !== 'unavailable';
							};
							behavior.addEventListener( 'change', updateClassCost );
							updateClassCost();
						} );
						const methodName = document.getElementById( 'woocommerce_flat_rate_title' );
						if ( methodName ) {
							const updateMethodName = () => {
								document.querySelectorAll( '.wc-flat-rate-method-name' ).forEach( ( name ) => {
									name.textContent = methodName.value;
								} );
							};
							methodName.addEventListener( 'input', updateMethodName );
							updateMethodName();
						}
						const select = $( '#woocommerce_free_shipping_requires' );
						if ( select.length > 0 ) {
							event.data.view.possiblyHideFreeShippingRequirements( { woocommerce_free_shipping_requires: select.val() } );
						}

						event.data.view.possiblyAddShippingClassLink( event );
						if ( window.wc.wcSettings.CURRENCY && window.wc.currency.localiseMonetaryValue ) {
							const config = window.wc.wcSettings.CURRENCY;
							$('.wc-shipping-modal-price').on( 'input', function() {
								// When the user types, we validate the value.
								const value = $(this).val();
								$(this).removeClass( 'wc-shipping-invalid-price' );
								$(this).siblings( 'span.wc-shipping-invalid-price-message' ).remove();
								if ( ! WCNumberValidation.isValidFormattedNumber( value, config ) ) {
									$(this).addClass( 'wc-shipping-invalid-price' );
									$('<span class="wc-shipping-zone-method-fields-help-text wc-shipping-invalid-price-message">'
										+ shippingZoneMethodsLocalizeScript.strings.invalid_number_format
										+ '</span>').insertAfter( this );
								}
								updatePriceValidation( this );
							});

							$('.wc-shipping-modal-price').on('blur', function() {
								const value = $(this).val();
								// Keep any decimals beyond the store precision, so the typed cost is not rounded on blur.
								// Cap at 15, the digits a double holds exactly. The formatter returns NaN above 20 decimals.
								const decimals = Math.min( WCNumberValidation.getDecimalCount( value, config ), 15 );
								const formatConfig = decimals > config.precision
									? Object.assign( {}, config, { precision: decimals } )
									: config;
								const formattedValue = window.wc.currency.localiseMonetaryValue( formatConfig, value );
								$(this).val( formattedValue );
							});
						}
					}
				},
				possiblyAddShippingClassLink: function( event ) {
					const article = $( 'article.wc-modal-shipping-method-settings' );
					const shippingClassesCount = article.data( 'shipping-classes-count' );
					const status = article.data( 'status' );
					const instance_id = article.data( 'id' );
					const model = event.data.view.model;
					const methods = _.indexBy( model.get( 'methods' ), 'instance_id' );
					const method = methods[ instance_id ];

					if ( method.id === 'flat_rate' && shippingClassesCount === 0 ) {
						const link = article.find( '.wc-shipping-method-add-class-costs' );
						link.css( 'display', 'block' );
					}
				},
				validateFormArguments: function( event, target, data ) {
					if ( target === 'wc-modal-add-shipping-method' ) {
						if ( data.add_method_id && ! shippingMethod.isRunning ) {
							const nextButton = document.getElementById( 'btn-next' );
							nextButton.disabled = false;
							nextButton.classList.remove( 'disabled' );
						}
					} else if ( target === 'wc-modal-shipping-method-settings' ) {
						event.data.view.possiblyHideFreeShippingRequirements( data );
					}
				},
				onCloseConfigureShippingMethod: function( event, target, post_data, addButtonCalled ) {
					if ( target === 'wc-modal-shipping-method-settings' ) {
						var btnData = $( '#btn-ok' ).data();

						if ( ! addButtonCalled && btnData && btnData.status === 'new' ) {
							shippingMethodView.block();
							setRunning( shippingMethod, true );

							var view    = shippingMethodView,
								model   = view.model,
								instance_id = post_data.instance_id;

							var onCleanupFailure = function() {
								setRunning( shippingMethod, false );
								window.alert( data.strings.remove_method_failed );
								shippingMethodView.unblock();
								// The method is still in the model and on the server, and the add deliberately
								// skipped rendering it, so draw it now or the merchant cannot reach it. The
								// delete handler's failure path must not render, as it never touched the model.
								shippingMethodView.render();
								// The method stays on the server, so nothing is left to warn about, and
								// clearing the warning switches Save off too. Otherwise Save comes back,
								// the same rule applyMethodRemoval() applies on success.
								if ( _.isEmpty( shippingMethod.changes ) ) {
									shippingMethodView.clearUnloadConfirmation();
								} else if ( ! shippingMethod.isRunning ) {
									$save_button.prop( 'disabled', false );
								}
							};

							// Remove method to zone via ajax call
							$.post( {
								url: ajaxurl + ( ajaxurl.indexOf( '?' ) > 0 ? '&' : '?') + 'action=woocommerce_shipping_zone_remove_method',
								data: {
									wc_shipping_zones_nonce: data.wc_shipping_zones_nonce,
									instance_id: instance_id,
									zone_id: data.zone_id,
								},
								success: function( response, textStatus ) {
									// A refused removal still arrives as HTTP 200, so check the payload
									// before treating the method as gone.
									if ( 'success' !== textStatus || ! response || ! response.success || ! response.data ) {
										onCleanupFailure();
										return;
									}

									setRunning( shippingMethod, false );
									applyMethodRemoval( model, view, response, instance_id );
									shippingMethodView.unblock();
								},
								error: onCleanupFailure,
								dataType: 'json'
							});
						}
					}
				},
				onTogglePostcodes: function( event ) {
					event.preventDefault();
					var $tr = $( this ).closest( 'tr');
					$tr.find( '.wc-shipping-zone-postcodes' ).show();
					$tr.find( '.wc-shipping-zone-postcodes-toggle' ).hide();
				}
			} ),
			shippingMethod = new ShippingMethod({
				methods: data.methods,
				zone_name: data.zone_name
			} ),
			shippingMethodView = new ShippingMethodView({
				model:    shippingMethod,
				el:       $tbody
			} );

		// Index the server's methods and lay the merchant's unsaved edits over them. The server is
		// the truth for which methods exist, except those already removed: a response that arrives
		// late carries an older list that still has them. The edits stay the truth for how they look.
		function withPendingEdits( model, methods ) {
			var pending = _.omit( model.changes.methods || {}, 'methods' ),
				fresh   = _.omit( _.indexBy( methods, 'instance_id' ), _.keys( model.removedIds || {} ) );

			// Only these two are editable without a save, so only these may override the server.
			_.each( pending, function( row, id ) {
				if ( fresh[ id ] ) {
					_.extend( fresh[ id ], _.pick( row, 'enabled', 'method_order' ) );
				}
			} );

			return fresh;
		}

		// Apply a completed removal.
		function applyMethodRemoval( model, view, response, instance_id ) {
			model.removedIds = model.removedIds || {};
			model.removedIds[ instance_id ] = true;

			// The removed row's pending edits are moot. 'methods' is a key logChanges seeds,
			// not a row, so it never counts as a pending edit.
			if ( model.changes.methods ) {
				delete model.changes.methods[ instance_id ];
				if ( _.isEmpty( _.omit( model.changes.methods, 'methods' ) ) ) {
					delete model.changes.methods;
				}
			}

			model.set( 'methods', withPendingEdits( model, response.data.methods ) );

			// Save stays off while another operation runs; whichever finishes last restores it.
			if ( _.isEmpty( model.changes ) ) {
				view.clearUnloadConfirmation();
			} else if ( ! model.isRunning ) {
				$save_button.prop( 'disabled', false );
			}
			view.render();
		}

		// Lock or release the controls that start an operation. While one runs, the method rows
		// stay blocked (via render()) and Save, Add method, the add modal's method selector and
		// its Continue button are disabled, so no second action can begin. Save re-enables through
		// the unsaved-changes flow, Continue through the modal's own validation.
		// Operations can overlap, so this counts them: the controls unlock only when the last one ends.
		// Every setRunning( model, true ) needs exactly one matching false.
		function setRunning( model, running ) {
			model.runningCount = Math.max( 0, ( model.runningCount || 0 ) + ( running ? 1 : -1 ) );
			model.isRunning = model.runningCount > 0;
			$add_method_button.prop( 'disabled', model.isRunning );
			// Disabled controls fire no input events, so validation cannot re-enable Continue mid-run.
			$( '.wc-shipping-zone-method-selector' ).prop( 'disabled', model.isRunning );
			if ( model.isRunning ) {
				$save_button.prop( 'disabled', true );
				$( '#btn-next' ).prop( 'disabled', true ).addClass( 'disabled' );
			} else {
				// Re-validate so Continue matches the selection the merchant already made.
				// Continue sits in the footer, outside the form, so walk up to the dialog first.
				$( '#btn-next' ).closest( '#wc-backbone-modal-dialog' ).find( 'form' ).trigger( 'input' );
			}
		}

		shippingMethodView.render();

		$tbody.sortable({
			items: 'tr',
			cursor: 'move',
			axis: 'y',
			handle: 'td.wc-shipping-zone-method-sort',
			scrollSensitivity: 40
		});
	});
})( jQuery, shippingZoneMethodsLocalizeScript, wp, ajaxurl );
