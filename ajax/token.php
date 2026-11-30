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
 * \file    ajax/token.php
 * \ingroup dolirealtime
 * \brief   Token of the light call (live.php), asked by the leader tab at the start and before its end
 *
 * A read without side effect: GET, no CSRF token (the answer cannot be read by another site, it has no CORS header).
 * The token holds the user, the entity and the topics he may read now (hook realtimeTopics, rights checked by each
 * module), signed with the key of the instance.
 *
 * 200 {mode, token, expires, entity, interval, idle, url, last} | {mode: 'standard'} | 401 session expired |
 * 409 the page was loaded in another entity (header X-Realtime-Entity)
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
 * @var User $user
 */

require_once __DIR__.'/../class/dolirealtime.class.php';

// Nothing written: the session is let go at once (PHP runs the calls of one session one after the other)
if (session_status() === PHP_SESSION_ACTIVE) {
	session_write_close();
}

if (empty($user->id)) {
	http_response_code(401);
	print json_encode(array('error' => 'session_expired'));
	exit;
}

// The entity of the session changed in another tab: the page must be loaded again, its token would be the one of
// another entity
$sent = (string) ($_SERVER['HTTP_X_REALTIME_ENTITY'] ?? '');
if ($sent !== '' && ctype_digit($sent) && (int) $sent !== (int) $conf->entity) {
	http_response_code(409);
	print json_encode(array('error' => 'entity_changed'));
	exit;
}

$rt = new DoliRealtime($db);
print json_encode($rt->clientConfig($user));
$db->close();
