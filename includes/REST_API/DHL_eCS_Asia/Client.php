<?php

namespace PR\DHL\REST_API\DHL_eCS_Asia;

use Exception;
use PR\DHL\REST_API\API_Client;
use PR\DHL\REST_API\Interfaces\API_Auth_Interface;
use PR\DHL\REST_API\Interfaces\API_Driver_Interface;
use PR\DHL\Utils\Args_Parser;
use stdClass;

/**
 * The API client for DHL eCS.
 *
 * @since [*next-version*]
 */
class Client extends API_Client
{

	/**
	 * The code of exceptions for shipments that DHL has checked and refused.
	 *
	 * Any other failure leaves it open whether DHL has processed the shipment.
	 */
	const ERROR_REFUSED = 1;

	/**
	 * The origins for which DHL makes the handover IDs.
	 */
	const HANDOVER_ID_ORIGINS = array('IN', 'CN', 'HK', 'AU', 'SG', 'MY', 'TH', 'PH', 'NZ', 'JP', 'KR', 'TW');

	/**
	 * The DHL Pickup Account ID.
	 *
	 */
	protected $pickup_id;

	/**
	 * The DHL SoldTo Account ID
	 *
	 */
	protected $soldto_id;

	/**
	 * The language of the message
	 *
	 */
	protected $language = 'en';

	/**
	 * The version of the message
	 *
	 */
	protected $version = '1.4';

	/**
	 * {@inheritdoc}
	 *
	 * @param string $contact_name The contact name to use for creating orders.
	 * @since [*next-version*]
	 *
	 */
	public function __construct($pickup_id, $soldto_id, $base_url, API_Driver_Interface $driver, API_Auth_Interface $auth = null)
	{
		parent::__construct($base_url, $driver, $auth);

		$this->pickup_id = $pickup_id;
		$this->soldto_id = $soldto_id;
	}

	/**
	 * Create shipping label
	 *
	 * @param Item_Info $item_info The details of the shipment.
	 * @param string $shipment_id The ID for the new shipment, see {@link get_shipment_id()}.
	 *
	 * @since [*next-version*]
	 *
	 */
	public function create_label(Item_Info $item_info, $shipment_id)
	{

		$route = $this->shipping_label_route();

		$data = $this->item_info_to_request_data($item_info, $shipment_id);

		$response = $this->post($route, $data);
		$response_body = json_decode($response->body);
		$error_code = 0;

		if ($response->status === 200) {

			if ($this->is_successful($this->check_status_code($response_body))) {

				$label = $this->get_label_content($response_body);

				if ($label) {
					return $label;
				}

			} else {
				$error_code = static::ERROR_REFUSED;
			}
		}

		throw new Exception(
			sprintf(
				__('Failed to create label: %s', 'dhl-for-woocommerce'),
				$this->generate_error_details($response_body)
			),
			$error_code
		);
	}

	public function close_out_labels($country_code, $shipment_ids = array())
	{

		$route = $this->close_out_label_route();
		$shipment_items = array();

		if (is_array($shipment_ids) && count($shipment_ids) > 0) {

			foreach ($shipment_ids as $shipment_id) {
				$shipment_items[] = array(
					'shipmentID' => $shipment_id,
				);
			}

		}

		$data = array(
			'closeOutRequest' => array(
				'hdr' => array(
					'messageType' => $this->get_type('closeout'),
					'messageDateTime' => $this->get_datetime(),
					'messageVersion' => '1.3',
					'messageLanguage' => $this->get_language()
				),
				'bd' => array(
					'pickupAccountId' => $this->pickup_id,
					'soldToAccountId' => $this->soldto_id,
					'generateHandover' => 'Y',
					'handoverMethod' => 1,
				)
			)
		);

		$handover_id = '';

		if (!in_array($country_code, static::HANDOVER_ID_ORIGINS)) {
			$handover_id = $this->get_handover_id();
			$data['closeOutRequest']['bd']['handoverID'] = $handover_id;
			$data['closeOutRequest']['bd']['generateHandover'] = 'N';
		}

		if (count($shipment_items) > 0) {
			$data['closeOutRequest']['bd']['shipmentItems'] = $shipment_items;
		}

		$response = $this->post($route, $data);
		$response_body = json_decode($response->body);

		if ($response->status === 200) {

			$status_code = $this->check_status_code($response_body, 'closeOutResponse');

			if ($this->is_successful($status_code) || $status_code == 204) {

				$closeout = $response_body->closeOutResponse->bd;

				if (empty($closeout->handoverID)) {
					$closeout->handoverID = $handover_id;
				}

				return $closeout;

			}
		}

		throw new Exception(
			sprintf(
				__('Failed to close out label: %s', 'dhl-for-woocommerce'),
				$this->generate_error_details($response_body, 'closeOutResponse')
			)
		);

	}

