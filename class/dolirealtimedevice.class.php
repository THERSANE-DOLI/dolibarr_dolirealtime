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
 * \file    class/dolirealtimedevice.class.php
 * \ingroup dolirealtime
 * \brief   Trusted devices: a phone that opens ONE module without any session of Dolibarr (lot RT6b)
 */

require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';

/**
 * Decided by John (2026-11-30): a device paired by QR code gets a token limited to one module, never a session of
 * Dolibarr. The rules (analysis RT3, section RT6):
 * 1. one door: login() below, called by the entry files of the module only, when they have no session;
 * 2. token « <entity>.<selector>.<validator> »: selector 12 random bytes, validator 32 random bytes, only the SHA-256
 *    of the validator stored; bound to the user, the entity and the module; the validator is replaced when used
 *    (at most every ROTATE_SECONDS, so that the parallel calls of one page do not fight); an old validator used
 *    after GRACE_SECONDS is a copied cookie: this device is revoked and its user warned (Web Push), the other devices
 *    of the user stay (an iPhone may keep two copies, Safari and the application of the home screen: audit RLTM-004);
 * 3. cookie HttpOnly, Secure (HTTPS, or localhost), SameSite=Strict, path = folder of the module (never sent to the
 *    other pages of Dolibarr);
 * 4. each call checks the account as the login of Dolibarr does (enabled, internal, validity dates, sessions closed
 *    by « disconnect all », password changed), the entity, and the right given by the module;
 * 5. DEFAULT_DAYS without use, MAX_DAYS after the creation; revoked by the user, by the administrator;
 * 6. writes: SameSite=Strict, sameOrigin() and a header of the module (checked by the module);
 * 7. pairing: token of one use (PAIR_SECONDS), accepted on the computer of the user with the number of 2 digits
 *    shown on the phone, picked among 3 (a QR code seen by someone else, in a shared screen, cannot be accepted by
 *    mistake: the phone of the user shows no number); only the phone that asked receives the device (claim secret);
 * 8. nothing is told of why a device is refused to the caller; the reason is logged.
 */
class DoliRealtimeDevice
{
	/** Name of the cookie of a module (+ code of the module) */
	const COOKIE = 'DOLRT_DEVICE_';

	/** Days without use before a device falls (REALTIME_DEVICE_DAYS, 0 = trusted devices off) */
	const DEFAULT_DAYS = 30;

	/** Days after the creation, whatever the use */
	const MAX_DAYS = 180;

	/** The validator is replaced at most every ... seconds */
	const ROTATE_SECONDS = 300;

	/** The previous validator still accepted during ... seconds (calls already on their way) */
	const GRACE_SECONDS = 120;

	/** Life of a pairing token */
	const PAIR_SECONDS = 300;

	/** Devices of a user and a module at most: the oldest one is revoked beyond */
	const MAX_DEVICES = 10;

	/** @var DoliDB */
	protected $db;

	/** @var string Why the last call failed (logged, never shown to the device) */
	public $error = '';

	/** @var string New value of the cookie after a replacement of the validator ('' when unchanged) */
	public $newCookie = '';

	/** @var int Device used by the last login() */
	public $deviceId = 0;

	/** @var int Number shown on the phone after pairRequest() */
	public $code = 0;

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * @return int Days without use before a device falls; 0: trusted devices are off
	 */
	public static function days()
	{
		return max(0, getDolGlobalInt('REALTIME_DEVICE_DAYS', self::DEFAULT_DAYS));
	}

	/**
	 * @return bool Trusted devices can be paired and used
	 */
	public static function enabled()
	{
		// The brick itself must be on: turning the module off turns every device off (audit RLTM-003)
		return (isModEnabled('dolirealtime') || isModEnabled('realtime')) && self::days() > 0;
	}

	/**
	 * Number of 2 digits shown on the phone that asks, read from its claim (nothing more stored)
	 *
	 * @param string $claimHash SHA-256 of the claim secret
	 * @return int              10 to 99
	 */
	public static function codeOf($claimHash)
	{
		return 10 + hexdec(substr((string) $claimHash, 0, 7)) % 90;
	}

