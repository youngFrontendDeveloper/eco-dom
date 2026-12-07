(function () {
	'use strict';

	var cfg = window.WCM_CFG || {};
	var root = document.getElementById('wcm-root');

	if (!root) {
		return;
	}

	var STORAGE_KEY = 'wcm_consent';
	var cookieName = cfg.cookieName || 'wcm_consent';

	function readCookie(name) {
		var pattern = new RegExp('(?:^|; )' + name.replace(/([.*+?^${}()|[\]\\])/g, '\\$1') + '=([^;]*)');
		var match = document.cookie.match(pattern);
		return match ? decodeURIComponent(match[1]) : '';
	}

	function writeCookie(name, value, days) {
		var expires = '';

		if (days > 0) {
			var d = new Date();
			d.setTime(d.getTime() + days * 864e5);
			expires = '; expires=' + d.toUTCString();
		}

		var secure = location.protocol === 'https:' ? '; secure' : '';
		document.cookie = name + '=' + encodeURIComponent(value) + expires + '; path=/; samesite=lax' + secure;
	}

	function readDecision() {
		var raw = '';

		try {
			raw = window.localStorage.getItem(STORAGE_KEY) || '';
		} catch (e) {
			raw = '';
		}

		if (raw) {
			try {
				var stored = JSON.parse(raw);

				if (stored && typeof stored === 'object' && isValid(stored)) {
					return stored;
				}
			} catch (e) {
				raw = '';
			}
		}

		raw = readCookie(cookieName);

		if (!raw) {
			return null;
		}

		try {
			var cookie = JSON.parse(raw);
			return cookie && typeof cookie === 'object' ? cookie : null;
		} catch (e) {
			return null;
		}
	}

	function isValid(decision) {
		if (!decision || !decision.v || !decision.t) {
			return false;
		}

		var timestamp = Number(decision.t);
		var retentionDays = Number(cfg.retentionDays);

		if (!isFinite(timestamp) || timestamp <= 0 || timestamp > (Date.now() / 1000) + 300) {
			return false;
		}

		if (!(retentionDays > 0)) {
			retentionDays = 3650;
		}

		if ((Date.now() / 1000 - timestamp) > retentionDays * 86400) {
			return false;
		}

		return String(decision.v) === String(cfg.version)
			|| (cfg.allowedVersions || []).indexOf(String(decision.v)) !== -1;
	}

	function currentState() {
		var decision = readDecision();

		if (isValid(decision) && decision.c) {
			return {
				technical: true,
				analytics: !!decision.c.analytics,
				marketing: !!decision.c.marketing,
				uid: decision.u || '',
				version: decision.v,
				valid: true
			};
		}

		return { technical: true, analytics: false, marketing: false, uid: '', version: '', valid: false };
	}

	var current = currentState();
	var panel = root.querySelector('.wcm__panel');

	function showBanner() {
		root.hidden = false;
		root.setAttribute('data-wcm-visible', '1');
	}

	function hideBanner() {
		root.hidden = true;
		root.setAttribute('data-wcm-visible', '0');
	}

	function openPanel() {
		if (!panel) {
			return;
		}

		panel.hidden = false;

		var first = panel.querySelector('input[data-wcm-category="analytics"]');

		if (first) {
			first.focus();
		}
	}

	function collectFromPanel() {
		var choices = { technical: true, analytics: false, marketing: false };

		panel.querySelectorAll('input[data-wcm-category]').forEach(function (input) {
			var key = input.getAttribute('data-wcm-category');

			if (key === 'technical') {
				return;
			}

			choices[key] = !!input.checked;
		});

		return choices;
	}

	function persist(decision) {
		var json = JSON.stringify(decision);

		try {
			window.localStorage.setItem(STORAGE_KEY, json);
		} catch (e) {
			/* приватный режим — остаётся cookie */
		}

		var retentionDays = Number(cfg.retentionDays);
		writeCookie(cookieName, json, retentionDays > 0 ? retentionDays : 3650);
	}

	function submit(action, choices) {
		var body = { action: action };

		if (choices) {
			body.choices = choices;
		}

		if (current.uid) {
			body.uid = current.uid;
		}

		return window.fetch(cfg.restUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': cfg.nonce
			},
			body: JSON.stringify(body)
		}).then(function (response) {
			return response.json().then(function (data) {
				if (!response.ok || !data || data.ok !== true) {
					throw new Error(data && data.message ? data.message : 'Consent request failed');
				}

				return data;
			});
		});
	}

	function apply(action, choices) {
		var payload = choices || (action === 'accept_all'
			? { technical: true, analytics: true, marketing: true }
			: { technical: true, analytics: false, marketing: false });

		submit(action, payload).then(function (data) {
			var decision = {
				v: (data && data.version) || cfg.version,
				u: (data && data.uid) || current.uid || '',
				c: payload,
				t: Math.floor(Date.now() / 1000)
			};

			persist(decision);

			var changed = payload.analytics !== current.analytics || payload.marketing !== current.marketing;

			current = {
				technical: true,
				analytics: !!payload.analytics,
				marketing: !!payload.marketing,
				uid: decision.u,
				version: decision.v,
				valid: true
			};

			document.dispatchEvent(new CustomEvent('wcm:consent_changed', {
				detail: { choices: payload, action: action }
			}));

			// Счётчики рендерятся сервером: чтобы применить решение, нужна перезагрузка.
			if (changed) {
				window.location.reload();
				return;
			}

			hideBanner();
		}).catch(function () {
			window.alert(cfg.i18n && cfg.i18n.error ? cfg.i18n.error : 'Error');
		});
	}

	document.addEventListener('click', function (event) {
		var trigger = event.target.closest('[data-wcm-action]');

		if (!trigger) {
			return;
		}

		var action = trigger.getAttribute('data-wcm-action');

		switch (action) {
			case 'accept_all':
				event.preventDefault();
				apply('accept_all');
				break;
			case 'reject_all':
				event.preventDefault();
				apply('reject_all');
				break;
			case 'save':
				event.preventDefault();
				apply('custom', collectFromPanel());
				break;
			case 'open_settings':
				event.preventDefault();
				showBanner();
				openPanel();
				break;
			case 'close':
				event.preventDefault();

				if (panel) {
					panel.hidden = true;
				}
				break;
			case 'dismiss':
				event.preventDefault();

				// Закрытие без выбора — НЕ согласие.
				submit('reject_implicit').then(function (data) {
					persist({
						v: (data && data.version) || cfg.version,
						u: (data && data.uid) || '',
						c: { technical: true, analytics: false, marketing: false },
						t: Math.floor(Date.now() / 1000)
					});
					hideBanner();
				}).catch(function () {
					window.alert(cfg.i18n && cfg.i18n.error ? cfg.i18n.error : 'Error');
				});
				break;
			default:
				break;
		}
	});

	document.addEventListener('keydown', function (event) {
		if (event.key !== 'Escape' || root.getAttribute('data-wcm-visible') !== '1') {
			return;
		}

		if (panel && !panel.hidden) {
			panel.hidden = true;
		} else if (current.valid) {
			hideBanner();
		}
	});

	/* ---------------- Универсальный сбор согласия с любых форм ---------------- */

	function encodePayload(value) {
		var json = JSON.stringify(value);
		var bytes = new TextEncoder().encode(json);
		var binary = '';

		bytes.forEach(function (b) {
			binary += String.fromCharCode(b);
		});

		return window.btoa(binary).replace(/\+/g, '-').replace(/\//g, '_');
	}

	function buildPayload(form) {
		return {
			choices: { technical: true, analytics: current.analytics, marketing: current.marketing },
			checkbox: true,
			cookie_version: cfg.version || '',
			policy_version: cfg.policyVersion || '',
			consent_to_processing_version: cfg.consentVersion || '',
			offer_version: cfg.offerVersion || '',
			uid: current.uid || '',
			form_id: form.getAttribute('data-wcm-form-id') || form.id || form.getAttribute('name') || ''
		};
	}

	function inject(form) {
		var payload = buildPayload(form);
		var field = form.querySelector('input[name="wcm_payload"]');

		if (!field) {
			field = document.createElement('input');
			field.type = 'hidden';
			field.name = 'wcm_payload';
			form.appendChild(field);
		}

		field.value = encodePayload(payload);

		return payload;
	}

	document.addEventListener('submit', function (event) {
		var form = event.target;

		if (!form || form.tagName !== 'FORM' || form.closest('#wcm-root')) {
			return;
		}

		var checkbox = form.querySelector('[name="consent_checkbox"], [name="wcm_consent_checkbox"]');
		var marked = form.getAttribute('data-wcm-form-id') || form.querySelector('input[name="wcm_payload"]');

		if (checkbox && !checkbox.checked) {
			event.preventDefault();

			if (checkbox.setCustomValidity) {
				checkbox.setCustomValidity(cfg.i18n && cfg.i18n.checkbox ? cfg.i18n.checkbox : '');
				checkbox.reportValidity();
				window.setTimeout(function () {
					checkbox.setCustomValidity('');
				}, 500);
			} else {
				window.alert(cfg.i18n && cfg.i18n.checkbox ? cfg.i18n.checkbox : '');
			}

			checkbox.focus();
			return;
		}

		if (checkbox || marked) {
			inject(form);
		}
	}, true);

	document.addEventListener('wcm:consent_changed', function () {
		document.querySelectorAll('form input[name="wcm_payload"]').forEach(function (field) {
			if (field.form) {
				inject(field.form);
			}
		});
	});

	/* --------------------------- Публичный интерфейс --------------------------- */

	window.WCM = {
		getConsent: function () {
			return {
				technical: true,
				analytics: current.analytics,
				marketing: current.marketing,
				uid: current.uid
			};
		},
		getConsentPayload: function (form) {
			return buildPayload(form || document.createElement('form'));
		},
		openSettings: function () {
			showBanner();
			openPanel();
		},
		isAllowed: function (category) {
			return category === 'technical' || !!current[category];
		}
	};

	if (current.valid) {
		hideBanner();
	} else {
		showBanner();
	}
})();
