# CHANGELOG REAL TIME FOR [DOLIBARR ERP CRM](https://www.dolibarr.org)

## 1.6

- FIX : a tab put to sleep by the browser no longer keeps the events from the other tabs - 1.6.1
  - a visible tab takes its place after 90 seconds without any sign of it
- NEW : events sent at once to the push service by the scripts that run for long (collector of calls) - 1.6.0
  - new function `realtimeFlush()` of the contract, called after their publications.

## 1.5

- NEW : versions published on GitHub (zip of each one), version block in the setup - 1.5.0
  - the setup tells whether a newer version is published, with the page of the module and the releases

## 1.4

- NEW : the tools of the browser in the application of the module Inbox too (hook addInboxHtmlHeader), events at once there - 1.4.0

## 1.3

- FIX : keys of the Mercure hubs out of the folder of the module, which the web server may serve: ~/.dolirealtime-mercure (MERCURE_TENANTS) - 1.3.7
- FIX : Old token used again: this device only is disconnected and its user told by a notification, the other devices stay (audit RLTM-004) - 1.3.6
- FIX : iPhone, iPad: the application of the home screen is the same browser as Safari, no longer refused (audit RLTM-009) - 1.3.5
- FIX : Pairing accepted but claimed too late refused (audit RLTM-005) - 1.3.4
- FIX : Trusted devices off when the module is turned off (audit RLTM-003) - 1.3.3
- FIX : Pairing accepted with the number of 2 digits shown on the phone, picked among 3 (audit RLTM-002) - 1.3.2
- FIX : Parallel calls of a phone: only one replaces its token, the phone is no longer logged out (audit RLTM-001) - 1.3.1
- NEW : Trusted devices, a phone that opens one module without any session of Dolibarr - 1.3.0 (reactivate: tables)
  - Pairing by QR code of one use, accepted on the computer; token limited to the module, replaced when used
  - Every call checks the account as the login does; stolen token detected, every device of the user revoked
  - Setup: duration (30 days without use, 180 at most, or off), devices of the entity, removal

## 1.2

- NEW : Web Push, notifications of the system with the page closed - 1.2.0 (reactivate the module: keys, table)
  - Keys of the instance made once, content encrypted for each browser (RFC 8291), no library, no account
  - Contract realtimeWebPushSend(), tool Dolibarr.tools.webpush, handler js/webpush-sw.js for the workers of modules
  - Setup: state, browsers subscribed by module, a test notification to this browser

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
