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
 * \file    admin/setup.php
 * \ingroup dolirealtime
 * \brief   Setup page of the module Real time
 */

// The version check asked by the browser (TechSane version block): the token of the page stays as it is
if (isset($_GET['action']) && $_GET['action'] === 'versioncheck' && !defined('NOTOKENRENEWAL')) {
	define('NOTOKENRENEWAL', 1);
}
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
require_once DOL_DOCUMENT_ROOT.'/core/class/html.formsetup.class.php';
require_once __DIR__.'/../lib/dolirealtime.lib.php';
require_once __DIR__.'/../class/dolirealtime.class.php';
require_once __DIR__.'/../class/dolirealtimepush.class.php';
require_once __DIR__.'/../class/dolirealtimeversioninfo.class.php';
require_once __DIR__.'/../core/modules/modDoliRealtime.class.php';

$langs->loadLangs(array('admin', 'dolirealtime@dolirealtime'));

$hookmanager->initHooks(array('dolirealtimesetup', 'globalsetup'));

$action = GETPOST('action', 'aZ09');

// Settings of the whole instance (load of the server): its administrator only
if (!DoliRealtime::canSet($user)) {
	accessforbidden();
}

if ($action == 'versioncheck') {
	DoliRealtimeVersionInfo::ajax($db, $langs, (new modDoliRealtime($db))->version);
	exit;
}

$formSetup = new FormSetup($db);
// Global settings: entity 0, whatever the entity of the administrator
$formSetup->entity = 0;

$formSetup->newItem('DoliRealtimeSetupService')->setAsTitle();
$item = $formSetup->newItem('REALTIME_MODE')->setAsSelect(array(
	'standard' => $langs->trans('DoliRealtimeModeStandard'),
	'fast' => $langs->trans('DoliRealtimeModeFast'),
	'instant' => $langs->trans('DoliRealtimeModeInstant'),
));
$item->nameText = $langs->trans('DoliRealtimeSetupMode');
$item->helpText = $langs->trans('DoliRealtimeSetupModeHelp');
$item->defaultFieldValue = 'standard';
$item = $formSetup->newItem('REALTIME_INTERVAL');
$item->nameText = $langs->trans('DoliRealtimeSetupInterval');
$item->helpText = $langs->trans('DoliRealtimeSetupIntervalHelp');
$item->fieldAttr = array('type' => 'number', 'min' => 3, 'max' => 60, 'class' => 'flat width75');
$item->defaultFieldValue = '5';
$item = $formSetup->newItem('REALTIME_IDLE');
$item->nameText = $langs->trans('DoliRealtimeSetupIdle');
$item->helpText = $langs->trans('DoliRealtimeSetupIdleHelp');
$item->fieldAttr = array('type' => 'number', 'min' => 3, 'max' => 300, 'class' => 'flat width75');
$item->defaultFieldValue = '60';


/*
 * Actions
 */

$previousMode = DoliRealtime::mode();

include DOL_DOCUMENT_ROOT.'/core/actions_setmoduleoptions.inc.php';

if ($action == 'update') {
	// Values out of range are brought back into it (the idle interval never quicker than the active one)
	$rhythm = DoliRealtime::rhythm(GETPOSTINT('REALTIME_INTERVAL'), GETPOSTINT('REALTIME_IDLE'));
	dolibarr_set_const($db, 'REALTIME_INTERVAL', (string) $rhythm['interval'], 'chaine', 0, '', 0);
	dolibarr_set_const($db, 'REALTIME_IDLE', (string) $rhythm['idle'], 'chaine', 0, '', 0);
	if (!in_array(getDolGlobalString('REALTIME_MODE'), DoliRealtime::MODES, true)) {
		dolibarr_set_const($db, 'REALTIME_MODE', 'standard', 'chaine', 0, '', 0);
	}
	// Instant only with a push service that passed its test with its present settings
	if (getDolGlobalString('REALTIME_MODE') === 'instant' && $previousMode !== 'instant' && !DoliRealtimePush::ready()) {
		dolibarr_set_const($db, 'REALTIME_MODE', $previousMode, 'chaine', 0, '', 0);
		setEventMessages($langs->trans('DoliRealtimeInstantNeedsTest'), null, 'errors');
	}
	DoliRealtimePush::reset();
}

