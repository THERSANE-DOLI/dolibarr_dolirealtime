-- Copyright (C) 2026	John BOTELLA
--
-- This program is free software: you can redistribute it and/or modify
-- it under the terms of the GNU General Public License as published by
-- the Free Software Foundation, either version 3 of the License, or
-- (at your option) any later version.
--
-- This program is distributed in the hope that it will be useful,
-- but WITHOUT ANY WARRANTY; without even the implied warranty of
-- MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
-- GNU General Public License for more details.
--
-- You should have received a copy of the GNU General Public License
-- along with this program.  If not, see https://www.gnu.org/licenses/.

-- Journal of the real time service: who must be told what, by numbers only (never a text, a name, an address).
-- One row per topic (personal topic user/<id> or shared topic <module>/<name>/<id>); the rows of one publication
-- share « pub » (one delivery by the push service). Written only when the mode is not « Standard »; kept 24 h.
-- Same table for the external module and the future core module.
CREATE TABLE llx_realtime_event(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	module varchar(32) NOT NULL,
	topic varchar(80) NOT NULL,
	type varchar(32) NOT NULL,
	pub varchar(16) DEFAULT NULL,
	data varchar(1000) DEFAULT NULL,
	fk_user_author integer DEFAULT 0 NOT NULL,
	origin varchar(32) DEFAULT NULL,
	datec datetime NOT NULL
) ENGINE=innodb;
