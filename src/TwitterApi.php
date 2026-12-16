<?php

namespace cjrasmussen\TwitterApi;

use Exception;
use JsonException;
use RuntimeException;

/**
 * Class for interacting with the Twitter API
 */
class TwitterApi
{
	public const int AUTH_TYPE_BASIC = 1;
	public const int AUTH_TYPE_BEARER = 2;
	public const int AUTH_TYPE_OAUTH = 3;

	private const string TWITTER_API_URL_PRIMARY = 'https://api.twitter.com/';
	private const string TWITTER_API_URL_UPLOAD = 'https://upload.twitter.com/';

	private string $application_key;
	private string $application_secret;
	private ?string $user_token;
	private ?string $user_secret;
	private ?string $bearer_token;
	private int $auth_type;
	private ?array $oauth;
	private ?array $args;

	public function __construct($application_key, $application_secret)
	{
		$this->application_key = $application_key;
		$this->application_secret = $application_secret;
		$this->auth_type = self::AUTH_TYPE_BASIC;

		$this->user_token = null;
		$this->user_secret = null;
		$this->bearer_token = null;
	}

	/**
	 * Set the credentials for use communicating to Twitter
	 *
	 * @param int $type
	 * @param string $token
	 * @param string|null $secret
	 * @throws Exception
	 */
	public function auth(int $type, string $token, ?string $secret = null): void
	{
		if ($type === self::AUTH_TYPE_OAUTH) {
			$this->user_token = $token;
			$this->user_secret = $secret;
			$this->oauth = [
				'oauth_consumer_key' => $this->application_key,
				'oauth_nonce' => $this->generateNonce(),
				'oauth_signature_method' => 'HMAC-SHA1',
				'oauth_token' => $this->user_token,
				'oauth_timestamp' => time(),
				'oauth_version' => '1.0'
			];
		} elseif ($type === self::AUTH_TYPE_BEARER) {
			$this->bearer_token = $token;
		}

		$this->set_auth_type($type);
	}

	/**
	 * Set the authorization type
	 *
	 * @param int $type
	 */
	public function set_auth_type(int $type): void
	{
		$this->auth_type = $type;
	}

	/**
	 * Make a request to the Twitter API
	 *
	 * @param string $type
	 * @param string $request
	 * @param array $args
	 * @param string|null $body
	 * @param bool $multipart
	 * @param array $headers
	 * @return mixed|object
	 * @throws JsonException
	 * @throws RuntimeException
	 */
	public function request(string $type, string $request, array $args = [], ?string $body = null, bool $multipart = false, array $headers = []): mixed
	{
		$request = trim($request, ' /');
		$this->args = (is_array($args)) ? $args : [$args];

		if ($multipart) {
			$type = 'POST';
		}

		$oauth_request = (str_starts_with($request, 'oauth/'));
		$upload_request = (($type === 'POST') && (str_contains($request, 'media/')));

		$domain = ($upload_request) ? self::TWITTER_API_URL_UPLOAD : self::TWITTER_API_URL_PRIMARY;
		$full_url = $base_url = $domain . $request;

		if (($type === 'GET') && (count($this->args))) {
			$full_url .= '?' . http_build_query($this->args);
		}

		if ($this->auth_type === self::AUTH_TYPE_OAUTH) {
			$this->oauth['oauth_nonce'] = $this->generateNonce();
			$this->oauth['oauth_timestamp'] = time();

			$request_token = ($request === 'oauth/request_token');
			if ($request_token) {
				unset($this->oauth['oauth_token']);
			}
			unset($this->oauth['oauth_signature']);

			$base_string = $this->buildOauthBaseString($type, $base_url, $multipart);
			$token_secret = $request_token ? '' : ($this->user_secret ?? '');
			$signing_key = (rawurlencode($this->application_secret) . '&' . rawurlencode($token_secret));
			$this->oauth['oauth_signature'] = base64_encode(hash_hmac('sha1', $base_string, $signing_key, true));

			$headers[] = $this->buildOauthHeader();
			$headers[] = 'Expect:';

			if ($request_token && $this->user_token !== null) {
				$this->oauth['oauth_token'] = $this->user_token;
			}
		} elseif ($this->auth_type === self::AUTH_TYPE_BEARER) {
			$headers[] = 'Authorization: Bearer ' . $this->bearer_token;
		} else {
			$headers[] = 'Authorization: Basic ' . base64_encode($this->application_key . ':' . $this->application_secret);
		}

		$c = curl_init();
		curl_setopt($c, CURLOPT_HTTPHEADER, $headers);
		curl_setopt($c, CURLOPT_HEADER, 0);
		curl_setopt($c, CURLOPT_VERBOSE, 0);
		curl_setopt($c, CURLOPT_RETURNTRANSFER, 1);
		curl_setopt($c, CURLOPT_SSL_VERIFYPEER, 1);
		curl_setopt($c, CURLOPT_URL, $full_url);

		if ($this->isOauthTokenEndpoint($request)) {
			curl_setopt($c, CURLOPT_CONNECTTIMEOUT, 10);
			curl_setopt($c, CURLOPT_TIMEOUT, 30);
		}

		switch ($type) {
			case 'POST':
				curl_setopt($c, CURLOPT_POST, 1);
				break;
			case 'GET':
				curl_setopt($c, CURLOPT_HTTPGET, 1);
				break;
			default:
				curl_setopt($c, CURLOPT_CUSTOMREQUEST, $type);
		}

		if ($body) {
			curl_setopt($c, CURLOPT_POSTFIELDS, $body);
		} elseif (count($this->args)) {
			if ($multipart) {
				curl_setopt($c, CURLOPT_POSTFIELDS, $this->args);
			} elseif ($type !== 'GET') {
				curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($this->args));
			}
		} elseif ($type === 'POST') {
			curl_setopt($c, CURLOPT_POSTFIELDS, null);
		}