// Trusted devices (lot RT6b): duration (0 = off, every device refused at once), removal by the administrator
if ($action == 'savedevices') {
	$days = GETPOSTINT('device_days');
	dolibarr_set_const($db, 'REALTIME_DEVICE_DAYS', (string) (in_array($days, array(0, 7, 30, 90), true) ? $days : 30), 'chaine', 0, '', 0);
}
if ($action == 'revokedevice' && GETPOSTINT('device') > 0) {
	require_once __DIR__.'/../class/dolirealtimedevice.class.php';
	$devices = new DoliRealtimeDevice($db);
	$row = $db->getRow("SELECT rowid FROM ".$db->prefix()."realtime_device WHERE rowid = ".GETPOSTINT('device')." AND entity = ".((int) $conf->entity));
	if (is_object($row) && $devices->revoke((int) $row->rowid, 'admin')) {
		setEventMessages($langs->trans('DoliRealtimeDevicesRevoked'), null, 'mesgs');
	}
}

// Push service: its settings, its test (POST with the token of the form, checked by main.inc.php)
$pushTest = null;
if ($action == 'savepush') {
	$values = array();
	$driver = DoliRealtimePush::make(GETPOST('push_driver', 'aZ09'));
	if ($driver) {
		foreach ($driver->fields() as $key => $f) {
			$values[$key] = GETPOST('push_'.$key, $f['type'] === 'secret' ? 'none' : 'alphanohtml');
		}
	}
	$error = DoliRealtimePush::save($db, GETPOST('push_driver', 'aZ09'), $values);
	if ($error === '') {
		setEventMessages($langs->trans('SetupSaved'), null);
	} else {
		setEventMessages($error, null, 'errors');
	}
}
if ($action == 'testpush') {
	$pushTest = DoliRealtimePush::test($db);
}

// The values in use are shown, the defaults too when nothing was saved yet
$rhythm = DoliRealtime::rhythm();
$formSetup->items['REALTIME_MODE']->fieldValue = DoliRealtime::mode();
$formSetup->items['REALTIME_INTERVAL']->fieldValue = (string) $rhythm['interval'];
$formSetup->items['REALTIME_IDLE']->fieldValue = (string) $rhythm['idle'];


/*
 * View
 */

$title = $langs->trans('DoliRealtimeSetup');
llxHeader('', $title, '', '', 0, 0, '', '', '', 'mod-dolirealtime page-admin');

$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans('BackToModuleList').'</a>';
print load_fiche_titre($title, $linkback, 'title_setup');

$head = dolirealtimeAdminPrepareHead();
print dol_get_fiche_head($head, 'settings', $title, -1, 'fa-bolt_fas_#2f6fd6');

print DoliRealtimeVersionInfo::blockHtml($db, $langs, $langs->trans('Module141935Name'), (new modDoliRealtime($db))->version, $_SERVER['PHP_SELF'].'?action=versioncheck&token='.newToken());

if (isModEnabled('realtime')) {
	// The core module of the same service is enabled: it does the job, this one does nothing any more
	print '<div class="info">'.$langs->trans('DoliRealtimeCoreModuleActive').'</div>';
}
if (DoliRealtime::key() === '') {
	print '<div class="error">'.$langs->trans('DoliRealtimeNoInstanceId').'</div>';
}
if ((int) DOL_VERSION < 24 && !isModEnabled('backportdolcontext')) {
	print '<div class="error">'.$langs->trans('DoliRealtimeNeedsJsContext').'</div>';
}

