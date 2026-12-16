<?php

namespace PR\DHL\REST_API\DHL_eCS_Asia;

use Exception;
use PR\DHL\Utils\Args_Parser;

/**
 * A class that represents a Deutsche Post item, which corresponds to a WooCommerce order.
 *
 * @since [*next-version*]
 */
class Item_Info
{

	/**
	 * The maximum weights in DHL's documentation, as: products, origins, destinations ("*" for all), grams.
	 *
	 * Combinations that DHL does not list are not checked.
	 */
	const MAX_WEIGHTS = array(
		array('PKD,PPS', 'SG,TH,MY,PH,AU,NZ,CN,HK,IN,JP,KR,TW', '*', 2000),
		array('PKM,PPM', 'TH,CN,HK,IN', '*', 2000),
		array('PLD', 'SG,TH,AU,NZ', '*', 20000),
		array('PLT', 'SG,TH,CN,HK,IN', 'US', 6500),
		array('PLT', 'SG,CN,HK,NZ', 'AU', 20000),
		array('PLT', 'CN,HK', 'GB', 20000),
		array('PLT', 'HK', 'JP', 20000),
		// Listed for PLE only, but shipments to the US are always sent as PLT
		array('PLT,PLE', 'AU', 'US', 6500),
		array('PDO', 'TH,MY', '*', 30000),
	);

	/**
	 * The postcodes that DHL accepts, as: products ("*" for all), pattern, example.
	 */
	const POSTCODE_FORMATS = array(
		'AU' => array('*', '/^\d{4}\z/', '2000'),
		'GB' => array('*', '/^[A-Z]{1,2}\d[A-Z\d]? \d[A-Z]{2}\z/', 'SW1A 1AA'),
		'US' => array('*', '/^(\d{5}|\d{5}-\d{4}|\d{9})\z/', '12345, 12345-6789'),
		'DE' => array('PLT,PLE', '/^\d{5}\z/', '12345'),
		'FR' => array('PLT,PLE', '/^\d{5}\z/', '12345'),
		'MY' => array('PLT,PLE', '/^\d{5}\z/', '12345'),
		'TH' => array('PLT,PLE', '/^\d{5}\z/', '12345'),
	);

	/**
	 * The number of different products that DHL accepts in an international shipment.
	 */
	const MAX_CONTENTS = 10;

	/**
	 * The origins from which DHL does not list any parcel product to the United States.
	 */
	const ORIGINS_WITHOUT_US_PARCELS = array('PH', 'NZ', 'JP', 'KR', 'TW');

	/**
	 * The shipper's details for exports from India, as: field of DHL, name of the setting, maximum length.
	 */
	const INDIA_SHIPPER_FIELDS = array(
		'gstin' => array('gstIN', 'GSTIN', 15),
		'iec' => array('iecNumber', 'IEC Number', 20),
		'bank_ad_code' => array('bankAdCode', 'Bank AD Code', 20),
		'bank_account' => array('bankAc', 'Bank Account Number', 30),
		'bank_ifsc' => array('bankIfsc', 'Bank IFSC', 30),
	);

	/**
	 * The reason of export that makes a shipment from India a CSB-V shipment.
	 */
	const INDIA_REASON_COMMERCIAL = '3';

	/**
	 * The order id
	 *
	 * @since [*next-version*]
	 *
	 * @var int
	 */
	public $order_id;

	/**
	 * The array of body information.
	 *
	 * @since [*next-version*]
	 *
	 * @var array
	 */
	public $body = array();

	/**
	 * The array of shipment information.
	 *
	 * @since [*next-version*]
	 *
	 * @var array
	 */
	public $shipment = array();

	/**
	 * The array of shipment pieces information.
	 *
	 * @since [*next-version*]
	 *
	 * @var array
	 */
	public $shipment_pieces;

	/**
	 * The array of order recipient information.
	 *
	 * @since [*next-version*]
	 *
	 * @var array
	 */
	public $recipient = array();

	/**
	 * The array of consignee information sub-arrays.
	 *
	 * @since [*next-version*]
	 *
	 * @var array[]
	 */
	public $consignee = array();

	/**
	 * The array of shipper information sub-arrays.
	 *
	 * @since [*next-version*]
	 *
	 * @var array[]
	 */
	public $shipper = array();

	/**
	 * The array of shipper address and tax information sub-arrays.
	 *
	 * @since [*next-version*]
	 *
	 * @var array[]
	 */
	public $shipper_address_w_tax = array();

	/**
	 * The shipper address to send, empty if the shipment does not need one.
	 *
	 * @var array
	 */
	public $shipper_address = array();

	/**
	 * The fields for the shipment that DHL only has for exports from India.
	 *
	 * @var array
	 */
	public $india_shipment = array();

	/**
	 * The fields for the products that DHL only has for exports from India, with the indexes of the contents as keys.
	 *
	 * @var array[]
	 */
	public $india_contents = array();

	/**
	 * The array of content item information sub-arrays.
	 *
	 * @since [*next-version*]
	 *
	 * @var array[]
	 */
	public $contents = array();

	/**
	 * The units of measurement used for weights in the input args.
	 *
	 * @since [*next-version*]
	 *
	 * @var string
	 */
	protected $weightUom;

	/**
	 * Is the shipment cross-border or domestic
	 *
	 * @since [*next-version*]
	 *
	 * @var boolean
	 */
	public $isCrossBorder;

	/**
	 * The destination country code
	 *
	 * @since [*next-version*]
	 *
	 * @var string
	 */
	public $destinationCountry;

