<?php

if (!defined('ABSPATH')) {
	exit; // Exit if accessed directly
}

if (!class_exists('PR_DHL_WC_Pickup')) :

	/**
	 * The admin page for booking pickups by DHL.
	 */
	class PR_DHL_WC_Pickup
	{
		const PAGE = 'pr-dhl-pickup';

		const TYPE_DOMESTIC = 'domestic';

		const TYPE_INTERNATIONAL = 'international';

		/**
		 * The origins that DHL accepts pickup requests from, with the types of shipments.
		 */
		const TYPES = array(
			'AU' => array(self::TYPE_INTERNATIONAL),
			'CN' => array(self::TYPE_INTERNATIONAL),
			'IN' => array(self::TYPE_INTERNATIONAL),
			'MY' => array(self::TYPE_INTERNATIONAL, self::TYPE_DOMESTIC),
			'TH' => array(self::TYPE_INTERNATIONAL, self::TYPE_DOMESTIC),
			'VN' => array(self::TYPE_DOMESTIC),
		);

		/**
		 * The origins for which a pickup can be booked without a date.
		 */
		const ORIGINS_WITHOUT_DATE = array('CN', 'IN');

		/**
		 * For how many seconds the same pickup cannot be booked again.
		 */
		const BUSY_TIMEOUT = 90;

		/**
		 * The order class, which holds the label info of the orders.
		 *
		 * @var PR_DHL_WC_Order_eCS_Asia
		 */
		protected $orders;

		/**
		 * The submitted values, to show them again after an error.
		 *
		 * @var array
		 */
		protected $submitted = array();

		/**
		 * The error of the submitted form, as HTML.
		 *
		 * @var string
		 */
		protected $error = '';

		/**
		 * @param PR_DHL_WC_Order_eCS_Asia $orders The order class.
		 */
		public function __construct($orders)
		{
			$this->orders = $orders;

			add_action('admin_menu', array($this, 'add_page'), 60);
		}

		/**
		 * Retrieves the types of shipments that DHL can pick up from this shop.
		 *
		 * @return string[] The types, empty if there are none.
		 */
		public static function get_types()
		{
			$country = PR_DHL()->get_base_country();

			return isset(self::TYPES[$country]) ? self::TYPES[$country] : array();
		}

		public function add_page()
		{
			if (empty(self::get_types())) {
				return;
			}

			$hook = add_submenu_page(
				'woocommerce',
				__('DHL Pickup', 'dhl-for-woocommerce'),
				__('DHL Pickup', 'dhl-for-woocommerce'),
				'edit_shop_orders',
				self::PAGE,
				array($this, 'render')
			);

			if ($hook) {
				add_action('load-' . $hook, array($this, 'process'));
			}
		}

		/**
		 * Checks whether one pickup can be booked for a selection of orders.
		 *
		 * @param int[] $order_ids The order IDs.
		 *
		 * @return string The error, empty if there is none.
		 */
		public function validate_orders($order_ids)
		{
			$types = array();
			$handover_ids = array();

			foreach ($order_ids as $order_id) {

				$label_info = $this->orders->get_dhl_label_tracking($order_id);

				if (empty($label_info)) {
					return __('One or more orders do not have a DHL label. Please create the labels before you request a pickup.', 'dhl-for-woocommerce');
				}

				$type = $this->get_order_type($order_id);
				$types[$type] = true;

				if ($type === self::TYPE_INTERNATIONAL) {

					if (empty($label_info['closed_out']) && !get_post_meta($order_id, '_pr_shipment_dhl_handover_note', true)) {
						return __('One or more international orders are not closed out yet. Please use "DHL Close Out Selected" before you request a pickup.', 'dhl-for-woocommerce');
					}

					$handover_ids[isset($label_info['handover_id']) ? (string)$label_info['handover_id'] : ''] = true;
				}
			}

			if (count($types) > 1) {
				return __('Please request a pickup for domestic and international orders separately.', 'dhl-for-woocommerce');
			}

			if (!in_array(key($types), self::get_types(), true)) {
				return __('DHL does not offer pickup requests for these shipments from your country.', 'dhl-for-woocommerce');
			}

			if (count($handover_ids) > 1) {
				return __('The selected orders were closed out separately. Please request one pickup for each close out.', 'dhl-for-woocommerce');
			}

			return '';
		}

		/**
		 * Opens the form for a selection of orders, and ends the current request.
		 *
		 * @param int[] $order_ids The order IDs.
		 */
		public function open_form($order_ids)
		{
			$selection = wp_generate_password(12, false);
			set_transient($this->get_selection_key($selection), array_map('intval', array_values($order_ids)), DAY_IN_SECONDS);

			// Not wp_safe_redirect(), which refuses the admin when it is on another domain than the site
			wp_redirect($this->get_url(array('selection' => $selection)));
			exit;
		}

		protected function get_url($args = array())
		{
			return add_query_arg(array('page' => self::PAGE) + $args, admin_url('admin.php'));
		}

		protected function get_selection_key($selection)
		{
			return 'pr_dhl_pickup_' . get_current_user_id() . '_' . $selection;
		}

		protected function get_result_key()
		{
			return 'pr_dhl_pickup_result_' . get_current_user_id();
		}

		/**
		 * Retrieves the ID of the selection of orders that the form was opened for.
		 *
		 * @return string The ID, empty if the form was opened without orders.
		 */
		protected function get_selection()
		{
			$selection = isset($_REQUEST['selection']) ? wc_clean(wp_unslash($_REQUEST['selection'])) : '';

			return is_string($selection) && preg_match('/^[A-Za-z0-9]{12}\z/', $selection) ? $selection : '';
		}

		/**
		 * Retrieves the orders that the form was opened for.
		 *
		 * @return int[] The order IDs, empty if the form was opened without orders.
		 *
		 * @throws Exception If the selection has expired.
		 */
		protected function get_selected_orders()
		{
			$selection = $this->get_selection();

			if ($selection === '') {
				return array();
			}

			$order_ids = get_transient($this->get_selection_key($selection));

			if (empty($order_ids) || !is_array($order_ids)) {
				throw new Exception(__('The selection of orders has expired. Please select the orders again.', 'dhl-for-woocommerce'));
			}

			return $order_ids;
		}

		protected function get_order_type($order_id)
		{
			$order = wc_get_order($order_id);
			$address = $order ? $order->get_address('shipping') : array();
			$country = isset($address['country']) ? $address['country'] : '';

			return PR_DHL()->is_crossborder_shipment($country) ? self::TYPE_INTERNATIONAL : self::TYPE_DOMESTIC;
		}

		/**
		 * Retrieves the type of shipments that the form is for.
		 *
		 * @param int[] $order_ids The selected orders.
		 *
		 * @return string The type.
		 */
		protected function get_type($order_ids)
		{
			$types = self::get_types();

			if (!empty($order_ids)) {
				$type = $this->get_order_type($order_ids[0]);
			} else {
				$type = isset($_REQUEST['type']) && is_string($_REQUEST['type']) ? sanitize_key(wp_unslash($_REQUEST['type'])) : '';
			}

			return in_array($type, $types, true) ? $type : reset($types);
		}

		/**
		 * Retrieves the values that the form starts with.
		 *
		 * @param string $type The type of shipments.
		 * @param int[] $order_ids The selected orders.
		 *
		 * @return array The values, with the field names as keys.
		 */
		protected function get_default_values($type, $order_ids)
		{
			$settings = PR_DHL()->get_shipping_dhl_settings();
			$email = isset($settings['dhl_email']) ? (string)$settings['dhl_email'] : '';

			$values = array(
				'handover_id' => '',
				'date' => date('Y-m-d', strtotime(current_time('Y-m-d') . ' +1 day')),
				'start' => '',
				'end' => '',
				'period' => 'AM',
				'destination' => '',
				'instructions' => '',
				'unit_type' => 'Bag',
				'length' => '',
				'width' => '',
				'height' => '',
				'quantity' => $type === self::TYPE_DOMESTIC ? max(1, count($order_ids)) : 1,
				'weight' => '',
				'value' => '',
				'currency' => get_woocommerce_currency(),
				'email' => strlen($email) <= 50 ? $email : '',
			);

			if ($type === self::TYPE_DOMESTIC) {
				// Only international shipments have a handover ID already
				$values['handover_id'] = PR_DHL()->get_dhl_factory()->get_handover_id();
			}

			$weight = 0;
			$value = 0;
			$currencies = array();

			foreach ($order_ids as $order_id) {

				$label_info = $this->orders->get_dhl_label_tracking($order_id);
				$label_items = $this->orders->get_dhl_label_items($order_id);
				$order = wc_get_order($order_id);

				if ($type === self::TYPE_INTERNATIONAL && !empty($label_info['handover_id'])) {
					$values['handover_id'] = $label_info['handover_id'];
				}

				if (!empty($label_items['pr_dhl_weight'])) {
					$weight += (float)wc_get_weight(str_replace(',', '.', $label_items['pr_dhl_weight']), 'kg');
				}

				if ($order) {
					$value += (float)$order->get_total();
					$currencies[$order->get_currency()] = true;
				}
			}

			if ($weight > 0) {
				// Rounded up, so that light shipments do not become zero
				$values['weight'] = ceil(round($weight * 100, 4)) / 100;
			}

			// Amounts in different currencies cannot be added up
			if ($value > 0 && count($currencies) === 1) {
				$values['value'] = round($value, 2);
				$values['currency'] = key($currencies);
			}

			return $values;
		}

		/**
		 * Handles the submitted forms, before the page is shown.
		 */
		public function process()
		{
			if (empty($_POST['pr_dhl_pickup_task'])) {
				return;
			}

			check_admin_referer('pr-dhl-pickup');

			if (!current_user_can('edit_shop_orders')) {
				wp_die(esc_html__('You are not allowed to view this page.', 'dhl-for-woocommerce'), '', array('response' => 403));
			}

			$submitted = isset($_POST['pickup']) ? wc_clean(wp_unslash($_POST['pickup'])) : array();
			$this->submitted = array_map('trim', array_filter(is_array($submitted) ? $submitted : array(), 'is_string'));

			try {
				if ($_POST['pr_dhl_pickup_task'] === 'label') {
					$result = $this->get_pickup_label();
				} else {
					$result = $this->book_pickup();
				}
			} catch (Exception $e) {
				$this->error = $e->getMessage();
				return;
			}

			// Without the redirect, reloading the page would book the pickup again
			set_transient($this->get_result_key(), $result, HOUR_IN_SECONDS);
			wp_redirect($this->get_url());
			exit;
		}

		/**
		 * Books the pickup of the submitted form.
		 *
		 * @return array The result to show: a "message" and the "handover_id".
		 *
		 * @throws Exception
		 */
		protected function book_pickup()
		{
			$order_ids = $this->get_selected_orders();
			$handover_item = $this->get_handover_item($this->submitted, $this->get_type($order_ids));
			$busy_key = 'pr_dhl_pickup_busy_' . md5($handover_item['handoverID']);

			// A double click sends the form twice
			if (get_transient($busy_key)) {
				throw new Exception(__('This pickup was already sent to DHL a moment ago. Please open this page again to see the result.', 'dhl-for-woocommerce'));
			}

			set_transient($busy_key, 1, self::BUSY_TIMEOUT);

			try {
				$pickup = PR_DHL()->get_dhl_factory()->request_pickup($handover_item);
			} catch (Exception $e) {
				delete_transient($busy_key);
				throw $e;
			}

			$times = array();

			foreach ($pickup['windows'] as $window) {
				$times[] = $window['start'] . ' - ' . $window['end'];
			}

			$time = implode(', ', $times);

			if ($time === '') {
				$time = $pickup['date'] !== '' ? $pickup['date'] : (isset($handover_item['pickupDate']) ? $handover_item['pickupDate'] : '');
			}

			if ($time === '') {
				$time = __('time not given by DHL', 'dhl-for-woocommerce');
			}

			foreach ($order_ids as $order_id) {

				$label_info = $this->orders->get_dhl_label_tracking($order_id);
				$order = wc_get_order($order_id);

				if (!empty($label_info)) {
					$label_info['pickup'] = $time;
					$this->orders->update_dhl_label_tracking($order_id, $label_info);
				}

				if ($order) {
					$order->add_order_note(sprintf(
						__('DHL pickup booked: %1$s (handover ID %2$s)', 'dhl-for-woocommerce'),
						esc_html($time),
						esc_html($pickup['handover_id'])
					));
				}
			}

			return array(
				'message' => sprintf(
					__('DHL has accepted the pickup: %1$s. Handover ID: %2$s', 'dhl-for-woocommerce'),
					esc_html($time),
					esc_html($pickup['handover_id'])
				),
				'handover_id' => $pickup['handover_id'],
			);
		}

		/**
		 * Builds the pickup request from the submitted form.
		 *
		 * @param array $values The submitted values.
		 * @param string $type The type of shipments.
		 *
		 * @return array The handover item as DHL defines it.
		 *
		 * @throws Exception If something is missing or not valid.
		 */
		public function get_handover_item($values, $type)
		{
			$origin = PR_DHL()->get_base_country();
			$values += array_fill_keys(array(
				'handover_id', 'date', 'start', 'end', 'period', 'destination', 'instructions', 'unit_type',
				'length', 'width', 'height', 'quantity', 'weight', 'value', 'currency', 'email',
			), '');

			$item = array('handoverID' => $this->validate_handover_id($values['handover_id']));

			if ($type === self::TYPE_INTERNATIONAL) {
				$item['generateHandover'] = 'N';
			}

			// DHL only needs to know this from shops that can have both
			if (count(self::get_types()) > 1) {
				$item['shipmentType'] = $type === self::TYPE_DOMESTIC ? '1' : '2';
			}

			if ($values['email'] !== '') {

				if (!is_email($values['email']) || strlen($values['email']) > 50) {
					throw new Exception(__('Please enter a valid email address of at most 50 characters.', 'dhl-for-woocommerce'));
				}

				$item['notificationEmail'] = $values['email'];
			}

			if ($values['date'] !== '' || !in_array($origin, self::ORIGINS_WITHOUT_DATE, true)) {

				if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $values['date'], $parts) || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
					throw new Exception(__('Please enter a valid pickup date.', 'dhl-for-woocommerce'));
				}

				if ($values['date'] < current_time('Y-m-d')) {
					throw new Exception(__('The pickup date is in the past.', 'dhl-for-woocommerce'));
				}

				$item['pickupDate'] = $values['date'];
			}

			if ($values['start'] !== '' || $values['end'] !== '') {

				foreach (array('start', 'end') as $key) {
					if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d\z/', $values[$key])) {
						throw new Exception(__('Please enter both pickup times, or neither of them.', 'dhl-for-woocommerce'));
					}
				}

				if ($values['start'] >= $values['end']) {
					throw new Exception(__('The latest pickup time must be after the earliest.', 'dhl-for-woocommerce'));
				}

				$item['pickupStartTime'] = $values['start'];
				$item['pickupEndTime'] = $values['end'];
			}

			if (!ctype_digit($values['quantity']) || (int)$values['quantity'] < 1) {
				throw new Exception(__('Please enter the quantity as a whole number.', 'dhl-for-woocommerce'));
			}

			$goods = array(
				'quantity' => (int)$values['quantity'],
				'totalWeight' => $this->get_number($values['weight'], __('Total Weight', 'dhl-for-woocommerce')),
			);

			if ($origin === 'AU') {

				if (!in_array($values['period'], array('AM', 'PM'), true)) {
					throw new Exception(__('Please select the part of the day for the pickup.', 'dhl-for-woocommerce'));
				}

				if (!array_key_exists($values['destination'], $this->get_destinations())) {
					throw new Exception(__('Please select the city that the pickup goes to.', 'dhl-for-woocommerce'));
				}

				if (!array_key_exists($values['unit_type'], $this->get_unit_types())) {
					throw new Exception(__('Please select the package type.', 'dhl-for-woocommerce'));
				}

				$item['period'] = $values['period'];
				$item['destination'] = $values['destination'];

				if ($values['instructions'] !== '') {
					$item['specialInstructions'] = mb_substr($values['instructions'], 0, 135, 'UTF-8');
				}

				$goods['unitType'] = $values['unit_type'];
				$dimensions = array(
					'length' => __('Length', 'dhl-for-woocommerce'),
					'width' => __('Width', 'dhl-for-woocommerce'),
					'height' => __('Height', 'dhl-for-woocommerce'),
				);

				foreach ($dimensions as $key => $label) {
					if ($values[$key] !== '' || in_array($values['unit_type'], array('Box', 'Pallet'), true)) {
						$goods[$key] = $this->get_number($values[$key], $label);
					}
				}
			}

			if ($origin === 'IN') {

				if (!preg_match('/^[A-Z]{3}\z/', $values['currency'])) {
					throw new Exception(__('Please enter the currency as 3 capital letters.', 'dhl-for-woocommerce'));
				}

				$goods['totalValue'] = $this->get_number($values['value'], __('Total Value', 'dhl-for-woocommerce'));
				$goods['currency'] = $values['currency'];
			}

			$item[$type === self::TYPE_DOMESTIC ? 'shipments' : 'bags'] = $goods;

			return $item;
		}

		/**
		 * Checks a handover ID of the form. It also becomes part of file names.
		 *
		 * @param string $handover_id The submitted value.
		 *
		 * @return string The handover ID.
		 *
		 * @throws Exception If it is not valid.
		 */
		protected function validate_handover_id($handover_id)
		{
			if (!preg_match('/^[A-Za-z0-9-]{1,30}\z/', $handover_id)) {
				throw new Exception(__('Please enter the Handover ID. It can only have letters, numbers and dashes.', 'dhl-for-woocommerce'));
			}

			return $handover_id;
		}

		/**
		 * Reads a number of the form.
		 *
		 * @param string $value The submitted value.
		 * @param string $label The name of the field.
		 *
		 * @return float The number with at most 2 decimals.
		 *
		 * @throws Exception If it is not a number above zero.
		 */
		protected function get_number($value, $label)
		{
			$value = str_replace(',', '.', $value);

			if (!preg_match('/^(\d{1,8}(\.\d+)?|\.\d+)\z/', $value) || round((float)$value, 2) <= 0) {
				throw new Exception(sprintf(__('Please enter a number above zero for "%s".', 'dhl-for-woocommerce'), $label));
			}

			return round((float)$value, 2);
		}

		protected function get_destinations()
		{
			return array('1' => 'Sydney', '2' => 'Adelaide', '3' => 'Melbourne', '4' => 'Brisbane');
		}

		protected function get_unit_types()
		{
			return array(
				'Bag' => __('Bag', 'dhl-for-woocommerce'),
				'Box' => __('Box', 'dhl-for-woocommerce'),
				'Satchel' => __('Satchel', 'dhl-for-woocommerce'),
				'Pallet' => __('Pallet', 'dhl-for-woocommerce'),
			);
		}

		/**
		 * Gets the pickup label of the submitted form, which DHL only has in China.
		 *
		 * @return array The result to show: a "message", the "warning" of DHL, the "handover_id" and the "files".
		 *
		 * @throws Exception
		 */
		protected function get_pickup_label()
		{
			$handover_id = $this->validate_handover_id(isset($this->submitted['handover_id']) ? $this->submitted['handover_id'] : '');

			$documents = PR_DHL()->get_dhl_factory()->get_pickup_files($handover_id);

			return array(
				'message' => __('DHL sent the pickup label.', 'dhl-for-woocommerce'),
				'warning' => $documents['warning'],
				'handover_id' => $handover_id,
				'files' => $documents['files'],
			);
		}

		/**
		 * Shows the page.
		 */
		public function render()
		{
			$result = get_transient($this->get_result_key());
			$is_label_task = isset($_POST['pr_dhl_pickup_task']) && $_POST['pr_dhl_pickup_task'] === 'label';

			echo '<div class="wrap"><h1>' . esc_html__('DHL Pickup', 'dhl-for-woocommerce') . '</h1>';

			if ($this->error !== '') {
				echo '<div class="notice notice-error"><p>' . wp_kses_post($this->error) . '</p></div>';
			} elseif (!empty($result['message'])) {
				delete_transient($this->get_result_key());
				$this->render_result($result);
			}

			try {
				$order_ids = $this->get_selected_orders();
				$type = $this->get_type($order_ids);
				$values = ($is_label_task ? array() : $this->submitted) + $this->get_default_values($type, $order_ids);
				$this->render_form($type, $values, $order_ids);
			} catch (Exception $e) {
				if ($e->getMessage() !== $this->error) {
					echo '<div class="notice notice-error"><p>' . wp_kses_post($e->getMessage()) . '</p></div>';
				}
			}

			if (PR_DHL()->get_base_country() === 'CN') {

				$handover_id = isset($result['handover_id']) ? $result['handover_id'] : '';

				if ($is_label_task && isset($this->submitted['handover_id'])) {
					$handover_id = $this->submitted['handover_id'];
				}

				$this->render_label_form($handover_id);
			}

			echo '</div>';
		}

		protected function render_result($result)
		{
			echo '<div class="notice notice-success"><p>' . wp_kses_post($result['message']) . '</p>';

			if (!empty($result['files'])) {

				$names = array(
					'pickup_note' => __('Download Handover Note', 'dhl-for-woocommerce'),
					'bag_label' => __('Download Bag Label', 'dhl-for-woocommerce'),
				);

				foreach ($result['files'] as $file) {
					printf(
						'<p><a href="%1$s" class="button">%2$s</a></p>',
						esc_url(add_query_arg(
							array('action' => 'pr_dhl_pickup_file', 'type' => $file['type'], 'key' => $file['key']),
							admin_url('admin-post.php')
						)),
						esc_html($names[$file['type']] . ' ' . $file['key'])
					);
				}
			}

			echo '</div>';

			if (!empty($result['warning'])) {
				echo '<div class="notice notice-warning"><p>' . esc_html(sprintf(__('DHL gave a warning: %s', 'dhl-for-woocommerce'), $result['warning'])) . '</p></div>';
			}
		}

		protected function render_form($type, $values, $order_ids)
		{
			$origin = PR_DHL()->get_base_country();
			$is_domestic = $type === self::TYPE_DOMESTIC;
			$is_date_required = !in_array($origin, self::ORIGINS_WITHOUT_DATE, true);

			if (!empty($order_ids)) {
				$this->render_selection($order_ids);
			} elseif (count(self::get_types()) > 1) {

				$tabs = array(
					self::TYPE_INTERNATIONAL => __('International', 'dhl-for-woocommerce'),
					self::TYPE_DOMESTIC => __('Domestic', 'dhl-for-woocommerce'),
				);

				echo '<h2 class="nav-tab-wrapper">';

				foreach ($tabs as $tab => $name) {
					printf(
						'<a href="%1$s" class="nav-tab%2$s">%3$s</a>',
						esc_url($this->get_url(array('type' => $tab))),
						$tab === $type ? ' nav-tab-active' : '',
						esc_html($name)
					);
				}

				echo '</h2>';
			}

			// The button comes back after a while, for when the request fails and the form is opened again
			echo '<form method="post" action="' . esc_url($this->get_url()) . '" onsubmit="var b = this.querySelector(\'[type=submit]\'); b.disabled = true; setTimeout(function() { b.disabled = false; }, 20000);">';
			wp_nonce_field('pr-dhl-pickup');
			echo '<input type="hidden" name="pr_dhl_pickup_task" value="book" />';
			echo '<input type="hidden" name="type" value="' . esc_attr($type) . '" />';

			if (!empty($order_ids)) {
				echo '<input type="hidden" name="selection" value="' . esc_attr($this->get_selection()) . '" />';
			}

			echo '<table class="form-table">';

			$required = array('required' => 'required');
			$number = array('type' => 'number', 'min' => '0.01', 'step' => '0.01');

			$this->render_input(
				'handover_id',
				__('Handover ID', 'dhl-for-woocommerce'),
				$values,
				array('type' => 'text', 'maxlength' => 30) + $required,
				$is_domestic
					? __('The reference of this pickup. Keep it when you try again after an error.', 'dhl-for-woocommerce')
					: __('The ID that DHL gave when you closed out the shipments.', 'dhl-for-woocommerce')
			);
			$this->render_input(
				'date',
				__('Pickup Date', 'dhl-for-woocommerce'),
				$values,
				array('type' => 'date', 'min' => current_time('Y-m-d')) + ($is_date_required ? $required : array())
			);
			$this->render_input(
				'start',
				__('Earliest Time', 'dhl-for-woocommerce'),
				$values,
				array('type' => 'time'),
				__('Optional, in the local time of the pickup address.', 'dhl-for-woocommerce')
			);
			$this->render_input('end', __('Latest Time', 'dhl-for-woocommerce'), $values, array('type' => 'time'));

			if ($origin === 'AU') {
				$this->render_select('period', __('Part of the Day', 'dhl-for-woocommerce'), $values, array(
					'AM' => __('Morning', 'dhl-for-woocommerce'),
					'PM' => __('Afternoon', 'dhl-for-woocommerce'),
				));
				$this->render_select(
					'destination',
					__('Pickup Goes To', 'dhl-for-woocommerce'),
					$values,
					array('' => __('- Select City -', 'dhl-for-woocommerce')) + $this->get_destinations()
				);
				$this->render_select('unit_type', __('Package Type', 'dhl-for-woocommerce'), $values, $this->get_unit_types());
			}

			$this->render_input(
				'quantity',
				$is_domestic ? __('Number of Parcels', 'dhl-for-woocommerce') : __('Number of Bags or Boxes', 'dhl-for-woocommerce'),
				$values,
				array('type' => 'number', 'min' => 1, 'step' => 1) + $required
			);
			$this->render_input('weight', __('Total Weight (kg)', 'dhl-for-woocommerce'), $values, $number + $required);

			if ($origin === 'AU') {
				$description = __('In cm. Required for boxes and pallets.', 'dhl-for-woocommerce');
				$this->render_input('length', __('Length', 'dhl-for-woocommerce'), $values, $number, $description);
				$this->render_input('width', __('Width', 'dhl-for-woocommerce'), $values, $number, $description);
				$this->render_input('height', __('Height', 'dhl-for-woocommerce'), $values, $number, $description);
				$this->render_input(
					'instructions',
					__('Instructions for the Driver', 'dhl-for-woocommerce'),
					$values,
					array('type' => 'text', 'maxlength' => 135),
					__('Optional.', 'dhl-for-woocommerce')
				);
			}

			if ($origin === 'IN') {
				$this->render_input('value', __('Total Value', 'dhl-for-woocommerce'), $values, $number + $required);
				$this->render_input('currency', __('Currency', 'dhl-for-woocommerce'), $values, array('type' => 'text', 'maxlength' => 3) + $required);
			}

			$this->render_input(
				'email',
				__('Notification Email', 'dhl-for-woocommerce'),
				$values,
				array('type' => 'email', 'maxlength' => 50),
				__('Optional.', 'dhl-for-woocommerce')
			);

			echo '</table><p>' . esc_html__('DHL picks up at the address of your DHL account.', 'dhl-for-woocommerce') . '</p>';
			echo '<p class="submit"><button type="submit" class="button button-primary">' . esc_html__('Request Pickup', 'dhl-for-woocommerce') . '</button></p></form>';
		}

		/**
		 * Shows what the form was opened for.
		 *
		 * @param int[] $order_ids The selected orders.
		 */
		protected function render_selection($order_ids)
		{
			$booked = array();

			foreach ($order_ids as $order_id) {

				$label_info = $this->orders->get_dhl_label_tracking($order_id);
				$order = wc_get_order($order_id);

				if (!empty($label_info['pickup']) && $order) {
					$booked[] = '#' . $order->get_order_number() . ' (' . $label_info['pickup'] . ')';
				}
			}

			echo '<p>' . esc_html(sprintf(__('This pickup is for %d selected order(s).', 'dhl-for-woocommerce'), count($order_ids))) . '</p>';

			if (!empty($booked)) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html(sprintf(
					__('A pickup was already booked for: %s', 'dhl-for-woocommerce'),
					implode(', ', $booked)
				)) . '</p></div>';
			}
		}

		protected function render_label_form($handover_id)
		{
			echo '<h2>' . esc_html__('Pickup Label', 'dhl-for-woocommerce') . '</h2>';
			echo '<p>' . esc_html__('Available after DHL has accepted the pickup.', 'dhl-for-woocommerce') . '</p>';
			echo '<form method="post" action="' . esc_url($this->get_url()) . '">';
			wp_nonce_field('pr-dhl-pickup');
			echo '<input type="hidden" name="pr_dhl_pickup_task" value="label" /><table class="form-table">';

			$this->render_input(
				'handover_id',
				__('Handover ID', 'dhl-for-woocommerce'),
				array('handover_id' => $handover_id),
				array('type' => 'text', 'maxlength' => 30, 'required' => 'required'),
				'',
				'pr-dhl-pickup-label-'
			);

			echo '</table><p class="submit"><button type="submit" class="button">' . esc_html__('Get Pickup Label', 'dhl-for-woocommerce') . '</button></p></form>';
		}

		protected function render_input($name, $label, $values, $attributes, $description = '', $id_prefix = 'pr-dhl-pickup-')
		{
			$html = '';

			foreach ($attributes as $attribute => $value) {
				$html .= sprintf(' %1$s="%2$s"', esc_attr($attribute), esc_attr($value));
			}

			printf(
				'<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><input id="%1$s" name="pickup[%3$s]" value="%4$s" class="regular-text"%5$s />%6$s</td></tr>',
				esc_attr($id_prefix . $name),
				esc_html($label),
				esc_attr($name),
				esc_attr($values[$name]),
				$html,
				$description === '' ? '' : '<p class="description">' . esc_html($description) . '</p>'
			);
		}

		protected function render_select($name, $label, $values, $options)
		{
			$html = '';

			foreach ($options as $value => $text) {
				$html .= sprintf(
					'<option value="%1$s"%2$s>%3$s</option>',
					esc_attr($value),
					(string)$value === (string)$values[$name] ? ' selected="selected"' : '',
					esc_html($text)
				);
			}

			printf(
				'<tr><th scope="row"><label for="pr-dhl-pickup-%1$s">%2$s</label></th><td><select id="pr-dhl-pickup-%1$s" name="pickup[%1$s]">%3$s</select></td></tr>',
				esc_attr($name),
				esc_html($label),
				$html
			);
		}
	}

endif;
