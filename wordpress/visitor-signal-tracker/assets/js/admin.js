/**
 * Visitor Signal Tracker — admin dashboard (detail drawer + live refresh).
 * All visitor data is inserted with textContent, never innerHTML, because it
 * comes from website visitors.
 */
(function () {
	'use strict';

	var A = window.VST_ADMIN;
	if (!A) { return; }

	var drawer = document.getElementById('vst-drawer');
	var overlay = document.getElementById('vst-overlay');
	var body = document.getElementById('vst-drawer-body');
	var closeBtn = document.getElementById('vst-close');
	var lastFocus = null;

	function el(tag, cls, text) {
		var e = document.createElement(tag);
		if (cls) { e.className = cls; }
		if (text !== undefined && text !== null) { e.textContent = String(text); }
		return e;
	}

	function api(path) {
		return fetch(A.rest + path, {
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': A.nonce, 'Accept': 'application/json' }
		}).then(function (r) {
			if (!r.ok) { throw new Error('HTTP ' + r.status); }
			return r.json();
		});
	}

	var QUALITY_CLASS = { 'HUMAN': 'human', 'BOT': 'bot', 'VPN MISMATCH': 'vpn', 'INCOGNITO': 'incognito' };

	function badge(text, cls) {
		return el('span', 'vst-badge vst-badge--' + cls, text);
	}

	function section(title, rows) {
		var s = el('section', 'vst-d-section');
		s.appendChild(el('h3', null, title));
		var dl = el('dl', 'vst-dl');
		rows.forEach(function (r) {
			if (r[1] === '' || r[1] === null || r[1] === undefined) { return; }
			dl.appendChild(el('dt', null, r[0]));
			dl.appendChild(el('dd', null, r[1]));
		});
		s.appendChild(dl);
		return s;
	}

	function fmtDuration(s) {
		s = parseInt(s, 10) || 0;
		if (s < 60) { return s + 's'; }
		var m = Math.floor(s / 60);
		return m < 60 ? m + 'm ' + (s % 60) + 's' : Math.floor(m / 60) + 'h ' + (m % 60) + 'm';
	}

	function render(d) {
		body.textContent = '';

		var head = el('div', 'vst-d-head');
		var loc = [d.identity.city, d.identity.region, d.identity.country].filter(Boolean).join(', ');
		head.appendChild(el('h2', null, loc || 'Unknown location'));
		head.appendChild(el('code', 'vst-muted', d.visitor_id));
		var badges = el('div', 'vst-d-badges');
		badges.appendChild(badge(d.quality, QUALITY_CLASS[d.quality] || 'human'));
		if (d.lead.is_hot) { badges.appendChild(badge('HOT LEAD', 'hot')); }
		badges.appendChild(el('span', 'vst-status vst-status--' + d.lead.form_status, d.lead.form_status === 'submitted' ? 'Submitted' : 'Form not filled yet'));
		head.appendChild(badges);
		body.appendChild(head);

		var stats = el('div', 'vst-d-stats');
		[
			['First seen', d.activity.first_seen_ago],
			['Last seen', d.activity.last_seen_ago],
			['Sessions', d.activity.total_sessions],
			['Page views', d.activity.total_pageviews]
		].forEach(function (x) {
			var b = el('div', 'vst-d-stat');
			b.appendChild(el('strong', null, x[1]));
			b.appendChild(el('span', null, x[0]));
			stats.appendChild(b);
		});
		body.appendChild(stats);

		var q = el('section', 'vst-d-section');
		q.appendChild(el('h3', null, 'Traffic quality'));
		var ul = el('ul', 'vst-reasons');
		(d.reasons || []).forEach(function (r) { ul.appendChild(el('li', null, r)); });
		q.appendChild(ul);
		body.appendChild(q);

		var leadRows = [
			['Hot lead', d.lead.is_hot ? 'Yes — ' + d.lead.hot_reason : 'No'],
			['Became hot', d.lead.hot_at],
			['Form status', d.lead.form_status === 'submitted' ? 'Submitted (' + d.lead.form_submitted_at + ')' : 'Form not filled yet']
		];
		body.appendChild(section('Lead intent', leadRows));

		(d.lead.submissions || []).slice().reverse().forEach(function (sub) {
			var s = el('section', 'vst-d-section vst-d-sub');
			s.appendChild(el('h4', null, (sub.form || 'Form') + ' · ' + sub.source + ' · ' + sub.at + ' UTC' + (sub.page ? ' · ' + sub.page : '')));
			var dl = el('dl', 'vst-dl');
			var keys = Object.keys(sub.fields || {});
			if (!keys.length) { s.appendChild(el('p', 'vst-muted', 'No field values captured.')); }
			keys.forEach(function (k) {
				dl.appendChild(el('dt', null, k));
				dl.appendChild(el('dd', null, sub.fields[k]));
			});
			s.appendChild(dl);
			body.appendChild(s);
		});

		body.appendChild(section('Identity & network', [
			['IP address', d.identity.ip],
			['Location', loc],
			['Network / ISP', d.identity.isp],
			['ASN', d.identity.asn],
			['Connection', d.identity.connection_type],
			['IP timezone', d.identity.ip_timezone]
		]));

		body.appendChild(section('Device & browser', [
			['Device', d.device.device_type],
			['Operating system', d.device.os],
			['Browser', d.device.browser],
			['Screen', d.device.screen],
			['Browser timezone', d.device.browser_timezone],
			['Languages', d.device.languages],
			['User agent', d.device.user_agent]
		]));

		var t = el('section', 'vst-d-section');
		t.appendChild(el('h3', null, 'Session timeline'));
		var lastDay = null;
		var list = el('ol', 'vst-timeline');
		(d.timeline || []).forEach(function (s) {
			if (s.day !== lastDay) {
				lastDay = s.day;
				list.appendChild(el('li', 'vst-tl-day', 'Day ' + s.day));
			}
			var li = el('li', 'vst-tl-item' + (s.form_status === 'submitted' ? ' is-submitted' : ''));
			var top = el('div', 'vst-tl-top');
			top.appendChild(el('strong', null, s.started));
			top.appendChild(el('span', 'vst-muted', ' · ' + s.pageviews + ' pages · ' + fmtDuration(s.duration) + (s.form_status === 'submitted' ? ' · form submitted' : '')));
			li.appendChild(top);
			var src = [];
			if (s.referrer) { src.push('from ' + s.referrer); }
			if (s.utm && Object.keys(s.utm).length) {
				src.push('utm: ' + Object.keys(s.utm).map(function (k) { return k + '=' + s.utm[k]; }).join(', '));
			}
			if (src.length) { li.appendChild(el('div', 'vst-muted vst-small', src.join(' · '))); }
			var pages = el('ul', 'vst-tl-pages');
			(s.pages || []).forEach(function (p) {
				var pi = el('li');
				pi.appendChild(el('span', 'vst-muted', p.time + ' '));
				pi.appendChild(el('code', null, p.url));
				if (p.title) { pi.appendChild(el('span', 'vst-muted', ' — ' + p.title)); }
				pages.appendChild(pi);
			});
			li.appendChild(pages);
			list.appendChild(li);
		});
		if (!(d.timeline || []).length) { t.appendChild(el('p', 'vst-muted', 'No sessions recorded.')); }
		t.appendChild(list);
		body.appendChild(t);
	}

	function open(vid) {
		if (!drawer) { return; }
		lastFocus = document.activeElement;
		body.textContent = '';
		body.appendChild(el('p', 'vst-muted', 'Loading…'));
		overlay.hidden = false;
		drawer.classList.add('is-open');
		drawer.setAttribute('aria-hidden', 'false');
		closeBtn.focus();
		api('visitor/' + encodeURIComponent(vid)).then(render)['catch'](function (e) {
			body.textContent = '';
			body.appendChild(el('p', 'vst-err', 'Could not load visitor: ' + e.message));
		});
	}

	function close() {
		if (!drawer) { return; }
		drawer.classList.remove('is-open');
		drawer.setAttribute('aria-hidden', 'true');
		overlay.hidden = true;
		if (lastFocus) { lastFocus.focus(); }
	}

	document.addEventListener('click', function (e) {
		var row = e.target.closest ? e.target.closest('.vst-row') : null;
		if (row && row.getAttribute('data-vid') && !e.target.closest('a')) {
			open(row.getAttribute('data-vid'));
		}
	});
	document.addEventListener('keydown', function (e) {
		if (e.key === 'Escape') { close(); }
		if (e.key === 'Enter' && e.target.classList && e.target.classList.contains('vst-row')) {
			open(e.target.getAttribute('data-vid'));
		}
	});
	if (closeBtn) { closeBtn.addEventListener('click', close); }
	if (overlay) { overlay.addEventListener('click', close); }

	/* ---------- Live overview refresh ---------- */
	var cards = document.getElementById('vst-cards');
	var live = document.getElementById('vst-live');

	function refresh() {
		if (document.visibilityState !== 'visible') { return; }
		api('stats').then(function (s) {
			Array.prototype.forEach.call(cards.querySelectorAll('[data-stat]'), function (n) {
				var k = n.getAttribute('data-stat');
				if (s[k] !== undefined) { n.textContent = Number(s[k]).toLocaleString(); }
			});
			var total = 0;
			Object.keys(s.quality).forEach(function (k) { total += s.quality[k]; });
			Object.keys(s.quality).forEach(function (k) {
				var span = document.querySelector('[data-q="' + k + '"]');
				if (span) {
					var pct = total ? Math.round(s.quality[k] * 100 / total) : 0;
					span.textContent = s.quality[k].toLocaleString() + ' (' + pct + '%)';
					var fill = span.closest('.vst-bar').querySelector('.vst-bar__fill');
					if (fill) { fill.style.width = pct + '%'; }
				}
			});
			live.textContent = '';
			if (!s.live.length) {
				var tr0 = el('tr');
				var td0 = el('td', 'vst-muted', 'Nobody on the site right now.');
				td0.colSpan = 4;
				tr0.appendChild(td0);
				live.appendChild(tr0);
				return;
			}
			s.live.forEach(function (l) {
				var tr = el('tr', 'vst-row');
				tr.setAttribute('data-vid', l.vid);
				var a = el('td');
				a.appendChild(el('strong', null, l.where || l.vid.substr(0, 8)));
				a.appendChild(el('br'));
				a.appendChild(el('span', 'vst-muted', l.device));
				tr.appendChild(a);
				var b = el('td');
				b.appendChild(el('code', null, l.page));
				tr.appendChild(b);
				var c = el('td');
				c.appendChild(badge(l.quality, QUALITY_CLASS[l.quality] || 'human'));
				if (l.hot) { c.appendChild(document.createTextNode(' ')); c.appendChild(badge('HOT LEAD', 'hot')); }
				tr.appendChild(c);
				tr.appendChild(el('td', null, l.ago + ' ago'));
				live.appendChild(tr);
			});
		})['catch'](function () { /* keep the last values */ });
	}

	if (cards && live) {
		setInterval(refresh, 15000);
	}
})();
