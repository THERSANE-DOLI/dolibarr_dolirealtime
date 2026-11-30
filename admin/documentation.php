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
 * \file    admin/documentation.php
 * \ingroup dolirealtime
 * \brief   Documentation tab of the module Real time (no « About » page, as in the core modules)
 */

// Load Dolibarr environment
$res = 0;
// Try main.inc.php into web root known defined into CONTEXT_DOCUMENT_ROOT (not always defined)
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include str_replace("..", "", $_SERVER["CONTEXT_DOCUMENT_ROOT"])."/main.inc.php";
}
// Try main.inc.php into web root detected using web root calculated from SCRIPT_FILENAME
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
$tmp2 = realpath(__FILE__);
$i = strlen($tmp) - 1;
$j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
	$i--;
	$j--;
}
if (!$res && $i > 0 && file_exists(substr($tmp, 0, ($i + 1))."/main.inc.php")) {
	$res = @include substr($tmp, 0, ($i + 1))."/main.inc.php";
}
if (!$res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php")) {
	$res = @include dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php";
}
// Try main.inc.php using relative path
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var HookManager $hookmanager
 * @var Translate $langs
 * @var User $user
 */

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/parsemd.lib.php';
require_once __DIR__.'/../lib/dolirealtime.lib.php';
require_once __DIR__.'/../class/dolirealtime.class.php';

$langs->loadLangs(array('admin', 'dolirealtime@dolirealtime'));

if (!DoliRealtime::canSet($user)) {
	accessforbidden();
}

// The page of the language of the user, the English one otherwise
$lang = preg_replace('/[^a-z]/', '', substr((string) $langs->defaultlang, 0, 2));
$file = __DIR__.'/../doc/'.$lang.'.md';
if (!is_file($file)) {
	$file = __DIR__.'/../doc/en.md';
}


/*
 * View
 */

$title = $langs->trans('DoliRealtimeSetup');
llxHeader('', $title, '', '', 0, 0, '', '', '', 'mod-dolirealtime page-admin');

$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans('BackToModuleList').'</a>';
print load_fiche_titre($title, $linkback, 'title_setup');

$head = dolirealtimeAdminPrepareHead();
print dol_get_fiche_head($head, 'documentation', $title, -1, 'fa-bolt_fas_#2f6fd6');

print '<div class="dolirealtime-doc">'.dolMd2Html((string) file_get_contents($file)).'</div>';

print dol_get_fiche_end();

llxFooter();
$db->close();
