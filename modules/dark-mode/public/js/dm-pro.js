/* jshint esversion: 11 */
/**
 * Wing Suite Pro Dark Mode: runtime extras.
 *
 * Loads deferred beside Free's runtime (dm-core.js) and acts on its events:
 *  - floating switch: tooltip, attention effect, drag (position kept in
 *    localStorage), delayed appearance, auto-hide, phone variant sync
 *  - file swapping on every mode change (window.wingsuiteDMSwap from the
 *    inline head script)
 *  - custom CSS media flip and the custom JS hooks (window.wingsuiteDMHooks)
 *  - sunset schedule: asks for the position on the first switch click when
 *    no location is configured, re-resolves at midnight
 *  - analytics beacons: one page view, one per user switch
 */
(function () {
	'use strict';

	var c = window.wingsuiteDM;
	if (!c || !c.pro) {
		return;
	}
	var html = document.documentElement;
	var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

	function isDark() {
		return html.classList.contains('wingsuite-dark');
	}
	function isMobile() {
		return window.innerWidth <= 782;
	}

	// ------------------------------------------------------------------ custom CSS / JS, swapping

	document.addEventListener('wingsuite:darkmode:before', function (e) {
		var d = e.detail || {};
		if (window.wingsuiteDMHooks && typeof window.wingsuiteDMHooks.before === 'function') {
			try {
				window.wingsuiteDMHooks.before(!!d.dark, d.mode, d.source);
			} catch (err) { /* user code */ }
		}
	});
	document.addEventListener('wingsuite:darkmode', function (e) {
		var d = e.detail || {};
		var css = document.getElementById('wingsuite-dm-custom-css');
		if (css) {
			css.media = d.dark ? 'all' : 'not all';
		}
		if (typeof window.wingsuiteDMSwap === 'function') {
			window.wingsuiteDMSwap(!!d.dark);
		}
		if (window.wingsuiteDMHooks && typeof window.wingsuiteDMHooks.after === 'function') {
			try {
				window.wingsuiteDMHooks.after(!!d.dark, d.mode, d.source);
			} catch (err) { /* user code */ }
		}
		if (d.source === 'user' && c.analytics) {
			beacon('toggle', !!d.dark);
		}
	});

	// ------------------------------------------------------------------ analytics

	function beacon(ev, dark) {
		if (!c.analytics) {
			return;
		}
		var body = JSON.stringify({ ev: ev, dark: dark, device: isMobile() ? 'mobile' : 'desktop' });
		try {
			if (navigator.sendBeacon) {
				navigator.sendBeacon(c.analytics, new Blob([body], { type: 'application/json' }));
			} else if (window.fetch) {
				fetch(c.analytics, { method: 'POST', body: body, headers: { 'Content-Type': 'application/json' }, keepalive: true, credentials: 'omit' });
			}
		} catch (e) { /* ignore */ }
	}

	// ------------------------------------------------------------------ schedule: position + midnight

	function geoAsk() {
		if (!c.schedule || !c.schedule.on || !c.schedule.sun || c.schedule.location || !navigator.geolocation) {
			return;
		}
		try {
			if (localStorage.getItem('wingsuite_dm_geo') || localStorage.getItem('wingsuite_dm_geo_asked')) {
				return;
			}
			localStorage.setItem('wingsuite_dm_geo_asked', '1');
		} catch (e) {
			return;
		}
		navigator.geolocation.getCurrentPosition(function (pos) {
			try {
				localStorage.setItem('wingsuite_dm_geo', JSON.stringify({ lat: Math.round(pos.coords.latitude * 100) / 100, lng: Math.round(pos.coords.longitude * 100) / 100 }));
			} catch (e) { /* ignore */ }
		}, function () { /* refused: the fixed times stay */ }, { maximumAge: 86400000, timeout: 8000 });
	}
	document.addEventListener('click', function (e) {
		if (e.target && e.target.closest && e.target.closest('[data-wingsuite-dm-switch]')) {
			geoAsk();
		}
	}, true);
	if (c.schedule && c.schedule.on && typeof window.wingsuiteDMSchedule === 'function') {
		var midnight = function () {
			var now = new Date();
			var next = new Date(now.getFullYear(), now.getMonth(), now.getDate() + 1, 0, 0, 5);
			setTimeout(function () {
				var r = window.wingsuiteDMSchedule(c.schedule, new Date());
				if (r && r.start && r.end) {
					c.schedule.start = r.start;
					c.schedule.end = r.end;
				}
				midnight();
			}, next - now);
		};
		midnight();
	}

	// ------------------------------------------------------------------ floating switch extras

	function floating() {
		var wrap = document.querySelector('.wingsuite-dm-floating');
		if (!wrap) {
			return;
		}
		var delay = parseInt(wrap.getAttribute('data-wsdm-delay') || '0', 10);
		var autohide = parseInt(wrap.getAttribute('data-wsdm-autohide') || '0', 10);
		var attention = wrap.getAttribute('data-wsdm-attention') || '';

		var show = function () {
			wrap.classList.remove('wingsuite-dm-floating--pending');
			wrap.classList.add('wingsuite-dm-floating--shown');
			if (attention && !reduce) {
				setTimeout(function () {
					wrap.setAttribute('data-wsdm-attention-on', attention);
					setTimeout(function () { wrap.removeAttribute('data-wsdm-attention-on'); }, 4500);
				}, 600);
			}
			if (autohide > 0) {
				armAutohide();
			}
		};
		if (delay > 0) {
			setTimeout(show, delay * 1000);
		} else {
			show();
		}

		var hideTimer = null;
		function armAutohide() {
			clearTimeout(hideTimer);
			wrap.classList.remove('wingsuite-dm-floating--hidden');
			hideTimer = setTimeout(function () {
				if (wrap.classList.contains('wingsuite-dm-floating--dragging')) {
					armAutohide();
					return;
				}
				if (wrap.classList.contains('wingsuite-dm-floating--moved')) {
					// Dragged away from its corner: slide to the nearer side edge,
					// leaving the same 14px sliver the stylesheet leaves in a corner.
					var r = wrap.getBoundingClientRect();
					var toLeft = r.left + r.width / 2 < window.innerWidth / 2;
					var shift = toLeft ? -(r.right - 14) : (window.innerWidth - r.left - 14);
					wrap.style.setProperty('--wsdm-hide-x', Math.round(shift) + 'px');
				}
				wrap.classList.add('wingsuite-dm-floating--hidden');
			}, autohide * 1000);
		}
		if (autohide > 0) {
			['mouseenter', 'focusin', 'touchstart'].forEach(function (ev) {
				wrap.addEventListener(ev, armAutohide, { passive: true });
			});
			var scrollPending = false;
			window.addEventListener('scroll', function () {
				if (scrollPending) {
					return;
				}
				scrollPending = true;
				requestAnimationFrame(function () {
					scrollPending = false;
					if (wrap.classList.contains('wingsuite-dm-floating--hidden')) {
						armAutohide();
					}
				});
			}, { passive: true });
		}

		// Drag: pointer events, position stored as left/top in viewport pixels.
		if (wrap.getAttribute('data-wsdm-drag') === '1') {
			var key = 'wingsuite_dm_pos';
			var apply = function (p) {
				wrap.style.left = Math.max(0, Math.min(window.innerWidth - wrap.offsetWidth, p.x)) + 'px';
				wrap.style.top = Math.max(0, Math.min(window.innerHeight - wrap.offsetHeight, p.y)) + 'px';
				wrap.style.right = 'auto';
				wrap.style.bottom = 'auto';
				wrap.classList.add('wingsuite-dm-floating--moved');
			};
			try {
				var saved = JSON.parse(localStorage.getItem(key) || 'null');
				if (saved && typeof saved.x === 'number') {
					apply(saved);
				}
			} catch (e) { /* ignore */ }
			// A press becomes a drag only after the pointer has travelled a few
			// pixels. Until then nothing is captured, so a plain click reaches the
			// switch as usual (capturing on pointerdown retargeted the click to the
			// wrapper and the switch stopped toggling).
			var drag = null;
			wrap.addEventListener('pointerdown', function (e) {
				if (e.button !== 0 && e.pointerType === 'mouse') {
					return;
				}
				var r = wrap.getBoundingClientRect();
				drag = { dx: e.clientX - r.left, dy: e.clientY - r.top, sx: e.clientX, sy: e.clientY, moved: false, id: e.pointerId };
			});
			window.addEventListener('pointermove', function (e) {
				if (!drag || drag.id !== e.pointerId) {
					return;
				}
				if (!drag.moved) {
					if (Math.abs(e.clientX - drag.sx) < 6 && Math.abs(e.clientY - drag.sy) < 6) {
						return;
					}
					drag.moved = true;
					wrap.classList.add('wingsuite-dm-floating--dragging');
					try {
						wrap.setPointerCapture(e.pointerId);
					} catch (err) { /* pointer already gone */ }
				}
				apply({ x: e.clientX - drag.dx, y: e.clientY - drag.dy });
			});
			var end = function (e) {
				if (!drag || drag.id !== e.pointerId) {
					return;
				}
				var moved = drag.moved;
				drag = null;
				wrap.classList.remove('wingsuite-dm-floating--dragging');
				if (moved) {
					try {
						localStorage.setItem(key, JSON.stringify({ x: parseInt(wrap.style.left, 10), y: parseInt(wrap.style.top, 10) }));
					} catch (err) { /* ignore */ }
					// The click that ends a drag must not toggle the mode.
					var stop = function (ev) {
						ev.stopPropagation();
						ev.preventDefault();
					};
					window.addEventListener('click', stop, { capture: true, once: true });
					setTimeout(function () {
						window.removeEventListener('click', stop, true);
					}, 80);
				}
			};
			window.addEventListener('pointerup', end);
			window.addEventListener('pointercancel', end);
			window.addEventListener('resize', function () {
				if (wrap.classList.contains('wingsuite-dm-floating--moved')) {
					apply({ x: parseInt(wrap.style.left, 10) || 0, y: parseInt(wrap.style.top, 10) || 0 });
				}
			});
		}
	}

	function boot() {
		floating();
		if (c.analytics) {
			beacon('view', isDark());
		}
		if (window.wingsuiteDMHooks && typeof window.wingsuiteDMHooks.after === 'function') {
			try {
				window.wingsuiteDMHooks.after(isDark(), c.state ? c.state.mode : c.mode, 'load');
			} catch (err) { /* user code */ }
		}
	}
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', boot);
	} else {
		boot();
	}
})();
