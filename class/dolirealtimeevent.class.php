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
 * \file    class/dolirealtimeevent.class.php
 * \ingroup dolirealtime
 * \brief   Journal of the real time service and token of the light call
 */

/**
 * Journal realtime_event: who must be told what, by numbers only.
 *
 * Rules:
 * - an event goes to topics: the personal topic of a user (user/<id>) or a shared topic declared by a module
 *   (<module>/<name>/<id>, hook realtimeTopics). One row per topic.
 * - data holds integers and short codes only ([a-z0-9_]{1,32}): never a text, a name, a label, an address. The
 *   browser reads the content again through the calls of the module, which check the rights. Anything else is
 *   refused here, not left to the discipline of each module.
 * - each user reads only the topics of his token, signed by the server: the filter is never in the browser.
 * - written only when the mode is not « Standard », kept 24 h (cronPurge).
 *
 * The light call (live.php) does not start Dolibarr: it checks the token with the key of the instance and reads the
 * journal by since(). The static methods it uses need the database handler only.
 */
class DoliRealtimeEvent
{
	/** Events given back by one call at most; beyond, the browser is told to read everything again (reset) */
	const MAX_READ = 200;

	/** Events of the journal one call may go through at most; beyond, reset */
	const MAX_SCAN = 5000;

	/** Topics one event may go to at most (one row each) */
	const MAX_TOPICS = 1000;

	/** Topics in one token at most (personal topic + shared topics) */
	const MAX_TOKEN_TOPICS = 200;

	/** Length of the JSON of data at most (column data) */
	const MAX_DATA = 1000;

	/** Values in a list of data at most */
	const MAX_LIST = 50;

	/** Life of a token in seconds; the browser asks a new one before the end (the rights are checked again then) */
	const TOKEN_LIFE = 300;

	/** Seconds left under which live.php asks the browser for a new token */
	const RENEW_BEFORE = 120;

	/** Calls of live.php of one user in 10 seconds at most (all his browsers), when the server has APCu */
	const MAX_CALLS_10S = 20;

	/** Hours an event is kept */
	const KEEP_HOURS = 24;

	/** Code of a module, of a type, of a value of data */
	const CODE = '/^[a-z0-9_]{1,32}$/';

	/** Personal topic or shared topic */
	const TOPIC = '/^(user\/[1-9][0-9]{0,9}|[a-z0-9_]{1,32}\/[a-z0-9_]{1,32}\/[0-9]{1,10})$/';

	/** @var DoliDB */
	protected $db;

	/** @var string Last error */
	public $error = '';

	/** @var string Output of the scheduled job */
	public $output = '';

	/** @var int[] Rows written by the last write() (for the push drivers) */
	public $lastIds = array();

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	// ---------- Writing ----------

	/**
	 * Check what a module wants to publish
	 *
	 * @param string              $module Code of the module
	 * @param string[]            $topics Topics
	 * @param string              $type   Code of the event
	 * @param array<string,mixed> $data   Numbers and codes
	 * @return string                     '' when valid, else the reason (for the log and the tests)
	 */
	public static function invalid($module, array $topics, $type, array $data)
	{
		if (!is_string($module) || !preg_match(self::CODE, $module)) {
			return 'module';
		}
		if (!is_string($type) || !preg_match(self::CODE, $type)) {
			return 'type';
		}
		if (!$topics || count($topics) > self::MAX_TOPICS) {
			return 'topics';
		}
		foreach ($topics as $topic) {
			if (!is_string($topic) || !preg_match(self::TOPIC, $topic)) {
				return 'topic';
			}
		}
		foreach ($data as $key => $value) {
			if (!is_string($key) || !preg_match(self::CODE, $key)) {
				return 'data';
			}
			if (is_array($value)) {
				if (count($value) > self::MAX_LIST || array_values($value) !== $value) {
					return 'data';
				}
				foreach ($value as $v) {
					if (!self::validValue($v)) {
						return 'data';
					}
				}
			} elseif ($value !== null && !self::validValue($value)) {
				return 'data';
			}
		}
		if (strlen((string) json_encode($data)) > self::MAX_DATA) {
			return 'data';
		}

		return '';
	}