		$data = curl_exec($c);
		$http_status = curl_getinfo($c, CURLINFO_HTTP_CODE);

		if ($this->isOauthTokenEndpoint($request)) {
			if ($data === false) {
				$curl_error = curl_error($c);
				throw new RuntimeException(
					'Twitter OAuth request failed due to a transport error: ' . $curl_error,
					curl_errno($c)
				);
			}

			if ($http_status !== 200) {
				throw new RuntimeException('Twitter OAuth request failed (HTTP ' . $http_status . ')');
			}

			return $this->parseOauthTokenResponse($data);
		}

		if ($data) {
			if ($oauth_request) {
				$return = $this->parseOauthRequestResponse($data);
			} else {
				$return = json_decode($data, false, 512, JSON_THROW_ON_ERROR);
			}
		} else {
			// THE TWITTER API HAS A COUPLE CALLS THAT DON'T RETURN ANYTHING, RELYING INSTEAD ON THE HTTP RESPONSE CODE
			$return = (object)[
				'http_status' => $http_status,
			];
		}

		return $return;
	}

	/**
	 * Generate a nonce for a Twitter API request
	 *
	 * @return string
	 * @throws Exception
	 */
	private function generateNonce(): string
	{
		$letters = range('A', 'z');
		$numbers = range(0, 9);
		$options = array_merge($letters, $numbers);

		$string = '';
		for ($n = 0; $n < 32; $n++) {
			$index = random_int(0, (count($options) - 1));
			$string .= $options[$index];
		}

		return base64_encode($string);
	}

	/**
	 * Build an OAuth base string
	 *
	 * @param string $type
	 * @param string $url
	 * @param bool $multipart
	 * @return string
	 */
	private function buildOauthBaseString(string $type, string $url, bool $multipart = false): string
	{
		$query_string = parse_url($url, PHP_URL_QUERY);
		parse_str($query_string ?? '', $query_string_args);

		if (count($query_string_args)) {
			[$url,] = explode('?', $url);
		}

		if ($multipart) {
			// IGNORE REQUEST VARIABLES IF IT'S MULTIPART
			$incoming = $this->oauth;
		} else {
			$incoming = array_merge($this->oauth, $this->args, $query_string_args);
		}

		$data = [];

		foreach ($incoming AS $key => $val) {
			if ((is_string($val)) || (is_int($val))) {
				$data[] = [rawurlencode($key), rawurlencode((string)$val)];
			}
		}

		usort($data, static function (array $a, array $b): int {
			return strcmp($a[0], $b[0]) ?: strcmp($a[1], $b[1]);
		});

		$pairs = [];
		foreach ($data AS $pair) {
			$pairs[] = $pair[0] . '=' . $pair[1];
		}

		$parameter_string = implode('&', $pairs);

		return strtoupper($type) . '&' . rawurlencode($url) . '&' . rawurlencode($parameter_string);
	}

	/**
	 * Build an OAuth header
	 *
	 * @return string
	 */
	private function buildOauthHeader(): string
	{
		ksort($this->oauth);

		$data = [];
		foreach ($this->oauth as $key => $val) {
			$data[] = $key . '="' . rawurlencode($val) . '"';
		}

		return 'Authorization: OAuth ' . implode(', ', $data);
	}

	/**
	 * Parse the response string from an OAuth request
	 *
	 * @param string $response
	 * @return object
	 */
	private function parseOauthRequestResponse(string $response): object
	{
		$return = [];
		parse_str($response, $return);
		return (object)$return;
	}

	/**
	 * Parse and validate a response from an OAuth token endpoint
	 *
	 * @param string $response
	 * @return object
	 * @throws RuntimeException
	 */
	private function parseOauthTokenResponse(string $response): object
	{
		$return = $this->parseOauthRequestResponse($response);

		if (empty($return->oauth_token) || !is_string($return->oauth_token) ||
			empty($return->oauth_token_secret) || !is_string($return->oauth_token_secret)) {
			throw new RuntimeException('Twitter returned an invalid OAuth token response.');
		}

		return $return;
	}

	/**
	 * Determine if a request is hitting an OAuth endpoint
	 *
	 * @param string $request
	 * @return bool
	 */
	private function isOauthTokenEndpoint(string $request): bool
	{
		return in_array($request, ['oauth/request_token', 'oauth/access_token'], true);
	}
}
