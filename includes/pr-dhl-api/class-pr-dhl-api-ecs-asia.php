<?php

use PR\DHL\REST_API\DHL_eCS_Asia\Auth;
use PR\DHL\REST_API\DHL_eCS_Asia\Client;
use PR\DHL\REST_API\DHL_eCS_Asia\Item_Info;
use PR\DHL\REST_API\Drivers\JSON_API_Driver;
use PR\DHL\REST_API\Drivers\Logging_Driver;
use PR\DHL\REST_API\Drivers\WP_API_Driver;
use PR\DHL\REST_API\Interfaces\API_Auth_Interface;
use PR\DHL\REST_API\Interfaces\API_Driver_Interface;

// Exit if accessed directly or class already exists
if (!defined('ABSPATH') || class_exists('PR_DHL_API_eCS_Asia', false)) {
	return;
}

class PR_DHL_API_eCS_Asia extends PR_DHL_API
{
	/**
	 * The URL to the API.
	 *
	 * @since [*next-version*]
	 */
	const API_URL_PRODUCTION = 'https://api.dhlecommerce.dhl.com/';

	/**
	 * The URL to the sandbox API.
	 *
	 * @since [*next-version*]
	 */
	const API_URL_SANDBOX = 'https://apitest.dhlecommerce.asia/';

	/**
	 * The transient name where the API access token is stored.
	 *
	 * @since [*next-version*]
	 */
	const ACCESS_TOKEN_TRANSIENT = 'pr_dhl_ecs_asia_access_token';

	/**
	 * The order meta that holds the IDs of shipments that DHL may have created without the order getting their label.
	 */
	const PENDING_SHIPMENT_META = '_pr_shipment_dhl_pending_shipment';

	/**
	 * How long a label request can be busy, in seconds. The access token and the label can take 30 seconds each.
	 */
	const PENDING_SHIPMENT_TIMEOUT = 90;

	/**
	 * The code of the error when DHL may already have a shipment of the order from a manifest.
	 */
	const ERROR_OPEN_MANIFEST = 2;

	/**
	 * The API driver instance.
	 *
	 * @since [*next-version*]
	 *
	 * @var API_Driver_Interface
	 */
	public $api_driver;
	/**
	 * The API authorization instance.
	 *
	 * @since [*next-version*]
	 *
	 * @var Auth
	 */
	public $api_auth;
	/**
	 * The API client instance.
	 *
	 * @since [*next-version*]
	 *
	 * @var Client
	 */
	public $api_client;

	/**
	 * Constructor.
	 *
	 * @param string $country_code The country code.
	 *
	 * @throws Exception If an error occurred while creating the API driver, auth or client.
	 * @since [*next-version*]
	 *
	 */
	public function __construct($country_code)
	{
		$this->country_code = $country_code;

		try {
			$this->api_driver = $this->create_api_driver();
			$this->api_auth = $this->create_api_auth();
			$this->api_client = $this->create_api_client();
		} catch (Exception $e) {
			throw $e;
		}
	}

	public function get_dhl_duties()
	{
		$duties = array(
			'DDU' => __('Duties Consignee Paid', 'dhl-for-woocommerce'),
			'DDP' => __('Duties Shipper Paid', 'dhl-for-woocommerce')
		);
		return $duties;
	}

	public function get_dhl_tax_id_types()
	{
		$types = array(
			'3' => __('IOSS', 'dhl-for-woocommerce'),
			'4' => __('IOSS (DHL)', 'dhl-for-woocommerce'),
			'1' => __('GST/VAT', 'dhl-for-woocommerce'),
			'2' => __('EORI', 'dhl-for-woocommerce'),
		);

		if ($this->country_code === 'IN') {
			$types['5'] = __('PAN', 'dhl-for-woocommerce');
		}

		return $types;
	}

	/**
	 * Retrieves the reasons of export that DHL accepts for shipments from India.
	 *
	 * @return array The names of the reasons, with the codes of DHL as keys.
	 */
	public function get_dhl_export_reasons()
	{
		return array(
			'none' => __('- Do not send -', 'dhl-for-woocommerce'),
			'0' => __('CSB-IV: Bonafide Sample', 'dhl-for-woocommerce'),
			'1' => __('CSB-IV: Sample', 'dhl-for-woocommerce'),
			'2' => __('CSB-IV: Gift', 'dhl-for-woocommerce'),
			'3' => __('CSB-V: Commercial', 'dhl-for-woocommerce'),
		);
	}

	/**
	 * Retrieves the IGST payment statuses that DHL accepts for shipments from India.
	 *
	 * @return array The names of the statuses, with the codes of DHL as keys.
	 */
	public function get_dhl_igst_statuses()
	{
		return array(
			'' => __('- Select IGST Payment Status -', 'dhl-for-woocommerce'),
			'A' => __('Not Applicable', 'dhl-for-woocommerce'),
			'B' => __('LUT or Export under Bond', 'dhl-for-woocommerce'),
			'C' => __('Export Against Payment of IGST', 'dhl-for-woocommerce'),
		);
	}

	/**
	 * Initializes the API client instance.
	 *
	 * @return Client
	 *
	 * @throws Exception If failed to create the API client.
	 * @since [*next-version*]
	 *
	 */
	protected function create_api_client()
	{
		// Create the API client, using this instance's driver and auth objects
		return new Client(
			$this->get_pickup_id(),
			$this->get_soldto_id(),
			$this->get_api_url(),
			$this->api_driver,
			$this->api_auth
		);
	}