	/**
	 * @param mixed $v Value
	 * @return bool    An integer, a boolean or a short code
	 */
	protected static function validValue($v)
	{
		return is_int($v) || is_bool($v) || (is_string($v) && preg_match(self::CODE, $v));
	}

	/**
	 * Write an event for each topic. In the transaction of the caller when there is one: a change rolled back leaves
	 * no event.
	 *
	 * @param string              $module Code of the module
	 * @param string[]            $topics Topics
	 * @param string              $type   Code of the event
	 * @param array<string,mixed> $data   Numbers and codes
	 * @param User|null           $author User who did it (null: a background task)
	 * @return int                        Rows written, -1 when refused (see $this->error)
	 */
	public function write($module, array $topics, $type, array $data = array(), $author = null)
	{
		global $conf;

		$this->lastIds = array();
		$topics = array_values(array_unique($topics));
		$why = self::invalid($module, $topics, $type, $data);
		if ($why !== '') {
			$this->error = 'DoliRealtimeEvent refused ('.$why.')';
			dol_syslog(__METHOD__.' '.$this->error.' module='.(is_string($module) ? substr($module, 0, 40) : '?'), LOG_ERR);
			return -1;
		}

		$p = $this->db->prefix();
		$json = $data ? (string) json_encode($data) : '';
		$origin = self::origin();
		$authorId = $author instanceof User ? (int) $author->id : 0;
		// Key shared by the rows of this publication: the push service delivers it once, the browser applies it once
		$pub = self::newPub();
		$common = "'".$this->db->escape($module)."', '%s', '".$this->db->escape($type)."', '".$pub."', ".($json === '' ? 'NULL' : "'".$this->db->escape($json)."'").", "
			.$authorId.", ".($origin === '' ? 'NULL' : "'".$this->db->escape($origin)."'").", '".$this->db->idate(dol_now())."'";

		$this->db->begin();
		foreach ($topics as $topic) {
			$sql = "INSERT INTO ".$p."realtime_event (entity, module, topic, type, pub, data, fk_user_author, origin, datec) VALUES ("
				.((int) $conf->entity).", ".sprintf($common, $this->db->escape($topic)).")";
			if (!$this->db->query($sql)) {
				// The journal only makes the screens quicker: the action of the caller is never refused for it
				$this->error = $this->db->lasterror();
				dol_syslog(__METHOD__.' '.$this->error, LOG_WARNING);
				$this->db->rollback();
				$this->lastIds = array();
				return 0;
			}
			$this->lastIds[] = (int) $this->db->last_insert_id($p.'realtime_event');
		}
		$this->db->commit();

		if (getDolGlobalString('REALTIME_MODE') === 'instant') {
			// Delivered at the end of the request to the subscribers of these topics only, one message for all of them
			require_once __DIR__.'/dolirealtimepush.class.php';
			DoliRealtimePush::queue($topics, array(
				'id' => $this->lastIds[0], 'pub' => $pub, 'module' => $module, 'type' => $type, 'data' => $data, 'author' => $authorId, 'origin' => $origin,
			));
		}

		return count($this->lastIds);
	}

	/**
	 * @return string Key of a publication: 16 hexadecimal characters, random
	 */
	public static function newPub()
	{
		return bin2hex(random_bytes(8));
	}

	/**
	 * Tab of the browser that asked the action (header X-Realtime-Origin): it does not apply its own event again
	 *
	 * @return string
	 */
	public static function origin()
	{
		$o = (string) ($_SERVER['HTTP_X_REALTIME_ORIGIN'] ?? '');

		return preg_match('/^[A-Za-z0-9_-]{1,32}$/', $o) ? $o : '';
	}

	// ---------- Reading (live.php, without Dolibarr started) ----------