	public function check_status_code($label_response, $response_type = 'labelResponse')
	{

		if (!isset($label_response->$response_type->bd->responseStatus->code)) {
			throw new Exception(__('Response status is not exist!', 'dhl-for-woocommerce'));
		}

		return $label_response->$response_type->bd->responseStatus->code;
	}

	/**
	 * Checks whether a status code means that DHL has processed the request.
	 *
	 * @param int|string $code The status code.
	 *
	 * @return bool True for "successful" (200) and "successful with warning" (300).
	 */
	protected function is_successful($code)
	{
		return $code == 200 || $code == 300;
	}

	public function get_label_content($label_response)
	{

		if (empty($label_response->labelResponse->bd->labels)) {
			return false;
		}

		foreach ($label_response->labelResponse->bd->labels as $info) {

			if (!empty($info->content) && !empty($info->shipmentID)) {
				return $info;
			}
		}

		return false;
	}

	/**
	 * Finds the shipments that DHL did not close out, since a close out can be partially successful.
	 *
	 * @param object $closeout The "bd" part of the close out response.
	 * @param string[] $shipment_ids The shipment IDs that were submitted. Leave empty to check all that DHL listed.
	 *
	 * @return string[] The reasons given by DHL, with the shipment IDs as keys.
	 */
	public function get_failed_closeouts($closeout, $shipment_ids)
	{

		$statuses = array();

		if (isset($closeout->shipmentItems) && is_array($closeout->shipmentItems)) {

			foreach ($closeout->shipmentItems as $item) {

				if (isset($item->shipmentID, $item->responseStatus->code)) {
					$statuses[$item->shipmentID] = $item->responseStatus;
				}
			}
		}

		if (empty($shipment_ids)) {
			$shipment_ids = array_keys($statuses);
		}

		$all_successful = isset($closeout->responseStatus->code) && $this->is_successful($closeout->responseStatus->code);
		$failed = array();

		foreach ($shipment_ids as $shipment_id) {

			if (!isset($statuses[$shipment_id])) {

				// Without a status for the shipment, only a fully successful close out confirms it
				if (!$all_successful) {
					$failed[$shipment_id] = __('DHL did not confirm the close out of this shipment.', 'dhl-for-woocommerce');
				}

			} elseif (!$this->is_successful($statuses[$shipment_id]->code)) {

				$failed[$shipment_id] = $this->get_status_text($statuses[$shipment_id]);
			}
		}

		return $failed;
	}

	/**
	 * Finds the warnings of a close out that DHL did accept.
	 *
	 * @param object $closeout The "bd" part of the close out response.
	 *
	 * @return string[] The warnings in plain text.
	 */
	public function get_closeout_warnings($closeout)
	{

		$warnings = array();
		$items = isset($closeout->shipmentItems) && is_array($closeout->shipmentItems) ? $closeout->shipmentItems : array();

		foreach (array_merge(array($closeout), $items) as $item) {

			if (isset($item->responseStatus->code) && $item->responseStatus->code == 300) {
				$shipment_id_text = isset($item->shipmentID) ? $item->shipmentID . ' - ' : '';
				$warnings[] = $shipment_id_text . $this->get_status_text($item->responseStatus);
			}
		}

		return $warnings;
	}

	/**
	 * Retrieves the message of a response status, along with its details.
	 *
	 * @param object $status The response status.
	 *
	 * @return string The message in plain text.
	 */
	protected function get_status_text($status)
	{

		$texts = array();

		if (!empty($status->message) && is_string($status->message)) {
			$texts[] = $status->message;
		}

		$texts = array_merge($texts, $this->get_message_details($status));

		return empty($texts) ? sprintf(__('DHL status code %s', 'dhl-for-woocommerce'), $status->code) : implode(' - ', $texts);
	}