	/**
	 * Constructor.
	 *
	 * @param array $args The arguments to parse.
	 * @param string $weightUom The units of measurement used for weights in the input args.
	 *
	 * @throws Exception If some data in $args did not pass validation.
	 * @since [*next-version*]
	 *
	 */
	public function __construct($args, $uom, $isCrossBorder)
	{
		//$this->parse_args( $args );
		$this->weightUom = $uom;
		$this->isCrossBorder = $isCrossBorder;
		$this->destinationCountry = isset($args['shipping_address']['country']) ? $args['shipping_address']['country'] : '';

		$this->parse_args($args, $uom);

	}

	/**
	 * Parses the arguments and sets the instance's properties.
	 *
	 * @param array $args The arguments to parse.
	 *
	 * @throws Exception If some data in $args did not pass validation.
	 * @since [*next-version*]
	 *
	 */
	protected function parse_args($args)
	{

		$settings = $args['dhl_settings'];
		$recipient_info = $args['shipping_address'] + $settings;
		$shipping_info = $args['order_details'] + $settings;
		$items_info = $args['items'];

		$this->body = Args_Parser::parse_args($shipping_info, $this->get_body_info_schema());
		$this->shipment = Args_Parser::parse_args($shipping_info, $this->get_shipment_info_schema());
		$this->consignee = Args_Parser::parse_args($this->fit_address($recipient_info), $this->get_recipient_info_schema());

		if ($args['order_details']['dhl_product'] == 'SDP') {
			$this->shipper = Args_Parser::parse_args($this->fit_address($settings, 'dhl_'), $this->get_shipper_info_schema());
		}

		if ($this->isCrossBorder) {
			// Without a tax ID or details for India this address is not sent, so then it does not matter whether it fits
			$has_tax_id = isset($settings['dh_tax_id_type']) && $settings['dh_tax_id_type'] != 'none';
			$has_india_info = !empty($settings['india']) && array_filter(array_intersect_key($settings['india'], static::INDIA_SHIPPER_FIELDS));

			$this->shipper_address_w_tax = Args_Parser::parse_args(
				($has_tax_id || $has_india_info) ? $this->fit_address($settings, 'dhl_') : $settings,
				$this->get_shipper_address_w_tax_info_schema()
			);

			if (!empty($this->shipper_address_w_tax['fiscalIdType'])) {
				$this->shipper_address = $this->shipper_address_w_tax;
			}
		}

		$this->contents = array();
		foreach ($items_info as $item_info) {
			$this->contents[] = Args_Parser::parse_args($item_info, $this->get_content_item_info_schema());
		}

		if ($this->isCrossBorder && $this->is_from_india()) {
			$this->parse_india_info($settings, $args['order_details'], array_values($items_info));
		}

		$this->validate_weight();
		$this->validate_postcode();

		if ($this->shipment['product_code'] === 'PDR' && !$this->isCrossBorder) {
			$this->turn_into_return($settings);
		}

		// The products are only sent for international shipments
		if ($this->isCrossBorder && count($this->contents) > static::MAX_CONTENTS) {
			throw new Exception(sprintf(
				__('DHL accepts at most %1$d different products in an international shipment, this order has %2$d. Please split the order.', 'dhl-for-woocommerce'),
				static::MAX_CONTENTS,
				count($this->contents)
			));
		}
	}

	/**
	 * Makes the customer the shipper and the shop the recipient.
	 *
	 * @param array $settings The settings args, which contain the address of the shop.
	 *
	 * @throws Exception If the address of the shop is not complete.
	 */
	protected function turn_into_return($settings)
	{
		if (empty($settings['dhl_country']) || $settings['dhl_country'] !== $this->destinationCountry) {
			throw new Exception(__('The parcel is returned to the "Pickup / Shipper Address" in the DHL settings. Please select the country of your store there.', 'dhl-for-woocommerce'));
		}

		// Addresses in Vietnam often have no postcode
		if (empty($settings['dhl_city']) || (empty($settings['dhl_postcode']) && $this->destinationCountry !== 'VN')) {
			throw new Exception(__('The parcel is returned to the "Pickup / Shipper Address" in the DHL settings. Please enter the city and postcode there.', 'dhl-for-woocommerce'));
		}

		$this->shipper_address = $this->consignee;
		// DHL accepts shorter company names for shippers than for recipients
		$this->shipper_address['companyName'] = $this->string_length_sanitization($this->consignee['companyName'], 30);
		$this->consignee = Args_Parser::parse_args($this->fit_address($settings, 'dhl_'), $this->get_shipper_info_schema());

		// These are services for the delivery to a customer
		$this->shipment['codValue'] = 0;
		$this->shipment['obox_service'] = '';
	}

	/**
	 * Retrieves the address of the shop in the form that DHL needs.
	 *
	 * @param array $settings The settings args, which contain the address of the shop.
	 *
	 * @return array The address, without the empty fields.
	 *
	 * @throws Exception If the address of the shop is not complete.
	 */
	public function get_shop_address($settings)
	{
		if (empty($settings['dhl_country'])) {
			throw new Exception(__('Base "Country" is empty!', 'dhl-for-woocommerce'));
		}

		return Args_Parser::unset_empty_values(
			Args_Parser::parse_args($this->fit_address($settings, 'dhl_'), $this->get_shipper_info_schema())
		);
	}

	/**
	 * Checks whether the shop is in India, where DHL needs more information for exports.
	 *
	 * @return bool
	 */
	protected function is_from_india()
	{
		return PR_DHL()->get_base_country() === 'IN';
	}