	/**
	 * The 3 numbers offered on the computer: the one of the phone and 2 others, always the same for one request
	 *
	 * @param string $claimHash SHA-256 of the claim secret
	 * @return int[]            Sorted
	 */
	public static function choicesOf($claimHash)
	{
		$out = array(self::codeOf($claimHash));
		$h = hash('sha256', 'realtime-pair-choices|'.$claimHash);
		for ($i = 0; count($out) < 3 && $i < 9; $i++) {
			$n = 10 + hexdec(substr($h, $i * 7, 7)) % 90;
			if (!in_array($n, $out, true)) {
				$out[] = $n;
			}
		}
		for ($n = 10; count($out) < 3; $n++) {
			if (!in_array($n, $out, true)) {
				$out[] = $n;
			}
		}
		sort($out);

		return $out;
	}

	/**
	 * Read the cookie of a module (format only): to be used before main.inc.php, to choose the entity (DOLENTITY)
	 *
	 * @param string $module Code of the module
	 * @return array{entity:int,selector:string,validator:string}|null
	 */
	public static function readCookie($module)
	{
		$name = self::COOKIE.$module;
		if (!preg_match('/^[a-z0-9_]{1,32}$/', (string) $module) || empty($_COOKIE[$name]) || !is_string($_COOKIE[$name])) {
			return null;
		}
		if (!preg_match('/^(\d{1,9})\.([0-9a-f]{24})\.([0-9a-f]{64})$/', $_COOKIE[$name], $m)) {
			return null;
		}

		return array('entity' => (int) $m[1], 'selector' => $m[2], 'validator' => $m[3]);
	}

	/**
	 * Browser read in a user agent, for the name shown to the user
	 *
	 * @param string $ua User agent
	 * @return string    edge, firefox, chrome, safari or other
	 */
	protected static function browserOf($ua)
	{
		$ua = (string) $ua;
		if (preg_match('/(Edg|EdgiOS|EdgA)\//', $ua)) {
			return 'edge';
		}
		if (preg_match('/(Firefox|FxiOS)\//', $ua)) {
			return 'firefox';
		}
		if (preg_match('/(Chrome|CriOS)\//', $ua)) {
			return 'chrome';
		}

		return preg_match('/Safari\//', $ua) ? 'safari' : 'other';
	}

	/**
	 * @param string $ua User agent
	 * @return string    android, ios, windows, macos, linux or other
	 */
	protected static function osOf($ua)
	{
		$ua = (string) $ua;

		return preg_match('/Android/', $ua) ? 'android' : (preg_match('/iPhone|iPad|iPod/', $ua) ? 'ios' : (preg_match('/Windows/', $ua) ? 'windows' : (preg_match('/Mac OS/', $ua) ? 'macos' : (preg_match('/Linux/', $ua) ? 'linux' : 'other'))));
	}

	/**
	 * Family of a browser: browser and system, never the version (it changes with the updates). On an iPhone or an iPad
	 * every browser is WebKit, and the application added to the home screen sends a user agent of its own, without
	 * « Safari/ » nor the token of the browser that added it: they all are « webkit » there, so that a phone paired in
	 * Safari is not refused by its own application (audit RLTM-009). The same for a web application of Safari on a Mac
	 * (an iPad in desktop mode says « Macintosh »).
	 *
	 * @param string $ua User agent
	 * @return string
	 */
	public static function uaFamily($ua)
	{
		$os = self::osOf($ua);
		$browser = self::browserOf($ua);
		if ($os === 'ios' || ($os === 'macos' && in_array($browser, array('safari', 'other'), true) && preg_match('/AppleWebKit\//', (string) $ua))) {
			$browser = 'webkit';
		}

		return $browser.'/'.$os;
	}

	/**
	 * Two families are the same browser (families stored before 1.3.5 on an iPhone: « safari/ios », « chrome/ios »...)
	 *
	 * @param string $a Family
	 * @param string $b Family
	 * @return bool
	 */
	public static function sameFamily($a, $b)
	{
		$norm = function ($f) {
			$f = (string) $f;
			if (preg_match('#^[a-z]+/ios$#', $f)) {
				return 'webkit/ios';
			}

			return in_array($f, array('safari/macos', 'other/macos'), true) ? 'webkit/macos' : $f;
		};

		return $norm($a) === $norm($b);
	}

