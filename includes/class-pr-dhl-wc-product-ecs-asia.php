<?php

if (!defined('ABSPATH')) {
	exit; // Exit if accessed directly
}

/**
 * WooCommerce DHL Shipping Order.
 *
 * @package  PR_DHL_WC_Product
 * @category Product
 * @author   Shadi Manna
 */

if (!class_exists('PR_DHL_WC_Product_eCS_Asia')) :

	class PR_DHL_WC_Product_eCS_Asia extends PR_DHL_WC_Product
	{

		public function get_manufacture_tooltip()
		{
			return __('Country of Manufacture. Mandatory for shipments exporting from China.', 'dhl-for-woocommerce');
		}

		/**
		 * Add the meta box for shipment info on the order page
		 *
		 * @access public
		 */
		public function additional_product_settings()
		{

			$content_indicators = array('0' => __('- select content indicator -', 'dhl-for-woocommerce'));

			try {

				$dhl_obj = PR_DHL()->get_dhl_factory();

				$content_indicators += $dhl_obj->get_dhl_content_indicator();
			} catch (Exception $e) {

				echo '<p class="wc_dhl_error">' . esc_html($e->getMessage()) . '</p>';
			}

			woocommerce_wp_select(
				array(
					'id' => '_dhl_dangerous_goods',
					'label' => __('Content Indicator (DHL)', 'dhl-for-woocommerce'),
					'description' => __('The content indicator is used as dangerous goods classifier required for air transport.', 'dhl-for-woocommerce'),
					'desc_tip' => 'true',
					/*'value' => $country_value,*/
					'options' => $content_indicators
				)
			);

			woocommerce_wp_textarea_input(
				array(
					'id' => '_dhl_export_description',
					'label' => __('Export Description (DHL)', 'dhl-for-woocommerce'),
					'description' => __('Product description to faciliate cross-border shipments. This field is limited to 50 charaters. Mandatory for shipments exporting from China, must be in Chinese characters.', 'dhl-for-woocommerce'),
					'desc_tip' => 'true',
					'placeholder' => 'Product export description...',
					'custom_attributes' => array('maxlength' => '50')
				)
			);

			foreach ($this->get_manufacturer_fields() as $key => $field) {

				list($label, $max) = $field;

				woocommerce_wp_text_input(
					array(
						'id' => '_dhl_manufacturer_' . $key,
						'label' => $label,
						'description' => __('The address of the manufacturer is only sent with shipments to the United States. Name and address 1 are needed, the country is the Country of Manufacture.', 'dhl-for-woocommerce'),
						'desc_tip' => 'true',
						'custom_attributes' => array('maxlength' => $max)
					)
				);
			}

			if (PR_DHL()->get_base_country() === 'IN') {
				$this->india_product_settings();
			}
		}

		/**
		 * Retrieves the fields of the manufacturer's address.
		 *
		 * @return array[] The label and maximum length of each field.
		 */
		protected function get_manufacturer_fields()
		{
			return array(
				'name' => array(__('Manufacturer Name (DHL)', 'dhl-for-woocommerce'), 50),
				'address_1' => array(__('Manufacturer Address 1 (DHL)', 'dhl-for-woocommerce'), 50),
				'address_2' => array(__('Manufacturer Address 2 (DHL)', 'dhl-for-woocommerce'), 50),
				'city' => array(__('Manufacturer City (DHL)', 'dhl-for-woocommerce'), 40),
				'state' => array(__('Manufacturer State (DHL)', 'dhl-for-woocommerce'), 50),
				'postcode' => array(__('Manufacturer Postcode (DHL)', 'dhl-for-woocommerce'), 10),
				'phone' => array(__('Manufacturer Phone (DHL)', 'dhl-for-woocommerce'), 26),
				'email' => array(__('Manufacturer Email (DHL)', 'dhl-for-woocommerce'), 50),
			);
		}

		/**
		 * Shows the product fields that DHL only has for exports from India.
		 */
		protected function india_product_settings()
		{
			woocommerce_wp_text_input(
				array(
					'id' => '_dhl_igst_rate',
					'label' => __('IGST Rate % (DHL)', 'dhl-for-woocommerce'),
					'description' => __('Needed for CSB-V shipments and for e-waybills with payment of IGST. Leave empty to use the rate in the DHL settings.', 'dhl-for-woocommerce'),
					'desc_tip' => 'true',
					'data_type' => 'decimal'
				)
			);

			woocommerce_wp_text_input(
				array(
					'id' => '_dhl_cess_rate',
					'label' => __('Cess Rate % (DHL)', 'dhl-for-woocommerce'),
					'description' => __('Used for e-waybills with payment of IGST. Leave empty if there is no cess on this product.', 'dhl-for-woocommerce'),
					'desc_tip' => 'true',
					'data_type' => 'decimal'
				)
			);

			woocommerce_wp_checkbox(
				array(
					'id' => '_dhl_under_3c',
					'label' => __('Commodity under 3C (DHL)', 'dhl-for-woocommerce'),
					'description' => __('Used for CSB-V shipments.', 'dhl-for-woocommerce')
				)
			);

			woocommerce_wp_checkbox(
				array(
					'id' => '_dhl_meis',
					'label' => __('MEIS (DHL)', 'dhl-for-woocommerce'),
					'description' => __('Used for CSB-V shipments.', 'dhl-for-woocommerce')
				)
			);
		}

		public function save_additional_product_settings($post_id)
		{

			//Country of manufacture
			if (isset($_POST['_dhl_dangerous_goods'])) {
				update_post_meta($post_id, '_dhl_dangerous_goods', wc_clean($_POST['_dhl_dangerous_goods']));
			}

			//HS code value
			if (isset($_POST['_dhl_export_description'])) {
				update_post_meta($post_id, '_dhl_export_description', wc_clean($_POST['_dhl_export_description']));
			}

			foreach (array_keys($this->get_manufacturer_fields()) as $key) {
				if (isset($_POST['_dhl_manufacturer_' . $key])) {
					update_post_meta($post_id, '_dhl_manufacturer_' . $key, wc_clean($_POST['_dhl_manufacturer_' . $key]));
				}
			}

			// Only shops in India have these fields
			if (isset($_POST['_dhl_igst_rate'], $_POST['_dhl_cess_rate'])) {

				foreach (array('_dhl_igst_rate', '_dhl_cess_rate') as $key) {
					$rate = wc_clean($_POST[$key]);
					update_post_meta($post_id, $key, $rate === '' ? '' : wc_format_decimal($rate));
				}

				// Checkboxes that are not ticked are not posted
				foreach (array('_dhl_under_3c', '_dhl_meis') as $key) {
					update_post_meta($post_id, $key, isset($_POST[$key]) ? 'yes' : 'no');
				}
			}
		}
	}

endif;