	/**
	 * Parses the fields that DHL only has for exports from India.
	 *
	 * @param array $settings The settings args.
	 * @param array $order_details The order args.
	 * @param array[] $items_info The args of the products, in the same order as the contents.
	 *
	 * @throws Exception If something that DHL needs is missing or not valid.
	 */
	protected function parse_india_info($settings, $order_details, $items_info)
	{
		$info = isset($settings['india']) ? $settings['india'] : array();
		$order_info = isset($order_details['india']) ? $order_details['india'] : array();

		$this->add_india_shipper_info($info);

		$reason = isset($order_info['export_reason']) ? (string)$order_info['export_reason'] : '';
		$igst_status = isset($info['igst_status']) ? $info['igst_status'] : '';
		$is_commercial = $reason === static::INDIA_REASON_COMMERCIAL;
		$is_ewaybill = isset($info['ewaybill']) && $info['ewaybill'] === 'yes';

		if (($is_commercial || $is_ewaybill) && !in_array($igst_status, array('A', 'B', 'C'), true)) {
			throw new Exception(__('Please select the "IGST Payment Status" in the DHL settings. DHL needs it for CSB-V and e-waybill shipments.', 'dhl-for-woocommerce'));
		}

		if (in_array($reason, array('0', '1', '2', '3'), true)) {
			$this->india_shipment = $this->get_india_invoice($order_info) + array('reasonOfExport' => $reason);
		}

		if ($is_commercial) {

			$terms = $this->clean_text(isset($info['terms_of_invoice']) ? $info['terms_of_invoice'] : '');
			$length = mb_strlen($terms, 'UTF-8');

			if ($length < 3 || $length > 25) {
				throw new Exception(__('The "Terms of Invoice" in the DHL settings must have 3 to 25 characters. DHL needs them for CSB-V shipments.', 'dhl-for-woocommerce'));
			}

			$this->india_shipment['reverseCharge'] = (isset($info['reverse_charge']) && $info['reverse_charge'] === 'yes') ? 'TRUE' : 'FALSE';
			$this->india_shipment['igstPaymentStatus'] = $igst_status;
			$this->india_shipment['termsOfInvoice'] = $terms;
		}

		foreach ($this->contents as $index => $content) {

			$item = $items_info[$index];
			$fields = array();

			// Without payment of IGST, the rate still belongs on the invoice but there are no amounts
			$is_igst_paid = $is_ewaybill && $igst_status === 'C';
			$igst_rate = 0;
			$cess_rate = 0;

			if ($is_commercial || $is_igst_paid) {
				$igst_rate = isset($item['igst_rate']) && $item['igst_rate'] !== '' ? $item['igst_rate'] : (isset($info['igst_rate']) ? $info['igst_rate'] : '');
				$igst_rate = $this->get_tax_rate($igst_rate, 'IGST', $content['description']);
			}

			if ($is_igst_paid && isset($item['cess_rate']) && $item['cess_rate'] !== '') {
				$cess_rate = $this->get_tax_rate($item['cess_rate'], 'Cess', $content['description']);
			}

			if ($is_commercial) {
				$fields['igstRate'] = $igst_rate;
				// The item value is the price after discounts
				$fields['discount'] = 0;
				$fields['commodityUnder3C'] = (isset($item['under_3c']) && $item['under_3c'] === 'yes') ? 'TRUE' : 'FALSE';
				$fields['meis'] = (isset($item['meis']) && $item['meis'] === 'yes') ? 'TRUE' : 'FALSE';
			}

			if ($is_ewaybill) {
				$total = $content['value'] * $content['qty'];

				// Exports only have integrated tax, never central or state tax
				$fields['cgstAmount'] = 0;
				$fields['sgstAmount'] = 0;
				$fields['igstAmount'] = $is_igst_paid ? $this->float_round_sanitization($total * $igst_rate / 100, 2) : 0;
				$fields['cessAmount'] = $is_igst_paid ? $this->float_round_sanitization($total * $cess_rate / 100, 2) : 0;
			}

			if (!empty($fields)) {
				$this->india_contents[$index] = $fields;
			}
		}
	}

	/**
	 * Adds the registration and bank details of a shop in India to the shipper address.
	 *
	 * @param array $info The settings for India.
	 *
	 * @throws Exception If one of the details is too long, since a shortened one would be wrong.
	 */
	protected function add_india_shipper_info($info)
	{
		$fields = array();

		foreach (static::INDIA_SHIPPER_FIELDS as $key => $field) {

			list($name, $label, $max) = $field;
			$value = $this->clean_text(isset($info[$key]) ? $info[$key] : '');

			if (mb_strlen($value, 'UTF-8') > $max) {
				throw new Exception(sprintf(
					__('The "%1$s" in the DHL settings is too long, DHL accepts at most %2$d characters.', 'dhl-for-woocommerce'),
					$label,
					$max
				));
			}

			if ($value !== '') {
				$fields[$name] = $value;
			}
		}

		if (empty($fields)) {
			return;
		}

		if (empty($this->shipper_address)) {
			$this->shipper_address = $this->shipper_address_w_tax;
			// Without its type, DHL cannot tell what the ID is
			unset($this->shipper_address['fiscalId']);
		}

		$this->shipper_address += $fields;
	}

