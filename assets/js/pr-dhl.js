jQuery(function($) {
	var wc_shipment_dhl_label_items = {
		// init Class
		init: function() {
			$('#woocommerce-shipment-dhl-label').on(
				'click',
				'#dhl-label-button, #dhl-label-edit-save',
				this.save_dhl_label,
			);

			$('#woocommerce-shipment-dhl-label').on(
				'click',
				'#dhl-edit-label',
				this.start_label_edit,
			);

			$('#woocommerce-shipment-dhl-label').on('click', '#dhl-label-edit-cancel', function() {
				wc_shipment_dhl_label_items.end_label_edit(true);
			});

			$('#woocommerce-shipment-dhl-label').on(
				'click',
				'#dhl-reprint-label',
				this.reprint_dhl_label,
			);

			$('#woocommerce-shipment-dhl-label').on(
				'click',
				'#dhl-track-shipment',
				this.track_dhl_shipment,
			);

			$('#woocommerce-shipment-dhl-label').on(
				'click',
				'a#dhl_delete_label, a#dhl_remove_label',
				this.delete_dhl_label,
			);

			$('#woocommerce-shipment-dhl-label').on(
				'click',
				'#dhl-label-print-button',
				this.print_dhl_label,
			);

			$('#woocommerce-shipment-dhl-label').on(
				'change',
				'#pr_dhl_return_address_enabled',
				this.show_hide_return,
			);
			wc_shipment_dhl_label_items.show_hide_return();

			$('#woocommerce-shipment-dhl-label').on(
				'change',
				'#pr_dhl_identcheck',
				this.show_hide_ident,
			);
			wc_shipment_dhl_label_items.show_hide_ident();

			$('#woocommerce-shipment-dhl-label').on(
				'change',
				'#pr_dhl_routing',
				this.show_hide_routing,
			);
			wc_shipment_dhl_label_items.show_hide_routing();

			$('#woocommerce-shipment-dhl-label').on(
				'change',
				'#pr_dhl_product',
				this.validate_product_return,
			);

			$('#woocommerce-shipment-dhl-label').on(
				'change',
				'select#pr_dhl_total_packages',
				this.process_package_action,
			);

			$('#woocommerce-shipment-dhl-label').on(
				'change',
				'#pr_dhl_multi_packages_enabled',
				this.show_hide_packages,
			);
			wc_shipment_dhl_label_items.show_hide_packages();

			$('#woocommerce-shipment-dhl-label').on(
				'change',
				'#pr_dhl_duties',
				this.show_hide_incoterm_tax_id,
			);
			wc_shipment_dhl_label_items.show_hide_incoterm_tax_id();

			$('#woocommerce-shipment-dhl-label').on(
				'change',
				'#pr_dhl_tax_id_type',
				this.show_hide_tax_id,
			);
			wc_shipment_dhl_label_items.show_hide_tax_id();
		},

		// Extract the entries for the given package attribute
		get_package_array: function($form, attrib) {
			var $element = $form.find('input[name="pr_dhl_packages_' + attrib + '[]"]');
			var result = [];

			if ('undefined' !== typeof $element && $element) {
				result = $element
					.map(function() {
						return $(this).val();
					})
					.get();
			}

			return result;
		},

		// Extract all user inputted packages. Retrieving all available
		// package info or attributes.
		get_packages_for_saving: function($form, required) {
			var total = $form.find('select#pr_dhl_total_packages').val();
			var packages = [],
				error = false,
				invalid_number = false;

			var numbers = this.get_package_array($form, 'number');
			var weights = this.get_package_array($form, 'weight');
			var lengths = this.get_package_array($form, 'length');
			var widths = this.get_package_array($form, 'width');
			var heights = this.get_package_array($form, 'height');

			for (var i = 0; i < parseInt(total); i++) {
				if (required) {
					if (
						!numbers[i].length ||
						!weights[i].length ||
						!lengths[i].length ||
						!widths[i].length ||
						!heights[i].length
					) {
						error = true;
						break;
					} else {
						if (
							!$.isNumeric(weights[i]) ||
							!$.isNumeric(lengths[i]) ||
							!$.isNumeric(widths[i]) ||
							!$.isNumeric(heights[i])
						) {
							invalid_number = true;
							break;
						}
					}
				}

				packages.push({
					number: numbers[i],
					weight: weights[i],
					length: lengths[i],
					width: widths[i],
					height: heights[i],
				});
			}

			if (invalid_number) {
				return 'invalid_number';
			}

			return !error ? packages : false;
		},

		// Process the cloning (adding) and removing of package entries based
		// on the total packages selected by the user.
		process_package_action: function() {
			var old_value = $(this).data('current');
			var value = $(this).val();
			var $container = $('.total_packages_container');

			if (parseInt(old_value) < parseInt(value)) {
				var new_value = parseInt(value) - parseInt(old_value);
				var $clone, $package_number, new_number;

				for (var i = 0; i < new_value; i++) {
					$clone = $container.find('.package_item:last').clone();
					$package_number = parseInt(
						$clone.find('.package_number > input').data('sequence'),
					);
					new_number = parseInt($package_number) + 1;

					// We'll update both the cache and DOM to make sure that we get
					// the expected behaviour when pulling the sequence number for processing.
					$clone.find('.package_number > input').attr('data-sequence', new_number); // this updates the DOM
					$clone.find('.package_number > input').data('sequence', new_number); // this updates the jquery cache

					$clone.find('.package_number > input').val(new_number);
					$clone.find('.package_item_field.clearable > input').val('');
					$container.append($clone);
				}
			} else {
				$container.find('.package_item').slice(value).remove();
			}

			$(this).data('current', value);
		},

		validate_product_return: function() {
			var selected_product = $('#pr_dhl_product').val();

			if (selected_product != 'V01PAK' && selected_product != 'V01PRIO') {
				$('#pr_dhl_return_address_enabled')
					.prop('checked', false)
					.trigger('change');
				$('#pr_dhl_return_address_enabled').prop('disabled', 'disabled');
			} else {
				$('#pr_dhl_return_address_enabled').removeAttr('disabled');
			}
		},

		show_hide_return: function() {
			var is_checked = $('#pr_dhl_return_address_enabled').prop('checked');

			$('#shipment-dhl-label-form')
				.children()
				.each(function() {
					// If class exists, and is not 'pr_dhl_return_address_enabled' but is 'pr_dhl_return_' field
					if (
						$(this).attr('class') &&
						$(this).attr('class').indexOf('pr_dhl_return_address_enabled') == -1 &&
						$(this).attr('class').indexOf('pr_dhl_return') >= 0
					) {
						if (is_checked) {
							$(this).show();
						} else {
							$(this).hide();
						}
					}
				});
		},

		show_hide_tax_id: function() {
			var tax_id_type = $('select#pr_dhl_tax_id_type :selected').val();

			// If type is IOSS (DHL), or none selected
			if (tax_id_type == '4' || tax_id_type == 'none' || tax_id_type == '') {
				$('.pr_dhl_tax_id_field').hide();
				$('#pr_dhl_tax_id').val('');
			} else {
				$('.pr_dhl_tax_id_field').show();

				// Country specific check based on tax id type selected
				var data = {
					action: 'wc_shipment_dhl_check_order_country_show_tax_id',
					order_id: woocommerce_admin_meta_boxes.post_id,
					tax_id_type: tax_id_type,
				};
				$.post(woocommerce_admin_meta_boxes.ajax_url, data, function(response) {
					if (response.hide_tax_id == true) {
						$('.pr_dhl_tax_id_field').hide();
						$('#pr_dhl_tax_id').val('');
					} else {
						$('.pr_dhl_tax_id_field').show();
					}
				});
			}
		},

		show_hide_incoterm_tax_id: function() {
			var incoterm_selected = $('select#pr_dhl_duties :selected').val();

			var data = {
				action: 'wc_shipment_dhl_check_incoterm_tax_id',
				order_id: woocommerce_admin_meta_boxes.post_id,
				incoterm: incoterm_selected,
				tax_id_type: $('#pr_dhl_tax_id_type').val(),
			};

			$.post(woocommerce_admin_meta_boxes.ajax_url, data, function(response) {
				if (response.hide_tax_id == true) {
					$('.pr_dhl_tax_id_field').hide();
					$('#pr_dhl_tax_id').val('');
					$('#pr_dhl_tax_id_type').val('none');
				} else {
					$('.pr_dhl_tax_id_field').show();
				}

				if (response.hide_tax_type == true) {
					$('.pr_dhl_tax_id_type_field').hide();
					$('#pr_dhl_tax_id_type').val('none');
				} else {
					$('.pr_dhl_tax_id_type_field').show();
				}
			});
		},

		show_hide_ident: function() {
			var is_checked = $('#pr_dhl_identcheck').prop('checked');

			$('#shipment-dhl-label-form')
				.children()
				.each(function() {
					// If class exists, and is not 'pr_dhl_return_address_enabled' but is 'pr_dhl_return_' field
					if (
						$(this).attr('class') &&
						$(this).attr('class').indexOf('pr_dhl_identcheck_field ') == -1 &&
						$(this).attr('class').indexOf('pr_dhl_identcheck') >= 0
					) {
						if (is_checked) {
							$(this).show();
						} else {
							$(this).hide();
						}
					}
				});
		},

		show_hide_routing: function() {
			var is_checked = $('#pr_dhl_routing').prop('checked');

			$('#shipment-dhl-label-form')
				.children()
				.each(function() {
					// If class exists, and is not 'pr_dhl_return_address_enabled' but is 'pr_dhl_return_' field
					if (
						$(this).attr('class') &&
						$(this).attr('class').indexOf('pr_dhl_routing_field ') == -1 &&
						$(this).attr('class').indexOf('pr_dhl_routing') >= 0
					) {
						if (is_checked) {
							$(this).show();
						} else {
							$(this).hide();
						}
					}
				});
		},

		show_hide_packages: function() {
			// Only relevant for Paket so check if exists
			if (!$('#pr_dhl_multi_packages_enabled').length) {
				return;
			}

			var is_checked = $('#pr_dhl_multi_packages_enabled').prop('checked');

			if (is_checked) {
				$('#pr_dhl_weight').prop('disabled', 'disabled');
			} else {
				$('#pr_dhl_weight').removeAttr('disabled');
			}

			$('#shipment-dhl-label-form')
				.children()
				.each(function() {
					// If class exists, and is not 'pr_dhl_multi_packages_enabled' but is 'pr_dhl_total_packages' or 'total_packages_container' fields
					if (
						$(this).attr('class') &&
						$(this).attr('class').indexOf('pr_dhl_multi_packages_enabled') == -1 &&
						($(this).attr('class').indexOf('pr_dhl_total_packages') >= 0 ||
							$(this).attr('class').indexOf('total_packages_container') >= 0)
					) {
						if (is_checked) {
							$(this).show();
						} else {
							$(this).hide();
						}
					}
				});
		},

		// Unlock the fields of an existing label, so that they can be changed
		start_label_edit: function() {
			var $form = $('#shipment-dhl-label-form');

			$form.find('.wc_dhl_error, .dhl-label-message').remove();

			$form.find('input, select, textarea').each(function() {
				var $field = $(this);

				$field.data('dhl_old_value', $field.is(':checkbox') ? $field.prop('checked') : $field.val());
				$field.prop('disabled', false);
			});

			wc_shipment_dhl_label_items.get_label_controls().hide();

			$('<div id="dhl-label-edit"></div>')
				.append(
					$('<button type="button" id="dhl-label-edit-save" class="button button-primary"></button>').text(
						dhl_label_data.edit_save_text,
					),
					' ',
					$('<button type="button" id="dhl-label-edit-cancel" class="button"></button>').text(
						dhl_label_data.edit_cancel_text,
					),
				)
				.appendTo($form);
		},

		// Lock the fields again, and put the old values back if the label was not changed
		end_label_edit: function(restore) {
			var $form = $('#shipment-dhl-label-form');

			$form.find('.wc_dhl_error').remove();
			$('#dhl-label-edit').remove();

			$form.find('input, select, textarea').each(function() {
				var $field = $(this);

				if (restore && $field.is(':checkbox')) {
					$field.prop('checked', $field.data('dhl_old_value'));
				} else if (restore) {
					$field.val($field.data('dhl_old_value'));
				}
			});

			if (restore) {
				// Show the fields that belong to the old values
				$form.find('select, input:checkbox').trigger('change');
			}

			$form.find('input, select, textarea').prop('disabled', true);
			wc_shipment_dhl_label_items.get_label_controls().show();
		},

		// Everything that belongs to an existing label
		get_label_controls: function() {
			return $('#shipment-dhl-label-form').find(
				'#dhl-label-print, #dhl-label-print-button, #dhl-export-invoice, #dhl-label-tools, .wc_dhl_delete',
			);
		},

		show_label_message: function(message) {
			$('<p class="dhl-label-message"></p>').text(message).appendTo('#shipment-dhl-label-form');
		},

		// Send a request about the existing label
		post_label_request: function(action, on_success) {
			var $form = $('#shipment-dhl-label-form');

			$form.find('.wc_dhl_error, .dhl-label-message').remove();

			$form.block({
				message: null,
				overlayCSS: {
					background: '#fff',
					opacity: 0.6,
				},
			});

			$.post(
				woocommerce_admin_meta_boxes.ajax_url,
				{
					action: action,
					order_id: woocommerce_admin_meta_boxes.post_id,
					pr_dhl_label_nonce: $('#pr_dhl_label_nonce').val(),
				},
				function(response) {
					if (response.error) {
						$form.append('<p class="wc_dhl_error">' + response.error + '</p>');
					} else {
						on_success(response);
					}
				},
			)
				.fail(wc_shipment_dhl_label_items.show_request_error)
				.always(function() {
					$form.unblock();
				});
		},

		show_request_error: function() {
			$('<p class="wc_dhl_error"></p>')
				.text(dhl_label_data.request_error)
				.appendTo('#shipment-dhl-label-form');
		},

		reprint_dhl_label: function() {
			wc_shipment_dhl_label_items.post_label_request('wc_shipment_dhl_reprint_label', function(response) {
				$('#dhl-label-print').attr('href', response.label_url);
				wc_shipment_dhl_label_items.show_label_message(response.message);
			});
		},

		track_dhl_shipment: function() {
			wc_shipment_dhl_label_items.post_label_request('wc_shipment_dhl_track', function(response) {
				$('#dhl-tracking-events').html(response.tracking);
			});
		},

		save_dhl_label: function() {
			// loop through inputs within id 'shipment-dhl-label-form'

			var data = {
				action: 'wc_shipment_dhl_gen_label',
				order_id: woocommerce_admin_meta_boxes.post_id,
			};

			// The same fields are sent to change an existing label
			var is_edit = $('#dhl-label-edit').length > 0;

			if (is_edit) {
				data.action = 'wc_shipment_dhl_edit_label';
			}

			// In case an error has occured.
			var abort = false;
			var $form = $('#shipment-dhl-label-form');
			$form.each(function(i, div) {
				$(div)
					.find('input')
					.each(function(j, element) {
						if ($(element).attr('type') == 'checkbox') {
							if ($(element).prop('checked')) {
								data[$(element).attr('name')] = 'yes';
							} else {
								data[$(element).attr('name')] = 'no';
							}
						} else {
							var eName = $(element).attr('name');
							// Do NOT add array inputs here!
							if (eName.indexOf('[]') == -1) {
								data[$(element).attr('name')] = $(element).val();
							}
						}
					});

				$(div)
					.find('select')
					.each(function(j, element) {
						data[$(element).attr('name')] = $(element).val();
					});

				$(div)
					.find('textarea')
					.each(function(j, element) {
						data[$(element).attr('name')] = $(element).val();
					});
			});

			// Since, we're not posting the form directly, rather we're using jquery to pull
			// the data individually, therefore, we're implementing a personalize API to extract
			// our packages and add it to the "pr_dhl_packages" field for saving.
			if ($('#pr_dhl_multi_packages_enabled').prop('checked')) {
				var packages = wc_shipment_dhl_label_items.get_packages_for_saving(
					$form,
					true,
				);
				if (!packages) {
					alert(
						'It appears that one or more of your packages contains empty information. Please make sure you fill the package number, weight, length, width and height of the package before submitting.',
					);
					abort = true;
				} else {
					if (packages == 'invalid_number') {
						alert(
							'One or more of your entries contains invalid values. Only numeric values are allowed in the package line items. Please kindly check your entries and try again.',
						);
						abort = true;
					} else {
						if (packages.length) {
							data['pr_dhl_packages_number'] =
								wc_shipment_dhl_label_items.get_package_array($form, 'number');
							data['pr_dhl_packages_weight'] =
								wc_shipment_dhl_label_items.get_package_array($form, 'weight');
							data['pr_dhl_packages_length'] =
								wc_shipment_dhl_label_items.get_package_array($form, 'length');
							data['pr_dhl_packages_width'] =
								wc_shipment_dhl_label_items.get_package_array($form, 'width');
							data['pr_dhl_packages_height'] =
								wc_shipment_dhl_label_items.get_package_array($form, 'height');
						}
					}
				}
			}

			if (!abort) {
				// Remove any errors from last attempt to create label
				$('#shipment-dhl-label-form .wc_dhl_error').remove();

				$('#shipment-dhl-label-form').block({
					message: null,
					overlayCSS: {
						background: '#fff',
						opacity: 0.6,
					},
				});

				$.post(woocommerce_admin_meta_boxes.ajax_url, data, function(response) {
					$('#shipment-dhl-label-form').unblock();
					if (response.error) {
						$('#shipment-dhl-label-form').append(
							'<p class="wc_dhl_error">' + response.error + '</p>',
						);
						wc_shipment_dhl_label_items.show_remove_link(response);
					} else if (is_edit) {
						wc_shipment_dhl_label_items.end_label_edit(false);
						$('#dhl-label-print').attr('href', response.label_url);
						$('#dhl-export-invoice').remove();

						if (response.export_invoice_button) {
							$('#dhl-label-print-button').after(response.export_invoice_button);
						}

						if (response.warning) {
							$('#shipment-dhl-label-form').append(
								'<p class="wc_dhl_error">' + response.warning + '</p>',
							);
						} else {
							wc_shipment_dhl_label_items.show_label_message(response.message);
						}
					} else {
						// Disable all form items
						$(function() {
							$('#shipment-dhl-label-form').each(function(i, div) {
								$(div)
									.find('input')
									.each(function(j, element) {
										$(element).prop('disabled', 'disabled');
									});

								$(div)
									.find('select')
									.each(function(j, element) {
										$(element).prop('disabled', 'disabled');
									});

								$(div)
									.find('textarea')
									.each(function(j, element) {
										$(element).prop('disabled', 'disabled');
									});
							});
						});

						$('#dhl-label-button').remove();
						$('#shipment-dhl-label-form').append(dhl_label_data.print_button);
						$('#dhl-label-print').attr('href', response.label_url); // update new url
						$('#shipment-dhl-label-form').append(
							dhl_label_data.print_label_button,
						);
						if (response.export_invoice_button) {
							$('#shipment-dhl-label-form').append(response.export_invoice_button);
						}
						$('#shipment-dhl-label-form').append(dhl_label_data.delete_label);
						if (response.label_tools) {
							$('#shipment-dhl-label-form').append(response.label_tools);
						}

						if (response.tracking_note) {
							$('#woocommerce-order-notes').block({
								message: null,
								overlayCSS: {
									background: '#fff',
									opacity: 0.6,
								},
							});

							var data = {
								action: 'woocommerce_add_order_note',
								post_id: woocommerce_admin_meta_boxes.post_id,
								note_type: response.tracking_note_type,
								note: response.tracking_note,
								security: woocommerce_admin_meta_boxes.add_order_note_nonce,
							};

							$.post(
								woocommerce_admin_meta_boxes.ajax_url,
								data,
								function(response_note) {
									// alert(response_note);
									$('ul.order_notes').prepend(response_note);
									$('#woocommerce-order-notes').unblock();
									$('#add_order_note').val('');
								},
							);
						}

						$(document).trigger('pr_dhl_saved_label');
					}
				}).fail(function() {
					$('#shipment-dhl-label-form').unblock();
					wc_shipment_dhl_label_items.show_request_error();
				});
			}

			return false;
		},

		// Offers to remove what the order has without contacting DHL, when the server says that this can help
		show_remove_link: function(response) {
			if (response.can_remove) {
				$('<a href="#" id="dhl_remove_label"></a>')
					.text(response.remove_text || dhl_label_data.remove_label_text)
					.data({ confirm: response.remove_confirm, discard: response.discard_shipment })
					.appendTo($('<p class="wc_dhl_error"></p>').appendTo('#shipment-dhl-label-form'));
			}
		},
		delete_dhl_label: function() {
			// Offered after a failed delete, removes the label from the order without contacting DHL
			var remove_only = $(this).is('#dhl_remove_label');
			// Read this first, because the link is removed below
			var discard_shipment = $(this).data('discard');

			if (
				remove_only &&
				!window.confirm($(this).data('confirm') || dhl_label_data.remove_label_confirm)
			) {
				return false;
			}

			$('#shipment-dhl-label-form').find('.wc_dhl_error, .dhl-label-message').remove();

			$('#shipment-dhl-label-form').block({
				message: null,
				overlayCSS: {
					background: '#fff',
					opacity: 0.6,
				},
			});

			var data = {
				action: 'wc_shipment_dhl_delete_label',
				order_id: woocommerce_admin_meta_boxes.post_id,
				pr_dhl_label_nonce: $('#pr_dhl_label_nonce').val(),
			};

			if (discard_shipment) {
				// Not the label, only the shipment of a manifest that blocks it
				data.action = 'wc_shipment_dhl_discard_manifest';
				data.discard_shipment = discard_shipment;
			} else if (remove_only) {
				data.remove_only = 1;
			}

			$.post(woocommerce_admin_meta_boxes.ajax_url, data, function(response) {
				$('#shipment-dhl-label-form').unblock();
				if (response.error) {
					$('#shipment-dhl-label-form').append(
						'<p class="wc_dhl_error">Error: ' + response.error + '</p>',
					);

					wc_shipment_dhl_label_items.show_remove_link(response);
				} else {
					$('#shipment-dhl-label-form .wc_dhl_delete').remove();
					// Enable all form items
					$(function() {
						$('#shipment-dhl-label-form').each(function(i, div) {
							$(div)
								.find('input')
								.each(function(j, element) {
									$(element).removeAttr('disabled');
								});

							$(div)
								.find('select')
								.each(function(j, element) {
									$(element).removeAttr('disabled');
								});

							$(div)
								.find('textarea')
								.each(function(j, element) {
									$(element).removeAttr('disabled');
								});
						});
					});

					$('#dhl-label-print').remove();
					$('#dhl-label-print-button').remove();
					$('#dhl-export-invoice').remove();
					$('#dhl-label-tools').remove();

					// It is still there when only an unconfirmed manifest was discarded
					if (!$('#dhl-label-button').length) {
						$('#shipment-dhl-label-form').append(dhl_label_data.main_button);
					}

					if (response.dhl_tracking_num) {
						var tracking_note;
						$('ul.order_notes li').each(function(i) {
							tracking_note = $(this);
							tracking_note_html = $(this).html();
							if (tracking_note_html.indexOf(response.dhl_tracking_num) >= 0) {
								// var tracking_note = $( this ).closest( 'li.tracking_note' );
								$(tracking_note).block({
									message: null,
									overlayCSS: {
										background: '#fff',
										opacity: 0.6,
									},
								});

								var data_note = {
									action: 'woocommerce_delete_order_note',
									note_id: $(tracking_note).attr('rel'),
									security: woocommerce_admin_meta_boxes.delete_order_note_nonce,
								};

								$.post(woocommerce_admin_meta_boxes.ajax_url, data_note, function() {
									$(tracking_note).remove();
								});

								return false;
							}
						});
					}

					$(document).trigger('pr_dhl_deleted_label');
				}
			}).fail(function() {
				$('#shipment-dhl-label-form').unblock();
				wc_shipment_dhl_label_items.show_request_error();
			});

			return false;
		},

		// Fetch the label file and send it to the browser's print dialog
		print_dhl_label: function() {
			var $form = $('#shipment-dhl-label-form');
			var label_url = $('#dhl-label-print').attr('href');

			$form.find('.wc_dhl_error').remove();

			if (!label_url || '#' === label_url) {
				return false;
			}

			$form.block({
				message: null,
				overlayCSS: {
					background: '#fff',
					opacity: 0.6,
				},
			});

			fetch(label_url, { credentials: 'same-origin' })
				.then(function(response) {
					if (!response.ok) {
						throw new Error('HTTP ' + response.status);
					}

					return response.arrayBuffer();
				})
				.then(function(buffer) {
					var format = wc_shipment_dhl_label_items.get_label_format(buffer);

					if ('pdf' === format) {
						return wc_shipment_dhl_label_items.print_label_pdf(buffer);
					} else if ('png' === format) {
						return wc_shipment_dhl_label_items.print_label_png(buffer);
					} else if ('zpl' === format) {
						wc_shipment_dhl_label_items.show_print_error(
							dhl_label_data.print_error_zpl,
						);
					} else {
						// Not a label file, e.g. an error or login page
						wc_shipment_dhl_label_items.show_print_error(
							dhl_label_data.print_error_load,
						);
					}
				})
				.catch(function() {
					wc_shipment_dhl_label_items.show_print_error(
						dhl_label_data.print_error_load,
					);
				})
				.then(function() {
					$form.unblock();
				});

			return false;
		},

		// Work out the label format from the file contents, since the download
		// endpoint serves every format as a generic binary file.
		get_label_format: function(buffer) {
			var bytes = new Uint8Array(buffer, 0, Math.min(buffer.byteLength, 1024));
			var header = String.fromCharCode.apply(null, bytes);

			if (header.indexOf('%PDF-') >= 0) {
				return 'pdf';
			}

			if (0 === header.indexOf('\x89PNG')) {
				return 'png';
			}

			if (header.indexOf('^XA') >= 0) {
				return 'zpl';
			}

			return '';
		},

		show_print_error: function(message) {
			$('#shipment-dhl-label-form').append(
				$('<p class="wc_dhl_error"></p>').text(message),
			);
		},

		// Create the off-screen frame that holds the label while it prints
		create_print_frame: function(label_blob_url) {
			// Clean up after the previous print job, there is no reliable way
			// to tell when the print dialog of a frame has been closed.
			var $old_frame = $('#dhl-label-print-frame');
			if ($old_frame.length) {
				if ($old_frame.data('label_blob_url')) {
					URL.revokeObjectURL($old_frame.data('label_blob_url'));
				}

				$old_frame.remove();
			}

			// The frame has to be rendered for Firefox to print it, so it is
			// made invisible instead of being hidden.
			return $('<iframe id="dhl-label-print-frame" tabindex="-1"></iframe>')
				.attr('aria-hidden', 'true')
				.css({
					position: 'fixed',
					left: 0,
					top: 0,
					width: '1px',
					height: '100px',
					border: 0,
					opacity: 0,
					pointerEvents: 'none',
				})
				.data('label_blob_url', label_blob_url);
		},

		print_frame: function($frame, delay) {
			$frame.one('load', function() {
				var frame = this;

				setTimeout(function() {
					try {
						frame.contentWindow.focus();
						frame.contentWindow.print();
					} catch (e) {
						if (window.console) {
							console.error('DHL label could not be printed:', e);
						}

						wc_shipment_dhl_label_items.show_print_error(
							dhl_label_data.print_error_browser,
						);
					}
				}, delay);
			});

			// The source is set before the frame is added to the page, so that
			// the only load event is the one of the label.
			$frame.appendTo('body');
		},

		// A label that is a picture, which is what DHL sends, is printed as
		// solid black shapes. A browser stretches a picture by a fraction to fit
		// the page and smooths it, and a thermal printer turns the smoothed
		// edges into ragged barcodes. Shapes are printed dot for dot.
		print_label_pdf: function(buffer) {
			return wc_shipment_dhl_label_items
				.get_pdf_label_image(buffer)
				.then(function(label) {
					if (!label) {
						throw new Error('The label is not a single picture');
					}

					return wc_shipment_dhl_label_items.print_label_shapes(label.image, label.page_size);
				})
				.catch(function() {
					wc_shipment_dhl_label_items.print_pdf_frame(buffer);
				});
		},

		print_label_png: function(buffer) {
			return wc_shipment_dhl_label_items
				.print_label_shapes(new Blob([buffer], { type: 'image/png' }), null)
				.catch(function() {
					wc_shipment_dhl_label_items.print_image_frame(buffer);
				});
		},

		// The page size is the width and height of the label in points (1/72
		// inch), for a label file that states its size.
		print_label_shapes: function(label_image, page_size) {
			return wc_shipment_dhl_label_items
				.get_image_data(label_image)
				.then(function(image_data) {
					var shapes = wc_shipment_dhl_label_items.get_label_shapes(image_data);
					var label_blob_url, $frame;

					// A web page is printed with the margins, headers and footers
					// of the browser's print settings, which can shrink the label.
					// A PDF file is not, so the shapes are printed as a PDF file
					// where the browser can show one. Firefox prints a PDF file as
					// a picture, so it gets the web page.
					if (page_size && false !== navigator.pdfViewerEnabled && !/firefox/i.test(navigator.userAgent)) {
						label_blob_url = URL.createObjectURL(
							wc_shipment_dhl_label_items.get_shapes_pdf(shapes, image_data.width, image_data.height, page_size),
						);
						$frame = wc_shipment_dhl_label_items.create_print_frame(label_blob_url);
						$frame.attr('src', label_blob_url);
					} else {
						$frame = wc_shipment_dhl_label_items.create_print_frame();
						$frame.attr(
							'srcdoc',
							wc_shipment_dhl_label_items.get_shapes_page(shapes, image_data.width, image_data.height),
						);
					}

					wc_shipment_dhl_label_items.print_frame($frame, 0);
				});
		},

		// A one page PDF file of the size of the label, filled with the shapes
		get_shapes_pdf: function(shapes, width, height, page_size) {
			// Place the dots of the picture, counted from the top left, on the
			// page, which is measured from the bottom left.
			var content =
				(page_size[0] / width).toFixed(8) + ' 0 0 ' + (-page_size[1] / height).toFixed(8) + ' 0 ' + page_size[1] + ' cm\n';
			var objects, offsets, pdf, xref, i;

			for (i = 0; i < shapes.length; i++) {
				content += shapes[i].join(' ') + ' re\n';
			}

			content += 'f';

			objects = [
				'<< /Type /Catalog /Pages 2 0 R >>',
				'<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
				'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' + page_size[0] + ' ' + page_size[1] + '] /Resources << >> /Contents 4 0 R >>',
				'<< /Length ' + content.length + ' >>\nstream\n' + content + '\nendstream',
			];
			offsets = [];
			pdf = '%PDF-1.4\n';

			for (i = 0; i < objects.length; i++) {
				offsets.push(pdf.length);
				pdf += i + 1 + ' 0 obj\n' + objects[i] + '\nendobj\n';
			}

			// The table of where every part of the file starts
			xref = pdf.length;
			pdf += 'xref\n0 ' + (objects.length + 1) + '\n0000000000 65535 f \n';

			for (i = 0; i < offsets.length; i++) {
				pdf += ('0000000000' + offsets[i]).slice(-10) + ' 00000 n \n';
			}

			pdf += 'trailer\n<< /Size ' + (objects.length + 1) + ' /Root 1 0 R >>\nstartxref\n' + xref + '\n%%EOF\n';

			return new Blob([pdf], { type: 'application/pdf' });
		},

		// A web page that shows nothing but the shapes
		get_shapes_page: function(shapes, width, height) {
			var path = '';
			var i;

			for (i = 0; i < shapes.length; i++) {
				path += 'M' + shapes[i][0] + ' ' + shapes[i][1] + 'h' + shapes[i][2] + 'v' + shapes[i][3] + 'h-' + shapes[i][2] + 'z';
			}

			// Fit the label on a single page of whatever paper size is selected.
			// A fixed position keeps it from spilling onto a second, blank label.
			return (
				'<!DOCTYPE html><html><head><style>' +
				'@page { margin: 0; }' +
				'html, body { margin: 0; padding: 0; }' +
				'svg { position: fixed; top: 0; left: 0; width: 100%; height: 100%; }' +
				'</style></head><body>' +
				'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' +
				width +
				' ' +
				height +
				'" preserveAspectRatio="xMidYMin meet" shape-rendering="crispEdges">' +
				'<path d="' +
				path +
				'"/></svg></body></html>'
			);
		},

		// Read the dots of a picture file
		get_image_data: function(label_image) {
			return new Promise(function(resolve, reject) {
				var label_blob_url = URL.createObjectURL(label_image);
				var image = new Image();

				image.onload = function() {
					URL.revokeObjectURL(label_blob_url);

					var canvas = document.createElement('canvas');
					var context = canvas.getContext('2d');
					var width = image.naturalWidth;
					var height = image.naturalHeight;

					// A picture this large is not a shipping label
					if (!context || !width || !height || width * height > 16000000) {
						reject(new Error('The label picture cannot be read'));
						return;
					}

					canvas.width = width;
					canvas.height = height;
					context.drawImage(image, 0, 0);

					try {
						resolve(context.getImageData(0, 0, width, height));
					} catch (e) {
						reject(e);
					}
				};

				image.onerror = function() {
					URL.revokeObjectURL(label_blob_url);
					reject(new Error('The label picture cannot be read'));
				};

				image.src = label_blob_url;
			});
		},

		// Describe the dark dots of a picture as a list of rectangles, each with
		// its left, top, width and height. Every run of dark dots in a row is
		// one rectangle, which carries on downwards for as long as the rows
		// below have the same run, so a barcode bar is a single rectangle.
		get_label_shapes: function(image_data) {
			var width = image_data.width;
			var height = image_data.height;
			var pixels = image_data.data;
			var shapes = [];
			var open_runs = {};
			var runs, run, run_start, is_dark, parts, offset, x, y;

			for (y = 0; y <= height; y++) {
				runs = {};
				run_start = -1;
				offset = y * width * 4;

				for (x = 0; y < height && x <= width; x++, offset += 4) {
					// Dark, and not see-through
					is_dark =
						x < width &&
						pixels[offset + 3] >= 128 &&
						pixels[offset] * 299 + pixels[offset + 1] * 587 + pixels[offset + 2] * 114 < 128000;

					if (is_dark) {
						if (run_start < 0) {
							run_start = x;
						}
					} else if (run_start >= 0) {
						run = run_start + ' ' + (x - run_start);
						runs[run] = open_runs.hasOwnProperty(run) ? open_runs[run] : y;
						delete open_runs[run];
						run_start = -1;
					}
				}

				// The runs that did not carry on in this row end above it
				for (run in open_runs) {
					if (open_runs.hasOwnProperty(run)) {
						parts = run.split(' ');
						shapes.push([
							parseInt(parts[0], 10),
							open_runs[run],
							parseInt(parts[1], 10),
							y - open_runs[run],
						]);
					}
				}

				open_runs = runs;
			}

			return shapes;
		},

		// Resolves with the picture and the page size of a PDF label when the
		// file holds nothing but one JPEG picture covering its only page, and
		// with null for any other PDF file, which is then printed as it is.
		get_pdf_label_image: function(buffer) {
			return new Promise(function(resolve) {
				var bytes = new Uint8Array(buffer);
				var pdf = '';
				var i, streams, image, content, boxes, page_box, rotations, content_bytes, read_content;

				// One character per byte, so that positions in the text are
				// positions in the file.
				for (i = 0; i < bytes.length; i += 8192) {
					pdf += String.fromCharCode.apply(null, bytes.subarray(i, i + 8192));
				}

				if (1 !== (pdf.match(/\/Type\s*\/Page(?![A-Za-z])/g) || []).length) {
					resolve(null);
					return;
				}

				// The picture, and the instructions that draw the page
				streams = wc_shipment_dhl_label_items.get_pdf_streams(pdf);
				if (!streams || 2 !== streams.length) {
					resolve(null);
					return;
				}

				for (i = 0; i < streams.length; i++) {
					if (/\/Subtype\s*\/Image(?![A-Za-z])/.test(streams[i].dictionary)) {
						image = streams[i];
					} else {
						content = streams[i];
					}
				}

				// Only a plain JPEG picture can be handed to the browser as it is
				if (
					!image ||
					!content ||
					!/\/Filter\s*(?:\/DCTDecode|\[\s*\/DCTDecode\s*\])/.test(image.dictionary) ||
					/\/(?:SMask|Mask|ImageMask|Decode)(?![A-Za-z])/.test(image.dictionary) ||
					/\/DecodeParms/.test(content.dictionary)
				) {
					resolve(null);
					return;
				}

				// The page has to have one size and no rotation
				boxes = pdf.match(/\/(?:MediaBox|CropBox)\s*\[[^\]]*\]/g) || [];
				for (i = 0; i < boxes.length; i++) {
					boxes[i] = boxes[i].replace(/^[^\[]*\[\s*|\s*\]$/g, '').replace(/\s+/g, ' ');

					if (boxes[i] !== boxes[0] || !/^(?:[-+]?(?:\d+\.?\d*|\.\d+) ){3}[-+]?(?:\d+\.?\d*|\.\d+)$/.test(boxes[i])) {
						resolve(null);
						return;
					}
				}

				rotations = pdf.match(/\/Rotate\s+-?\d+/g) || [];
				for (i = 0; i < rotations.length; i++) {
					if (0 !== parseInt(rotations[i].replace(/^\/Rotate\s+/, ''), 10) % 360) {
						resolve(null);
						return;
					}
				}

				if (!boxes.length) {
					resolve(null);
					return;
				}

				content_bytes = bytes.subarray(content.start, content.end);

				if (!/\/Filter/.test(content.dictionary)) {
					read_content = Promise.resolve(String.fromCharCode.apply(null, content_bytes));
				} else if (
					/\/Filter\s*(?:\/FlateDecode|\[\s*\/FlateDecode\s*\])/.test(content.dictionary) &&
					window.DecompressionStream &&
					window.Response &&
					Blob.prototype.stream
				) {
					read_content = new Response(
						new Blob([content_bytes]).stream().pipeThrough(new DecompressionStream('deflate')),
					).text();
				} else {
					resolve(null);
					return;
				}

				page_box = boxes[0].split(' ');

				resolve(
					read_content.then(function(page_content) {
						if (!wc_shipment_dhl_label_items.is_full_page_picture(page_content, page_box)) {
							return null;
						}

						return {
							image: new Blob([bytes.subarray(image.start, image.end)], { type: 'image/jpeg' }),
							page_size: [page_box[2] - page_box[0], page_box[3] - page_box[1]],
						};
					}),
				);
			});
		},

		// Find the data streams of a PDF file, each with its description
		get_pdf_streams: function(pdf) {
			var streams = [];
			var pattern = />>\s*stream\r?\n/g;
			var match, dictionary, length, start, end;

			while ((match = pattern.exec(pdf))) {
				dictionary = pdf.slice(pdf.lastIndexOf('obj', match.index), match.index);
				length = /\/Length\s+(\d+)(?:\s+(\d+)\s+R)?/.exec(dictionary);

				// The length can be kept in an object of its own
				if (length && length[2]) {
					length = new RegExp('(?:^|\\s)' + length[1] + '\\s+' + length[2] + '\\s+obj\\s*(\\d+)').exec(pdf);
				}

				if (!length) {
					return null;
				}

				start = match.index + match[0].length;
				end = start + parseInt(length[1], 10);

				if (!/^\s*endstream/.test(pdf.substr(end, 20))) {
					return null;
				}

				streams.push({ dictionary: dictionary, start: start, end: end });
				pattern.lastIndex = end;
			}

			return streams;
		},

		// Whether the drawing instructions of a PDF page do nothing more than
		// put one picture, the right way up, over the whole page. Anything else
		// on the page would be missing from a print made of the picture alone.
		is_full_page_picture: function(page_content, page_box) {
			var tokens = page_content.match(/\/[^\s\/\[\]()<>{}%]*|[-+]?(?:\d+\.?\d*|\.\d+)|[A-Za-z*'"]+|\S/g) || [];
			var matrix = [1, 0, 0, 1, 0, 0];
			var saved = [];
			var numbers = [];
			var picture = null;
			var left = parseFloat(page_box[0]);
			var bottom = parseFloat(page_box[1]);
			var width = parseFloat(page_box[2]) - left;
			var height = parseFloat(page_box[3]) - bottom;
			var slack = Math.max(width, height) * 0.002;
			var i, token, m;

			for (i = 0; i < tokens.length; i++) {
				token = tokens[i];

				if (/^[-+]?(?:\d+\.?\d*|\.\d+)$/.test(token)) {
					numbers.push(parseFloat(token));
					continue;
				}

				if ('/' === token.charAt(0)) {
					continue;
				}

				if ('q' === token) {
					saved.push(matrix);
				} else if ('Q' === token) {
					if (!saved.length) {
						return false;
					}

					matrix = saved.pop();
				} else if ('cm' === token) {
					if (6 !== numbers.length) {
						return false;
					}

					m = numbers;
					matrix = [
						m[0] * matrix[0] + m[1] * matrix[2],
						m[0] * matrix[1] + m[1] * matrix[3],
						m[2] * matrix[0] + m[3] * matrix[2],
						m[2] * matrix[1] + m[3] * matrix[3],
						m[4] * matrix[0] + m[5] * matrix[2] + matrix[4],
						m[4] * matrix[1] + m[5] * matrix[3] + matrix[5],
					];
				} else if ('Do' === token) {
					if (picture) {
						return false;
					}

					picture = matrix;
				} else if (/^(?:re|m|l|h|f|F|f\*|n)$/.test(token)) {
					// A background is fine, but nothing may cover the picture
					if (picture) {
						return false;
					}
				} else if (!/^(?:gs|g|G|rg|RG|k|K|cs|CS|sc|SC|scn|SCN|w|J|j|M|i|ri)$/.test(token)) {
					return false;
				}

				numbers = [];
			}

			return (
				null !== picture &&
				width > 0 &&
				height > 0 &&
				Math.abs(picture[1]) < slack &&
				Math.abs(picture[2]) < slack &&
				Math.abs(picture[0] - width) < slack &&
				Math.abs(picture[3] - height) < slack &&
				Math.abs(picture[4] - left) < slack &&
				Math.abs(picture[5] - bottom) < slack
			);
		},

		// Print a PDF label as it is, through the browser's PDF viewer
		print_pdf_frame: function(buffer) {
			// When the browser is set to download PDF files, it shows a
			// placeholder in the frame instead of the label and does not let
			// this page print it.
			if (false === navigator.pdfViewerEnabled) {
				wc_shipment_dhl_label_items.show_print_error(
					dhl_label_data.print_error_pdf_viewer,
				);
				return;
			}

			var label_blob_url = URL.createObjectURL(
				new Blob([buffer], { type: 'application/pdf' }),
			);
			var $frame = wc_shipment_dhl_label_items.create_print_frame(label_blob_url);

			// Firefox's PDF viewer needs a moment to render before it can print
			var delay = /firefox/i.test(navigator.userAgent) ? 1000 : 0;

			$frame.attr('src', label_blob_url);
			wc_shipment_dhl_label_items.print_frame($frame, delay);
		},

		// Print a label picture as it is
		print_image_frame: function(buffer) {
			var label_blob_url = URL.createObjectURL(
				new Blob([buffer], { type: 'image/png' }),
			);
			var $frame = wc_shipment_dhl_label_items.create_print_frame(label_blob_url);

			// Fit the image on a single page of whatever paper size is selected.
			// A fixed position keeps it from spilling onto a second, blank label.
			$frame.attr(
				'srcdoc',
				'<!DOCTYPE html><html><head><style>' +
					'@page { margin: 0; }' +
					'html, body { margin: 0; padding: 0; }' +
					'img { position: fixed; top: 0; left: 0; width: 100%; height: 100%;' +
					' object-fit: contain; object-position: center top; }' +
					'</style></head><body><img src="' +
					label_blob_url +
					'" alt=""></body></html>',
			);
			wc_shipment_dhl_label_items.print_frame($frame, 0);
		},
	};

	wc_shipment_dhl_label_items.init();
});
