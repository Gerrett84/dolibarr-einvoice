<?php
/* Copyright (C) 2026 Gerrett84
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * Sign-in through Dolibarr's OAuth module (connection type imap_user), inside a Dolibarr test instance.
 * Stores a test token for a throwaway service name, signs in at tests/fake_imap_server.php and removes it again.
 * Run as web user: php tests/fake_imap_server.php 10143 /tmp/imap.log & sleep 1; php tests/run_oauth_test.php <htdocs> 10143
 */

define('NOCSRFCHECK', 1);
define('NOLOGIN', 1);
error_reporting(E_ALL & ~E_DEPRECATED);
require $argv[1].'/master.inc.php';
require_once __DIR__.'/../class/einvoiceconnectorimap.class.php';
require_once DOL_DOCUMENT_ROOT.'/includes/OAuth/bootstrap.php';

$port = (int) $argv[2];
$fail = 0;
$n = 0;

/**
 * @param string $label    Label
 * @param mixed  $actual   Actual
 * @param mixed  $expected Expected
 * @return void
 */
function check($label, $actual, $expected)
{
	global $fail, $n;
	$n++;
	if ($actual !== $expected) {
		$fail++;
		echo "FAIL $label: expected ".var_export($expected, true).", got ".var_export($actual, true)."\n";
	} else {
		echo "ok   $label\n";
	}
}

$label = 'EinvTest'.getmypid();
$key = 'MICROSOFT-'.$label;
$conf->global->{'OAUTH_'.$key.'_ID'} = 'test-client';   // memory only, not saved
$storage = new \OAuth\Common\Storage\DoliStorage($db, $conf, $label, '');

/**
 * @param string $label Label
 * @return EInvoiceConnectorImap
 */
function conn($label)
{
	global $port;
	$c = new EInvoiceConnectorImap();
	$c->host = '127.0.0.1';
	$c->port = $port;
	$c->security = 'none';
	$c->authMode = 'dolibarr_oauth';
	$c->oauthService = 'MICROSOFT-'.$label;
	$c->mailbox = 'user@example.com';
	$c->timeout = 5;
	return $c;
}

try {
	// 1. no token stored yet
	$c = conn($label);
	check('no token: connect fails', $c->connect(), false);
	check('no token: message', strpos($c->error, 'Microsoft') !== false || strpos($c->error, 'OAuth') !== false, true);

	// 2. valid token
	$t = new \OAuth\OAuth2\Token\StdOAuth2Token('TESTTOKEN', 'REFRESH', 3600);
	$storage->storeAccessToken('Microsoft-'.$label, $t);
	$c = conn($label);
	check('valid token: connect', $c->connect(), true);
	check('valid token: error', $c->error, '');
	$c->close();

	// 3. wrong token is rejected by the server
	$storage->storeAccessToken('Microsoft-'.$label, new \OAuth\OAuth2\Token\StdOAuth2Token('OTHER', 'REFRESH', 3600));
	$c = conn($label);
	check('wrong token: connect fails', $c->connect(), false);

	// 4. expired token without refresh token
	$storage->storeAccessToken('Microsoft-'.$label, new \OAuth\OAuth2\Token\StdOAuth2Token('TESTTOKEN', null, -100));
	$c = conn($label);
	check('expired: connect fails', $c->connect(), false);
	check('expired: asks to sign in again', stripos($c->error, 'token') !== false, true);

	// 5. service not set up
	$c = conn('Missing'.getmypid());
	check('unknown service: connect fails', $c->connect(), false);
} finally {
	$storage->clearToken('Microsoft-'.$label);
	$db->query("DELETE FROM ".MAIN_DB_PREFIX."oauth_token WHERE service = 'Microsoft-".$db->escape($label)."'");
	$res = $db->query("SELECT COUNT(*) AS n FROM ".MAIN_DB_PREFIX."oauth_token WHERE service = 'Microsoft-".$db->escape($label)."'");
	check('cleanup', (int) $db->fetch_object($res)->n, 0);
}

echo "\n$n tests, $fail failed\n";
exit($fail ? 1 : 0);
