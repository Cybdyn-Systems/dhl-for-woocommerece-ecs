<?php

namespace PR\DHL\REST_API\Drivers;

use PR\DHL\REST_API\Interfaces\API_Driver_Interface;
use PR\DHL\REST_API\Request;
use PR\DHL\REST_API\Response;
use PR_DHL_WC;

/**
 * A REST API driver decorator that automatically logs requests and responses.
 *
 * This is a REST API driver DECORATOR class, which means that it is not a standalone driver but instead decorates
 * another driver. It does so to log the parameters and return values of the "inner" driver.
 *
 * Credentials, access tokens, personal data and label files are masked before anything is written to the log.
 *
 * @since [*next-version*]
 *
 * @see API_Driver_Interface
 */
class Logging_Driver implements API_Driver_Interface
{
	/**
	 * The text that replaces masked values in the log.
	 */
	const MASK = '[REDACTED]';

	/**
	 * Keys whose values are always masked. Compared in lower case, without dashes and underscores.
	 *
	 * @var string[]
	 */
	protected static $masked_keys = array(
		// Credentials
		'authorization', 'cookie', 'setcookie', 'clientid', 'clientsecret', 'password',
		'token', 'accesstoken', 'refreshtoken',
		// Personal data
		'name', 'companyname', 'phone', 'email', 'idnumber', 'idtype', 'fiscalid', 'remarks',
		'notificationemail', 'specialinstructions', 'recipientname', 'recipientsignature', 'deliveryimage', 'enhancedpod',
		'ppodrecipientname', 'ppodrecipientsign',
	);

	/**
	 * Keys that hold base64 encoded or raw files. Compared in the same way as the masked keys.
	 *
	 * @var string[]
	 */
	protected static $file_keys = array('content', 'handovernote', 'exportinvoicein', 'baglabel', 'ppodlabel');

	/**
	 * The plugin instance.
	 *
	 * @since [*next-version*]
	 *
	 * @var PR_DHL_WC
	 */
	protected $plugin;

	/**
	 * The driver to decorate.
	 *
	 * @since [*next-version*]
	 *
	 * @var API_Driver_Interface
	 */
	protected $driver;

	/**
	 * Constructor.
	 *
	 * @param PR_DHL_WC $plugin The plugin instance to use for logging.
	 * @param API_Driver_Interface $driver The driver instance to decorate.
	 * @since [*next-version*]
	 *
	 */
	public function __construct(PR_DHL_WC $plugin, API_Driver_Interface $driver)
	{
		$this->plugin = $plugin;
		$this->driver = $driver;
	}

	/**
	 * {@inheritdoc}
	 *
	 * Before invoking the inner driver's {@link send()} method, it logs the request data.
	 * The response returned from the inner driver is also logged, after which it is returned.
	 *
	 * @since [*next-version*]
	 */
	public function send(Request $request)
	{
		// Log the request
		$this->log_request('Request:', $request);

		// Send the request using the inner driver
		$response = $this->driver->send($request);

		// Log the response
		$this->log_response('Response:', $response);

		// Return the response from the inner driver
		return $response;
	}

	/**
	 * Logs a request.
	 *
	 * @param string $message Prefix message to include in the log.
	 * @param Request $request The request to log.
	 * @since [*next-version*]
	 *
	 */
	protected function log_request($message, Request $request)
	{
		$request_info = array(
			'type' => $this->get_request_type_name($request->type),
			'url' => $this->mask_url($request->url),
			'params' => $this->mask_data($request->params),
			'headers' => $this->mask_data($request->headers),
			'body' => $this->mask_body($request->body),
			'cookies' => $this->mask_cookies($request->cookies),
		);

		$this->plugin->log_msg(sprintf('%s %s', $message, print_r($request_info, true)));
	}

	/**
	 * Logs a response.
	 *
	 * @param string $message Prefix message to include in the log.
	 * @param Response $response The response to log.
	 * @since [*next-version*]
	 *
	 */
	protected function log_response($message, Response $response)
	{
		$response_info = array(
			'status' => $response->status,
			'headers' => $this->mask_data($response->headers),
			'body' => $this->mask_body($response->body),
			'cookies' => $this->mask_cookies($response->cookies),
		);

		$this->plugin->log_msg(sprintf('%s %s', $message, print_r($response_info, true)));
	}

	/**
	 * Masks the whole query string of a URL, since the access token request carries the credentials there.
	 *
	 * The query is not parsed, because a credential may itself contain characters such as "&" or "#".
	 *
	 * @param string $url The URL to mask.
	 *
	 * @return string The URL without its query values.
	 */
	protected function mask_url($url)
	{
		$query_pos = strpos($url, '?');

		return ($query_pos === false) ? $url : substr($url, 0, $query_pos) . '?' . static::MASK;
	}

	/**
	 * Masks cookies, keeping only how many there were.
	 *
	 * @param array $cookies The cookies to mask.
	 *
	 * @return string
	 */
	protected function mask_cookies($cookies)
	{
		return sprintf('[%d cookie(s)]', count((array)$cookies));
	}

	/**
	 * Masks a request or response body.
	 *
	 * Only JSON can be masked by key, so for any other content just the size is logged.
	 *
	 * @param mixed $body The body to mask.
	 *
	 * @return mixed The masked body.
	 */
	protected function mask_body($body)
	{
		if ($body === null || $body === '') {
			return '';
		}

		// The JSON driver leaves "false" behind when a request could not be encoded
		if ($body === false) {
			return '[empty, JSON encoding failed]';
		}

		$data = json_decode(is_string($body) ? $body : json_encode($body), true);

		if (!is_array($data)) {
			return is_string($body) ? sprintf('[%d bytes, not JSON]', strlen($body)) : static::MASK;
		}

		return $this->mask_data($data);
	}

	/**
	 * Masks credentials, personal data and files in an array, at any depth.
	 *
	 * @param array $data The data to mask.
	 * @param bool $is_address Whether the data belongs to an address, of which only the country is logged.
	 *
	 * @return array The masked data.
	 */
	protected function mask_data($data, $is_address = false)
	{
		$masked = array();

		foreach ((array)$data as $key => $value) {
			$name = str_replace(array('-', '_'), '', strtolower((string)$key));

			if (in_array($name, static::$masked_keys, true)) {
				$masked[$key] = static::MASK;
			} elseif (in_array($name, static::$file_keys, true) && is_string($value)) {
				$masked[$key] = sprintf('[%d bytes of file data]', strlen($value));
			} elseif (is_array($value)) {
				// Matches "consigneeAddress", "pickupAddress", "shipperAddress", etc.
				$masked[$key] = $this->mask_data($value, $is_address || substr($name, -7) === 'address');
			} elseif ($is_address && $name !== 'country') {
				$masked[$key] = static::MASK;
			} else {
				$masked[$key] = $value;
			}
		}

		return $masked;
	}

	/**
	 * Retrieves the name for a request type.
	 *
	 * @param int $type The request type. See the constants in the {@link Request} class.
	 *
	 * @return string|int The name of the request type, or the parameter if the request type is unknown.
	 * @since [*next-version*]
	 *
	 */
	protected function get_request_type_name($type)
	{
		if ($type === Request::TYPE_GET) {
			return 'GET';
		}

		if ($type === Request::TYPE_POST) {
			return 'POST';
		}

		if ($type === Request::TYPE_DELETE) {
			return 'DELETE';
		}

		return $type;
	}
}
