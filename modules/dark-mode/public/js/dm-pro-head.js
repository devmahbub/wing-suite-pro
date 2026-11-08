/* jshint esversion: 11 */
/**
 * Wing Suite Pro Dark Mode: file swapper (inline, right after Free's
 * before-paint script).
 *
 * Defines window.wingsuiteDMSwap(dark) and, when the page starts dark,
 * swaps images and videos as they are parsed so the first paint already
 * shows the dark files. Three ways an element qualifies: its `data-wsdm-dark-src`
 * attribute, a replacement pair whose light file it uses (compared by path,
 * ignoring WordPress's -300x200 size suffix and the query string), or a
 * replacement selector it matches. The light values are kept in data
 * attributes so the swap reverses cleanly.
 */
(function () {
	var c = window.wingsuiteDM;
	if (!c || !document.documentElement) {
		return;
	}
	var pairs = c.replace || [];
	var html = document.documentElement;

	function normalize(url) {
		if (!url) {
			return '';
		}
		try {
			var a = new URL(url, location.href);
			return a.pathname.replace(/-\d+x\d+(\.[a-z0-9]+)$/i, '$1').toLowerCase();
		} catch (e) {
			return String(url).split('?')[0].toLowerCase();
		}
	}
	var byPath = {};
	var selectors = [];
	pairs.forEach(function (p) {
		if (p.light && p.dark) {
			byPath[normalize(p.light)] = p.dark;
		}
		if (p.selector && p.dark) {
			selectors.push(p);
		}
	});

	function darkFor(el) {
		var attr = el.getAttribute('data-wsdm-dark-src');
		if (attr) {
			return attr;
		}
		var src = el.getAttribute('data-wsdm-light') || el.getAttribute('src') || el.getAttribute('poster') || (el.tagName === 'SOURCE' ? (el.getAttribute('srcset') || '').split(/[\s,]/)[0] : '');
		var hit = byPath[normalize(src)];
		if (hit) {
			return hit;
		}
		for (var i = 0; i < selectors.length; i++) {
			try {
				if (el.matches(selectors[i].selector) || (el.tagName === 'SOURCE' && el.parentNode && el.parentNode.matches && el.parentNode.matches(selectors[i].selector))) {
					return selectors[i].dark;
				}
			} catch (e) { /* bad selector */ }
		}
		return '';
	}

	function swapOne(el, dark) {
		var tag = el.tagName;
		if (tag !== 'IMG' && tag !== 'SOURCE' && tag !== 'VIDEO') {
			return;
		}
		var target = darkFor(el);
		if (!target) {
			return;
		}
		var isDark = el.getAttribute('data-wsdm-swapped') === '1';
		if (dark && !isDark) {
			if (tag === 'VIDEO') {
				if (el.hasAttribute('poster')) {
					el.setAttribute('data-wsdm-light-poster', el.getAttribute('poster'));
					el.setAttribute('poster', target);
				}
				if (el.hasAttribute('src')) {
					el.setAttribute('data-wsdm-light', el.getAttribute('src'));
					el.setAttribute('src', target);
					el.load();
				}
			} else {
				if (el.hasAttribute('src')) {
					el.setAttribute('data-wsdm-light', el.getAttribute('src'));
					el.setAttribute('src', target);
				}
				if (el.hasAttribute('srcset')) {
					el.setAttribute('data-wsdm-light-srcset', el.getAttribute('srcset'));
					el.setAttribute('srcset', target);
				}
				if (tag === 'SOURCE' && el.parentNode && el.parentNode.tagName === 'VIDEO') {
					el.parentNode.load();
				}
			}
			el.setAttribute('data-wsdm-swapped', '1');
		} else if (!dark && isDark) {
			if (el.hasAttribute('data-wsdm-light')) {
				el.setAttribute('src', el.getAttribute('data-wsdm-light'));
			}
			if (el.hasAttribute('data-wsdm-light-srcset')) {
				el.setAttribute('srcset', el.getAttribute('data-wsdm-light-srcset'));
			}
			if (el.hasAttribute('data-wsdm-light-poster')) {
				el.setAttribute('poster', el.getAttribute('data-wsdm-light-poster'));
			}
			if (tag === 'VIDEO' || (tag === 'SOURCE' && el.parentNode && el.parentNode.tagName === 'VIDEO')) {
				(tag === 'VIDEO' ? el : el.parentNode).load();
			}
			el.removeAttribute('data-wsdm-swapped');
		}
	}

	function swapAll(dark) {
		var all = document.querySelectorAll('img,source,video');
		for (var i = 0; i < all.length; i++) {
			swapOne(all[i], dark);
		}
	}

	window.wingsuiteDMSwap = swapAll;

	// Dark at load: catch elements as the parser adds them.
	if (html.classList.contains('wingsuite-dark') && window.MutationObserver) {
		var mo = new MutationObserver(function (muts) {
			for (var m = 0; m < muts.length; m++) {
				var added = muts[m].addedNodes;
				for (var j = 0; j < added.length; j++) {
					var n = added[j];
					if (n.nodeType !== 1) {
						continue;
					}
					swapOne(n, true);
					if (n.querySelectorAll) {
						var inner = n.querySelectorAll('img,source,video');
						for (var k = 0; k < inner.length; k++) {
							swapOne(inner[k], true);
						}
					}
				}
			}
		});
		mo.observe(html, { childList: true, subtree: true });
		c.swapObserver = mo;
		document.addEventListener('DOMContentLoaded', function () {
			swapAll(true);
		}, { once: true });
	}
})();