	/**
	 * Retrieves the details of a response status.
	 *
	 * They are documented as a list of objects, but DHL's close out sample has plain text.
	 *
	 * @param object $status The response status.
	 *
	 * @return string[] The details in plain text.
	 */
	public function get_message_details($status)
	{

		$texts = array();
		$details = isset($status->messageDetails) ? $status->messageDetails : array();

		foreach (is_array($details) ? $details : array($details) as $detail) {

			$detail = isset($detail->messageDetail) ? $detail->messageDetail : $detail;

			if (!empty($detail) && is_string($detail)) {
				$texts[] = $detail;
			}
		}

		return $texts;
	}

	public function generate_error_details($label_response, $response_type = 'labelResponse')
	{

		$body = isset($label_response->$response_type->bd) ? $label_response->$response_type->bd : null;
		$items_keys = array(
			'labelResponse' => 'labels',
			'pickupResponse' => 'handoverItems',
			'pickupLabelResponse' => 'handoverItems',
		);
		$items_key = isset($items_keys[$response_type]) ? $items_keys[$response_type] : 'shipmentItems';

		$error_lists = isset($body->$items_key) ? $this->get_error_lists($body->$items_key) : '';
		$message_details = isset($body->responseStatus) ? $this->get_message_details($body->responseStatus) : array();

		$error_exception = '';

		if (!empty($body->responseStatus->message)) {
			$error_exception .= esc_html($body->responseStatus->message) . '<br /> ';
		}

		if (!empty($message_details)) {
			$error_exception .= 'Error Details: ' . implode('<br />', array_map('esc_html', $message_details)) . '<br />';
		}

		if (!empty($error_lists)) {
			$error_exception .= '<ul class = "wc_dhl_error">' . $error_lists . '</ul>';
		} elseif (empty($message_details)) {
			$error_exception .= __('DHL did not give a reason.', 'dhl-for-woocommerce');
		}

		return $error_exception;
	}

	public function get_error_lists($items)
	{

		$error_details = '';

		foreach ($items as $item) {

			// Shipments without a problem are listed as well
			if (!isset($item->responseStatus) || (isset($item->responseStatus->code) && $this->is_successful($item->responseStatus->code))) {
				continue;
			}

			$texts = $this->get_message_details($item->responseStatus);

			if (empty($texts) && !empty($item->responseStatus->message)) {
				$texts = array($item->responseStatus->message);
			}

			$item_id = isset($item->shipmentID) ? $item->shipmentID : (isset($item->handoverID) ? $item->handoverID : '');
			$shipment_id_text = empty($item_id) ? '' : $item_id . ' - ';

			foreach ($texts as $text) {
				$error_details .= '<li>' . esc_html($shipment_id_text . $text) . '</li>';
			}

		}

		return $error_details;
	}

	/**
	 * Get message type.
	 *
	 * @param string $type The type of the message.
	 *
	 * @return string The type of the message.
	 */
	protected function get_type($type = 'create')
	{

		if ($type == 'delete') {
			return 'DELETESHIPMENT';
		} elseif ($type == 'closeout') {
			return 'CLOSEOUT';
		} elseif ($type == 'create') {
			return 'LABEL';
		} elseif ($type == 'edit') {
			return 'EDITSHIPMENT';
		} elseif ($type == 'reprint') {
			return 'LABELREPRINT';
		} elseif ($type == 'track') {
			return 'TRACKITEM';
		} elseif ($type == 'pickup') {
			return 'PICKUP';
		} elseif ($type == 'pickup_label') {
			return 'PICKUPLABEL';
		} elseif ($type == 'manifest') {
			return 'MANIFEST';
		}
	}

	/**
	 * Get date time.
	 *
	 * @return string The date and time of the message.
	 */
	protected function get_datetime()
	{
		return date('c', time());
	}

	/**
	 * Get message language.
	 *
	 * @return string The language of the message.
	 */
	protected function get_language()
	{
		return $this->language;
	}

	/**
	 * Get message version.
	 *
	 * @return string The version of the message.
	 */
	protected function get_version()
	{
		return $this->version;
	}

	/**
	 * Generates the ID for a new shipment.
	 *
	 * @param string $prefix The customer prefix.
	 * @param string $id The order ID.
	 *
	 * @return string The shipment ID.
	 */
	public function get_shipment_id($prefix, $id)
	{
		$prefix = trim($prefix);
		return $prefix . $id . time();
	}

	/**
	 * Generates a handover ID, for when DHL does not make one.
	 *
	 * @return string The handover ID.
	 */
	public function get_handover_id()
	{
		return 'C' . date('YmdHis');
	}

