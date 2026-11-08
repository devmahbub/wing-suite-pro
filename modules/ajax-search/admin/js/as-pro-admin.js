/* jshint esversion: 11 */
/**
 * Wing Suite Pro: the search index box on the AJAX Search settings tab.
 * "Rebuild" starts the job and then steps it from the browser (one batch per
 * request) until done, so progress does not depend on WP-Cron.
 */
(function () {
	'use strict';

	document.addEventListener('DOMContentLoaded', function () {
		var box = document.querySelector('[data-wsp-index]');
		var cfg = window.wingsuiteAdmin && window.wingsuiteAdmin.searchIndex;
		if (!box || !cfg) {
			return;
		}
		var btn = box.querySelector('[data-wsp-index-rebuild]');
		var note = box.querySelector('[data-wsp-index-note]');
		var count = box.querySelector('[data-wsp-index-count]');
		var bar = box.querySelector('progress');
		var stopped = false;

		function post(what) {
			var body = new FormData();
			body.append('action', cfg.action);
			body.append('nonce', cfg.nonce);
			body.append('do', what);
			return fetch(cfg.url, { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) { return r.json(); });
		}
		function show(state) {
			if (count) {
				count.textContent = Number(state.count || 0).toLocaleString();
			}
			if (state.running) {
				bar.hidden = false;
				bar.value = state.total ? Math.round(state.done / state.total * 100) : 0;
				note.textContent = cfg.i18n.indexed.replace('%1$s', Number(state.done).toLocaleString()).replace('%2$s', Number(state.total).toLocaleString());
			} else {
				bar.hidden = true;
				note.textContent = cfg.i18n.done.replace('%s', Number(state.count || 0).toLocaleString());
				btn.disabled = false;
			}
			note.classList.remove('is-error');
		}
		function step() {
			if (stopped) {
				return;
			}
			post('step').then(function (res) {
				if (!res || !res.success) {
					throw new Error();
				}
				show(res.data);
				if (res.data.running) {
					setTimeout(step, 150);
				}
			}).catch(function () {
				note.textContent = cfg.i18n.failed;
				note.classList.add('is-error');
				btn.disabled = false;
			});
		}
		btn.addEventListener('click', function () {
			btn.disabled = true;
			note.textContent = cfg.i18n.starting;
			post('start').then(function (res) {
				if (!res || !res.success) {
					throw new Error();
				}
				show(res.data);
				if (res.data.running) {
					step();
				}
			}).catch(function () {
				note.textContent = cfg.i18n.failed;
				note.classList.add('is-error');
				btn.disabled = false;
			});
		});
		// A rebuild left running by a previous visit: keep stepping it.
		post('status').then(function (res) {
			if (res && res.success && res.data.running) {
				btn.disabled = true;
				show(res.data);
				step();
			}
		}).catch(function () { /* ignore */ });
		window.addEventListener('beforeunload', function () { stopped = true; });
	});
})();
