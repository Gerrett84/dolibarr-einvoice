<?php
/* Copyright (C) 2026 Gerrett84
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file       class/einvoiceconnector.class.php
 * \ingroup    einvoice
 * \brief      Common base for mailbox connectors (Microsoft Graph, IMAP)
 */

/**
 * Mailbox connector.
 *
 * A message is described as array(
 *   'id'      => server id (Graph message id or IMAP UID),
 *   'key'     => stable key for de-duplication (Message-ID header if known),
 *   'from'    => sender, 'subject' => subject, 'date' => unix timestamp,
 *   'size'    => size in bytes (0 if unknown)
 * )
 */
require_once __DIR__.'/../lib/einvoice.lib.php';

abstract class EInvoiceConnector
{
	/** @var string Last error */
	public $error = '';

	/** @var string Mailbox address / login, used as de-duplication scope */
	public $mailbox = '';

	/** @var string Source folder ('' = inbox) */
	public $folder = '';

	/** @var int Connect/response timeout (seconds) */
	public $timeout = 30;

	/**
	 * Build the connector configured in the module setup.
	 *
	 * @return EInvoiceConnector|null
	 */
	public static function fromConfig()
	{
		$type = getDolGlobalString('EINVOICE_CONN_TYPE');
		if ($type === 'graph') {
			require_once __DIR__.'/einvoiceconnectorgraph.class.php';
			$c = new EInvoiceConnectorGraph();
			$c->tenant = getDolGlobalString('EINVOICE_TENANT_ID');
			$c->clientId = getDolGlobalString('EINVOICE_CLIENT_ID');
			$c->clientSecret = getDolGlobalString('EINVOICE_CLIENT_SECRET');
			$c->mailbox = getDolGlobalString('EINVOICE_MAILBOX');
		} elseif ($type === 'imap_oauth' || $type === 'imap_password' || $type === 'imap_user') {
			require_once __DIR__.'/einvoiceconnectorimap.class.php';
			$c = new EInvoiceConnectorImap();
			$c->host = getDolGlobalString('EINVOICE_IMAP_HOST', 'outlook.office365.com');
			$c->port = getDolGlobalInt('EINVOICE_IMAP_PORT', 993);
			$c->security = getDolGlobalString('EINVOICE_IMAP_SECURITY', 'ssl');
			$c->mailbox = getDolGlobalString('EINVOICE_MAILBOX');
			$c->trashFolder = getDolGlobalString('EINVOICE_IMAP_TRASH');
			if ($type === 'imap_user') {
				// Signed in as the user through Dolibarr's OAuth module (delegated, no admin needed)
				$c->authMode = 'dolibarr_oauth';
				$c->oauthService = getDolGlobalString('EINVOICE_OAUTH_SERVICE');
				$c->host = 'outlook.office365.com';
				$c->port = 993;
				$c->security = 'ssl';
			} elseif ($type === 'imap_oauth') {
				$c->authMode = 'oauth';
				$c->tenant = getDolGlobalString('EINVOICE_TENANT_ID');
				$c->clientId = getDolGlobalString('EINVOICE_CLIENT_ID');
				$c->clientSecret = getDolGlobalString('EINVOICE_CLIENT_SECRET');
			} else {
				$c->authMode = 'password';
				$c->login = getDolGlobalString('EINVOICE_IMAP_LOGIN', getDolGlobalString('EINVOICE_MAILBOX'));
				$c->password = getDolGlobalString('EINVOICE_IMAP_PASSWORD');
			}
		} else {
			return null;
		}
		$c->folder = getDolGlobalString('EINVOICE_SOURCE_FOLDER');
		return $c;
	}

	/**
	 * Open the connection / get a token.
	 *
	 * @return bool
	 */
	abstract public function connect();

	/**
	 * List messages of the source folder received since a date (oldest first).
	 *
	 * @param int $since Unix timestamp
	 * @param int $limit Max number of messages
	 * @return array<int,array<string,mixed>>|false
	 */
	abstract public function listMessages($since, $limit);

