/* jshint esversion: 11 */
/**
 * Wing Suite Pro AJAX Search: the extension registered with Free's runtime
 * (WingSuiteSearch.use). It adds, per form and only when the form asks:
 *  - quick-filter tabs: the active tab travels as `filter` with every request
 *  - suggestions in the empty box: trending (REST, cached), the visitor's
 *    recent searches (localStorage, never sent anywhere), the form's own list
 *  - autocomplete: completions of the word being typed, from the index
 *  - click tracking: a beacon with the term and the clicked post (analytics on)
 */
(function () {
	'use strict';

	var S = window.WingSuiteSearch;
	var cfg = window.wingsuiteAS;
	if (!S || !cfg || !cfg.pro) {
		return;
	}
	var H = S.helpers;
	var RECENT_KEY = 'wingsuite_search_recent';
	var RECENT_MAX = 8;

	function recent() {
		try {
			var v = JSON.parse(localStorage.getItem(RECENT_KEY) || '[]');
			return Array.isArray(v) ? v : [];
		} catch (e) {
			return [];
		}
	}
	function remember(q) {
		if (!q) {
			return;
		}
		try {
			var list = recent().filter(function (x) { return x.toLowerCase() !== q.toLowerCase(); });
			list.unshift(q);
			localStorage.setItem(RECENT_KEY, JSON.stringify(list.slice(0, RECENT_MAX)));
		} catch (e) { /* storage blocked */ }
	}
	function forget() {
		try {
			localStorage.removeItem(RECENT_KEY);
		} catch (e) { /* ignore */ }
	}

	var trendingCache = {};
	function trending(formId) {
		if (trendingCache[formId]) {
			return Promise.resolve(trendingCache[formId]);
		}
		return fetch(cfg.pro.suggest + '?form=' + encodeURIComponent(formId) + (cfg.v ? '&v=' + encodeURIComponent(cfg.v) : ''), { credentials: 'same-origin' })
			.then(function (r) { return r.ok ? r.json() : { trending: [] }; })
			.then(function (d) {
				trendingCache[formId] = (d && d.trending) || [];
				return trendingCache[formId];
			})
			.catch(function () { return []; });
	}

	function chipRow(s, title, items, extra) {
		if (!items.length) {
			return null;
		}
		var row = H.el('div', 'wingsuite-search__suggest-row');
		var head = H.el('div', 'wingsuite-search__suggest-title', title);
		if (extra) {
			head.appendChild(extra);
		}
		row.appendChild(head);
		var list = H.el('div', 'wingsuite-search__chips');
		items.forEach(function (q) {
			var chip = H.el('button', 'wingsuite-search__chip', q);
			chip.type = 'button';
			chip.addEventListener('click', function () {
				s.input.value = q;
				if (s.clear) {
					s.clear.hidden = false;
				}
				S.search(s.root, q);
				s.input.focus();
			});
			list.appendChild(chip);
		});
		row.appendChild(list);
		return row;
	}

	function showSuggestions(s) {
		var c = s.conf.suggest;
		if (!c) {
			return;
		}
		var box = s.panel.querySelector('.wingsuite-search__suggest');
		if (!box) {
			box = H.el('div', 'wingsuite-search__suggest');
			s.panel.insertBefore(box, s.list);
		}
		box.textContent = '';
		// Each call owns a number: an answer that arrives for an older call is
		// dropped (two quick calls used to list the trending row twice).
		s.suggestRun = (s.suggestRun || 0) + 1;
		var run = s.suggestRun;
		var sources = c.sources || [];
		var count = c.count || 6;
		var any = false;
		var done = function () {
			if (any) {
				H.showPanel(s, true);
				s.root.classList.add('is-suggesting');
			}
		};
		if (sources.indexOf('recent') >= 0) {
			var rec = recent().slice(0, count);
			if (rec.length) {
				var clearBtn = H.el('button', 'wingsuite-search__suggest-clear', c.i18n.clear);
				clearBtn.type = 'button';
				clearBtn.addEventListener('click', function () {
					forget();
					showSuggestions(s);
				});
				var row = chipRow(s, c.i18n.recent, rec, clearBtn);
				if (row) {
					box.appendChild(row);
					any = true;
				}
			}
		}
		if (sources.indexOf('custom') >= 0 && c.custom && c.custom.length) {
			var row2 = chipRow(s, c.i18n.custom, c.custom.slice(0, count));
			if (row2) {
				box.appendChild(row2);
				any = true;
			}
		}
		if (sources.indexOf('trending') >= 0) {
			trending(s.conf.id).then(function (items) {
				if (run !== s.suggestRun || s.input.value.trim() !== '') {
					return; // a newer call took over, or the visitor typed meanwhile
				}
				var row3 = chipRow(s, c.i18n.trending, items.slice(0, count));
				if (row3) {
					box.appendChild(row3);
					any = true;
				}
				done();
			});
		}
		done();
	}
	function hideSuggestions(s) {
		var box = s.panel.querySelector('.wingsuite-search__suggest');
		if (box) {
			box.textContent = '';
		}
		s.root.classList.remove('is-suggesting');
	}

	var completeTimers = new WeakMap();
	function autocomplete(s) {
		var q = s.input.value.trim();
		var box = s.panel.querySelector('.wingsuite-search__complete');
		if (q.length < 2) {
			if (box) {
				box.textContent = '';
			}
			return;
		}
		clearTimeout(completeTimers.get(s));
		completeTimers.set(s, setTimeout(function () {
			fetch(cfg.pro.complete + '?form=' + encodeURIComponent(s.conf.id) + '&q=' + encodeURIComponent(q) + (cfg.v ? '&v=' + encodeURIComponent(cfg.v) : ''), { credentials: 'same-origin' })
				.then(function (r) { return r.ok ? r.json() : null; })
				.then(function (d) {
					if (!d || d.q !== s.input.value.trim()) {
						return;
					}
					if (!box) {
						box = H.el('div', 'wingsuite-search__complete');
						s.panel.insertBefore(box, s.list);
					}
					box.textContent = '';
					(d.items || []).forEach(function (text) {
						var chip = H.el('button', 'wingsuite-search__chip wingsuite-search__chip--complete');
						chip.type = 'button';
						chip.appendChild(H.highlighted(text, [q.split(/\s+/).pop()], true));
						chip.addEventListener('click', function () {
							s.input.value = text;
							S.search(s.root, text);
							s.input.focus();
						});
						box.appendChild(chip);
					});
					if (d.items && d.items.length) {
						H.showPanel(s, true);
					}
				})
				.catch(function () { /* ignore */ });
		}, 200));
	}

	function beacon(s, q, postId) {
		if (!s.conf.track || !cfg.pro.click) {
			return;
		}
		var body = JSON.stringify({ form: s.conf.id, q: q, post: postId || 0 });
		try {
			if (navigator.sendBeacon) {
				navigator.sendBeacon(cfg.pro.click, new Blob([body], { type: 'application/json' }));
			} else {
				fetch(cfg.pro.click, { method: 'POST', body: body, headers: { 'Content-Type': 'application/json' }, keepalive: true, credentials: 'omit' });
			}
		} catch (e) { /* ignore */ }
	}

	S.use({
		init: function (s) {
			s.filter = '';
			var tabs = s.root.querySelectorAll('[data-wss-filter]');
			Array.prototype.forEach.call(tabs, function (tab) {
				tab.addEventListener('click', function () {
					Array.prototype.forEach.call(tabs, function (t) {
						t.classList.toggle('is-active', t === tab);
						t.setAttribute('aria-selected', t === tab ? 'true' : 'false');
					});
					s.filter = tab.getAttribute('data-wss-filter') || '';
					var q = s.input.value.trim();
					if (q.length >= (s.conf.minChars || 2)) {
						S.search(s.root, q);
					}
					s.input.focus();
				});
			});
			if (s.conf.autocomplete) {
				s.input.addEventListener('input', function () { autocomplete(s); });
			}
			s.list.addEventListener('click', function (e) {
				var a = e.target.closest('a.wingsuite-search__link');
				if (!a) {
					return;
				}
				var opt = a.closest('[role="option"]');
				var id = opt && opt.getAttribute('data-wss-post') ? parseInt(opt.getAttribute('data-wss-post'), 10) : 0;
				remember(s.lastQuery);
				beacon(s, s.lastQuery, id);
			});
			if (s.form) {
				s.form.addEventListener('submit', function () { remember(s.input.value.trim()); });
			}
		},
		params: function (s, params) {
			if (s.filter) {
				params.filter = s.filter;
			}
			hideSuggestions(s);
		},
		empty: function (s) {
			showSuggestions(s);
		},
		item: function (s, item, opt) {
			if (item.kind === 'post' && item.id) {
				opt.setAttribute('data-wss-post', String(item.id));
			}
		},
		rendered: function (s) {
			// The completions belong to what is typed, not to a result list: they
			// stay until the text changes (autocomplete() replaces them) or is cleared.
			var box = s.panel.querySelector('.wingsuite-search__complete');
			if (box && s.input.value.trim().length < 2) {
				box.textContent = '';
			}
		}
	});
})();
