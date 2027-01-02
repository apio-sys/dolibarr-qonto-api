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
	 * credentials nor redirection. The connection is only made to a public address, so that a wrong DNS answer can't
	 * lead to a service of the local network, except through the proxy set in Dolibarr: it resolves the host itself,
	 * and only the checks on the URL and on the certificate are left.
	 *
	 * The messages of the exceptions are shown to the user: they never hold the URL, whose signature gives the file.
	 *
	 * @param  string $url     URL given by getAttachment()
	 * @param  int    $maxSize Largest size accepted, in bytes
	 * @param  int    $size    Set to the bytes received, even when the download fails
	 * @return array           'stream' (read from its start, deleted when closed), 'size' in bytes and 'type' (Content-Type)
	 */
	public static function downloadFile($url, $maxSize = self::MAX_FILE_SIZE, &$size = 0)
	{
		global $conf;

		$size = 0;
		$parts = parse_url($url);
		if (empty($parts['host']) || empty($parts['scheme']) || strtolower($parts['scheme']) !== 'https' || isset($parts['user']) || (isset($parts['port']) && $parts['port'] != 443)) {
			throw new QontoApiException('address refused, only https addresses without port nor credentials are allowed');
		}
		$host = strtolower($parts['host']);
		// Qonto does not document this host and may change it: the constant unblocks a new one without a release
		$hosts = array_map('trim', explode(',', strtolower(getDolGlobalString('BANKIMPORTAPI_ATTACHMENT_HOSTS'))));
		$hosts[] = self::FILE_HOST;
		if (!in_array($host, $hosts, true)) {
			throw new QontoApiException('address refused, '.$host.' is not a known Qonto host (see BANKIMPORTAPI_ATTACHMENT_HOSTS in the README of the module)');
		}

		$tooLarge = false;
		// Kept in memory up to 2 MB, then in a temporary file: nothing is written in the documents before the checks
		$stream = @fopen('php://temp', 'w+b');
		if (!$stream) {
			throw new QontoApiException('no temporary file can be opened on the server');
		}

		$options = array(
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_TIMEOUT => 120,
			// Refused before the first byte when the server gives the size
			CURLOPT_MAXFILESIZE_LARGE => $maxSize,
			// The proxy variables of the environment would change who resolves the host: an empty value ignores them
			CURLOPT_NOPROXY => '',
			// Counted while reading, as the size announced by the server can be missing or wrong
			CURLOPT_WRITEFUNCTION => function ($ch, $data) use ($stream, $maxSize, &$size, &$tooLarge) {
				$size += strlen($data);
				if ($size > $maxSize) {
					$tooLarge = true;
					return 0;
				}
				return (int) @fwrite($stream, $data);
			},
		);
		try {
			if (empty($conf->global->MAIN_PROXY_USE)) {
				$options[CURLOPT_PROXY] = '';
				// Otherwise curl would ask the DNS again, and could get another address than the ones just checked
				$options[CURLOPT_RESOLVE] = array($host.':443:'.implode(',', self::publicAddresses($host)));
			} else {
				$options += self::proxyOptions();
			}

			$ch = curl_init($url);
			// Every option protects the download: none may be missing
			if (!$ch || !@curl_setopt_array($ch, $options)) {
				throw new QontoApiException('the options of the download can not be set');
			}
			$done = curl_exec($ch);
			$httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
			if ($tooLarge || curl_errno($ch) === CURLE_FILESIZE_EXCEEDED) {
				throw new QontoApiException('file larger than '.$maxSize.' bytes', self::FILE_TOO_LARGE);
			}
			if ($done === false) {
				throw new QontoApiException(curl_strerror(curl_errno($ch)));
			}
			if ($httpCode !== 200) {
				throw new QontoApiException('HTTP '.$httpCode);
			}
			if (!@rewind($stream)) {
				throw new QontoApiException('the temporary file can not be read on the server');
			}
			$complete = true;
		} finally {
			if (empty($complete)) {
				@fclose($stream);
			}
		}

		return array('stream' => $stream, 'size' => $size, 'type' => (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE));
	}

	/**
	 * Public addresses of a host, the only ones a download may connect to
	 *
	 * @param  string   $host Host name
	 * @return string[]       At least one address
	 */
	private static function publicAddresses($host)
	{
		$found = array_filter(array_merge((array) @gethostbynamel($host), array_column((array) @dns_get_record($host, DNS_AAAA), 'ipv6')));
		if (empty($found)) {
			throw new QontoApiException('address refused, '.$host.' can not be resolved');
		}
		$public = array_values(array_filter($found, array(__CLASS__, 'isPublicAddress')));
		if (empty($public)) {
			throw new QontoApiException('address refused, '.$host.' has no public address ('.implode(', ', $found).')');
		}

		// An older curl ignores an entry with several addresses, and would ask the DNS again
		return version_compare(curl_version()['version'], '7.59.0', '<') ? array_slice($public, 0, 1) : $public;
	}

	/**
	 * Tell whether an address is routed on the Internet
	 *
	 * FILTER_FLAG_GLOBAL_RANGE only exists since PHP 8.2, and the older flags let shared, multicast, documentation and
	 * IPv4-mapped addresses through.
	 *
	 * @param  string $address IPv4 or IPv6 address
	 * @return bool            False for any address of special use (IANA registries), and for what is not an address
	 */
	public static function isPublicAddress($address)
	{
		$bin = @inet_pton($address);
		if ($bin === false) {
			return false;
		}
		if (strlen($bin) === 4) {
			$refused = array(
				'0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24',
				'192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/3',
			);
		} else {
			// Only 2000::/3 is allocated to the Internet: this leaves out loopback, local, and most forms of embedded IPv4
			if ((ord($bin[0]) & 0xE0) !== 0x20) {
				return false;
			}
			// Protocol assignments (Teredo included), documentation and 6to4, which embeds an IPv4 address
			$refused = array('2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20');
		}
		foreach ($refused as $range) {
			list($network, $bits) = explode('/', $range);
			$bytes = intdiv((int) $bits, 8);
			$mask = 0xFF << (8 - $bits % 8) & 0xFF;
			$networkBin = inet_pton($network);
			if (substr($bin, 0, $bytes) === substr($networkBin, 0, $bytes) && (ord($bin[$bytes]) & $mask) === (ord($networkBin[$bytes]) & $mask)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Same proxy setup as Dolibarr's getURLContent()
	 *
	 * @return array Curl options, empty when Dolibarr has no proxy
	 */
	private static function proxyOptions()
	{
		global $conf;

		$options = array();
		if (!empty($conf->global->MAIN_PROXY_USE)) {
			$options[CURLOPT_PROXY] = $conf->global->MAIN_PROXY_HOST.':'.$conf->global->MAIN_PROXY_PORT;
			if (!empty($conf->global->MAIN_PROXY_USER)) {
				$options[CURLOPT_PROXYUSERPWD] = $conf->global->MAIN_PROXY_USER.':'.$conf->global->MAIN_PROXY_PASS;
			}
		}

		return $options;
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
		if (!getDolGlobalString('MAIN_PROXY_USE')) {
			// The firewall in front of the Qonto API (Cloudflare) answers 403 to the IPv6 addresses of some hosting providers.
			// Not with a proxy: it connects to Qonto itself, and this would only restrict how the proxy is reached
			curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
		}
		curl_setopt_array($ch, self::proxyOptions());

		$body = curl_exec($ch);
		$httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$curlError = curl_error($ch);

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
