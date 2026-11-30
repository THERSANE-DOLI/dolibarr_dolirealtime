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
 * Test of Web Push on the setup page (lot RT6a): subscribes this browser (module code « realtime »), asks the server
 * to send a notification to it, and tells what the push service answered.
 */
(function () {
	'use strict';

	/** The registration has an active worker (pushManager needs it) */
	const active = (reg) => new Promise((resolve) => {
		const w = reg.installing || reg.waiting;
		if (reg.active || !w) {
			resolve();
			return;
		}
		w.addEventListener('statechange', () => {
			if (w.state === 'activated') {
				resolve();
			}
		});
	});
	const run = () => {
		const box = document.getElementById('realtime-webpush-test');
		if (!box || !window.Dolibarr) {
			return;
		}
		const button = box.querySelector('button');
		const out = box.querySelector('.realtime-webpush-result');
		// Messages translated by the page, %s replaced in order
		const t = (k, ...a) => {
			let i = 0;
			return String(box.getAttribute('data-msg-' + k) || k).replace(/%s/g, () => String(a[i++] === undefined ? '' : a[i - 1]));
		};
		const say = (text, ok) => {
			out.textContent = text;
			out.classList.toggle('opacitymedium', ok !== false);
			out.classList.toggle('error', ok === false);
		};
		button.addEventListener('click', async () => {
			const W = Dolibarr.tools.webpush;
			if (!W || !W.supported()) {
				say(t('unsupported'), false);
				return;
			}
			button.disabled = true;
			say(t('testing'));
			try {
				const reg = await navigator.serviceWorker.register(box.getAttribute('data-sw'), { scope: box.getAttribute('data-scope') });
				// Not « serviceWorker.ready »: that one waits for a worker controlling this page, and the scope of the
				// worker of the test is another folder
				await active(reg);
				if (!(await W.subscribe(reg, 'realtime', null))) {
					say(t('denied'), false);
					return;
				}
				const r = await W.test(reg);
				const a = (r.answers || [])[0];
				if (r.sent > 0) {
					say(t('sent', a ? a.endpoint : ''));
				} else {
					say(t('refused', a ? a.endpoint : '?', a ? a.status : 0), false);
				}
			} catch (e) {
				say(t('error', e && e.message ? e.message : ''), false);
			} finally {
				button.disabled = false;
			}
		});
	};
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', run);
	} else {
		run();
	}
})();
