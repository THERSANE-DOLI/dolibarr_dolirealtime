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
  `realtimePublish()`, `realtimeSignal()`, `realtimeClientConfig()`;
- the JS tool `Dolibarr.tools.realtime` and the context vars `realtime.*`;
- the hooks `realtimeTopics` and `realtimePushDrivers` (context `realtime`);
- the settings `REALTIME_*` and the table `llx_realtime_event`.

When the core module `realtime` is enabled, this module does nothing any more and its activation is refused.

## Tests

```shell
cd test/phpunit
DOLI_TEST_DB=dolibarr_v24 phpunit -c phpunit.xml    # test databases only
```

The tests of the shared hub run when the container is started (`dev/mercure/hub.sh start`), skipped otherwise.

## Licenses

GPLv3 or (at your option) any later version. See file COPYING for more information.