print '<span class="opacitymedium">'.$langs->trans('DoliRealtimeSetupIntro').'</span><br><br>';

if ($action == 'edit') {
	print $formSetup->generateOutput(true);
} else {
	print $formSetup->generateOutput();
	print '<div class="tabsAction"><a class="butAction" href="'.$_SERVER['PHP_SELF'].'?action=edit&token='.newToken().'">'.$langs->trans('Modify').'</a></div>';
}

// Load estimate: every user logged in during the last 7 days, active at the same time
$rt = new DoliRealtime($db);
$users = $rt->activeUsers();
$estimate = DoliRealtime::estimate($users, $rhythm['interval']);
$rows = $db->getRow("SELECT COUNT(rowid) AS n FROM ".$db->prefix()."realtime_event");

print load_fiche_titre($langs->trans('DoliRealtimeSetupLoad'), '', '');
print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans('Parameter').'</td><td>'.$langs->trans('Value').'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('DoliRealtimeSetupUsers').'</td><td>'.$users.'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('DoliRealtimeSetupCalls').'</td><td>'.$langs->trans('DoliRealtimeSetupCallsValue', price2num($estimate['calls']), $rhythm['interval']).'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('DoliRealtimeSetupCpu').'</td><td>'.$langs->trans('DoliRealtimeSetupCpuValue', price2num($estimate['cpu']), DoliRealtime::LIGHT_MS).'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('DoliRealtimeSetupJournal').'</td><td>'.(is_object($rows) ? (int) $rows->n : 0).'</td></tr>';
print '</table></div>';
print '<span class="opacitymedium small">'.$langs->trans('DoliRealtimeSetupLoadHelp').'</span>';

// Push service of the mode « Instant »
$chosen = getDolGlobalString('REALTIME_PUSH_DRIVER', 'mercure');
$drivers = DoliRealtimePush::drivers();
if (!isset($drivers[$chosen])) {
	$chosen = 'mercure';
}
$driver = DoliRealtimePush::make($chosen);

print '<br><br>';
print load_fiche_titre($langs->trans('DoliRealtimeSetupPush'), '', '');
print '<span class="opacitymedium">'.$langs->trans('DoliRealtimeSetupPushIntro').'</span><br><br>';
print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'" autocomplete="off">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="savepush">';
print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans('Parameter').'</td><td>'.$langs->trans('Value').'</td></tr>';
print '<tr class="oddeven"><td class="titlefieldcreate">'.$langs->trans('DoliRealtimeSetupPushDriver').'</td><td><select name="push_driver" class="flat minwidth200">';
foreach ($drivers as $code => $desc) {
	print '<option value="'.dol_escape_htmltag($code).'"'.($code === $chosen ? ' selected' : '').'>'.dol_escape_htmltag($langs->trans($desc['label'])).'</option>';
}
print '</select>';
if (!empty($drivers[$chosen]['doc'])) {
	print ' <a href="'.dol_escape_htmltag($drivers[$chosen]['doc']).'" target="_blank" rel="noopener noreferrer">'.$langs->trans('DoliRealtimeDocumentation').'</a>';
}
print '</td></tr>';
if ($driver) {
	$values = DoliRealtimePush::values($driver);
	foreach ($driver->fields() as $key => $f) {
		$secret = $f['type'] === 'secret';
		$label = $langs->trans($f['label']);
		$help = empty($f['help']) ? '' : $langs->trans($f['help']);
		print '<tr class="oddeven"><td>'.(!empty($f['required']) ? '<span class="fieldrequired">'.$label.'</span>' : $label);
		print '</td><td>';
		if ($secret) {
			// Never shown again: left empty, the key saved is kept
			print '<input type="password" class="flat minwidth300" name="push_'.dol_escape_htmltag($key).'" value="" autocomplete="new-password" placeholder="'.dol_escape_htmltag($values[$key] !== '' ? $langs->trans('DoliRealtimePushSecretSaved') : '').'">';
		} else {
			print '<input type="text" class="flat minwidth300" name="push_'.dol_escape_htmltag($key).'" value="'.dol_escape_htmltag($values[$key]).'">';
		}
		if ($help !== '') {
			print '<br><span class="opacitymedium small">'.dol_escape_htmltag($help).'</span>';
		}
		print '</td></tr>';
	}
	$driver->configure($values, DoliRealtimePush::namespaceId());
	$state = !$driver->isConfigured() ? 'DoliRealtimePushStateMissing' : (DoliRealtimePush::isTested($driver, $values) ? 'DoliRealtimePushStateTested' : 'DoliRealtimePushStateNotTested');
	print '<tr class="oddeven"><td>'.$langs->trans('Status').'</td><td>'.$langs->trans($state).'</td></tr>';
	$last = DoliRealtimePush::lastError();
	if ($last) {
		print '<tr class="oddeven"><td>'.$langs->trans('DoliRealtimePushLastError').'</td><td><span class="error">'.dol_print_date($last['at'], 'dayhour').' : '.dol_escape_htmltag($last['message']).'</span></td></tr>';
	}
}
print '</table></div>';
print '<div class="center"><input type="submit" class="button button-save" value="'.$langs->trans('Save').'"></div>';
print '</form>';

