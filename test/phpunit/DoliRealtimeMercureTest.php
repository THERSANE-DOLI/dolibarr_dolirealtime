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
 * \file    test/phpunit/DoliRealtimeMercureTest.php
 * \ingroup dolirealtime
 * \brief   Tests of the mode « Instant »: the queue, the Mercure driver, and two customers on one shared container
 *
 * The tests with a real hub run when the container of dev/mercure is started (dev/mercure/hub.sh start): they add
 * two customers of their own (rtt-<pid>-a/b on *.localhost), and remove them at the end. Otherwise they are skipped.
 * REALTIME_HUB_SH: the hub.sh whose tenants/ the container reads, when the tests run from a copy of the module.
 */

use PHPUnit\Framework\TestCase;

// From the command line only, never from the web
if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2).'/class/dolirealtimepush.class.php';
require_once dirname(__DIR__, 2).'/class/push/dolirealtimemercure.class.php';

/**
 * Driver of the tests: keeps what it is given
 */
class DoliRealtimeTestDriver implements DoliRealtimePushDriverInterface
{
	/** @var array<int,array{topics:string[],data:array<string,mixed>}> */
	public $published = array();

	/**
	 * @return string
	 */
	public function code()
	{
		return 'rttest';
	}

	/**
	 * @return string
	 */
	public function label()
	{
		return 'rttest';
	}

	/**
	 * @return array<string,array{type:string,label:string}>
	 */
	public function fields()
	{
		return array();
	}

	/**
	 * @param array<string,string> $values    Values
	 * @param string               $namespace Namespace
	 * @return void
	 */
	public function configure(array $values, $namespace)
	{
	}

	/**
	 * @return bool
	 */
	public function isConfigured()
	{
		return true;
	}

	/**
	 * @param array<int,array{topics:string[],data:array<string,mixed>}> $messages Messages
	 * @return bool
	 */
	public function publish(array $messages)
	{
		$this->published = array_merge($this->published, $messages);

		return true;
	}

	/**
	 * @param string[] $topics  Topics
	 * @param int      $userId  User
	 * @param int      $expires End
	 * @return array<string,mixed>
	 */
	public function subscriber(array $topics, $userId, $expires)
	{
		return array('topics' => $topics);
	}

	/**
	 * @return string
	 */
	public function jsFile()
	{
		return '/dolirealtime/js/push/dolirealtime-mercure.js';
	}

	/**
	 * @return array{ok:bool,message:string,ms:int}
	 */
	public function test()
	{
		return array('ok' => true, 'message' => '', 'ms' => 0);
	}

	/**
	 * @return string
	 */
	public function error()
	{
		return '';
	}
}

/**
 * Tests of the mode « Instant »
 */
class DoliRealtimeMercureTest extends TestCase
{
	/** Port of the container of dev/mercure */
	const PORT = 3001;

	/** @var DoliDB */
	protected $db;

	/** @var array<string,string> */
	protected $saved = array();

	/** @var array<string,array<string,string>> Customers added on the shared container: name => settings */
	protected static $customers = array();

	/**
	 * @return void
	 */
	protected function setUp(): void
	{
		global $db;

		$this->db = $db;
		$this->saved['REALTIME_MODE'] = getDolGlobalString('REALTIME_MODE');
		$this->db->query("DELETE FROM ".$this->db->prefix()."realtime_event WHERE module LIKE 'rttest%'");
	}

	/**
	 * @return void
	 */
	protected function tearDown(): void
	{
		global $conf;

		dolibarr_set_const($this->db, 'REALTIME_MODE', $this->saved['REALTIME_MODE'] ?: 'standard', 'chaine', 0, '', 0);
		$conf->global->REALTIME_MODE = $this->saved['REALTIME_MODE'] ?: 'standard';
		DoliRealtimePush::reset();
		$this->db->query("DELETE FROM ".$this->db->prefix()."realtime_event WHERE module LIKE 'rttest%'");
	}

	/**
	 * @return string Script of the container (REALTIME_HUB_SH: the one whose tenants/ the container reads)
	 */
	protected static function hubScript()
	{
		$sh = (string) getenv('REALTIME_HUB_SH');

		return $sh !== '' ? $sh : dirname(__DIR__, 2).'/dev/mercure/hub.sh';
	}

	/**
	 * @return void
	 */
	public static function tearDownAfterClass(): void
	{
		foreach (array_keys(self::$customers) as $name) {
			exec('sh '.escapeshellarg(self::hubScript()).' remove '.escapeshellarg($name).' 2>&1');
		}
		self::$customers = array();
	}

