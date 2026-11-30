# CHANGELOG REAL TIME FOR [DOLIBARR ERP CRM](https://www.dolibarr.org)

## 1.1

- NEW : Mode « Instant » with a push service, Mercure first - 1.1.0
  - One message per publication to all its topics, applied once by the browser (key of publication)
  - Short-lived events (realtimeSignal), push drivers of other modules (hook realtimePushDrivers)
  - dev/mercure: one container, one hub per customer with its own keys (hub.sh add/remove)

## 1.0

- NEW : Shared real time service for the other modules, « Fast » mode - 1.0.0
  - Journal of events (numbers only), light call without starting Dolibarr, one leader tab per browser
  - PHP contract (realtimePublish...) and JS tool Dolibarr.tools.realtime, shared with a future core module
  - Settings page with load estimate, Documentation tab, daily purge