	/**
	 * @param string $ua User agent
	 * @return string    Name of a device as its user reads it (« Chrome Android »)
	 */
	public static function labelOf($ua)
	{
		$browser = self::browserOf($ua);
		$os = self::osOf($ua);
		$names = array('edge' => 'Edge', 'firefox' => 'Firefox', 'chrome' => 'Chrome', 'safari' => 'Safari', 'other' => '', 'android' => 'Android', 'ios' => 'iPhone / iPad', 'windows' => 'Windows', 'macos' => 'macOS', 'linux' => 'Linux');

		return trim($names[$browser].' '.$names[$os]);
	}

	/**
	 * Fingerprint of the password stored for a user: changes when the password changes
	 *
	 * @param int $userId User
	 * @return string
	 */
	protected function passFingerprint($userId)
	{
		$row = $this->db->getRow("SELECT pass_crypted, pass FROM ".$this->db->prefix()."user WHERE rowid = ".((int) $userId));

		return hash('sha256', 'realtime-device|'.(is_object($row) ? (string) $row->pass_crypted.'|'.(string) $row->pass : ''));
	}

	/**
	 * A request comes from a page of this Dolibarr (header Origin, else Referer): writes of the devices
	 *
	 * @return bool
	 */
	public static function sameOrigin()
	{
		$host = isset($_SERVER['HTTP_HOST']) ? strtolower((string) $_SERVER['HTTP_HOST']) : '';
		$from = !empty($_SERVER['HTTP_ORIGIN']) ? (string) $_SERVER['HTTP_ORIGIN'] : (!empty($_SERVER['HTTP_REFERER']) ? (string) $_SERVER['HTTP_REFERER'] : '');
		if ($host === '' || $from === '') {
			return false;
		}
		$p = parse_url($from);
		if (empty($p['host'])) {
			return false;
		}

		return strtolower($p['host'].(!empty($p['port']) ? ':'.$p['port'] : '')) === $host;
	}

	// ---------- The door ----------

