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
 * \file    lib/dolirealtime.lib.php
 * \ingroup dolirealtime
 * \brief   Functions of the setup pages of the module Real time
 */

/**
 * Tabs of the setup pages
 *
 * @return array<array{0:string,1:string,2:string}>
 */
function dolirealtimeAdminPrepareHead()
{
	global $langs, $conf;

	$langs->load('dolirealtime@dolirealtime');
	$h = 0;
	$head = array();
	$head[$h][0] = dol_buildpath('/dolirealtime/admin/setup.php', 1);
	$head[$h][1] = $langs->trans('Settings');
	$head[$h][2] = 'settings';
	$h++;
	$head[$h][0] = dol_buildpath('/dolirealtime/admin/documentation.php', 1);
	$head[$h][1] = $langs->trans('DoliRealtimeDocumentation');
	$head[$h][2] = 'documentation';
	$h++;
	complete_head_from_modules($conf, $langs, null, $head, $h, 'dolirealtime@dolirealtime');
	complete_head_from_modules($conf, $langs, null, $head, $h, 'dolirealtime@dolirealtime', 'remove');

	return $head;
}