	/**
	 * Transforms an item info object into a request data array.
	 *
	 * @param Item_Info $item_info The item info object to transform.
	 * @param string $shipment_id The ID for the new shipment.
	 *
	 * @return array The request data for the given item info object.
	 */
	protected function item_info_to_request_data(Item_Info $item_info, $shipment_id)
	{
		$shipment_item = array(
			//'returnAddress' 	=> $return_address,
//			'consigneeAddress' 	=> $this->get_consignee( $item_info ),
			'consigneeAddress' => $item_info->consignee,
			'shipmentID' => $shipment_id,
			'packageDesc' => $item_info->shipment['description'],
			'totalWeight' => $item_info->shipment['weight'],
			'totalWeightUOM' => $item_info->shipment['weightUom'],
			'dimensionUOM' => $item_info->shipment['dimensionUom'],
			'productCode' => $item_info->shipment['product_code'],
			'codValue' => $item_info->shipment['codValue'],
			'insuranceValue' => $item_info->shipment['insuranceValue'],
			'totalValue' => $item_info->shipment['items_value'],
			'currency' => $item_info->shipment['currency'],
			'remarks' => $item_info->shipment['remarks'],
			'shipmentPieces' => array(
				array(
					'pieceID' => $item_info->shipment['order_id'],
					'announcedWeight' => array(
						'weight' => $item_info->shipment['weight'],
						'unit' => $item_info->shipment['weightUom']
					),
					'billingReference1' => (string)$item_info->shipment['order_id'],
					'pieceDescription' => $item_info->shipment['description'],
					'codAmount' => $item_info->shipment['codValue'],
				)
			),
		);

		// Set cross-border fields
		if ($item_info->isCrossBorder) {
			$contents = $item_info->contents;
			$shipment_contents = array();

			foreach ($contents as $content) {

				$shipment_content = array(
					'skuNumber' => $content['sku'],
					'description' => $content['description'],
					'descriptionExport' => $content['descriptionExport'],
					'itemValue' => $content['value'],
					'itemQuantity' => $content['qty'],
					//				'netWeight' 			=> $content['weight'],
					//				'weightUOM' 			=> $item_info->shipment['weightUom'],
					'countryOfOrigin' => $content['origin'],
					'hsCode' => $content['hs_code'],
				);

				// Only declare products that do contain batteries, "00" means that there are none
				if (!empty($content['dangerous_goods']) && $content['dangerous_goods'] !== '00') {
					$shipment_content['contentIndicator'] = $content['dangerous_goods'];
				}

				if (!empty($content['manufacturer'])) {
					$shipment_content['manufacturerAddress'] = $content['manufacturer'];
				}

				$shipment_contents[] = $shipment_content;
			}

			$shipment_item['shipmentContents'] = $shipment_contents;

			if (!empty($item_info->shipment['incoterm'])) {
				$shipment_item['incoterm'] = $item_info->shipment['incoterm'];
			}

			if (!empty($item_info->shipment['dangerous_goods'])) {
				$shipment_item['contentIndicator'] = $item_info->shipment['dangerous_goods'];
			}
		}

		// Open Box is only available for domestic shipments
		if (!empty($item_info->shipment['obox_service']) && !$item_info->isCrossBorder) {
			$shipment_item['valueAddedServices']['valueAddedService'][] =
				array(
					'vasCode' => $item_info->shipment['obox_service']
				);
		}

		$request_data = array(
			'labelRequest' => array(
				'hdr' => array(
					'messageType' => $this->get_type(),
					'messageDateTime' => $this->get_datetime(),
					'messageVersion' => $this->get_version(),
					//'accessToken'		=> $token->token,
					'messageLanguage' => $this->get_language()
				),
				'bd' => array(
					'pickupAccountId' => $this->pickup_id,
					'soldToAccountId' => $this->soldto_id,
					'pickupAddress' => $item_info->shipper,
					'shipperAddress' => $item_info->shipper_address,
					'shipmentItems' => array($shipment_item),
					'label' => array(
						'format' => $item_info->body['label_format'],
						'layout' => $item_info->body['label_layout'],
						'pageSize' => $item_info->body['label_pagesize']
					)

				)
			)
		);

		$request_data = Args_Parser::unset_empty_values($request_data);

		// Added afterwards, because zero has a meaning in the fields for exports from India
		if (!empty($item_info->india_shipment)) {
			$request_data['labelRequest']['bd']['shipmentItems'][0] += $item_info->india_shipment;
		}

		foreach ($item_info->india_contents as $index => $fields) {
			$request_data['labelRequest']['bd']['shipmentItems'][0]['shipmentContents'][$index] += $fields;
		}

		return $request_data;
	}