	/**
	 * Log in a device: the user of the cookie of the module, checked as the login of Dolibarr checks an account, or
	 * nothing. On success the validator may be replaced ($this->newCookie).
	 *
	 * @param string                 $module Code of the module
	 * @param callable(User):bool    $right  Right of the module for the user (checked at every call)
	 * @param int                    $now    Time (tests)
	 * @param array<string,mixed>|null $cookie Cookie (tests), else read from the request
	 * @return User|null
	 */
	public function login($module, callable $right, $now = 0, $cookie = null)
	{
		global $conf;

		$now = $now ?: dol_now();
		$this->error = '';
		$this->newCookie = '';
		$this->deviceId = 0;
		$cookie = $cookie !== null ? $cookie : self::readCookie($module);
		if (!self::enabled()) {
			return $this->refuse('off');
		}
		if (!$cookie) {
			return $this->refuse('no_cookie');
		}
		if ((int) $cookie['entity'] !== (int) $conf->entity) {
			return $this->refuse('entity');
		}
		$p = $this->db->prefix();
		$d = $this->db->getRow("SELECT rowid, entity, fk_user, module, validator_hash, prev_validator_hash, date_rotated, ua_family, pass_fingerprint, datec, date_last_use, date_expire_abs, date_revoked"
			." FROM ".$p."realtime_device WHERE selector = '".$this->db->escape($cookie['selector'])."'");
		if (!is_object($d) || $d->module !== $module || (int) $d->entity !== (int) $conf->entity) {
			return $this->refuse('unknown');
		}
		$id = (int) $d->rowid;
		if ($d->date_revoked !== null) {
			return $this->refuse('revoked');
		}
		$given = hash('sha256', $cookie['validator']);
		$rotated = (int) $this->db->jdate($d->date_rotated);
		if (!hash_equals((string) $d->validator_hash, $given)) {
			if ($d->prev_validator_hash !== null && hash_equals((string) $d->prev_validator_hash, $given)) {
				if ($now - $rotated > self::GRACE_SECONDS) {
					// An old validator, long after it was replaced: the cookie was copied. This device only (audit
					// RLTM-004: the other devices of the user are not concerned), and the user is told.
					$this->revoke($id, 'reuse');
					dol_syslog(__METHOD__.' validator reused for device '.$id.' of user '.((int) $d->fk_user).': device revoked', LOG_WARNING);
					$this->warnReuse((int) $d->fk_user, (string) $d->module, $id);
					return $this->refuse('reuse');
				}
				// A call already on its way when the validator was replaced: accepted, nothing replaced
			} else {
				return $this->refuse('validator');
			}
		}
		if ((int) $this->db->jdate($d->date_last_use) + self::days() * 86400 < $now || (int) $this->db->jdate($d->date_expire_abs) < $now) {
			$this->revoke($id, 'expired');
			return $this->refuse('expired');
		}
		$ua = isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
		if ($d->ua_family !== null && $d->ua_family !== '' && !self::sameFamily(self::uaFamily($ua), (string) $d->ua_family)) {
			$this->revoke($id, 'agent');
			return $this->refuse('agent');
		}
		// The account, as main.inc.php checks it for a session
		$u = new User($this->db);
		if ($u->fetch((int) $d->fk_user, '', '', 1) <= 0) {
			$this->revoke($id, 'user');
			return $this->refuse('user');
		}
		if ((int) $u->statut !== 1 || !empty($u->socid)) {
			$this->revoke($id, 'disabled');
			return $this->refuse('disabled');
		}
		if ((!empty($u->datestartvalidity) && $u->datestartvalidity > $now) || (!empty($u->dateendvalidity) && $u->dateendvalidity < $now)) {
			return $this->refuse('validity');
		}
		if (!empty($u->flagdelsessionsbefore) && $u->flagdelsessionsbefore > (int) $this->db->jdate($d->datec)) {
			// « Disconnect all the sessions », or a new password: the devices go too
			$this->revoke($id, 'sessions');
			return $this->refuse('sessions');
		}
		if (!hash_equals((string) $d->pass_fingerprint, $this->passFingerprint((int) $u->id))) {
			$this->revoke($id, 'password');
			return $this->refuse('password');
		}
		if ((int) $u->entity !== 0 && (int) $u->entity !== (int) $conf->entity) {
			return $this->refuse('entity');
		}
		$u->getrights();
		if (!call_user_func($right, $u)) {
			$this->revoke($id, 'right');
			return $this->refuse('right');
		}

		$this->db->query("UPDATE ".$p."realtime_device SET date_last_use = '".$this->db->idate($now)."', ip_last = '".$this->db->escape(substr(getUserRemoteIP(), 0, 64))."' WHERE rowid = ".$id);
		if (hash_equals((string) $d->validator_hash, $given) && $now - $rotated > self::ROTATE_SECONDS) {
			$this->newCookie = $this->rotate($id, (string) $d->validator_hash, $cookie['selector'], $now);
		}
		$this->deviceId = $id;

		return $u;
	}

	/**
	 * Replace the validator of a device, if nobody did it since it was read. Only one call replaces it: the parallel
	 * calls of a page read the same row (audit RLTM-001); the others keep the validator they have, accepted as the
	 * previous one during GRACE_SECONDS.
	 *
	 * @param int    $id       Device
	 * @param string $readHash Hash of the validator read with the row
	 * @param string $selector Selector of the device
	 * @param int    $now      Time
	 * @return string          New value of the cookie, '' when another call replaced it first
	 */
	protected function rotate($id, $readHash, $selector, $now)
	{
		global $conf;

		$validator = bin2hex(random_bytes(32));
		$res = $this->db->query("UPDATE ".$this->db->prefix()."realtime_device SET prev_validator_hash = validator_hash, validator_hash = '".hash('sha256', $validator)."', date_rotated = '".$this->db->idate($now)."'"
			." WHERE rowid = ".((int) $id)." AND validator_hash = '".$this->db->escape($readHash)."'");
		if (!$res || (int) $this->db->affected_rows($res) !== 1) {
			return '';
		}

		return ((int) $conf->entity).'.'.$selector.'.'.$validator;
	}

