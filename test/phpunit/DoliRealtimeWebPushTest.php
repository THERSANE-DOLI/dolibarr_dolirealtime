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
 * \file    test/phpunit/DoliRealtimeWebPushTest.php
 * \ingroup dolirealtime
 * \brief   Lot RT6a: Web Push (encryption of the RFC 8291, VAPID, subscriptions, answers of the push services)
 */

use PHPUnit\Framework\TestCase;

// From the command line only, never from the web
if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

/**
 * Sending without network: the answers of the push service are given by the test, the bodies kept
 */
class DoliRealtimeWebPushFake extends DoliRealtimeWebPush
{
	/** @var int[] Statuses to answer, in turn */
	public $statuses = array(201);

	/** @var array<int,array{url:string,body:string,headers:string[]}> */
	public $posted = array();

	/**
	 * @param string   $url     Endpoint
	 * @param string   $body    Body
	 * @param string[] $headers Headers
	 * @return int              Status given by the test
	 */
	protected function post($url, $body, array $headers)
	{
		$this->posted[] = array('url' => $url, 'body' => $body, 'headers' => $headers);

		return count($this->statuses) > 1 ? array_shift($this->statuses) : $this->statuses[0];
	}
}

/**
 * Tests of Web Push
 */
class DoliRealtimeWebPushTest extends TestCase
{
	/** @var DoliDB */
	protected $db;

	/** RFC 8291, appendix A */
	const RFC = array(
		'plain' => 'When I grow up, I want to be a watermelon',
		'as_private' => 'yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw',
		'ua_public' => 'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4',
		'ua_private' => 'q1dXpw3UpT5VOmu_cf_v6ih07Aems3njxI-JWgLcM94',
		'salt' => 'DGv6ra1nlYgDCS1FRnbzlw',
		'auth' => 'BTBZMqHH6r4Tts7J_aSIgg',
		'body' => 'DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN',
	);

	/**
	 * @return void
	 */
	protected function setUp(): void
	{
		global $db;

		$this->db = $db;
		$this->cleanup();
		(new DoliRealtimeWebPush($db))->ensureKeys();
	}

	/**
	 * @return void
	 */
	protected function tearDown(): void
	{
		$this->cleanup();
	}

	/**
	 * @return void
	 */
	protected function cleanup()
	{
		$this->db->query("DELETE FROM ".$this->db->prefix()."realtime_webpush_sub WHERE module LIKE 'rttest%'");
	}

	/**
	 * @return void
	 */
	public function testEncryptionOfTheRfc()
	{
		$W = 'DoliRealtimeWebPush';
		$body = $W::encrypt(self::RFC['plain'], $W::unb64u(self::RFC['ua_public']), $W::unb64u(self::RFC['auth']), $W::unb64u(self::RFC['salt']), $W::unb64u(self::RFC['as_private']));
		$this->assertSame(self::RFC['body'], $W::b64u($body));
		$this->assertSame(self::RFC['plain'], $W::decrypt($W::unb64u(self::RFC['body']), $W::unb64u(self::RFC['ua_private']), $W::unb64u(self::RFC['ua_public']), $W::unb64u(self::RFC['auth'])));
		// A new key and salt for every message
		$this->assertNotSame($W::encrypt('x', $W::unb64u(self::RFC['ua_public']), $W::unb64u(self::RFC['auth'])), $W::encrypt('x', $W::unb64u(self::RFC['ua_public']), $W::unb64u(self::RFC['auth'])));
		// Bad keys of a browser: nothing
		$this->assertSame('', $W::encrypt('x', 'short', $W::unb64u(self::RFC['auth'])));
	}

	/**
	 * @return void
	 */
	public function testKeysMadeOnceAndVapidSigned()
	{
		$wp = new DoliRealtimeWebPush($this->db);
		$public = DoliRealtimeWebPush::publicKey();
		$this->assertSame(65, strlen(DoliRealtimeWebPush::unb64u($public)));
		// Never made again (every subscription is bound to them)
		$this->assertSame(0, $wp->ensureKeys());
		$this->assertSame($public, DoliRealtimeWebPush::publicKey());
		$this->assertTrue(DoliRealtimeWebPush::available());

		$header = $wp->vapidHeader('https://fcm.googleapis.com/fcm/send/abc', 1800000000);
		$this->assertMatchesRegularExpression('/^vapid t=[\w-]+\.[\w-]+\.[\w-]+, k=[\w-]+$/', $header);
		preg_match('/t=([\w-]+)\.([\w-]+)\.([\w-]+), k=([\w-]+)/', $header, $m);
		$claims = json_decode(DoliRealtimeWebPush::unb64u($m[2]), true);
		$this->assertSame('https://fcm.googleapis.com', $claims['aud']);
		$this->assertSame(1800000000 + 12 * 3600, $claims['exp']);
		$this->assertSame($public, $m[4]);
		// The signature R || S, back to DER, checked with the public key
		$raw = DoliRealtimeWebPush::unb64u($m[3]);
		$this->assertSame(64, strlen($raw));
		$int = function ($b) {
			$b = ltrim($b, "\0");
			if (ord($b[0]) & 0x80) {
				$b = "\0".$b;
			}
			return "\x02".chr(strlen($b)).$b;
		};
		$seq = $int(substr($raw, 0, 32)).$int(substr($raw, 32));
		$der = "\x30".chr(strlen($seq)).$seq;
		$this->assertSame(1, openssl_verify($m[1].'.'.$m[2], $der, DoliRealtimeWebPush::publicPem(DoliRealtimeWebPush::unb64u($public)), OPENSSL_ALGO_SHA256));
	}

