/**
 * Visitor Signal Tracker — frontend tracker.
 * Vanilla JS, no dependencies, loaded with "defer". All network calls use
 * navigator.sendBeacon (or fetch keepalive) so they never block the page.
 */
(function () {
	'use strict';

	var C = window.VST_CONFIG;
	if (!C || !C.endpoint || window.__vstLoaded) {
		return;
	}
	window.__vstLoaded = true;

	var SESSION_GAP = 30 * 60 * 1000; // 30 minutes of inactivity = new session.
	var PING_EVERY = 60 * 1000;
	var MAX_PINGS = 30;
	var UUID_RE = /^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/;
	var SENSITIVE = /pass|pwd|card|cvv|cvc|iban|otp|token|nonce|captcha|security|honeypot/i;

	/* ---------------- helpers ---------------- */

	function uuid() {
		if (window.crypto && typeof window.crypto.randomUUID === 'function') {
			return window.crypto.randomUUID();
		}
		var b = new Uint8Array(16);
		(window.crypto || window.msCrypto).getRandomValues(b);
		b[6] = (b[6] & 0x0f) | 0x40;
		b[8] = (b[8] & 0x3f) | 0x80;
		var h = [];
		for (var i = 0; i < 16; i++) {
			h.push((b[i] + 0x100).toString(16).substr(1));
		}
		return h.slice(0, 4).join('') + '-' + h.slice(4, 6).join('') + '-' + h.slice(6, 8).join('') + '-' + h.slice(8, 10).join('') + '-' + h.slice(10).join('');
	}

	function lsGet(k) {
		try { return window.localStorage.getItem(k); } catch (e) { return null; }
	}
	function lsSet(k, v) {
		try { window.localStorage.setItem(k, v); } catch (e) { /* storage blocked */ }
	}
	function getCookie(name) {
		var m = document.cookie.match(new RegExp('(?:^|;\\s*)' + name + '=([^;]*)'));
		return m ? decodeURIComponent(m[1]) : null;
	}
	function setCookie(name, value, days) {
		var d = new Date(Date.now() + days * 864e5);
		document.cookie = name + '=' + encodeURIComponent(value) + '; expires=' + d.toUTCString() + '; path=/; SameSite=Lax' + (C.secure ? '; Secure' : '');
	}

	function dntOn() {
		return navigator.doNotTrack === '1' || window.doNotTrack === '1' || navigator.globalPrivacyControl === true;
	}
	function hasConsent() {
		return !C.requireConsent || window.vstConsent === true || getCookie('vst_consent') === '1';
	}

	/* ---------------- identity ---------------- */

	function visitorId() {
		var id = getCookie('vst_vid');
		if (!id || !UUID_RE.test(id)) {
			id = lsGet('vst_vid');
		}
		if (!id || !UUID_RE.test(id)) {
			id = uuid();
		}
		setCookie('vst_vid', id, 400); // Refresh the cookie on every visit.
		lsSet('vst_vid', id);
		return id;
	}

	var sessionState = null;
	function session() {
		if (sessionState) {
			return sessionState;
		}
		var now = Date.now();
		var s = null;
		try { s = JSON.parse(lsGet('vst_sess') || 'null'); } catch (e) { s = null; }
		if (!s || !UUID_RE.test(s.id || '') || now - (s.last || 0) > SESSION_GAP) {
			s = { id: uuid(), last: now, it: 0 };
		}
		s.last = now;
		lsSet('vst_sess', JSON.stringify(s));
		sessionState = s;
		return s;
	}
	function touchSession(addInteraction) {
		var s = session();
		s.last = Date.now();
		if (addInteraction) {
			s.it = (s.it || 0) + 1;
		}
		lsSet('vst_sess', JSON.stringify(s));
	}

	/* ---------------- signals ---------------- */

	function connection() {
		var c = navigator.connection || navigator.mozConnection || navigator.webkitConnection;
		return c ? { type: c.type || '', effectiveType: c.effectiveType || '' } : {};
	}

	function languages() {
		var l = navigator.languages && navigator.languages.length ? navigator.languages : [navigator.language || ''];
		return Array.prototype.slice.call(l, 0, 6);
	}

	function timezone() {
		try { return Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) { return ''; }
	}

	function withTimeout(promise, ms, fallback) {
		return new Promise(function (resolve) {
			var done = false;
			var t = setTimeout(function () { if (!done) { done = true; resolve(fallback); } }, ms);
			promise.then(function (v) { if (!done) { done = true; clearTimeout(t); resolve(v); } }, function () {
				if (!done) { done = true; clearTimeout(t); resolve(fallback); }
			});
		});
	}

	/** Client hints (Chromium): real Windows 11 / Android versions, device model, brand. */
	function clientHints() {
		var d = navigator.userAgentData;
		if (!d || typeof d.getHighEntropyValues !== 'function') {
			return Promise.resolve(null);
		}
		return d.getHighEntropyValues(['platformVersion', 'model']).then(function (h) {
			return {
				platform: d.platform || h.platform || '',
				platformVersion: h.platformVersion || '',
				mobile: !!d.mobile,
				model: h.model || '',
				brands: (d.brands || []).map(function (b) { return { brand: b.brand }; })
			};
		});
	}

	/**
	 * Private-browsing heuristic. Resolves true / false, or null when unknown.
	 * Chromium: incognito gets a much smaller temporary-storage quota.
	 * Firefox: no service workers / OPFS in private windows.
	 * Safari: OPFS (storage.getDirectory) fails in private windows.
	 */
	function incognito() {
		return new Promise(function (resolve) {
			var ua = navigator.userAgent;
			var isFirefox = /Firefox\//.test(ua);
			var isChromium = !!window.chrome || /Chrome\//.test(ua);
			var isSafari = /Safari\//.test(ua) && !isChromium && !isFirefox;

			if (isChromium && navigator.webkitTemporaryStorage && navigator.webkitTemporaryStorage.queryUsageAndQuota) {
				navigator.webkitTemporaryStorage.queryUsageAndQuota(function (_u, quota) {
					var limit = (window.performance && window.performance.memory && window.performance.memory.jsHeapSizeLimit) || 1073741824;
					resolve(Math.round(quota / 1048576) < Math.round(limit / 1048576) * 2);
				}, function () { resolve(null); });
				return;
			}
			if (isFirefox) {
				if (navigator.serviceWorker === undefined) { resolve(true); return; }
				if (navigator.storage && navigator.storage.getDirectory) {
					navigator.storage.getDirectory().then(function () { resolve(false); }, function () { resolve(true); });
					return;
				}
				resolve(null);
				return;
			}
			if (isSafari && navigator.storage && navigator.storage.getDirectory) {
				navigator.storage.getDirectory().then(function () { resolve(false); }, function (e) {
					resolve(!!(e && /unknown transient reason/i.test(String(e.message))));
				});
				return;
			}
			resolve(null);
		});
	}

	/* ---------------- transport ---------------- */

	var vid, base = null, pageStart = Date.now();

	function send(type, extra) {
		var s = session();
		var payload = {
			v: 1,
			type: type,
			vid: vid,
			sid: s.id,
			url: location.pathname + location.search,
			title: document.title ? document.title.substring(0, 150) : '',
			ref: document.referrer || '',
			it: s.it || 0,
			dur: Math.round((Date.now() - pageStart) / 1000)
		};
		if (base) {
			for (var k in base) {
				if (Object.prototype.hasOwnProperty.call(base, k)) { payload[k] = base[k]; }
			}
		}
		if (extra) {
			for (var j in extra) {
				if (Object.prototype.hasOwnProperty.call(extra, j)) { payload[j] = extra[j]; }
			}
		}
		var body = JSON.stringify(payload);
		var sent = false;
		try {
			if (navigator.sendBeacon) {
				sent = navigator.sendBeacon(C.endpoint, new Blob([body], { type: 'text/plain;charset=UTF-8' }));
			}
		} catch (e) { sent = false; }
		if (!sent && window.fetch) {
			try {
				window.fetch(C.endpoint, {
					method: 'POST',
					body: body,
					keepalive: true,
					credentials: 'same-origin',
					headers: { 'Content-Type': 'text/plain;charset=UTF-8' }
				})['catch'](function () {});
			} catch (e2) { /* ignore */ }
		}
	}

	/* ---------------- forms ---------------- */

	function ignored(form) {
		if (!C.ignoreForms) { return false; }
		try { return form.matches(C.ignoreForms); } catch (e) { return false; }
	}

	function special(form) {
		var c = form.classList;
		return c.contains('wpcf7-form') || c.contains('wpforms-form') || c.contains('elementor-form');
	}

	function formName(form) {
		return (form.getAttribute('aria-label') || form.getAttribute('name') || form.id || form.getAttribute('action') || 'form').substring(0, 120);
	}

	function labelFor(el) {
		if (el.id) {
			var l = document.querySelector('label[for="' + (window.CSS && CSS.escape ? CSS.escape(el.id) : el.id) + '"]');
			if (l && l.textContent.trim()) { return l.textContent.trim().substring(0, 60); }
		}
		return el.getAttribute('aria-label') || el.getAttribute('placeholder') || el.name || '';
	}

	function collectFields(form) {
		var out = {};
		if (!C.captureFields) { return out; }
		var n = 0;
		var els = form.elements || [];
		for (var i = 0; i < els.length && n < 40; i++) {
			var el = els[i];
			var t = (el.type || '').toLowerCase();
			if (!el.name || el.disabled || /^(password|hidden|file|submit|button|reset|image)$/.test(t)) { continue; }
			if (SENSITIVE.test(el.name) || SENSITIVE.test(el.id || '')) { continue; }
			if ((t === 'checkbox' || t === 'radio') && !el.checked) { continue; }
			var val = el.tagName === 'SELECT' && el.multiple
				? Array.prototype.filter.call(el.options, function (o) { return o.selected; }).map(function (o) { return o.value; }).join(', ')
				: String(el.value || '');
			if (val === '') { continue; }
			var key = labelFor(el) || el.name;
			out[key] = out[key] ? out[key] + ', ' + val.substring(0, 1000) : val.substring(0, 1000);
			n++;
		}
		return out;
	}

	function tagForm(form) {
		if (!form || form.nodeName !== 'FORM' || ignored(form) || form.querySelector('input[name="vst_visitor_id"]')) {
			return;
		}
		var h = document.createElement('input');
		h.type = 'hidden';
		h.name = 'vst_visitor_id';
		h.value = vid;
		form.appendChild(h);
	}

	function tagAllForms(root) {
		var forms = (root || document).querySelectorAll ? (root || document).querySelectorAll('form') : [];
		for (var i = 0; i < forms.length; i++) { tagForm(forms[i]); }
	}

	function bindForms() {
		tagAllForms(document);
		if (window.MutationObserver) {
			new MutationObserver(function (muts) {
				for (var i = 0; i < muts.length; i++) {
					for (var j = 0; j < muts[i].addedNodes.length; j++) {
						var n = muts[i].addedNodes[j];
						if (n.nodeType === 1) {
							if (n.nodeName === 'FORM') { tagForm(n); } else { tagAllForms(n); }
						}
					}
				}
			}).observe(document.documentElement, { childList: true, subtree: true });
		}

		// Generic HTML forms.
		document.addEventListener('submit', function (e) {
			var form = e.target;
			if (!form || form.nodeName !== 'FORM' || ignored(form) || special(form)) { return; }
			if (typeof form.checkValidity === 'function' && !form.checkValidity()) { return; }
			send('form', { src: 'html', form: formName(form), fields: collectFields(form) });
		}, true);

		// Contact Form 7: only after the mail was really sent.
		document.addEventListener('wpcf7mailsent', function (e) {
			var form = e.target && e.target.querySelector ? e.target.querySelector('form') || e.target : null;
			send('form', { src: 'cf7', form: 'CF7 #' + ((e.detail && e.detail.contactFormId) || ''), fields: form && form.nodeName === 'FORM' ? collectFields(form) : {} });
		}, false);

		// WPForms + Elementor fire jQuery events after a successful AJAX submit.
		if (window.jQuery) {
			window.jQuery(document).on('wpformsAjaxSubmitSuccess', function (e) {
				var form = e.target && e.target.nodeName === 'FORM' ? e.target : null;
				send('form', { src: 'wpforms', form: form ? formName(form) : 'WPForms', fields: form ? collectFields(form) : {} });
			});
			window.jQuery(document).on('submit_success', '.elementor-form', function (e) {
				var form = e.currentTarget && e.currentTarget.nodeName === 'FORM' ? e.currentTarget : null;
				send('form', { src: 'elementor', form: form ? formName(form) : 'Elementor form', fields: form ? collectFields(form) : {} });
			});
		}
	}

	/* ---------------- lifecycle ---------------- */

	function bindActivity() {
		var lastScroll = 0;
		var onAct = function () { touchSession(true); };
		['pointerdown', 'keydown', 'touchstart'].forEach(function (ev) {
			window.addEventListener(ev, onAct, { passive: true, capture: true });
		});
		window.addEventListener('scroll', function () {
			var n = Date.now();
			if (n - lastScroll > 1000) { lastScroll = n; touchSession(true); }
		}, { passive: true });

		var pings = 0;
		setInterval(function () {
			if (document.visibilityState === 'visible' && pings < MAX_PINGS) {
				pings++;
				touchSession(false);
				send('ping');
			}
		}, PING_EVERY);

		var left = false;
		var leave = function () {
			if (!left) { left = true; send('leave'); }
		};
		document.addEventListener('visibilitychange', function () {
			if (document.visibilityState === 'hidden') { leave(); } else { left = false; }
		});
		window.addEventListener('pagehide', leave);
	}

	function start() {
		if (C.respectDnt && dntOn()) { return; }
		if (!hasConsent()) { return; }
		if (window.__vstStarted) { return; }
		window.__vstStarted = true;

		vid = visitorId();
		session();
		bindForms();
		bindActivity();

		Promise.all([
			withTimeout(incognito(), 1200, null),
			withTimeout(clientHints(), 1200, null)
		]).then(function (r) {
			base = {
				screen: (window.screen ? window.screen.width + 'x' + window.screen.height : ''),
				tz: timezone(),
				langs: languages(),
				conn: connection(),
				wd: navigator.webdriver === true,
				touch: navigator.maxTouchPoints || 0,
				inc: r[0],
				hints: r[1]
			};
			send('pageview');
		});
	}

	// Public API: call VST.consent() from your cookie banner when "Require consent" is on.
	window.VST = {
		consent: function () {
			window.vstConsent = true;
			setCookie('vst_consent', '1', 365);
			start();
		},
		visitorId: function () { return vid || null; }
	};

	var boot = function () {
		if ('requestIdleCallback' in window) {
			window.requestIdleCallback(start, { timeout: 2000 });
		} else {
			setTimeout(start, 1);
		}
	};
	if (document.readyState === 'complete') {
		boot();
	} else {
		window.addEventListener('load', boot);
	}
})();