	/**
	 * Tell the user that a device was revoked because its cookie was used from two places: a notification of the system
	 * on their devices subscribed for the module (Web Push), in their language. Nothing when Web Push is not there.
	 *
	 * @param int    $userId User
	 * @param string $module Code of the module
	 * @param int    $id     Device revoked
	 * @return void
	 */
	protected function warnReuse($userId, $module, $id)
	{
		global $conf;

		if (!class_exists('DoliRealtimeWebPush') || !DoliRealtimeWebPush::available()) {
			return;
		}
		$row = $this->db->getRow("SELECT label FROM ".$this->db->prefix()."realtime_device WHERE rowid = ".((int) $id));
		$u = new User($this->db);
		if ($u->fetch($userId) <= 0) {
			return;
		}
		$lang = !empty($u->conf->MAIN_LANG_DEFAULT) && $u->conf->MAIN_LANG_DEFAULT !== 'auto' ? $u->conf->MAIN_LANG_DEFAULT : getDolGlobalString('MAIN_LANG_DEFAULT', 'en_US');
		$tl = new Translate('', $conf);
		$tl->setDefaultLang($lang === 'auto' ? 'en_US' : $lang);
		$tl->loadLangs(array('main', 'dolirealtime@dolirealtime'));
		$label = is_object($row) && (string) $row->label !== '' ? (string) $row->label : '?';
		$wp = new DoliRealtimeWebPush($this->db);
		$wp->send($module, array($userId), array(
			'title' => $tl->transnoentitiesnoconv('DoliRealtimeDeviceReuseTitle'),
			'body' => $tl->transnoentitiesnoconv('DoliRealtimeDeviceReuseBody', $label),
			'tag' => 'realtime-device-reuse',
		), array('ttl' => 86400, 'urgency' => 'high'));
	}

	/**
	 * @param string $why Reason (logged)
	 * @return null
	 */
	protected function refuse($why)
	{
		$this->error = $why;
		if (!in_array($why, array('no_cookie', 'off'), true)) {
			dol_syslog('DoliRealtimeDevice refused: '.$why.' from '.getUserRemoteIP(), LOG_NOTICE);
		}

		return null;
	}

	/**
	 * Send the cookie of the device (or remove it)
	 *
	 * @param string $module Code of the module
	 * @param string $value  Value ('' to remove)
	 * @param string $path   Folder of the module (URL path)
	 * @return void
	 */
	public static function sendCookie($module, $value, $path)
	{
		$host = isset($_SERVER['HTTP_HOST']) ? (string) $_SERVER['HTTP_HOST'] : '';
		$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || preg_match('/^(localhost|127\.0\.0\.1)(:\d+)?$/', $host);
		if (headers_sent()) {
			return;
		}
		setcookie(self::COOKIE.$module, $value, array(
			'expires' => $value === '' ? 1 : dol_now() + self::MAX_DAYS * 86400,
			'path' => $path,
			'secure' => (bool) $https,
			'httponly' => true,
			'samesite' => 'Strict',
		));
	}

	// ---------- Devices ----------

	/**
	 * Make a device (after an accepted pairing)
	 *
	 * @param int    $userId    User
	 * @param string $module    Code of the module
	 * @param string $label     Name of the device
	 * @param string $uaFamily  Family of its browser
	 * @param int    $pairingId Pairing
	 * @return string           Value of the cookie, '' on error
	 */
	protected function create($userId, $module, $label, $uaFamily, $pairingId)
	{
		global $conf;

		$p = $this->db->prefix();
		$now = dol_now();
		$selector = bin2hex(random_bytes(12));
		$validator = bin2hex(random_bytes(32));
		$sql = "INSERT INTO ".$p."realtime_device (entity, fk_user, module, selector, validator_hash, date_rotated, label, ua_family, pass_fingerprint, datec, date_last_use, date_expire_abs, ip_last, fk_pairing) VALUES ("
			.((int) $conf->entity).", ".((int) $userId).", '".$this->db->escape($module)."', '".$selector."', '".hash('sha256', $validator)."', '".$this->db->idate($now)."', '"
			.$this->db->escape(dol_trunc((string) $label, 120, 'right', 'UTF-8', 1))."', '".$this->db->escape((string) $uaFamily)."', '".$this->passFingerprint($userId)."', '"
			.$this->db->idate($now)."', '".$this->db->idate($now)."', '".$this->db->idate($now + self::MAX_DAYS * 86400)."', '".$this->db->escape(substr(getUserRemoteIP(), 0, 64))."', ".((int) $pairingId).")";
		if (!$this->db->query($sql)) {
			$this->error = 'sql';
			return '';
		}
		// Too many devices: the oldest ones go
		$rows = $this->db->getRows("SELECT rowid FROM ".$p."realtime_device WHERE fk_user = ".((int) $userId)." AND module = '".$this->db->escape($module)."' AND date_revoked IS NULL ORDER BY date_last_use DESC LIMIT 1000");
		foreach (array_slice(is_array($rows) ? $rows : array(), self::MAX_DEVICES) as $r) {
			$this->revoke((int) $r->rowid, 'limit');
		}

		return ((int) $conf->entity).'.'.$selector.'.'.$validator;
	}

