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
 * \file    test/phpunit/DoliRealtimeDeviceTest.php
 * \ingroup dolirealtime
 * \brief   Lot RT6b: trusted devices (the door, pairing, every refusal of the rules)
 */

use PHPUnit\Framework\TestCase;

// From the command line only, never from the web
if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

/**
 * Tests of the trusted devices: one test per rule of the analysis (RT3, section RT6)
 */
class DoliRealtimeDeviceTest extends TestCase
{
	/** @var DoliDB */
	protected $db;

	/** @var User[] */
	protected $u = array();

	/** @var string */
	protected $savedDays = '';

	const PHONE = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36';
	const OTHER = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';

	/**
	 * @return void
	 */
	protected function setUp(): void
	{
		global $db, $conf;

		$this->db = $db;
		$this->savedDays = getDolGlobalString('REALTIME_DEVICE_DAYS');
		unset($conf->global->REALTIME_DEVICE_DAYS);
		$this->cleanup();
		foreach (array('a', 'b') as $k) {
			$this->u[$k] = $this->makeUser($k);
		}
		$_SERVER['HTTP_USER_AGENT'] = self::PHONE;
	}

	/**
	 * @return void
	 */
	protected function tearDown(): void
	{
		global $conf;

		if ($this->savedDays !== '') {
			$conf->global->REALTIME_DEVICE_DAYS = $this->savedDays;
		}
		$this->cleanup();
	}

	/**
	 * @return void
	 */
	protected function cleanup()
	{
		$p = $this->db->prefix();
		$this->db->query("DELETE FROM ".$p."realtime_device WHERE fk_user IN (SELECT rowid FROM ".$p."user WHERE login LIKE 'rtdev%')");
		$this->db->query("DELETE FROM ".$p."realtime_pairing WHERE fk_user IN (SELECT rowid FROM ".$p."user WHERE login LIKE 'rtdev%')");
		$this->db->query("DELETE FROM ".$p."user_rights WHERE fk_user IN (SELECT rowid FROM ".$p."user WHERE login LIKE 'rtdev%')");
		$this->db->query("DELETE FROM ".$p."user WHERE login LIKE 'rtdev%'");
	}

	/**
	 * @param string $k Suffix
	 * @return User
	 */
	protected function makeUser($k)
	{
		global $user;

		$u = new User($this->db);
		$u->login = 'rtdev'.$k.getmypid();
		$u->lastname = 'Device '.$k;
		$u->entity = 1;
		$id = $u->create($user);
		$this->assertGreaterThan(0, $id, (string) $u->error);
		$u->setPassword($user, 'Pass-'.bin2hex(random_bytes(6)), 0, 1);
		$u = new User($this->db);
		$u->fetch($id);

		return $u;
	}

	/**
	 * @param string $value Value of a cookie
	 * @return array{entity:int,selector:string,validator:string}
	 */
	protected function cookie($value)
	{
		list($e, $s, $v) = explode('.', $value);

		return array('entity' => (int) $e, 'selector' => $s, 'validator' => $v);
	}

	/**
	 * A device of user a, paired the normal way
	 *
	 * @param int $now Time
	 * @return string  Value of its cookie
	 */
	protected function paired($now)
	{
		$d = new DoliRealtimeDevice($this->db);
		$start = $d->pairStart($this->u['a'], 'rttest', $now);
		$claim = $d->pairRequest('rttest', $start['token'], $now + 5);
		$this->assertTrue($d->pairAnswer($this->u['a'], $start['id'], true, $now + 10, $d->code));
		$value = $d->pairClaim('rttest', $start['token'], $claim, $now + 12);
		$this->assertMatchesRegularExpression('/^\d+\.[0-9a-f]{24}\.[0-9a-f]{64}$/', $value);

		return $value;
	}

	/**
	 * @return callable Right of the module of the tests: user a and b have it unless the test takes it
	 */
	protected function right()
	{
		return function ($u) {
			return empty($GLOBALS['rtdev_no_right']);
		};
	}

