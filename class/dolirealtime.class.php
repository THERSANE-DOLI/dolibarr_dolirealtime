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
 * \file    class/dolirealtime.class.php
 * \ingroup dolirealtime
 * \brief   Engine of the real time service: settings, publication, configuration of the browser
 */

require_once __DIR__.'/dolirealtimeevent.class.php';
require_once __DIR__.'/dolirealtimepush.class.php';

/**
 * Engine of the real time service.
 *
 * Modes (REALTIME_MODE, global to the instance: it is about the load of the server):
 * - standard: nothing is written, nothing is loaded; each module keeps its own refresh.
 * - fast: the journal is written, one tab per browser asks live.php every few seconds.
 * - instant: the same, and the push service of the settings delivers the events at once (live.php then only catches
 *   up once a minute). Chosen only once the service passed its test with its present settings.
 *
 * The consumers never call this class: they use the functions of lib/realtime_api.lib.php (shared contract with the
 * future core module) and, in the browser, Dolibarr.tools.realtime.
 */
class DoliRealtime
{
	/** Modes of REALTIME_MODE */
	const MODES = array('standard', 'fast', 'instant');

	/** Measured on a development computer (doc): a light call of live.php, in milliseconds */
	const LIGHT_MS = 2;

	/** @var DoliDB */
	protected $db;

	/** @var string */
	public $error = '';

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * @return bool The module does its job: enabled, and not replaced by the core module of the same service
	 */
	public static function serving()
	{
		return isModEnabled('dolirealtime') && !isModEnabled('realtime');
	}

	/**
	 * @return string Mode of the settings
	 */
	public static function mode()
	{
		$mode = getDolGlobalString('REALTIME_MODE');

		return in_array($mode, self::MODES, true) ? $mode : 'standard';
	}

	/**
	 * @return bool The journal is written and the browsers listen
	 */
	public static function isActive()
	{
		return self::serving() && self::mode() !== 'standard';
	}

	/**
	 * Rhythm of the light call, in seconds: while the user is active (3 to 60), after 2 minutes without activity
	 * (from the active one to 300)
	 *
	 * @param int|null $interval Active interval to check (null: the setting)
	 * @param int|null $idle     Idle interval to check (null: the setting)
	 * @return array{interval:int,idle:int}
	 */
	public static function rhythm($interval = null, $idle = null)
	{
		$interval = $interval === null ? getDolGlobalInt('REALTIME_INTERVAL', 5) : (int) $interval;
		$interval = min(60, max(3, $interval ?: 5));
		$idle = $idle === null ? getDolGlobalInt('REALTIME_IDLE', 60) : (int) $idle;
		$idle = min(300, max($interval, $idle ?: 60));

		return array('interval' => $interval, 'idle' => $idle);
	}

	/**
	 * The settings are the ones of the whole instance: its administrator only (with multicompany the superadministrator)
	 *
	 * @param User $user User
	 * @return bool
	 */
	public static function canSet(User $user)
	{
		return !empty($user->admin) && (!isModEnabled('multicompany') || empty($user->entity));
	}

	/**
	 * Key of the tokens for this instance
	 *
	 * @return string
	 */
	public static function key()
	{
		global $conf, $dolibarr_main_instance_unique_id, $dolibarr_main_cookie_cryptkey;

		$id = !empty($conf->file->instance_unique_id) ? $conf->file->instance_unique_id : (empty($dolibarr_main_instance_unique_id) ? (empty($dolibarr_main_cookie_cryptkey) ? '' : $dolibarr_main_cookie_cryptkey) : $dolibarr_main_instance_unique_id);

		return DoliRealtimeEvent::key((string) $id);
	}

	// ---------- Publication ----------

	/**
	 * Publish an event to topics (written to the journal)
	 *
	 * @param string              $module Code of the module
	 * @param string[]            $topics Topics (user/<id> or <module>/<name>/<id>)
	 * @param string              $type   Code of the event
	 * @param array<string,mixed> $data   Numbers and codes only
	 * @param User|null           $author User who did it
	 * @return int                        Rows written, 0 when not active, -1 when refused
	 */
	public function publish($module, array $topics, $type, array $data = array(), $author = null)
	{
		// Checked even when nothing is written: a module sending a text is told at once, not when the mode changes
		$why = DoliRealtimeEvent::invalid($module, array_values(array_unique($topics)), $type, $data);
		if ($why !== '') {
			$this->error = 'DoliRealtime refused ('.$why.')';
			dol_syslog(__METHOD__.' '.$this->error, LOG_ERR);
			return -1;
		}
		if (!self::isActive()) {
			return 0;
		}
		$journal = new DoliRealtimeEvent($this->db);
		$n = $journal->write($module, $topics, $type, $data, $author);
		if ($n < 0) {
			$this->error = $journal->error;
		}

		return $n;
	}

