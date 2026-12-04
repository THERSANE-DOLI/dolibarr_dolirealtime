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
 * \file    lib/realtime_api.lib.php
 * \ingroup dolirealtime
 * \brief   PHP contract of the real time service, declared in module_parts['realtime']
 *
 * The four functions below keep the same names, parameters and returns with any provider (this module, or the future
 * core module). A consumer finds this file without knowing the name of the provider:
 *
 *   $parts = isset($conf->modules_parts['realtime']) ? $conf->modules_parts['realtime'] : array();
 *   $path = isset($parts['realtime']) ? $parts['realtime'] : reset($parts);   // the core provider first
 *   if ($path && dol_include_once($path) && realtimeIsActive()) {
 *       realtimePublish('mymodule', array('user/12', 'user/15'), 'msg', array('conv' => 40, 'msg' => 812), $user);
 *   }
 *
 * Each function is declared only if missing: when both providers are loaded, the first file wins and the other one
 * changes nothing.
 */

require_once __DIR__.'/../class/dolirealtime.class.php';
require_once __DIR__.'/../class/dolirealtimewebpush.class.php';
require_once __DIR__.'/../class/dolirealtimedevice.class.php';

if (!function_exists('realtimeIsActive')) {
	/**
	 * @return bool The real time service listens (mode other than « Standard »)
	 */
	function realtimeIsActive()
	{
		return DoliRealtime::isActive();
	}
}

if (!function_exists('realtimePublish')) {
	/**
	 * Publish an event, written to the journal for each topic
	 *
	 * @param string              $module Code of the module ([a-z0-9_]{1,32})
	 * @param string[]            $topics Topics: 'user/<id>' (personal), '<module>/<name>/<id>' (shared, see the hook realtimeTopics)
	 * @param string              $type   Code of the event ([a-z0-9_]{1,32})
	 * @param array<string,mixed> $data   Integers, booleans and short codes only (lists of them allowed): never a text
	 * @param User|null           $author User who did it (his own tab does not get the event back)
	 * @return int                        Rows written, 0 when the service does not listen, -1 when refused
	 */
	function realtimePublish($module, array $topics, $type, array $data = array(), $author = null)
	{
		global $db;

		$rt = new DoliRealtime($db);

		return $rt->publish($module, $topics, $type, $data, $author);
	}
}

if (!function_exists('realtimeSignal')) {
	/**
	 * Short-lived event (« is writing »): never written, delivered only by the push service of the mode « Instant »
	 *
	 * @param string              $module Code of the module
	 * @param string[]            $topics Topics
	 * @param string              $type   Code of the event
	 * @param array<string,mixed> $data   Integers, booleans and short codes only
	 * @return void
	 */
	function realtimeSignal($module, array $topics, $type, array $data = array())
	{
		global $db;

		$rt = new DoliRealtime($db);
		$rt->signal($module, $topics, $type, $data);
	}
}

if (!function_exists('realtimeClientConfig')) {
	/**
	 * Configuration of the browser for a user: token of the light call, rhythm
	 *
	 * @param User $user User
	 * @return array<string,mixed> ['mode' => 'standard'] when the service does not listen
	 */
	function realtimeClientConfig(User $user)
	{
		global $db;

		$rt = new DoliRealtime($db);

		return $rt->clientConfig($user);
	}
}

// ---------- Web Push (lot RT6a): notifications of the system, the page or the application being closed ----------

if (!function_exists('realtimeWebPushAvailable')) {
	/**
	 * @return bool Web Push can be used on this instance (keys made, openssl and curl in PHP). Independent of the mode
	 *              of the real time service.
	 */
	function realtimeWebPushAvailable()
	{
		return DoliRealtimeWebPush::available();
	}
}

if (!function_exists('realtimeWebPushSend')) {
	/**
	 * Send a notification to the browsers subscribed by some users for a module. The content is encrypted for each
	 * browser (the push service of Google, Apple or Mozilla never reads it).
	 *
	 * @param string              $module  Code of the module (the one given by the browser when it subscribed)
	 * @param int[]               $userIds Users (the module checks their rights before)
	 * @param array<string,mixed> $payload For the service worker of the module, read by js/webpush-sw.js: title, body,
	 *                                     tag (one notification per tag), url (opened by a click), count (number on
	 *                                     the icon), icon, renotify
	 * @param array<string,mixed> $options ttl (seconds), urgency, topic, filter (callable on each subscription: its
	 *                                     params, the settings of the module for this device)
	 * @return int                         Notifications accepted by the push services, < 0 on error
	 */
	function realtimeWebPushSend($module, array $userIds, array $payload, array $options = array())
	{
		global $db;

		$wp = new DoliRealtimeWebPush($db);

		return $wp->send($module, $userIds, $payload, $options);
	}
}

if (!function_exists('realtimeFlush')) {
	/**
	 * Send at once the events waiting for the push service. A page sends them at its end by itself: only a script
	 * that runs for long (collector, daemon) calls it, after its publications, else the events of the mode
	 * « Instant » would wait for the end of the script (the journal read by live.php gets them anyway).
	 *
	 * @return bool False when the push service refused them (the journal keeps them)
	 */
	function realtimeFlush()
	{
		return DoliRealtimePush::flush(false);
	}
}

// ---------- Trusted devices (lot RT6b): a phone that opens one module without any session of Dolibarr ----------

if (!function_exists('realtimeDevices')) {
	/**
	 * The trusted devices of the brick. A module calls, in its entry files and only when there is no session:
	 *
	 *   $cookie = DoliRealtimeDevice::readCookie('mymodule');        // before main.inc.php: entity (DOLENTITY), NOLOGIN
	 *   $u = realtimeDevices()->login('mymodule', function ($u) { return <right of the module>; });
	 *
	 * then sends DoliRealtimeDevice::sendCookie() when ->newCookie is set, checks sameOrigin() and its own header on
	 * every write. Pairing: pairStart() / pairState() / pairAnswer() on the computer (session), pairRequest() /
	 * pairClaim() on the phone. See the rules in class/dolirealtimedevice.class.php.
	 *
	 * @return DoliRealtimeDevice
	 */
	function realtimeDevices()
	{
		global $db;

		return new DoliRealtimeDevice($db);
	}
}