	protected function get_consignee(Item_Info $item_info)
	{
		$consignee = $item_info->consignee;

		if (empty($consignee['district']) && !empty($consignee['state'])) {
			$consignee['district'] = $consignee['state'];
		}

		foreach ($consignee as $consignee_key => $consignee_val) {
			// If the field is empty do not pass it
			if (empty($consignee_val)) {
				unset($consignee[$consignee_key]);
			}
		}

		return $consignee;
	}

	/**
	 * Deletes an item from the remote API.
	 *
	 * @param int $shipment_id The ID of the shipment to delete.
	 *
	 * @return stdClass The response.
	 *
	 * @throws Exception
	 * @since [*next-version*]
	 *
	 */
	public function delete_label($shipment_id)
	{

		$route = $this->delete_label_route();

		$data = array(
			'deleteShipmentReq' => array(
				'hdr' => array(
					'messageType' => $this->get_type('delete'),
					'messageDateTime' => $this->get_datetime(),
					'messageVersion' => $this->get_version(),
					'messageLanguage' => $this->get_language()
				),
				'bd' => array(
					'pickupAccountId' => $this->pickup_id,
					'soldToAccountId' => $this->soldto_id,
					'shipmentItems' => array(
						array(
							'shipmentID' => $shipment_id,
						)
					),
				)
			)
		);

		$response = $this->post($route, $data);

		$response_body = json_decode($response->body);

		if ($response->status === 200) {

			if ($this->is_successful($this->check_status_code($response_body, 'deleteShipmentResp'))) {

				return $response_body->deleteShipmentResp->bd;

			}
		}

		// 202 is a validation failure. The other codes for a shipment are system errors, after which it may still exist.
		$is_refused = $response->status === 200
			&& isset($response_body->deleteShipmentResp->bd->shipmentItems[0]->responseStatus->code)
			&& $response_body->deleteShipmentResp->bd->shipmentItems[0]->responseStatus->code == 202;

		throw new Exception(
			sprintf(
				__('Failed to delete label: %s', 'dhl-for-woocommerce'),
				$this->generate_error_details($response_body, 'deleteShipmentResp')
			),
			$is_refused ? static::ERROR_REFUSED : 0
		);
	}

	/**
	 * Changes a shipment that DHL already has, and gets a new label for it.
	 *
	 * @param Item_Info $item_info The new details of the shipment.
	 * @param string $shipment_id The ID of the existing shipment.
	 *
	 * @return object The label, like the one from {@link create_label()}.
	 *
	 * @throws Exception
	 */
	public function edit_label(Item_Info $item_info, $shipment_id)
	{
		$data = $this->item_info_to_request_data($item_info, $shipment_id);
		$data['labelRequest']['hdr']['messageType'] = $this->get_type('edit');

		// Pieces are not part of this request. They hold the order ID, which DHL bills domestic shipments with.
		unset($data['labelRequest']['bd']['shipmentItems'][0]['shipmentPieces']);

		if (!$item_info->isCrossBorder) {
			$data['labelRequest']['bd']['shipmentItems'][0]['billingReference1'] = (string)$item_info->shipment['order_id'];
		}

		$response = $this->post($this->shipping_label_route() . '/Edit', $data);
		$response_body = json_decode($response->body);
		$error_code = 0;

		if ($response->status === 200) {

			if ($this->is_successful($this->check_status_code($response_body))) {

				$label = $this->get_label_content($response_body);

				if ($label) {
					return $label;
				}

			} else {
				$error_code = static::ERROR_REFUSED;
			}
		}

		throw new Exception(
			sprintf(
				__('Failed to change the label: %s', 'dhl-for-woocommerce'),
				$this->generate_error_details($response_body)
			),
			$error_code
		);
	}