	/**
	 * Short-lived event (« is writing »): never written, delivered by the push service only. Without one (mode fast),
	 * lost without harm.
	 *
	 * @param string              $module Code of the module
	 * @param string[]            $topics Topics
	 * @param string              $type   Code of the event
	 * @param array<string,mixed> $data   Numbers and codes only
	 * @return bool                       False when refused
	 */
	public function signal($module, array $topics, $type, array $data = array())
	{
		$why = DoliRealtimeEvent::invalid($module, array_values(array_unique($topics)), $type, $data);
		if ($why !== '') {
			$this->error = 'DoliRealtime refused ('.$why.')';
			dol_syslog(__METHOD__.' '.$this->error, LOG_ERR);
			return false;
		}

		if (!self::isActive()) {
			return true;
		}
		// Never written: the push service alone (mode « Instant », tested), lost without harm otherwise
		DoliRealtimePush::queue(array_values(array_unique($topics)), array(
			'id' => 0, 'pub' => DoliRealtimeEvent::newPub(), 'module' => $module, 'type' => $type, 'data' => $data, 'author' => 0, 'origin' => '', 'signal' => true,
		));

		return true;
	}

	// ---------- Browser ----------

	/**
	 * Topics a user may read now: his personal topic, and the shared topics the modules declare for him (hook
	 * realtimeTopics: each module checks its own rights and adds 'module/name/id' to $hookmanager->resArray['topics'])
	 *
	 * @param User $user User
	 * @return string[]
	 */
	public function topics(User $user)
	{
		global $hookmanager;

		$topics = array('user/'.((int) $user->id));
		if (!is_object($hookmanager)) {
			include_once DOL_DOCUMENT_ROOT.'/core/class/hookmanager.class.php';
			$hookmanager = new HookManager($this->db);
		}
		$hookmanager->initHooks(array('realtime'));
		$parameters = array('user' => $user, 'topics' => $topics);
		$object = null;
		$action = '';
		$hookmanager->executeHooks('realtimeTopics', $parameters, $object, $action);
		$more = isset($hookmanager->resArray['topics']) && is_array($hookmanager->resArray['topics']) ? $hookmanager->resArray['topics'] : array();
		foreach ($more as $t) {
			// The personal topics of the others are never given by a module
			if (is_string($t) && preg_match(DoliRealtimeEvent::TOPIC, $t) && strpos($t, 'user/') !== 0) {
				$topics[] = $t;
			}
		}
		$topics = array_values(array_unique($topics));

		return array_slice($topics, 0, DoliRealtimeEvent::MAX_TOKEN_TOPICS);
	}

	/**
	 * What the tool of the browser needs to listen: the signed token of the light call and the rhythm
	 *
	 * @param User $user User
	 * @param int  $now  Time (tests)
	 * @return array<string,mixed> ['mode' => 'standard'] when not active
	 */
	public function clientConfig(User $user, $now = 0)
	{
		global $conf;

		if (!self::isActive() || empty($user->id)) {
			return array('mode' => 'standard');
		}
		$topics = $this->topics($user);
		$signed = DoliRealtimeEvent::sign((int) $user->id, (int) $conf->entity, $topics, self::key(), $now ?: dol_now());
		if ($signed === null) {
			$this->error = 'no_instance_id';
			return array('mode' => 'standard', 'error' => 'no_instance_id');
		}
		$rhythm = self::rhythm();

		return array(
			'mode' => self::mode(),
			'token' => $signed['token'],
			'expires' => $signed['expires'],
			'entity' => (int) $conf->entity,
			'interval' => $rhythm['interval'],
			'idle' => $rhythm['idle'],
			'url' => dol_buildpath('/dolirealtime/live.php', 1),
			'last' => DoliRealtimeEvent::cursor($this->db),
			// Same topics and same end as the token; null: no push service ready, the light call alone
			'push' => DoliRealtimePush::subscriber((int) $user->id, $topics, $signed['expires']),
		);
	}

	// ---------- Load ----------

	/**
	 * Users who may call: active and logged in during the last 7 days, all entities (the server is the same)
	 *
	 * @return int
	 */
	public function activeUsers()
	{
		$row = $this->db->getRow("SELECT COUNT(rowid) AS n FROM ".$this->db->prefix()."user WHERE statut = 1 AND datelastlogin >= '".$this->db->idate(dol_now() - 7 * 86400)."'");

		return is_object($row) ? (int) $row->n : 0;
	}

	/**
	 * Load estimate of the light call when every counted user is active (one tab per browser asks)
	 *
	 * @param int $users    Users
	 * @param int $interval Active interval in seconds
	 * @return array{calls:float,cpu:float} Calls per second, share of one processor core in percent
	 */
	public static function estimate($users, $interval)
	{
		$calls = $users > 0 && $interval > 0 ? $users / $interval : 0.0;

		return array('calls' => round($calls, 1), 'cpu' => round($calls * self::LIGHT_MS / 10, 1));
	}
}