	/**
	 * @param int    $id     Device
	 * @param string $reason Why (user, admin, expired, reuse, password, sessions, disabled, right, agent, limit, user)
	 * @return bool
	 */
	public function revoke($id, $reason)
	{
		return (bool) $this->db->query("UPDATE ".$this->db->prefix()."realtime_device SET date_revoked = '".$this->db->idate(dol_now())."', revoke_reason = '".$this->db->escape(substr((string) $reason, 0, 16))."' WHERE rowid = ".((int) $id)." AND date_revoked IS NULL");
	}

	/**
	 * @param int         $userId User
	 * @param string      $reason Why
	 * @param string|null $module Only this module (null: all)
	 * @return bool
	 */
	public function revokeAll($userId, $reason, $module = null)
	{
		return (bool) $this->db->query("UPDATE ".$this->db->prefix()."realtime_device SET date_revoked = '".$this->db->idate(dol_now())."', revoke_reason = '".$this->db->escape(substr((string) $reason, 0, 16))."'"
			." WHERE fk_user = ".((int) $userId).($module !== null ? " AND module = '".$this->db->escape($module)."'" : '')." AND date_revoked IS NULL");
	}

	/**
	 * The user removes one of his devices
	 *
	 * @param User   $user   User
	 * @param int    $id     Device
	 * @param string $module Code of the module
	 * @return bool          False when it is not his
	 */
	public function revokeOwn(User $user, $id, $module)
	{
		$row = $this->db->getRow("SELECT rowid FROM ".$this->db->prefix()."realtime_device WHERE rowid = ".((int) $id)." AND fk_user = ".((int) $user->id)." AND module = '".$this->db->escape($module)."' AND date_revoked IS NULL");

		return is_object($row) && $this->revoke((int) $row->rowid, 'user');
	}

	/**
	 * Devices still trusted of a user, or of the entity (administrator)
	 *
	 * @param int         $userId User (0: every user of the entity)
	 * @param string|null $module Only this module
	 * @return array<int,array<string,mixed>> id, user, module, label, created, last use, last IP
	 */
	public function listing($userId, $module = null)
	{
		global $conf;

		$rows = $this->db->getRows("SELECT rowid, fk_user, module, label, datec, date_last_use, ip_last FROM ".$this->db->prefix()."realtime_device"
			." WHERE entity = ".((int) $conf->entity)." AND date_revoked IS NULL".($userId ? " AND fk_user = ".((int) $userId) : '').($module !== null ? " AND module = '".$this->db->escape($module)."'" : '')
			." ORDER BY date_last_use DESC LIMIT 1000");
		$out = array();
		foreach (is_array($rows) ? $rows : array() as $r) {
			$out[] = array('id' => (int) $r->rowid, 'user' => (int) $r->fk_user, 'module' => (string) $r->module, 'label' => (string) $r->label, 'created' => (int) $this->db->jdate($r->datec), 'used' => (int) $this->db->jdate($r->date_last_use), 'ip' => (string) $r->ip_last);
		}

		return $out;
	}

	// ---------- Pairing ----------

