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

-- Pairing of a device by QR code (lot RT6b): token of one use, 5 minutes, bound to the user who showed it.
-- The phone that asks gets a claim secret (only its hash here): only that phone receives the device, after the user
-- accepted on his computer.
CREATE TABLE llx_realtime_pairing(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	fk_user integer NOT NULL,
	module varchar(32) NOT NULL,
	token_hash varchar(64) NOT NULL,
	claim_hash varchar(64) DEFAULT NULL,
	label varchar(128) DEFAULT NULL,
	ua_family varchar(64) DEFAULT NULL,
	ip_request varchar(64) DEFAULT NULL,
	state varchar(16) DEFAULT 'pending' NOT NULL,
	datec datetime NOT NULL,
	date_expire datetime NOT NULL,
	date_request datetime DEFAULT NULL
) ENGINE=innodb;
