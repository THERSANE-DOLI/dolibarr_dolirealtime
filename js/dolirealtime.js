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
 * Tool Dolibarr.tools.realtime: the events published by the modules for this user, a few seconds after they happen.
 *
 *   Dolibarr.tools.realtime.on('collabtrack', 'presence', (event) => { ... });  // event: {id, module, type, topic, data, author}
 *   Dolibarr.tools.realtime.on('collabtrack', '*', cb);       // every event of a module
 *   Dolibarr.tools.realtime.on('collabtrack', 'reset', cb);   // events were lost: read again what is shown
 *   Dolibarr.tools.realtime.off('collabtrack', 'presence', cb);
 *   Dolibarr.tools.realtime.status();                         // 'standard' | 'fast' | 'instant' | 'fallback'
 *   fetch(url, { headers: Dolibarr.tools.realtime.headers() }); // the events caused by this call are not sent back to this tab
 *
 * - One leader tab per browser for the whole Dolibarr (Web Locks), which asks the light call live.php with a signed
 *   token (ajax/token.php) and passes what it gets to the other tabs (BroadcastChannel). When it is closed, another
 *   tab takes over from the same cursor.
 * - Rhythm: the active interval while the user is active in any tab, the idle interval after 2 minutes without
 *   activity (a hidden tab is not activity), nothing after 30 minutes (started again by the next activity).
 * - What comes back is numbers only: each module reads again what it shows through its own calls (rights checked).
 * - Same contract as the future core module: the consumers never know which module provides the tool.
 */