	/**
	 * Initializes the API driver instance.
	 *
	 * @return API_Driver_Interface
	 *
	 * @throws Exception If failed to create the API driver.
	 * @since [*next-version*]
	 *
	 */
	protected function create_api_driver()
	{
		// Use a standard WordPress-driven API driver to send requests using WordPress' functions
		$driver = new WP_API_Driver();

		// This will log requests given to the original driver and log responses returned from it
		$driver = new Logging_Driver(PR_DHL(), $driver);

		// This will prepare requests given to the previous driver for JSON content
		// and parse responses returned from it as JSON.
		$driver = new JSON_API_Driver($driver);

		//, decorated using the JSON driver decorator class
		return $driver;
	}

	/**
	 * Initializes the API auth instance.
	 *
	 * @return API_Auth_Interface
	 *
	 * @throws Exception If failed to create the API auth.
	 * @since [*next-version*]
	 *
	 */
	protected function create_api_auth()
	{
		// Get the saved DHL customer API credentials
		list($client_id, $client_secret) = $this->get_api_creds();

		// Create the auth object using this instance's API driver and URL
		return new Auth(
			$this->api_driver,
			$this->get_api_url(),
			$client_id,
			$client_secret,
			static::ACCESS_TOKEN_TRANSIENT
		);
	}

	/**
	 * {@inheritdoc}
	 *
	 * @since [*next-version*]
	 */
	public function is_dhl_ecs_asia()
	{
		return true;
	}

	/**
	 * Retrieves the API URL.
	 *
	 * @return string
	 *
	 * @throws Exception If failed to determine if using the sandbox API or not.
	 * @since [*next-version*]
	 *
	 */
	public function get_api_url()
	{
		$is_sandbox = $this->get_setting('dhl_sandbox');
		$is_sandbox = filter_var($is_sandbox, FILTER_VALIDATE_BOOLEAN);
		$api_url = ($is_sandbox) ? static::API_URL_SANDBOX : static::API_URL_PRODUCTION;

		return $api_url;
	}

	/**
	 * Retrieves the API credentials.
	 *
	 * @return array The client ID and client secret.
	 *
	 * @throws Exception If failed to retrieve the API credentials.
	 * @since [*next-version*]
	 *
	 */
	public function get_api_creds()
	{
		return array(
			$this->get_setting('dhl_api_key'),
			$this->get_setting('dhl_api_secret'),
		);
	}

	/**
	 * Retrieves the DHL Pickup Account ID
	 *
	 * @return string
	 *
	 * @throws Exception If failed to retrieve the EKP from the settings.
	 * @since [*next-version*]
	 *
	 */
	public function get_pickup_id()
	{
		return $this->get_setting('dhl_pickup_id');
	}

	/**
	 * Retrieves the DHL Pickup Account ID
	 *
	 * @return string
	 *
	 * @throws Exception If failed to retrieve the EKP from the settings.
	 * @since [*next-version*]
	 *
	 */
	public function get_soldto_id()
	{
		return $this->get_setting('dhl_soldto_id');
	}

	/**
	 * Retrieves a single setting.
	 *
	 * @param string $key The key of the setting to retrieve.
	 * @param string $default The value to return if the setting is not saved.
	 *
	 * @return mixed The setting value.
	 * @since [*next-version*]
	 *
	 */
	public function get_setting($key, $default = '')
	{
		$settings = $this->get_settings();

		return isset($settings[$key]) ? $settings[$key] : $default;
	}

	/**
	 * Retrieves all of the Deutsche Post settings.
	 *
	 * @return array An associative array of the settings keys mapping to their values.
	 * @since [*next-version*]
	 *
	 */
	public function get_settings()
	{
		return get_option('woocommerce_pr_dhl_ecs_asia_settings', array());
	}

	/**
	 * {@inheritdoc}
	 *
	 * @since [*next-version*]
	 */
	public function dhl_test_connection($client_id, $client_secret)
	{
		try {
			// Test the given ID and secret
			$token = $this->api_auth->test_connection($client_id, $client_secret);
			// Save the token if successful
			$this->api_auth->save_token($token);

			return $token;
		} catch (Exception $e) {
			$this->api_auth->save_token(null);
			throw $e;
		}
	}

	/**
	 * {@inheritdoc}
	 *
	 * @since [*next-version*]
	 */
	public function dhl_reset_connection()
	{
		return $this->api_auth->revoke();
	}

	public function get_dhl_content_indicator()
	{
		return array(
			'00' => __('Does not contain Lithium Batteries', 'dhl-for-woocommerce'),
			'01' => __('Lithium Batteries in item', 'dhl-for-woocommerce'),
			'02' => __('Lithium Batteries packed with item', 'dhl-for-woocommerce'),
			'03' => __('Lithium Batteries only', 'dhl-for-woocommerce'),
			'04' => __('Rechargeable Batteries in item', 'dhl-for-woocommerce'),
			'05' => __('Rechargeable Batteries packed with item', 'dhl-for-woocommerce'),
			'06' => __('Rechargeable Batteries only', 'dhl-for-woocommerce'),
		);
	}

