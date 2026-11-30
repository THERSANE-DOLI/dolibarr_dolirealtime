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
 * \file    class/dolirealtimewebpush.class.php
 * \ingroup dolirealtime
 * \brief   Web Push: notifications of the system, the application or the browser being closed (lot RT6a)
 */

require_once DOL_DOCUMENT_ROOT.'/core/lib/geturl.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/security.lib.php';

/**
 * Standard Web Push, without any account at Google, Apple or Mozilla, and without any library (John, 2026-11-30):
 * - VAPID (RFC 8292): a key pair P-256 of the instance, made once, never made again (the subscriptions would all fall);
 *   the private key stored encrypted (dolEncrypt);
 * - content encrypted for the browser (RFC 8291, « aes128gcm », RFC 8188): ECDH P-256, HMAC-SHA-256, AES-128-GCM;
 * - sent by HTTPS to the push service of the browser (endpoint of its subscription).
 * The push service sees when a notification passes, never what it says.
 *
 * A subscription is made by a browser (or an installed application) for one module (code), for one user. Answer
 * 404 or 410 of the push service: the subscription is gone, removed here. Other failures: counted, removed after 10.
 */
class DoliRealtimeWebPush
{
	/** Prefix of the public key P-256 in a SubjectPublicKeyInfo (DER) */
	const SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

	/** Size of a record (RFC 8188) */
	const RECORD_SIZE = 4096;

	/** Failures in a row before a subscription is removed */
	const MAX_FAILS = 10;

	/** Payload at most, in bytes (push services accept 4096 bytes of encrypted body) */
	const MAX_PAYLOAD = 3000;

	/** @var DoliDB */
	protected $db;

	/** @var string */
	public $error = '';

	/** @var array<int,array{status:int,endpoint:string}> Answers of the last send() (tests, diagnostics) */
	public $answers = array();

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	// ---------- Encodings ----------

	/**
	 * @param string $bin Binary
	 * @return string     Base64 for URLs, without padding
	 */
	public static function b64u($bin)
	{
		return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
	}

	/**
	 * @param string $txt Base64 for URLs (with or without padding)
	 * @return string     Binary ('' when invalid)
	 */
	public static function unb64u($txt)
	{
		$txt = strtr(trim((string) $txt), '-_', '+/');
		$bin = base64_decode($txt.str_repeat('=', (4 - strlen($txt) % 4) % 4), true);

		return $bin === false ? '' : $bin;
	}

	/**
	 * @param string $point Public key P-256, uncompressed point (65 bytes, 0x04 || X || Y)
	 * @return string       PEM of the key
	 */
	public static function publicPem($point)
	{
		$der = hex2bin(self::SPKI_PREFIX).$point;

		return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
	}

	/**
	 * @param string $d     Private scalar (32 bytes)
	 * @param string $point Public key, uncompressed point (65 bytes)
	 * @return string       PEM of the private key (SEC 1, « EC PRIVATE KEY »)
	 */
	public static function privatePem($d, $point)
	{
		$der = hex2bin('30770201010420').$d.hex2bin('a00a06082a8648ce3d030107a144034200').$point;

		return "-----BEGIN EC PRIVATE KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END EC PRIVATE KEY-----\n";
	}

