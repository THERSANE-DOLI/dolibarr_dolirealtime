# Real time

This module is a shared service. On its own it shows nothing: the other modules (presence on cards, messaging...) use it to show within a few seconds what your colleagues do, without reloading the page.

## Modes

- **Standard**: nothing changes. Each module keeps its usual refresh.
- **Fast**: a single tab per browser asks the server every few seconds, for all the other open tabs. This call is light: it does not start Dolibarr and only returns numbers.

The rhythm follows the activity. The active interval applies while the user works in a tab, the idle interval after 2 minutes without action. After 30 minutes without action, the browser stops asking until the next action.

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

`Dolibarr.tools.realtime.status()` returns `standard`, `fast` or `fallback` (server unreachable for the moment).