(function () {
	'use strict';

	if (typeof window === 'undefined' || !window.Dolibarr || Dolibarr.checkToolExist('realtime')) {
		return;
	}

	const ctx = (key, fallback) => Dolibarr.getContextVar('realtime.' + key, fallback);
	const mode = ctx('mode', 'standard');
	const scope = String(ctx('scope', ''));
	const me = parseInt(ctx('userId', 0), 10) || 0;
	const entity = parseInt(ctx('entity', 0), 10) || 0;
	const ACTIVE_MS = 2 * 60 * 1000;
	const IDLE_MS = 30 * 60 * 1000;
	const MARK_MS = 10 * 1000;
	const name = 'dolibarr-realtime-' + scope;
	const origin = Math.random().toString(36).slice(2, 10) + Date.now().toString(36);

	const handlers = new Map();
	const adapters = {};
	const L = {
		token: '', expires: 0, url: '', interval: Math.max(3, parseInt(ctx('interval', 5), 10) || 5), last: 0,
		timer: 0, busy: false, failures: 0, asleep: false, leader: false, stopped: false, mine: Date.now(), marked: 0,
		status: mode === 'standard' ? 'standard' : mode,
	};
	L.idle = Math.max(L.interval, parseInt(ctx('idle', 60), 10) || 60);

	// ---------- Listeners ----------

	function key(module, type) {
		return String(module) + ':' + String(type);
	}
	function call(set, event) {
		if (!set) {
			return;
		}
		set.forEach(cb => {
			try {
				cb(event);
			} catch (e) {
				// A module that fails never stops the others
				if (window.console) {
					console.error('Dolibarr.tools.realtime', e);
				}
			}
		});
	}
	function dispatch(msg) {
		L.last = Math.max(L.last, parseInt(msg.last, 10) || 0);
		if (msg.reset) {
			handlers.forEach((set, k) => {
				if (k.endsWith(':reset')) {
					call(set, { type: 'reset' });
				}
			});
			Dolibarr.executeHook('realtime:reset', {});
		}
		(msg.events || []).forEach(e => {
			// The change made by this tab itself is left out: its number and this user as author
			if (e.origin && e.origin === origin && +e.author === me) {
				return;
			}
			const event = { id: +e.id, module: e.module, type: e.type, topic: e.topic, data: e.data || {}, author: +e.author };
			call(handlers.get(key(e.module, e.type)), event);
			call(handlers.get(key(e.module, '*')), event);
		});
	}
	function setStatus(status) {
		if (L.status !== status) {
			L.status = status;
			Dolibarr.executeHook('realtime:status', { status });
		}
	}

	// ---------- Tabs ----------

	let channel = null;
	try {
		channel = 'BroadcastChannel' in window ? new BroadcastChannel(name) : null;
	} catch (e) {
		channel = null;
	}
	function post(msg) {
		if (channel) {
			try {
				channel.postMessage(msg);
			} catch (e) {
				// channel closed with the page
			}
		}
	}

	// ---------- Activity ----------

	function lastSeen() {
		let shared = 0;
		try {
			shared = parseInt(localStorage.getItem(name + '-activity') || '0', 10) || 0;
		} catch (e) {
			shared = 0;
		}
		return Math.max(L.mine, shared);
	}
	function activity() {
		if (document.hidden) {
			return;
		}
		L.mine = Date.now();
		if (L.mine - L.marked > MARK_MS) {
			L.marked = L.mine;
			try {
				localStorage.setItem(name + '-activity', String(L.mine));
			} catch (e) {
				// private window: the activity of this tab only
			}
			post({ type: 'active' });
		}
		wake();
	}
	function wake() {
		if (L.asleep && L.leader && !L.stopped) {
			L.asleep = false;
			schedule(0);
		}
	}
	/** Time before the next call, 0 = asleep */
	function delay() {
		const quiet = Date.now() - lastSeen();
		if (quiet > IDLE_MS) {
			return 0;
		}
		return (quiet > ACTIVE_MS ? L.idle : L.interval) * 1000;
	}

	// ---------- Light call (leader only) ----------

	async function newToken() {
		const resp = await fetch(ctx('tokenUrl', ''), { credentials: 'same-origin', cache: 'no-store', headers: { 'Accept': 'application/json', 'X-Realtime-Entity': String(entity) } });
		if (resp.status === 409) {
			// The entity of the session changed in another tab: this page stops, the next one starts again
			stop();
			return false;
		}
		if (!resp.ok) {
			throw new Error('token ' + resp.status);
		}
		const r = await resp.json();
		if (r.mode === 'standard' || !r.token) {
			return false;
		}
		L.token = r.token;
		L.expires = parseInt(r.expires, 10) || 0;
		L.url = r.url;
		L.interval = Math.max(3, parseInt(r.interval, 10) || L.interval);
		L.idle = Math.max(L.interval, parseInt(r.idle, 10) || L.idle);
		if (!L.last) {
			L.last = parseInt(r.last, 10) || 0;
		}
		return true;
	}
	function schedule(ms) {
		clearTimeout(L.timer);
		if (!L.stopped) {
			L.timer = setTimeout(tick, ms);
		}
	}
	async function tick() {
		clearTimeout(L.timer);
		if (!L.leader || L.busy || L.stopped) {
			return;
		}
		const wait = delay();
		if (!wait) {
			L.asleep = true;
			return;
		}
		L.busy = true;
		let next = wait;
		try {
			if (!L.token || Date.now() / 1000 > L.expires - 60) {
				if (!await newToken()) {
					// Turned off meanwhile by the administrator, or another entity: the modules keep their own refresh
					L.busy = false;
					if (!L.stopped) {
						setStatus('standard');
						post({ type: 'status', status: 'standard' });
					}
					return;
				}
			}
			const resp = await fetch(L.url + '?since=' + encodeURIComponent(L.last), { credentials: 'same-origin', cache: 'no-store', headers: { 'Accept': 'application/json', 'X-Realtime-Live': L.token } });
			if (resp.status === 401) {
				// Token refused (expired, key of the instance changed): a new one next time, slower if it goes on
				L.token = '';
				throw new Error('token');
			}
			if (resp.status !== 204) {
				if (!resp.ok) {
					throw new Error('status ' + resp.status);
				}
				const r = await resp.json();
				if (r.renew) {
					L.token = '';
				}
				const msg = { type: 'events', reset: !!r.reset, events: r.events || [], last: Math.max(L.last, parseInt(r.last, 10) || 0) };
				if (msg.reset || msg.events.length) {
					post(msg);
					dispatch(msg);
				} else {
					L.last = msg.last;
					post({ type: 'cursor', last: L.last });
				}
			}
			L.failures = 0;
			setStatus(mode);
			post({ type: 'status', status: mode });
		} catch (err) {
			// Network or server down: slower each time, never in a loop; the modules keep their own refresh meanwhile
			L.failures++;
			next = Math.min(60000, wait * Math.pow(2, L.failures));
			setStatus('fallback');
			post({ type: 'status', status: 'fallback' });
		} finally {
			L.busy = false;
		}
		schedule(next);
	}
	function stop() {
		L.stopped = true;
		clearTimeout(L.timer);
		setStatus('standard');
	}
	function becomeLeader() {
		L.leader = true;
		if (!L.stopped) {
			schedule(500);
		}
	}

	// ---------- The tool ----------

	Dolibarr.defineTool('realtime', Object.freeze({
		/**
		 * @param {string} module Code of the module
		 * @param {string} type   Code of the event, '*' for all, 'reset' when events were lost
		 * @param {Function} cb   Called with the event
		 */
		on(module, type, cb) {
			if (typeof cb !== 'function') {
				return;
			}
			const k = key(module, type);
			if (!handlers.has(k)) {
				handlers.set(k, new Set());
			}
			handlers.get(k).add(cb);
		},
		off(module, type, cb) {
			const set = handlers.get(key(module, type));
			if (set) {
				set.delete(cb);
			}
		},
		/** @returns {string} 'standard' | 'fast' | 'instant' | 'fallback' */
		status() {
			return L.status;
		},
		/** Number of this tab, sent by the calls of the modules (header X-Realtime-Origin) */
		origin,
		/** @returns {Object} Headers to add to the calls of a module */
		headers() {
			return { 'X-Realtime-Origin': origin };
		},
		/** Adapters of the push drivers (mode « Instant ») register here */
		registerDriver(code, adapter) {
			if (code && adapter && typeof adapter.connect === 'function') {
				adapters[code] = adapter;
			}
		},
	}));

	if (mode === 'standard' || !scope) {
		return;
	}

	if (channel) {
		channel.onmessage = (ev) => {
			const msg = ev.data || {};
			if (msg.type === 'events') {
				dispatch(msg);
			} else if (msg.type === 'cursor') {
				L.last = Math.max(L.last, parseInt(msg.last, 10) || 0);
			} else if (msg.type === 'status') {
				setStatus(msg.status);
			} else if (msg.type === 'active') {
				wake();
			}
		};
	}
	['pointerdown', 'keydown', 'wheel', 'touchstart'].forEach(ev => document.addEventListener(ev, activity, { passive: true, capture: true }));
	document.addEventListener('visibilitychange', activity);

	if (channel && navigator.locks && navigator.locks.request) {
		// Held until the tab is closed: the next tab in the queue becomes the leader
		navigator.locks.request(name, () => new Promise(() => becomeLeader())).catch(() => becomeLeader());
	} else {
		// Old browser: each tab asks for itself
		becomeLeader();
	}
})();