	/**
	 * Gets the label of an existing shipment again.
	 *
	 * @param string $shipment_id The shipment ID.
	 *
	 * @return string The label as DHL sent it: base64 encoded for PDF and PNG, plain text for ZPL.
	 *
	 * @throws Exception
	 */
	public function reprint_label($shipment_id)
	{
		$data = $this->get_request_data('labelReprintRequest', 'reprint', '1.1', array(
			'shipmentItems' => array(
				array('shipmentID' => (string)$shipment_id),
			),
		));

		$response = $this->post($this->shipping_label_route() . '/Reprint', $data);
		$response_body = json_decode($response->body);

		if ($response->status === 200) {

			$this->check_status_code($response_body, 'labelReprintResponse');

			foreach ($this->get_list($response_body->labelReprintResponse->bd, 'shipmentItems') as $item) {

				if (isset($item->shipmentID) && $item->shipmentID == $shipment_id && !empty($item->content) && is_string($item->content)) {
					return $item->content;
				}
			}
		}

		throw new Exception(
			sprintf(
				__('Failed to reprint the label: %s', 'dhl-for-woocommerce'),
				$this->generate_error_details($response_body, 'labelReprintResponse')
			)
		);
	}

	/**
	 * Gets the delivery events of a shipment.
	 *
	 * @param string $shipment_id The shipment ID.
	 *
	 * @return object|null The shipment with its "events", or null if DHL does not know it (yet).
	 *
	 * @throws Exception
	 */
	public function track_shipment($shipment_id)
	{
		$data = $this->get_request_data('trackItemRequest', 'track', '1.0', array(
			'trackingReferenceNumber' => array((string)$shipment_id),
		));

		$response = $this->post('rest/v3/Tracking', $data);
		$response_body = json_decode($response->body);

		if ($response->status === 200) {

			$status_code = $this->check_status_code($response_body, 'trackItemResponse');

			foreach ($this->get_list($response_body->trackItemResponse->bd, 'shipmentItems') as $item) {

				if (isset($item->shipmentID) && $item->shipmentID == $shipment_id) {
					return $item;
				}
			}

			if ($this->is_successful($status_code)) {
				return null;
			}
		}

		throw new Exception(
			sprintf(
				__('Failed to get the tracking events: %s', 'dhl-for-woocommerce'),
				$this->generate_error_details($response_body, 'trackItemResponse')
			)
		);
	}

	/**
	 * Books a pickup.
	 *
	 * @param array $handover_item The handover item as DHL defines it, see {@link \PR_DHL_API_eCS_Asia::request_pickup()}.
	 *
	 * @return array The "handover_id", the "date" (can be empty) and the "windows", each with a "start" and an "end".
	 *
	 * @throws Exception If DHL did not accept the pickup. The message has the available times, when DHL gives them.
	 */
	public function request_pickup($handover_item)
	{
		$data = $this->get_request_data('pickupRequest', 'pickup', '1.2', array(
			'handoverItems' => array($handover_item),
		));

		$response = $this->post('rest/v2/Order/Shipment/Pickup', $data);
		$response_body = json_decode($response->body);
		$windows = array();
		$error_code = 0;

		if ($response->status === 200) {

			$status_code = $this->check_status_code($response_body, 'pickupResponse');
			$items = $this->get_list($response_body->pickupResponse->bd, 'handoverItems');
			$item = empty($items) ? new stdClass() : $items[0];
			$windows = $this->get_pickup_windows($item);

			// There is one handover, so its own status decides
			$item_code = isset($item->responseStatus->code) ? $item->responseStatus->code : $status_code;

			if ($this->is_successful($item_code) && ($this->is_successful($status_code) || $status_code == 204)) {

				return array(
					'handover_id' => empty($item->handoverID) ? (isset($handover_item['handoverID']) ? $handover_item['handoverID'] : '') : (string)$item->handoverID,
					'date' => empty($item->actualPickupDate) || $item->actualPickupDate === 'null' ? '' : (string)$item->actualPickupDate,
					'windows' => $windows,
				);
			}

			$error_code = static::ERROR_REFUSED;
		}

		$error = sprintf(
			__('Failed to book the pickup: %s', 'dhl-for-woocommerce'),
			$this->generate_error_details($response_body, 'pickupResponse')
		);

		if (!empty($windows)) {
			$error .= '<br />' . __('DHL can pick up at these times:', 'dhl-for-woocommerce') . '<ul>';

			foreach ($windows as $window) {
				$error .= '<li>' . esc_html($window['start'] . ' - ' . $window['end']) . '</li>';
			}

			$error .= '</ul>';
		}

		throw new Exception($error, $error_code);
	}

	/**
	 * Retrieves the pickup times from a handover item of DHL.
	 *
	 * @param object $item The handover item.
	 *
	 * @return array[] A list of times, each with a "start" and an "end".
	 */
	protected function get_pickup_windows($item)
	{
		$windows = array();

		if (!isset($item->pickupWindows) || !is_object($item->pickupWindows)) {
			return $windows;
		}

		foreach ($this->get_list($item->pickupWindows, 'pickupWindow') as $window) {

			if (!empty($window->pickupStartDateTime) && !empty($window->pickupEndDateTime)) {
				$windows[] = array(
					'start' => (string)$window->pickupStartDateTime,
					'end' => (string)$window->pickupEndDateTime,
				);
			}
		}

		return $windows;
	}

