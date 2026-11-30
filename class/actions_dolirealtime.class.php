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
 * \file    class/actions_dolirealtime.class.php
 * \ingroup dolirealtime
 * \brief   Hooks of the module Real time
 */

require_once __DIR__.'/dolirealtime.class.php';
require_once __DIR__.'/dolirealtimewebpush.class.php';

/**
 * Hooks of the module Real time: loads the tool of the browser on every internal page when the service listens
 */
class ActionsDoliRealtime
{
	/** @var DoliDB */
	public $db;

	/** @var string */
	public $error = '';

	/** @var string[] */
	public $errors = array();

	/** @var mixed[] */
	public $results = array();

	/** @var string */
	public $resprints = '';

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * End of every page: the context vars of the tool and its script, for the logged-in users, when the mode is not
	 * « Standard ». The consumers loaded before (in the head) wait for DOMContentLoaded or for the hook
	 * Dolibarr.on('defineTool') of the tool 'realtime'.
	 *
	 * @param array<string,mixed> $parameters Hook parameters
	 * @param CommonObject|null   $object     Object
	 * @param string              $action     Action
	 * @param HookManager         $hookmanager Hook manager
	 * @return int                            0
	 */
	public function printCommonFooter($parameters, &$object, &$action, $hookmanager)
	{
		global $conf, $user;

		static $done = false;
		if ($done || empty($user->id) || (isset($parameters['zone']) && $parameters['zone'] !== 'private')) {
			return 0;
		}
		// The JS context is native from Dolibarr 24, given by BackportDolContext before (it may have been disabled)
		if ((int) DOL_VERSION < 24 && !isModEnabled('backportdolcontext')) {
			return 0;
		}
		$done = true;
		// Web Push (lot RT6a): whatever the mode of the real time service, internal users only
		if (empty($user->socid) && DoliRealtimeWebPush::available()) {
			$wvars = array(
				'webpush.key' => DoliRealtimeWebPush::publicKey(),
				'webpush.url' => dol_buildpath('/dolirealtime/ajax/webpush.php', 1),
				'webpush.token' => currentToken(),
				'webpush.worker' => dol_buildpath('/dolirealtime/js/webpush-sw.js', 1),
			);
			$wfile = dol_buildpath('/dolirealtime/js/webpush.js', 0);
			print '<script nonce="'.getNonce().'">Dolibarr.setContextVars('.json_encode($wvars, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT).');</script>'."\n"
				.'<script nonce="'.getNonce().'" src="'.dol_buildpath('/dolirealtime/js/webpush.js', 1).'?v='.((int) @filemtime($wfile)).'"></script>'."\n";
		}
		if (!DoliRealtime::isActive()) {
			return 0;
		}

		$rhythm = DoliRealtime::rhythm();
		// Name of the leader lock and of the channel of the tabs: one per instance, entity and user (several Dolibarr
		// may share one address, the session of another entity is another token)
		$scope = substr(hash('sha256', DoliRealtime::key().'|'.((int) $conf->entity).'|'.((int) $user->id)), 0, 16);
		$vars = array(
			'realtime.mode' => DoliRealtime::mode(),
			'realtime.tokenUrl' => dol_buildpath('/dolirealtime/ajax/token.php', 1),
			'realtime.userId' => (int) $user->id,
			'realtime.entity' => (int) $conf->entity,
			'realtime.scope' => $scope,
			'realtime.interval' => $rhythm['interval'],
			'realtime.idle' => $rhythm['idle'],
		);
		$file = dol_buildpath('/dolirealtime/js/dolirealtime.js', 0);
		// Printed here: printCommonFooter() does not print the output of its hooks
		print '<script nonce="'.getNonce().'">Dolibarr.setContextVars('.json_encode($vars, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT).');</script>'."\n"
			.'<script nonce="'.getNonce().'" src="'.dol_buildpath('/dolirealtime/js/dolirealtime.js', 1).'?v='.((int) @filemtime($file)).'"></script>'."\n";

		return 0;
	}
}