	/**
	 * @return void
	 */
	public function testPairingOneUseAcceptedOnTheComputer()
	{
		$now = dol_now();
		$d = new DoliRealtimeDevice($this->db);
		$start = $d->pairStart($this->u['a'], 'rttest', $now);
		$this->assertSame(64, strlen($start['token']));
		// Only the hash of the token is stored
		$this->assertSame(0, (int) $this->db->getRow("SELECT COUNT(rowid) AS n FROM ".$this->db->prefix()."realtime_pairing WHERE token_hash = '".$start['token']."'")->n);
		$claim = $d->pairRequest('rttest', $start['token'], $now + 5);
		$this->assertSame(64, strlen($claim));
		$code = $d->code;
		$this->assertSame(DoliRealtimeDevice::codeOf(hash('sha256', $claim)), $code);
		$this->assertGreaterThanOrEqual(10, $code);
		$this->assertLessThanOrEqual(99, $code);
		// A second phone with the same QR code: refused (the first one asked)
		$this->assertSame('', $d->pairRequest('rttest', $start['token'], $now + 6));
		// The computer sees who asks; nothing given before its answer
		$st = $d->pairState($this->u['a'], $start['id'], $now + 7);
		$this->assertSame('requested', $st['state']);
		$this->assertSame('Chrome Android', $st['label']);
		// 3 different numbers, the one of the phone among them, always the same
		$this->assertCount(3, array_unique($st['choices']));
		$this->assertContains($code, $st['choices']);
		$this->assertSame($st['choices'], $d->pairState($this->u['a'], $start['id'], $now + 8)['choices']);
		$this->assertNull($d->pairState($this->u['b'], $start['id'], $now + 7));
		$this->assertSame('', $d->pairClaim('rttest', $start['token'], $claim, $now + 8));
		$this->assertSame('waiting', $d->error);
		// Another user cannot answer for him
		$this->assertFalse($d->pairAnswer($this->u['b'], $start['id'], true, $now + 9, $code));
		$this->assertTrue($d->pairAnswer($this->u['a'], $start['id'], true, $now + 10, $code));
		// Wrong claim secret, another kind of browser: nothing
		$this->assertSame('', $d->pairClaim('rttest', $start['token'], str_repeat('0', 64), $now + 11));
		$_SERVER['HTTP_USER_AGENT'] = self::OTHER;
		$this->assertSame('', $d->pairClaim('rttest', $start['token'], $claim, $now + 11));
		$_SERVER['HTTP_USER_AGENT'] = self::PHONE;
		$value = $d->pairClaim('rttest', $start['token'], $claim, $now + 12);
		$this->assertNotSame('', $value);
		// Used once
		$this->assertSame('', $d->pairClaim('rttest', $start['token'], $claim, $now + 13));
		$this->assertSame('', $d->pairRequest('rttest', $start['token'], $now + 13));

		// Refused on the computer, expired, another module: no device
		$s2 = $d->pairStart($this->u['a'], 'rttest', $now);
		$c2 = $d->pairRequest('rttest', $s2['token'], $now + 5);
		$this->assertTrue($d->pairAnswer($this->u['a'], $s2['id'], false, $now + 6));
		$this->assertSame('', $d->pairClaim('rttest', $s2['token'], $c2, $now + 7));
		$this->assertSame('refused', $d->error);
		$s3 = $d->pairStart($this->u['a'], 'rttest', $now);
		$this->assertSame('', $d->pairRequest('rttest', $s3['token'], $now + DoliRealtimeDevice::PAIR_SECONDS + 1));
		$s4 = $d->pairStart($this->u['a'], 'rttest', $now);
		$this->assertSame('', $d->pairRequest('rttestother', $s4['token'], $now + 5));
		// A wrong number refuses the phone: a new QR code is needed
		$s6 = $d->pairStart($this->u['a'], 'rttest', $now);
		$c6 = $d->pairRequest('rttest', $s6['token'], $now + 5);
		$wrong = $d->code === 99 ? 10 : $d->code + 1;
		$this->assertFalse($d->pairAnswer($this->u['a'], $s6['id'], true, $now + 6, $wrong));
		$this->assertSame('code', $d->error);
		$this->assertFalse($d->pairAnswer($this->u['a'], $s6['id'], true, $now + 7, DoliRealtimeDevice::codeOf(hash('sha256', $c6))));
		$this->assertSame('', $d->pairClaim('rttest', $s6['token'], $c6, $now + 8));
		$this->assertSame('refused', $d->error);
		// Accepted but claimed too late: nothing (audit RLTM-005)
		$s7 = $d->pairStart($this->u['a'], 'rttest', $now);
		$c7 = $d->pairRequest('rttest', $s7['token'], $now + 5);
		$this->assertTrue($d->pairAnswer($this->u['a'], $s7['id'], true, $now + 6, $d->code));
		$this->assertSame('', $d->pairClaim('rttest', $s7['token'], $c7, $now + DoliRealtimeDevice::PAIR_SECONDS + 61));
		$this->assertSame('expired', $d->error);
		// A new QR code ends the one shown before
		$s5 = $d->pairStart($this->u['a'], 'rttest', $now);
		$d->pairStart($this->u['a'], 'rttest', $now + 1);
		$this->assertSame('expired', $d->pairState($this->u['a'], $s5['id'], $now + 2)['state']);
	}

