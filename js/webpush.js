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
 * Dolibarr.tools.webpush (lot RT6a): subscribe a service worker of a module to Web Push, for the logged-in user.
 *
 *   const reg = await navigator.serviceWorker.register(swUrl, { scope });
 *   if (Dolibarr.tools.webpush.supported()) {
 *       await Dolibarr.tools.webpush.subscribe(reg, 'mymodule', { content: 'full' });   // after a click: permission
 *   }
 *
 * The service worker of the module imports the handler of the notifications: importScripts(Dolibarr path of
 * js/webpush-sw.js), given by Dolibarr.tools.webpush.workerScript (the module passes it to its worker, for example
 * in the query of its address). The server sends with realtimeWebPushSend('mymodule', ...).
 */
(function () {
	'use strict';

	if (typeof window === 'undefined' || !window.Dolibarr || Dolibarr.checkToolExist('webpush')) {
		return;
	}
	const ctx = (key, fallback) => Dolibarr.getContextVar('webpush.' + key, fallback);
	const url = String(ctx('url', ''));
	const key = String(ctx('key', ''));
	let token = String(ctx('token', ''));
	// A page without session (trusted device of a module, lot RT6b): the calls go to the module, its actions prefixed,
	// with its header instead of a CSRF token
	const prefix = String(ctx('prefix', ''));
	const header = String(ctx('header', ''));
	const headers = () => (header ? { [header]: '1' } : {});

	function keyBytes(b64) {
		const pad = '='.repeat((4 - b64.length % 4) % 4);
		const raw = atob((b64 + pad).replace(/-/g, '+').replace(/_/g, '/'));
		return Uint8Array.from(raw, c => c.charCodeAt(0));
	}
	async function post(action, params, retried) {
		const body = new URLSearchParams(Object.assign({ action: prefix + action }, token ? { token } : {}, params));
		const resp = await fetch(url, { method: 'POST', credentials: 'same-origin', body, headers: headers() });
		const r = await resp.json().catch(() => ({ error: 'network' }));
		if (resp.status === 403 && r.error === 'bad_token' && !retried && !header) {
			const tk = await fetch(url + '?action=token', { credentials: 'same-origin', cache: 'no-store' }).then(x => x.json()).catch(() => ({}));
			if (tk.token) {
				token = tk.token;
				return post(action, params, true);
			}
		}
		if (!resp.ok) {
			const err = new Error(r.error || ('status ' + resp.status));
			err.code = r.error || '';
			throw err;
		}
		return r;
	}
	/** Name of this device, as the user will read it in his list (browser and system) */
	function label() {
		const ua = navigator.userAgent;
		const browser = /Edg\//.test(ua) ? 'Edge' : /Firefox\//.test(ua) ? 'Firefox' : /Chrome\//.test(ua) ? 'Chrome' : /Safari\//.test(ua) ? 'Safari' : 'Browser';
		const os = /Android/.test(ua) ? 'Android' : /iPhone|iPad/.test(ua) ? 'iOS' : /Windows/.test(ua) ? 'Windows' : /Mac OS/.test(ua) ? 'macOS' : /Linux/.test(ua) ? 'Linux' : '';
		return browser + (os ? ' ' + os : '');
	}

	Dolibarr.defineTool('webpush', Object.freeze({
		/** @returns {boolean} This browser and this Dolibarr can do Web Push */
		supported() {
			return !!key && !!url && 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
		},
		/** Path of the handler of the notifications, for importScripts() in the service worker of a module */
		workerScript: String(ctx('worker', '')),
		/**
		 * Subscribe this browser for a module (asks the permission of the browser: call it from a click)
		 *
		 * @param {ServiceWorkerRegistration} reg    Service worker of the module
		 * @param {string}                    module Code of the module
		 * @param {Object}                    params Settings of the module for this device (JSON, 1000 characters at most)
		 * @returns {Promise<boolean>}               False when the user refused
		 */
		async subscribe(reg, module, params) {
			if (Notification.permission !== 'granted' && (await Notification.requestPermission()) !== 'granted') {
				return false;
			}
			let sub = await reg.pushManager.getSubscription();
			if (!sub) {
				sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyBytes(key) });
			}
			const j = sub.toJSON();
			await post('subscribe', { module, endpoint: j.endpoint, p256dh: j.keys.p256dh, auth: j.keys.auth, label: label(), params: params ? JSON.stringify(params) : '' });
			return true;
		},
		/** Stop the notifications of this browser for this service worker */
		async unsubscribe(reg) {
			const sub = await reg.pushManager.getSubscription();
			if (!sub) {
				return;
			}
			await post('unsubscribe', { endpoint: sub.endpoint }).catch(() => {});
			await sub.unsubscribe().catch(() => {});
		},
		/** @returns {Promise<{subscribed:boolean,module:string,params:?Object,permission:string}>} */
		async state(reg) {
			const sub = reg ? await reg.pushManager.getSubscription() : null;
			const permission = 'Notification' in window ? Notification.permission : 'denied';
			if (!sub) {
				return { subscribed: false, module: '', params: null, permission };
			}
			const r = await fetch(url + '?' + new URLSearchParams({ action: prefix + 'state', endpoint: sub.endpoint }), { credentials: 'same-origin', cache: 'no-store', headers: headers() }).then(x => x.json()).catch(() => ({}));
			return { subscribed: !!r.subscribed, module: r.module || '', params: r.params || null, permission };
		},
		/** A notification of test to this browser only: {sent, answers: [{status, endpoint (host)}]} */
		async test(reg) {
			const sub = await reg.pushManager.getSubscription();
			if (!sub) {
				throw new Error('not_subscribed');
			}
			return post('test', { endpoint: sub.endpoint });
		},
	}));
})();
