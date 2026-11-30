<?php
/* Copyright (C) 2026		John BOTELLA
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */


/**
 * \file    live.php
 * \ingroup dolirealtime
 * \brief   Light call of the journal: « anything new for my topics since event N? »
 *
 * Called every few seconds by one tab per browser, so it never starts Dolibarr: no session, no user, no constants,
 * no module. It reads conf.php, checks the token signed by ajax/token.php (user, entity, topics, end of life) with the
 * key of the instance, and reads the events of these topics only. Numbers only come back.
 *
 * GET since=<last event seen>, header X-Realtime-Live: <token> (never in the address: it would be in the logs).
 * 200 {last, events, reset, renew} | 204 nothing new | 401 token refused (or user, module no longer valid) | 429 too
 * many calls (APCu only).
 */

// filefunc.inc.php: conf.php, the database settings and the common functions, nothing else
$res = 0;
if (!empty($_SERVER['CONTEXT_DOCUMENT_ROOT']) && file_exists($_SERVER['CONTEXT_DOCUMENT_ROOT'].'/filefunc.inc.php')) {
	$res = @include_once $_SERVER['CONTEXT_DOCUMENT_ROOT'].'/filefunc.inc.php';
}
if (!$res && file_exists(__DIR__.'/../../filefunc.inc.php')) {
	$res = @include_once __DIR__.'/../../filefunc.inc.php';
}
if (!$res && file_exists(__DIR__.'/../../../filefunc.inc.php')) {
	$res = @include_once __DIR__.'/../../../filefunc.inc.php';
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

/**
 * @param int                 $code HTTP code
 * @param array<string,mixed> $data Answer
 * @return never
 */
function doliRealtimeLiveReply($code, $data = array())
{
	http_response_code($code);
	if ($code !== 204) {
		print json_encode($data);
	}
	exit;
}

if (!$res || !defined('DOL_DOCUMENT_ROOT')) {
	doliRealtimeLiveReply(500, array('error' => 'setup'));
}
require_once DOL_DOCUMENT_ROOT.'/core/class/conf.class.php';
require_once __DIR__.'/class/dolirealtimeevent.class.php';

/**
 * @var string $dolibarr_main_db_type
 * @var string $dolibarr_main_db_host
 * @var string $dolibarr_main_db_user
 * @var string $dolibarr_main_db_pass
 * @var string $dolibarr_main_db_name
 * @var int    $dolibarr_main_db_port
 * @var string $dolibarr_main_db_prefix
 * @var string $dolibarr_main_db_character_set
 * @var string $dolibarr_main_db_collation
 * @var ?string $dolibarr_main_instance_unique_id
 * @var ?string $dolibarr_main_cookie_cryptkey
 */
$key = DoliRealtimeEvent::key(empty($dolibarr_main_instance_unique_id) ? (empty($dolibarr_main_cookie_cryptkey) ? '' : $dolibarr_main_cookie_cryptkey) : $dolibarr_main_instance_unique_id);
$now = time();
// The token first: a call without a valid token never opens the database
$token = DoliRealtimeEvent::verify((string) ($_SERVER['HTTP_X_REALTIME_LIVE'] ?? ''), $key, $now);
if ($token === null) {
	doliRealtimeLiveReply(401, array('error' => 'token'));
}

// Calls of one user limited when the server has APCu (shared memory, no file, no database): a script calling in a
// loop gets 429 and the browser waits longer (it calls every 3 s at the quickest, from one tab per browser)
if (function_exists('apcu_enabled') && apcu_enabled()) {
	$rateKey = 'dolirealtime-live-'.hash('sha256', $key.'|'.$token['e'].'|'.$token['u']).'-'.intdiv($now, 10);
	apcu_add($rateKey, 0, 20);
	if ((int) apcu_inc($rateKey) > DoliRealtimeEvent::MAX_CALLS_10S) {
		doliRealtimeLiveReply(429, array('error' => 'rate'));
	}
}

// The database handler of Dolibarr, without the constants nor the modules (the driver reads the charset in $conf)
$conf = new Conf();
$conf->db->type = $dolibarr_main_db_type;
$conf->db->prefix = $dolibarr_main_db_prefix;
$conf->db->character_set = $dolibarr_main_db_character_set;
$conf->db->dolibarr_main_db_collation = $dolibarr_main_db_collation;
$db = getDoliDBInstance($dolibarr_main_db_type, $dolibarr_main_db_host, $dolibarr_main_db_user, $dolibarr_main_db_pass, $dolibarr_main_db_name, (int) $dolibarr_main_db_port);
if (empty($db->connected)) {
	doliRealtimeLiveReply(503, array('error' => 'database'));
}

// Checked again at each call, lightly: a user disabled or the module disabled apply at once
if (!DoliRealtimeEvent::stillValid($db, $token['e'], $token['u'])) {
	$db->close();
	doliRealtimeLiveReply(401, array('error' => 'token'));
}
$since = isset($_GET['since']) ? max(0, (int) $_GET['since']) : 0;
$out = DoliRealtimeEvent::since($db, $token['e'], $token['u'], $token['t'], $since);
$db->close();
// Little time left: the tab asks a new token (ajax/token.php, which checks the rights and the topics again)
$out['renew'] = $token['x'] - $now < DoliRealtimeEvent::RENEW_BEFORE;
if (!$out['events'] && !$out['reset'] && !$out['renew'] && $out['last'] === $since) {
	doliRealtimeLiveReply(204);
}
doliRealtimeLiveReply(200, $out);