	/**
	 * The computer of the user (session of Dolibarr) starts a pairing: token for the QR code
	 *
	 * @param User   $user   User (logged in, right of the module checked by the module)
	 * @param string $module Code of the module
	 * @param int    $now    Time (tests)
	 * @return array{id:int,token:string}|null
	 */
	public function pairStart(User $user, $module, $now = 0)
	{
		global $conf;

		$now = $now ?: dol_now();
		if (!self::enabled() || empty($user->id) || !empty($user->socid) || !preg_match('/^[a-z0-9_]{1,32}$/', (string) $module)) {
			$this->error = 'forbidden';
			return null;
		}
		$p = $this->db->prefix();
		// A new QR code ends the ones shown before
		$this->db->query("UPDATE ".$p."realtime_pairing SET state = 'expired' WHERE fk_user = ".((int) $user->id)." AND module = '".$this->db->escape($module)."' AND state IN ('pending', 'requested')");
		$token = bin2hex(random_bytes(32));
		$ok = $this->db->query("INSERT INTO ".$p."realtime_pairing (entity, fk_user, module, token_hash, state, datec, date_expire) VALUES ("
			.((int) $conf->entity).", ".((int) $user->id).", '".$this->db->escape($module)."', '".hash('sha256', $token)."', 'pending', '".$this->db->idate($now)."', '".$this->db->idate($now + self::PAIR_SECONDS)."')");
		if (!$ok) {
			$this->error = 'sql';
			return null;
		}

		return array('id' => (int) $this->db->last_insert_id($p.'realtime_pairing'), 'token' => $token);
	}

	/**
	 * State of a pairing of the user (their computer asks while the QR code is shown)
	 *
	 * @param User $user User
	 * @param int  $id   Pairing
	 * @param int  $now  Time (tests)
	 * @return array{state:string,label:string,choices?:int[]}|null Null when not theirs; choices: once a phone asked
	 */
	public function pairState(User $user, $id, $now = 0)
	{
		$now = $now ?: dol_now();
		$r = $this->db->getRow("SELECT state, label, claim_hash, date_expire FROM ".$this->db->prefix()."realtime_pairing WHERE rowid = ".((int) $id)." AND fk_user = ".((int) $user->id));
		if (!is_object($r)) {
			return null;
		}
		$state = (string) $r->state;
		if (in_array($state, array('pending', 'requested'), true) && (int) $this->db->jdate($r->date_expire) < $now) {
			$state = 'expired';
		}
		$out = array('state' => $state, 'label' => (string) $r->label);
		if ($state === 'requested' && (string) $r->claim_hash !== '') {
			$out['choices'] = self::choicesOf((string) $r->claim_hash);
		}

		return $out;
	}

	/**
	 * The user answers on their computer: accept with the number shown on the phone, or refuse. A wrong number refuses
	 * the phone (a new QR code is needed).
	 *
	 * @param User $user   User
	 * @param int  $id     Pairing
	 * @param bool $accept Accepted
	 * @param int  $now    Time (tests)
	 * @param int  $code   Number picked (needed to accept)
	 * @return bool        False when not theirs, not waiting for an answer, or a wrong number ($this->error = 'code')
	 */
	public function pairAnswer(User $user, $id, $accept, $now = 0, $code = 0)
	{
		$now = $now ?: dol_now();
		$this->error = '';
		$p = $this->db->prefix();
		$where = " WHERE rowid = ".((int) $id)." AND fk_user = ".((int) $user->id)." AND state = 'requested' AND date_expire >= '".$this->db->idate($now)."'";
		if ($accept) {
			$r = $this->db->getRow("SELECT claim_hash FROM ".$p."realtime_pairing".$where);
			if (!is_object($r) || (string) $r->claim_hash === '') {
				return false;
			}
			if ((int) $code !== self::codeOf((string) $r->claim_hash)) {
				$this->db->query("UPDATE ".$p."realtime_pairing SET state = 'refused'".$where);
				$this->error = 'code';
				dol_syslog(__METHOD__.' wrong number for pairing '.((int) $id).' of user '.((int) $user->id).': refused', LOG_NOTICE);
				return false;
			}
		}
		$res = $this->db->query("UPDATE ".$p."realtime_pairing SET state = '".($accept ? 'accepted' : 'refused')."'".$where);

		return $res && $this->db->affected_rows($res) > 0;
	}