	/**
	 * @return void
	 */
	public function testSubscriptionsChecked()
	{
		global $user;

		$wp = new DoliRealtimeWebPush($this->db);
		$p256dh = self::RFC['ua_public'];
		$auth = self::RFC['auth'];
		// Only push services in HTTPS, never a local address
		foreach (array('http://push.example.com/x', 'https://localhost/x', 'https://127.0.0.1/x', 'https://192.168.1.10/x', 'https://intranet/x', 'javascript:alert(1)') as $bad) {
			$this->assertSame(-1, $wp->subscribe($user, 'rttest', $bad, $p256dh, $auth), $bad);
		}
		$this->assertSame(-1, $wp->subscribe($user, 'rttest', 'https://push.example.com/a', 'AAAA', $auth));
		$this->assertSame('bad_key', $wp->error);
		$this->assertSame(-1, $wp->subscribe($user, 'Bad Module', 'https://push.example.com/a', $p256dh, $auth));
		$id = $wp->subscribe($user, 'rttest', 'https://push.example.com/a', $p256dh, $auth, 'Chrome Linux', '{"content":"full"}');
		$this->assertGreaterThan(0, $id);
		// The same browser again: the same row
		$this->assertSame($id, $wp->subscribe($user, 'rttest', 'https://push.example.com/a', $p256dh, $auth, 'Chrome Linux'));
		$this->assertSame('rttest', $wp->subscriptionOf($user, 'https://push.example.com/a')->module);
		$this->assertTrue($wp->unsubscribe($user, 'https://push.example.com/a'));
		$this->assertNull($wp->subscriptionOf($user, 'https://push.example.com/a'));
	}

	/**
	 * @return void
	 */
	public function testSendEncryptedAndAnswersOfThePushServices()
	{
		global $user;

		// A browser of the test: its own key pair, to read what it receives
		$key = openssl_pkey_new(array('private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'));
		$d = openssl_pkey_get_details($key);
		$uaPrivate = str_pad($d['ec']['d'], 32, "\0", STR_PAD_LEFT);
		$uaPublic = DoliRealtimeWebPush::point($key);
		$auth = random_bytes(16);
		$wp = new DoliRealtimeWebPushFake($this->db);
		$a = $wp->subscribe($user, 'rttest', 'https://push.example.com/a', DoliRealtimeWebPush::b64u($uaPublic), DoliRealtimeWebPush::b64u($auth));
		$b = $wp->subscribe($user, 'rttest', 'https://push.example.com/b', DoliRealtimeWebPush::b64u($uaPublic), DoliRealtimeWebPush::b64u($auth));
		$this->assertGreaterThan(0, $a);

		$this->assertSame(2, $wp->send('rttest', array((int) $user->id), array('title' => 'Bob', 'body' => 'Héllo', 'count' => 3), array('topic' => 'talk-12', 'ttl' => 60)));
		$this->assertCount(2, $wp->posted);
		$sent = $wp->posted[0];
		$this->assertSame(array('title' => 'Bob', 'body' => 'Héllo', 'count' => 3), json_decode(DoliRealtimeWebPush::decrypt($sent['body'], $uaPrivate, $uaPublic, $auth), true));
		$this->assertContains('Content-Encoding: aes128gcm', $sent['headers']);
		$this->assertContains('TTL: 60', $sent['headers']);
		$this->assertContains('Topic: talk-12', $sent['headers']);
		// Another module, or other users: nothing
		$this->assertSame(0, $wp->send('rttestother', array((int) $user->id), array('title' => 'x')));
		$this->assertSame(0, $wp->send('rttest', array(999999999), array('title' => 'x')));
		// The settings of each device decide (filter)
		$wp->posted = array();
		$this->assertSame(1, $wp->send('rttest', array((int) $user->id), array('title' => 'x'), array('filter' => function ($s) {
			return substr($s->endpoint, -1) === 'b';
		})));
		// Gone (410): removed; failing: removed after 10 failures
		$wp->statuses = array(410, 500);
		$wp->send('rttest', array((int) $user->id), array('title' => 'x'));
		$this->assertNull($wp->subscriptionOf($user, 'https://push.example.com/a'));
		$this->assertNotNull($wp->subscriptionOf($user, 'https://push.example.com/b'));
		$wp->statuses = array(500);
		for ($i = 0; $i < DoliRealtimeWebPush::MAX_FAILS; $i++) {
			$wp->send('rttest', array((int) $user->id), array('title' => 'x'));
		}
		$this->assertNull($wp->subscriptionOf($user, 'https://push.example.com/b'));
		// Too long for a push service
		$this->assertSame(-1, $wp->send('rttest', array((int) $user->id), array('body' => str_repeat('x', 4000))));
		$this->assertGreaterThan(0, $b);
	}
}
