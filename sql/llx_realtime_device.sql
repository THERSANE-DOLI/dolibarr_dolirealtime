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

-- Trusted devices (lot RT6b): a phone paired by QR code, that opens ONE module without any session of Dolibarr.
-- The validator is never stored: its SHA-256 only (and the one before, to tell a race from a stolen cookie).
CREATE TABLE llx_realtime_device(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	fk_user integer NOT NULL,
	module varchar(32) NOT NULL,
	selector varchar(32) NOT NULL,
	validator_hash varchar(64) NOT NULL,
	prev_validator_hash varchar(64) DEFAULT NULL,
	date_rotated datetime NOT NULL,
	label varchar(128) DEFAULT NULL,
	ua_family varchar(64) DEFAULT NULL,
	pass_fingerprint varchar(64) NOT NULL,
	datec datetime NOT NULL,
	date_last_use datetime NOT NULL,
	date_expire_abs datetime NOT NULL,
	ip_last varchar(64) DEFAULT NULL,
	date_revoked datetime DEFAULT NULL,
	revoke_reason varchar(16) DEFAULT NULL,
	fk_pairing integer DEFAULT NULL
) ENGINE=innodb;
