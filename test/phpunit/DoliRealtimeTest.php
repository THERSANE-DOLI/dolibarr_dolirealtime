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
 * \file    test/phpunit/DoliRealtimeTest.php
 * \ingroup dolirealtime
 * \brief   Tests of the journal, of the token, of the filter and of the PHP contract
 */

use PHPUnit\Framework\TestCase;

// From the command line only, never from the web
if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

/**
 * Module of the tests declaring shared topics by the hook realtimeTopics
 */
class DoliRealtimeTestTopics
{
	/** @var mixed[] */
	public $results = array();

	/** @var string */
	public $resprints = '';

	/**
	 * @param array<string,mixed> $parameters Parameters
	 * @param mixed               $object     Object
	 * @param string              $action     Action
	 * @return int
	 */
	public function realtimeTopics($parameters, &$object, &$action)
	{
		// A valid shared topic, an invalid one and the personal topic of another user (never accepted)
		$this->results = array('topics' => array('rttest/board/7', 'Bad Topic', 'user/99999'));

		return 0;
	}
}

/**
 * Tests of the module Real time
 */
class DoliRealtimeTest extends TestCase
{
	/** @var DoliDB */
	protected $db;

	/** @var array<string,string> Settings before the test */
	protected $saved = array();

	/**
	 * @return void
	 */
	protected function setUp(): void
	{
		global $db;

		$this->db = $db;
		foreach (array('REALTIME_MODE', 'REALTIME_INTERVAL', 'REALTIME_IDLE') as $k) {
			$this->saved[$k] = getDolGlobalString($k);
		}
		$this->cleanup();
	}

	/**
	 * @return void
	 */
	protected function tearDown(): void
	{
		foreach ($this->saved as $k => $v) {
			$this->setConst($k, $v);
		}
		$this->cleanup();
	}

	/**
	 * @return void
	 */
	protected function cleanup()
	{
		$this->db->query("DELETE FROM ".$this->db->prefix()."realtime_event WHERE module LIKE 'rttest%'");
	}

	/**
	 * @param string $name  Constant
	 * @param string $value Value ('' removes it)
	 * @return void
	 */
	protected function setConst($name, $value)
	{
		global $conf;

		if ($value === '') {
			dolibarr_del_const($this->db, $name, 0);
			unset($conf->global->$name);
		} else {
			dolibarr_set_const($this->db, $name, $value, 'chaine', 0, '', 0);
			$conf->global->$name = $value;
		}
	}

	/**
	 * @return void
	 */
	public function testDataNumbersAndCodesOnly()
	{
		$t = array('user/1');
		$this->assertSame('', DoliRealtimeEvent::invalid('rttest', $t, 'msg', array('conv' => 40, 'ids' => array(1, 2), 's' => 'in', 'edit' => true, 'none' => null)));
		// Free text, an address, a decimal, a nested list, an associative list, a too long list
		$this->assertSame('data', DoliRealtimeEvent::invalid('rttest', $t, 'msg', array('text' => 'Bonjour Paul')));
		$this->assertSame('data', DoliRealtimeEvent::invalid('rttest', $t, 'msg', array('mail' => 'paul@example.com')));
		$this->assertSame('data', DoliRealtimeEvent::invalid('rttest', $t, 'msg', array('price' => 12.5)));
		$this->assertSame('data', DoliRealtimeEvent::invalid('rttest', $t, 'msg', array('ids' => array(array(1)))));
		$this->assertSame('data', DoliRealtimeEvent::invalid('rttest', $t, 'msg', array('ids' => array('a' => 1))));
		$this->assertSame('data', DoliRealtimeEvent::invalid('rttest', $t, 'msg', array('ids' => range(1, 51))));
		$this->assertSame('data', DoliRealtimeEvent::invalid('rttest', $t, 'msg', array('Bad Key' => 1)));
		$this->assertSame('data', DoliRealtimeEvent::invalid('rttest', $t, 'msg', array(0 => 1)));
		// Module, type and topics checked too
		$this->assertSame('module', DoliRealtimeEvent::invalid('RT Test', $t, 'msg', array()));
		$this->assertSame('type', DoliRealtimeEvent::invalid('rttest', $t, 'new message', array()));
		$this->assertSame('topics', DoliRealtimeEvent::invalid('rttest', array(), 'msg', array()));
		$this->assertSame('topic', DoliRealtimeEvent::invalid('rttest', array('user/0'), 'msg', array()));
		$this->assertSame('topic', DoliRealtimeEvent::invalid('rttest', array('user/abc'), 'msg', array()));
		$this->assertSame('topic', DoliRealtimeEvent::invalid('rttest', array('rttest/board'), 'msg', array()));
		$this->assertSame('', DoliRealtimeEvent::invalid('rttest', array('rttest/board/7', 'user/3'), 'msg', array()));
	}