	/**
	 * @param string $mode Mode
	 * @return void
	 */
	protected function setMode($mode)
	{
		global $conf;

		dolibarr_set_const($this->db, 'REALTIME_MODE', $mode, 'chaine', 0, '', 0);
		$conf->global->REALTIME_MODE = $mode;
	}

	/**
	 * @return void
	 */
	public function testWriteQueuesOneMessagePerPublication()
	{
		global $user;

		$this->setMode('instant');
		$driver = new DoliRealtimeTestDriver();
		DoliRealtimePush::reset($driver);
		$this->assertSame(3, realtimePublish('rttest', array('user/1', 'user/2', 'rttest/board/7'), 'msg', array('conv' => 4), $user));
		$pending = DoliRealtimePush::pending();
		$this->assertCount(1, $pending);
		$this->assertSame(array('user/1', 'user/2', 'rttest/board/7'), $pending[0]['topics']);
		$this->assertSame('msg', $pending[0]['data']['type']);
		$this->assertSame(array('conv' => 4), $pending[0]['data']['data']);
		$this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $pending[0]['data']['pub']);
		// The rows of the journal share the key of the publication
		$rows = $this->db->getRows("SELECT DISTINCT pub FROM ".$this->db->prefix()."realtime_event WHERE module = 'rttest' LIMIT 10");
		$this->assertCount(1, $rows);
		$this->assertSame($pending[0]['data']['pub'], $rows[0]->pub);

		// Short-lived event: queued, never written
		realtimeSignal('rttest', array('user/2'), 'typing', array('conv' => 4));
		$pending = DoliRealtimePush::pending();
		$this->assertCount(2, $pending);
		$this->assertTrue($pending[1]['data']['signal']);
		$this->assertSame(0, $pending[1]['data']['id']);
		$n = $this->db->getRow("SELECT COUNT(rowid) AS n FROM ".$this->db->prefix()."realtime_event WHERE type = 'typing'");
		$this->assertSame(0, (int) $n->n);

