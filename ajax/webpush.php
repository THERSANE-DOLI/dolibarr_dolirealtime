<?php
/* Copyright (C) 2026		John BOTELLA
 *
 * This program is free software; you can redistribute it and/or modify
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
 * \file    ajax/webpush.php
 * \ingroup dolirealtime
 * \brief   Subscriptions of the browsers to Web Push (lot RT6a), used by Dolibarr.tools.webpush
 *
 * Logged-in user only; CSRF token on every write. A browser subscribes for a module (its code) and for the user of
 * the session; the module decides later whom to notify (realtimeWebPushSend()), after its own checks of rights.
 *
 * GET  action=token                                                current CSRF token
 * GET  action=state&endpoint=                                      this browser is subscribed (and for which module)
 * POST action=subscribe&module=&endpoint=&p256dh=&auth=&label=&params=&token=
 * POST action=unsubscribe&endpoint=&token=
 * POST action=test&endpoint=&token=                                a notification to this browser only
 */

if (!defined('NOTOKENRENEWAL')) {
	define('NOTOKENRENEWAL', '1');
}
if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', '1');
}
if (!defined('NOREQUIREHTML')) {
	define('NOREQUIREHTML', '1');
}
if (!defined('NOREQUIREAJAX')) {
	define('NOREQUIREAJAX', '1');
}
if (!defined('NOREDIRECTBYMAINTOLOGIN')) {
	define('NOREDIRECTBYMAINTOLOGIN', '1');
}
// The CSRF check of main.inc.php answers with an HTML page: the token is checked below, with a JSON answer
if (!defined('NOCSRFCHECK')) {
	define('NOCSRFCHECK', '1');
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

$res = 0;
if (!empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php";
}
if (!$res && file_exists(__DIR__."/../../main.inc.php")) {
	$res = @include __DIR__."/../../main.inc.php";
}
if (!$res && file_exists(__DIR__."/../../../main.inc.php")) {
	$res = @include __DIR__."/../../../main.inc.php";
}
if ($res === 'ERROR_NOT_LOGGED') {
	http_response_code(401);
	print json_encode(array('error' => 'session_expired'));
	exit;
}
if (!$res) {
	http_response_code(500);
	print json_encode(array('error' => 'setup'));
	exit;
}

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

require_once __DIR__.'/../class/dolirealtimewebpush.class.php';

/**
 * @param array<string,mixed> $data Answer
 * @param int                 $code HTTP code
 * @return never
 */
function realtimeWebPushReply($data, $code = 200)
{
	global $db;

	http_response_code($code);
	print json_encode($data);
	if (is_object($db)) {
		$db->close();
	}
	exit;
}

if (empty($user->id)) {
	realtimeWebPushReply(array('error' => 'session_expired'), 401);
}
// Never for an external user (customer or supplier account)
if (!empty($user->socid)) {
	realtimeWebPushReply(array('error' => 'forbidden'), 403);
}
$langs->loadLangs(array('dolirealtime@dolirealtime'));
$action = GETPOST('action', 'aZ09');
if ($action === 'token') {
	realtimeWebPushReply(array('token' => currentToken()));
}
if (!DoliRealtimeWebPush::available()) {
	realtimeWebPushReply(array('error' => 'unavailable'), 503);
}
if (in_array($action, array('subscribe', 'unsubscribe', 'test'), true)) {
	if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
		realtimeWebPushReply(array('error' => 'post_required'), 405);
	}
	$token = (string) GETPOST('token', 'alphanohtml');
	if ($token === '' || !hash_equals((string) currentToken(), $token)) {
		realtimeWebPushReply(array('error' => 'bad_token'), 403);
	}
}
if (session_status() === PHP_SESSION_ACTIVE) {
	session_write_close();
}

$wp = new DoliRealtimeWebPush($db);
$endpoint = (string) GETPOST('endpoint', 'restricthtml');

switch ($action) {
	case 'state':
		$sub = $wp->subscriptionOf($user, $endpoint);
		realtimeWebPushReply(array('subscribed' => (bool) $sub, 'module' => $sub ? (string) $sub->module : '', 'params' => $sub && $sub->params !== '' ? json_decode((string) $sub->params, true) : null));
		// no break
	case 'subscribe':
		$params = (string) GETPOST('params', 'restricthtml');
		if ($params !== '' && (strlen($params) > 1000 || !is_array(json_decode($params, true)))) {
			realtimeWebPushReply(array('error' => 'bad_value'), 400);
		}
		$id = $wp->subscribe($user, GETPOST('module', 'aZ09'), $endpoint, GETPOST('p256dh', 'alphanohtml'), GETPOST('auth', 'alphanohtml'), GETPOST('label', 'alphanohtml'), $params);
		if ($id < 0) {
			realtimeWebPushReply(array('error' => $wp->error), 400);
		}
		realtimeWebPushReply(array('ok' => 1));
		// no break
	case 'unsubscribe':
		realtimeWebPushReply(array('ok' => $wp->unsubscribe($user, $endpoint) ? 1 : 0));
		// no break
	case 'test':
		$sub = $wp->subscriptionOf($user, $endpoint);
		if (!$sub) {
			realtimeWebPushReply(array('error' => 'not_subscribed'), 404);
		}
		$hash = hash('sha256', $endpoint);
		$sent = $wp->send((string) $sub->module, array((int) $user->id), array(
			'title' => $langs->transnoentitiesnoconv('DoliRealtimeWebPushTestTitle'),
			'body' => $langs->transnoentitiesnoconv('DoliRealtimeWebPushTestBody'),
			'tag' => 'webpush-test',
		), array('ttl' => 300, 'filter' => function ($s) use ($hash) {
			return hash('sha256', (string) $s->endpoint) === $hash;
		}));
		realtimeWebPushReply(array('sent' => max(0, $sent), 'answers' => $wp->answers));
		// no break
	default:
		realtimeWebPushReply(array('error' => 'unknown_action'), 400);
}