	/**
	 * Get the raw MIME source of a message.
	 *
	 * @param string $id Server id
	 * @return string|false
	 */
	abstract public function fetchRaw($id);

	/**
	 * Mark a message as read.
	 *
	 * @param string $id Server id
	 * @return bool
	 */
	abstract public function markRead($id);

	/**
	 * Move a message into a folder (created if missing). Subfolders with "/".
	 *
	 * @param string $id     Server id
	 * @param string $folder Target folder path
	 * @return bool
	 */
	abstract public function moveTo($id, $folder);

	/**
	 * Move a message to the deleted items / trash folder.
	 *
	 * @param string $id Server id
	 * @return bool
	 */
	abstract public function trash($id);

	/**
	 * Close the connection.
	 *
	 * @return void
	 */
	public function close()
	{
	}

	/**
	 * Get an OAuth2 token with the client credentials flow (Microsoft Entra ID).
	 *
	 * @param string $tenant       Tenant id or domain
	 * @param string $clientId     Application (client) id
	 * @param string $clientSecret Client secret
	 * @param string $scope        Scope, e.g. https://graph.microsoft.com/.default
	 * @return string|false Access token
	 */
	protected function getClientCredentialsToken($tenant, $clientId, $clientSecret, $scope)
	{
		if ($tenant === '' || $clientId === '' || $clientSecret === '') {
			$this->error = einvoice_t('EInvoiceErrOauthMissing', 'Tenant, client id and client secret are required');
			return false;
		}
		$url = 'https://login.microsoftonline.com/'.rawurlencode($tenant).'/oauth2/v2.0/token';
		$res = $this->http('POST', $url, array('Content-Type: application/x-www-form-urlencoded'), http_build_query(array(
			'client_id' => $clientId,
			'client_secret' => $clientSecret,
			'scope' => $scope,
			'grant_type' => 'client_credentials',
		)));
		if ($res === false) {
			return false;
		}
		$json = json_decode($res['body'], true);
		if ($res['code'] != 200 || empty($json['access_token'])) {
			$msg = '';
			if (is_array($json)) {
				$msg = !empty($json['error_description']) ? $json['error_description'] : (isset($json['error']) ? $json['error'] : '');
			}
			$this->error = einvoice_t('EInvoiceErrToken', 'Sign-in at Microsoft failed (HTTP %s)', $res['code']).($msg ? ': '.strtok($msg, "\r\n") : '');
			return false;
		}
		return $json['access_token'];
	}

