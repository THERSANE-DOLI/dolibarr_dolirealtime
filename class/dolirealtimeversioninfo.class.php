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
 * \file    dolirealtime/class/dolirealtimeversioninfo.class.php
 * \ingroup dolirealtime
 * \brief   Version block of the setup page: installed version, last one published, page of the module, releases
 */

/**
 * Version of the module and where to find the next ones (same file in each module of TechSane, but its names).
 *
 * The last version published is the latest GitHub release, given by the site techsane.fr
 * (api/download.php?module=dolirealtime&info, kept 10 minutes there). Asked only when an administrator opens the setup
 * page, by the browser after the page is shown (a slow site never delays it), then kept a day in a constant
 * (an hour after a failure). Nothing is sent but the name of the module. The hidden constant
 * TECHSANE_VERSION_CHECK_OFF = 1 stops the call for every module of TechSane.
 */
class DoliRealtimeVersionInfo
{
	/** Module id on techsane.fr and in the name of the zip */
	const MODULE = 'dolirealtime';
	/** GitHub repository */
	const REPO = 'THERSANE-DOLI/dolibarr_dolirealtime';
	/** Constant holding the last answer (JSON: v, at, ok) */
	const CACHE = 'REALTIME_LAST_VERSION';
	const SITE = 'https://techsane.fr';
	const TTL = 86400;
	const TTL_FAIL = 3600;

	/**
	 * Page of the module on techsane.fr, in the language of the user when the site has it
	 *
	 * @param	Translate	$langs	Languages
	 * @return	string				URL
	 */
	public static function pageUrl($langs)
	{
		$l = substr((string) $langs->defaultlang, 0, 2);
		return self::SITE.(in_array($l, array('en', 'de', 'it', 'es'), true) ? '/'.$l : '').'/modules/'.self::MODULE.'.html';
	}

	/**
	 * Last answer kept, null when none or too old
	 *
	 * @return	array{v:string,at:int,ok:int}|null
	 */
	public static function cached()
	{
		$c = json_decode(getDolGlobalString(self::CACHE), true);
		if (!is_array($c) || !isset($c['at'], $c['v'], $c['ok'])) {
			return null;
		}
		$ttl = $c['ok'] ? self::TTL : self::TTL_FAIL;
		return ((int) $c['at'] + $ttl > dol_now()) ? array('v' => (string) $c['v'], 'at' => (int) $c['at'], 'ok' => (int) $c['ok']) : null;
	}

	/**
	 * Ask the site for the last version published, and keep the answer
	 *
	 * @param	DoliDB	$db		Database
	 * @return	array{v:string,at:int,ok:int}
	 */
	public static function refresh($db)
	{
		require_once DOL_DOCUMENT_ROOT.'/core/lib/geturl.lib.php';
		require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
		$res = getURLContent(self::SITE.'/api/download.php?module='.self::MODULE.'&info', 'GET', '', 1, array(), array('https'));
		$v = '';
		$ok = 0;
		if (is_array($res) && (int) ($res['http_code'] ?? 0) === 200) {
			$j = json_decode((string) ($res['content'] ?? ''), true);
			$ok = 1;
			if (is_array($j) && isset($j['version']) && preg_match('/^\d+\.\d+\.\d+$/', (string) $j['version'])) {
				$v = (string) $j['version'];
			}
		} elseif (is_array($res) && (int) ($res['http_code'] ?? 0) === 404) {
			// Answered, but nothing published yet
			$ok = 1;
		}
		$c = array('v' => $v, 'at' => (int) dol_now(), 'ok' => $ok);
		dolibarr_set_const($db, self::CACHE, json_encode($c), 'chaine', 0, '', 0);
		return $c;
	}

