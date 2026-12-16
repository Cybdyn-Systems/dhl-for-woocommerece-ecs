<?php

if (!defined('ABSPATH')) {
	exit; // Exit if accessed directly
}

/**
 * WooCommerce DHL Shipping Order.
 *
 * @package  PR_DHL_WC_Order
 * @category Shipping
 * @author   Shadi Manna
 */

if (!class_exists('PR_DHL_WC_Order_eCS_Asia')) :

	class PR_DHL_WC_Order_eCS_Asia extends PR_DHL_WC_Order
	{

		protected $carrier = 'DHL eCS Asia';

		/**
		 * The order data about a manifest that DHL has not confirmed: the shipment ID and when it was sent.
		 */
		const MANIFEST_REQUEST_META = '_pr_shipment_dhl_manifest_request';

		/**
		 * The most shipments that DHL accepts in one manifest.
		 */
		const MAX_MANIFEST_SHIPMENTS = 100;

		/**
		 * The page for booking pickups.
		 *
		 * @var PR_DHL_WC_Pickup
		 */
		protected $pickup;

		/**
		 * The endpoint for download close out labels.
		 *
		 * @since [*next-version*]
		 */
		const DHL_DOWNLOAD_CLOSE_OUT_ENDPOINT = 'dhl_download_close_out';

		public function init_hooks()
		{
			parent::init_hooks();

			// add 'Label Created' orders page column header
			add_filter('manage_edit-shop_order_columns', array($this, 'add_order_label_column_header'), 30);

			// add 'Label Created' orders page column content
			add_action('manage_shop_order_posts_custom_column', array($this, 'add_order_label_column_content'));

			// print DHL handover document
			add_action('admin_init', array($this, 'print_document_action'), 1);

			// add bulk order filter for printed / non-printed orders
			add_action('restrict_manage_posts', array($this, 'filter_orders_by_label_created'), 20);
			add_filter('request', array($this, 'filter_orders_by_label_created_query'));

			// The Close out label download endpoint
			add_action('init', array($this, 'add_download_close_out_endpoint'));
			add_action('parse_query', array($this, 'process_download_close_out'));

			// The export invoice download
			add_action('admin_post_pr_dhl_export_invoice', array($this, 'process_download_export_invoice'));

			// Order page metabox actions
			add_action('wp_ajax_wc_shipment_dhl_check_incoterm_tax_id', array($this, 'check_incoterm_tax_id_ajax'));
			add_action('wp_ajax_wc_shipment_dhl_check_order_country_show_tax_id', array($this, 'check_shipping_country_show_tax_id_ajax'));
			add_action('wp_ajax_wc_shipment_dhl_reprint_label', array($this, 'reprint_label_ajax'));
			add_action('wp_ajax_wc_shipment_dhl_edit_label', array($this, 'edit_label_ajax'));
			add_action('wp_ajax_wc_shipment_dhl_track', array($this, 'track_shipment_ajax'));
			add_action('wp_ajax_wc_shipment_dhl_discard_manifest', array($this, 'discard_manifest_ajax'));

			// Pickups
			add_action('admin_post_pr_dhl_pickup_file', array($this, 'process_download_pickup_file'));
			$this->pickup = new PR_DHL_WC_Pickup($this);
		}

		public function add_download_close_out_endpoint()
		{
			add_rewrite_endpoint(self::DHL_DOWNLOAD_CLOSE_OUT_ENDPOINT, EP_ROOT);
		}

		public function additional_meta_box_fields($order_id, $is_disabled, $dhl_label_items, $dhl_obj)
		{

			$order = wc_get_order($order_id);

			if ($this->is_crossborder_shipment($order_id)) {

				// Duties drop down
				$duties_opt = $dhl_obj->get_dhl_duties();
				woocommerce_wp_select(array(
					'id' => 'pr_dhl_duties',
					'label' => __('Incoterms:', 'dhl-for-woocommerce'),
					'description' => '',
					'value' => isset($dhl_label_items['pr_dhl_duties']) ? $dhl_label_items['pr_dhl_duties'] : $this->shipping_dhl_settings['dhl_duties_default'],
					'options' => $duties_opt,
					'custom_attributes' => array($is_disabled => $is_disabled)
				));
			}

			// Get saved package description, otherwise generate the text based on settings
			if (!empty($dhl_label_items['pr_dhl_description'])) {
				$selected_dhl_desc = $dhl_label_items['pr_dhl_description'];
			} else {
				$selected_dhl_desc = $this->get_package_description($order_id);
			}

			woocommerce_wp_textarea_input(array(
				'id' => 'pr_dhl_description',
				'label' => __('Customs Description (50 chars. max): ', 'dhl-for-woocommerce'),
				'placeholder' => '',
				'description' => '',
				'value' => $selected_dhl_desc,
				'custom_attributes' => array($is_disabled => $is_disabled, 'maxlength' => '50')
			));

			if ($this->is_shipping_domestic($order_id)) {

				if ($this->is_cod_payment_method($order_id)) {

					// Browsers don't send an unticked box. This sends "no" instead, so that it is not mistaken for a box
					// that was never shown.
					echo '<input type="hidden" name="pr_dhl_is_cod" value="no" ' . esc_attr($is_disabled) . ' />';

					woocommerce_wp_checkbox(array(
						'id' => 'pr_dhl_is_cod',
						'label' => __('COD Enabled:', 'dhl-for-woocommerce'),
						'placeholder' => '',
						'description' => '',
						// It is empty when the order was saved while this box was not shown
						'value' => !empty($dhl_label_items['pr_dhl_is_cod']) ? $dhl_label_items['pr_dhl_is_cod'] : 'yes',
						'custom_attributes' => array($is_disabled => $is_disabled)
					));
				}
			}

			woocommerce_wp_checkbox(array(
				'id' => 'pr_dhl_additional_insurance',
				'label' => __('Additional Insurance: ', 'dhl-for-woocommerce'),
				'placeholder' => '',
				'description' => '',
				'value' => isset($dhl_label_items['pr_dhl_additional_insurance']) ? $dhl_label_items['pr_dhl_additional_insurance'] : $this->shipping_dhl_settings['dhl_default_additional_insurance'],
				'custom_attributes' => array($is_disabled => $is_disabled)
			));

			woocommerce_wp_text_input(array(
				'id' => 'pr_dhl_insurance_value',
				'class' => 'wc_input_decimal',
				'label' => __('Insurance Value:', 'dhl-for-woocommerce'),
				'placeholder' => '',
				'description' => '',
				'value' => isset($dhl_label_items['pr_dhl_insurance_value']) ? $dhl_label_items['pr_dhl_insurance_value'] : $order->get_subtotal(),
				'custom_attributes' => array($is_disabled => $is_disabled)
			));

			if ($this->is_shipping_domestic($order_id)) {

				woocommerce_wp_checkbox(array(
					'id' => 'pr_dhl_obox_service',
					'label' => __('Open Box Service:', 'dhl-for-woocommerce'),
					'placeholder' => '',
					'description' => '',
					'value' => isset($dhl_label_items['pr_dhl_obox_service']) ? $dhl_label_items['pr_dhl_obox_service'] : $this->shipping_dhl_settings['dhl_default_obox_service'],
					'custom_attributes' => array($is_disabled => $is_disabled)
				));
			}

			if ($this->is_crossborder_shipment($order_id)) {


				// Tax ID type drop down
				$select_dhl_tax_id_types = array(
					'' => __(' ', 'dhl-for-woocommerce'),
					'none' => __('-- No Shipper Tax ID --', 'dhl-for-woocommerce')
				);
				$select_dhl_tax_id_types += $dhl_obj->get_dhl_tax_id_types();
				woocommerce_wp_select(array(
					'id' => 'pr_dhl_tax_id_type',
					'label' => __('Shipper Tax ID Type:', 'dhl-for-woocommerce'),
					'description' => '',
					'value' => isset($dhl_label_items['pr_dhl_tax_id_type']) ? $dhl_label_items['pr_dhl_tax_id_type'] : $this->shipping_dhl_settings['dhl_shipper_tax_id_type'],
					'options' => $select_dhl_tax_id_types,
					'custom_attributes' => array($is_disabled => $is_disabled)
				));

				woocommerce_wp_text_input(array(
					'id' => 'pr_dhl_tax_id',
					'class' => 'short',
					'label' => __('Shipper Tax ID:', 'dhl-for-woocommerce'),
					'placeholder' => '',
					'description' => '',
					'value' => isset($dhl_label_items['pr_dhl_tax_id']) ? $dhl_label_items['pr_dhl_tax_id'] : $this->shipping_dhl_settings['dhl_shipper_tax_id'],
					'custom_attributes' => array($is_disabled => $is_disabled)
				));

				if ($this->is_india_export($order_id)) {
					$this->india_meta_box_fields($order_id, $is_disabled, $dhl_label_items, $dhl_obj);
				}
			}
		}

		/**
		 * Shows the order fields that DHL only has for exports from India.
		 *
		 * @param int $order_id Order ID
		 * @param string $is_disabled "disabled" if the order has a label
		 * @param array $dhl_label_items The saved fields
		 * @param PR_DHL_API_eCS_Asia $dhl_obj The DHL object
		 */
		protected function india_meta_box_fields($order_id, $is_disabled, $dhl_label_items, $dhl_obj)
		{
			$info = $this->get_india_order_info($order_id, $dhl_label_items);

			woocommerce_wp_select(array(
				'id' => 'pr_dhl_export_reason',
				'label' => __('Reason of Export:', 'dhl-for-woocommerce'),
				'description' => '',
				'value' => $info['export_reason'],
				'options' => $dhl_obj->get_dhl_export_reasons(),
				'custom_attributes' => array($is_disabled => $is_disabled)
			));

			woocommerce_wp_text_input(array(
				'id' => 'pr_dhl_invoice_number',
				'label' => __('Invoice Number (sent with the reason of export):', 'dhl-for-woocommerce'),
				'placeholder' => '',
				'description' => '',
				'value' => $info['invoice_number'],
				'custom_attributes' => array($is_disabled => $is_disabled, 'maxlength' => '20')
			));

			woocommerce_wp_text_input(array(
				'id' => 'pr_dhl_invoice_date',
				'type' => 'date',
				'label' => __('Invoice Date:', 'dhl-for-woocommerce'),
				'placeholder' => '',
				'description' => '',
				'value' => $info['invoice_date'],
				'custom_attributes' => array($is_disabled => $is_disabled)
			));

			// Subscription renewals get a copy of the saved fields, but they need an invoice of their own
			woocommerce_wp_hidden_input(array(
				'id' => 'pr_dhl_invoice_order_id',
				'value' => $order_id
			));
		}

		/**
		 * Checks whether an order is sent from India to another country.
		 *
		 * @param int $order_id Order ID
		 *
		 * @return bool
		 */
		protected function is_india_export($order_id)
		{
			return PR_DHL()->get_base_country() === 'IN' && $this->is_crossborder_shipment($order_id);
		}

		/**
		 * Retrieves the order fields for exports from India, with the defaults for the fields that are empty.
		 *
		 * @param int $order_id Order ID
		 * @param array $dhl_label_items The saved fields
		 *
		 * @return array
		 */
		protected function get_india_order_info($order_id, $dhl_label_items)
		{
			$order = wc_get_order($order_id);
			$created = $order->get_date_created();

			$info = array(
				'export_reason' => $this->shipping_dhl_settings['dhl_india_export_reason'] ?? '',
				'invoice_number' => (string)$order->get_order_number(),
				'invoice_date' => is_object($created) ? $created->date('Y-m-d') : '',
			);

			if ($info['export_reason'] === '') {
				$info['export_reason'] = 'none';
			}

			$is_own_invoice = ($dhl_label_items['pr_dhl_invoice_order_id'] ?? '') == $order_id;

			foreach (array_keys($info) as $key) {
				$saved = $dhl_label_items['pr_dhl_' . $key] ?? '';

				if ($saved !== '' && ($key === 'export_reason' || $is_own_invoice)) {
					$info[$key] = $saved;
				}
			}

			return $info;
		}

		function check_incoterm_tax_id_ajax()
		{

			$order_id = wc_clean($_POST['order_id']);
			$incoterm = wc_clean($_POST['incoterm']);
			$tax_id_type = wc_clean($_POST['tax_id_type'] ?? '');

			if (
				$incoterm == 'DDU' &&
				($this->is_crossborder_shipment_europe($order_id) || $this->is_crossborder_shipment_great_britain($order_id))
			) {
				// The PAN of a shop in India does not depend on who pays the duties, so it can always be selected there
				$is_india = PR_DHL()->get_base_country() === 'IN';

				wp_send_json(array('hide_tax_id' => !$is_india || $tax_id_type !== '5', 'hide_tax_type' => !$is_india));
			} else {
				wp_send_json(array('hide_tax_id' => false, 'hide_tax_type' => false));
			}

			wp_die();
		}

		function check_shipping_country_show_tax_id_ajax()
		{

			$order_id = wc_clean($_POST['order_id']);
			$tax_id_type = wc_clean($_POST['tax_id_type']);

			//If IOSS
			if ($tax_id_type == '3') {
				if (!$this->is_crossborder_shipment_europe($order_id)) {
					wp_send_json(array('hide_tax_id' => true));
				}
			} elseif ($tax_id_type == '1') { // If VAT/GST
				if (!$this->is_crossborder_shipment_europe($order_id) && !$this->is_crossborder_shipment_great_britain($order_id)) {
					wp_send_json(array('hide_tax_id' => true));
				}
			} elseif ($tax_id_type == '2') { // IF EORI
				if (!$this->is_crossborder_shipment_great_britain($order_id)) {
					wp_send_json(array('hide_tax_id' => true));
				}
			}

			wp_send_json(array('hide_tax_id' => false));
			wp_die();
		}


		protected function is_crossborder_shipment_europe($order_id)
		{
			$order = wc_get_order($order_id);
			$shipping_address = $order->get_address('shipping');
			$shipping_country = $shipping_address['country'];

			if (in_array($shipping_country, PR_DHL()->get_eu_iso2())) {
				return true;
			} else {
				return false;
			}
		}

		protected function is_crossborder_shipment_great_britain($order_id)
		{
			$order = wc_get_order($order_id);
			$shipping_address = $order->get_address('shipping');
			$shipping_country = $shipping_address['country'];

			if ($shipping_country == 'GB') {
				return true;
			} else {
				return false;
			}
		}


		/**
		 * Order Tracking Save
		 *
		 * Function for saving tracking items
		 */
		public function get_additional_meta_ids()
		{

			return array('pr_dhl_duties', 'pr_dhl_description', 'pr_dhl_is_cod', 'pr_dhl_additional_insurance', 'pr_dhl_insurance_value', 'pr_dhl_obox_service', 'pr_dhl_tax_id_type', 'pr_dhl_tax_id', 'pr_dhl_export_reason', 'pr_dhl_invoice_number', 'pr_dhl_invoice_date', 'pr_dhl_invoice_order_id');
		}

		protected function get_tracking_url()
		{
			$dhl_obj = PR_DHL()->get_dhl_factory();
			$is_sandbox = $dhl_obj->get_setting('dhl_sandbox');
			$is_sandbox = filter_var($is_sandbox, FILTER_VALIDATE_BOOLEAN);

			return ($is_sandbox) ? PR_DHL_ECS_ASIA_SANDBOX_TRACKING_URL : PR_DHL_ECS_ASIA_TRACKING_URL;
		}

		protected function get_package_description($order_id)
		{
			// $this->shipping_dhl_settings = PR_DHL()->get_shipping_dhl_settings();
			$dhl_desc_default = $this->shipping_dhl_settings['dhl_desc_default'];
			$order = wc_get_order($order_id);
			$ordered_items = $order->get_items();

			$desc_array = array();
			foreach ($ordered_items as $key => $item) {
				$product_id = $item['product_id'];
				$product = wc_get_product($product_id);

				// If product does not exist, i.e. deleted go to next one
				if (empty($product)) {
					continue;
				}

				switch ($dhl_desc_default) {
					case 'product_cat':
						$product_terms = get_the_terms($product_id, 'product_cat');
						if ($product_terms) {
							foreach ($product_terms as $key => $product_term) {
								array_push($desc_array, $product_term->name);
							}
						}
						break;
					case 'product_tag':
						$product_terms = get_the_terms($product_id, 'product_tag');
						if ($product_terms) {
							foreach ($product_terms as $key => $product_term) {
								array_push($desc_array, $product_term->name);
							}
						}
						break;
					case 'product_name':
						array_push($desc_array, $product->get_title());
						break;
					case 'product_export':
						$export_desc = get_post_meta($product_id, '_dhl_export_description', true);
						array_push($desc_array, $export_desc);
						break;
				}
			}

			// Make sure there are no duplicate taxonomies
			$desc_array = array_unique($desc_array);
			$desc_text = implode(', ', $desc_array);
			$desc_text = mb_substr($desc_text, 0, 50, 'UTF-8');

			return $desc_text;
		}

		protected function get_label_args_settings($order_id, $dhl_label_items)
		{
			// $this->shipping_dhl_settings = PR_DHL()->get_shipping_dhl_settings();
			$order = wc_get_order($order_id);

			// Get DHL pickup and distribution center
			$args['dhl_settings']['dhl_api_key'] = $this->shipping_dhl_settings['dhl_api_key'];
			$args['dhl_settings']['dhl_api_secret'] = $this->shipping_dhl_settings['dhl_api_secret'];
			$args['dhl_settings']['pickup_id'] = $this->shipping_dhl_settings['dhl_pickup_id'];
			$args['dhl_settings']['soldto_id'] = $this->shipping_dhl_settings['dhl_soldto_id'];
			//		$args['dhl_settings']['handover'] = $this->get_label_handover_num();
			$args['dhl_settings']['label_format'] = $this->shipping_dhl_settings['dhl_label_format'];
			$args['dhl_settings']['label_layout'] = $this->shipping_dhl_settings['dhl_label_layout'];

			// Get DHL Pickup Address.
			// WooCommerce saves "&" in settings as "&amp;"
			$args['dhl_settings']['dhl_contact_name'] = wp_specialchars_decode($this->shipping_dhl_settings['dhl_contact_name'] ?? '', ENT_NOQUOTES);
			$args['dhl_settings']['dhl_company'] = wp_specialchars_decode($this->shipping_dhl_settings['dhl_shipper_company'] ?? '', ENT_NOQUOTES);
			$args['dhl_settings']['dhl_address_1'] = wp_specialchars_decode($this->shipping_dhl_settings['dhl_shipper_address_1'] ?? '', ENT_NOQUOTES);
			$args['dhl_settings']['dhl_address_2'] = wp_specialchars_decode($this->shipping_dhl_settings['dhl_shipper_address_2'] ?? '', ENT_NOQUOTES);
			$args['dhl_settings']['dhl_city'] = wp_specialchars_decode($this->shipping_dhl_settings['dhl_shipper_address_city'] ?? '', ENT_NOQUOTES);
			$args['dhl_settings']['dhl_state'] = wp_specialchars_decode($this->shipping_dhl_settings['dhl_shipper_address_state'] ?? '', ENT_NOQUOTES);
			$args['dhl_settings']['dhl_district'] = wp_specialchars_decode($this->shipping_dhl_settings['dhl_shipper_address_district'] ?? '', ENT_NOQUOTES);
			$args['dhl_settings']['dhl_country'] = $this->shipping_dhl_settings['dhl_shipper_address_country'];
			$args['dhl_settings']['dhl_postcode'] = $this->shipping_dhl_settings['dhl_shipper_address_postcode'];
			$args['dhl_settings']['dhl_phone'] = $this->shipping_dhl_settings['dhl_phone'];
			$args['dhl_settings']['dhl_email'] = $this->shipping_dhl_settings['dhl_email'];

			if ($this->is_india_export($order_id)) {

				foreach (array('gstin', 'iec', 'bank_ad_code', 'bank_account', 'bank_ifsc', 'igst_status', 'igst_rate', 'reverse_charge', 'terms_of_invoice', 'ewaybill') as $key) {
					$args['dhl_settings']['india'][$key] = wp_specialchars_decode($this->shipping_dhl_settings['dhl_india_' . $key] ?? '', ENT_NOQUOTES);
				}

				$args['order_details']['india'] = $this->get_india_order_info($order_id, $dhl_label_items);
			}

			// Get package prefix
			$args['order_details']['prefix'] = $this->shipping_dhl_settings['dhl_prefix'];

			// Get package prefix
			if (!empty($dhl_label_items['pr_dhl_description'])) {
				$args['order_details']['description'] = $dhl_label_items['pr_dhl_description'];
			} else {
				// If description is empty and it is an international shipment throw an error
				if ($this->is_crossborder_shipment($order_id)) {
					throw new Exception(__('The package description cannot be empty!', 'dhl-for-woocommerce'));
				}
			}

			if (isset($this->shipping_dhl_settings['dhl_order_note']) && $this->shipping_dhl_settings['dhl_order_note'] == 'yes') {

				if (defined('WOOCOMMERCE_VERSION') && version_compare(WOOCOMMERCE_VERSION, '3.0', '>=')) {
					$args['order_details']['order_note'] = $order->get_customer_note();
				} else {
					$args['order_details']['order_note'] = $order->customer_note;
				}
			}

			if (!empty($dhl_label_items['pr_dhl_duties'])) {
				$args['order_details']['duties'] = $dhl_label_items['pr_dhl_duties'];
			}

			// Cash on delivery is only offered for domestic orders
			if (!empty($dhl_label_items['pr_dhl_is_cod']) && $this->is_shipping_domestic($order_id)) {
				$args['order_details']['is_cod'] = $dhl_label_items['pr_dhl_is_cod'];
			}

			if (!empty($dhl_label_items['pr_dhl_additional_insurance'])) {
				$args['order_details']['additional_insurance'] = $dhl_label_items['pr_dhl_additional_insurance'];
			}

			if (!empty($dhl_label_items['pr_dhl_insurance_value'])) {
				$args['order_details']['insurance_value'] = $dhl_label_items['pr_dhl_insurance_value'];
			}

			if (!empty($dhl_label_items['pr_dhl_obox_service'])) {
				$args['order_details']['obox_service'] = $dhl_label_items['pr_dhl_obox_service'];
			}

			if (!empty($dhl_label_items['pr_dhl_tax_id'])) {
				$args['dhl_settings']['dh_tax_id'] = $dhl_label_items['pr_dhl_tax_id'];
			}

			if (!empty($dhl_label_items['pr_dhl_tax_id_type'])) {
				$args['dhl_settings']['dh_tax_id_type'] = $dhl_label_items['pr_dhl_tax_id_type'];

				// Override tax type and id sent in args, determine if we should send tax ID based on type and country
				if ($dhl_label_items['pr_dhl_tax_id_type'] == '3') { //If IOSS
					if (!$this->is_crossborder_shipment_europe($order_id)) {
						$args['dhl_settings']['dh_tax_id'] = '';
						$args['dhl_settings']['dh_tax_id_type'] = 'none';
					}
				} elseif ($dhl_label_items['pr_dhl_tax_id_type'] == '1') { // If VAT/GST
					if (!$this->is_crossborder_shipment_europe($order_id) && !$this->is_crossborder_shipment_great_britain($order_id)) {
						$args['dhl_settings']['dh_tax_id'] = '';
						$args['dhl_settings']['dh_tax_id_type'] = 'none';
					}
				} elseif ($dhl_label_items['pr_dhl_tax_id_type'] == '2') { // IF EORI
					if (!$this->is_crossborder_shipment_great_britain($order_id)) {
						$args['dhl_settings']['dh_tax_id'] = '';
						$args['dhl_settings']['dh_tax_id_type'] = 'none';
					}
				}
			}

			return $args;
		}

		// Pass args by reference to modify DG if needed
		protected function get_label_item_args($product_id, &$args)
		{

			$new_item = array();
			$dangerous_goods = get_post_meta($product_id, '_dhl_dangerous_goods', true);

			if (!empty($dangerous_goods)) {

				$new_item['dangerous_goods'] = $dangerous_goods;

				// "00" means no batteries, so it must never replace the code of a product that does have them
				if (empty($args['order_details']['dangerous_goods']) || $args['order_details']['dangerous_goods'] === '00') {
					$args['order_details']['dangerous_goods'] = $dangerous_goods;
				} elseif ($dangerous_goods !== '00') {
					// if more than one item id DG, make sure to take the minimum value
					$args['order_details']['dangerous_goods'] = min($args['order_details']['dangerous_goods'], $dangerous_goods);
				}
			}

			$new_item['item_export'] = get_post_meta($product_id, '_dhl_export_description', true);

			foreach (array('name', 'address_1', 'address_2', 'city', 'state', 'postcode', 'phone', 'email') as $key) {
				$new_item['manufacturer'][$key] = get_post_meta($product_id, '_dhl_manufacturer_' . $key, true);
			}

			if (PR_DHL()->get_base_country() === 'IN') {
				foreach (array('igst_rate', 'cess_rate', 'under_3c', 'meis') as $key) {
					$new_item[$key] = get_post_meta($product_id, '_dhl_' . $key, true);
				}
			}

			return $new_item;
		}

		protected function save_default_dhl_label_items($order_id)
		{

			$order = wc_get_order($order_id);

			parent::save_default_dhl_label_items($order_id);

			$dhl_label_items = $this->get_dhl_label_items($order_id);

			if (empty($dhl_label_items['pr_dhl_description'])) {
				$dhl_label_items['pr_dhl_description'] = $this->get_package_description($order_id);
			}

			if (empty($dhl_label_items['pr_dhl_duties'])) {
				$dhl_label_items['pr_dhl_duties'] = $this->shipping_dhl_settings['dhl_duties_default'];
			}

			// Without cash on delivery this stays empty, because "no" means that the box was unticked
			if (empty($dhl_label_items['pr_dhl_is_cod']) && $this->is_cod_payment_method($order_id)) {
				$dhl_label_items['pr_dhl_is_cod'] = 'yes';
			}

			$settings_default_ids = array(
				'pr_dhl_additional_insurance',
				'pr_dhl_obox_service'
			);

			foreach ($settings_default_ids as $default_id) {
				$id_name = str_replace('pr_dhl_', '', $default_id);

				if (!isset($dhl_label_items[$default_id])) {
					$dhl_label_items[$default_id] = $this->shipping_dhl_settings['dhl_default_' . $id_name] ?? '';
				}
			}

			if (empty($dhl_label_items['pr_dhl_insurance_value'])) {
				$dhl_label_items['pr_dhl_insurance_value'] = $order->get_subtotal();
			}

			if (empty($dhl_label_items['pr_dhl_tax_id_type'])) {
				$dhl_label_items['pr_dhl_tax_id_type'] = $this->shipping_dhl_settings['dhl_shipper_tax_id_type'];
			}

			if (empty($dhl_label_items['pr_dhl_tax_id'])) {
				$dhl_label_items['pr_dhl_tax_id'] = $this->shipping_dhl_settings['dhl_shipper_tax_id'];
			}

			$this->save_dhl_label_items($order_id, $dhl_label_items);
		}

		// Used by label API to pass handover number
		protected function get_label_handover_num()
		{
			// If handover exists, use it...
			$handover_num = get_option('woocommerce_pr_dhl_handover');

			// ... otherwise generate a new one
			if (empty($handover_num)) {
				$handover_num = $this->generate_handover();
				add_option('woocommerce_pr_dhl_handover', $handover_num);
			}

			return $handover_num;
		}

		// Used by Handover note creation
		protected function get_handover_num()
		{
			// If handover exists, use it...
			$handover_num = get_option('woocommerce_pr_dhl_handover');

			// If don't exist create a new one (but don't save it for future use)
			if (empty($handover_num)) {
				$handover_num = $this->generate_handover();
			} else {
				// ...and delete it
				delete_option('woocommerce_pr_dhl_handover');
			}

			return $handover_num;
		}


		protected function generate_handover()
		{
			return '8' . mt_rand(1000000000, 9999999999);
		}

		/*
	*
	* HANDOVER CODE
	*
	*/

		public function add_order_label_column_header($columns)
		{

			$new_columns = array();

			foreach ($columns as $column_name => $column_info) {
				$new_columns[$column_name] = $column_info;

				if ('order_total' === $column_name) {
					$new_columns['dhl_label_created'] = __('DHL Label Created', 'dhl-for-woocommerce');
					$new_columns['dhl_tracking_number'] = __('DHL Tracking Number', 'dhl-for-woocommerce');
					$new_columns['dhl_handover_note'] = __('DHL Handover Created', 'dhl-for-woocommerce');
				}
			}

			return $new_columns;
		}

		public function add_order_label_column_content($column)
		{
			global $post;

			$order_id = $post->ID;

			if ($order_id) {
				if ('dhl_label_created' === $column) {
					echo $this->get_print_status($order_id);
				}

				if ('dhl_tracking_number' === $column) {
					$tracking_link = $this->get_tracking_link($order_id);
					echo empty($tracking_link) ? '<strong>&ndash;</strong>' : $tracking_link;
				}

				if ('dhl_handover_note' === $column) {
					echo $this->get_hangover_status($order_id);
				}
			}
		}

		protected function get_download_label_url($order_id)
		{

			if (empty($order_id)) {
				return '';
			}

			$label_tracking_info = $this->get_dhl_label_tracking($order_id);
			// Check whether the label has already been created or not
			if (empty($label_tracking_info)) {
				return '';
			}

			// The shop printed this label itself
			if (!empty($label_tracking_info['manifested'])) {
				return '';
			}

			// If no 'label_path' isset but a 'label_url' is set them return it...
			// ... this indicates an old download style label!
			if (isset($label_tracking_info['label_url'])) {
				return esc_url_raw($label_tracking_info['label_url']);
			}

			// Override URL with our solution's download label endpoint:
			return $this->generate_download_url('/' . self::DHL_DOWNLOAD_ENDPOINT . '/' . $order_id);
		}

		private function get_print_status($order_id)
		{
			$label_tracking_info = $this->get_dhl_label_tracking($order_id);

			if (empty($label_tracking_info)) {
				return '<strong>&ndash;</strong>';
			} else {
				return '&#10004';
			}
		}

		private function get_hangover_status($order_id)
		{
			$handover = get_post_meta($order_id, '_pr_shipment_dhl_handover_note', true);

			if (empty($handover)) {
				return '<strong>&ndash;</strong>';
			} else {
				return '&#10004';
			}
		}

		public function get_bulk_actions()
		{

			$shop_manager_actions = array(
				'pr_dhl_create_labels' => __('DHL Create Labels', 'dhl-for-woocommerce'),
				// 'pr_dhl_closeout_all'      => __( 'DHL Close Out All', 'dhl-for-woocommerce' ),
				'pr_dhl_closeout_selected' => __('DHL Close Out Selected', 'dhl-for-woocommerce')
			);

			if (!empty(PR_DHL_WC_Pickup::get_types())) {
				$shop_manager_actions['pr_dhl_request_pickup'] = __('DHL Request Pickup', 'dhl-for-woocommerce');
			}

			if (isset($this->shipping_dhl_settings['dhl_use_manifest']) && $this->shipping_dhl_settings['dhl_use_manifest'] === 'yes') {
				$shop_manager_actions['pr_dhl_send_manifest'] = __('DHL Send Manifest', 'dhl-for-woocommerce');
			}

			return $shop_manager_actions;
		}

		public function validate_bulk_actions($action, $order_ids)
		{

			$orders_count = count($order_ids);

			if ('pr_dhl_create_labels' === $action) {

				if ($orders_count < 1) {

					return __('No orders selected for the DHL bulk action, please select orders before performing the DHL action.', 'dhl-for-woocommerce');
				}
			} elseif ('pr_dhl_closeout_selected' === $action) {

				if ($orders_count < 1) {

					return __('No orders selected for the DHL bulk action, please select orders before performing the DHL action.', 'dhl-for-woocommerce');
				} else {

					// Ensure the selected orders have a label created, otherwise don't create handover
					foreach ($order_ids as $order_id) {
						$label_tracking_info = $this->get_dhl_label_tracking($order_id);
						if (empty($label_tracking_info)) {
							return __('One or more orders do not have a DHL label created, please ensure all DHL labels are created for each order before creating a handoff document.', 'dhl-for-woocommerce');
						}

						// A manifest closes out the shipments too
						if (!empty($label_tracking_info['manifested'])) {
							return __('One or more orders were already handed over to DHL with a manifest.', 'dhl-for-woocommerce');
						}
					}
				}
			} elseif ('pr_dhl_request_pickup' === $action) {

				if ($orders_count < 1) {
					return __('No orders selected for the DHL bulk action, please select orders before performing the DHL action.', 'dhl-for-woocommerce');
				}

				return $this->pickup->validate_orders($order_ids);

			} elseif ('pr_dhl_send_manifest' === $action) {
				return $this->validate_manifest_orders($order_ids);
			}

			return '';
		}

		/**
		 * Checks whether a selection of orders can be sent to DHL in one manifest.
		 *
		 * @param int[] $order_ids The order IDs.
		 *
		 * @return string The error, empty if there is none.
		 */
		protected function validate_manifest_orders($order_ids)
		{
			$orders_count = count($order_ids);

			if ($orders_count < 1) {
				return __('No orders selected for the DHL bulk action, please select orders before performing the DHL action.', 'dhl-for-woocommerce');
			}

			if ($orders_count > self::MAX_MANIFEST_SHIPMENTS) {
				return sprintf(__('DHL accepts at most %d orders in one manifest. Please select fewer orders.', 'dhl-for-woocommerce'), self::MAX_MANIFEST_SHIPMENTS);
			}

			$crossborder_count = 0;

			foreach ($order_ids as $order_id) {

				if (!empty($this->get_dhl_label_tracking($order_id))) {
					return __('One or more orders already have a DHL shipment. Only send a manifest for orders without one.', 'dhl-for-woocommerce');
				}

				if ($this->is_crossborder_shipment($order_id)) {
					++$crossborder_count;
				}
			}

			if ($crossborder_count > 0 && $crossborder_count < $orders_count) {
				return __('Please send the manifest for domestic and international orders separately.', 'dhl-for-woocommerce');
			}

			return '';
		}

		/**
		 * Sends the details of shipments to DHL that the shop prints the labels for itself.
		 *
		 * @param int[] $order_ids The order IDs.
		 *
		 * @return array The messages to show.
		 */
		protected function process_manifest($order_ids)
		{
			$array_messages = array();
			$item_infos = array();
			$shipment_ids = array();
			$unconfirmed = array();
			$earlier_ids = array();
			$shop_address = array();
			$dhl_obj = PR_DHL()->get_dhl_factory();

			foreach ($order_ids as $order_id) {
				try {
					$request = get_post_meta($order_id, self::MANIFEST_REQUEST_META, true);

					if (!empty($request['busy_since']) && time() - $request['busy_since'] < 90) {
						throw new Exception(__('A manifest is being sent for this order right now. Please wait a moment.', 'dhl-for-woocommerce'));
					}

					$this->save_default_dhl_label_items($order_id);
					$args = $this->get_bulk_settings_override($this->get_label_args($order_id));

					// Allow third parties to modify the args to the DHL APIs
					$args = apply_filters('pr_shipping_dhl_label_args', $args, $order_id);
					$item_info = $dhl_obj->get_manifest_item($args);

					if (!empty($request['shipment_id'])) {
						// DHL may know this ID already, so a new one could create the shipment twice
						$shipment_id = $request['shipment_id'];
						$unconfirmed[$order_id] = true;
					} else {
						// Allow third parties to use the ID that is on the label they print
						$shipment_id = (string)apply_filters('pr_shipping_dhl_manifest_shipment_id', $dhl_obj->get_new_shipment_id($item_info), $order_id);
					}

					if ($shipment_id === '' || isset($item_infos[$shipment_id])) {
						throw new Exception(__('The shipment ID is empty or the same as that of another order.', 'dhl-for-woocommerce'));
					}

					// The same for all orders, but nothing can be sent without it
					$shop_address = $item_info->get_shop_address($args['dhl_settings']);

					$item_infos[$shipment_id] = $item_info;
					$shipment_ids[$order_id] = $shipment_id;
				} catch (Exception $e) {
					$array_messages[] = array(
						'message' => sprintf(__('Order #%1$s: %2$s', 'dhl-for-woocommerce'), wc_get_order($order_id)->get_order_number(), $e->getMessage()),
						'type' => 'error',
					);
				}
			}

			// DHL accepts all shipments of a manifest or none of them
			if (!empty($array_messages)) {
				$array_messages[] = array(
					'message' => __('The manifest was not sent. Please correct the errors above, or leave those orders out.', 'dhl-for-woocommerce'),
					'type' => 'error',
				);

				return $array_messages;
			}

			// Save the IDs before sending them. If the answer gets lost, then DHL may still have the shipments.
			foreach ($shipment_ids as $order_id => $shipment_id) {
				update_post_meta($order_id, self::MANIFEST_REQUEST_META, array('shipment_id' => $shipment_id, 'busy_since' => time()));
			}

			// No label can be created for these orders anymore, but that can have happened since the checks above
			foreach ($shipment_ids as $order_id => $shipment_id) {
				try {
					wp_cache_delete($order_id, 'post_meta');

					if (!empty($this->get_dhl_label_tracking($order_id))) {
						throw new Exception(__('This order already has a DHL label. Please reload the page.', 'dhl-for-woocommerce'));
					}

					// A label request that got no answer can have left a shipment at DHL
					$earlier_ids[$order_id] = $dhl_obj->delete_earlier_shipments($order_id);
				} catch (Exception $e) {

					foreach ($shipment_ids as $id => $sent_id) {
						$this->close_manifest_request($id, $sent_id, !isset($unconfirmed[$id]));
					}

					return array(
						array(
							'message' => sprintf(__('Order #%1$s: %2$s', 'dhl-for-woocommerce'), wc_get_order($order_id)->get_order_number(), $e->getMessage()),
							'type' => 'error',
						),
						array(
							'message' => __('The manifest was not sent. Please correct the errors above, or leave those orders out.', 'dhl-for-woocommerce'),
							'type' => 'error',
						),
					);
				}
			}

			// Deleting shipments can have taken a while
			foreach ($shipment_ids as $order_id => $shipment_id) {
				update_post_meta($order_id, self::MANIFEST_REQUEST_META, array('shipment_id' => $shipment_id, 'busy_since' => time()));
			}

			try {
				$manifest = $dhl_obj->send_manifest($item_infos, $shop_address);
			} catch (Exception $e) {

				$is_refused = $e->getCode() === PR\DHL\REST_API\DHL_eCS_Asia\Client::ERROR_REFUSED;

				foreach ($shipment_ids as $order_id => $shipment_id) {
					$this->close_manifest_request($order_id, $shipment_id, $is_refused && !isset($unconfirmed[$order_id]));
				}

				$array_messages[] = array('message' => $e->getMessage(), 'type' => 'error');

				if (!$is_refused || !empty($unconfirmed)) {
					$array_messages[] = $this->get_open_manifest_message($is_refused ? array_intersect_key($shipment_ids, $unconfirmed) : $shipment_ids);
				}

				return $array_messages;
			}

			$handover_id = isset($manifest['handover_id']) ? (string)$manifest['handover_id'] : '';
			$sent_count = 0;
			$open_ids = array();

			foreach ($shipment_ids as $order_id => $shipment_id) {

				$order = wc_get_order($order_id);

				if (isset($manifest['failed'][$shipment_id])) {

					if (isset($unconfirmed[$order_id]) || isset($manifest['unconfirmed'][$shipment_id])) {
						$open_ids[] = $shipment_id;
						$this->close_manifest_request($order_id, $shipment_id, false);
					} else {
						$this->close_manifest_request($order_id, $shipment_id, true);
					}

					$array_messages[] = array(
						'message' => sprintf(
							__('Order #%1$s: %2$s', 'dhl-for-woocommerce'),
							$order->get_order_number(),
							esc_html($manifest['failed'][$shipment_id])
						),
						'type' => 'error',
					);
					continue;
				}

				$this->save_dhl_label_tracking($order_id, array(
					'label_path' => '',
					'shipment_id' => $shipment_id,
					'tracking_number' => $shipment_id,
					'tracking_status' => '',
					'manifested' => true,
					'closed_out' => true,
					'handover_id' => $handover_id,
				));
				delete_post_meta($order_id, self::MANIFEST_REQUEST_META);

				if (isset($manifest['file_info'])) {
					update_post_meta($order_id, '_pr_shipment_dhl_handover_note', 1);
				}

				if (isset($manifest['routing'][$shipment_id])) {
					$order->add_order_note(sprintf(
						__('DHL routing codes for the label (depot / primary sort / secondary sort): %s', 'dhl-for-woocommerce'),
						esc_html($manifest['routing'][$shipment_id])
					));
				}

				$dhl_obj->add_earlier_shipments_note($order_id, $earlier_ids[$order_id]);
				$order->add_order_note($this->get_tracking_note($order_id), empty($this->get_tracking_note_type()) ? 0 : 1, true);
				++$sent_count;

				do_action('pr_shipping_dhl_manifest_sent', $order_id);
			}

			if (!empty($open_ids)) {
				$array_messages[] = $this->get_open_manifest_message($open_ids);
			}

			foreach ($manifest['warnings'] as $warning) {
				$array_messages[] = array(
					'message' => sprintf(__('DHL gave a warning: %s', 'dhl-for-woocommerce'), esc_html($warning)),
					'type' => 'warning',
				);
			}

			if ($sent_count > 0) {

				$message = sprintf(__('DHL has accepted the manifest for %1$d order(s). Handover ID: %2$s', 'dhl-for-woocommerce'), $sent_count, esc_html($handover_id));

				if (isset($manifest['file_info'])) {
					$message .= sprintf(
						' - <a href="%1$s" target="_blank">%2$s</a>',
						esc_url($this->generate_download_url('/' . self::DHL_DOWNLOAD_CLOSE_OUT_ENDPOINT . '/' . $handover_id)),
						esc_html__('Download Handover Note', 'dhl-for-woocommerce')
					);
				}

				$array_messages[] = array('message' => $message, 'type' => 'success');
			}

			return $array_messages;
		}

		/**
		 * Builds the warning about shipments that DHL may have, although it did not confirm them.
		 *
		 * @param string[] $shipment_ids The shipment IDs.
		 *
		 * @return array The message to show.
		 */
		protected function get_open_manifest_message($shipment_ids)
		{
			return array(
				'message' => sprintf(
					__('DHL may already have these shipments: %s. Sending the manifest again uses the same IDs. If DHL says that they exist, then please ask DHL to confirm them.', 'dhl-for-woocommerce'),
					esc_html(implode(', ', $shipment_ids))
				),
				'type' => 'warning',
			);
		}

		/**
		 * Ends a manifest request of an order that DHL did not accept.
		 *
		 * @param int $order_id Order ID
		 * @param string $shipment_id The shipment ID that was sent.
		 * @param bool $is_unknown_to_dhl Whether it is certain that DHL does not have the shipment.
		 *
		 * @return void
		 */
		protected function close_manifest_request($order_id, $shipment_id, $is_unknown_to_dhl)
		{
			if ($is_unknown_to_dhl) {
				delete_post_meta($order_id, self::MANIFEST_REQUEST_META);
			} else {
				update_post_meta($order_id, self::MANIFEST_REQUEST_META, array('shipment_id' => $shipment_id));
			}
		}

		/**
		 * {@inheritdoc}
		 */
		public function delete_dhl_label_tracking($order_id)
		{
			// Without its shipment, the order was not handed over either
			delete_post_meta($order_id, '_pr_shipment_dhl_handover_note');

			parent::delete_dhl_label_tracking($order_id);
		}

		/**
		 * {@inheritdoc}
		 */
		public function save_dhl_label_tracking($order_id, $tracking_items)
		{
			// Versions before 2.0.0 left this mark behind when they deleted a label. A new shipment is not handed over yet.
			delete_post_meta($order_id, '_pr_shipment_dhl_handover_note');

			parent::save_dhl_label_tracking($order_id, $tracking_items);
		}

		public function process_bulk_actions($action, $order_ids, $orders_count, $dhl_force_product = false, $is_force_product_dom = false)
		{

			$array_messages = array();

			$action_arr = explode(':', $action);
			if (!empty($action_arr)) {
				$action = $action_arr[0];

				if (isset($action_arr[1]) && ($action_arr[1] == 'dom')) {
					$is_force_product_dom = true;
				} else {
					$is_force_product_dom = false;
				}

				if (isset($action_arr[2])) {
					$dhl_force_product = $action_arr[2];
				}
			}

			$array_messages += parent::process_bulk_actions($action, $order_ids, $orders_count, $dhl_force_product, $is_force_product_dom);

			if ('pr_dhl_closeout_all' === $action) {

				$instance = PR_DHL()->get_dhl_factory();

				try {
					$closeout = $instance->close_out_shipment();

					foreach ($closeout['failed'] as $shipment_id => $reason) {
						array_push(
							$array_messages,
							array(
								'message' => sprintf(
									__('Shipment %1$s was not closed out: %2$s', 'dhl-for-woocommerce'),
									esc_html($shipment_id),
									esc_html($reason)
								),
								'type' => 'error',
							)
						);
					}

					foreach ($closeout['warnings'] as $warning) {
						array_push(
							$array_messages,
							array(
								'message' => sprintf(__('DHL gave a warning: %s', 'dhl-for-woocommerce'), esc_html($warning)),
								'type' => 'warning',
							)
						);
					}

					if ($closeout['all_failed']) {
						return $array_messages;
					}

					$message = '';

					if (isset($closeout['message'])) {
						$message .= esc_html($closeout['message']);
					}

					$message .= (!empty($message)) ? ' - ' : '';

					if (isset($closeout['handover_id'])) {
						$message .= 'Handover ID: ' . $closeout['handover_id'];
					} else {
						$message .= __('DHL did not return a handover ID.', 'dhl-for-woocommerce');
					}

					array_push(
						$array_messages,
						array(
							'message' => $message,
							'type' => 'success',
						)
					);
				} catch (Exception $exception) {
					array_push(
						$array_messages,
						array(
							'message' => $exception->getMessage(),
							'type' => 'error',
						)
					);
				}
			} elseif ('pr_dhl_closeout_selected' === $action) {

				$instance = PR_DHL()->get_dhl_factory();

				$shipment_ids = array();

				try {

					foreach ($order_ids as $order_id) {

						if (!$this->is_crossborder_shipment($order_id)) {
							throw new Exception(__('Local shipment found! Please pick international shipment only.', 'dhl-for-woocommerce'));
						}
						$label_tracking_info = $this->get_dhl_label_tracking($order_id);
						$shipment_ids[$order_id] = $label_tracking_info['shipment_id'];
					}

					$closeout = $instance->close_out_shipment($shipment_ids);

					$closed_order_ids = array();

					// DHL can accept some of the shipments and refuse the others
					foreach ($shipment_ids as $order_id => $shipment_id) {

						if (!isset($closeout['failed'][$shipment_id])) {
							$closed_order_ids[] = $order_id;
							continue;
						}

						array_push(
							$array_messages,
							array(
								'message' => sprintf(
									__('Order #%1$s was not closed out: %2$s', 'dhl-for-woocommerce'),
									wc_get_order($order_id)->get_order_number(),
									esc_html($closeout['failed'][$shipment_id])
								),
								'type' => 'error',
							)
						);
					}

					foreach ($closeout['warnings'] as $warning) {
						array_push(
							$array_messages,
							array(
								'message' => sprintf(__('DHL gave a warning: %s', 'dhl-for-woocommerce'), esc_html($warning)),
								'type' => 'warning',
							)
						);
					}

					if (empty($closed_order_ids)) {
						return $array_messages;
					}

					foreach ($closed_order_ids as $order_id) {
						$label_tracking_info = $this->get_dhl_label_tracking($order_id);
						$label_tracking_info['closed_out'] = true;
						$label_tracking_info['handover_id'] = isset($closeout['handover_id']) ? (string)$closeout['handover_id'] : '';
						$this->update_dhl_label_tracking($order_id, $label_tracking_info);
					}

					if (isset($closeout['file_info']->url)) {

						foreach ($closed_order_ids as $order_id) {
							// Add post meta to identify if added to handover or not
							update_post_meta($order_id, '_pr_shipment_dhl_handover_note', 1);
						}

						$label_url = $this->generate_download_url('/' . self::DHL_DOWNLOAD_CLOSE_OUT_ENDPOINT . '/' . $closeout['handover_id']);

						$manifest_text = sprintf(
							'<a href="%1$s" target="_blank">%2$s</a>',
							$label_url,
							__('Download Closeout File', 'dhl-for-woocommerce') . ' ' . $closeout['handover_id']
						);
					} elseif (isset($closeout['handover_id'])) {
						$manifest_text = __('Handover ID : ', 'dhl-for-woocommerce') . $closeout['handover_id'];
					} else {
						$manifest_text = __('DHL did not return a handover ID.', 'dhl-for-woocommerce');
					}

					$message = sprintf(
						__('Finalized DHL Close Out - %s', 'dhl-for-woocommerce'),
						$manifest_text
					);

					array_push(
						$array_messages,
						array(
							'message' => $message,
							'type' => 'success',
						)
					);
				} catch (Exception $exception) {
					array_push(
						$array_messages,
						array(
							'message' => $exception->getMessage(),
							'type' => 'error',
						)
					);
				}
			} elseif ('pr_dhl_request_pickup' === $action) {
				$this->pickup->open_form($order_ids);
			} elseif ('pr_dhl_send_manifest' === $action) {
				$array_messages = array_merge($array_messages, $this->process_manifest($order_ids));
			} elseif ('pr_dhl_handover' === $action) {
				$redirect_url = admin_url('edit.php?post_type=shop_order');
				$order_ids_hash = md5(json_encode($order_ids));
				// Save the order IDs in a option.
				// Initially we were using a transient, but this seemed to cause issues
				// on some hosts (mainly GoDaddy) that had difficulty in implementing a
				// proper object cache override.
				update_option('pr_dhl_handover_order_ids_' . $order_ids_hash, $order_ids);

				$action_url = wp_nonce_url(
					add_query_arg(
						array(
							'pr_dhl_action' => 'print',
							'order_id' => $order_ids[0],
							'order_ids' => $order_ids_hash,
						),
						'' !== $redirect_url ? $redirect_url : admin_url()
					),
					'pr_dhl_handover'
				);

				$print_link = '<a href="' . $action_url . '" target="_blank">' . __('Print DHL handover.', 'dhl-for-woocommerce') . '</a>';

				$message = sprintf(__('DHL handover for %1$s order(s) created. %2$s', 'dhl-for-woocommerce'), $orders_count, $print_link);

				array_push($array_messages, array(
					'message' => $message,
					'type' => 'success',
				));
			}

			return $array_messages;
		}

		public function process_download_close_out()
		{
			global $wp_query;

			$dhl_close_out_id = $wp_query->query_vars[self::DHL_DOWNLOAD_CLOSE_OUT_ENDPOINT] ?? null;

			// If the endpoint param (aka the DHL order ID) is not in the query, we bail
			if ($dhl_close_out_id === null) {
				return;
			}

			// This runs on public requests too, so only shop staff may go any further
			if (!current_user_can('edit_shop_orders')) {
				return;
			}

			// The ID becomes part of a file name, so never let it contain a path
			$label_path = '';
			if (is_string($dhl_close_out_id) && preg_match('/^[A-Za-z0-9._-]+\z/', $dhl_close_out_id)) {
				$instance = PR_DHL()->get_dhl_factory();
				$label_path = $instance->get_dhl_close_out_label_file_info($dhl_close_out_id)->path;
			}

			$array_messages = get_option('_pr_dhl_bulk_action_confirmation');
			if (empty($array_messages) || !is_array($array_messages)) {
				$array_messages = array('msg_user_id' => get_current_user_id());
			}

			if (false === $this->download_label($label_path)) {
				$array_messages[] = array(
					'message' => __('Unable to download file. Label appears to be invalid or is missing. Please try again.', 'dhl-for-woocommerce'),
					'type' => 'error'
				);
			}

			update_option('_pr_dhl_bulk_action_confirmation', $array_messages);

			$redirect_url = $wp_query->query_vars['referer'] ?? admin_url('edit.php?post_type=shop_order');

			// If there are errors redirect to the shop_orders and display error
			if ($this->has_error_message($array_messages)) {
				wp_redirect(remove_query_arg(array('_wp_http_referer', '_wpnonce'), $redirect_url));
				exit;
			}
		}

		/**
		 * {@inheritdoc}
		 */
		protected function get_label_tools($order_id)
		{
			$label_tracking_info = $this->get_dhl_label_tracking($order_id);

			if (empty($label_tracking_info['shipment_id'])) {
				return '';
			}

			$buttons = array('dhl-track-shipment' => __('Show Tracking', 'dhl-for-woocommerce'));

			// The shop printed the label itself when there was a manifest
			if (empty($label_tracking_info['manifested'])) {
				$buttons['dhl-reprint-label'] = __('Reprint from DHL', 'dhl-for-woocommerce');

				if ($this->get_edit_label_error($order_id, $label_tracking_info) === '') {
					$buttons['dhl-edit-label'] = __('Edit Label', 'dhl-for-woocommerce');
				}
			}

			$html = '<div id="dhl-label-tools">';

			foreach ($buttons as $id => $text) {
				$html .= sprintf('<button type="button" id="%1$s" class="button">%2$s</button> ', esc_attr($id), esc_html($text));
			}

			if (!empty($label_tracking_info['pickup'])) {
				$html .= '<p>' . esc_html(sprintf(__('Pickup: %s', 'dhl-for-woocommerce'), $label_tracking_info['pickup'])) . '</p>';
			}

			return $html . '<div id="dhl-tracking-events"></div></div>';
		}

		/**
		 * {@inheritdoc}
		 */
		protected function get_label_error_data($error, $order_id)
		{
			if ($error->getCode() !== PR_DHL_API_eCS_Asia::ERROR_OPEN_MANIFEST) {
				return array();
			}

			$request = get_post_meta($order_id, self::MANIFEST_REQUEST_META, true);

			return array(
				'can_remove' => true,
				'discard_shipment' => isset($request['shipment_id']) ? (string)$request['shipment_id'] : '',
				'remove_text' => __('Discard the shipment of the manifest', 'dhl-for-woocommerce'),
				'remove_confirm' => __('Only do this if DHL says that it does not have the shipment, otherwise the order gets two shipments. Discard it?', 'dhl-for-woocommerce'),
			);
		}

		/**
		 * Discards the shipment of a manifest that DHL never confirmed, so that the order can get a label.
		 */
		public function discard_manifest_ajax()
		{
			check_ajax_referer('create-dhl-label', 'pr_dhl_label_nonce');
			$order_id = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0;

			if (empty($order_id) || !current_user_can('edit_shop_order', $order_id)) {
				wp_send_json(array('error' => esc_html__('You are not allowed to edit this order.', 'dhl-for-woocommerce')));
			}

			$request = get_post_meta($order_id, self::MANIFEST_REQUEST_META, true);
			$shipment_id = isset($_POST['discard_shipment']) ? wc_clean(wp_unslash($_POST['discard_shipment'])) : '';

			// The page can be older than the latest manifest, which DHL may have accepted or may still be handling
			if (
				!empty($this->get_dhl_label_tracking($order_id)) ||
				empty($request['shipment_id']) || (string)$request['shipment_id'] !== $shipment_id ||
				(!empty($request['busy_since']) && time() - $request['busy_since'] < 90)
			) {
				wp_send_json(array('error' => esc_html__('The shipment of this order has changed in the meantime. Please reload the page.', 'dhl-for-woocommerce')));
			}

			delete_post_meta($order_id, self::MANIFEST_REQUEST_META);

			wp_send_json(array('button_txt' => __('Generate Label', 'dhl-for-woocommerce')));
		}

		/**
		 * Checks whether the shipment of an order can still be changed.
		 *
		 * @param int $order_id Order ID
		 * @param array $label_tracking_info The label info of the order.
		 *
		 * @return string Why it cannot be changed, empty if it can.
		 */
		protected function get_edit_label_error($order_id, $label_tracking_info)
		{
			// Versions before 2.0.0 only marked the order itself when it was closed out
			if (
				!empty($label_tracking_info['closed_out']) || !empty($label_tracking_info['manifested']) ||
				get_post_meta($order_id, '_pr_shipment_dhl_handover_note', true)
			) {
				return __('This shipment was already handed over to DHL, so it cannot be changed anymore.', 'dhl-for-woocommerce');
			}

			$label_items = $this->get_dhl_label_items($order_id);

			// Versions before 2.0.0 emptied all fields when an order with a label was saved. Sending those to DHL
			// would for example remove the cash on delivery from the shipment.
			if (empty($label_items['pr_dhl_product'])) {
				return __('The details of this label are no longer known, so it cannot be changed. Please delete it and create a new one.', 'dhl-for-woocommerce');
			}

			return '';
		}

		/**
		 * Checks an AJAX request for the label of an order, and ends it if the request is not allowed.
		 *
		 * @return array The order ID and the label info.
		 */
		protected function get_ajax_label()
		{
			check_ajax_referer('create-dhl-label', 'pr_dhl_label_nonce');
			$order_id = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0;

			if (empty($order_id) || !current_user_can('edit_shop_order', $order_id)) {
				wp_send_json(array('error' => esc_html__('You are not allowed to edit this order.', 'dhl-for-woocommerce')));
			}

			$label_tracking_info = $this->get_dhl_label_tracking($order_id);

			if (empty($label_tracking_info['shipment_id'])) {
				wp_send_json(array('error' => esc_html__('This order has no DHL label. Please reload the page.', 'dhl-for-woocommerce')));
			}

			return array($order_id, $label_tracking_info);
		}

		/**
		 * Gets the label of an order from DHL again.
		 */
		public function reprint_label_ajax()
		{
			list($order_id, $label_tracking_info) = $this->get_ajax_label();

			if (!empty($label_tracking_info['manifested'])) {
				wp_send_json(array('error' => esc_html__('DHL has no label for this shipment, because your shop prints it.', 'dhl-for-woocommerce')));
			}

			try {
				$this->update_dhl_label_tracking($order_id, PR_DHL()->get_dhl_factory()->reprint_dhl_label($label_tracking_info));
			} catch (Exception $e) {
				wp_send_json(array('error' => $e->getMessage()));
			}

			wp_send_json(array(
				'message' => __('DHL sent the label again. You can download or print it now.', 'dhl-for-woocommerce'),
				'label_url' => $this->get_download_label_url($order_id),
			));
		}

		/**
		 * Sends the changed details of a shipment to DHL.
		 */
		public function edit_label_ajax()
		{
			list($order_id, $label_tracking_info) = $this->get_ajax_label();

			$edit_error = $this->get_edit_label_error($order_id, $label_tracking_info);

			if ($edit_error !== '') {
				wp_send_json(array('error' => esc_html($edit_error)));
			}

			$old_items = $this->get_dhl_label_items($order_id);
			$this->save_label_fields($order_id);

			try {
				$args = $this->get_label_args($order_id);

				// Allow third parties to modify the args to the DHL APIs
				$args = apply_filters('pr_shipping_dhl_label_args', $args, $order_id);

				$label_tracking_info = PR_DHL()->get_dhl_factory()->edit_dhl_label($args, $label_tracking_info);
			} catch (Exception $e) {
				// The old label is still the one that the order has
				$this->save_dhl_label_items($order_id, $old_items);

				wp_send_json(array('error' => $e->getMessage()));
			}

			$warning = isset($label_tracking_info['warning']) ? $label_tracking_info['warning'] : '';
			unset($label_tracking_info['warning']);
			$this->update_dhl_label_tracking($order_id, $label_tracking_info);

			do_action('pr_shipping_dhl_label_edited', $order_id);

			wp_send_json(array(
				'message' => __('DHL has changed the shipment. Please use the new label, not the old one.', 'dhl-for-woocommerce'),
				'warning' => $warning,
				'label_url' => $this->get_download_label_url($order_id),
				'export_invoice_button' => $this->get_export_invoice_button($order_id),
			));
		}

		/**
		 * Shows the delivery events of an order.
		 */
		public function track_shipment_ajax()
		{
			list(, $label_tracking_info) = $this->get_ajax_label();

			try {
				$shipment = PR_DHL()->get_dhl_factory()->track_dhl_shipment($label_tracking_info['shipment_id']);
			} catch (Exception $e) {
				wp_send_json(array('error' => $e->getMessage()));
			}

			wp_send_json(array('tracking' => $this->get_tracking_events_html($shipment)));
		}

		/**
		 * Builds the list of delivery events, with the newest first.
		 *
		 * @param object|null $shipment The shipment as DHL describes it.
		 *
		 * @return string The HTML.
		 */
		protected function get_tracking_events_html($shipment)
		{
			$events = isset($shipment->events) ? $shipment->events : array();
			$events = array_values(array_filter(is_array($events) ? $events : array($events), 'is_object'));

			if (empty($events)) {
				return '<p>' . esc_html__('DHL has no delivery events for this shipment yet.', 'dhl-for-woocommerce') . '</p>';
			}

			$get_text = function ($object, $key) {
				$text = isset($object->$key) && is_scalar($object->$key) ? trim((string)$object->$key) : '';

				// DHL uses these for unknown values
				return in_array(strtolower($text), array('-', 'null'), true) ? '' : $text;
			};

			// The times are comparable as text, apart from the separator that DHL is not consistent in
			$get_time = function ($event) use ($get_text) {
				return substr(str_replace('T', ' ', $get_text($event, 'dateTime')), 0, 16);
			};

			if ($get_time($events[0]) < $get_time($events[count($events) - 1])) {
				$events = array_reverse($events);
			}

			$html = '';
			$delivery_date = $get_text($shipment, 'expectedDeliveryDate');

			if (preg_match('/^(\d{4})-?(\d{2})-?(\d{2})/', $delivery_date, $parts)) {
				$html .= '<p>' . esc_html(sprintf(__('Expected delivery: %s', 'dhl-for-woocommerce'), $parts[1] . '-' . $parts[2] . '-' . $parts[3])) . '</p>';
			}

			$html .= '<ul>';

			foreach ($events as $event) {

				$time = $get_time($event);

				if ($time !== '' && strtoupper($get_text($event, 'timezone')) === 'GMT') {
					$time .= ' GMT';
				}

				$description = $get_text($event, 'description');
				$texts = array($description === '' ? $get_text($event, 'status') : $description, $get_text($event, 'secondaryEvent'));

				$address = isset($event->address) ? $event->address : null;
				$place = array_filter(array($get_text($address, 'city'), $get_text($address, 'state'), $get_text($address, 'country')), 'strlen');
				$service_point = $get_text(isset($event->servicePointAddress) ? $event->servicePointAddress : null, 'address');

				$html .= sprintf(
					'<li><strong>%1$s</strong><br />%2$s</li>',
					esc_html($time),
					implode('<br />', array_map('esc_html', array_filter(array_merge($texts, array($service_point, implode(', ', $place))), 'strlen')))
				);
			}

			return $html . '</ul>';
		}

		/**
		 * Downloads a document for a pickup in China.
		 */
		public function process_download_pickup_file()
		{
			if (!current_user_can('edit_shop_orders')) {
				wp_die(esc_html__('You are not allowed to view this page.', 'dhl-for-woocommerce'), '', array('response' => 403));
			}

			$type = isset($_GET['type']) ? sanitize_key(wp_unslash($_GET['type'])) : '';
			$key = isset($_GET['key']) ? wc_clean(wp_unslash($_GET['key'])) : '';

			// The key becomes part of a file name, so never let it contain a path
			if (in_array($type, array('pickup_note', 'bag_label'), true) && is_string($key) && preg_match('/^[A-Za-z0-9-]+\z/', $key)) {
				try {
					$this->download_label(PR_DHL()->get_dhl_factory()->get_dhl_label_file_info($type, $key)->path);
				} catch (Exception $e) {
					wp_die(esc_html($e->getMessage()));
				}
			}

			wp_die(esc_html__('The file was not found.', 'dhl-for-woocommerce'), '', array('response' => 404));
		}

		/**
		 * {@inheritdoc}
		 */
		protected function get_export_invoice_button($order_id)
		{
			$label_tracking_info = $this->get_dhl_label_tracking($order_id);

			if (empty($label_tracking_info['has_export_invoice'])) {
				return '';
			}

			return sprintf(
				'<a href="%1$s" id="dhl-export-invoice" class="button">%2$s</a>',
				esc_url(admin_url('admin-post.php?action=pr_dhl_export_invoice&order_id=' . absint($order_id))),
				esc_html__('Export Invoice', 'dhl-for-woocommerce')
			);
		}

		/**
		 * Downloads the export invoice that DHL made for an order.
		 */
		public function process_download_export_invoice()
		{
			$order_id = isset($_GET['order_id']) ? absint($_GET['order_id']) : 0;

			if (!current_user_can('edit_shop_orders')) {
				wp_die(esc_html__('You are not allowed to view this page.', 'dhl-for-woocommerce'), '', array('response' => 403));
			}

			$label_tracking_info = $this->get_dhl_label_tracking($order_id);

			if (!empty($label_tracking_info['has_export_invoice'])) {
				try {
					$this->download_label(PR_DHL()->get_dhl_factory()->get_dhl_label_file_info('invoice', $label_tracking_info['shipment_id'])->path);
				} catch (Exception $e) {
					wp_die(esc_html($e->getMessage()));
				}
			}

			wp_die(esc_html__('The export invoice was not found.', 'dhl-for-woocommerce'), '', array('response' => 404));
		}

		public function print_document_action()
		{

			// listen for 'print' action query string
			if (isset($_GET['pr_dhl_action']) && 'print' === $_GET['pr_dhl_action']) {

				$nonce = $_REQUEST['_wpnonce'] ? sanitize_text_field($_REQUEST['_wpnonce']) : '';

				// security admin/frontend checks
				if (!$nonce || !wp_verify_nonce($nonce, 'pr_dhl_handover')) {
					die(__('You are not allowed to view this page.', 'dhl-for-woocommerce'));
				}

				$order_id = isset($_GET['order_id']) ? (int)$_GET['order_id'] : 0;

				// Get order IDs temporary option.
				$order_ids_hash = isset($_GET['order_ids']) ? sanitize_text_field($_GET['order_ids']) : '';
				$order_ids = empty($order_ids_hash) ? array() : get_option('pr_dhl_handover_order_ids_' . $order_ids_hash);
				$order_ids = false === $order_ids ? array() : $order_ids;

				if (empty($order_ids)) {
					die(__('The DHL handover is not valid, please regenerate anothor one!', 'dhl-for-woocommerce'));
				}

				// Since this is not a transient, we delete it manually.
				delete_option('pr_dhl_handover_order_ids_' . $order_ids_hash);

				// Generate the handover id random number (10 digits) with prefix '8'
				$handover_id = $this->get_handover_num();
				$total_weight = 0;
				$dhl_products = array();
				$items_qty = sizeof($order_ids);

				try {

					// Get list of all DHL products and change key to name
					$dhl_obj = PR_DHL()->get_dhl_factory();
					$dhl_product_list = $dhl_obj->get_dhl_products_domestic() + $dhl_obj->get_dhl_products_international();
				} catch (Exception $e) {
					die(sprintf(__('Cannot generate handover %s', 'dhl-for-woocommerce'), $e->getMessage()));
				}

				foreach ($order_ids as $order_id) {
					$dhl_label_items = $this->get_dhl_label_items($order_id);

					if (empty($dhl_label_items)) {
						continue;
					}

					// Add all weights
					$total_weight += $dhl_label_items['pr_dhl_weight'];

					$dhl_label_product = $dhl_product_list[$dhl_label_items['pr_dhl_product']];

					array_push($dhl_products, $dhl_label_product);

					// Add post meta to identify if added to handover or not
					update_post_meta($order_id, '_pr_shipment_dhl_handover_note', 1);
				}
				// There should a unique list of products listed not one for each order!
				$dhl_products = array_unique($dhl_products);

				$args = array(
					'handover_id' => $handover_id,
					'items_qty' => $items_qty,
					'total_weight' => $total_weight,
					'dhl_products' => $dhl_products
				);

				$args = apply_filters('pr_shipping_dhl_handover_args', $args, $order_ids);

				$this->print_document($args);

				exit;
			}
		}

		public function print_document($template_args)
		{

			if (empty($template_args)) {
				die(__('The DHL handover cannot be generated, arguments missing.', 'woocommerce-pip'));
			}

			remove_action('wp_footer', 'wp_admin_bar_render', 1000);

			wc_get_template('dhl-handover/styles.php', $template_args, '', PR_DHL_PLUGIN_DIR_PATH . '/templates/');
			wc_get_template('dhl-handover/head.php', $template_args, '', PR_DHL_PLUGIN_DIR_PATH . '/templates/');
			wc_get_template('dhl-handover/body.php', $template_args, '', PR_DHL_PLUGIN_DIR_PATH . '/templates/');
			wc_get_template('dhl-handover/foot.php', $template_args, '', PR_DHL_PLUGIN_DIR_PATH . '/templates/');
		}

		// Add filters for created (or not) labels
		public function filter_orders_by_label_created()
		{
			global $typenow;

			if ('shop_order' === $typenow) :

				$options = array(
					'dhl_label_not_created' => __('DHL Label Not Created', 'dhl-for-woocommerce'),
					'dhl_label_created' => __('DHL Label Created', 'dhl-for-woocommerce'),
				);

				$selected = isset($_GET['_shop_order_dhl_label_created']) ? sanitize_text_field($_GET['_shop_order_dhl_label_created']) : '';

				?>
				<select name="_shop_order_dhl_label_created" id="dropdown_shop_order_dhl_label_created">
					<option value=""><?php esc_html_e('Show all DHL label statuses', 'dhl-for-woocommerce'); ?></option>
					<?php foreach ($options as $option_value => $option_name) : ?>
						<option
							value="<?php echo esc_attr($option_value); ?>" <?php selected($selected, $option_value); ?>><?php echo esc_html($option_name); ?></option>
					<?php endforeach; ?>
				</select>
			<?php

			endif;
		}

		// Filter orders by created labels
		public function filter_orders_by_label_created_query($vars)
		{
			global $typenow;

			if ('shop_order' === $typenow && isset($_GET['_shop_order_dhl_label_created'])) {

				$meta = '';
				$compare = '';
				$value = '';

				switch ($_GET['_shop_order_dhl_label_created']) {
					case 'dhl_label_not_created':
						$meta = '_pr_shipment_dhl_label_tracking';
						$compare = 'NOT EXISTS';
						break;
					case 'dhl_label_created':
						$meta = '_pr_shipment_dhl_label_tracking';
						$compare = '>';
						$value = '0';
						break;
				}

				if ($meta && $compare) {
					$vars['meta_key'] = $meta;
					$vars['meta_value'] = $value;
					$vars['meta_compare'] = $compare;
				}
			}

			return $vars;
		}

		protected function merge_label_files_png($files)
		{

			if (empty($files)) {
				throw new Exception(__('There are no files to merge.', 'dhl-for-woocommerce'));
			}

			if (!class_exists('Imagick')) {
				throw new Exception(__('"Imagick" must be installed on the server to merge png files.', 'dhl-for-woocommerce'));
			}

			$all = new Imagick();
			foreach ($files as $key => $value) {

				if (!file_exists($value)) {
					// throw new Exception( __('File does not exist', 'dhl-for-woocommerce') );
					continue;
				}

				$ext = pathinfo($value, PATHINFO_EXTENSION);
				if (stripos($ext, 'png') === false) {
					throw new Exception(__('Not all the file formats are the same.', 'dhl-for-woocommerce'));
				}

				$im = new Imagick($value);
				$all->addImage($im);
			}

			$filename = 'dhl-label-bulk-' . time() . '.png';
			$file_bulk_path = PR_DHL()->get_dhl_label_folder_dir() . $filename;
			$file_bulk_url = PR_DHL()->get_dhl_label_folder_url() . $filename;

			/* Append the images into one */
			$all->resetIterator();
			$combined = $all->appendImages(true);
			// $ima = $im1->appendImages(true);
			$combined->setImageFormat('png');
			$combined->writeimage($file_bulk_path);

			return array('file_bulk_path' => $file_bulk_path, 'file_bulk_url' => $file_bulk_url);
		}

		protected function merge_label_files_zpl($files)
		{

			if (empty($files)) {
				throw new Exception(__('There are no files to merge.', 'dhl-for-woocommerce'));
			}

			$files_content = '';
			foreach ($files as $key => $value) {

				if (!file_exists($value)) {
					// throw new Exception( __('File does not exist', 'dhl-for-woocommerce') );
					continue;
				}

				$ext = pathinfo($value, PATHINFO_EXTENSION);
				if (stripos($ext, 'zpl') === false) {
					throw new Exception(__('Not all the file formats are the same.', 'dhl-for-woocommerce'));
				}

				$files_content .= file_get_contents($value);
			}

			$filename = 'dhl-label-bulk-' . time() . '.zpl';
			$file_bulk_path = PR_DHL()->get_dhl_label_folder_dir() . $filename;
			$file_bulk_url = PR_DHL()->get_dhl_label_folder_url() . $filename;

			$fp1 = fopen($file_bulk_path, 'a+');
			fwrite($fp1, $files_content);

			return array('file_bulk_path' => $file_bulk_path, 'file_bulk_url' => $file_bulk_url);
		}
	}

endif;