	/**
	 * Gets the documents for a pickup in China.
	 *
	 * @param string $handover_id The handover ID of the pickup.
	 *
	 * @return array The "handover_note" (base64 encoded PDF, can be empty), the "bag_labels" (list of the same)
	 *               and the "warning" of DHL (can be empty), for example when the bag labels have expired.
	 *
	 * @throws Exception If DHL has neither of them.
	 */
	public function get_pickup_label($handover_id)
	{
		$data = $this->get_request_data('pickupLabelRequest', 'pickup_label', '1.2', array(
			'handoverItems' => array(
				array('handoverID' => (string)$handover_id),
			),
		));

		$response = $this->post('rest/v2/Order/Shipment/PickupLabel', $data);
		$response_body = json_decode($response->body);

		if ($response->status === 200) {

			$this->check_status_code($response_body, 'pickupLabelResponse');

			foreach ($this->get_list($response_body->pickupLabelResponse->bd, 'handoverItems') as $item) {

				$bag_labels = array();

				foreach ($this->get_list($item, 'bags') as $bag) {
					foreach ($this->get_list($bag, 'bagLabel') as $bag_label) {
						if (!empty($bag_label) && is_string($bag_label)) {
							$bag_labels[] = $bag_label;
						}
					}
				}

				$handover_note = !empty($item->handoverNote) && is_string($item->handoverNote) ? $item->handoverNote : '';

				if ($handover_note !== '' || !empty($bag_labels)) {
					$has_problem = isset($item->responseStatus->code) && !$this->is_successful($item->responseStatus->code);

					return array(
						'handover_note' => $handover_note,
						'bag_labels' => $bag_labels,
						'warning' => $has_problem ? $this->get_status_text($item->responseStatus) : '',
					);
				}
			}
		}

		throw new Exception(
			sprintf(
				__('Failed to get the pickup label: %s', 'dhl-for-woocommerce'),
				$this->generate_error_details($response_body, 'pickupLabelResponse')
			)
		);
	}