		// End of the request: one delivery
		define('REALTIME_PUSH_NO_FINISH', 1);
		DoliRealtimePush::clearError();
		$this->assertTrue(DoliRealtimePush::flush());
		$this->assertCount(2, $driver->published);
		$this->assertCount(0, DoliRealtimePush::pending());
	}

	/**
	 * @return void
	 */
	public function testNothingQueuedOutOfInstant()
	{
		global $user;

		$this->setMode('fast');
		DoliRealtimePush::reset(new DoliRealtimeTestDriver());
		realtimePublish('rttest', array('user/1'), 'msg', array(), $user);
		realtimeSignal('rttest', array('user/1'), 'typing', array());
		$this->assertCount(0, DoliRealtimePush::pending());
	}

	/**
	 * @return void
	 */
	public function testLiveGivesAPublicationOnce()
	{
		global $conf, $user;

		$this->setMode('fast');
		$start = DoliRealtimeEvent::cursor($this->db);
		realtimePublish('rttest', array('user/1001', 'rttest/board/7'), 'msg', array('conv' => 1), $user);
		$out = DoliRealtimeEvent::since($this->db, $conf->entity, 1001, array('user/1001', 'rttest/board/7'), $start);
		$this->assertCount(1, $out['events']);
		$this->assertArrayNotHasKey('topic', $out['events'][0]);
		$this->assertNotSame('', $out['events'][0]['pub']);
	}

	/**
	 * @return void
	 */
	public function testDriverDeclaredByAHookNeedsItsMethods()
	{
		$this->assertNull(DoliRealtimePush::make('nothere'));
		$this->assertInstanceOf('DoliRealtimeMercure', DoliRealtimePush::make('mercure'));
	}

	/**
	 * @return void
	 */
	public function testMercureBodyAndToken()
	{
		$m = new DoliRealtimeMercure();
		$m->configure(array('hub_url' => 'https://rt.example.com/.well-known/mercure', 'issuer' => 'https://erp.example.com', 'publisher_key' => str_repeat('p', 40), 'subscriber_key' => str_repeat('s', 40)), 'abc123');
		$this->assertTrue($m->isConfigured());
		$this->assertSame('https://dolibarr.invalid/abc123/user/12', $m->topic('user/12'));
		$this->assertSame('https://dolibarr.invalid/abc123/rttest/board/7', $m->topic('rttest/board/7'));
		$this->assertSame('', $m->topic('user/12/../../other'));
		$this->assertSame('', $m->topic('https://dolibarr.invalid/other/user/1'));
		// One update to several topics: the parameter topic repeated
		$body = $m->publishBody(array($m->topic('user/1'), $m->topic('user/2')), array('type' => 'msg'));
		$this->assertSame(2, substr_count($body, 'topic='));
		$this->assertStringContainsString('private=on', $body);
		// The token of a user lists his topics exactly, for the address of the browsers
		$sub = $m->subscriber(array('user/12', 'rttest/board/7', 'bad topic'), 12, dol_now() + 300);
		$this->assertNotNull($sub);
		$claims = json_decode((string) base64_decode(strtr(explode('.', $sub['token'])[1], '-_', '+/')), true);
		$this->assertSame('https://erp.example.com', $claims['iss']);
		$this->assertSame('https://rt.example.com/.well-known/mercure', $claims['aud']);
		$this->assertSame(array('subscribe'), $claims['authorization_details'][0]['actions']);
		$this->assertSame(array(array('match' => 'https://dolibarr.invalid/abc123/user/12'), array('match' => 'https://dolibarr.invalid/abc123/rttest/board/7')), $claims['authorization_details'][0]['topics']);
		// An address of the browsers in http is refused, except on the computer itself
		$m->configure(array('hub_url' => 'http://rt.example.com/.well-known/mercure', 'issuer' => 'x', 'publisher_key' => 'p', 'subscriber_key' => 's'), 'abc');
		$this->assertFalse($m->isConfigured());
		$this->assertSame('', DoliRealtimePush::cleanUrl('https://user:pass@rt.example.com/'));
		$this->assertSame('http://alpha.localhost:3001/.well-known/mercure', DoliRealtimePush::cleanUrl('http://alpha.localhost:3001/.well-known/mercure', true));
	}

	// ---------- With the shared container of dev/mercure ----------

	/**
	 * A customer of the shared container, added for the tests
	 *
	 * @param string $suffix a or b
	 * @return array<string,string> Settings of the driver
	 */
	protected function customer($suffix)
	{
		$name = 'rtt-'.getmypid().'-'.$suffix;
		if (!isset(self::$customers[$name])) {
			$ch = curl_init('http://127.0.0.1:'.self::PORT.'/');
			curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2));
			curl_exec($ch);
			$up = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE) > 0;
			curl_close($ch);
			if (!$up) {
				$this->markTestSkipped('Container of dev/mercure not started (dev/mercure/hub.sh start)');
			}
			$host = $name.'.localhost';
			$out = array();
			exec('sh '.escapeshellarg(self::hubScript()).' add '.escapeshellarg($name).' '.escapeshellarg($host).' http://localhost 2>&1', $out, $code);
			$text = implode("\n", $out);
			if ($code !== 0 || !preg_match('/publishers:\s+(\S+)/', $text, $p) || !preg_match('/subscribers:\s+(\S+)/', $text, $s)) {
				$this->fail('hub.sh add failed: '.$text);
			}
			self::$customers[$name] = array('hub_url' => 'http://'.$host.':'.self::PORT.'/.well-known/mercure', 'publish_url' => '', 'issuer' => 'http://localhost', 'publisher_key' => $p[1], 'subscriber_key' => $s[1]);
			// The hub takes the new site at once, the first request may come a little before
			usleep(300000);
		}

		return self::$customers[$name];
	}

	/**
	 * Subscribe with a token, publish meanwhile, give back what came
	 *
	 * @param string   $url     Address of the hub with ?match=
	 * @param string   $token   Token of the subscriber
	 * @param callable $publish Called once subscribed: returns the code of the publication
	 * @return array{code:int,published:int,body:string}
	 */
	protected function listen($url, $token, callable $publish)
	{
		$received = '';
		$sub = curl_init($url);
		curl_setopt_array($sub, array(
			CURLOPT_HTTPHEADER => array('Authorization: Bearer '.$token, 'Accept: text/event-stream'),
			CURLOPT_TIMEOUT => 3,
			CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$received) {
				$received .= $chunk;
				return strpos($received, 'data:') !== false ? -1 : strlen($chunk);
			},
		));
		$mh = curl_multi_init();
		curl_multi_add_handle($mh, $sub);
		$published = 0;
		$start = microtime(true);
		do {
			curl_multi_exec($mh, $running);
			if (!$published && (int) curl_getinfo($sub, CURLINFO_RESPONSE_CODE) === 200) {
				usleep(150000);
				$published = (int) $publish();
			}
			if ($running) {
				curl_multi_select($mh, 0.1);
			}
		} while ($running && microtime(true) - $start < 3);
		$code = (int) curl_getinfo($sub, CURLINFO_RESPONSE_CODE);
		curl_multi_remove_handle($mh, $sub);
		curl_close($sub);
		curl_multi_close($mh);

		return array('code' => $code, 'published' => $published, 'body' => $received);
	}

	/**
	 * @return void
	 */
	public function testSharedContainerOwnHubWorks()
	{
		$m = new DoliRealtimeMercure();
		$m->configure($this->customer('a'), 'nsa');
		$res = $m->test();
		$this->assertTrue($res['ok'], $res['message']);
	}

	/**
	 * Planned in the analysis (§4.8): on one container, the token of a customer is refused by the hub of another one
	 *
	 * @return void
	 */
	public function testSharedContainerTokenOfAnotherCustomerRefused()
	{
		$a = $this->customer('a');
		$b = $this->customer('b');

		// Subscription: a token signed with the keys of A, sent to the hub of B (even with its address as audience)
		$mA = new DoliRealtimeMercure();
		$mA->configure($a, 'shared');
		$topic = $mA->topic('user/1');
		$tokenA = $mA->token($a['subscriber_key'], 'subscribe', array(array('match' => $topic)), dol_now() + 60, 'user:1', array($b['hub_url']));
		$ch = curl_init($b['hub_url'].'?match='.rawurlencode($topic));
		curl_setopt_array($ch, array(CURLOPT_HTTPHEADER => array('Authorization: Bearer '.$tokenA), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3));
		curl_exec($ch);
		$this->assertSame(401, (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'subscription with the key of A on the hub of B');
		curl_close($ch);

		// Publication: the key of the publishers of A, to the hub of B
		$pubA = $mA->token($a['publisher_key'], 'publish', array(array('match' => $topic)), dol_now() + 60, 'dolibarr', array($b['hub_url']));
		$ch = curl_init($b['hub_url']);
		curl_setopt_array($ch, array(CURLOPT_POST => true, CURLOPT_POSTFIELDS => $mA->publishBody(array($topic), array('type' => 'x')), CURLOPT_HTTPHEADER => array('Authorization: Bearer '.$pubA), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3));
		curl_exec($ch);
		$this->assertContains((int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), array(401, 403), 'publication with the key of A on the hub of B');
		curl_close($ch);

		// The driver of B configured with the keys of A: its test fails
		$mix = $b;
		$mix['subscriber_key'] = $a['subscriber_key'];
		$mix['publisher_key'] = $a['publisher_key'];
		$mB = new DoliRealtimeMercure();
		$mB->configure($mix, 'shared');
		$this->assertFalse($mB->test()['ok']);

		// Same namespace on both hubs, B publishes on the very topic A listens to: A receives nothing (other hub)
		$mB->configure($b, 'shared');
		$sub = $mA->subscriber(array('user/1'), 1, dol_now() + 60);
		$got = $this->listen($a['hub_url'].'?match='.rawurlencode($topic), $sub['token'], function () use ($mB) {
			return $mB->publish(array(array('topics' => array('user/1'), 'data' => array('type' => 'from_b')))) ? 200 : 0;
		});
		$this->assertSame(200, $got['code']);
		$this->assertSame(200, $got['published']);
		$this->assertStringNotContainsString('from_b', $got['body']);
	}

	/**
	 * @return void
	 */
	public function testOneUpdateReachesEachTopicOnlyItsSubscribers()
	{
		$a = $this->customer('a');
		$m = new DoliRealtimeMercure();
		$m->configure($a, 'fan');
		// User 2 is one of the topics of the update: he receives it
		$sub2 = $m->subscriber(array('user/2'), 2, dol_now() + 60);
		$got = $this->listen($a['hub_url'].'?match='.rawurlencode($m->topic('user/2')), $sub2['token'], function () use ($m) {
			return $m->publish(array(array('topics' => array('user/1', 'user/2'), 'data' => array('type' => 'msg', 'pub' => 'k1')))) ? 200 : 0;
		});
		$this->assertStringContainsString('"pub":"k1"', $got['body']);
		// User 3 asks for all the topics of the instance with his own token: nothing that is not his
		$sub3 = $m->subscriber(array('user/3'), 3, dol_now() + 60);
		$got = $this->listen($sub3['url'], $sub3['token'], function () use ($m) {
			return $m->publish(array(array('topics' => array('user/1', 'user/2'), 'data' => array('type' => 'msg', 'pub' => 'k2')))) ? 200 : 0;
		});
		$this->assertSame(200, $got['published']);
		$this->assertStringNotContainsString('k2', $got['body']);
	}
}