	/**
	 * Retrieves the invoice number and date of an export from India.
	 *
	 * @param array $order_info The order args for India.
	 *
	 * @return array The fields for DHL.
	 *
	 * @throws Exception If the number or date is missing or not valid.
	 */
	protected function get_india_invoice($order_info)
	{
		$number = $this->clean_text(isset($order_info['invoice_number']) ? $order_info['invoice_number'] : '');
		$date = trim(isset($order_info['invoice_date']) ? (string)$order_info['invoice_date'] : '');
		$length = mb_strlen($number, 'UTF-8');

		if ($length < 1 || $length > 20) {
			throw new Exception(__('The "Invoice Number" must have 1 to 20 characters.', 'dhl-for-woocommerce'));
		}

		if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $date, $parts) || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
			throw new Exception(__('The "Invoice Date" is not valid. Example of the format that DHL needs: 2026-01-31', 'dhl-for-woocommerce'));
		}

		return array('invoiceNumber' => $number, 'invoiceDate' => $date);
	}

	/**
	 * Checks a tax rate.
	 *
	 * @param mixed $rate The rate in percent.
	 * @param string $tax The name of the tax.
	 * @param string $product The name of the product.
	 *
	 * @return float The rate.
	 *
	 * @throws Exception If it is not a rate from 0 to 100.
	 */
	protected function get_tax_rate($rate, $tax, $product)
	{
		if (!is_numeric($rate) || $rate < 0 || $rate > 100) {
			throw new Exception(sprintf(
				__('Please enter the "%1$s Rate" of the product "%2$s", from 0 to 100. You can find it in the shipping data of the product.', 'dhl-for-woocommerce'),
				$tax,
				esc_html($product)
			));
		}

		return $this->float_round_sanitization($rate, 2);
	}

	/**
	 * Prepares the address of a product's manufacturer, which DHL needs for the United States.
	 *
	 * @param array $info The address args.
	 * @param string $country The country in which the product was made.
	 * @param string $product The name of the product.
	 *
	 * @return array The address for DHL, empty if there is none to send.
	 *
	 * @throws Exception If only a part of the address was entered.
	 */
	protected function get_manufacturer_address($info, $country, $product)
	{
		if ($this->destinationCountry !== 'US' || !is_array($info)) {
			return array();
		}

		$address = array('email' => $this->email_sanitization(isset($info['email']) ? $info['email'] : ''));
		$limits = array(
			'name' => 50,
			'address_1' => 50,
			'address_2' => 50,
			'city' => 40,
			'state' => 50,
			'postcode' => 10,
			'phone' => 26,
		);
		$names = array('address_1' => 'address1', 'address_2' => 'address2', 'postcode' => 'postCode');

		foreach ($limits as $key => $max) {
			$address[isset($names[$key]) ? $names[$key] : $key] = $this->string_length_sanitization(isset($info[$key]) ? $info[$key] : '', $max);
		}

		$address = array_filter($address, 'strlen');

		if (empty($address)) {
			return array();
		}

		if (!isset($address['name'], $address['address1'])) {
			throw new Exception(sprintf(
				__('The manufacturer address of the product "%s" is not complete. Please enter at least the name and address 1, or leave all of it empty.', 'dhl-for-woocommerce'),
				esc_html($product)
			));
		}

		// DHL needs at least 2 characters
		if (isset($address['state']) && mb_strlen($address['state'], 'UTF-8') < 2) {
			unset($address['state']);
		}

		$address['country'] = $country;

		return $address;
	}

	/**
	 * Checks whether the shipment is too heavy for its DHL product and destination.
	 *
	 * @throws Exception If the shipment is too heavy.
	 */
	protected function validate_weight()
	{
		$product = $this->shipment['product_code'];
		$origin = PR_DHL()->get_base_country();

		foreach (static::MAX_WEIGHTS as $rule) {

			list($products, $origins, $destination, $max_weight) = $rule;

			if (
				in_array($product, explode(',', $products), true)
				&& in_array($origin, explode(',', $origins), true)
				&& in_array($destination, array('*', $this->destinationCountry), true)
				&& $this->shipment['weight'] > $max_weight
			) {
				throw new Exception(sprintf(
					__('The shipment weighs %1$s kg, but DHL accepts at most %2$s kg for this DHL product and destination.', 'dhl-for-woocommerce'),
					$this->shipment['weight'] / 1000,
					$max_weight / 1000
				));
			}
		}
	}

	/**
	 * Checks whether the postcode of the recipient has the format that DHL needs for the country.
	 *
	 * @throws Exception If DHL would refuse the postcode.
	 */
	protected function validate_postcode()
	{
		$postcode = $this->consignee['postCode'];

		if (isset(static::POSTCODE_FORMATS[$this->destinationCountry])) {

			list($products, $pattern, $example) = static::POSTCODE_FORMATS[$this->destinationCountry];

			if (
				($products === '*' || in_array($this->shipment['product_code'], explode(',', $products), true))
				&& !preg_match($pattern, $postcode)
			) {
				throw new Exception(sprintf(
					__('The shipping "Postcode" is not valid for %1$s. Example of the format that DHL needs: %2$s', 'dhl-for-woocommerce'),
					$this->destinationCountry,
					$example
				));
			}
		}

		if (mb_strlen($postcode, 'UTF-8') > 10) {
			throw new Exception(__('The shipping "Postcode" is too long for DHL, which accepts at most 10 characters.', 'dhl-for-woocommerce'));
		}
	}

	/**
	 * Retrieves the args scheme to use with {@link Args_Parser} for header info.
	 *
	 * @return array
	 * @since [*next-version*]
	 *
	 */
	protected function get_body_info_schema()
	{

		// Closures in PHP 5.3 do not inherit class context
		// So we need to copy $this into a lexical variable and pass it to closures manually
		$self = $this;

		return array(
			'label_format' => array(
				'default' => ''
			),
			'label_layout' => array(
				'default' => ''
			),
			'label_pagesize' => array(
				'default' => '400x600'
			)
		);
	}

	/**
	 * Retrieves the args scheme to use with {@link Args_Parser} for base item info.
	 *
	 * @return array
	 * @since [*next-version*]
	 *
	 */
	protected function get_shipment_info_schema()
	{

		// Closures in PHP 5.3 do not inherit class context
		// So we need to copy $this into a lexical variable and pass it to closures manually
		$self = $this;

		return array(
			'order_id' => array(
				'error' => __('Shipment "Order ID" is empty!', 'dhl-for-woocommerce'),
			),
			'prefix' => array(
				'default' => '',
				'validate' => function ($prefix) {
					Item_Info::validate_prefix($prefix);
				},
			),
			'description' => array(
				'default' => '',
				'validate' => function ($value) {

					if (empty($value) && $this->isCrossBorder) {
						throw new Exception(__('Shipment "Description" is empty!', 'dhl-for-woocommerce'));
					}
				},
				'sanitize' => function ($value) use ($self) {

					return $self->string_length_sanitization($value, 50);
				},
			),
			'weight' => array(
				'error' => __('Order "Weight" is empty!', 'dhl-for-woocommerce'),
				'validate' => function ($weight) use ($self) {
					if (!is_numeric($weight) || $weight <= 0) {
						throw new Exception(__('The order "Weight" must be a positive number', 'dhl-for-woocommerce'));
					}
				},
				'sanitize' => function ($weight) use ($self) {

					$weight = $self->maybe_convert_to_grams($weight, $self->weightUom);

					// DHL only accepts whole grams and the weight cannot be zero
					return max($weight, 1);
				}
			),
			'weightUom' => array(
				'sanitize' => function ($uom) use ($self) {

					return ($uom != 'G') ? 'G' : $uom;
				}
			),
			'dimensionUom' => array(
				'default' => 'CM'
			),
			'dhl_product' => array(
				'rename' => 'product_code',
				'error' => __('"DHL Product" is empty!', 'dhl-for-woocommerce'),
				'sanitize' => function ($value) use ($self) {
					// For United States, only PLT product is available
					if ($self->destinationCountry === 'US' && !in_array(PR_DHL()->get_base_country(), Item_Info::ORIGINS_WITHOUT_US_PARCELS, true)) {
						return 'PLT';
					}
					return $value;
				}
			),
			'duties' => array(
				'rename' => 'incoterm',
				'default' => '',
				'validate' => function ($value) {

					if (empty($value) && $this->isCrossBorder) {
						throw new Exception(__('Shipment "Duties" is empty!', 'dhl-for-woocommerce'));
					}
				},
				'sanitize' => function ($value) use ($self) {
					// For United States, only DDP is accepted
					if ($self->destinationCountry === 'US') {
						return 'DDP';
					}
					return $value;
				}
			),
			'items_value' => array(
				'error' => __('Shipment "Value" is empty!', 'dhl-for-woocommerce'),
				'validate' => function ($value) {
					if (!is_numeric($value)) {
						throw new Exception(__('The order "value" must be a number', 'dhl-for-woocommerce'));
					}
				},
				'sanitize' => function ($value, $args) use ($self) {

					// DHL only accepts multiples of 500 dong within Vietnam
					if ($self->destinationCountry === 'VN' && !$self->isCrossBorder && isset($args['currency']) && $args['currency'] === 'VND') {
						return round(floatval($value) / 500) * 500;
					}

					return $self->float_round_sanitization($value, 2);
				}
			),
			'currency' => array(
				'error' => __('Shop "Currency" is empty!', 'dhl-for-woocommerce'),
			),
			'cod_value' => array(
				'default' => 0,
				'rename' => 'codValue',
				'sanitize' => function ($value, $args) use ($self) {
					if (isset($args['is_cod']) && $args['is_cod'] == 'yes') {
						$value = $self->float_round_sanitization($value, 2);
					} else {
						$value = 0;
					}
					return $value;
				}
			),
			'order_note' => array(
				'default' => '',
				'rename' => 'remarks',
				'sanitize' => function ($value) use ($self) {

					return $self->string_length_sanitization($value, $self->isCrossBorder ? 200 : 50);
				},
			),
			'insurance_value' => array(
				'default' => 0,
				'rename' => 'insuranceValue',
				'validate' => function ($value, $args) {
					if (isset($args['additional_insurance']) && $args['additional_insurance'] == 'yes' && empty($value)) {
						throw new Exception(__('The "Insurance Value" cannot be empty', 'dhl-for-woocommerce'));
					}
				},
				'sanitize' => function ($value, $args) use ($self) {
					if (isset($args['additional_insurance']) && $args['additional_insurance'] == 'yes') {

						$value = $self->float_round_sanitization($value, 2);

					} else {
						$value = 0;
					}
					return $value;
				}
			),
			'obox_service' => array(
				'default' => '',
				'sanitize' => function ($value) use ($self) {

					if (isset($value) && $value == 'yes') {
						$value = 'OBOX';
					} else {
						$value = '';
					}

					return $value;
				}
			),
			'dangerous_goods' => array(
				'default' => ''
			)
		);
	}

	/**
	 * Retrieves the args scheme to use with {@link Args_Parser} for parsing order recipient info.
	 *
	 * @return array
	 * @since [*next-version*]
	 *
	 */
	protected function get_recipient_info_schema()
	{

		// Closures in PHP 5.3 do not inherit class context
		// So we need to copy $this into a lexical variable and pass it to closures manually
		$self = $this;

		return array(
			'name' => array(
				'error' => __('Recipient is empty!', 'dhl-for-woocommerce'),
				'validate' => function ($value) use ($self) {

					if ($self->clean_text($value) === '') {
						throw new Exception(__('Recipient is empty!', 'dhl-for-woocommerce'));
					}
				},
				'sanitize' => function ($value) use ($self) {

					return $self->string_length_sanitization($value, $self->isCrossBorder ? 30 : 50);
				},
			),
			'phone' => array(
				'default' => '',
				'sanitize' => function ($phone) use ($self) {

					return $self->string_length_sanitization($phone, 20);
				}
			),
			'company' => array(
				'default' => '',
				'rename' => 'companyName',
				'sanitize' => function ($value) use ($self) {

					return $self->string_length_sanitization($value, $self->isCrossBorder ? 30 : 50);
				},
			),
			'email' => array(
				'default' => '',
				'sanitize' => function ($email) use ($self) {

					return $self->email_sanitization($email);
				},
			),
			'address_1' => array(
				'rename' => 'address1',
				'error' => __('Shipping "Address 1" is empty!', 'dhl-for-woocommerce'),
				'validate' => function ($value) use ($self) {

					if ($self->clean_text($value) === '') {
						throw new Exception(__('Shipping "Address 1" is empty!', 'dhl-for-woocommerce'));
					}
				},
			),
			'address_2' => array(
				'rename' => 'address2',
				'default' => '',
			),
			'address_3' => array(
				'rename' => 'address3',
				'default' => '',
			),
			'city' => array(
				'validate' => function ($value) {

					if (empty($value) && $this->isCrossBorder) {
						throw new Exception(__('Shipping "City" is empty!', 'dhl-for-woocommerce'));
					}
				},
				'sanitize' => function ($value) use ($self) {

					return $self->string_length_sanitization($value, $self->isCrossBorder ? 30 : 40);
				},
			),
			'postcode' => array(
				'rename' => 'postCode',
				'error' => __('Shipping "Postcode" is empty!', 'dhl-for-woocommerce'),
				'sanitize' => function ($value) use ($self) {

					return $self->postcode_sanitization($value);
				},
			),
			'district' => array(
				'default' => '',
				'sanitize' => function ($value) use ($self) {

					return $self->string_length_sanitization($value, 40);
				},
			),
			'state' => array(
				'default' => '',
				'sanitize' => function ($value) use ($self) {

					return $self->string_length_sanitization($value, 20);
				},
			),
			'country' => array(
				'error' => __('Shipping "Country" is empty!', 'dhl-for-woocommerce'),
				'validate' => function ($value) use ($self) {

					if ($self->clean_text($value) === '') {
						throw new Exception(__('Shipping "Country" is empty!', 'dhl-for-woocommerce'));
					}
				},
			),
		);
	}

	/**
	 * Retrieves the args scheme to use with {@link Args_Parser} for parsing order pickup shipment info.
	 *
	 * @return array
	 * @since [*next-version*]
	 *
	 */
	protected function get_shipper_info_schema()
	{

		// Closures in PHP 5.3 do not inherit class context
		// So we need to copy $this into a lexical variable and pass it to closures manually
		$self = $this;

		return array(
			'dhl_contact_name' => array(
				'rename' => 'name',
				'error' => __('"Account Name" in settings is empty.', 'dhl-for-woocommerce'),
				'sanitize' => function ($name) use ($self) {

					if (empty($name)) {
						throw new Exception(
							__('"Account Name" in settings is empty.', 'dhl-for-woocommerce')
						);
					}

					return $self->string_length_sanitization($name, 30);
				}
			),
			'dhl_company' => array(
				'rename' => 'companyName',
				'default' => '',
				'sanitize' => function ($value) use ($self) {

					return $self->string_length_sanitization($value, 30);
				},
			),
			'dhl_phone' => array(
				'rename' => 'phone',
				'default' => '',
				'sanitize' => function ($value) use ($self) {

					return $self->string_length_sanitization($value, 20);
				},
			),
			'dhl_email' => array(
				'rename' => 'email',
				'default' => '',
				'sanitize' => function ($email) use ($self) {

					return $self->email_sanitization($email);
				},
			),
			'dhl_address_1' => array(
				'rename' => 'address1',
				'error' => __('Base "Address 1" is empty!', 'dhl-for-woocommerce'),
				'sanitize' => function ($name) use ($self) {

					if (empty($name)) {
						throw new Exception(
							__('Base "Address 1" is empty!', 'dhl-for-woocommerce')
						);
					}

					return $name;
				}
			),
			'dhl_address_2' => array(
				'rename' => 'address2',
				'default' => '',
			),
			'dhl_address_3' => array(
				'rename' => 'address3',
				'default' => '',
			),
			'dhl_city' => array(
				'rename' => 'city',
				'error' => __('Base "City" is empty!', 'dhl-for-woocommerce'),
				'sanitize' => function ($value) use ($self) {

					return $self->string_length_sanitization($value, $self->isCrossBorder ? 30 : 40);
				},
			),
			'dhl_district' => array(
				'rename' => 'district',
				'default' => '',
				'sanitize' => function ($value) use ($self) {

					return $self->string_length_sanitization($value, 40);
				},
			),
			'dhl_postcode' => array(
				'rename' => 'postCode',
				'error' => __('Base "Postcode" is empty!', 'dhl-for-woocommerce'),
			),
			'dhl_state' => array(
				'rename' => 'state',
				'default' => '',
				'sanitize' => function ($value) use ($self) {

					return $self->string_length_sanitization($value, 20);
				},
			),
			'dhl_country' => array(
				'rename' => 'country',
				'error' => __('Base "Country" is empty!', 'dhl-for-woocommerce'),
			)
		);
	}

	/**
	 * Retrieves the args scheme to use with {@link Args_Parser} for parsing order shipper tax info.
	 *
	 * @return array
	 * @since [*next-version*]
	 *
	 */
	protected function get_shipper_address_w_tax_info_schema()
	{

		// Closures in PHP 5.3 do not inherit class context
		// So we need to copy $this into a lexical variable and pass it to closures manually
		$self = $this;

		return array(
			'dhl_contact_name' => array(
				'rename' => 'name',
				'error' => __('"Account Name" in settings is empty.', 'dhl-for-woocommerce'),
				'sanitize' => function ($name) use ($self) {

					if (empty($name)) {
						throw new Exception(
							__('"Account Name" in settings is empty.', 'dhl-for-woocommerce')
						);
					}

					return $self->string_length_sanitization($name, 30);
				}
			),
			'dhl_company' => array(
				'rename' => 'companyName',
				'default' => '',
				'sanitize' => function ($value) use ($self) {

					return $self->string_length_sanitization($value, 30);
				},
			),
			'dhl_phone' => array(
				'rename' => 'phone',
				'default' => '',
				'sanitize' => function ($value) use ($self) {

					return $self->string_length_sanitization($value, 20);
				},
			),
			'dhl_email' => array(
				'rename' => 'email',
				'default' => '',
				'sanitize' => function ($email) use ($self) {

					return $self->email_sanitization($email);
				},
			),
			'dhl_address_1' => array(
				'rename' => 'address1',
				'error' => __('Base "Address 1" is empty!', 'dhl-for-woocommerce'),
				'sanitize' => function ($name) use ($self) {

					if (empty($name)) {
						throw new Exception(
							__('Base "Address 1" is empty!', 'dhl-for-woocommerce')
						);
					}

					return $name;
				}
			),
			'dhl_address_2' => array(
				'rename' => 'address2',
				'default' => '',
			),
			'dhl_address_3' => array(
				'rename' => 'address3',
				'default' => '',
			),
			'dhl_city' => array(
				'rename' => 'city',
				'error' => __('Base "City" is empty!', 'dhl-for-woocommerce'),
				'sanitize' => function ($value) use ($self) {

					return $self->string_length_sanitization($value, $self->isCrossBorder ? 30 : 40);
				},
			),
			'dhl_district' => array(
				'rename' => 'district',
				'default' => '',
				'sanitize' => function ($value) use ($self) {

					return $self->string_length_sanitization($value, 40);
				},
			),
			'dhl_postcode' => array(
				'rename' => 'postCode',
				'error' => __('Base "Postcode" is empty!', 'dhl-for-woocommerce'),
			),
			'dhl_state' => array(
				'rename' => 'state',
				'default' => '',
				'sanitize' => function ($value) use ($self) {

					return $self->string_length_sanitization($value, 20);
				},
			),
			'dhl_country' => array(
				'rename' => 'country',
				'error' => __('Base "Country" is empty!', 'dhl-for-woocommerce'),
			),
			'dh_tax_id_type' => array(
				'rename' => 'fiscalIdType',
				'error' => __('You must select a "Shipper Tax ID Type", or select "-- No Shipper Tax ID --" to continue without a Shipper Tax ID.', 'dhl-for-woocommerce'),
				'sanitize' => function ($value, $args) use ($self) {
					if ($value == 'none') {
						return '';
					} else {
						return $self->string_length_sanitization($value, 50);
					}

				}
			),
			'dh_tax_id' => array(
				'default' => '',
				'rename' => 'fiscalId',
				'validate' => function ($value, $args) {
					if (isset($args['dh_tax_id_type']) && $args['dh_tax_id_type'] != 'none' && $args['dh_tax_id_type'] != 4 && empty($value)) {
						throw new Exception (
							__('You must provide a "Shipper Tax ID", or to continue without a Shipper Tax ID you must select "-- No Shipper Tax ID --" for "Shipper Tax ID Type"."', 'dhl-for-woocommerce')
						);
					}
				},
				'sanitize' => function ($value, $args) use ($self) {
					return $self->string_length_sanitization($value, 50);
				}
			),

		);
	}


	/**
	 * Retrieves the args scheme to use with {@link Args_Parser} for parsing order content item info.
	 *
	 * @return array
	 * @since [*next-version*]
	 *
	 */
	protected function get_content_item_info_schema()
	{
		// Closures in PHP 5.3 do not inherit class context
		// So we need to copy $this into a lexical variable and pass it to closures manually
		$self = $this;

		return array(
			'hs_code' => array(
				'default' => '',
				'validate' => function ($hs_code) use ($self) {
					$length = is_string($hs_code) ? strlen($hs_code) : 0;

					// For United States, 10-digit HS Code is mandatory
					if ($self->destinationCountry === 'US') {
						if (empty($length)) {
							throw new Exception(
								__('The HS Code is missing. This is mandatory for United States shipments and must be 10 digits. It can be added by editing the products shipping data', 'dhl-for-woocommerce')
							);
						}
						if ($length !== 10) {
							throw new Exception(
								__('The HS Code for United States shipments must be exactly 10 digits', 'dhl-for-woocommerce')
							);
						}
					} else {
						// For other destinations
						if (empty($length)) {
							if ($self->isCrossBorder && $self->is_from_india()) {
								throw new Exception(
									__('The HS Code is missing. This is mandatory for shipments from India. It can be added by editing the products shipping data', 'dhl-for-woocommerce')
								);
							}
							return;
						}

						if ($length < 6 || $length > 20) {
							throw new Exception(
								__('Item HS Code must be between 6 and 20 characters long', 'dhl-for-woocommerce')
							);
						}
					}
				},
			),
			'item_description' => array(
				'rename' => 'description',
				'default' => '',
				'sanitize' => function ($description) use ($self) {

					return $self->string_length_sanitization($description, $self->is_from_india() ? 30 : 50);
				}
			),
			'item_export' => array(
				'rename' => 'descriptionExport',
				'default' => '',
				'sanitize' => function ($description) use ($self) {

					return $self->string_length_sanitization($description, 50);
				}
			),
			'product_id' => array(
				'error' => __('Item "Product ID" is empty!', 'dhl-for-woocommerce'),
			),
			'sku' => array(
				'error' => __('Item "Product SKU" is empty!', 'dhl-for-woocommerce'),
				'sanitize' => function ($value) use ($self) {

					return $self->string_length_sanitization($value, $self->is_from_india() ? 15 : 50);
				},
			),
			'item_value' => array(
				'rename' => 'value',
				'default' => 0,
				'sanitize' => function ($value) use ($self) {

					return $self->float_round_sanitization($value, 2);
				}
			),
			'origin' => array(
				'default' => PR_DHL()->get_base_country(),
			),
			'dangerous_goods' => array(
				'default' => ''
			),
			'manufacturer' => array(
				'default' => array(),
				'sanitize' => function ($value, $args) use ($self) {

					return $self->get_manufacturer_address(
						$value,
						empty($args['origin']) ? PR_DHL()->get_base_country() : $args['origin'],
						isset($args['item_description']) ? $args['item_description'] : ''
					);
				}
			),
			'qty' => array(
				'validate' => function ($qty) {

					if (!is_numeric($qty) || $qty < 1) {

						throw new Exception(
							__('Item quantity must be more than 1', 'dhl-for-woocommerce')
						);

					}
				},
			),
			'item_weight' => array(
				'rename' => 'weight',
				'sanitize' => function ($weight) use ($self) {

					$weight = $self->maybe_convert_to_grams($weight, $self->weightUom);
					$weight = ($weight > 1) ? $weight : 1;
					return $weight;
				}
			)
		);
	}

	/**
	 * Converts a given weight into grams, if necessary.
	 *
	 * @param float $weight The weight amount.
	 * @param string $uom The unit of measurement of the $weight parameter..
	 *
	 * @return float The potentially converted weight.
	 * @since [*next-version*]
	 *
	 */
	protected function maybe_convert_to_grams($weight, $uom)
	{
		$weight = floatval($weight);

		switch ($uom) {
			case 'kg':
				$weight = $weight * 1000;
				break;
			case 'lb':
			case 'lbs': // WooCommerce's own name for pounds
				$weight = $weight * 453.59237;
				break;
			case 'oz':
				$weight = $weight * 28.349523125;
				break;
		}

		return round($weight);
	}

	protected function float_round_sanitization($float, $numcomma)
	{

		$float = floatval($float);

		return round($float, $numcomma);
	}

	protected function string_length_sanitization($string, $max)
	{

		$max = intval($max);

		// Count characters, not bytes. Cutting through a Thai or Chinese character leaves
		// invalid UTF-8 behind, which makes it impossible to encode the request as JSON.
		return mb_substr($this->clean_text($string), 0, $max, 'UTF-8');
	}

	/**
	 * Removes the "|" character, which DHL does not accept in any text.
	 *
	 * @param string $text The text to clean.
	 *
	 * @return string The cleaned text.
	 */
	protected function clean_text($text)
	{
		return trim(preg_replace('/ *\| */', ' ', (string)$text));
	}

	/**
	 * Writes British postcodes the way DHL needs them: in capitals, with a space before the last three characters.
	 *
	 * @param string $postcode The postcode.
	 *
	 * @return string The postcode.
	 */
	protected function postcode_sanitization($postcode)
	{
		$postcode = $this->clean_text($postcode);

		if ($this->destinationCountry === 'GB') {
			$postcode = preg_replace('/(...)\z/', ' $1', strtoupper(preg_replace('/\s+/', '', $postcode)));
		}

		return $postcode;
	}

	/**
	 * Leaves out an email address that is too long for DHL, since a shortened one would belong to someone else.
	 *
	 * @param string $email The email address.
	 *
	 * @return string The email address, or an empty string if DHL cannot accept it.
	 */
	protected function email_sanitization($email)
	{
		$email = trim((string)$email);

		return (strlen($email) > 50 || strpos($email, '|') !== false) ? '' : $email;
	}

	/**
	 * Moves the text that does not fit in an address line to the next line, so that nothing of the address gets lost.
	 *
	 * @param array $info The args that contain the address lines.
	 * @param string $prefix The prefix of the address line keys.
	 *
	 * @return array The args with address lines that DHL can accept.
	 *
	 * @throws Exception If the address is too long for all of the lines together.
	 */
	protected function fit_address($info, $prefix = '')
	{
		$limits = $this->isCrossBorder ? array(50, 50, 30) : array(60, 60, 60);

		$joined = $info;
		$text = '';

		foreach (array_keys($limits) as $index) {
			$key = $prefix . 'address_' . ($index + 1);
			$text = trim($text . ' ' . $this->clean_text(isset($info[$key]) ? $info[$key] : ''));
			$joined[$key] = '';
		}

		$joined[$prefix . 'address_1'] = $text;

		// Keep the lines and words whole where possible. Otherwise fill up the lines, and as a last resort break words.
		foreach (array(array($info, true), array($joined, true), array($joined, false)) as $attempt) {

			list($fitted, $between_words) = $attempt;
			$rest = '';

			foreach ($limits as $index => $limit) {

				$key = $prefix . 'address_' . ($index + 1);
				$line = $this->clean_text($rest . ' ' . (isset($fitted[$key]) ? $fitted[$key] : ''));
				$rest = '';

				if (mb_strlen($line, 'UTF-8') > $limit) {

					$space = $between_words ? mb_strrpos(mb_substr($line, 0, $limit + 1, 'UTF-8'), ' ', 0, 'UTF-8') : 0;
					$length = ($space > $limit / 2) ? $space : $limit;

					$rest = mb_substr($line, $length, null, 'UTF-8');
					$line = mb_substr($line, 0, $length, 'UTF-8');
				}

				$fitted[$key] = $line;
			}

			if ($rest === '') {
				return $fitted;
			}
		}

		throw new Exception(
			($prefix === '')
				? __('The shipping address is too long for DHL. Please shorten it in the order.', 'dhl-for-woocommerce')
				: __('The pickup / shipper address is too long for DHL. Please shorten it in the DHL settings.', 'dhl-for-woocommerce')
		);
	}

	/**
	 * Checks whether DHL can accept shipment IDs that start with a given customer prefix.
	 *
	 * @param string $prefix The customer prefix.
	 *
	 * @throws Exception If the prefix is empty or contains characters that DHL does not accept.
	 */
	public static function validate_prefix($prefix)
	{
		$prefix = trim((string)$prefix);

		if ($prefix === '') {
			throw new Exception(__('The "Customer Prefix" in the DHL settings is empty. DHL provides this prefix and requires it in every shipment ID.', 'dhl-for-woocommerce'));
		}

		if (!preg_match('/^[A-Za-z0-9~_.:]+\z/', $prefix)) {
			throw new Exception(__('The "Customer Prefix" in the DHL settings can only contain letters, numbers and the characters ~ _ . :', 'dhl-for-woocommerce'));
		}
	}

}