	/**
	 * @return void
	 */
	public function testLoginAndRotation()
	{
		$now = dol_now();
		$value = $this->paired($now);
		$d = new DoliRealtimeDevice($this->db);
		$u = $d->login('rttest', $this->right(), $now + 20, $this->cookie($value));
		$this->assertInstanceOf(User::class, $u);
		$this->assertSame((int) $this->u['a']->id, (int) $u->id);
		$this->assertSame('', $d->newCookie);
		// Another module, another entity: refused
		$this->assertNull($d->login('rttestother', $this->right(), $now + 20, $this->cookie($value)));
		$this->assertNull($d->login('rttest', $this->right(), $now + 20, array('entity' => 99) + $this->cookie($value)));
		$this->assertSame('entity', $d->error);
		$this->assertNull($d->login('rttest', $this->right(), $now + 20, array('validator' => str_repeat('a', 64)) + $this->cookie($value)));
		$this->assertSame('validator', $d->error);

		// Replaced after ROTATE_SECONDS; the old one still accepted a moment (calls on their way), then it is a theft
		$t = $now + DoliRealtimeDevice::ROTATE_SECONDS + 30;
		$this->assertNotNull($d->login('rttest', $this->right(), $t, $this->cookie($value)));
		$new = $d->newCookie;
		$this->assertNotSame('', $new);
		$this->assertNotNull($d->login('rttest', $this->right(), $t + 10, $this->cookie($value)));
		$this->assertNotNull($d->login('rttest', $this->right(), $t + 20, $this->cookie($new)));
		$second = $this->paired($now);
		$this->assertNull($d->login('rttest', $this->right(), $t + DoliRealtimeDevice::GRACE_SECONDS + 5, $this->cookie($value)));
		$this->assertSame('reuse', $d->error);
		// This device is revoked (the new cookie too), the other devices of the user stay (audit RLTM-004)
		$this->assertNull($d->login('rttest', $this->right(), $t + DoliRealtimeDevice::GRACE_SECONDS + 6, $this->cookie($new)));
		$this->assertSame('revoked', $d->error);
		$this->assertSame('reuse', (string) $this->db->getRow("SELECT revoke_reason FROM ".$this->db->prefix()."realtime_device WHERE selector = '".$this->cookie($value)['selector']."'")->revoke_reason);
		$this->assertNotNull($d->login('rttest', $this->right(), $t + DoliRealtimeDevice::GRACE_SECONDS + 6, $this->cookie($second)));
	}

	/**
	 * iPhone: Safari, the application of the home screen and the other browsers are one family (audit RLTM-009)
	 *
	 * @return void
	 */
	public function testUserAgentFamilies()
	{
		$safari = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1';
		$standalone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148';
		$chromeIos = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/131.0 Mobile/15E148 Safari/604.1';
		$ipadDesk = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15';
		$ipadApp = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko)';
		$chromeMac = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';
		$this->assertSame('webkit/ios', DoliRealtimeDevice::uaFamily($safari));
		$this->assertSame('webkit/ios', DoliRealtimeDevice::uaFamily($standalone));
		$this->assertSame('webkit/ios', DoliRealtimeDevice::uaFamily($chromeIos));
		$this->assertSame('webkit/macos', DoliRealtimeDevice::uaFamily($ipadDesk));
		$this->assertSame('webkit/macos', DoliRealtimeDevice::uaFamily($ipadApp));
		$this->assertSame('chrome/macos', DoliRealtimeDevice::uaFamily($chromeMac));
		$this->assertSame('chrome/android', DoliRealtimeDevice::uaFamily(self::PHONE));
		// Families stored before 1.3.5 still match; other systems never
		$this->assertTrue(DoliRealtimeDevice::sameFamily('safari/ios', DoliRealtimeDevice::uaFamily($standalone)));
		$this->assertTrue(DoliRealtimeDevice::sameFamily('other/macos', DoliRealtimeDevice::uaFamily($ipadDesk)));
		$this->assertFalse(DoliRealtimeDevice::sameFamily('chrome/android', DoliRealtimeDevice::uaFamily($standalone)));
		$this->assertFalse(DoliRealtimeDevice::sameFamily('chrome/macos', DoliRealtimeDevice::uaFamily($ipadApp)));
		// Names shown to the user keep the browser
		$this->assertSame('Safari iPhone / iPad', DoliRealtimeDevice::labelOf($safari));
		$this->assertSame('iPhone / iPad', DoliRealtimeDevice::labelOf($standalone));
		$this->assertSame('Chrome iPhone / iPad', DoliRealtimeDevice::labelOf($chromeIos));

