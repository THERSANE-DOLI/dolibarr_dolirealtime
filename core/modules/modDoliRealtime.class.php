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
 * \file       core/modules/modDoliRealtime.class.php
 * \ingroup    dolirealtime
 * \brief      Descriptor of the module Real time: shared real time service for the other modules
 */

include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

/**
 * Descriptor of the module Real time.
 *
 * Written to become a core module (htdocs/realtime, modRealtime) by a mechanical rename. Until then both can live
 * together: distinct identity (folder, classes, constant), shared contract (module_parts['realtime'], the functions of
 * lib/realtime_api.lib.php, the JS tool Dolibarr.tools.realtime, the REALTIME_* settings, the table realtime_event).
 */
class modDoliRealtime extends DolibarrModules
{
	/**
	 * Constructor. Define names, constants, directories, boxes, permissions
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;

		$this->numero = 141935;
		$this->rights_class = 'dolirealtime';
		$this->family = "technic";
		$this->module_position = '90';
		$this->name = preg_replace('/^mod/i', '', get_class($this));
		$this->description = "DoliRealtimeDescription";
		$this->descriptionlong = "DoliRealtimeDescriptionLong";
		$this->editor_name = 'THERSANE';
		$this->editor_url = 'https://www.thersane.fr';
		$this->version = '1.6.0';
		// Last version published (Setup > Modules > Check the last version): techsane.fr answers the version of the
		// latest GitHub release as plain text, kept 10 minutes there
		$this->url_last_version = 'https://techsane.fr/api/download.php?module=dolirealtime&version';
		$this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);
		$this->picto = 'fa-bolt_fas_#2f6fd6';

		$this->module_parts = array(
			// Entry point of the consumers, without the name of the provider (the core module declares the same key)
			'realtime' => '/dolirealtime/lib/realtime_api.lib.php',
			'css' => array('/dolirealtime/css/dolirealtime.css'),
			'hooks' => array(
				'data' => array('all'),
				'entity' => '0',
			),
		);

		$this->dirs = array();
		$this->config_page_url = array("setup.php@dolirealtime");

		$this->depends = array();
		$this->requiredby = array();
		$this->conflictwith = array();

		$this->langfiles = array("dolirealtime@dolirealtime");
		$this->phpmin = array(7, 1);
		$this->need_dolibarr_version = array(18, -3);
		$this->need_javascript_ajax = 1;

		// Settings of the whole instance (load of the server): stored in entity 0 by the setup page
		$this->const = array();

		$this->tabs = array();
		$this->dictionaries = array();
		$this->boxes = array();

		$this->cronjobs = array(
			0 => array(
				'label' => 'DoliRealtimeCronPurge',
				'jobtype' => 'method',
				'class' => '/dolirealtime/class/dolirealtimeevent.class.php',
				'objectname' => 'DoliRealtimeEvent',
				'method' => 'cronPurge',
				'parameters' => '',
				'comment' => 'DoliRealtimeCronPurgeComment',
				'frequency' => 1,
				'unitfrequency' => 86400,
				'datestart' => strtotime('tomorrow 03:40'),
				'status' => 1,
				'test' => 'isModEnabled("dolirealtime")',
				'priority' => 50,
			),
		);

		// No permission: the settings are for the administrator of the instance, the events are filtered by topic
		$this->rights = array();
		$this->menu = array();
	}

	/**
	 * Why the module cannot be enabled here, if it cannot
	 *
	 * @return string Untranslated key of the reason, '' when it can be enabled
	 */
	public static function activationBlocker()
	{
		// The core module of the same service is there: it does the job, this one would only duplicate it
		if (isModEnabled('realtime')) {
			return 'DoliRealtimeCoreModuleActive';
		}
		// The JS context (Dolibarr.tools, context vars) is native from Dolibarr 24, given by BackportDolContext before
		if ((int) DOL_VERSION < 24 && !isModEnabled('backportdolcontext')) {
			return 'DoliRealtimeNeedsJsContext';
		}

		return '';
	}

	/**
	 * Function called when module is enabled. Replayable: the table is created if missing, nothing else is written.
	 *
	 * @param string $options Options when enabling module ('', 'noboxes')
	 * @return int<-1,1>      1 if OK, <=0 if KO
	 */
	public function init($options = '')
	{
		global $langs;

		$blocker = self::activationBlocker();
		if ($blocker !== '') {
			$langs->load('dolirealtime@dolirealtime');
			$this->error = $langs->trans($blocker);
			return -1;
		}

		$result = $this->_load_tables('/dolirealtime/sql/');
		// _load_tables() returns 0 on an SQL failure (and 1 when the folder is missing): checked both ways
		if ($result <= 0 || !is_dir(dol_buildpath('/dolirealtime/sql/', 0))) {
			return -1;
		}
		// Dolibarr before 19 does not run the update_*.sql files of the modules: the columns added since 1.0.0 are
		// added here when missing (nothing done when they exist)
		$table = $this->db->prefix().'realtime_event';
		if (!$this->db->query("SELECT pub FROM ".$table." WHERE 1 = 0")) {
			if (!$this->db->query("ALTER TABLE ".$table." ADD COLUMN pub varchar(16) DEFAULT NULL")) {
				$this->error = $this->db->lasterror();
				return -1;
			}
		}

		// Keys of Web Push (lot RT6a): made once, never made again (every subscription of every browser is bound to them)
		require_once __DIR__.'/../../class/dolirealtimewebpush.class.php';
		$webpush = new DoliRealtimeWebPush($this->db);
		if ($webpush->ensureKeys() < 0) {
			$this->error = 'Web Push: '.$webpush->error;
			dol_syslog(__METHOD__.' '.$this->error, LOG_WARNING);
		}

		return $this->_init(array(), $options);
	}

	/**
	 * Function called when module is disabled. The journal and the settings are kept.
	 *
	 * @param string $options Options when disabling module ('', 'noboxes')
	 * @return int<-1,1>      1 if OK, <=0 if KO
	 */
	public function remove($options = '')
	{
		return $this->_remove(array(), $options);
	}
}
