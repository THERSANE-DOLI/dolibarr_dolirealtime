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
 * Handler of the notifications of Web Push (lot RT6a), imported by the service worker of a module:
 *   importScripts('<path of this file>');
 * The server sends (realtimeWebPushSend) a JSON: title, body, tag, url, count, icon, renotify.
 * - push: the notification of the system (one per tag: a new one replaces the previous one), and the number on the
 *   icon of the installed application when given (count);
 * - click: the window of the application already open is brought forward (and goes to url), else a new one opens.
 */
'use strict';

self.addEventListener('push', (e) => {
	let data = {};
	try {
		data = e.data ? e.data.json() : {};
	} catch (err) {
		data = { title: e.data ? e.data.text() : '' };
	}
	const title = String(data.title || 'Dolibarr');
	const options = {
		body: String(data.body || ''),
		tag: data.tag ? String(data.tag) : undefined,
		renotify: !!data.renotify && !!data.tag,
		icon: data.icon ? String(data.icon) : undefined,
		badge: data.badge ? String(data.badge) : undefined,
		data: { url: data.url ? String(data.url) : '' },
	};
	const jobs = [self.registration.showNotification(title, options)];
	if (typeof data.count === 'number' && self.navigator.setAppBadge) {
		jobs.push(data.count > 0 ? self.navigator.setAppBadge(data.count).catch(() => {}) : self.navigator.clearAppBadge().catch(() => {}));
	}
	e.waitUntil(Promise.all(jobs));
});

self.addEventListener('notificationclick', (e) => {
	e.notification.close();
	const target = e.notification.data && e.notification.data.url ? new URL(e.notification.data.url, self.registration.scope).href : self.registration.scope;
	e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((list) => {
		// A window of this application already open: brought forward, told where to go
		for (const c of list) {
			if (c.url.startsWith(self.registration.scope) && 'focus' in c) {
				c.postMessage({ type: 'webpush:click', url: target });
				return c.focus();
			}
		}
		return self.clients.openWindow ? self.clients.openWindow(target) : null;
	}));
});