	/**
	 * The phone (no session) asks with the token of the QR code: it gets a claim secret and the number to show
	 * ($this->code), the computer is asked
	 *
	 * @param string $module Code of the module
	 * @param string $token  Token of the QR code
	 * @param int    $now    Time (tests)
	 * @return string        Claim secret, '' when refused ($this->error)
	 */
	public function pairRequest($module, $token, $now = 0)
	{
		global $conf;

		$now = $now ?: dol_now();
		if (!self::enabled() || !preg_match('/^[0-9a-f]{64}$/', (string) $token)) {
			$this->error = 'invalid';
			return '';
		}
		$claim = bin2hex(random_bytes(32));
		$ua = isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
		// One phone only: the first one turns the pairing to « requested »
		$res = $this->db->query("UPDATE ".$this->db->prefix()."realtime_pairing SET state = 'requested', claim_hash = '".hash('sha256', $claim)."', label = '".$this->db->escape(self::labelOf($ua))."', ua_family = '".$this->db->escape(self::uaFamily($ua))."', ip_request = '".$this->db->escape(substr(getUserRemoteIP(), 0, 64))."', date_request = '".$this->db->idate($now)."'"
			." WHERE token_hash = '".hash('sha256', (string) $token)."' AND module = '".$this->db->escape($module)."' AND entity = ".((int) $conf->entity)." AND state = 'pending' AND date_expire >= '".$this->db->idate($now)."'");
		if (!$res || $this->db->affected_rows($res) < 1) {
			$this->error = 'invalid';
			dol_syslog(__METHOD__.' refused pairing request from '.getUserRemoteIP(), LOG_NOTICE);
			return '';
		}
		$this->code = self::codeOf(hash('sha256', $claim));

		return $claim;
	}

	/**
	 * The phone that asked comes back with its claim secret: its device once accepted
	 *
	 * @param string $module Code of the module
	 * @param string $token  Token of the QR code
	 * @param string $claim  Claim secret
	 * @param int    $now    Time (tests)
	 * @return string        Value of the cookie when accepted; '' otherwise ($this->error: waiting, refused, invalid)
	 */
	public function pairClaim($module, $token, $claim, $now = 0)
	{
		global $conf;

		$now = $now ?: dol_now();
		$this->error = '';
		if (!preg_match('/^[0-9a-f]{64}$/', (string) $token) || !preg_match('/^[0-9a-f]{64}$/', (string) $claim)) {
			$this->error = 'invalid';
			return '';
		}
		$p = $this->db->prefix();
		$r = $this->db->getRow("SELECT rowid, fk_user, state, claim_hash, label, ua_family, date_expire FROM ".$p."realtime_pairing WHERE token_hash = '".hash('sha256', (string) $token)."' AND module = '".$this->db->escape($module)."' AND entity = ".((int) $conf->entity));
		if (!is_object($r) || (string) $r->claim_hash === '' || !hash_equals((string) $r->claim_hash, hash('sha256', (string) $claim))) {
			$this->error = 'invalid';
			return '';
		}
		$ua = isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
		if (!self::sameFamily(self::uaFamily($ua), (string) $r->ua_family)) {
			$this->error = 'invalid';
			return '';
		}
		if ($r->state === 'requested') {
			$this->error = (int) $this->db->jdate($r->date_expire) + 60 < $now ? 'expired' : 'waiting';
			return '';
		}
		if ($r->state !== 'accepted') {
			$this->error = $r->state === 'refused' ? 'refused' : 'invalid';
			return '';
		}
		// Accepted, but claimed too late: the page of the phone was left (audit RLTM-005)
		if ((int) $this->db->jdate($r->date_expire) + 60 < $now) {
			$this->error = 'expired';
			return '';
		}
		// Used once: the state changes before the device is made
		$res = $this->db->query("UPDATE ".$p."realtime_pairing SET state = 'used' WHERE rowid = ".((int) $r->rowid)." AND state = 'accepted'");
		if (!$res || $this->db->affected_rows($res) < 1) {
			$this->error = 'invalid';
			return '';
		}

		return $this->create((int) $r->fk_user, $module, (string) $r->label, (string) $r->ua_family, (int) $r->rowid);
	}
}
