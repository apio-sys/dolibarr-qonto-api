<?php
/* This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file        class/qontoclient.class.php
 * \ingroup     bankimportapi
 * \brief       Minimal client for the Qonto Business API (read-only endpoints used by the module)
 *
 * Replaces the unmaintained tavux/qonto-php library and its Guzzle 6 dependency,
 * using PHP curl only. Responses are decoded into plain objects so callers keep
 * the same property access ($org->bank_accounts[0]->iban, $tx->transactions, ...).
 */

/**
 * Error raised on network failure, non-2xx HTTP status or invalid JSON
 */
class QontoApiException extends Exception
{
}

/**
 * Class QontoApiClient
 */
class QontoApiClient
{
	const BASE_URL = 'https://thirdparty.qonto.com/v2';

	// Most Qonto list endpoints return 100 items per page at most (and by default)
	const MAX_PER_PAGE = 100;

	// Host of the temporary download links of the attachments
	const FILE_HOST = 'qonto.s3.eu-central-1.amazonaws.com';

	// Largest attachment downloaded, in bytes. Qonto documents 15 MB for the attachments sent through its MCP server
	// and no limit for the other ways to send them: twice as much, so that a real receipt is not refused here
	const MAX_FILE_SIZE = 31457280;

	// Code of the exception raised by downloadFile() for a larger file
	const FILE_TOO_LARGE = 1;

	/** @var string */
	private $login;

	/** @var string */
	private $secretKey;

	/**
	 * @param string $login     Qonto API login (organisation slug)
	 * @param string $secretKey Qonto API secret key
	 */
	public function __construct($login, $secretKey)
	{
		$this->login = $login;
		$this->secretKey = $secretKey;
	}

	/**
	 * Organization of the credentials, with its Qonto bank accounts (external accounts excluded)
	 *
	 * GET /v2/organizations/{slug} is retired on 2027-02-01 (410 Gone): GET /v2/organization replaces it.
	 *
	 * @return stdClass Organization with slug and bank_accounts[]
	 */
	public function getOrganization()
	{
		$response = $this->get('/organization');
		if (!isset($response->organization)) {
			throw new QontoApiException('Unexpected Qonto API response: no organization');
		}
		if (!isset($response->organization->bank_accounts) || !is_array($response->organization->bank_accounts)) {
			$response->organization->bank_accounts = array();
		}
		return $response->organization;
	}

	/**
	 * @param  array $parameters Query parameters (iban, settled_at_from, settled_at_to, sort_by, page, per_page, ...)
	 * @return stdClass          Object with transactions[] and meta (one page, see listAllTransactions())
	 */
	public function listTransactions($parameters)
	{
		$response = $this->get('/transactions', array_filter($parameters, function ($v) {
			return $v !== null && $v !== '';
		}));
		if (!isset($response->transactions) || !is_array($response->transactions)) {
			$response->transactions = array();
		}
		return $response;
	}

	/**
	 * List the transactions of every page, following meta->next_page
	 *
	 * @param  array    $parameters Query parameters, as for listTransactions(), without page and per_page
	 * @param  int      $maxPages   Stop after this many pages, so a very wide period can't hang the page
	 * @return stdClass             Object with transactions[] and truncated (true if pages were left after $maxPages)
	 */
	public function listAllTransactions($parameters, $maxPages)
	{
		$result = new stdClass();
		$result->transactions = array();
		$result->truncated = false;

		for ($page = 1; ; $page++) {
			$response = $this->listTransactions(array_merge($parameters, array(
				'page' => $page,
				'per_page' => self::MAX_PER_PAGE,
			)));
			$result->transactions = array_merge($result->transactions, $response->transactions);

			// next_page is null on the last page
			if (empty($response->meta->next_page)) {
				break;
			}
			if ($page >= $maxPages) {
				$result->truncated = true;
				break;
			}
		}

		return $result;
	}

	/**
	 * @param  string $id Attachment id
	 * @return stdClass   Attachment with url (temporary download link)
	 */
	public function getAttachment($id)
	{
		$response = $this->get('/attachments/'.rawurlencode($id));
		if (!isset($response->attachment)) {
			throw new QontoApiException('Unexpected Qonto API response: no attachment');
		}
		return $response->attachment;
	}

	/**
	 * Download the file of an attachment to a temporary stream, without the API credentials
	 *
	 * The URL must be on a host Qonto is known to use, in https with a valid certificate, on the default port, without
	 * credentials, redirection or private address, so that it can't lead to another site nor to a service of the
	 * local network.
	 *
	 * @param  string $url URL given by getAttachment()
	 * @return array       'stream' (read from its start, deleted when closed), 'size' in bytes and 'type' (Content-Type)
	 */
	public static function downloadFile($url)
	{
		global $conf;

		$parts = parse_url($url);
		if (empty($parts['host']) || strtolower($parts['scheme']) !== 'https' || isset($parts['user']) || (isset($parts['port']) && $parts['port'] != 443)) {
			throw new QontoApiException('Address refused, only https addresses without port nor credentials are allowed');
		}
		// Qonto does not document this host and may change it: the constant unblocks a new one without a release
		$hosts = array_map('trim', explode(',', strtolower(getDolGlobalString('BANKIMPORTAPI_ATTACHMENT_HOSTS'))));
		$hosts[] = self::FILE_HOST;
		if (!in_array(strtolower($parts['host']), $hosts, true)) {
			throw new QontoApiException('Address refused, '.$parts['host'].' is not a known Qonto host (see BANKIMPORTAPI_ATTACHMENT_HOSTS in the README of the module)');
		}

		// A proxy resolves the host itself
		$pinned = array();
		if (empty($conf->global->MAIN_PROXY_USE)) {
			$addresses = array_merge((array) gethostbynamel($parts['host']), array_column((array) @dns_get_record($parts['host'], DNS_AAAA), 'ipv6'));
			foreach (array_filter($addresses) as $address) {
				if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
					throw new QontoApiException('Address refused, '.$parts['host'].' is on a private network ('.$address.')');
				}
				$pinned[] = $address;
			}
			if (empty($pinned)) {
				throw new QontoApiException('Address refused, '.$parts['host'].' can not be resolved');
			}
		}