	/**
	 * State of the installed version beside the last one published (HTML)
	 *
	 * @param	Translate	$langs		Languages
	 * @param	string		$installed	Version of the descriptor
	 * @param	array{v:string,at:int,ok:int}	$c	Last answer
	 * @return	string
	 */
	public static function stateHtml($langs, $installed, $c)
	{
		if (!$c['ok']) {
			return '<span class="opacitymedium">'.$langs->trans('TechSaneVersionUnknown').'</span>';
		}
		if ($c['v'] === '') {
			return '<span class="opacitymedium">'.$langs->trans('TechSaneVersionNone').'</span>';
		}
		$cmp = version_compare($installed, $c['v']);
		if ($cmp === 0) {
			return '<span class="ok">'.img_picto('', 'fa-check', 'class="pictofixedwidth"').$langs->trans('TechSaneVersionUpToDate').'</span>';
		}
		if ($cmp > 0) {
			return '<span class="opacitymedium">'.$langs->trans('TechSaneVersionAhead', dol_escape_htmltag($c['v'])).'</span>';
		}
		$tag = 'https://github.com/'.self::REPO.'/releases/tag/v'.rawurlencode($c['v']);
		return '<span class="warning">'.img_picto('', 'fa-arrow-circle-up', 'class="pictofixedwidth"').$langs->trans('TechSaneVersionAvailable', dol_escape_htmltag($c['v'])).'</span>'
			.' &nbsp; <a href="'.dol_escape_htmltag($tag).'" target="_blank" rel="noopener noreferrer">'.$langs->trans('TechSaneVersionWhatsNew').'</a>'
			.' &nbsp; <a href="'.dol_escape_htmltag(self::SITE.'/api/download.php?module='.self::MODULE).'" rel="noopener noreferrer">'.img_picto('', 'fa-download', 'class="pictofixedwidth"').$langs->trans('TechSaneVersionDownload').'</a>';
	}

	/**
	 * Answer of action=versioncheck of the setup page (administrators only, checked by the page): asks the site when
	 * the answer kept is too old, gives the state as HTML
	 *
	 * @param	DoliDB		$db			Database
	 * @param	Translate	$langs		Languages
	 * @param	string		$installed	Version of the descriptor
	 * @return	void
	 */
	public static function ajax($db, $langs, $installed)
	{
		$langs->load('dolirealtime@dolirealtime');
		$c = getDolGlobalInt('TECHSANE_VERSION_CHECK_OFF') ? array('v' => '', 'at' => 0, 'ok' => 0) : (self::cached() ?: self::refresh($db));
		top_httphead('application/json');
		echo json_encode(array('html' => self::stateHtml($langs, $installed, $c)));
	}

	/**
	 * Block at the top of the setup page
	 *
	 * @param	DoliDB		$db			Database
	 * @param	Translate	$langs		Languages
	 * @param	string		$title		Name of the module
	 * @param	string		$installed	Version of the descriptor
	 * @param	string		$checkUrl	Setup page answering action=versioncheck
	 * @return	string					HTML
	 */
	public static function blockHtml($db, $langs, $title, $installed, $checkUrl)
	{
		$langs->load('dolirealtime@dolirealtime');
		$off = getDolGlobalInt('TECHSANE_VERSION_CHECK_OFF');
		$c = $off ? null : self::cached();
		$out = '<div class="techsane-version info clearboth" style="display: flex; flex-wrap: wrap; align-items: center; gap: 4px 18px;">';
		$out .= '<span><strong>'.dol_escape_htmltag($title.' '.$installed).'</strong></span>';
		if (!$off) {
			$attr = $c ? '' : ' data-techsane-check="'.dol_escape_htmltag($checkUrl).'"';
			$out .= '<span class="techsane-version-state"'.$attr.'>'.($c ? self::stateHtml($langs, $installed, $c) : '<span class="opacitymedium">'.$langs->trans('TechSaneVersionChecking').'</span>').'</span>';
		}
		$out .= '<span style="margin-left: auto;">';
		$out .= '<a href="'.dol_escape_htmltag(self::pageUrl($langs)).'" target="_blank" rel="noopener">'.img_picto('', 'fa-book-open', 'class="pictofixedwidth"').$langs->trans('TechSaneVersionModulePage').'</a>';
		$out .= ' &nbsp; <a href="'.dol_escape_htmltag('https://github.com/'.self::REPO.'/releases').'" target="_blank" rel="noopener noreferrer">'.img_picto('', 'fa-tags', 'class="pictofixedwidth"').$langs->trans('TechSaneVersionReleases').'</a>';
		$out .= '</span>';
		$out .= '<span class="opacitymedium small" style="flex-basis: 100%;">'.str_replace('@TS@', '<a href="'.self::SITE.'/" target="_blank" rel="noopener">TechSane</a>', $langs->trans('TechSaneVersionBy', '@TS@')).'</span>';
		$out .= '</div>';
		if (!$off && !$c) {
			// Asked after the page is shown; the answer is HTML built by the server
			$out .= '<script>document.addEventListener("DOMContentLoaded", function () {'
				.'document.querySelectorAll("[data-techsane-check]").forEach(function (el) {'
				.'fetch(el.getAttribute("data-techsane-check"), { credentials: "same-origin" })'
				.'.then(function (r) { return r.json(); })'
				.'.then(function (d) { el.innerHTML = d.html; })'
				.'.catch(function () { el.textContent = ""; });'
				.'});'
				.'});</script>';
		}
		return $out;
	}
}