if ($driver) {
	print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="testpush">';
	print '<div class="center"><input type="submit" class="button" value="'.$langs->trans('DoliRealtimePushTest').'"></div>';
	print '</form>';
	if ($pushTest !== null) {
		print '<div class="'.($pushTest['ok'] ? 'ok' : 'error').'">'.dol_escape_htmltag($pushTest['message']).'</div>';
	}
}
print '<span class="opacitymedium small">'.$langs->trans('DoliRealtimeSetupPushGuide').'</span>';

// Web Push (lot RT6a): state of the instance, subscriptions, and a test on this browser
require_once __DIR__.'/../class/dolirealtimewebpush.class.php';
print '<br><br>';
print load_fiche_titre($langs->trans('DoliRealtimeWebPush'), '', '');
print '<span class="opacitymedium">'.$langs->trans('DoliRealtimeWebPushIntro').'</span><br><br>';
$wpOk = DoliRealtimeWebPush::available();
$wpSubs = $db->getRows("SELECT module, COUNT(rowid) AS n FROM ".$db->prefix()."realtime_webpush_sub WHERE entity = ".((int) $conf->entity)." GROUP BY module ORDER BY module LIMIT 100");
$wpList = array();
foreach (is_array($wpSubs) ? $wpSubs : array() as $r) {
	$wpList[] = dol_escape_htmltag($r->module).' : '.((int) $r->n);
}
print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans('Parameter').'</td><td>'.$langs->trans('Value').'</td></tr>';
print '<tr class="oddeven"><td class="titlefieldcreate">'.$langs->trans('DoliRealtimeWebPushState').'</td><td>'.($wpOk ? img_picto('', 'tick').' '.$langs->trans('DoliRealtimeWebPushReady') : img_warning().' '.$langs->trans('DoliRealtimeWebPushMissing')).'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('DoliRealtimeWebPushSubscriptions').'</td><td>'.($wpList ? implode('<br>', $wpList) : '0').'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('DoliRealtimeWebPushTest').'</td><td>';
// Messages of the test, translated here (the script reads them from the attributes)
$wpMsg = '';
foreach (array('unsupported' => 'DoliRealtimeWebPushUnsupported', 'testing' => 'DoliRealtimeWebPushTesting', 'denied' => 'DoliRealtimeWebPushDenied', 'sent' => 'DoliRealtimeWebPushSent', 'refused' => 'DoliRealtimeWebPushRefused', 'error' => 'DoliRealtimeWebPushError') as $k => $key) {
	$wpMsg .= ' data-msg-'.$k.'="'.dol_escape_htmltag($langs->transnoentitiesnoconv($key, '%s', '%s')).'"';
}
print '<div id="realtime-webpush-test" data-sw="'.dol_escape_htmltag(dol_buildpath('/dolirealtime/js/webpush-test-sw.js', 1)).'" data-scope="'.dol_escape_htmltag(dol_buildpath('/dolirealtime/js/', 1)).'"'.$wpMsg.'>';
print '<button type="button" class="button smallpaddingimp"'.($wpOk ? '' : ' disabled').'>'.$langs->trans('DoliRealtimeWebPushTestButton').'</button> <span class="realtime-webpush-result opacitymedium"></span></div>';
print '<span class="opacitymedium small">'.$langs->trans('DoliRealtimeWebPushTestHelp').'</span>';
print '</td></tr>';
print '</table></div>';
// Trusted devices (lot RT6b): duration, and the devices of the entity, removed by the administrator
require_once __DIR__.'/../class/dolirealtimedevice.class.php';
print '<br><br>';
print load_fiche_titre($langs->trans('DoliRealtimeDevices'), '', '');
print '<span class="opacitymedium">'.$langs->trans('DoliRealtimeDevicesIntro').'</span><br><br>';
print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="savedevices">';
print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans('Parameter').'</td><td>'.$langs->trans('Value').'</td></tr>';
print '<tr class="oddeven"><td class="titlefieldcreate">'.$langs->trans('DoliRealtimeDevicesDays').'</td><td><select name="device_days" class="flat">';
foreach (array(0, 7, 30, 90) as $dd) {
	print '<option value="'.$dd.'"'.(DoliRealtimeDevice::days() === $dd ? ' selected' : '').'>'.($dd ? $langs->trans('DoliRealtimeDevicesDaysN', $dd) : $langs->trans('DoliRealtimeDevicesOff')).'</option>';
}
print '</select> <input type="submit" class="button smallpaddingimp" value="'.$langs->trans('Save').'"><br><span class="opacitymedium small">'.$langs->trans('DoliRealtimeDevicesDaysHelp').'</span></td></tr>';
print '</table></div></form>';
$devList = (new DoliRealtimeDevice($db))->listing(0);
print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans('User').'</td><td>'.$langs->trans('DoliRealtimeDevicesModule').'</td><td>'.$langs->trans('DoliRealtimeDevicesName').'</td><td>'.$langs->trans('DoliRealtimeDevicesLastUse').'</td><td></td></tr>';
if (!$devList) {
	print '<tr class="oddeven"><td colspan="5"><span class="opacitymedium">'.$langs->trans('DoliRealtimeDevicesNone').'</span></td></tr>';
}
foreach ($devList as $dv) {
	$du = new User($db);
	$du->fetch($dv['user']);
	print '<tr class="oddeven"><td>'.$du->getNomUrl(-1).'</td><td>'.dol_escape_htmltag($dv['module']).'</td><td>'.dol_escape_htmltag($dv['label']).'</td><td>'.dol_print_date($dv['used'], 'dayhour').' <span class="opacitymedium">'.dol_escape_htmltag($dv['ip']).'</span></td>';
	print '<td class="right"><a class="reposition" href="'.$_SERVER['PHP_SELF'].'?action=revokedevice&device='.$dv['id'].'&token='.newToken().'">'.img_picto($langs->trans('DoliRealtimeDevicesRevoke'), 'delete').'</a></td></tr>';
}
print '</table></div>';

$wpJs = dol_buildpath('/dolirealtime/js/webpush-admin.js', 0);
print '<script nonce="'.getNonce().'" defer src="'.dol_buildpath('/dolirealtime/js/webpush-admin.js', 1).'?v='.((int) @filemtime($wpJs)).'"></script>';

print dol_get_fiche_end();

llxFooter();
$db->close();
