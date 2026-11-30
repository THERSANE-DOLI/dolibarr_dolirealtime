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
 * Tool Dolibarr.tools.realtime: the events published by the modules for this user, a few seconds after they happen
 * (mode « Fast »), or at once (mode « Instant »).
 *
 *   Dolibarr.tools.realtime.on('collabtrack', 'presence', (event) => { ... });  // event: {id, pub, module, type, data, author, signal}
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
 * - Instant: the leader also listens to the push driver of the settings (its adapter is loaded when the token says
 *   so, and registers by registerDriver). While it is connected, live.php is only asked once a minute to catch up;
 *   when it fails, back to the rhythm above. The journal stays the reference: an event is applied once, whichever
 *   way it came first (key « pub » of its publication). Short-lived events (signal: true, « is writing ») come by
 *   the push service only.
 * - What comes back is numbers only: each module reads again what it shows through its own calls (rights checked).
 * - Same contract as the future core module: the consumers never know which module provides the tool.
 *
 * Adapter of a push driver: { connect(config, on) } returns { close() }; on.open(), on.event(event), on.error(fatal).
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
	const CATCH_UP_MS = 60 * 1000;
	const SEEN_MAX = 500;
	const name = 'dolibarr-realtime-' + scope;
	const origin = Math.random().toString(36).slice(2, 10) + Date.now().toString(36);
	const nonce = document.currentScript ? document.currentScript.nonce : '';

	const handlers = new Map();
	const adapters = {};
	const scripts = {};
	const seen = new Set();
	const L = {
		token: '', expires: 0, url: '', interval: Math.max(3, parseInt(ctx('interval', 5), 10) || 5), last: 0,
		timer: 0, busy: false, failures: 0, asleep: false, leader: false, stopped: false, mine: Date.now(), marked: 0,
		status: mode,
		// Push: settings given with the token, connection, connected
		push: null, pushKey: '', conn: null, pushOn: false,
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
	/** @returns {boolean} The publication was not applied yet (and is marked now) */
	function fresh(e) {
		const pub = e && e.pub ? String(e.pub) : '';
		if (!pub) {
			return true;
		}
		if (seen.has(pub)) {
			return false;
		}
		seen.add(pub);
		if (seen.size > SEEN_MAX) {
			seen.delete(seen.values().next().value);
		}
		return true;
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
			// Applied once, whether it came by the push service or by the light call
			if (!fresh(e)) {
				return;
			}
			// The change made by this tab itself is left out: its number and this user as author
			if (e.origin && e.origin === origin && +e.author === me) {
				return;
			}
			const event = { id: +e.id || 0, pub: e.pub || '', module: e.module, type: e.type, data: e.data || {}, author: +e.author || 0, signal: !!e.signal };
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
	/** Status of this leader, told to the other tabs too */
	function tell(status) {
		setStatus(status);
		post({ type: 'status', status });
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
		if (L.pushOn) {
			return CATCH_UP_MS;
		}
		return (quiet > ACTIVE_MS ? L.idle : L.interval) * 1000;
	}

	// ---------- Push driver (leader only) ----------

	/** The script of an adapter, loaded once; resolves when it ran (it registers itself) */
	function loadScript(url) {
		if (!scripts[url]) {
			scripts[url] = new Promise((resolve) => {
				const s = document.createElement('script');
				s.src = url;
				if (nonce) {
					s.nonce = nonce;
				}
				s.onload = () => resolve(true);
				s.onerror = () => resolve(false);
				document.head.appendChild(s);
			});
		}
		return scripts[url];
	}
	/** New settings of the push (new token, topics changed): connect again with them */
	function setPush(push) {
		const k = push ? JSON.stringify(push) : '';
		if (k === L.pushKey) {
			return;
		}
		L.pushKey = k;
		L.push = push;
		closePush();
		openPush();
	}
	async function openPush() {
		if (L.conn || !L.push || !L.leader || L.asleep || L.stopped) {
			return;
		}
		const push = L.push;
		if (!adapters[push.driver] && push.js) {
			await loadScript(push.js);
		}
		const adapter = adapters[push.driver];
		if (!adapter || L.conn || push !== L.push) {
			// Script of the adapter missing (blocked, not loaded), or other settings meanwhile: the light call alone
			return;
		}
		try {
			L.conn = adapter.connect(push.config || {}, {
				open() {
					L.pushOn = true;
					L.failures = 0;
					tell('instant');
					// Connected (again): what happened meanwhile comes from the journal
					schedule(0);
				},
				event(ev) {
					if (!ev || typeof ev !== 'object' || !ev.type) {
						return;
					}
					const msg = { type: 'events', reset: false, events: [ev], last: L.last };
					post(msg);
					dispatch(msg);
				},
				error(fatal) {
					const was = L.pushOn;
					L.pushOn = false;
					if (fatal) {
						// Refused (token expired, hub down for good): a new token at the next call
						closePush();
						L.token = '';
					}
					if (was) {
						tell(L.failures ? 'fallback' : 'fast');
						schedule(0);
					}
				},
			});
		} catch (e) {
			L.conn = null;
		}
	}
	function closePush() {
		if (L.conn) {
			try {
				L.conn.close();
			} catch (e) {
				// already closed
			}
		}
		L.conn = null;
		L.pushOn = false;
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
		setPush(r.push || null);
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
			// Asleep: the next activity wakes it up; the connection of the push is closed too (the hub keeps none)
			L.asleep = true;
			closePush();
			return;
		}
		L.busy = true;
		let next = wait;
		try {
			if (!L.token || Date.now() / 1000 > L.expires - 60) {
				if (!await newToken()) {
					// Turned off meanwhile by the administrator, or another entity: the modules keep their own refresh
					L.busy = false;
					closePush();
					if (!L.stopped) {
						tell('standard');
					}
					return;
				}
			}
			openPush();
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
			tell(L.pushOn ? 'instant' : 'fast');
		} catch (err) {
			// Network or server down: slower each time, never in a loop; the modules keep their own refresh meanwhile
			L.failures++;
			next = Math.min(60000, wait * Math.pow(2, L.failures));
			if (!L.pushOn) {
				tell('fallback');
			}
		} finally {
			L.busy = false;
		}
		schedule(next);
	}
	function stop() {
		L.stopped = true;
		clearTimeout(L.timer);
		closePush();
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
		/** Adapters of the push drivers register here (their script is loaded by the tool when needed) */
		registerDriver(code, adapter) {
			if (code && adapter && typeof adapter.connect === 'function' && !adapters[code]) {
				adapters[code] = adapter;
			}
		},
	}));

	if (mode === 'standard' || !scope) {
		return;
	}
	// Until the first answer: the mode « Instant » is « Fast » as long as the push service is not connected
	L.status = mode === 'instant' ? 'fast' : mode;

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
	window.addEventListener('pagehide', closePush);

	if (channel && navigator.locks && navigator.locks.request) {
		// Held until the tab is closed: the next tab in the queue becomes the leader
		navigator.locks.request(name, () => new Promise(() => becomeLeader())).catch(() => becomeLeader());
	} else {
		// Old browser: each tab asks for itself
		becomeLeader();
	}
})();
