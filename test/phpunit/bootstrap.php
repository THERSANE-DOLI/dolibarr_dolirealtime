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
 * \file    test/phpunit/bootstrap.php
 * \ingroup dolirealtime
 * \brief   Start of the tests: a test database only, given by DOLI_TEST_DB
 *
 * DOLI_TEST_DB=dolibarr_v24 ~/bin/phpunit -c phpunit.xml    (REALTIME_DOLIBARR_HTDOCS: htdocs of another instance)
 */

// From the command line only, never from the web
if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$testDatabases = array('dolibarr_develop_vanillia', 'dolibarr_v24', 'dolibarr_v23', 'dolibarr_v18', 'dolibarr_demo');
$wanted = (string) getenv('DOLI_TEST_DB');
if (!in_array($wanted, $testDatabases, true)) {
	fwrite(STDERR, "DOLI_TEST_DB must be one of the test databases: ".implode(', ', $testDatabases)."\n");
	exit(1);
}
$htdocs = (string) getenv('REALTIME_DOLIBARR_HTDOCS');
if ($htdocs === '') {
	$htdocs = dirname(__DIR__, 4);
}
if (!is_file($htdocs.'/master.inc.php')) {
	fwrite(STDERR, "master.inc.php not found in $htdocs (set REALTIME_DOLIBARR_HTDOCS)\n");
	exit(1);
}
foreach (array('NOSESSION', 'NOCSRFCHECK', 'NOREQUIREMENU', 'NOREQUIREHTML') as $c) {
	if (!defined($c)) {
		define($c, '1');
	}
}
$_SERVER['REQUEST_METHOD'] = 'GET';
// PHPUnit includes this file from a function: the variables of Dolibarr must be declared global first
global $conf, $user, $langs, $db, $mysoc, $hookmanager, $dolibarr_main_url_root, $dolibarr_main_document_root, $dolibarr_main_data_root;
global $dolibarr_main_db_host, $dolibarr_main_db_port, $dolibarr_main_db_name, $dolibarr_main_db_user, $dolibarr_main_db_pass, $dolibarr_main_db_type, $dolibarr_main_db_prefix;
global $dolibarr_main_instance_unique_id, $dolibarr_main_url_root_alt, $dolibarr_main_document_root_alt, $dolibarr_main_authentication, $dolibarr_main_cookie_cryptkey;
require_once $htdocs.'/master.inc.php';
if ($db->database_name !== $wanted) {
	// The conf.php of the instance must use the database of DOLI_TEST_DB, else the tests would write elsewhere
	fwrite(STDERR, "The instance uses the database ".$db->database_name.", not ".$wanted.": stop\n");
	exit(1);
}
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
$row = $db->getRow("SELECT rowid FROM ".$db->prefix()."user WHERE admin = 1 AND statut = 1 ORDER BY rowid LIMIT 1");
$user->fetch(is_object($row) ? (int) $row->rowid : 1);
$user->getrights();
if ((int) DOL_VERSION < 24) {
	activateModule('modBackportDolContext');
}
$res = activateModule('modDoliRealtime');
if (!empty($res['errors'])) {
	fwrite(STDERR, "Activation of dolirealtime failed: ".implode(', ', $res['errors'])."\n");
	exit(1);
}
$conf->modules['dolirealtime'] = 'dolirealtime';
$conf->dolirealtime = new stdClass();
$conf->dolirealtime->enabled = 1;

require_once dirname(__DIR__, 2).'/lib/realtime_api.lib.php';
require_once dirname(__DIR__, 2).'/class/dolirealtimewebpush.class.php';
require_once dirname(__DIR__, 2).'/class/dolirealtimedevice.class.php';