		$tooLarge = false;
		$size = 0;
		// Kept in memory up to 2 MB, then in a temporary file: nothing is written in the documents before the checks
		$stream = fopen('php://temp', 'w+b');

		$ch = curl_init($url);
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
		curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
		curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
		curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
		curl_setopt($ch, CURLOPT_TIMEOUT, 120);
		self::setProxy($ch);
		if (!empty($pinned)) {
			// Otherwise curl would ask the DNS again, and could get another address than the ones just checked
			curl_setopt($ch, CURLOPT_RESOLVE, array($parts['host'].':443:'.implode(',', $pinned)));
		}
		// Counted while reading, as the size announced by the server can be missing or wrong
		curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($ch, $data) use ($stream, &$size, &$tooLarge) {
			$size += strlen($data);
			if ($size > self::MAX_FILE_SIZE) {
				$tooLarge = true;
				return 0;
			}
			return fwrite($stream, $data);
		});

		$done = curl_exec($ch);
		$httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
		$curlError = curl_error($ch);
		curl_close($ch);

		if ($tooLarge) {
			throw new QontoApiException('File larger than '.self::MAX_FILE_SIZE.' bytes', self::FILE_TOO_LARGE);
		}
		if ($done === false || $httpCode !== 200) {
			throw new QontoApiException($url.' : '.($done === false ? $curlError : 'HTTP '.$httpCode));
		}
		rewind($stream);

		return array('stream' => $stream, 'size' => $size, 'type' => $type);
	}

	/**
	 * Same proxy setup as Dolibarr's getURLContent()
	 *
	 * @param  resource|CurlHandle $ch Curl handle
	 * @return void
	 */
	private static function setProxy($ch)
	{
		global $conf;

		if (!empty($conf->global->MAIN_PROXY_USE)) {
			curl_setopt($ch, CURLOPT_PROXY, $conf->global->MAIN_PROXY_HOST.':'.$conf->global->MAIN_PROXY_PORT);
			if (!empty($conf->global->MAIN_PROXY_USER)) {
				curl_setopt($ch, CURLOPT_PROXYUSERPWD, $conf->global->MAIN_PROXY_USER.':'.$conf->global->MAIN_PROXY_PASS);
			}
		}
	}

	/**
	 * Send a GET request to the Qonto API and decode the JSON response
	 *
	 * @param  string $path       Path below BASE_URL
	 * @param  array  $parameters Query parameters
	 * @return stdClass
	 */
	private function get($path, $parameters = array())
	{
		if (empty($this->login) || empty($this->secretKey)) {
			throw new QontoApiException('Qonto credentials are not set');
		}
		if (!function_exists('curl_init')) {
			throw new QontoApiException('PHP curl extension is required for the Qonto API');
		}

		$url = self::BASE_URL.$path;
		if (!empty($parameters)) {
			$url .= '?'.http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
		}

		$ch = curl_init($url);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
		curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
		curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
		curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
		curl_setopt($ch, CURLOPT_TIMEOUT, 30);
		curl_setopt($ch, CURLOPT_HTTPHEADER, array(
			'Authorization: '.$this->login.':'.$this->secretKey,
			'Accept: application/json',
		));
		self::setProxy($ch);

		$body = curl_exec($ch);
		$httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$curlError = curl_error($ch);
		curl_close($ch);

		if ($body === false) {
			throw new QontoApiException('Qonto API request failed: '.$curlError);
		}

		$data = json_decode($body);

		if ($httpCode < 200 || $httpCode >= 300) {
			$detail = '';
			if (is_object($data) && isset($data->errors) && is_array($data->errors)) {
				$messages = array();
				foreach ($data->errors as $err) {
					$messages[] = is_object($err) ? (isset($err->detail) ? $err->detail : (isset($err->message) ? $err->message : json_encode($err))) : (string) $err;
				}
				$detail = implode('; ', $messages);
			} elseif (is_object($data) && isset($data->message)) {
				$detail = $data->message;
			}
			throw new QontoApiException('Qonto API error HTTP '.$httpCode.' on '.$path.($detail !== '' ? ': '.$detail : ''), $httpCode);
		}

		if (!is_object($data)) {
			throw new QontoApiException('Invalid JSON response from Qonto API on '.$path);
		}

		return $data;
	}
}