	/**
	 * An event as the browser receives it, from live.php or from a push driver. No topic: a publication to several
	 * topics of one user comes once, whichever topic brought it.
	 *
	 * @param object $r Row of the journal
	 * @return array{id:int,pub:string,module:string,type:string,data:array<string,mixed>,author:int,origin:string}
	 */
	public static function format($r)
	{
		$data = $r->data === null || $r->data === '' ? array() : json_decode((string) $r->data, true);

		return array(
			'id' => (int) $r->rowid,
			'pub' => (string) $r->pub,
			'module' => (string) $r->module,
			'type' => (string) $r->type,
			'data' => is_array($data) ? $data : array(),
			'author' => (int) $r->fk_user_author,
			'origin' => (string) $r->origin,
		);
	}

	/**
	 * Cursor at the start: the last event of the journal, 0 when it is empty
	 *
	 * @param DoliDB $db Database handler
	 * @return int
	 */
	public static function cursor($db)
	{
		$row = $db->getRow("SELECT MAX(rowid) AS m FROM ".$db->prefix()."realtime_event");

		return is_object($row) ? (int) $row->m : 0;
	}

	/**
	 * Events of the topics of a token after a cursor
	 *
	 * @param DoliDB   $db     Database handler
	 * @param int      $entity Entity
	 * @param int      $userId User (his own tab numbers only are given back)
	 * @param string[] $topics Topics of his token
	 * @param int      $since  Last event seen (cursor() at the start; 0 when the journal was empty)
	 * @return array{last:int,events:array<int,array<string,mixed>>,reset:bool}
	 */
	public static function since($db, $entity, $userId, array $topics, $since)
	{
		$p = $db->prefix();
		$since = max(0, (int) $since);
		$out = array('last' => $since, 'events' => array(), 'reset' => false);
		$topics = array_values(array_filter($topics, function ($t) {
			return is_string($t) && preg_match(DoliRealtimeEvent::TOPIC, $t);
		}));
		$bounds = $db->getRow("SELECT MIN(rowid) AS lo, MAX(rowid) AS hi FROM ".$p."realtime_event");
		$min = is_object($bounds) ? (int) $bounds->lo : 0;
		$max = is_object($bounds) ? (int) $bounds->hi : 0;
		if (!$max) {
			return $out;
		}
		// The cursor goes to the last event of the journal (those of the other topics too): never read again
		$out['last'] = max($since, $max);
		if (!$topics) {
			return $out;
		}
		if ($since === 0) {
			// The journal was empty at the start: nothing can be missing, it is read from its first event
			$since = $min - 1;
		} elseif ($since < $min - 1 || $max - $since > self::MAX_SCAN) {
			// Events purged after the cursor, or too many to go through: the browser reads everything again
			$out['reset'] = true;
			return $out;
		}
		$in = array();
		foreach ($topics as $t) {
			$in[] = "'".$db->escape($t)."'";
		}
		$rows = $db->getRows("SELECT rowid, module, type, pub, data, fk_user_author, origin FROM ".$p."realtime_event WHERE entity = ".((int) $entity)." AND topic IN (".implode(',', $in).") AND rowid > ".$since." AND rowid <= ".$max
			." ORDER BY rowid LIMIT ".(self::MAX_READ + 1));
		$rows = is_array($rows) ? $rows : array();
		if (count($rows) > self::MAX_READ) {
			$out['reset'] = true;
			return $out;
		}
		$seen = array();
		foreach ($rows as $r) {
			$e = self::format($r);
			// One publication to several topics of this user (his own and a shared one): given once
			if ($e['pub'] !== '') {
				if (isset($seen[$e['pub']])) {
					continue;
				}
				$seen[$e['pub']] = true;
			}
			// The number of a tab is given to its own user only here (the push service gives it to all the receivers:
			// harmless, a tab leaves an event out only when its user is the author too)
			if ($e['author'] !== (int) $userId) {
				$e['origin'] = '';
			}
			$out['events'][] = $e;
		}

		return $out;
	}