	/**
	 * Access token of a service set up in Dolibarr's OAuth module (Setup > OAuth), refreshed when it expires.
	 * Same steps as Dolibarr's own mail sending with XOAUTH2 (CMailFile).
	 *
	 * @param string $serviceKey Key as stored in the setup, e.g. 'MICROSOFT' or 'MICROSOFT-Rechnung'
	 * @return string|false Access token
	 */
	protected function getDolibarrOAuthToken($serviceKey)
	{
		global $db, $conf;

		if ($serviceKey === '' || getDolGlobalString('OAUTH_'.$serviceKey.'_ID') === '') {
			$this->error = einvoice_t('EInvoiceErrOauthService', 'No OAuth service selected or it is not set up (Setup > OAuth)');
			return false;
		}
		require_once DOL_DOCUMENT_ROOT.'/core/lib/oauth.lib.php';
		require_once DOL_DOCUMENT_ROOT.'/includes/OAuth/bootstrap.php';

		$provider = '';
		if (strpos($serviceKey, '-') !== false) {
			$provider = preg_replace('/^.*?-/', '', $serviceKey);
		}
		$base = strtoupper(preg_replace('/-.*$/', '', $serviceKey));
		$supported = getSupportedOauth2Array();
		$callback = empty($supported['OAUTH_'.$base.'_NAME']['callbackfile']) ? 'Unknown' : $supported['OAUTH_'.$base.'_NAME']['callbackfile'];
		$serviceName = ucfirst(strtolower($callback)).($provider !== '' ? '-'.$provider : '');
		$tenant = getDolGlobalString('OAUTH_'.strtoupper($callback).($provider !== '' ? '-'.$provider : '').'_TENANT');

		try {
			$storage = new \OAuth\Common\Storage\DoliStorage($db, $conf, $provider, $tenant);
			$token = $storage->retrieveAccessToken($serviceName);
			$eol = $token->getEndOfLife();
			if ($eol !== -9002 && $eol !== -9001 && time() > $eol - 60) {
				$refresh = $token->getRefreshToken();
				if (empty($refresh)) {
					$this->error = einvoice_t('EInvoiceErrOauthExpired', 'The sign-in has expired. Sign in again under Setup > OAuth > Generate token.');
					return false;
				}
				$credentials = new \OAuth\Common\Consumer\Credentials(
					getDolGlobalString('OAUTH_'.$serviceKey.'_ID'),
					getDolGlobalString('OAUTH_'.$serviceKey.'_SECRET'),
					getDolGlobalString('OAUTH_'.$serviceKey.'_URLCALLBACK')
				);
				$scopes = array();
				if (getDolGlobalString('OAUTH_'.$serviceKey.'_SCOPE') !== '') {
					$scopes = preg_split('/\s*,\s*/', getDolGlobalString('OAUTH_'.$serviceKey.'_SCOPE'));
				}
				$factory = new \OAuth\ServiceFactory();
				$factory->setHttpClient(new \OAuth\Common\Http\Client\CurlClient());
				$service = $factory->createService(preg_replace('/-.*$/', '', $serviceName), $credentials, $storage, $scopes);
				if (!($service instanceof \OAuth\OAuth2\Service\AbstractService)) {
					$this->error = einvoice_t('EInvoiceErrOauthService', 'No OAuth service selected or it is not set up (Setup > OAuth)');
					return false;
				}
				$token = $service->refreshAccessToken($token);
				if (empty($token->getRefreshToken())) {
					$token->setRefreshToken($refresh);
				}
				$storage->storeAccessToken($serviceName, $token);
			}
			$access = $token->getAccessToken();
		} catch (Exception $e) {
			$this->error = einvoice_t('EInvoiceErrOauthToken', 'No valid sign-in found for this OAuth service: %s', $e->getMessage());
			return false;
		}
		if (empty($access)) {
			$this->error = einvoice_t('EInvoiceErrOauthToken', 'No valid sign-in found for this OAuth service: %s', 'empty token');
			return false;
		}
		return $access;
	}

	/**
	 * Minimal HTTP client (curl).
	 *
	 * @param string   $method  GET, POST, PATCH, DELETE
	 * @param string   $url     URL
	 * @param string[] $headers Headers
	 * @param string   $body    Body
	 * @return array{code:int,body:string,headers:array<string,string>}|false
	 */
	protected function http($method, $url, $headers = array(), $body = null)
	{
		if (!function_exists('curl_init')) {
			$this->error = einvoice_t('EInvoiceErrCurl', 'PHP extension curl is missing');
			return false;
		}
		$respHeaders = array();
		$ch = curl_init($url);
		curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min(15, $this->timeout));
		curl_setopt($ch, CURLOPT_TIMEOUT, max(30, $this->timeout * 4));
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
		curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
		curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, $line) use (&$respHeaders) {
			$p = strpos($line, ':');
			if ($p !== false) {
				$respHeaders[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
			}
			return strlen($line);
		});
		if ($body !== null) {
			curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
		}
		$resp = curl_exec($ch);
		if ($resp === false) {
			$this->error = einvoice_t('EInvoiceErrHttp', 'Connection error: %s', curl_error($ch));
			curl_close($ch);
			return false;
		}
		$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		curl_close($ch);
		return array('code' => $code, 'body' => (string) $resp, 'headers' => $respHeaders);
	}
}
