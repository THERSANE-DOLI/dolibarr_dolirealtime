# Real time

This module is a shared service. On its own it shows nothing: the other modules (presence on cards, messaging...) use it to show within a few seconds what your colleagues do, without reloading the page.

## Modes

- **Standard**: nothing changes. Each module keeps its usual refresh.
- **Fast**: a single tab per browser asks the server every few seconds, for all the other open tabs. This call is light: it does not start Dolibarr and only returns numbers. If the browser puts that tab to sleep (a window left in the background), a visible tab takes its place after about a minute and a half.
- **Instant**: the same, and a push service (Mercure) installed beside Dolibarr delivers the events at once. The light call then only catches up, once a minute. If the service stops, the browsers go back to the mode Fast by themselves, nothing is lost.

The rhythm follows the activity. The active interval applies while the user works in a tab, the idle interval after 2 minutes without action. After 30 minutes without action, the browser stops asking until the next action.

## Push service (mode Instant)

1. Install the hub: the folder `dev/mercure/` of the module runs a single Docker container for one or several Dolibarr. `dev/mercure/hub.sh start`, then `dev/mercure/hub.sh add <name> <hub name> <address of Dolibarr>`. Without Docker: `mercure.service` (systemd). Details: `dev/mercure/README.md`. The keys go to `~/.dolirealtime-mercure`, never in the folder of the module (served by the web server).
2. Type in the section Push service the settings printed by `hub.sh add` (address, issuer, two keys), save, click **Test**.
3. Choose the mode Instant (refused as long as the test did not pass with the present settings).

One server can serve several customers: each one has its own hub, with its own keys. A token of a customer is refused by the hub of another one. The operator of the server sees numbers and times, never a content.

## Notifications of the system (Web Push)

The modules that use it (a messaging, for example) can notify a user **with Dolibarr closed**, on their computer or phone, through the push service of their browser (Google for Chrome and Android, Apple for Safari and iPhone, Mozilla for Firefox).

- No account to create: the keys of the instance are made when the module is enabled, once and for all.
- The content is **encrypted for the browser**: the push service only sees that a notification passes. It is the one exception to the rule « numbers only » below: each module says what it sends and leaves the choice to the user.
- The server must reach these services in outgoing HTTPS. The button **Send a notification to this browser** of the setup checks it.
- The site must be in HTTPS (except `localhost`).

## Trusted devices (phones)

A module may let a phone stay connected **to it only**, without any session of Dolibarr (DoliTalk, for example).

- Pairing by a QR code of one use (5 minutes), **accepted on the computer** of the user, who picks among 3 the number of 2 digits shown on the phone; only the phone that asked is connected.
- The phone gets a token limited to the module: its cookie is only sent to the pages of that module, never to the rest of Dolibarr. A card asks for the usual login.
- At every call: account enabled, validity dates, entity, right of the module, password unchanged, « disconnect all sessions » respected. The token changes regularly; an old token used again disconnects this device, and the user is told by a notification.
- Duration set by the administrator (30 days without use by default, 180 days at most, or off). The setup lists the devices of the entity and removes them.

## Security

- Only numbers travel (user, card or message numbers), never a text, a name or an address. The module refuses any other content.
- Each user receives only what is meant for him. The filter is made on the server, by a signed token valid 5 minutes, never in the browser.
- A disabled user, or the module disabled, cuts the access at the next call.
- The journal of the events is emptied every day (scheduled job): it keeps the last 24 hours only.

## Requirements

- Dolibarr 24 or more, or Dolibarr 18 to 23 with the module BackportDolContext enabled.
- A unique id of the instance in `conf.php` (`$dolibarr_main_instance_unique_id`), present on any recent installation.
- The settings apply to the whole instance. With several entities, only the superadministrator changes them.

## For developers

On the server, a module publishes without knowing the name of the module that provides the service:

```php
$parts = isset($conf->modules_parts['realtime']) ? $conf->modules_parts['realtime'] : array();
$path = isset($parts['realtime']) ? $parts['realtime'] : reset($parts);
if ($path && dol_include_once($path) && realtimeIsActive()) {
	realtimePublish('mymodule', array('user/12', 'user/15'), 'msg', array('conv' => 40, 'msg' => 812), $user);
}
```

- Topics: `user/<id>` (personal topic) or `<module>/<name>/<id>` (shared topic, declared by the hook `realtimeTopics` in the context `realtime`, by adding the topics to `$this->results['topics']`).
- Data: integers, booleans and short codes `[a-z0-9_]` only, lists of them included.
- Short-lived event (« is writing »): `realtimeSignal('mymodule', $topics, 'typing', array('conv' => 40))`, never written to the journal, delivered in mode Instant only (`event.signal` is `true`).
- Script that runs for long (collector, daemon): `realtimeFlush()` after its publications, else the mode Instant waits for the end of the script (a page does not need it).
- Another push service: hook `realtimePushDrivers` (context `realtime`), a class with the methods of `DoliRealtimePushDriverInterface`.

In the browser:

```js
document.addEventListener('DOMContentLoaded', () => {
	const rt = Dolibarr.tools.realtime;
	if (!rt) {
		return; // service absent: keep the usual refresh
	}
	rt.on('mymodule', 'msg', (event) => { /* read again what is shown */ });
	rt.on('mymodule', 'reset', () => { /* events were lost: read everything again */ });
	fetch(url, { headers: rt.headers() }); // your own change does not come back to this tab
});
```

`Dolibarr.tools.realtime.status()` returns `standard`, `fast`, `instant` or `fallback` (server unreachable for the moment).
