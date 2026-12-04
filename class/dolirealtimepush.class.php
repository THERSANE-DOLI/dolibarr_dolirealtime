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
 * \file    class/dolirealtimepush.class.php
 * \ingroup dolirealtime
 * \brief   Push drivers of the mode « Instant »: the list, the one chosen, the events of the request delivered at its end
 */

require_once __DIR__.'/push/dolirealtimepushdriverinterface.class.php';

/**
 * Mode « Instant » (REALTIME_MODE = 'instant'):
 * - the events written in the journal are queued here and given to the chosen driver once, at the end of the request
 *   (one message per publication, to all its topics);
 * - the short-lived events (realtimeSignal) are queued the same way, never written;
 * - nothing of the action waits for the service, a failure is only written for the administrator (the light call
 *   live.php keeps going, slower, and catches up by the cursor);
 * - the module ships Mercure; another module adds a driver with the hook realtimePushDrivers (context « realtime »):
 *   its method puts in $this->results code => array('class' => ..., 'file' => path for dol_include_once, 'label' =>
 *   translation key, 'doc' => optional https address of its documentation). The class has the methods of
 *   DoliRealtimePushDriverInterface, without having to implement it.
 */
class DoliRealtimePush
{
	/** Mode of REALTIME_MODE that uses a driver */
	const MODE = 'instant';

	/** Methods a driver must have */
	const METHODS = array('code', 'label', 'fields', 'configure', 'isConfigured', 'publish', 'subscriber', 'jsFile', 'test', 'error');

	/** A failure is written again for the administrator at most every 10 minutes */
	const ERROR_EVERY = 600;

	/** Seconds without delivery after a failure (the hub slow or down): the requests no longer wait for it */
	const PAUSE = 30;

	/** Messages delivered by one request at most; beyond, the browsers catch up by the light call (journal) */
	const MAX_MESSAGES = 50;

	/** @var array<string,array{class:string,file:string,label:string,doc:string}>|null */
	protected static $drivers = null;

	/** @var object|false|null Driver of the settings (false: none) */
	protected static $active = null;

	/** @var array<int,array{topics:string[],data:array<string,mixed>}> */
	protected static $queue = array();

	/** @var bool */
	protected static $flushRegistered = false;

	/**
	 * @return array<string,array{class:string,file:string,label:string,doc:string}> Code => description
	 */
	public static function drivers()
	{
		global $hookmanager, $db;

		if (self::$drivers !== null) {
			return self::$drivers;
		}
		$list = array(
			'mercure' => array('class' => 'DoliRealtimeMercure', 'file' => '/dolirealtime/class/push/dolirealtimemercure.class.php', 'label' => 'DoliRealtimePushMercure', 'doc' => ''),
		);
		if (!is_object($hookmanager)) {
			include_once DOL_DOCUMENT_ROOT.'/core/class/hookmanager.class.php';
			$hookmanager = new HookManager($db);
		}
		$hookmanager->initHooks(array('realtime'));
		$parameters = array('drivers' => $list);
		$action = '';
		$object = null;
		$reshook = $hookmanager->executeHooks('realtimePushDrivers', $parameters, $object, $action);
		if ($reshook >= 0 && is_array($hookmanager->resArray)) {
			foreach ($hookmanager->resArray as $code => $desc) {
				if (isset($list[$code]) || !preg_match('/^[a-z0-9_]{1,32}$/', (string) $code) || !is_array($desc) || empty($desc['class']) || empty($desc['file'])) {
					continue;
				}
				$doc = isset($desc['doc']) ? self::cleanUrl((string) $desc['doc']) : '';
				$list[$code] = array('class' => (string) $desc['class'], 'file' => (string) $desc['file'], 'label' => isset($desc['label']) ? (string) $desc['label'] : (string) $code,
					'doc' => strpos($doc, 'https://') === 0 ? $doc : '');
			}
		}
		self::$drivers = $list;

		return $list;
	}

	/**
	 * A driver, not configured
	 *
	 * @param string $code Code
	 * @return object|null Object with the methods of DoliRealtimePushDriverInterface
	 */
	public static function make($code)
	{
		$drivers = self::drivers();
		if (!isset($drivers[$code])) {
			return null;
		}
		$desc = $drivers[$code];
		if (!class_exists($desc['class'])) {
			dol_include_once($desc['file']);
		}
		if (!class_exists($desc['class'])) {
			return null;
		}
		foreach (self::METHODS as $m) {
			if (!method_exists($desc['class'], $m)) {
				return null;
			}
		}

		return new $desc['class']();
	}

	/**
	 * Name of the constant of a setting of a driver
	 *
	 * @param string $code Driver
	 * @param string $key  Field
	 * @return string
	 */
	public static function constName($code, $key)
	{
		return 'REALTIME_PUSH_'.strtoupper($code).'_'.strtoupper($key);
	}