		// Paired in Safari, opened by the application of the home screen: accepted
		$now = dol_now();
		$_SERVER['HTTP_USER_AGENT'] = $safari;
		$d = new DoliRealtimeDevice($this->db);
		$start = $d->pairStart($this->u['a'], 'rttest', $now);
		$claim = $d->pairRequest('rttest', $start['token'], $now + 5);
		$this->assertTrue($d->pairAnswer($this->u['a'], $start['id'], true, $now + 6, $d->code));
		$value = $d->pairClaim('rttest', $start['token'], $claim, $now + 7);
		$this->assertNotSame('', $value);
		$_SERVER['HTTP_USER_AGENT'] = $standalone;
		$this->assertNotNull($d->login('rttest', $this->right(), $now + 20, $this->cookie($value)));
		// A device stored before 1.3.5 as « safari/ios »: still accepted by its application
		$this->db->query("UPDATE ".$this->db->prefix()."realtime_device SET ua_family = 'safari/ios' WHERE selector = '".$this->cookie($value)['selector']."'");
		$this->assertNotNull($d->login('rttest', $this->right(), $now + 21, $this->cookie($value)));
		// The same cookie on an Android phone: refused
		$_SERVER['HTTP_USER_AGENT'] = self::PHONE;
		$this->assertNull($d->login('rttest', $this->right(), $now + 22, $this->cookie($value)));
		$this->assertSame('agent', $d->error);
	}

	/**
	 * The brick turned off turns its devices off (audit RLTM-003)
	 *
	 * @return void
	 */
	public function testModuleOffNoDevice()
	{
		global $conf;

		$now = dol_now();
		$value = $this->paired($now);
		$saved = $conf->modules;
		unset($conf->modules['dolirealtime'], $conf->modules['realtime']);
		$d = new DoliRealtimeDevice($this->db);
		$this->assertFalse(DoliRealtimeDevice::enabled());
		$this->assertNull($d->login('rttest', $this->right(), $now + 20, $this->cookie($value)));
		$this->assertSame('off', $d->error);
		$conf->modules = $saved;
		$this->assertNotNull($d->login('rttest', $this->right(), $now + 21, $this->cookie($value)));
	}

	/**
	 * Parallel calls of a page read the same row: only one replaces the validator (audit RLTM-001)
	 *
	 * @return void
	 */
	public function testOneRotationForParallelCalls()
	{
		$now = dol_now();
		$value = $this->paired($now);
		$c = $this->cookie($value);
		$d = new class ($this->db) extends DoliRealtimeDevice {
			/**
			 * @param int    $id       Device
			 * @param string $readHash Hash read
			 * @param string $selector Selector
			 * @param int    $now      Time
			 * @return string
			 */
			public function rotateNow($id, $readHash, $selector, $now)
			{
				return $this->rotate($id, $readHash, $selector, $now);
			}
		};
		$row = $this->db->getRow("SELECT rowid, validator_hash FROM ".$this->db->prefix()."realtime_device WHERE selector = '".$c['selector']."'");
		$t = $now + DoliRealtimeDevice::ROTATE_SECONDS + 30;
		$first = $d->rotateNow((int) $row->rowid, (string) $row->validator_hash, $c['selector'], $t);
		$this->assertNotSame('', $first);
		// The second call read the same row: it replaces nothing, its validator stays good (previous one)
		$this->assertSame('', $d->rotateNow((int) $row->rowid, (string) $row->validator_hash, $c['selector'], $t));
		$this->assertNotNull($d->login('rttest', $this->right(), $t + 5, $c));
		$this->assertNotNull($d->login('rttest', $this->right(), $t + 6, $this->cookie($first)));
	}

	/**
	 * @return void
	 */
	public function testRefusalsOfTheAccount()
	{
		global $conf, $user;

		$now = dol_now();
		$d = new DoliRealtimeDevice($this->db);
		// Right of the module removed: refused and revoked
		$v = $this->paired($now);
		$GLOBALS['rtdev_no_right'] = 1;
		$this->assertNull($d->login('rttest', $this->right(), $now + 20, $this->cookie($v)));
		$this->assertSame('right', $d->error);
		unset($GLOBALS['rtdev_no_right']);
		$this->assertNull($d->login('rttest', $this->right(), $now + 21, $this->cookie($v)));
		$this->assertSame('revoked', $d->error);

		// Another kind of browser with the cookie
		$v = $this->paired($now);
		$_SERVER['HTTP_USER_AGENT'] = self::OTHER;
		$this->assertNull($d->login('rttest', $this->right(), $now + 20, $this->cookie($v)));
		$this->assertSame('agent', $d->error);
		$_SERVER['HTTP_USER_AGENT'] = self::PHONE;

		// Without use for longer than the duration, or past the absolute end
		$v = $this->paired($now);
		$this->assertNull($d->login('rttest', $this->right(), $now + (DoliRealtimeDevice::DEFAULT_DAYS + 1) * 86400, $this->cookie($v)));
		$this->assertSame('expired', $d->error);
		$v = $this->paired($now);
		$this->db->query("UPDATE ".$this->db->prefix()."realtime_device SET date_expire_abs = '".$this->db->idate($now + 10)."' WHERE selector = '".$this->cookie($v)['selector']."'");
		$this->assertNull($d->login('rttest', $this->right(), $now + 20, $this->cookie($v)));
		$this->assertSame('expired', $d->error);

		// Validity dates of the account
		$v = $this->paired($now);
		$this->db->query("UPDATE ".$this->db->prefix()."user SET dateendvalidity = '".$this->db->idate($now - 86400)."' WHERE rowid = ".((int) $this->u['a']->id));
		$this->assertNull($d->login('rttest', $this->right(), $now + 20, $this->cookie($v)));
		$this->assertSame('validity', $d->error);
		$this->db->query("UPDATE ".$this->db->prefix()."user SET dateendvalidity = NULL WHERE rowid = ".((int) $this->u['a']->id));

		// New password: every device of before falls
		$v = $this->paired($now - 60);
		$a = new User($this->db);
		$a->fetch($this->u['a']->id);
		$a->setPassword($user, 'Other-'.bin2hex(random_bytes(6)), 0, 1);
		$this->assertNull($d->login('rttest', $this->right(), dol_now() + 20, $this->cookie($v)));
		$this->assertContains($d->error, array('sessions', 'password'));

		// Account disabled
		$v = $this->paired(dol_now());
		$a->fetch($this->u['a']->id);
		$a->setstatus(0);
		$this->assertNull($d->login('rttest', $this->right(), dol_now() + 20, $this->cookie($v)));
		$this->assertSame('disabled', $d->error);
		$a->setstatus(1);

		// Devices off by the administrator: everything refused
		$v = $this->paired(dol_now());
		$conf->global->REALTIME_DEVICE_DAYS = 0;
		$this->assertNull($d->login('rttest', $this->right(), dol_now() + 20, $this->cookie($v)));
		$this->assertSame('off', $d->error);
		$this->assertNull($d->pairStart($this->u['a'], 'rttest'));
	}

	/**
	 * @return void
	 */
	public function testListingRevokeAndOrigin()
	{
		$now = dol_now();
		$d = new DoliRealtimeDevice($this->db);
		$this->paired($now);
		$list = $d->listing((int) $this->u['a']->id, 'rttest');
		$this->assertCount(1, $list);
		$this->assertSame('Chrome Android', $list[0]['label']);
		// Not his: refused; his: done
		$this->assertFalse($d->revokeOwn($this->u['b'], $list[0]['id'], 'rttest'));
		$this->assertTrue($d->revokeOwn($this->u['a'], $list[0]['id'], 'rttest'));
		$this->assertSame(array(), $d->listing((int) $this->u['a']->id, 'rttest'));

		$_SERVER['HTTP_HOST'] = 'erp.example.com';
		$_SERVER['HTTP_ORIGIN'] = 'https://erp.example.com';
		$this->assertTrue(DoliRealtimeDevice::sameOrigin());
		$_SERVER['HTTP_ORIGIN'] = 'https://evil.example.net';
		$this->assertFalse(DoliRealtimeDevice::sameOrigin());
		unset($_SERVER['HTTP_ORIGIN']);
		$_SERVER['HTTP_REFERER'] = 'https://erp.example.com/custom/x/app.php';
		$this->assertTrue(DoliRealtimeDevice::sameOrigin());
		unset($_SERVER['HTTP_REFERER']);
		$this->assertFalse(DoliRealtimeDevice::sameOrigin());

		// The cookie of a module, format only
		$_COOKIE['DOLRT_DEVICE_rttest'] = '1.'.str_repeat('a', 24).'.'.str_repeat('b', 64);
		$this->assertSame(1, DoliRealtimeDevice::readCookie('rttest')['entity']);
		$_COOKIE['DOLRT_DEVICE_rttest'] = "1.x' OR 1=1.".str_repeat('b', 64);
		$this->assertNull(DoliRealtimeDevice::readCookie('rttest'));
		unset($_COOKIE['DOLRT_DEVICE_rttest']);
	}
}
