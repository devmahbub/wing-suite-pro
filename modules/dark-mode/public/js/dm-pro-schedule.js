/* jshint esversion: 11 */
/**
 * Wing Suite Pro Dark Mode: schedule resolver.
 *
 * Printed inline before Free's before-paint script, which calls
 * window.wingsuiteDMSchedule(schedule, now) and uses what comes back as
 * today's dark window. Returns {start, end} ("HH:MM") or null for "no
 * schedule today" (weekday or date rules). With `sun` on, the window is
 * sunset → sunrise for the configured location, or the visitor's own
 * position when the browser has already granted it (the runtime asks for it
 * on the first switch click, never on load); without a position the fixed
 * times stay. The sun times are the NOAA solar equations, good to a minute.
 */
(function () {
	var DAYS = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];

	function pad(n) {
		return (n < 10 ? '0' : '') + n;
	}
	function toHM(minutes) {
		minutes = ((Math.round(minutes) % 1440) + 1440) % 1440;
		return pad(Math.floor(minutes / 60)) + ':' + pad(minutes % 60);
	}
	function inRange(mmdd, from, to) {
		// Ranges may wrap the year end (10-01 to 03-31).
		return from <= to ? (mmdd >= from && mmdd <= to) : (mmdd >= from || mmdd <= to);
	}
	function rad(d) {
		return d * Math.PI / 180;
	}
	function deg(r) {
		return r * 180 / Math.PI;
	}
	/** Sunrise and sunset in local minutes for a date and position (NOAA). */
	function sunTimes(date, lat, lng) {
		var start = new Date(date.getFullYear(), 0, 0);
		var doy = Math.floor((date - start) / 86400000);
		var tz = -date.getTimezoneOffset() / 60;
		var gamma = 2 * Math.PI / 365 * (doy - 1 + (12 - 12) / 24);
		var eqtime = 229.18 * (0.000075 + 0.001868 * Math.cos(gamma) - 0.032077 * Math.sin(gamma) - 0.014615 * Math.cos(2 * gamma) - 0.040849 * Math.sin(2 * gamma));
		var decl = 0.006918 - 0.399912 * Math.cos(gamma) + 0.070257 * Math.sin(gamma) - 0.006758 * Math.cos(2 * gamma) + 0.000907 * Math.sin(2 * gamma) - 0.002697 * Math.cos(3 * gamma) + 0.00148 * Math.sin(3 * gamma);
		var cosHa = (Math.cos(rad(90.833)) / (Math.cos(rad(lat)) * Math.cos(decl))) - Math.tan(rad(lat)) * Math.tan(decl);
		if (cosHa > 1 || cosHa < -1) {
			return null; // polar day or night: fall back to the fixed window
		}
		var ha = deg(Math.acos(cosHa));
		var sunrise = 720 - 4 * (lng + ha) - eqtime + tz * 60;
		var sunset = 720 - 4 * (lng - ha) - eqtime + tz * 60;
		return { rise: sunrise, set: sunset };
	}
	function position(s) {
		if (s.location && typeof s.location.lat === 'number') {
			return s.location;
		}
		try {
			var v = localStorage.getItem('wingsuite_dm_geo');
			if (v) {
				var p = JSON.parse(v);
				if (p && typeof p.lat === 'number' && typeof p.lng === 'number') {
					return p;
				}
			}
		} catch (e) { /* ignore */ }
		return null;
	}

	window.wingsuiteDMSchedule = function (s, now) {
		now = now || new Date();
		if (s.days && s.days.length && s.days.indexOf(DAYS[now.getDay()]) < 0) {
			// A window that started yesterday evening still counts in the early hours.
			var y = new Date(now.getTime() - 86400000);
			var a = s.start ? s.start.split(':') : ['18', '00'];
			var b = s.end ? s.end.split(':') : ['06', '00'];
			var overnight = (parseInt(a[0], 10) * 60 + parseInt(a[1], 10)) > (parseInt(b[0], 10) * 60 + parseInt(b[1], 10));
			var early = now.getHours() * 60 + now.getMinutes() < (parseInt(b[0], 10) * 60 + parseInt(b[1], 10));
			if (!(overnight && early && s.days.indexOf(DAYS[y.getDay()]) >= 0)) {
				return null;
			}
		}
		if (s.dates && s.dates.length) {
			var mmdd = pad(now.getMonth() + 1) + '-' + pad(now.getDate());
			var ok = false;
			for (var i = 0; i < s.dates.length; i++) {
				if (s.dates[i] && s.dates[i].length === 2 && inRange(mmdd, s.dates[i][0], s.dates[i][1])) {
					ok = true;
					break;
				}
			}
			if (!ok) {
				return null;
			}
		}
		var out = { start: s.start, end: s.end };
		if (s.sun) {
			var pos = position(s);
			if (pos) {
				var t = sunTimes(now, pos.lat, pos.lng);
				if (t) {
					out.start = toHM(t.set);
					out.end = toHM(t.rise);
				}
			}
		}
		return out;
	};
})();