	/**
	 * Values of the settings of a driver (secrets decrypted)
	 *
	 * @param object $driver Driver
	 * @return array<string,string>
	 */
	public static function values($driver)
	{
		$out = array();
		foreach ($driver->fields() as $key => $f) {
			$v = getDolGlobalString(self::constName($driver->code(), $key), isset($f['default']) ? (string) $f['default'] : '');
			if ($f['type'] === 'secret' && $v !== '') {
				$v = (string) dolDecrypt($v);
			}
			$out[$key] = $v;
		}

		return $out;
	}

	/**
	 * An address of the settings of a driver: http(s), a host, no user, password, query nor fragment in it. An address
	 * given to the browsers (with a token) is https, except on the computer itself (development)
	 *
	 * @param string $url    Address
	 * @param bool   $public Given to the browsers
	 * @return string        '' if refused
	 */
	public static function cleanUrl($url, $public = false)
	{
		$url = trim((string) $url);
		$p = parse_url($url);
		if ($url === '' || !is_array($p) || empty($p['host']) || !in_array(strtolower($p['scheme'] ?? ''), array('http', 'https'), true) || isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])) {
			return '';
		}
		if ($public && strtolower($p['scheme']) !== 'https' && !self::isLoopback($p['host'])) {
			return '';
		}

		return $url;
	}

	/**
	 * @param string $host Host of an address
	 * @return bool        The computer itself (localhost, *.localhost, 127.0.0.0/8, ::1)
	 */
	public static function isLoopback($host)
	{
		$host = strtolower(trim((string) $host, '[]'));
		if ($host === 'localhost' || substr($host, -10) === '.localhost' || $host === '::1') {
			return true;
		}

		return (bool) preg_match('/^127\.\d{1,3}\.\d{1,3}\.\d{1,3}$/', $host);
	}

	/**
	 * Mark of this instance on a shared service: derived from its unique id, the id itself never leaves
	 *
	 * @return string
	 */
	public static function namespaceId()
	{
		global $conf;

		$id = (string) (!empty($conf->file->instance_unique_id) ? $conf->file->instance_unique_id : '');

		return substr(hash_hmac('sha256', 'dolibarr-realtime-namespace', $id !== '' ? $id : (string) DOL_DOCUMENT_ROOT), 0, 16);
	}

	/**
	 * Mark of the settings of a driver that passed its test: any change of a setting (or of a key) changes it. Only
	 * a keyed hash is stored, never the values
	 *
	 * @param object               $driver Driver
	 * @param array<string,string> $values Its values (secrets decrypted)
	 * @return string
	 */
	public static function fingerprint($driver, array $values)
	{
		global $conf;

		ksort($values);
		$key = (string) (!empty($conf->file->instance_unique_id) ? $conf->file->instance_unique_id : DOL_DOCUMENT_ROOT);

		return hash_hmac('sha256', $driver->code()."\n".json_encode($values), 'dolibarr-realtime-push-tested|'.$key);
	}

	/**
	 * @param object               $driver Driver
	 * @param array<string,string> $values Its values
	 * @return bool                Its test passed with these very settings
	 */
	public static function isTested($driver, array $values)
	{
		$saved = getDolGlobalString('REALTIME_PUSH_TESTED');

		return $saved !== '' && hash_equals($saved, self::fingerprint($driver, $values));
	}

	/**
	 * Driver of the settings (configured, and tested with these settings), whatever the mode
	 *
	 * @return object|null
	 */
	public static function ready()
	{
		$driver = self::make(getDolGlobalString('REALTIME_PUSH_DRIVER', 'mercure'));
		if (!$driver) {
			return null;
		}
		$values = self::values($driver);
		$driver->configure($values, self::namespaceId());

		return $driver->isConfigured() && self::isTested($driver, $values) ? $driver : null;
	}

	/**
	 * Driver used when the mode is « Instant »: configured and tested with its present settings. Otherwise none: the
	 * browsers follow at the rhythm of the mode « Fast » (the light call alone) until the service passes its test again
	 *
	 * @return object|null
	 */
	public static function active()
	{
		if (getDolGlobalString('REALTIME_MODE') !== self::MODE) {
			return null;
		}
		if (self::$active === null) {
			self::$active = self::ready() ?: false;
		}

		return self::$active ?: null;
	}

	/**
	 * Forget the driver and the list (tests, settings saved during the request)
	 *
	 * @param object|null $driver A driver to use instead of the settings (tests)
	 * @return void
	 */
	public static function reset($driver = null)
	{
		self::$drivers = null;
		self::$active = $driver === null ? null : $driver;
		self::$queue = array();
	}

	/**
	 * Queue an event, delivered at the end of the request
	 *
	 * @param string[]            $topics Topics
	 * @param array<string,mixed> $event  Event, as the browser receives it (numbers and codes only)
	 * @return bool               Queued (false: no driver)
	 */
	public static function queue(array $topics, array $event)
	{
		if (!self::active()) {
			return false;
		}
		self::$queue[] = array('topics' => array_values($topics), 'data' => $event);
		if (!self::$flushRegistered) {
			self::$flushRegistered = true;
			register_shutdown_function(array(__CLASS__, 'flush'));
		}

		return true;
	}

	/**
	 * @return array<int,array{topics:string[],data:array<string,mixed>}> Messages waiting (tests)
	 */
	public static function pending()
	{
		return self::$queue;
	}

	/**
	 * Deliver the messages of the request (end of the request; tests and long running scripts call it)
	 *
	 * @param bool $finish End the answer to the browser first (end of a page only, never in the middle of it)
	 * @return bool        Delivered, or nothing to deliver
	 */
	public static function flush($finish = true)
	{
		$messages = array_slice(self::$queue, 0, self::MAX_MESSAGES);
		self::$queue = array();
		$driver = self::active();
		if (!$messages || !$driver) {
			return true;
		}
		// A failure a moment ago: nothing tried, the journal stays the reference (the browsers ask it)
		if (self::paused()) {
			return false;
		}
		// The answer goes to the browser first: the user never waits for the hub (PHP-FPM). The session is written
		// before, else the next request of the user would wait for its lock
		if ($finish && function_exists('fastcgi_finish_request') && !defined('REALTIME_PUSH_NO_FINISH')) {
			if (session_status() === PHP_SESSION_ACTIVE) {
				session_write_close();
			}
			fastcgi_finish_request();
		}
		$ok = $driver->publish($messages);
		self::noteResult($ok, $ok ? '' : $driver->error());

		return $ok;
	}

	/**
	 * @return string File whose date is the last failure of a delivery (pause)
	 */
	public static function pauseFile()
	{
		return DOL_DATA_ROOT.'/dolirealtime/push-pause';
	}

	/**
	 * @return bool A delivery failed less than PAUSE seconds ago
	 */
	public static function paused()
	{
		$file = self::pauseFile();
		clearstatcache(true, $file);

		return is_file($file) && time() - (int) @filemtime($file) < self::PAUSE;
	}

	/**
	 * File of the last failure: the delivery runs after Dolibarr closed its database at the end of the request, so the
	 * failure is kept in a small file (global, as the setting), never in the database
	 *
	 * @return string
	 */
	public static function errorFile()
	{
		return DOL_DATA_ROOT.'/dolirealtime/push-last-error.json';
	}

	/**
	 * @return array{at:int,message:string}|null Last failure, null when the last delivery worked
	 */
	public static function lastError()
	{
		$file = self::errorFile();
		if (!is_file($file)) {
			return null;
		}
		$data = json_decode((string) @file_get_contents($file, false, null, 0, 4096), true);

		return is_array($data) && isset($data['at'], $data['message']) && is_scalar($data['message']) ? array('at' => (int) $data['at'], 'message' => self::safeText((string) $data['message'])) : null;
	}

	/**
	 * Text of an error shown to the administrator: letters, digits and a few signs only (an error may quote the answer
	 * of a service, the file may be written by something else)
	 *
	 * @param string $text Text
	 * @return string
	 */
	public static function safeText($text)
	{
		$text = (string) preg_replace('/[^\p{L}\p{N} .,:;()\/_+-]/u', ' ', (string) $text);

		return dol_trunc(trim((string) preg_replace('/\s+/', ' ', $text)), 200, 'right', 'UTF-8', 1);
	}

	/**
	 * @return void
	 */
	public static function clearError()
	{
		foreach (array(self::errorFile(), self::pauseFile()) as $file) {
			if (is_file($file)) {
				@unlink($file);
			}
		}
	}

	/**
	 * Failure kept for the administrator (setup page), written again at most every 10 minutes; cleared by the next
	 * success
	 *
	 * @param bool   $ok    Delivered
	 * @param string $error Error
	 * @return void
	 */
	protected static function noteResult($ok, $error)
	{
		if ($ok) {
			self::clearError();
			return;
		}
		dol_syslog(__METHOD__.' '.$error, LOG_WARNING);
		$dir = dirname(self::pauseFile());
		if (!is_dir($dir)) {
			dol_mkdir($dir);
		}
		@touch(self::pauseFile());
		$last = self::lastError();
		if (!$last || dol_now() - $last['at'] >= self::ERROR_EVERY) {
			@file_put_contents(self::errorFile(), json_encode(array('at' => dol_now(), 'message' => self::safeText($error))));
		}
	}

	/**
	 * What the browser of a user needs to receive his topics by the push service
	 *
	 * @param int      $userId  User
	 * @param string[] $topics  Topics of his token of the light call
	 * @param int      $expires End of validity
	 * @return array{driver:string,js:string,config:array<string,mixed>}|null
	 */
	public static function subscriber($userId, array $topics, $expires)
	{
		$driver = self::active();
		if (!$driver) {
			return null;
		}
		$config = $driver->subscriber($topics, (int) $userId, (int) $expires);
		if (!$config) {
			return null;
		}

		return array('driver' => $driver->code(), 'js' => dol_buildpath($driver->jsFile(), 1), 'config' => $config);
	}

	// ---------- Settings (setup page) ----------

	/**
	 * Save the driver chosen and its settings; a secret left empty keeps the one saved
	 *
	 * @param DoliDB               $db     Database handler
	 * @param string               $code   Driver
	 * @param array<string,string> $values Values typed
	 * @return string                      '' if saved, else the translated error
	 */
	public static function save($db, $code, array $values)
	{
		global $langs;

		$driver = self::make((string) $code);
		if (!$driver) {
			return $langs->trans('DoliRealtimePushUnknownDriver');
		}
		// Every address checked before anything is saved: a refused one changes nothing
		$saved = self::values($driver);
		$moved = false;
		foreach ($driver->fields() as $key => $f) {
			$v = trim((string) ($values[$key] ?? ''));
			$label = $langs->trans($f['label']);
			if ($f['type'] === 'url' && $v !== '' && self::cleanUrl($v) === '') {
				return $langs->trans('DoliRealtimePushBadUrl', $label);
			}
			// Given to the browsers with their token: https (http on the computer itself only)
			if ($f['type'] === 'url' && $v !== '' && !empty($f['public']) && self::cleanUrl($v, true) === '') {
				return $langs->trans('DoliRealtimePushNeedsHttps', $label);
			}
			if ($f['type'] === 'url' && $v !== trim((string) $saved[$key])) {
				$moved = true;
			}
			if ($f['type'] !== 'secret' && dol_strlen($v) > 255) {
				return $langs->trans('DoliRealtimePushTooLong', $label);
			}
		}
		// Another service: the saved keys are not sent to it (tokens signed with them would be), they are typed again
		if ($moved) {
			foreach ($driver->fields() as $key => $f) {
				if ($f['type'] === 'secret' && $saved[$key] !== '' && trim((string) ($values[$key] ?? '')) === '') {
					return $langs->trans('DoliRealtimePushKeysAgain', $langs->trans($f['label']));
				}
			}
		}
		dolibarr_set_const($db, 'REALTIME_PUSH_DRIVER', $driver->code(), 'chaine', 0, '', 0);
		foreach ($driver->fields() as $key => $f) {
			$const = self::constName($driver->code(), $key);
			$v = trim((string) ($values[$key] ?? ''));
			if ($f['type'] === 'secret') {
				if ($v !== '') {
					dolibarr_set_const($db, $const, dolEncrypt($v), 'chaine', 0, '', 0);
				}
				continue;
			}
			if ($v === '') {
				dolibarr_del_const($db, $const, 0);
			} else {
				dolibarr_set_const($db, $const, $v, 'chaine', 0, '', 0);
			}
		}
		self::clearError();
		self::reset();

		return '';
	}

	/**
	 * Test of the driver of the settings (the button of the setup page). Passed: these settings may be used by the mode
	 * « Instant »; failed: not any more, the browsers go back to the rhythm of the mode « Fast » until the next success.
	 *
	 * @param DoliDB $db Database handler
	 * @return array{ok:bool,message:string,ms:int}
	 */
	public static function test($db)
	{
		global $langs;

		$driver = self::make(getDolGlobalString('REALTIME_PUSH_DRIVER', 'mercure'));
		if (!$driver) {
			return array('ok' => false, 'message' => $langs->trans('DoliRealtimePushUnknownDriver'), 'ms' => 0);
		}
		$values = self::values($driver);
		$driver->configure($values, self::namespaceId());
		$res = $driver->test();
		if (!empty($res['ok'])) {
			dolibarr_set_const($db, 'REALTIME_PUSH_TESTED', self::fingerprint($driver, $values), 'chaine', 0, '', 0);
		} else {
			dolibarr_del_const($db, 'REALTIME_PUSH_TESTED', 0);
		}
		self::reset();
		// Plain text (a driver of another module may quote the answer of its service)
		return array(
			'ok' => !empty($res['ok']),
			'message' => html_entity_decode(strip_tags((string) ($res['message'] ?? '')), ENT_QUOTES, 'UTF-8'),
			'ms' => (int) ($res['ms'] ?? 0),
		);
	}
}