	/**
	 * @return void
	 */
	public function testPublishFollowsTheMode()
	{
		global $user;

		$this->setConst('REALTIME_MODE', 'standard');
		$this->assertFalse(realtimeIsActive());
		$this->assertSame(0, realtimePublish('rttest', array('user/1'), 'msg', array('conv' => 1), $user));
		// Refused even when nothing is written: the module learns it at once
		$this->assertSame(-1, realtimePublish('rttest', array('user/1'), 'msg', array('text' => 'Hello there'), $user));

		$this->setConst('REALTIME_MODE', 'fast');
		$this->assertTrue(realtimeIsActive());
		$this->assertSame(3, realtimePublish('rttest', array('user/1', 'user/2', 'user/3', 'user/2'), 'msg', array('conv' => 1), $user));
		$this->assertSame(-1, realtimePublish('rttest', array('user/1'), 'msg', array('text' => 'Hello there'), $user));
		$row = $this->db->getRow("SELECT COUNT(rowid) AS n FROM ".$this->db->prefix()."realtime_event WHERE module = 'rttest'");
		$this->assertSame(3, (int) $row->n);
	}

	/**
	 * @return void
	 */
	public function testEventRolledBackWithTheChange()
	{
		global $user;

		$this->setConst('REALTIME_MODE', 'fast');
		$this->db->begin();
		$this->assertSame(1, realtimePublish('rttest', array('user/1'), 'msg', array(), $user));
		$this->db->rollback();
		$row = $this->db->getRow("SELECT COUNT(rowid) AS n FROM ".$this->db->prefix()."realtime_event WHERE module = 'rttest'");
		$this->assertSame(0, (int) $row->n);
	}

	/**
	 * @return void
	 */
	public function testSinceGivesOnlyTheTopicsOfTheToken()
	{
		global $conf, $user;

		$this->setConst('REALTIME_MODE', 'fast');
		$start = DoliRealtimeEvent::cursor($this->db);
		$_SERVER['HTTP_X_REALTIME_ORIGIN'] = 'tab1';
		realtimePublish('rttest', array('user/1001'), 'msg', array('conv' => 5), $user);
		realtimePublish('rttest', array('user/1002'), 'msg', array('conv' => 6), $user);
		realtimePublish('rttest', array('rttest/board/7'), 'card', array('id' => 9), $user);
		unset($_SERVER['HTTP_X_REALTIME_ORIGIN']);
		// Same topic in another entity: never given
		$this->db->query("INSERT INTO ".$this->db->prefix()."realtime_event (entity, module, topic, type, fk_user_author, datec) VALUES (".((int) $conf->entity + 100).", 'rttest', 'user/1001', 'msg', 0, '".$this->db->idate(dol_now())."')");

		$out = DoliRealtimeEvent::since($this->db, $conf->entity, 1001, array('user/1001', 'rttest/board/7'), $start);
		$this->assertFalse($out['reset']);
		$this->assertCount(2, $out['events']);
		$this->assertSame(array('conv' => 5), $out['events'][0]['data']);
		$this->assertSame('card', $out['events'][1]['type']);
		// The number of the tab of another user is never given
		$this->assertSame('', $out['events'][0]['origin']);
		$this->assertSame(DoliRealtimeEvent::cursor($this->db), $out['last']);

		// The author gets the number of his own tab back (the tab leaves its own change out)
		$mine = DoliRealtimeEvent::since($this->db, $conf->entity, (int) $user->id, array('user/1002'), $start);
		$this->assertSame('tab1', $mine['events'][0]['origin']);

		// Nothing new after the cursor
		$again = DoliRealtimeEvent::since($this->db, $conf->entity, 1001, array('user/1001'), $out['last']);
		$this->assertCount(0, $again['events']);
		// Invalid topics in a token are ignored
		$bad = DoliRealtimeEvent::since($this->db, $conf->entity, 1001, array("user/1' OR '1'='1"), $start);
		$this->assertCount(0, $bad['events']);
	}