	/**
	 * {@inheritdoc}
	 *
	 * @since [*next-version*]
	 */
	public function get_dhl_products_international()
	{

		$country_code = $this->country_code;
		$products = $this->list_dhl_products_international();

		$accepted_products = array();

		foreach ($products as $product_code => $product) {
			if (strpos($product['origin_countries'], $country_code) !== false) {
				$accepted_products[$product_code] = $product['name'];
			}
		}

		return $accepted_products;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @since [*next-version*]
	 */
	public function get_dhl_products_domestic()
	{

		$country_code = $this->country_code;

		$products = $this->list_dhl_products_domestic();

		$accepted_products = array();

		foreach ($products as $product_code => $product) {
			if (strpos($product['origin_countries'], $country_code) !== false) {
				$accepted_products[$product_code] = $product['name'];
			}
		}

		return $accepted_products;
	}

	public function list_dhl_products_international()
	{

		$products = array(
			'PPM' => array(
				'name' => __('Packet Plus International Priority Manifest', 'dhl-for-woocommerce'),
				'origin_countries' => 'CN,HK,IN,TH'
			),
			'PPS' => array(
				'name' => __('Packet Plus International Standard', 'dhl-for-woocommerce'),
				'origin_countries' => 'AU,CN,HK,IL,IN,JP,KR,MY,NZ,PH,SG,TH,TW'
			),
			'PPW' => array(
				'name' => __('Packet Plus Standard', 'dhl-for-woocommerce'),
				'origin_countries' => 'AU,CN,HK,IL,IN,MY,SG,TH'
			),
			'PPR' => array(
				'name' => __('Destination Redelivery Services', 'dhl-for-woocommerce'),
				'origin_countries' => 'CN,HK'
			),
			'PKM' => array(
				'name' => __('Packet International Priority Manifest', 'dhl-for-woocommerce'),
				'origin_countries' => 'CN,HK,IN,TH'
			),
			'PKD' => array(
				'name' => __('Packet International Standard', 'dhl-for-woocommerce'),
				'origin_countries' => 'AU,CN,HK,IN,JP,KR,MY,NZ,PH,SG,TH,TW'
			),
			'PLT' => array(
				'name' => __('Parcel International Direct Standard', 'dhl-for-woocommerce'),
				'origin_countries' => 'AU,CN,HK,IL,IN,MY,NZ,SG,TH'
			),
			'PLE' => array(
				'name' => __('Parcel International Direct Expedited', 'dhl-for-woocommerce'),
				'origin_countries' => 'IN,CN,HK,SG,TH,AU,MY'
			),
			'PLG' => array(
				'name' => __('Parcel International Direct Goods', 'dhl-for-woocommerce'),
				'origin_countries' => 'CN,HK'
			),
			'PLD' => array(
				'name' => __('Parcel International Standard', 'dhl-for-woocommerce'),
				'origin_countries' => 'AU,CN,HK,IN,NZ,SG,TH'
			),
			'PLR' => array(
				'name' => __('Destination Intended Return Services', 'dhl-for-woocommerce'),
				'origin_countries' => 'CN,HK'
			),
			'PKG' => array(
				'name' => __('Packet International Economy', 'dhl-for-woocommerce'),
				'origin_countries' => 'CN,HK,IN,TH'
			),
			'PKW' => array(
				'name' => __('Parcel International Direct Semi', 'dhl-for-woocommerce'),
				'origin_countries' => 'CN,HK'
			),
			'PLB' => array(
				'name' => __('Bulky Goods Delivery', 'dhl-for-woocommerce'),
				'origin_countries' => 'CN,HK'
			),
		);

		return $products;
	}

	public function list_dhl_products_domestic()
	{

		$products = array(
			'PDO' => array(
				'name' => __('Parcel Domestic', 'dhl-for-woocommerce'),
				'origin_countries' => 'TH,VN,AU,MY'
			),
			'PDE' => array(
				'name' => __('Parcel Domestic Expedited', 'dhl-for-woocommerce'),
				'origin_countries' => 'AU,VN,MY'
			),
			'SDP' => array(
				'name' => __('DHL Parcel Metro', 'dhl-for-woocommerce'),
				'origin_countries' => 'VN,TH,MY'
			),
			'ECO' => array(
				'name' => __('Parcel Economy Delivery', 'dhl-for-woocommerce'),
				'origin_countries' => 'TH'
			),
			// DHL does not document which countries have the products below
			'DDO' => array(
				'name' => __('Document Domestic', 'dhl-for-woocommerce'),
				'origin_countries' => 'AU,MY,TH,VN'
			),
			'PBD' => array(
				'name' => __('Parcel Bulky Service Domestic', 'dhl-for-woocommerce'),
				'origin_countries' => 'AU,MY,TH,VN'
			),
			'PDR' => array(
				'name' => __('Parcel Return (from the customer to you)', 'dhl-for-woocommerce'),
				'origin_countries' => 'MY,TH,VN'
			),
		);

		return $products;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @since [*next-version*]
	 */
	public function get_dhl_label($args)
	{

		// Third parties can change the order ID that DHL gets, so the WooCommerce one is passed separately
		$order_id = isset($args['wc_order_id']) ? $args['wc_order_id'] : $args['order_details']['order_id'];

		$this->check_open_manifest($order_id);

		$uom = get_option('woocommerce_weight_unit');
		$label_format = $args['dhl_settings']['label_format'];
		$is_cross_border = PR_DHL()->is_crossborder_shipment($args['shipping_address']['country']);
		try {
			$item_info = new Item_Info($args, $uom, $is_cross_border);
		} catch (Exception $e) {
			throw $e;
		}

		$pending_ids = $this->cancel_pending_shipments($order_id);

		// Save the ID before sending it. If the answer gets lost, then DHL may still have created the shipment.
		$new_id = $this->api_client->get_shipment_id($item_info->shipment['prefix'], $item_info->shipment['order_id']);
		$this->save_pending_shipments($order_id, array_merge($pending_ids, array($new_id)), time());

		try {
			// Create the shipping label
			$label_info = $this->api_client->create_label($item_info, $new_id);

			$label_pdf_data = ($label_format == 'ZPL') ? $label_info->content : base64_decode($label_info->content);
			$shipment_id = $label_info->shipmentID;
			$this->save_dhl_label_file('item', $shipment_id, $label_pdf_data);
		} catch (Exception $e) {
			// A refused shipment does not exist at DHL, after any other error it may
			if ($e->getCode() !== Client::ERROR_REFUSED) {
				$pending_ids[] = $new_id;
			}

			$this->save_pending_shipments($order_id, $pending_ids);
			throw $e;
		}

		$this->save_pending_shipments($order_id, $pending_ids);

		$has_export_invoice = false;

		// DHL makes this PDF for exports from India
		if (!empty($label_info->exportInvoiceIN)) {
			try {
				$this->save_dhl_label_file('invoice', $shipment_id, base64_decode($label_info->exportInvoiceIN));
				$has_export_invoice = true;
			} catch (Exception $e) {
				// The shipment exists, so never lose its label because of the invoice
				PR_DHL()->log_msg(sprintf(__('The export invoice of shipment %1$s was not saved: %2$s', 'dhl-for-woocommerce'), $shipment_id, $e->getMessage()));
			}
		}

		$this->add_earlier_shipments_note($order_id, $pending_ids);

		return array(
			'label_path' => $this->get_dhl_label_file_info('item', $shipment_id)->path,
			'shipment_id' => $shipment_id,
			'tracking_number' => $shipment_id,
			'tracking_status' => '',
			'has_export_invoice' => $has_export_invoice,
		);
	}

	/**
	 * Stops a label request when a manifest may already have given DHL a shipment for the order.
	 *
	 * It cannot be deleted automatically, because DHL refuses that both for a shipment that it does not have
	 * and for one that was already handed over.
	 *
	 * @param int $order_id The ID of the WooCommerce order.
	 *
	 * @throws Exception If there is such a manifest.
	 */
	protected function check_open_manifest($order_id)
	{
		$request = get_post_meta($order_id, PR_DHL_WC_Order_eCS_Asia::MANIFEST_REQUEST_META, true);

		if (empty($request['shipment_id'])) {
			return;
		}

		if (!empty($request['busy_since']) && time() - $request['busy_since'] < static::PENDING_SHIPMENT_TIMEOUT) {
			throw new Exception(__('A manifest is being sent for this order right now. Please wait a moment.', 'dhl-for-woocommerce'));
		}

		throw new Exception(
			sprintf(
				__('DHL may already have shipment %s for this order, because a manifest was not confirmed. Please send the manifest again, or ask DHL whether the shipment exists. If it does not, then open the order and click "Generate Label", which lets you discard it.', 'dhl-for-woocommerce'),
				esc_html($request['shipment_id'])
			),
			static::ERROR_OPEN_MANIFEST
		);
	}

	/**
	 * Deletes the shipments of earlier label requests that failed, before the order gets a shipment in another way.
	 *
	 * @param int $order_id The ID of the WooCommerce order.
	 *
	 * @return string[] The IDs of shipments that may still exist.
	 *
	 * @throws Exception If a label request is still busy, or if DHL could not be reached.
	 */
	public function delete_earlier_shipments($order_id)
	{
		$open_ids = $this->cancel_pending_shipments($order_id);
		$this->save_pending_shipments($order_id, $open_ids);

		return $open_ids;
	}

	/**
	 * Tells the shop about earlier shipments that may still exist.
	 *
	 * @param int $order_id The ID of the WooCommerce order.
	 * @param string[] $shipment_ids The shipment IDs, can be empty.
	 */
	public function add_earlier_shipments_note($order_id, $shipment_ids)
	{
		$order = empty($shipment_ids) ? false : wc_get_order($order_id);

		if ($order) {
			$order->add_order_note(sprintf(
				__('DHL did not confirm that these earlier shipments of this order were deleted: %s. Please check with DHL whether they still exist.', 'dhl-for-woocommerce'),
				implode(', ', $shipment_ids)
			));
		}
	}

	/**
	 * Saves the IDs of shipments that DHL may have created without the order getting their label.
	 *
	 * @param int $order_id The ID of the WooCommerce order.
	 * @param string[] $shipment_ids The shipment IDs.
	 * @param int $busy_since The time at which a request for the order was sent, or 0 if none is busy.
	 */
	protected function save_pending_shipments($order_id, $shipment_ids, $busy_since = 0)
	{
		if (empty($shipment_ids)) {
			delete_post_meta($order_id, static::PENDING_SHIPMENT_META);
			return;
		}

		update_post_meta($order_id, static::PENDING_SHIPMENT_META, array(
			'shipment_ids' => array_values($shipment_ids),
			'busy_since' => $busy_since,
		));
	}

	/**
	 * Deletes the shipments of earlier label requests that failed, in case DHL did create them.
	 *
	 * Without this, trying again after for example a timeout would leave two shipments at DHL.
	 *
	 * @param int $order_id The ID of the WooCommerce order.
	 *
	 * @return string[] The IDs of shipments that may still exist, so that the next request can try them again.
	 *
	 * @throws Exception If another request is still busy, or if DHL could not be reached.
	 */
	protected function cancel_pending_shipments($order_id)
	{
		$pending = get_post_meta($order_id, static::PENDING_SHIPMENT_META, true);

		if (empty($pending['shipment_ids'])) {
			return array();
		}

		if ($pending['busy_since'] > time() - static::PENDING_SHIPMENT_TIMEOUT) {
			throw new Exception(__('A label is already being created for this order. Please reload the page in a minute and try again if there is still no label.', 'dhl-for-woocommerce'));
		}

		$open_ids = $pending['shipment_ids'];

		foreach ($pending['shipment_ids'] as $shipment_id) {

			$this->save_pending_shipments($order_id, $open_ids, time());

			try {
				$this->api_client->delete_label($shipment_id);
			} catch (RuntimeException $e) {
				// DHL could not be reached
				$this->save_pending_shipments($order_id, $open_ids);
				throw $e;
			} catch (Exception $e) {
				PR_DHL()->log_msg(sprintf(__('Earlier shipment %1$s was not deleted: %2$s', 'dhl-for-woocommerce'), $shipment_id, $e->getMessage()));

				// DHL refuses this when it never created the shipment. After any other error it may still exist.
				if ($e->getCode() !== Client::ERROR_REFUSED) {
					continue;
				}
			}

			$open_ids = array_diff($open_ids, array($shipment_id));
		}

		return $open_ids;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @since [*next-version*]
	 */
	public function delete_dhl_label($label_info)
	{

		if (!isset($label_info['label_path'])) {
			throw new Exception(__('DHL Label has no path!', 'dhl-for-woocommerce'));
		}
		$shipment_id = $label_info['shipment_id'];
		$response = $this->api_client->delete_label($shipment_id);

		$label_path = PR_DHL()->get_dhl_label_path($label_info['label_path']);

		if (file_exists($label_path)) {
			$res = unlink($label_path);

			// DHL has deleted the shipment by now, so a leftover file must not make the whole delete fail
			if (!$res) {
				PR_DHL()->log_msg(sprintf(__('DHL Label file could not be deleted: %s', 'dhl-for-woocommerce'), $label_path));
			}
		}

		if (!empty($label_info['has_export_invoice'])) {
			try {
				$this->delete_dhl_label_file('invoice', $shipment_id);
			} catch (Exception $e) {
				PR_DHL()->log_msg($e->getMessage());
			}
		}
	}

	/**
	 * Gets the label of an existing shipment again and saves it in place of the old file.
	 *
	 * @param array $label_info The label info of the order.
	 *
	 * @return array The updated label info.
	 *
	 * @throws Exception
	 */
	public function reprint_dhl_label($label_info)
	{
		$content = $this->api_client->reprint_label($label_info['shipment_id']);

		return $this->replace_label_file($label_info, $content);
	}

	/**
	 * Changes a shipment that DHL already has, and replaces its label.
	 *
	 * @param array $args The new args of the shipment, like for {@link get_dhl_label()}.
	 * @param array $label_info The label info of the order.
	 *
	 * @return array The updated label info. It has a "warning" if DHL did change the shipment, but the files were not saved.
	 *
	 * @throws Exception If DHL did not confirm the change.
	 */
	public function edit_dhl_label($args, $label_info)
	{
		$is_cross_border = PR_DHL()->is_crossborder_shipment($args['shipping_address']['country']);
		$item_info = new Item_Info($args, get_option('woocommerce_weight_unit'), $is_cross_border);
		$shipment_id = $label_info['shipment_id'];
		$warning = '';

		try {
			$label = $this->api_client->edit_label($item_info, $shipment_id);
		} catch (Exception $e) {
			throw $this->get_unconfirmed_error(
				$e,
				__('DHL may have changed the shipment anyway. Please send the changes again.', 'dhl-for-woocommerce')
			);
		}

		// From here on DHL has the new details, so a file that cannot be saved must not look like a refusal
		try {
			$label_info = $this->replace_label_file($label_info, $label->content);
		} catch (Exception $e) {
			$warning = sprintf(
				__('DHL has changed the shipment, but the new label was not saved: %s Please use "Reprint from DHL" to get it.', 'dhl-for-woocommerce'),
				esc_html($e->getMessage())
			);
		}

		$had_export_invoice = !empty($label_info['has_export_invoice']);
		$label_info['has_export_invoice'] = false;

		try {
			if (!empty($label->exportInvoiceIN)) {
				$this->save_dhl_label_file('invoice', $shipment_id, base64_decode($label->exportInvoiceIN));
				$label_info['has_export_invoice'] = true;
			} elseif ($had_export_invoice) {
				// The old one no longer matches the shipment
				$this->delete_dhl_label_file('invoice', $shipment_id);
			}
		} catch (Exception $e) {
			PR_DHL()->log_msg(sprintf(__('The export invoice of shipment %1$s was not saved: %2$s', 'dhl-for-woocommerce'), $shipment_id, $e->getMessage()));
		}

		if ($warning !== '') {
			$label_info['warning'] = $warning;
		}

		return $label_info;
	}

	/**
	 * Saves a label in place of the file that an order has.
	 *
	 * The format comes from the label itself, since the settings can have changed after the label was made.
	 *
	 * @param array $label_info The label info of the order.
	 * @param string $content The label as DHL sent it.
	 *
	 * @return array The updated label info.
	 *
	 * @throws Exception If the label cannot be used or saved.
	 */
	protected function replace_label_file($label_info, $content)
	{
		// ZPL is sent as plain text, and always has this character that base64 does not have
		$data = strpos($content, '^') !== false ? $content : base64_decode($content);

		if (strpos($data, '%PDF') === 0) {
			$format = 'pdf';
		} elseif (strpos($data, "\x89PNG") === 0) {
			$format = 'png';
		} elseif (strpos($data, '^XA') !== false) {
			$format = 'zpl';
		} else {
			throw new Exception(__('DHL sent a label in an unknown format.', 'dhl-for-woocommerce'));
		}

		$file_info = $this->write_label_file($this->get_dhl_item_label_file_info($label_info['shipment_id'], $format), $data);
		$old_path = isset($label_info['label_path']) ? PR_DHL()->get_dhl_label_path($label_info['label_path']) : '';

		if (!empty($old_path) && $old_path !== $file_info->path && file_exists($old_path) && !unlink($old_path)) {
			PR_DHL()->log_msg(sprintf(__('DHL Label file could not be deleted: %s', 'dhl-for-woocommerce'), $old_path));
		}

		$label_info['label_path'] = $file_info->path;

		return $label_info;
	}

	/**
	 * Gets the delivery events of a shipment.
	 *
	 * @param string $shipment_id The shipment ID.
	 *
	 * @return object|null The shipment as DHL describes it, or null if DHL does not know it (yet).
	 *
	 * @throws Exception
	 */
	public function track_dhl_shipment($shipment_id)
	{
		return $this->api_client->track_shipment($shipment_id);
	}

	/**
	 * Books a pickup.
	 *
	 * @param array $handover_item The handover item as DHL defines it: "handoverID", "pickupDate", "pickupStartTime",
	 *                             "pickupEndTime", and "bags" for international or "shipments" for domestic pickups.
	 *
	 * @return array The "handover_id", the "date" (can be empty) and the "windows", each with a "start" and an "end".
	 *
	 * @throws Exception If DHL did not accept the pickup.
	 */
	public function request_pickup($handover_item)
	{
		try {
			return $this->api_client->request_pickup($handover_item);
		} catch (Exception $e) {
			throw $this->get_unconfirmed_error(
				$e,
				__('DHL may have booked the pickup anyway. If you try again, keep the same Handover ID.', 'dhl-for-woocommerce')
			);
		}
	}

	/**
	 * Adds an explanation to an error, unless DHL has really refused the request.
	 *
	 * @param Exception $error The error of the request.
	 * @param string $explanation What may have happened.
	 *
	 * @return Exception The error to throw.
	 */
	protected function get_unconfirmed_error($error, $explanation)
	{
		if ($error->getCode() === Client::ERROR_REFUSED) {
			return $error;
		}

		return new Exception($error->getMessage() . '<br />' . $explanation, $error->getCode());
	}

	/**
	 * Generates a handover ID, for when DHL does not make one.
	 *
	 * @return string The handover ID.
	 */
	public function get_handover_id()
	{
		return $this->api_client->get_handover_id();
	}

	/**
	 * Gets the documents for a pickup in China and saves them.
	 *
	 * @param string $handover_id The handover ID of the pickup. It must be safe to use in a file name.
	 *
	 * @return array The saved "files", each with the "type" and "key" for {@link get_dhl_label_file_info()},
	 *               and the "warning" of DHL, which can be empty.
	 *
	 * @throws Exception
	 */
	public function get_pickup_files($handover_id)
	{
		$documents = $this->api_client->get_pickup_label($handover_id);
		$files = array();

		if ($documents['handover_note'] !== '') {
			$this->save_dhl_label_file('pickup_note', $handover_id, base64_decode($documents['handover_note']));
			$files[] = array('type' => 'pickup_note', 'key' => $handover_id);
		}

		foreach ($documents['bag_labels'] as $index => $bag_label) {
			$key = $handover_id . '-' . ($index + 1);
			$this->save_dhl_label_file('bag_label', $key, base64_decode($bag_label));
			$files[] = array('type' => 'bag_label', 'key' => $key);
		}

		return array('files' => $files, 'warning' => $documents['warning']);
	}

	/**
	 * Checks the details of a shipment for a manifest.
	 *
	 * @param array $args The args of the shipment, like for {@link get_dhl_label()}.
	 *
	 * @return Item_Info The details for {@link send_manifest()}.
	 *
	 * @throws Exception If something that DHL needs is missing or not valid.
	 */
	public function get_manifest_item($args)
	{
		if ($args['order_details']['dhl_product'] === 'PDR') {
			throw new Exception(__('Returns cannot be sent with a manifest.', 'dhl-for-woocommerce'));
		}

		return new Item_Info($args, get_option('woocommerce_weight_unit'), PR_DHL()->is_crossborder_shipment($args['shipping_address']['country']));
	}

	/**
	 * Generates the ID for a new shipment.
	 *
	 * @param Item_Info $item_info The details of the shipment.
	 *
	 * @return string The shipment ID.
	 */
	public function get_new_shipment_id($item_info)
	{
		return $this->api_client->get_shipment_id($item_info->shipment['prefix'], $item_info->shipment['order_id']);
	}

	/**
	 * Sends DHL the details of shipments whose labels the shop prints itself.
	 *
	 * @param Item_Info[] $item_infos The details from {@link get_manifest_item()}, with the shipment IDs as keys.
	 *                                They must be all domestic or all international.
	 * @param array $shop_address The address of the shop, from {@link Item_Info::get_shop_address()}.
	 *
	 * @return array The "failed" shipments with the reasons, which of those are "unconfirmed" because DHL did not mention
	 *               them, the "warnings", the "routing" codes of domestic shipments, and if DHL gave them the
	 *               "handover_id" and "file_info".
	 *
	 * @throws Exception If DHL did not accept the manifest. The code is {@link Client::ERROR_REFUSED} when it was refused.
	 */
	public function send_manifest($item_infos, $shop_address)
	{
		$first = reset($item_infos);

		// The numbers of a shipment ID can have become an integer key
		$shipment_ids = array_map('strval', array_keys($item_infos));
		$response = $this->api_client->send_manifest($item_infos, $first->isCrossBorder, $shop_address, $this->country_code);

		$return = array(
			'failed' => $this->api_client->get_failed_closeouts($response, $shipment_ids),
			'warnings' => $this->api_client->get_closeout_warnings($response),
			'routing' => array(),
		);
		$return['unconfirmed'] = $return['failed'];

		if (isset($response->shipmentItems) && is_array($response->shipmentItems)) {

			foreach ($response->shipmentItems as $item) {

				if (isset($item->shipmentID, $item->responseStatus->code)) {
					unset($return['unconfirmed'][$item->shipmentID]);
				}

				$codes = array();

				foreach (array('deliveryDepotCode', 'primarySortCode', 'secondarySortCode') as $key) {
					if (!empty($item->$key) && is_string($item->$key)) {
						$codes[] = $item->$key;
					}
				}

				if (isset($item->shipmentID) && !empty($codes)) {
					$return['routing'][$item->shipmentID] = implode(' / ', $codes);
				}
			}
		}

		foreach ($return['unconfirmed'] as $shipment_id => $reason) {
			$return['failed'][$shipment_id] = __('DHL did not confirm this shipment.', 'dhl-for-woocommerce');
		}

		if (!empty($response->handoverID)) {
			$return['handover_id'] = $response->handoverID;
		}

		if (!empty($response->handoverNote) && count($return['failed']) < count($shipment_ids)) {

			$file_id = isset($return['handover_id']) ? $return['handover_id'] : date('YmdHis');

			try {
				$return['file_info'] = $this->save_dhl_label_file('closeout', $file_id, base64_decode($response->handoverNote));
				$return['handover_id'] = $file_id;
			} catch (Exception $e) {
				// DHL has the shipments by now, so never make it look like a failure
				$return['warnings'][] = $e->getMessage();
			}
		}

		return $return;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @since [*next-version*]
	 */
	public function close_out_shipment($shipment_ids = array())
	{

		$response = $this->api_client->close_out_labels($this->country_code, $shipment_ids);

		$return = array(
			'failed' => $this->api_client->get_failed_closeouts($response, $shipment_ids),
			'warnings' => $this->api_client->get_closeout_warnings($response),
		);

		// Without any accepted shipment there is nothing to hand over
		$listed = isset($response->shipmentItems) && is_array($response->shipmentItems) ? $response->shipmentItems : array();
		$return['all_failed'] = !empty($return['failed']) && count($return['failed']) >= max(count($shipment_ids), count($listed));

		if (!empty($response->handoverID)) {
			$return['handover_id'] = $response->handoverID;
		}

		if (!empty($response->handoverNote)) {

			// The file is named after the ID. A close out cannot be repeated, so never lose the file if there is no ID.
			$file_id = isset($return['handover_id']) ? $return['handover_id'] : date('YmdHis');

			try {
				$return['file_info'] = $this->save_dhl_label_file('closeout', $file_id, base64_decode($response->handoverNote));
				$return['handover_id'] = $file_id;
			} catch (Exception $e) {
				// DHL has closed out the shipments by now, so never make it look like a failure
				$return['warnings'][] = $e->getMessage();
			}
		}

		if (isset($response->responseStatus)) {

			foreach ($this->api_client->get_message_details($response->responseStatus) as $message) {
				$return['message'] = $message;
			}
		}

		return $return;
	}

	/**
	 * Retrieves the filename for DHL item label files.
	 *
	 * @param string $barcode The DHL item barcode.
	 * @param string $format The file format.
	 *
	 * @return string
	 * @since [*next-version*]
	 *
	 */
	public function get_dhl_item_label_file_name($barcode, $format = 'pdf')
	{
		// The barcode can come from the saved label info, so never let it add a path
		return sprintf('dhl-label-%s.%s', str_replace(array('/', '\\'), '', $barcode), $format);
	}

	/**
	 * Retrieves the filename for DHL closeout label file.
	 *
	 * @param string $barcode The DHL closeout id.
	 * @param string $format The file format.
	 *
	 * @return string
	 * @since [*next-version*]
	 *
	 */
	public function get_dhl_close_out_label_file_name($handover_id, $format = 'pdf')
	{
		return sprintf('dhl-closeout-%s.%s', $handover_id, $format);
	}

	/**
	 * Retrieves the file info for a DHL item label file.
	 *
	 * @param string $barcode The DHL item barcode.
	 * @param string $format The file format.
	 *
	 * @return object An object containing the file "path" and "url" strings.
	 * @since [*next-version*]
	 *
	 */
	public function get_dhl_item_label_file_info($barcode, $format = 'pdf')
	{
		$file_name = $this->get_dhl_item_label_file_name($barcode, $format);

		return (object)array(
			'path' => PR_DHL()->get_dhl_label_folder_dir() . $file_name,
			'url' => PR_DHL()->get_dhl_label_folder_url() . $file_name,
		);
	}

	/**
	 * Retrieves the file info for a DHL close out label file.
	 *
	 * @param string $barcode The DHL item barcode.
	 * @param string $format The file format.
	 *
	 * @return object An object containing the file "path" and "url" strings.
	 * @since [*next-version*]
	 *
	 */
	public function get_dhl_close_out_label_file_info($handover_id, $format = 'pdf')
	{
		$file_name = $this->get_dhl_close_out_label_file_name($handover_id, $format);

		return (object)array(
			'path' => PR_DHL()->get_dhl_label_folder_dir() . $file_name,
			'url' => PR_DHL()->get_dhl_label_folder_url() . $file_name,
		);
	}

	/**
	 * Retrieves the file info for any DHL label file, based on type.
	 *
	 * @param string $type The label type: "item" or "order".
	 * @param string $key The key: barcode for type "item", and order ID for type "order".
	 *
	 * @return object An object containing the file "path" and "url" strings.
	 * @since [*next-version*]
	 *
	 */
	public function get_dhl_label_file_info($type, $key)
	{

		if ($type == 'closeout') {
			return $this->get_dhl_close_out_label_file_info($key, 'pdf');
		}

		if ($type == 'invoice') {
			return $this->get_dhl_item_label_file_info('invoice-' . $key, 'pdf');
		}

		if ($type == 'pickup_note') {
			return $this->get_dhl_item_label_file_info('pickup-note-' . $key, 'pdf');
		}

		if ($type == 'bag_label') {
			return $this->get_dhl_item_label_file_info('bag-label-' . $key, 'pdf');
		}

		$label_format = strtolower($this->get_setting('dhl_label_format'));
		// Return info for "item" type
		return $this->get_dhl_item_label_file_info($key, $label_format);
	}

	/**
	 * Saves an item label file.
	 *
	 * @param string $type The label type: "item", or "order".
	 * @param string $key The key: barcode for type "item", and order ID for type "order".
	 * @param string $data The label file data.
	 *
	 * @return object The info for the saved label file, containing the "path" and "url".
	 *
	 * @throws Exception If failed to save the label file.
	 * @since [*next-version*]
	 *
	 */
	public function save_dhl_label_file($type, $key, $data)
	{
		// Get the file info based on type
		return $this->write_label_file($this->get_dhl_label_file_info($type, $key), $data);
	}

	/**
	 * Writes a label file.
	 *
	 * @param object $file_info The info of the file, containing the "path" and "url".
	 * @param string $data The label file data.
	 *
	 * @return object The same info.
	 *
	 * @throws Exception If failed to save the label file.
	 */
	protected function write_label_file($file_info, $data)
	{
		// Validate all file path including windows path
		if (validate_file($file_info->path) > 0 && validate_file($file_info->path) !== 2) {
			throw new Exception(__('Invalid file path!', 'dhl-for-woocommerce'));
		}

		$file_ret = file_put_contents($file_info->path, $data);

		if (empty($file_ret)) {
			throw new Exception(__('DHL label file cannot be saved!', 'dhl-for-woocommerce'));
		}

		return $file_info;
	}

	/**
	 * Deletes an AWB label file.
	 *
	 * @param string $type The label type: "item", "awb" or "order".
	 * @param string $key The key: barcode for type "item", AWB for type "awb" and order ID for type "order".
	 *
	 * @throws Exception If the file could not be deleted.
	 * @since [*next-version*]
	 *
	 */
	public function delete_dhl_label_file($type, $key)
	{
		// Get the file info based on type
		$file_info = $this->get_dhl_label_file_info($type, $key);

		// Do nothing if file does not exist
		if (!file_exists($file_info->path)) {
			return;
		}

		// Attempt to delete the file
		$res = unlink($file_info->path);

		// Throw error if the file could not be deleted
		if (!$res) {
			throw new Exception(__('DHL AWB Label could not be deleted!', 'dhl-for-woocommerce'));
		}
	}

	/**
	 * {@inheritdoc}
	 *
	 * @since [*next-version*]
	 */
	public function dhl_validate_field($key, $value)
	{
	}

}
