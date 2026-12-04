# REAL TIME FOR [DOLIBARR ERP & CRM](https://www.dolibarr.org)

Shared real time service: the other modules (presence on cards, messaging...) show within a few seconds what the
colleagues do, without reloading the page. On its own the module shows nothing.

- **Standard** mode: nothing changes, each module keeps its usual refresh.
- **Fast** mode: one tab per browser asks the light call `live.php` every few seconds (it does not start Dolibarr),
  and passes the events to the other tabs. A tab put to sleep by the browser loses this place to a visible tab
  after 90 seconds of silence.
- **Instant** mode: a push service (Mercure) delivers the events at once; `live.php` only catches up. One container
  can serve several Dolibarr, one hub per customer with its own keys: `dev/mercure/README.md`.
- Only numbers travel, never a content. Each user reads only his topics, filtered on the server by a signed token.

Requirements: Dolibarr 24 or more, or Dolibarr 18 to 23 with the module BackportDolContext. Full documentation for
administrators and developers: setup page, tab Documentation (`doc/`).

## Contract shared with a future core module

The module is written to the rules of the core so that it can become the core module `realtime` by a mechanical
rename. Until then both can be installed together without conflict: distinct identity (folder `dolirealtime`,
classes `DoliRealtime*`, constant `MAIN_MODULE_DOLIREALTIME`), shared contract:

- `module_parts['realtime']` pointing to `lib/realtime_api.lib.php`, with the functions `realtimeIsActive()`,
  `realtimePublish()`, `realtimeSignal()`, `realtimeClientConfig()`, `realtimeFlush()` (scripts that run for long),
  and for Web Push `realtimeWebPushAvailable()`,
  `realtimeWebPushSend()`, and for the trusted devices `realtimeDevices()` (class `DoliRealtimeDevice`: `login()`,
  `pairStart()`, `pairState()`, `pairAnswer()`, `pairRequest()`, `pairClaim()`, `listing()`, `revoke*()`);
- the JS tools `Dolibarr.tools.realtime` and `Dolibarr.tools.webpush`, the context vars `realtime.*` and `webpush.*`;
- the hooks `realtimeTopics` and `realtimePushDrivers` (context `realtime`);
- the settings `REALTIME_*` (Web Push: `REALTIME_WEBPUSH_PUBLIC`, `REALTIME_WEBPUSH_PRIVATE` encrypted), the tables
  `llx_realtime_event`, `llx_realtime_webpush_sub`, `llx_realtime_device` and `llx_realtime_pairing`.

## Trusted devices for a module

A phone paired by QR code opens one module without any session of Dolibarr (the rules are written at the top of
`class/dolirealtimedevice.class.php`). The module: reads the cookie BEFORE main.inc.php
(`DoliRealtimeDevice::readCookie()`: entity in `DOLENTITY`, `NOLOGIN`, `NOSESSION`) in its few entry files only,
calls `realtimeDevices()->login('mymodule', $rightCallback)` right after, sends back `->newCookie` with
`DoliRealtimeDevice::sendCookie()` (path = its folder), and on every write checks `DoliRealtimeDevice::sameOrigin()`
plus a header of its own instead of the CSRF token. Pairing runs on the computer (session) with `pairStart()`,
`pairState()`, `pairAnswer()`, and on the phone with `pairRequest()` and `pairClaim()`.

## Web Push for a module

Notifications of the system with the page closed, sent by the instance itself (VAPID keys made at the activation,
content encrypted for each browser by `aes128gcm`, RFC 8291), without any library or account.

1. The service worker of the module imports the handler: `importScripts(<Dolibarr.tools.webpush.workerScript>)`
   (it shows `title`, `body`, `tag`, opens `url` on a click, puts `count` on the icon).
2. A click of the user subscribes this browser for the module:
   `await Dolibarr.tools.webpush.subscribe(registration, 'mymodule', {settings of this device})`; `state()`,
   `unsubscribe()` and `test()` too.
3. The server sends, after its own checks of rights:
   `realtimeWebPushSend('mymodule', $userIds, array('title' => ..., 'body' => ..., 'tag' => ..., 'url' => ...),
   array('topic' => ..., 'filter' => function ($sub) { /* $sub->params: settings of this device */ }))`.

Answers 404 / 410 of a push service remove the subscription; other failures are counted, removed after 10.

When the core module `realtime` is enabled, this module does nothing any more and its activation is refused.

## Tests

```shell
cd test/phpunit
DOLI_TEST_DB=dolibarr_v24 phpunit -c phpunit.xml    # test databases only
```

The tests of the shared hub run when the container is started (`dev/mercure/hub.sh start`), skipped otherwise.

## Licenses

GPLv3 or (at your option) any later version. See file COPYING for more information.
