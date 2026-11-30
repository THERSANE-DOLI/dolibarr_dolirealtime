# REAL TIME FOR [DOLIBARR ERP & CRM](https://www.dolibarr.org)

Shared real time service: the other modules (presence on cards, messaging...) show within a few seconds what the
colleagues do, without reloading the page. On its own the module shows nothing.

- **Standard** mode: nothing changes, each module keeps its usual refresh.
- **Fast** mode: one tab per browser asks the light call `live.php` every few seconds (it does not start Dolibarr),
  and passes the events to the other tabs.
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
  `realtimePublish()`, `realtimeSignal()`, `realtimeClientConfig()`, and for Web Push `realtimeWebPushAvailable()`,
  `realtimeWebPushSend()`;
- the JS tools `Dolibarr.tools.realtime` and `Dolibarr.tools.webpush`, the context vars `realtime.*` and `webpush.*`;
- the hooks `realtimeTopics` and `realtimePushDrivers` (context `realtime`);
- the settings `REALTIME_*` (Web Push: `REALTIME_WEBPUSH_PUBLIC`, `REALTIME_WEBPUSH_PRIVATE` encrypted), the tables
  `llx_realtime_event` and `llx_realtime_webpush_sub`.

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