	/**
	 * Light check of a token at each call (live.php): the user still active, the module still enabled in his entity,
	 * and not replaced by the core module. The shared topics are checked again with each new token.
	 *
	 * @param DoliDB $db     Database handler
	 * @param int    $entity Entity
	 * @param int    $userId User
	 * @return bool
	 */
	public static function stillValid($db, $entity, $userId)
	{
		$p = $db->prefix();
		$entity = (int) $entity;
		$on = "c.entity IN (0, ".$entity.") AND c.value <> '0' AND c.value <> ''";
		$u = $db->getRow("SELECT u.statut, (SELECT COUNT(*) FROM ".$p."const as c WHERE c.name = 'MAIN_MODULE_DOLIREALTIME' AND ".$on.") AS module, (SELECT COUNT(*) FROM ".$p."const as c WHERE c.name = 'MAIN_MODULE_REALTIME' AND ".$on.") AS core FROM ".$p."user as u WHERE u.rowid = ".((int) $userId));

		return is_object($u) && (int) $u->statut === 1 && (int) $u->module > 0 && (int) $u->core === 0;
	}

	// ---------- Purge ----------

	/**
	 * @param int $hours Hours kept
	 * @return int       Rows removed
	 */
	public function purge($hours = self::KEEP_HOURS)
	{
		$this->db->query("DELETE FROM ".$this->db->prefix()."realtime_event WHERE datec < '".$this->db->idate(dol_now() - max(1, (int) $hours) * 3600)."'");

		return (int) $this->db->affected_rows(true);
	}

	/**
	 * Scheduled job: the events older than 24 h
	 *
	 * @return int 0 if OK
	 */
	public function cronPurge()
	{
		$n = $this->purge();
		$this->output = $n.' event(s) removed';

		return 0;
	}

	// ---------- Token of the light call ----------

	/**
	 * Key of the tokens, from the unique id of the instance (conf.php): never stored, never sent. The same for the
	 * external module and the core module: a token stays valid from one to the other.
	 *
	 * @param string $instanceId $dolibarr_main_instance_unique_id (or the cookie key, as Dolibarr does)
	 * @return string            Binary key, '' if the instance has no id (no token then)
	 */
	public static function key($instanceId)
	{
		return (string) $instanceId === '' ? '' : hash_hmac('sha256', 'dolibarr-realtime-token', (string) $instanceId, true);
	}

	/**
	 * Signed token: user, entity, topics, end of life. Never stored.
	 *
	 * @param int      $userId User
	 * @param int      $entity Entity
	 * @param string[] $topics Topics he may read now
	 * @param string   $key    Key (key())
	 * @param int      $now    Time
	 * @return array{token:string,expires:int}|null Null when the key is missing
	 */
	public static function sign($userId, $entity, array $topics, $key, $now)
	{
		if ($key === '') {
			return null;
		}
		$expires = (int) $now + self::TOKEN_LIFE;
		$body = self::b64((string) json_encode(array('u' => (int) $userId, 'e' => (int) $entity, 't' => array_values($topics), 'x' => $expires)));

		return array('token' => $body.'.'.self::b64(hash_hmac('sha256', $body, $key, true)), 'expires' => $expires);
	}

	/**
	 * Check a token (live.php)
	 *
	 * @param string $token Token
	 * @param string $key   Key (key())
	 * @param int    $now   Time
	 * @return array{u:int,e:int,t:string[],x:int}|null Null if missing, badly signed or expired
	 */
	public static function verify($token, $key, $now)
	{
		$parts = explode('.', (string) $token);
		if ($key === '' || count($parts) !== 2 || strlen($parts[0]) > 20000) {
			return null;
		}
		if (!hash_equals(self::b64(hash_hmac('sha256', $parts[0], $key, true)), $parts[1])) {
			return null;
		}
		$data = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/')), true);
		if (!is_array($data) || !isset($data['u'], $data['e'], $data['t'], $data['x']) || !is_array($data['t']) || (int) $data['x'] < (int) $now) {
			return null;
		}

		return array('u' => (int) $data['u'], 'e' => (int) $data['e'], 't' => array_map('strval', $data['t']), 'x' => (int) $data['x']);
	}

	/**
	 * @param string $bin Binary or text
	 * @return string     Base64 for an URL, without padding
	 */
	protected static function b64($bin)
	{
		return rtrim(strtr(base64_encode((string) $bin), '+/', '-_'), '=');
	}
}
