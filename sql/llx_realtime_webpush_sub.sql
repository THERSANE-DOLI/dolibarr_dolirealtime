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

-- Subscriptions of the browsers to Web Push (lot RT6a): one per browser (or installed application) and per module,
-- for a user. endpoint_hash finds the row (the endpoint may be longer than an index allows).
CREATE TABLE llx_realtime_webpush_sub(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	fk_user integer NOT NULL,
	module varchar(32) NOT NULL,
	endpoint text NOT NULL,
	endpoint_hash varchar(64) NOT NULL,
	p256dh varchar(128) NOT NULL,
	auth varchar(64) NOT NULL,
	label varchar(128) DEFAULT NULL,
	params text,
	nb_fail integer DEFAULT 0 NOT NULL,
	datec datetime NOT NULL,
	date_last_ok datetime DEFAULT NULL,
	tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
