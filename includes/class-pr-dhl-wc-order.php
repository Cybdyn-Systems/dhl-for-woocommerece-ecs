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

if (!class_exists('PR_DHL_WC_Order')) :

	abstract class PR_DHL_WC_Order
	{

		const DHL_DOWNLOAD_ENDPOINT = 'dhl_download_label';

		protected $shipping_dhl_settings = array();

		protected $service = 'DHL';

		protected $carrier = '';

		/**
		 * The order that the visitor has opened on the order tracking page.
		 *
		 * @var int
		 */
		protected $tracked_order_id = 0;

		/**
		 * Init and hook in the integration.
		 */
		public function __construct()
		{
			$this->define_constants();
			$this->init_hooks();

			$this->shipping_dhl_settings = PR_DHL()->get_shipping_dhl_settings();
		}

		protected function define_constants()
		{
		}

		public function init_hooks()
		{
			add_action('add_meta_boxes', array($this, 'add_meta_box'), 20);
			add_action('woocommerce_process_shop_order_meta', array($this, 'save_meta_box'), 0, 2);

			// Order page metabox actions
			add_action('wp_ajax_wc_shipment_dhl_gen_label', array($this, 'save_meta_box_ajax'));
			add_action('wp_ajax_wc_shipment_dhl_delete_label', array($this, 'delete_label_ajax'));

			$subs_version = class_exists('WC_Subscriptions') && !empty(WC_Subscriptions::$version) ? WC_Subscriptions::$version : null;

			// Prevent data being copied to subscriptions
			if (null !== $subs_version && version_compare($subs_version, '2.0.0', '>=')) {
				add_filter('wcs_renewal_order_meta_query', array($this, 'woocommerce_subscriptions_renewal_order_meta_query'), 10);
			} else {
				add_filter('woocommerce_subscriptions_renewal_order_meta_query', array($this, 'woocommerce_subscriptions_renewal_order_meta_query'), 10);
			}

			// add bulk actions to the Orders screen table bulk action drop-downs
			add_action('admin_footer-edit.php', array($this, 'add_order_bulk_actions'));

			// process orders bulk actions
			add_action('load-edit.php', array($this, 'process_orders_bulk_actions'));

			// display admin notices for bulk actions
			add_action('admin_notices', array($this, 'render_messages'));

			add_action('init', array($this, 'add_download_label_endpoint'));
			add_action('parse_query', array($this, 'process_download_label'));

			// add {tracking_note} placeholder
			add_filter('woocommerce_email_format_string', array($this, 'add_tracking_note_email_placeholder'), 10, 2);

			add_action('woocommerce_track_order', array($this, 'set_tracked_order'));
			add_shortcode('pr_dhl_tracking_note', array($this, 'tracking_note_shortcode'));
			add_shortcode('pr_dhl_tracking_link', array($this, 'tracking_link_shortcode'));
		}

		/**
		 * Add the meta box for shipment info on the order page
		 *
		 * @access public
		 */
		public function add_meta_box()
		{
			add_meta_box('woocommerce-shipment-dhl-label', sprintf(__('%s Label & Tracking', 'dhl-for-woocommerce'), $this->service), array($this, 'meta_box'), 'shop_order', 'side', 'high');
		}

		/**
		 * Show the meta box for shipment info on the order page
		 *
		 * @access public
		 */
		public function meta_box()
		{
			global $woocommerce, $post;

			$order_id = $post->ID;
			// Get saved label input fields or set default values
			$dhl_label_items = $this->get_dhl_label_items($order_id);

			// Get saved weight, otherwise calculate it from the item weights
			if (!empty($dhl_label_items['pr_dhl_weight'])) {
				$selected_weight_val = $dhl_label_items['pr_dhl_weight'];
			} else {
				$selected_weight_val = $this->calculate_order_weight($order_id);
			}

			// Get saved product, otherwise get the default product in settings
			if (!empty($dhl_label_items['pr_dhl_product'])) {
				$selected_dhl_product = $dhl_label_items['pr_dhl_product'];
			} else {
				$selected_dhl_product = $this->get_default_dhl_product($order_id);
			}

			// Get the list of domestic and international DHL services
			try {
				$dhl_obj = PR_DHL()->get_dhl_factory();

				if ($this->is_shipping_domestic($order_id)) {
					$dhl_product_list = $dhl_obj->get_dhl_products_domestic();
				} else {
					$dhl_product_list = $dhl_obj->get_dhl_products_international();
				}
			} catch (Exception $e) {

				echo '<p class="wc_dhl_error">' . $e->getMessage() . '</p>';
			}

			$delete_label = '';
			if ($this->can_delete_label($order_id)) {
				$delete_text = esc_attr__('Delete Label', 'dhl-for-woocommerce');
				$delete_label = '<span class="wc_dhl_delete"><a href="#" id="dhl_delete_label" class="button" title="' . $delete_text . '" aria-label="' . $delete_text . '"><span class="dashicons dashicons-trash" aria-hidden="true"></span></a></span>';
			}

			$main_button = '<button id="dhl-label-button" class="button button-primary button-save-form">' . __('Generate Label', 'dhl-for-woocommerce') . '</button>';

			// Get tracking info if it exists
			$label_tracking_info = $this->get_dhl_label_tracking($order_id);
			// Check whether the label has already been created or not
			$is_disabled = empty($label_tracking_info) ? '' : 'disabled';

			// The script sets the address itself. WordPress decodes entities in the data for scripts, so a saved address
			// in this HTML would not stay escaped.
			$print_button = '<a href="#" id="dhl-label-print" class="button button-primary" download target="_blank">' . __('Download', 'dhl-for-woocommerce') . '</a>';

			// Sends the label to a printer through the browser's print dialog.
			// ($print_button above is the "Download" link.)
			$print_label_button = '<button type="button" id="dhl-label-print-button" class="button button-primary">' . __('Print Label', 'dhl-for-woocommerce') . '</button>';

			$dhl_label_data = array(
				'main_button' => $main_button,
				'delete_label' => $delete_label,
				'print_button' => $print_button,
				'print_label_button' => $print_label_button,
				'remove_label_text' => __('Remove the label from this order anyway', 'dhl-for-woocommerce'),
				'remove_label_confirm' => __('DHL will not be contacted, so the shipment may still be active at DHL. Remove the label from this order?', 'dhl-for-woocommerce'),
				'edit_save_text' => __('Send Changes to DHL', 'dhl-for-woocommerce'),
				'edit_cancel_text' => __('Cancel', 'dhl-for-woocommerce'),
				'request_error' => __('The request failed. Please reload the page and try again.', 'dhl-for-woocommerce'),
				'print_error_load' => __('The label could not be loaded for printing. Please use the "Download" button instead.', 'dhl-for-woocommerce'),
				'print_error_zpl' => __('ZPL labels cannot be printed from the browser. Set the label format to PDF or PNG in the DHL settings, then create the label again.', 'dhl-for-woocommerce'),
				'print_error_pdf_viewer' => __('Your browser is set to download PDF files instead of opening them, so the label cannot be printed from this page. Allow PDF files to open in the browser, or use the "Download" button and print the file instead.', 'dhl-for-woocommerce'),
				'print_error_browser' => __('Your browser could not print the label. Please use the "Download" button and print the file instead.', 'dhl-for-woocommerce')
			);

			echo '<div id="shipment-dhl-label-form">';

			if (!empty($dhl_product_list)) {

				woocommerce_wp_hidden_input(array(
					'id' => 'pr_dhl_label_nonce',
					'value' => wp_create_nonce('create-dhl-label')
				));

				woocommerce_wp_select(array(
					'id' => 'pr_dhl_product',
					'label' => __('Shipment Type:', 'dhl-for-woocommerce'),
					'description' => '',
					'value' => $selected_dhl_product,
					'options' => $dhl_product_list,
					'custom_attributes' => array($is_disabled => $is_disabled)
				));

				$weight_units = get_option('woocommerce_weight_unit');
				// Get weight UoM and add in label
				woocommerce_wp_text_input(array(
					'id' => 'pr_dhl_weight',
					'label' => sprintf(__('Estimated Shipment Weight in %s\'s: ', 'dhl-for-woocommerce'), $weight_units),
					'placeholder' => '',
					'description' => '',
					'value' => $selected_weight_val,
					'custom_attributes' => array($is_disabled => $is_disabled),
					'class' => 'wc_input_decimal' // adds JS to validate input is in price format
				));

				$this->additional_meta_box_fields($order_id, $is_disabled, $dhl_label_items, $dhl_obj);


				// A label has been generated already, allow to delete
				if (empty($label_tracking_info)) {
					echo wp_kses_post($main_button);
				} else {
					// Without a label from DHL there is nothing to download, for example after a manifest
					$download_url = $this->get_download_label_url($order_id);

					if ($download_url !== '') {
						echo wp_kses_post(str_replace('href="#"', 'href="' . esc_url($download_url) . '"', $print_button));
						echo wp_kses_post($print_label_button);
					}

					echo wp_kses_post($this->get_export_invoice_button($order_id));
					echo wp_kses_post($delete_label);
					echo wp_kses_post($this->get_label_tools($order_id));
				}

				wp_enqueue_script('wc-shipment-dhl-label-js', PR_DHL_PLUGIN_DIR_URL . '/assets/js/pr-dhl.js', array('jquery'), PR_DHL_VERSION . '.' . filemtime(PR_DHL_PLUGIN_DIR_PATH . '/assets/js/pr-dhl.js'));
				wp_localize_script('wc-shipment-dhl-label-js', 'dhl_label_data', $dhl_label_data);
			} else {
				echo '<p class="wc_dhl_error">' . __('There are no DHL services available for the destination country!', 'dhl-for-woocommerce') . '</p>';
			}

			echo '</div>';
		}

		/**
		 * Retrieves the button to download the export invoice of an order.
		 *
		 * @param int $order_id Order ID
		 *
		 * @return string The HTML, empty if there is no export invoice.
		 */
		protected function get_export_invoice_button($order_id)
		{
			return '';
		}

		/**
		 * Retrieves the buttons for what can be done with an existing label.
		 *
		 * @param int $order_id Order ID
		 *
		 * @return string The HTML, empty if there is nothing.
		 */
		protected function get_label_tools($order_id)
		{
			return '';
		}

		protected function can_delete_label($order_id)
		{
			return true;
		}

		abstract public function additional_meta_box_fields($order_id, $is_disabled, $dhl_label_items, $dhl_obj);


		public function save_meta_box($post_id, $post = null)
		{
			// The fields are locked while there is a label, so saving the order would empty them
			if (!empty($this->get_dhl_label_tracking($post_id))) {
				return $this->get_dhl_label_items($post_id);
			}

			return $this->save_label_fields($post_id);
		}

		/**
		 * Saves the submitted label fields.
		 *
		 * @param int $post_id Order ID
		 *
		 * @return array The saved fields.
		 */
		protected function save_label_fields($post_id)
		{
			// loop through inputs within id 'shipment-dhl-label-form'
			$meta_box_ids = array('pr_dhl_product', 'pr_dhl_weight');

			$additional_meta_box_ids = $this->get_additional_meta_ids();
			$meta_box_ids = array_merge($meta_box_ids, $additional_meta_box_ids);
			foreach ($meta_box_ids as $key => $value) {
				// Save value if it exists
				if (isset($_POST[$value])) {
					$args[$value] = wc_clean($_POST[$value]);
				} else {
					$args[$value] = '';
				}
			}

			if (isset($args)) {
				$this->save_dhl_label_items($post_id, $args);
				return $args;
			}
		}

		abstract public function get_additional_meta_ids();

		/**
		 * Checks an AJAX request for an order, and ends it if the user may not edit that order.
		 *
		 * @return int The order ID.
		 */
		protected function get_ajax_order_id()
		{
			check_ajax_referer('create-dhl-label', 'pr_dhl_label_nonce');
			$order_id = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0;

			if (empty($order_id) || !current_user_can('edit_shop_order', $order_id)) {
				wp_send_json(array('error' => esc_html__('You are not allowed to edit this order.', 'dhl-for-woocommerce')));
			}

			return $order_id;
		}

		/**
		 * Order Tracking Save AJAX
		 *
		 * Function for saving tracking items
		 */
		public function save_meta_box_ajax()
		{
			$order_id = $this->get_ajax_order_id();

			// The page can be older than the label, for example when it was created in bulk
			if (!empty($this->get_dhl_label_tracking($order_id))) {
				wp_send_json(array('error' => __('This order already has a DHL label. Please reload the page.', 'dhl-for-woocommerce')));
			}

			// Save inputted data first
			$this->save_meta_box($order_id);

			try {

				// Gather args for DHL API call
				$args = $this->get_label_args($order_id);

				// Allow third parties to modify the args to the DHL APIs
				$args = apply_filters('pr_shipping_dhl_label_args', $args, $order_id);

				$dhl_obj = PR_DHL()->get_dhl_factory();
				$label_tracking_info = $dhl_obj->get_dhl_label($args);

				$this->save_dhl_label_tracking($order_id, $label_tracking_info);
				$tracking_note = $this->get_tracking_note($order_id);
				$tracking_note_type = $this->get_tracking_note_type();
				$label_url = $this->get_download_label_url($order_id);

				do_action('pr_shipping_dhl_label_created', $order_id);

				wp_send_json(array(
					'download_msg' => __('Your DHL label is ready to download, click the "Download" button above"', 'dhl-for-woocommerce'),
					'button_txt' => __('Download', 'dhl-for-woocommerce'),
					'label_url' => $label_url,
					'tracking_note' => $tracking_note,
					'tracking_note_type' => $tracking_note_type,
					'export_invoice_button' => $this->get_export_invoice_button($order_id),
					'label_tools' => $this->get_label_tools($order_id),
				));
			} catch (Exception $e) {

				wp_send_json(array('error' => $e->getMessage()) + $this->get_label_error_data($e, $order_id));
			}

			wp_die();
		}

		/**
		 * Gets what else the order page needs to know when a label could not be created.
		 *
		 * @param Exception $error The error.
		 * @param int $order_id Order ID
		 *
		 * @return array With "can_remove" the page offers to discard what blocks the label. It then also needs the
		 *               "remove_text" of that link, the "remove_confirm" question and the "discard_shipment" ID.
		 */
		protected function get_label_error_data($error, $order_id)
		{
			return array();
		}

		public function delete_label_ajax()
		{
			$order_id = $this->get_ajax_order_id();

			try {

				// The way out when DHL can never confirm the delete, e.g. the shipment no longer exists there.
				// The tracking number is left out, so that the order note keeps the only copy of it.
				if (!empty($_POST['remove_only'])) {
					$this->delete_dhl_label_tracking($order_id);

					wp_send_json(array(
						'button_txt' => __('Generate Label', 'dhl-for-woocommerce')
					));
				}

				$args = $this->delete_label_args($order_id);
				$dhl_obj = PR_DHL()->get_dhl_factory();

				// Keep the label record until DHL confirms, otherwise a refused delete could never be retried
				$dhl_obj->delete_dhl_label($args);
				$this->delete_dhl_label_tracking($order_id);

				$tracking_num = $args['tracking_number'];

				wp_send_json(array(
					'download_msg' => __('Your DHL label is ready to download, click the "Download" button above"', 'dhl-for-woocommerce'),
					'button_txt' => __('Generate Label', 'dhl-for-woocommerce'),
					'dhl_tracking_num' => $tracking_num
				));
			} catch (Exception $e) {

				$label_tracking_info = $this->get_dhl_label_tracking($order_id);

				wp_send_json(array(
					'error' => $e->getMessage(),
					'can_remove' => !empty($label_tracking_info)
				));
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

			// If no 'label_path' isset but a 'label_url' is set them return it...
			// ... this indicates an old download style label!
			if (!isset($label_tracking_info['label_path']) && isset($label_tracking_info['label_url'])) {
				return esc_url_raw($label_tracking_info['label_url']);
			}

			// Override URL with our solution's download label endpoint:
			return $this->generate_download_url('/' . self::DHL_DOWNLOAD_ENDPOINT . '/' . $order_id);
		}

		protected function get_tracking_note($order_id)
		{

			if (!empty($this->shipping_dhl_settings['dhl_tracking_note_txt'])) {
				$tracking_note = $this->shipping_dhl_settings['dhl_tracking_note_txt'];
			} else {
				$tracking_note = sprintf(__('%s Tracking Number: {tracking-link}', 'dhl-for-woocommerce'), $this->service);
			}

			$tracking_link = $this->get_tracking_link($order_id);

			if (empty($tracking_link)) {
				return '';
			}

			$tracking_note_new = str_replace('{tracking-link}', $tracking_link, $tracking_note, $count);

			if ($count == 0) {
				$tracking_note_new = $tracking_note . ' ' . $tracking_link;
			}

			$return_label_number = $this->get_return_label_number($order_id);
			if ($return_label_number) {
				$tracking_note_return_label = sprintf(__("\n Return Label Number: %s", 'dhl-for-woocommerce'), esc_html($return_label_number));
				$tracking_note_new = $tracking_note_new . $tracking_note_return_label;
			}

			return $tracking_note_new;
		}

		protected function get_tracking_link($order_id)
		{

			$label_tracking_info = $this->get_dhl_label_tracking($order_id);
			if (empty($label_tracking_info['tracking_number'])) {
				return '';
			}

			return sprintf(__('<a href="%s%s" target="_blank">%s</a>', 'dhl-for-woocommerce'), esc_url($this->get_tracking_url()), rawurlencode($label_tracking_info['tracking_number']), esc_html($label_tracking_info['tracking_number']));
		}

		protected function get_return_label_number($order_id)
		{

			$label_tracking_info = $this->get_dhl_label_tracking($order_id);
			if (empty($label_tracking_info['return_label_number'])) {
				return '';
			}

			return $label_tracking_info['return_label_number'];
		}

		abstract protected function get_tracking_url();

		protected function get_tracking_note_type()
		{
			if (isset($this->shipping_dhl_settings['dhl_tracking_note']) && ($this->shipping_dhl_settings['dhl_tracking_note'] == 'yes')) {
				return '';
			} else {
				return 'customer';
			}
		}

		public function add_tracking_note_email_placeholder($string, $email)
		{

			$placeholder = '{pr_dhl_tracking_note}'; // The corresponding placeholder to be used

			$order = $email->object; // Get the instance of the WC_Order Object

			// Ensure the object is an order and not another type
			if (!($order instanceof WC_Order)) {
				return $string;
			}

			$tracking_note = $this->get_tracking_note($order->get_id());

			// Return the clean replacement tracking_note string for "{tracking_note}" placeholder
			return str_replace($placeholder, $tracking_note, $string);
		}

		public function tracking_note_shortcode($atts, $content)
		{

			extract(shortcode_atts(array(
				'order_id' => ''
			), $atts));

			if ($order = wc_get_order($order_id)) {

				return $this->can_view_tracking($order) ? $this->get_tracking_note($order->get_id()) : '';
			}

			return '';
		}

		public function tracking_link_shortcode($atts, $content)
		{

			extract(shortcode_atts(array(
				'order_id' => ''
			), $atts));

			if ($order = wc_get_order($order_id)) {

				return $this->can_view_tracking($order) ? $this->get_tracking_link($order->get_id()) : '';
			}

			return '';
		}

		/**
		 * Remembers the order of the order tracking page, after WooCommerce has checked the billing email.
		 *
		 * @param int $order_id Order ID
		 */
		public function set_tracked_order($order_id)
		{
			$this->tracked_order_id = (int)$order_id;
		}

		/**
		 * Checks whether the shortcodes may show the tracking number of an order to the current visitor.
		 *
		 * That is shop staff, the customer of the order, and guests who use the link with their order key or the order
		 * tracking page.
		 *
		 * @param WC_Abstract_Order $order The order.
		 *
		 * @return bool
		 */
		protected function can_view_tracking($order)
		{
			$can_view = current_user_can('edit_shop_order', $order->get_id()) || $order->get_id() === $this->tracked_order_id;

			// A refund has no customer and no key
			if (!$can_view && $order instanceof WC_Order) {
				$key = isset($_GET['key']) ? wc_clean(wp_unslash($_GET['key'])) : '';

				// Orders of guests have 0 as the customer, just like visitors who are not logged in
				$can_view = (is_user_logged_in() && (int)$order->get_customer_id() === get_current_user_id()) ||
					(is_string($key) && $key !== '' && $order->key_is_valid($key));
			}

			// For shops that use the shortcodes where there is no visitor, like in emails
			return (bool)apply_filters('pr_shipping_dhl_show_tracking', $can_view, $order);
		}

		/**
		 * Saves the tracking items array to post_meta.
		 *
		 * @param int $order_id Order ID
		 * @param array $tracking_items List of tracking item
		 *
		 * @return void
		 */
		public function save_dhl_label_tracking($order_id, $tracking_items)
		{

			$this->update_dhl_label_tracking($order_id, $tracking_items);

			$tracking_details = array(
				'carrier' => $this->carrier,
				'tracking_number' => $tracking_items['tracking_number'],
				'ship_date' => date("Y-m-d", time())
			);

			// Primarily added for "Advanced Tracking" plugin integration
			do_action('pr_save_dhl_label_tracking', $order_id, $tracking_details);
		}

		/**
		 * Changes the saved label info of an order, when the shipment itself stays the same.
		 *
		 * @param int $order_id Order ID
		 * @param array $tracking_items The label info
		 *
		 * @return void
		 */
		public function update_dhl_label_tracking($order_id, $tracking_items)
		{
			if (isset($tracking_items['label_path']) && validate_file($tracking_items['label_path']) === 2) {
				$tracking_items['label_path'] = wp_slash($tracking_items['label_path']);
			}

			update_post_meta($order_id, '_pr_shipment_dhl_label_tracking', $tracking_items);
		}

		/*
	 * Gets all tracking items fron the post meta array for an order
	 *
	 * @param int  $order_id  Order ID
	 *
	 * @return tracking items
	 */
		public function get_dhl_label_tracking($order_id)
		{
			return get_post_meta($order_id, '_pr_shipment_dhl_label_tracking', true);
		}

		/**
		 * Delete the tracking items array to post_meta.
		 *
		 * @param int $order_id Order ID
		 *
		 * @return void
		 */
		public function delete_dhl_label_tracking($order_id)
		{
			delete_post_meta($order_id, '_pr_shipment_dhl_label_tracking');

			do_action('pr_delete_dhl_label_tracking', $order_id);
		}

		/**
		 * Saves the label items array to post_meta.
		 *
		 * @param int $order_id Order ID
		 * @param array $tracking_items List of tracking item
		 *
		 * @return void
		 */
		public function save_dhl_label_items($order_id, $tracking_items)
		{
			update_post_meta($order_id, '_pr_shipment_dhl_label_items', $tracking_items);
		}

		/*
	 * Gets all label items fron the post meta array for an order
	 *
	 * @param int  $order_id  Order ID
	 *
	 * @return label items
	 */
		public function get_dhl_label_items($order_id)
		{
			return get_post_meta($order_id, '_pr_shipment_dhl_label_items', true);
		}

		/*
	 * Save default fields, used by bulk create label
	 *
	 * @param int  $order_id  Order ID
	 *
	 * @return default label items
	 */
		protected function save_default_dhl_label_items($order_id)
		{
			$dhl_label_items = $this->get_dhl_label_items($order_id);

			if (empty($dhl_label_items)) {
				$dhl_label_items = array();
			}

			if (empty($dhl_label_items['pr_dhl_weight'])) {
				// Set default weight
				$dhl_label_items['pr_dhl_weight'] = $this->calculate_order_weight($order_id);
			}

			if (empty($dhl_label_items['pr_dhl_product'])) {
				// Set default DHL product
				$dhl_label_items['pr_dhl_product'] = $this->get_default_dhl_product($order_id);
			}

			// Save default items
			$this->save_dhl_label_items($order_id, $dhl_label_items);
		}

		protected function get_default_dhl_product($order_id)
		{
			// $this->shipping_dhl_settings = PR_DHL()->get_shipping_dhl_settings();
			if ($this->is_shipping_domestic($order_id)) {
				return $this->shipping_dhl_settings['dhl_default_product_dom'];
			} else {
				return $this->shipping_dhl_settings['dhl_default_product_int'];
			}
		}

		protected function calculate_order_weight($order_id)
		{

			$total_weight = 0;
			$order = wc_get_order($order_id);

			if (false === $order) {
				return apply_filters('pr_shipping_dhl_order_weight', $total_weight, $order_id);
			}

			$ordered_items = $order->get_items();

			if (is_array($ordered_items) && count($ordered_items) > 0) {

				foreach ($ordered_items as $key => $item) {

					if (!empty($item['variation_id'])) {
						$product = wc_get_product($item['variation_id']);
					} else {
						$product = wc_get_product($item['product_id']);
					}

					if ($product) {
						$product_weight = $product->get_weight();
						if ($product_weight) {
							$total_weight += ($item['qty'] * $product_weight);
						}
					}
				}
			}

			if (!empty($this->shipping_dhl_settings['dhl_add_weight'])) {
				// The setting is text, and shops can enter it with a decimal comma
				$add_weight = (float)str_replace(',', '.', $this->shipping_dhl_settings['dhl_add_weight']);

				if ($this->shipping_dhl_settings['dhl_add_weight_type'] == 'absolute') {
					$total_weight += $add_weight;
				} elseif ($this->shipping_dhl_settings['dhl_add_weight_type'] == 'percentage') {
					$total_weight += $total_weight * ($add_weight / 100);
				}
			}

			return apply_filters('pr_shipping_dhl_order_weight', $total_weight, $order_id);
		}

		protected function is_shipping_domestic($order_id)
		{
			$order = wc_get_order($order_id);
			$shipping_address = $order->get_address('shipping');
			$shipping_country = $shipping_address['country'];

			if (PR_DHL()->is_shipping_domestic($shipping_country)) {
				return true;
			} else {
				return false;
			}
		}

		protected function is_crossborder_shipment($order_id)
		{
			$order = wc_get_order($order_id);
			$shipping_address = $order->get_address('shipping');
			$shipping_country = $shipping_address['country'];

			if (PR_DHL()->is_crossborder_shipment($shipping_country)) {
				return true;
			} else {
				return false;
			}
		}

		// This function gathers all of the data from WC to send to DHL API
		protected function get_label_args($order_id)
		{

			$dhl_label_items = $this->get_dhl_label_items($order_id);

			// Get settings from child implementation
			$args = $this->get_label_args_settings($order_id, $dhl_label_items);

			$order = wc_get_order($order_id);
			// Get DHL service product
			$args['order_details']['dhl_product'] = $dhl_label_items['pr_dhl_product'];
			// $args['order_details']['duties'] = $dhl_label_items['shipping_dhl_duties'];
			$args['order_details']['weight'] = $dhl_label_items['pr_dhl_weight'];

			// Get WC specific details; order id, currency, units of measure, COD amount (if COD used)
			$args['order_details']['order_id'] = $order_id;
			$args['wc_order_id'] = $order_id;
			// $args['order_details']['currency'] = get_woocommerce_currency();
			$args['order_details']['currency'] = $this->get_wc_currency($order_id);
			$weight_units = get_option('woocommerce_weight_unit');

			switch ($weight_units) {
				case 'lbs':
					$args['order_details']['weightUom'] = 'lb';
					break;
				default:
					$args['order_details']['weightUom'] = $weight_units;
					break;
			}

			$args['order_details']['dimUom'] = get_option('woocommerce_dimension_unit');

			if ($this->is_cod_payment_method($order_id)) {
				$args['order_details']['cod_value'] = $order->get_total();
			}

			// calculate the additional fee
			$additional_fees = 0;
			if (count($order->get_fees()) > 0) {
				foreach ($order->get_fees() as $fee) {

					if (defined('WOOCOMMERCE_VERSION') && version_compare(WOOCOMMERCE_VERSION, '3.0.0', '>=')) {

						$additional_fees += floatval($fee->get_total());
					} else {

						$additional_fees += floatval($fee['line_total']);
					}
				}
			}

			$args['order_details']['additional_fee'] = $additional_fees;

			if (defined('WOOCOMMERCE_VERSION') && version_compare(WOOCOMMERCE_VERSION, '3.0.0', '>=')) {

				$args['order_details']['shipping_fee'] = $order->get_shipping_total();
			} else {

				$args['order_details']['shipping_fee'] = $order->get_total_shipping();
			}


			$args['order_details']['total_value'] = $order->get_total();

			// Get address related information
			$billing_address = $order->get_address();
			$shipping_address = $order->get_address('shipping');

			// If DHL requires a city code for specific destinations, normalise it here
			/*if (
				isset($shipping_address['country'], $shipping_address['city']) &&
				$shipping_address['country'] === 'CA' &&
				is_string($shipping_address['city'])
			) {
				// Map of Canadian cities to their DHL city codes
				$canadian_city_codes_file = __DIR__ . '/../states/canada.php';
				if (file_exists($canadian_city_codes_file)) {
					$canadian_city_codes = include $canadian_city_codes_file;
				} else {
					$canadian_city_codes = array();
				}

				$city_trimmed = trim($shipping_address['city']);

				// Check if the city exists in our mapping (case-insensitive)
				foreach ($canadian_city_codes as $city_name => $city_code) {
					if (strcasecmp($city_trimmed, $city_name) === 0) {
						$shipping_address['city'] = $city_code;
						break;
					}
				}
			}*/

			// If shipping phone number doesn't exist, try to get billing phone number
			if (empty($shipping_address['phone']) && !empty($billing_address['phone'])) {
				$shipping_address['phone'] = $billing_address['phone'];
			}

			// If shipping email doesn't exist, try to get billing email
			if (empty($shipping_address['email']) && !empty($billing_address['email'])) {
				$shipping_address['email'] = $billing_address['email'];
			}

			// Merge first and last name into "name"
			$shipping_address['name'] = '';
			if (isset($shipping_address['first_name'])) {
				$shipping_address['name'] = $shipping_address['first_name'];
				// unset( $shipping_address['first_name'] );
			}

			if (isset($shipping_address['last_name'])) {
				if (!empty($shipping_address['name'])) {
					$shipping_address['name'] .= ' ';
				}

				$shipping_address['name'] .= $shipping_address['last_name'];
				// unset( $shipping_address['last_name'] );
			}

			// If not USA, Canada, or Australia, then change state from ISO code to name
			if ($shipping_address['country'] != 'US' && $shipping_address['country'] != 'CA' && $shipping_address['country'] != 'AU') {
				// Get all states for a country
				$states = WC()->countries->get_states($shipping_address['country']);

				// If the state is empty, it was entered as free text
				if (!empty($states) && !empty($shipping_address['state'])) {
					// Change the state to be the name and not the code
					$shipping_address['state'] = $states[$shipping_address['state']];

					// Remove anything in parentheses (e.g. TH)
					$ind = strpos($shipping_address['state'], " (");
					if (false !== $ind) {
						$shipping_address['state'] = substr($shipping_address['state'], 0, $ind);
					}
				}
			}

			// Check if post number exists then send over
			if ($shipping_dhl_postnum = get_post_meta($order_id, '_shipping_dhl_postnum', true)) {
				$shipping_address['dhl_postnum'] = $shipping_dhl_postnum;
			}

			$args['shipping_address'] = $shipping_address;

			// Get order item specific data
			$ordered_items = $order->get_items();
			$args['items'] = array();
			// Sum value of ordered items
			$args['order_details']['items_value'] = 0;
			foreach ($ordered_items as $key => $item) {
				// Reset array
				$new_item = array();

				$new_item['qty'] = $item['qty'];
				// Get 1 item value not total items, based on ordered items in case currency is different that set product price
				$new_item['item_value'] = ($item['line_total'] / $item['qty']);

				$product = wc_get_product($item['product_id']);

				// If product does not exist (i.e. was deleted) OR is virtual, skip it
				if (empty($product) || $product->is_virtual()) {
					continue;
				}

				$country_value = get_post_meta($item['product_id'], '_dhl_manufacture_country', true);
				if (!empty($country_value)) {
					$new_item['origin'] = $country_value;
				}

				$hs_code = get_post_meta($item['product_id'], '_dhl_hs_code', true);
				if (!empty($hs_code)) {
					$new_item['hs_code'] = $hs_code;
				}

				$new_item['item_description'] = $product->get_title();
				// $new_item['line_total'] = $item['line_total'];

				if (!empty($item['variation_id'])) {
					$product_variation = wc_get_product($item['variation_id']);

					// If product variation does not exist (i.e. was deleted) OR is virtual, skip it
					if (empty($product_variation) || $product_variation->is_virtual()) {
						continue;
					}

					// place 'sku' in a variable before validating using 'empty' to be compatible with PHP v5.4
					$product_sku = $product_variation->get_sku();
					// Ensure id is string and not int
					$new_item['product_id'] = intval($item['variation_id']);
					$new_item['sku'] = empty($product_sku) ? strval($item['variation_id']) : $product_sku;

					// If value is empty due to discounts, set variation price instead
					if (empty($new_item['item_value'])) {
						$new_item['item_value'] = $product_variation->get_price();
					}

					$new_item['item_weight'] = $product_variation->get_weight();

					$product_attribute = wc_get_product_variation_attributes($item['variation_id']);
					$new_item['item_description'] .= ' : ' . current($product_attribute);
				} else {
					// place 'sku' in a variable before validating using 'empty' to be compatible with PHP v5.4
					$product_sku = $product->get_sku();
					// Ensure id is string and not int
					$new_item['product_id'] = intval($item['product_id']);
					$new_item['sku'] = empty($product_sku) ? strval($item['product_id']) : $product_sku;

					// If value is empty due to discounts, set product price instead
					if (empty($new_item['item_value'])) {
						$new_item['item_value'] = $product->get_price();
					}

					$new_item['item_weight'] = $product->get_weight();
				}

				$new_item += $this->get_label_item_args($item['product_id'], $args);
				// if( ! empty( $product->post->post_excerpt ) ) {
				// 	$new_item['item_description'] = $product->post->post_excerpt;
				// } elseif ( ! empty( $product->post->post_content ) ) {
				// 	$new_item['item_description'] = $product->post->post_content;
				// }

				// Only sum the items that are in the package, with the same value as DHL gets for the item itself
				$args['order_details']['items_value'] += floatval($new_item['item_value']) * $new_item['qty'];

				array_push($args['items'], $new_item);
			}

			return $args;
		}

		abstract protected function get_label_args_settings($order_id, $dhl_label_items);

		protected function delete_label_args($order_id)
		{
			return $this->get_dhl_label_tracking($order_id);
		}

		// Pass args by reference to modify DG if needed
		protected function get_label_item_args($product_id, &$args)
		{
			$new_item = array();
			return $new_item;
		}

		protected function is_cod_payment_method($order_id)
		{
			$is_code = false;
			$order = wc_get_order($order_id);
			// WC 3.0 comaptibilty
			if (defined('WOOCOMMERCE_VERSION') && version_compare(WOOCOMMERCE_VERSION, '3.0', '>=')) {
				$payment_method = $order->get_payment_method();
				if ($payment_method == 'cod') {
					$is_code = true;
				}
			} else {
				if (isset($order->payment_method) && ($order->payment_method == 'cod')) {
					$is_code = true;
				}
			}

			return $is_code;
		}

		protected function get_wc_currency($order_id)
		{
			$order = wc_get_order($order_id);
			// WC 3.0 comaptibilty
			if (defined('WOOCOMMERCE_VERSION') && version_compare(WOOCOMMERCE_VERSION, '3.0', '>=')) {
				$order_currency = $order->get_currency();
			} else {
				$order_currency = $order->get_order_currency();
			}
			return $order_currency;
		}

		/**
		 * Prevents data being copied to subscription renewals
		 */
		public function woocommerce_subscriptions_renewal_order_meta_query($order_meta_query)
		{
			$order_meta_query .= " AND `meta_key` NOT IN ( '_pr_shipment_dhl_label_tracking', '_pr_shipment_dhl_pending_shipment', '_pr_shipment_dhl_manifest_request', '_pr_shipment_dhl_handover_note' )";

			return $order_meta_query;
		}

		/**
		 * Bulk functions
		 */
		public function add_order_bulk_actions()
		{
			global $post_type, $post_status;

			if ($post_type === 'shop_order' && $post_status !== 'trash') :

				?>
				<script type="text/javascript">
					jQuery(document).ready(function($) {
						$('select[name^=action]').append(
							<?php $index = count($actions = $this->get_bulk_actions()); ?> <?php foreach ($actions as $action => $name) : ?> $('<option>').val('<?php echo esc_js($action); ?>').text('<?php echo esc_js($name); ?>') <?php --$index; ?> <?php if ($index) {
								echo ',';
							} ?> <?php endforeach; ?>
						);
					});
				</script>
			<?php

			endif;
		}

		public function process_orders_bulk_actions()
		{
			global $typenow;
			$array_messages = array('msg_user_id' => get_current_user_id());

			if ('shop_order' === $typenow) {

				// Get the bulk action
				$wp_list_table = _get_list_table('WP_Posts_List_Table');
				$action = $wp_list_table->current_action();
				$order_ids = array();

				if (!$action || !array_key_exists($action, $this->get_bulk_actions())) {
					return;
				}

				// "load-edit.php" fires BEFORE WordPress checks the user's capability and the
				// "bulk-posts" nonce of the orders list, so both must be checked here.
				if (!current_user_can('edit_shop_orders')) {
					wp_die(esc_html__('You are not allowed to perform DHL actions on orders.', 'dhl-for-woocommerce'), '', array('response' => 403));
				}

				check_admin_referer('bulk-posts');

				// Make sure order IDs are submitted
				if (isset($_REQUEST['post'])) {
					$order_ids = array_map('absint', (array)$_REQUEST['post']);
				}

				foreach ($order_ids as $order_id) {
					if (!current_user_can('edit_shop_order', $order_id)) {
						wp_die(esc_html__('You are not allowed to edit one or more of the selected orders.', 'dhl-for-woocommerce'), '', array('response' => 403));
					}
				}

				$orders_count = count($order_ids);

				$message = $this->validate_bulk_actions($action, $order_ids);
				if (!empty($message)) {
					array_push($array_messages, array(
						'message' => $message,
						'type' => 'error',
					));
				} else {
					try {
						$array_messages += $this->process_bulk_actions($action, $order_ids, $orders_count);
					} catch (Exception $e) {
						array_push($array_messages, array(
							'message' => $e->getMessage(),
							'type' => 'error',
						));
					}
				}

				/* @see render_messages() */
				// update_option( '_pr_dhl_bulk_action_confirmation', array( get_current_user_id() => $message, 'is_error' => $is_error ) );
				update_option('_pr_dhl_bulk_action_confirmation', $array_messages);
			}
		}

		/**
		 * Display messages on order view screen
		 */
		public function render_messages($current_screen = null)
		{
			if (!$current_screen instanceof WP_Screen) {
				$current_screen = get_current_screen();
			}

			if (isset($current_screen->id) && in_array($current_screen->id, array('shop_order', 'edit-shop_order'), true)) {

				$bulk_action_message_opt = get_option('_pr_dhl_bulk_action_confirmation');

				if (($bulk_action_message_opt) && is_array($bulk_action_message_opt)) {

					// $user_id = key( $bulk_action_message_opt );
					// remove first element from array and verify if it is the user id
					$user_id = array_shift($bulk_action_message_opt);
					if (get_current_user_id() !== (int)$user_id) {
						return;
					}

					foreach ($bulk_action_message_opt as $key => $value) {
						$type = wp_kses_post($value['type']);

						switch ($type) {
							case 'error':
								echo '<div class="notice notice-error"><ul><li>' . wp_kses_post($value['message']) . '</li></ul></div>';
								break;
							case 'success':
								echo '<div class="notice notice-success"><ul><li><strong>' . wp_kses_post($value['message']) . '</strong></li></ul></div>';
								break;
							default:
								echo '<div class="notice notice-warning"><ul><li><strong>' . wp_kses_post($value['message']) . '</strong></li></ul></div>';
						}
					}

					delete_option('_pr_dhl_bulk_action_confirmation');
				}
			}
		}


		abstract public function get_bulk_actions();

		public function validate_bulk_actions($action, $order_ids)
		{
			return '';
		}

		public function process_bulk_actions($action, $order_ids, $orders_count, $dhl_force_product = false, $is_force_product_dom = false)
		{
			$label_count = 0;
			$merge_files = array();
			$array_messages = array();

			if ('pr_dhl_create_labels' === $action) {

				foreach ($order_ids as $order_id) {
					$order = wc_get_order($order_id);

					try {
						// Create label if one has not been created before
						if (empty($label_tracking_info = $this->get_dhl_label_tracking($order_id))) {

							$this->save_default_dhl_label_items($order_id);

							// $dhl_label_items = $this->get_dhl_label_items( $order_id );

							// Gather args for DHL API call
							$args = $this->get_label_args($order_id);

							// Force the use of this DHL Product for all bulk label creation
							if ($dhl_force_product) {

								// If forced product is domestic AND order is domestic
								if ($is_force_product_dom && $this->is_shipping_domestic($order_id)) {
									$args['order_details']['dhl_product'] = $dhl_force_product;
								}

								// If forced product is international AND order is international
								if (!$is_force_product_dom && !$this->is_shipping_domestic($order_id)) {
									$args['order_details']['dhl_product'] = $dhl_force_product;
								}
							}

							// Allow settings to override saved order data, ONLY for bulk action
							$args = $this->get_bulk_settings_override($args);

							// Allow third parties to modify the args to the DHL APIs
							$args = apply_filters('pr_shipping_dhl_label_args', $args, $order_id);

							$dhl_obj = PR_DHL()->get_dhl_factory();
							$label_tracking_info = $dhl_obj->get_dhl_label($args);

							$this->save_dhl_label_tracking($order_id, $label_tracking_info);
							$tracking_note = $this->get_tracking_note($order_id);

							$tracking_note_type = $this->get_tracking_note_type();
							$tracking_note_type = empty($tracking_note_type) ? 0 : 1;
							// $label_url = $label_tracking_info['label_url'];

							$order->add_order_note($tracking_note, $tracking_note_type, true);

							++$label_count;

							$array_messages[] = array(
								'message' => sprintf(__('Order #%s: DHL label Created', 'smart-send-shipping'), $order->get_order_number()),
								'type' => 'success',
							);

							do_action('pr_shipping_dhl_label_created', $order_id);
						}

						$label_path = isset($label_tracking_info['label_path']) ? PR_DHL()->get_dhl_label_path($label_tracking_info['label_path']) : '';

						if ($label_path !== '') {
							array_push($merge_files, $label_path);
						}
					} catch (Exception $e) {
						$array_messages[] = array(
							'message' => sprintf(__('Order #%s: %s', 'smart-send-shipping'), $order->get_order_number(), $e->getMessage()),
							'type' => 'error',
						);
					}
				}

				try {

					$file_bulk = $this->merge_label_files($merge_files);

					// $message = sprintf( __( 'DHL label created for %1$s out of %2$s selected order(s).', 'dhl-for-woocommerce' ), $label_count , sizeof($order_ids) );

					if (file_exists($file_bulk['file_bulk_path'])) {
						// $message .= sprintf( __( ' - %sdownload labels file%s', 'dhl-for-woocommerce' ), '<a href="' . $file_bulk['file_bulk_url'] . '" target="_blank">', '</a>' );

						// We're saving the bulk file path temporarily and access it later during the download process.
						// This information expires in 3 minutes (180 seconds), just enough for the user to see the
						// displayed link and click it if he or she wishes to download the bulk labels
						set_transient('_dhl_bulk_download_labels_file_' . get_current_user_id(), $file_bulk['file_bulk_path'], 180);

						// Construct URL pointing to the download label endpoint (with bulk param):
						$bulk_download_label_url = $this->generate_download_url('/' . self::DHL_DOWNLOAD_ENDPOINT . '/bulk');

						$array_messages[] = array(
							'message' => wp_sprintf(__('Bulk DHL labels file created - %sdownload file%s', 'dhl-for-woocommerce'), '<a href="' . $bulk_download_label_url . '" download>', '</a>'),
							'type' => 'success',
						);
					} else {
						$array_messages[] = array(
							'message' => __('Could not create bulk DHL label file, download individually.', 'dhl-for-woocommerce'),
							'type' => 'error',
						);
					}
				} catch (Exception $e) {
					$array_messages[] = array(
						'message' => $e->getMessage(),
						'type' => 'error',
					);
				}
			}

			return $array_messages;
		}

		/**
		 * Generates the download label URL
		 *
		 * @param string $endpoint_path
		 * @return string - The download URL for the label
		 */
		public function generate_download_url($endpoint_path)
		{

			// If we get a different URL addresses from the General settings then we're going to
			// construct the expected endpoint url for the download label feature manually
			if (site_url() != home_url()) {

				// You can use home_url() here as well, it really doesn't matter
				// as we're only after for the "scheme" and "host" info.
				$result = parse_url(site_url());

				if (!empty($result['scheme']) && !empty($result['host'])) {
					return $result['scheme'] . '://' . $result['host'] . $endpoint_path;
				}
			}

			// Defaults to the "Site Address URL" from the general settings along
			// with the the custom endpoint path (with parameters)
			return home_url($endpoint_path);
		}

		protected function get_bulk_settings_override($args)
		{
			return $args;
		}

		protected function merge_label_files($files)
		{

			if (empty($files)) {
				throw new Exception(__('There are no files to merge.', 'dhl-for-woocommerce'));
			}

			if (!empty($files[0])) {
				$base_ext = pathinfo($files[0], PATHINFO_EXTENSION);
			} else {
				throw new Exception(__('The first file is empty.', 'dhl-for-woocommerce'));
			}

			if (method_exists($this, 'merge_label_files_' . $base_ext)) {
				return call_user_func(array($this, 'merge_label_files_' . $base_ext), $files);
			} else {
				throw new Exception(__('File format not supported.', 'dhl-for-woocommerce'));
			}
		}

		protected function merge_label_files_pdf($files)
		{

			if (empty($files)) {
				throw new Exception(__('There are no files to merge.', 'dhl-for-woocommerce'));
			}

			$loader = PR_DHL_Libraryloader::instance();
			$pdfMerger = $loader->get_pdf_merger();

			if ($pdfMerger === null) {

				throw new Exception(__('Library conflict, could not merge PDF files. Please download PDF files individually.', 'dhl-for-woocommerce'));
			}

			foreach ($files as $key => $value) {

				if (!file_exists($value)) {
					// throw new Exception( __('File does not exist', 'dhl-for-woocommerce') );
					continue;
				}

				$ext = pathinfo($value, PATHINFO_EXTENSION);
				// if ( strncasecmp('pdf', $ext, strlen($ext) ) == 0 ) {
				if (stripos($ext, 'pdf') === false) {
					throw new Exception(__('Not all the file formats are the same.', 'dhl-for-woocommerce'));
				}

				$pdfMerger->addPDF($value, 'all');
			}

			$filename = 'dhl-label-bulk-' . time() . '.pdf';
			$file_bulk_path = PR_DHL()->get_dhl_label_folder_dir() . $filename;
			$file_bulk_url = PR_DHL()->get_dhl_label_folder_url() . $filename;
			$pdfMerger->merge('file', $file_bulk_path);

			return array('file_bulk_path' => $file_bulk_path, 'file_bulk_url' => $file_bulk_url);
		}

		/**
		 * Creates a custom endpoint to download the label
		 */
		public function add_download_label_endpoint()
		{
			add_rewrite_endpoint(self::DHL_DOWNLOAD_ENDPOINT, EP_ROOT);

			//Flush permalink if it is not flushed yet.
			if (!get_option('dhl_permalinks_flushed')) {
				flush_rewrite_rules();
				update_option('dhl_permalinks_flushed', 1);
			}
		}

		/**
		 * Processes the download label request
		 *
		 * @return void
		 */
		public function process_download_label()
		{
			global $wp_query;

			if (!current_user_can('edit_shop_orders')) {
				return;
			}

			if (!isset($wp_query->query_vars[self::DHL_DOWNLOAD_ENDPOINT])) {
				return;
			}

			// If we fail to add the "DHL_DOWNLOAD_ENDPOINT" then we bail, otherwise, we
			// will continue with the process below.
			$endpoint_param = $wp_query->query_vars[self::DHL_DOWNLOAD_ENDPOINT];
			if (!isset($endpoint_param)) {
				return;
			}

			$array_messages = get_option('_pr_dhl_bulk_action_confirmation');
			if (empty($array_messages) || !is_array($array_messages)) {
				$array_messages = array('msg_user_id' => get_current_user_id());
			}

			if ($endpoint_param == 'bulk') {

				$bulk_file_path = get_transient('_dhl_bulk_download_labels_file_' . get_current_user_id());

				if (false == $this->download_label($bulk_file_path)) {
					array_push($array_messages, array(
						'message' => __('There are currently no bulk DHL label file to download or the download link for the bulk DHL label file has already expired. Please try again.', 'dhl-for-woocommerce'),
						'type' => 'error'
					));
				}

				$redirect_url = admin_url('edit.php?post_type=shop_order');
			} else {
				$order_id = $endpoint_param;

				// Get tracking info if it exists
				$label_tracking_info = $this->get_dhl_label_tracking($order_id);
				// Check whether the label has already been created or not
				if (empty($label_tracking_info)) {
					return;
				}

				$label_path = isset($label_tracking_info['label_path']) ? PR_DHL()->get_dhl_label_path($label_tracking_info['label_path']) : '';

				if (false == $this->download_label($label_path)) {
					array_push($array_messages, array(
						'message' => __('Unable to download file. Label appears to be invalid or is missing. Use "Reprint from DHL" in the order to get the label again.', 'dhl-for-woocommerce'),
						'type' => 'error'
					));
				}

				$redirect_url = admin_url('post.php?post=' . $order_id . '&action=edit');
			}

			update_option('_pr_dhl_bulk_action_confirmation', $array_messages);

			// If there are errors redirect to the shop_orders and display error
			if ($this->has_error_message($array_messages)) {
				wp_redirect(remove_query_arg(array('_wp_http_referer', '_wpnonce'), $redirect_url));
				exit;
			}
		}

		/**
		 * Checks whether the current "messages" collection has an
		 * error message waiting to be rendered.
		 *
		 * @param array $messages
		 * @return boolean
		 */
		protected function has_error_message($messages)
		{
			$has_error = false;

			foreach ($messages as $key => $value) {
				if ($value['type'] == 'error') {
					$has_error = true;
					break;
				}
			}

			return $has_error;
		}

		/**
		 * Downloads the generated label file
		 *
		 * @param string $file_path
		 * @return boolean|void
		 */
		protected function download_label($file_path)
		{
			if (!empty($file_path) && is_string($file_path) && file_exists($file_path)) {
				// Check if buffer exists, then flush any buffered output to prevent it from being included in the file's content
				if (ob_get_contents()) {
					ob_clean();
				}

				$filename = basename($file_path);

				header('Content-Description: File Transfer');
				header('Content-Type: application/octet-stream');
				header('Content-Disposition: attachment; filename="' . $filename . '"');
				header('Expires: 0');
				header('Cache-Control: must-revalidate');
				header('Pragma: public');
				header('Content-Length: ' . filesize($file_path));

				readfile($file_path);
				exit;
			} else {
				return false;
			}
		}
	}

endif;