	/**
	 * @return void
	 */
	public function testResetWhenEventsWereLost()
	{
		global $conf, $user;

		$this->setConst('REALTIME_MODE', 'fast');
		realtimePublish('rttest', array('user/1001'), 'msg', array(), $user);
		$min = (int) $this->db->getRow("SELECT MIN(rowid) AS m FROM ".$this->db->prefix()."realtime_event")->m;
		if ($min > 2) {
			// A cursor before the first event kept: events purged since
			$out = DoliRealtimeEvent::since($this->db, $conf->entity, 1001, array('user/1001'), $min - 2);
			$this->assertTrue($out['reset']);
		}
		// Too many events for this user at once
		$start = DoliRealtimeEvent::cursor($this->db);
		$topics = array();
		for ($i = 0; $i <= DoliRealtimeEvent::MAX_READ; $i++) {
			realtimePublish('rttest', array('user/1001'), 'msg', array('n' => $i), $user);
		}
		$out = DoliRealtimeEvent::since($this->db, $conf->entity, 1001, array('user/1001'), $start);
		$this->assertTrue($out['reset']);
		$this->assertCount(0, $out['events']);
	}

	/**
	 * @return void
	 */
	public function testToken()
	{
		$key = DoliRealtimeEvent::key('instance-a');
		$now = 1000000;
		$signed = DoliRealtimeEvent::sign(12, 1, array('user/12', 'rttest/board/7'), $key, $now);
		$token = DoliRealtimeEvent::verify($signed['token'], $key, $now + 10);
		$this->assertSame(array('u' => 12, 'e' => 1, 't' => array('user/12', 'rttest/board/7'), 'x' => $now + DoliRealtimeEvent::TOKEN_LIFE), $token);
		// Expired
		$this->assertNull(DoliRealtimeEvent::verify($signed['token'], $key, $now + DoliRealtimeEvent::TOKEN_LIFE + 1));
		// Another instance (shared server: a token of one customer is worth nothing at another)
		$this->assertNull(DoliRealtimeEvent::verify($signed['token'], DoliRealtimeEvent::key('instance-b'), $now));
		// Changed body: another user, more topics, another entity
		list($body, $sig) = explode('.', $signed['token']);
		$forged = rtrim(strtr(base64_encode((string) json_encode(array('u' => 1, 'e' => 1, 't' => array('user/1'), 'x' => $now + 300))), '+/', '-_'), '=');
		$this->assertNull(DoliRealtimeEvent::verify($forged.'.'.$sig, $key, $now));
		$this->assertNull(DoliRealtimeEvent::verify($body, $key, $now));
		$this->assertNull(DoliRealtimeEvent::verify('', $key, $now));
		// No key: no token
		$this->assertNull(DoliRealtimeEvent::sign(12, 1, array('user/12'), '', $now));
	}

	/**
	 * @return void
	 */
	public function testStillValid()
	{
		global $conf, $user;

		$this->assertTrue(DoliRealtimeEvent::stillValid($this->db, $conf->entity, $user->id));
		$this->assertFalse(DoliRealtimeEvent::stillValid($this->db, $conf->entity, 999999));
		// The core module of the same service enabled: the tokens of this one stop
		dolibarr_set_const($this->db, 'MAIN_MODULE_REALTIME', '1', 'chaine', 0, '', 0);
		$this->assertFalse(DoliRealtimeEvent::stillValid($this->db, $conf->entity, $user->id));
		dolibarr_del_const($this->db, 'MAIN_MODULE_REALTIME', 0);
		$this->assertTrue(DoliRealtimeEvent::stillValid($this->db, $conf->entity, $user->id));
	}