	/**
	 * Sends the details of shipments whose labels the shop prints itself.
	 *
	 * DHL accepts up to 100 shipments at a time, either all domestic or all international.
	 *
	 * @param Item_Info[] $item_infos The details of the shipments, with the shipment IDs as keys.
	 * @param bool $is_cross_border Whether the shipments are international.
	 * @param array $shipper_address The address of the shop, mandatory for international shipments.
	 * @param string $country_code The country of the shop.
	 *
	 * @return object The "bd" part of the response.
	 *
	 * @throws Exception
	 */
	public function send_manifest($item_infos, $is_cross_border, $shipper_address, $country_code)
	{
		$handover_id = ($is_cross_border && in_array($country_code, static::HANDOVER_ID_ORIGINS)) ? '' : $this->get_handover_id();

		// The fields of a label request that a manifest has too
		$item_fields = array_flip(array(
			'consigneeAddress', 'shipmentID', 'packageDesc', 'totalWeight', 'totalWeightUOM', 'productCode', 'incoterm',
			'contentIndicator', 'codValue', 'insuranceValue', 'totalValue', 'currency', 'remarks', 'valueAddedServices',
		));
		$content_fields = array_flip(array(
			'skuNumber', 'description', 'descriptionExport', 'itemValue', 'itemQuantity', 'contentIndicator', 'countryOfOrigin', 'hsCode',
		));
		$address_fields = array_flip(array(
			'companyName', 'name', 'address1', 'address2', 'address3', 'city', 'state', 'country', 'postCode', 'phone', 'email', 'idNumber', 'idType',
		));
		$shipment_items = array();

		// Only domestic addresses have a district
		if (!$is_cross_border) {
			$address_fields['district'] = true;
		}

		foreach ($item_infos as $shipment_id => $item_info) {
			$data = $this->item_info_to_request_data($item_info, (string)$shipment_id);
			$label_item = $data['labelRequest']['bd']['shipmentItems'][0];
			$shipment_item = array_intersect_key($label_item, $item_fields);
			$shipment_item['consigneeAddress'] = array_intersect_key($shipment_item['consigneeAddress'], $address_fields);

			if (!empty($label_item['shipmentContents'])) {
				foreach ($label_item['shipmentContents'] as $content) {
					$shipment_item['shipmentContents'][] = array_intersect_key($content, $content_fields);
				}
			}

			if (!$is_cross_border) {
				$shipment_item['billingReference1'] = (string)$item_info->shipment['order_id'];
				// The shop has to print the routing codes on its labels
				$shipment_item['isRoutingInfoRequired'] = 'Y';

				// Shorter than on a label request
				if (isset($shipment_item['consigneeAddress']['companyName'])) {
					$shipment_item['consigneeAddress']['companyName'] = mb_substr($shipment_item['consigneeAddress']['companyName'], 0, 30, 'UTF-8');
				}

				// DHL only accepts multiples of 500 dong within Vietnam, here for the insurance too
				if (!empty($shipment_item['insuranceValue']) && $shipment_item['currency'] === 'VND' && $shipment_item['consigneeAddress']['country'] === 'VN') {
					$shipment_item['insuranceValue'] = max(500, round($shipment_item['insuranceValue'] / 500) * 500);
				}
			}

			$shipment_items[] = $shipment_item;
		}

		$body = array(
			'generateHandover' => empty($handover_id) ? 'Y' : 'N',
			'handoverMethod' => 1,
		);

		if (!empty($handover_id)) {
			$body['handoverID'] = $handover_id;
		}

		if (!empty($shipper_address)) {
			$body['shipperAddress'] = array_intersect_key($shipper_address, $address_fields);
		}

		$body['shipmentItems'] = $shipment_items;

		$route = 'rest/v2/Order/Shipment/Manifest' . ($is_cross_border ? '' : '/Domestic');
		$response = $this->post($route, $this->get_request_data('manifestRequest', 'manifest', '1.3', $body));
		$response_body = json_decode($response->body);
		$error_code = 0;

		if ($response->status === 200) {

			$status_code = $this->check_status_code($response_body, 'manifestResponse');

			if ($this->is_successful($status_code) || $status_code == 204) {

				$manifest = $response_body->manifestResponse->bd;

				if (empty($manifest->handoverID)) {
					$manifest->handoverID = $handover_id;
				}

				return $manifest;
			}

			$error_code = static::ERROR_REFUSED;
		}

		throw new Exception(
			sprintf(
				__('Failed to send the manifest: %s', 'dhl-for-woocommerce'),
				$this->generate_error_details($response_body, 'manifestResponse')
			),
			$error_code
		);
	}

	/**
	 * Builds the data of a request.
	 *
	 * @param string $root The name of the request.
	 * @param string $type The type of the message, see {@link get_type()}.
	 * @param string $version The version of the message.
	 * @param array $body The body, without the accounts.
	 *
	 * @return array The request data.
	 */
	protected function get_request_data($root, $type, $version, $body)
	{
		return array(
			$root => array(
				'hdr' => array(
					'messageType' => $this->get_type($type),
					'messageDateTime' => $this->get_datetime(),
					'messageVersion' => $version,
					'messageLanguage' => $this->get_language()
				),
				'bd' => array(
					'pickupAccountId' => $this->pickup_id,
					'soldToAccountId' => $this->soldto_id,
				) + $body
			)
		);
	}

	/**
	 * Retrieves a list from a response, in which a single entry is not always wrapped in a list.
	 *
	 * @param object $parent The part of the response that has the list.
	 * @param string $key The name of the list.
	 *
	 * @return array The list, empty if there is none.
	 */
	protected function get_list($parent, $key)
	{
		if (empty($parent->$key)) {
			return array();
		}

		return is_array($parent->$key) ? array_values($parent->$key) : array($parent->$key);
	}

	/**
	 * Prepares an API route with the customer namespace and EKP.
	 *
	 * @return string
	 * @since [*next-version*]
	 *
	 */
	protected function shipping_label_route()
	{
		return 'rest/v2/Label';
	}

	/**
	 * Prepares an API route for deleting label.
	 *
	 * @return string
	 * @since [*next-version*]
	 *
	 */
	protected function delete_label_route()
	{
		return $this->shipping_label_route() . '/Delete';
	}

	/**
	 * Prepares a CloseOut API route.
	 *
	 * @return string
	 * @since [*next-version*]
	 *
	 */
	protected function close_out_label_route()
	{
		return 'rest/v2/Order/Shipment/CloseOut';
	}

}