	/**
	 * @param resource|OpenSSLAsymmetricKey $key Key P-256
	 * @return string                             Its public key, uncompressed point (65 bytes)
	 */
	public static function point($key)
	{
		$d = openssl_pkey_get_details($key);

		return "\x04".str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT).str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
	}

	// ---------- Keys of the instance (VAPID) ----------

	/**
	 * Make the key pair of the instance when missing (activation of the module). Never replaced: every subscription
	 * of every browser is bound to it.
	 *
	 * @return int 1 made, 0 already there, -1 on error
	 */
	public function ensureKeys()
	{
		if (getDolGlobalString('REALTIME_WEBPUSH_PUBLIC') !== '' && getDolGlobalString('REALTIME_WEBPUSH_PRIVATE') !== '') {
			return 0;
		}
		$key = openssl_pkey_new(array('private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'));
		if (!$key) {
			$this->error = 'openssl';
			return -1;
		}
		$d = openssl_pkey_get_details($key);
		$private = str_pad($d['ec']['d'], 32, "\0", STR_PAD_LEFT);
		$ok = dolibarr_set_const($this->db, 'REALTIME_WEBPUSH_PUBLIC', self::b64u(self::point($key)), 'chaine', 0, '', 0) > 0
			&& dolibarr_set_const($this->db, 'REALTIME_WEBPUSH_PRIVATE', dolEncrypt(self::b64u($private)), 'chaine', 0, '', 0) > 0;

		return $ok ? 1 : -1;
	}

	/**
	 * @return string Public key of the instance (base64url), given to the browsers to subscribe; '' when missing
	 */
	public static function publicKey()
	{
		return getDolGlobalString('REALTIME_WEBPUSH_PUBLIC');
	}

	/**
	 * @return bool Web Push can be used: keys made, PHP with openssl and curl
	 */
	public static function available()
	{
		return self::publicKey() !== '' && getDolGlobalString('REALTIME_WEBPUSH_PRIVATE') !== '' && function_exists('openssl_pkey_derive') && function_exists('curl_init');
	}

	/**
	 * @return string Contact given to the push services (VAPID « sub »): mail of the company, else the address of Dolibarr
	 */
	public static function subject()
	{
		global $dolibarr_main_url_root;

		$mail = getDolGlobalString('MAIN_INFO_SOCIETE_MAIL');
		if ($mail !== '' && isValidEmail($mail)) {
			return 'mailto:'.$mail;
		}
		$root = (string) $dolibarr_main_url_root;

		return preg_match('#^https://#', $root) ? $root : 'mailto:webpush@localhost';
	}

	/**
	 * Header Authorization of VAPID for a push service: JWT ES256 signed with the private key of the instance
	 *
	 * @param string $endpoint Address of the subscription
	 * @param int    $now      Time (tests)
	 * @return string          Value of the header Authorization, '' on error
	 */
	public function vapidHeader($endpoint, $now = 0)
	{
		$now = $now ?: dol_now();
		$parts = parse_url($endpoint);
		if (empty($parts['scheme']) || empty($parts['host'])) {
			return '';
		}
		$aud = $parts['scheme'].'://'.$parts['host'].(!empty($parts['port']) ? ':'.$parts['port'] : '');
		$head = self::b64u(json_encode(array('typ' => 'JWT', 'alg' => 'ES256')));
		$claims = self::b64u(json_encode(array('aud' => $aud, 'exp' => $now + 12 * 3600, 'sub' => self::subject())));
		$public = self::unb64u(self::publicKey());
		$private = self::unb64u(dolDecrypt(getDolGlobalString('REALTIME_WEBPUSH_PRIVATE')));
		if (strlen($public) !== 65 || strlen($private) !== 32) {
			return '';
		}
		$sig = '';
		if (!openssl_sign($head.'.'.$claims, $sig, self::privatePem($private, $public), OPENSSL_ALGO_SHA256)) {
			return '';
		}

		return 'vapid t='.$head.'.'.$claims.'.'.self::b64u(self::derToRaw($sig)).', k='.self::publicKey();
	}

	/**
	 * Signature ECDSA of openssl (DER) to the form of JWT (R || S, 64 bytes)
	 *
	 * @param string $der Signature DER
	 * @return string     R || S
	 */
	public static function derToRaw($der)
	{
		$pos = 2;
		if (ord($der[1]) & 0x80) {
			$pos += ord($der[1]) & 0x7f;
		}
		$out = '';
		for ($i = 0; $i < 2; $i++) {
			$len = ord($der[$pos + 1]);
			$int = substr($der, $pos + 2, $len);
			$out .= str_pad(ltrim($int, "\0"), 32, "\0", STR_PAD_LEFT);
			$pos += 2 + $len;
		}

		return $out;
	}

	// ---------- Encryption (RFC 8291) ----------

	/**
	 * Encrypt a message for one subscription
	 *
	 * @param string      $payload   Message (JSON)
	 * @param string      $uaPublic  Key p256dh of the subscription (65 bytes)
	 * @param string      $authSecret Secret auth of the subscription (16 bytes)
	 * @param string|null $salt      16 bytes (tests), random otherwise
	 * @param string|null $asPrivate Private scalar of the key of this message (tests), new otherwise
	 * @return string                Body to send, '' on error
	 */
	public static function encrypt($payload, $uaPublic, $authSecret, $salt = null, $asPrivate = null)
	{
		if (strlen($uaPublic) !== 65 || $uaPublic[0] !== "\x04" || strlen($authSecret) !== 16) {
			return '';
		}
		if ($asPrivate !== null) {
			$key = openssl_pkey_get_private(self::privatePem($asPrivate, self::pointOf($asPrivate)));
		} else {
			$key = openssl_pkey_new(array('private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'));
		}
		if (!$key) {
			return '';
		}
		$asPublic = self::point($key);
		$shared = openssl_pkey_derive(openssl_pkey_get_public(self::publicPem($uaPublic)), $key, 32);
		if ($shared === false || strlen($shared) !== 32) {
			return '';
		}
		$salt = $salt !== null ? $salt : random_bytes(16);
		// Key derivation of the RFC 8291 (§3.4), then the content encryption key and nonce of the RFC 8188 (§2.2)
		$prkKey = hash_hmac('sha256', $shared, $authSecret, true);
		$ikm = hash_hmac('sha256', "WebPush: info\0".$uaPublic.$asPublic."\x01", $prkKey, true);
		$prk = hash_hmac('sha256', $ikm, $salt, true);
		$cek = substr(hash_hmac('sha256', "Content-Encoding: aes128gcm\0\x01", $prk, true), 0, 16);
		$nonce = substr(hash_hmac('sha256', "Content-Encoding: nonce\0\x01", $prk, true), 0, 12);
		$tag = '';
		// One record: the message, then the delimiter of the last record
		$cipher = openssl_encrypt($payload."\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
		if ($cipher === false) {
			return '';
		}

		return $salt.pack('N', self::RECORD_SIZE).chr(65).$asPublic.$cipher.$tag;
	}

	/**
	 * Public key of a private scalar P-256 (tests: the key of a message given by the RFC)
	 *
	 * @param string $d Private scalar (32 bytes)
	 * @return string   Uncompressed point (65 bytes), '' when openssl cannot tell
	 */
	public static function pointOf($d)
	{
		// openssl derives the public key when a private key in PKCS#8 has no public part
		$der = hex2bin('3041020100301306072a8648ce3d020106082a8648ce3d030107042730250201010420').$d;
		$key = openssl_pkey_get_private("-----BEGIN PRIVATE KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PRIVATE KEY-----\n");

		return $key ? self::point($key) : '';
	}

	/**
	 * Decrypt a body (the side of the browser: tests only)
	 *
	 * @param string $body       Body received
	 * @param string $uaPrivate  Private scalar of the subscription (32 bytes)
	 * @param string $uaPublic   Public key of the subscription (65 bytes)
	 * @param string $authSecret Secret auth (16 bytes)
	 * @return string            Message, '' on error
	 */
	public static function decrypt($body, $uaPrivate, $uaPublic, $authSecret)
	{
		$salt = substr($body, 0, 16);
		$idlen = ord($body[20]);
		$asPublic = substr($body, 21, $idlen);
		$cipher = substr($body, 21 + $idlen);
		$key = openssl_pkey_get_private(self::privatePem($uaPrivate, $uaPublic));
		$shared = openssl_pkey_derive(openssl_pkey_get_public(self::publicPem($asPublic)), $key, 32);
		if ($shared === false) {
			return '';
		}
		$prkKey = hash_hmac('sha256', $shared, $authSecret, true);
		$ikm = hash_hmac('sha256', "WebPush: info\0".$uaPublic.$asPublic."\x01", $prkKey, true);
		$prk = hash_hmac('sha256', $ikm, $salt, true);
		$cek = substr(hash_hmac('sha256', "Content-Encoding: aes128gcm\0\x01", $prk, true), 0, 16);
		$nonce = substr(hash_hmac('sha256', "Content-Encoding: nonce\0\x01", $prk, true), 0, 12);
		$plain = openssl_decrypt(substr($cipher, 0, -16), 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, substr($cipher, -16));
		if ($plain === false) {
			return '';
		}

		return (string) preg_replace('/\x02\x00*$/', '', $plain);
	}

	// ---------- Subscriptions ----------

	/**
	 * Save the subscription of a browser for a module and a user (the same browser again: updated)
	 *
	 * @param User   $user     User
	 * @param string $module   Code of the module ([a-z0-9_]{1,32})
	 * @param string $endpoint Address given by the browser (https)
	 * @param string $p256dh   Key of the browser (base64url)
	 * @param string $auth     Secret of the browser (base64url)
	 * @param string $label    Name of the device (browser and system)
	 * @param string $params   Settings of the module for this device (JSON, checked by the module)
	 * @return int             Id of the subscription, < 0 on error
	 */
	public function subscribe(User $user, $module, $endpoint, $p256dh, $auth, $label = '', $params = '')
	{
		global $conf;

		$this->error = '';
		if (!preg_match('/^[a-z0-9_]{1,32}$/', (string) $module) || !self::validEndpoint($endpoint)) {
			$this->error = 'bad_value';
			return -1;
		}
		if (strlen(self::unb64u($p256dh)) !== 65 || strlen(self::unb64u($auth)) !== 16) {
			$this->error = 'bad_key';
			return -1;
		}
		$p = $this->db->prefix();
		$hash = hash('sha256', $endpoint);
		$now = "'".$this->db->idate(dol_now())."'";
		$row = $this->db->getRow("SELECT rowid FROM ".$p."realtime_webpush_sub WHERE endpoint_hash = '".$this->db->escape($hash)."'");
		$label = dol_trunc(trim((string) $label), 120, 'right', 'UTF-8', 1);
		if (is_object($row)) {
			// The browser of another user before (a shared computer): it is his now
			$ok = $this->db->query("UPDATE ".$p."realtime_webpush_sub SET entity = ".((int) $conf->entity).", fk_user = ".((int) $user->id).", module = '".$this->db->escape($module)."', p256dh = '".$this->db->escape($p256dh)."', auth = '".$this->db->escape($auth)."', label = '".$this->db->escape($label)."', params = '".$this->db->escape((string) $params)."', nb_fail = 0, date_last_ok = ".$now." WHERE rowid = ".((int) $row->rowid));
			return $ok ? (int) $row->rowid : -1;
		}
		$ok = $this->db->query("INSERT INTO ".$p."realtime_webpush_sub (entity, fk_user, module, endpoint, endpoint_hash, p256dh, auth, label, params, datec, date_last_ok) VALUES ("
			.((int) $conf->entity).", ".((int) $user->id).", '".$this->db->escape($module)."', '".$this->db->escape($endpoint)."', '".$this->db->escape($hash)."', '".$this->db->escape($p256dh)."', '".$this->db->escape($auth)."', '".$this->db->escape($label)."', '".$this->db->escape((string) $params)."', ".$now.", ".$now.")");
		if (!$ok) {
			$this->error = 'sql';
			return -1;
		}

		return (int) $this->db->last_insert_id($p.'realtime_webpush_sub');
	}

	/**
	 * @param User   $user     User
	 * @param string $endpoint Address of the subscription
	 * @return bool
	 */
	public function unsubscribe(User $user, $endpoint)
	{
		return (bool) $this->db->query("DELETE FROM ".$this->db->prefix()."realtime_webpush_sub WHERE endpoint_hash = '".$this->db->escape(hash('sha256', (string) $endpoint))."' AND fk_user = ".((int) $user->id));
	}

	/**
	 * @param User   $user     User
	 * @param string $endpoint Address of a subscription
	 * @return object|null     His subscription of this browser (rowid, module, params, label)
	 */
	public function subscriptionOf(User $user, $endpoint)
	{
		$row = $this->db->getRow("SELECT rowid, module, params, label, datec FROM ".$this->db->prefix()."realtime_webpush_sub WHERE endpoint_hash = '".$this->db->escape(hash('sha256', (string) $endpoint))."' AND fk_user = ".((int) $user->id));

		return is_object($row) ? $row : null;
	}

	/**
	 * The address of a subscription is a push service in HTTPS, never a local address (no request of the server to
	 * itself or to the local network)
	 *
	 * @param string $endpoint Address
	 * @return bool
	 */
	public static function validEndpoint($endpoint)
	{
		$endpoint = (string) $endpoint;
		if (strlen($endpoint) > 1000 || !preg_match('#^https://[a-z0-9.-]+(:\d+)?/#i', $endpoint)) {
			return false;
		}
		$host = (string) parse_url($endpoint, PHP_URL_HOST);

		return !preg_match('/^(localhost|127\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.|\[)/i', $host) && strpos($host, '.') !== false;
	}

	// ---------- Sending ----------

	/**
	 * Send a notification to the subscriptions of some users for a module
	 *
	 * @param string              $module  Code of the module
	 * @param int[]               $userIds Users
	 * @param array<string,mixed> $payload Message for the service worker of the module (title, body, tag, url...)
	 * @param array<string,mixed> $options ttl (seconds, 3600), urgency (very-low, low, normal, high), topic
	 *                                     (32 characters base64url at most: replaces a message not yet delivered),
	 *                                     filter (callable(object $sub): bool, the settings of each device)
	 * @return int                         Notifications accepted by the push services, < 0 on error
	 */
	public function send($module, array $userIds, array $payload, array $options = array())
	{
		global $conf;

		$this->answers = array();
		$ids = array_values(array_unique(array_filter(array_map('intval', $userIds))));
		if (!$ids || !self::available()) {
			return 0;
		}
		$json = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		if (strlen($json) > self::MAX_PAYLOAD) {
			$this->error = 'too_long';
			return -1;
		}
		$subs = $this->db->getRows("SELECT rowid, fk_user, endpoint, p256dh, auth, params FROM ".$this->db->prefix()."realtime_webpush_sub"
			." WHERE module = '".$this->db->escape($module)."' AND entity = ".((int) $conf->entity)." AND fk_user IN (".implode(',', $ids).") LIMIT 1000");
		$sent = 0;
		foreach (is_array($subs) ? $subs : array() as $sub) {
			if (!empty($options['filter']) && is_callable($options['filter']) && !call_user_func($options['filter'], $sub)) {
				continue;
			}
			$body = self::encrypt($json, self::unb64u($sub->p256dh), self::unb64u($sub->auth));
			$vapid = $this->vapidHeader($sub->endpoint);
			if ($body === '' || $vapid === '') {
				continue;
			}
			$headers = array(
				'Content-Type: application/octet-stream',
				'Content-Encoding: aes128gcm',
				'TTL: '.max(0, (int) (isset($options['ttl']) ? $options['ttl'] : 3600)),
				'Urgency: '.(isset($options['urgency']) && in_array($options['urgency'], array('very-low', 'low', 'normal', 'high'), true) ? $options['urgency'] : 'normal'),
				'Authorization: '.$vapid,
			);
			if (!empty($options['topic']) && preg_match('/^[A-Za-z0-9_-]{1,32}$/', (string) $options['topic'])) {
				$headers[] = 'Topic: '.$options['topic'];
			}
			$status = $this->post($sub->endpoint, $body, $headers);
			$this->answers[] = array('status' => $status, 'endpoint' => (string) parse_url($sub->endpoint, PHP_URL_HOST));
			$this->after((int) $sub->rowid, $status);
			if ($status >= 200 && $status < 300) {
				$sent++;
			}
		}

		return $sent;
	}

	/**
	 * @param string   $url     Endpoint
	 * @param string   $body    Encrypted body
	 * @param string[] $headers Headers
	 * @return int              HTTP status, 0 when not reached
	 */
	protected function post($url, $body, array $headers)
	{
		// getURLContent() of Dolibarr: its checks of the address, no local host (the endpoint is a push service)
		$res = getURLContent($url, 'POSTALREADYFORMATED', $body, 0, $headers, array('https'), 0);

		return isset($res['http_code']) ? (int) $res['http_code'] : 0;
	}

	/**
	 * What the answer of a push service says of the subscription
	 *
	 * @param int $id     Subscription
	 * @param int $status HTTP status
	 * @return void
	 */
	protected function after($id, $status)
	{
		$p = $this->db->prefix();
		if ($status >= 200 && $status < 300) {
			$this->db->query("UPDATE ".$p."realtime_webpush_sub SET nb_fail = 0, date_last_ok = '".$this->db->idate(dol_now())."' WHERE rowid = ".((int) $id));
		} elseif ($status === 404 || $status === 410) {
			// Unsubscribed by the browser, or expired
			$this->db->query("DELETE FROM ".$p."realtime_webpush_sub WHERE rowid = ".((int) $id));
		} else {
			$this->db->query("UPDATE ".$p."realtime_webpush_sub SET nb_fail = nb_fail + 1 WHERE rowid = ".((int) $id));
			$this->db->query("DELETE FROM ".$p."realtime_webpush_sub WHERE rowid = ".((int) $id)." AND nb_fail >= ".self::MAX_FAILS);
		}
	}
}