	/**
	 * @return void
	 */
	public function testClientConfigAndTopics()
	{
		global $hookmanager, $user;

		$this->setConst('REALTIME_MODE', 'standard');
		$this->assertSame(array('mode' => 'standard'), realtimeClientConfig($user));

		$this->setConst('REALTIME_MODE', 'fast');
		$hookmanager->initHooks(array('realtime'));
		// Registered as a module hooked on the context 'realtime' (hooksSorted from Dolibarr 20, hooks before)
		$fake = new DoliRealtimeTestTopics();
		$hookmanager->hooks['realtime']['50:rttest'] = $fake;
		if (property_exists($hookmanager, 'hooksSorted')) {
			$hookmanager->hooksSorted['realtime']['50:rttest'] = $fake;
		}
		$cfg = realtimeClientConfig($user);
		unset($hookmanager->hooks['realtime']['50:rttest']);
		if (property_exists($hookmanager, 'hooksSorted')) {
			unset($hookmanager->hooksSorted['realtime']['50:rttest']);
		}
		$this->assertSame('fast', $cfg['mode']);
		$token = DoliRealtimeEvent::verify($cfg['token'], DoliRealtime::key(), dol_now());
		$this->assertNotNull($token);
		// His personal topic and the valid shared topic only
		$this->assertSame(array('user/'.$user->id, 'rttest/board/7'), $token['t']);
		$this->assertSame((int) $user->id, $token['u']);
		$this->assertGreaterThanOrEqual(3, $cfg['interval']);
	}

	/**
	 * @return void
	 */
	public function testActivationBlocker()
	{
		global $conf;

		require_once dirname(__DIR__, 2).'/core/modules/modDoliRealtime.class.php';
		$modules = $conf->modules;
		$this->assertSame('', modDoliRealtime::activationBlocker());
		// The core module of the same service: refused, and this one stops serving
		$conf->modules['realtime'] = 'realtime';
		$this->assertSame('DoliRealtimeCoreModuleActive', modDoliRealtime::activationBlocker());
		$this->assertFalse(DoliRealtime::serving());
		$conf->modules = $modules;
		// Before Dolibarr 24 without the JS context
		unset($conf->modules['backportdolcontext']);
		$this->assertSame((int) DOL_VERSION < 24 ? 'DoliRealtimeNeedsJsContext' : '', modDoliRealtime::activationBlocker());
		$conf->modules = $modules;
	}

	/**
	 * @return void
	 */
	public function testRhythmBounds()
	{
		$this->assertSame(array('interval' => 3, 'idle' => 3), DoliRealtime::rhythm(1, 1));
		$this->assertSame(array('interval' => 60, 'idle' => 300), DoliRealtime::rhythm(500, 5000));
		$this->assertSame(array('interval' => 10, 'idle' => 10), DoliRealtime::rhythm(10, 5));
		$this->assertSame(array('calls' => 10.0, 'cpu' => 2.0), DoliRealtime::estimate(50, 5));
	}

	/**
	 * @return void
	 */
	public function testPurge()
	{
		global $conf;

		$this->db->query("INSERT INTO ".$this->db->prefix()."realtime_event (entity, module, topic, type, fk_user_author, datec) VALUES (".((int) $conf->entity).", 'rttest', 'user/1', 'old', 0, '".$this->db->idate(dol_now() - 25 * 3600)."')");
		$this->db->query("INSERT INTO ".$this->db->prefix()."realtime_event (entity, module, topic, type, fk_user_author, datec) VALUES (".((int) $conf->entity).", 'rttest', 'user/1', 'new', 0, '".$this->db->idate(dol_now())."')");
		$journal = new DoliRealtimeEvent($this->db);
		$this->assertSame(0, $journal->cronPurge());
		$rows = $this->db->getRows("SELECT type FROM ".$this->db->prefix()."realtime_event WHERE module = 'rttest' LIMIT 10");
		$this->assertSame(array('new'), array_map(function ($r) {
			return $r->type;
		}, $rows));
	}

	/**
	 * Scripts of the browser, for the pages of Dolibarr and the application of Inbox (1.4.0): the tool only when the
	 * service listens, nothing without a user
	 *
	 * @return void
	 */
	public function testClientScripts()
	{
		global $user;

		require_once dirname(__DIR__, 2).'/class/actions_dolirealtime.class.php';
		$actions = new class ($this->db) extends ActionsDoliRealtime {
			/**
			 * @return string
			 */
			public function scripts()
			{
				return $this->clientScripts();
			}
		};
		$saved = $user;
		try {
			$user = new User($this->db);
			$this->assertSame('', $actions->scripts(), 'no user');

			$user->fetch(1);
			$this->setConst('REALTIME_MODE', 'standard');
			$this->assertStringNotContainsString('dolirealtime.js', $actions->scripts(), 'service off');

			$this->setConst('REALTIME_MODE', 'fast');
			$html = $actions->scripts();
			$this->assertStringContainsString('"realtime.mode":"fast"', $html);
			$this->assertStringContainsString('/dolirealtime/js/dolirealtime.js', $html);
		} finally {
			$user = $saved;
		}
	}
}
