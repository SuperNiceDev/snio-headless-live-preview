/**
 * SND Live Preview - Admin
 *
 * Ablauf (wie bei Payload CMS):
 *
 *   1. Das Frontend laeuft in einem iframe (oder Pop-up) und meldet sich
 *      per postMessage({ type, ready: true }).
 *   2. Jede Aenderung im #post-Formular wird - entprellt - an den REST-
 *      Endpunkt des Plugins geschickt. Der liefert dieselben Daten wie
 *      /wp/v2/{rest_base}/{id}, nur mit den ungespeicherten Werten.
 *   3. Das Ergebnis geht per postMessage({ type, event: 'update', data })
 *      an alle Fenster, die sich gemeldet haben.
 *
 * Gespeichert wird dabei nichts.
 */
(function () {
	'use strict';

	var cfg = window.sndLivePreview;
	var form = document.getElementById('post');

	if (!cfg || !form || !window.wp || !window.wp.apiFetch) {
		return;
	}

	var t = cfg.i18n;
	var TYPE = cfg.messageType;
	var STORE_KEY = 'sndLivePreview';
	var MIN_PANEL = 320;
	var MIN_EDITOR = 480;
	var ZOOMS = [0.5, 0.75, 1, 1.25, 1.5];
	var POLL_MS = 2000;
	var HANDSHAKE_MS = 4000;

	var previewOrigin = new URL(cfg.previewUrl, window.location.href).origin;

	// ------------------------------------------------------------------
	// Zustand
	// ------------------------------------------------------------------

	var prefs = loadPrefs();

	var state = {
		active: false,
		frameLoaded: false,
		popup: null,
		readyWindows: [],
		sessions: new Map(),
		lastBody: null,
		lastData: null,
		request: null,
		timer: null,
		handshakeTimer: null,
		popupWatcher: null,
		popupFallback: null,
	};

	// Standard ist der Breakpoint "Desktop", ohne den der breiteste.
	function defaultDevice() {
		var index = -1;
		cfg.breakpoints.forEach(function (bp, i) {
			if (index === -1 && /desktop/i.test(bp.label)) {
				index = i;
			}
		});
		if (index === -1) {
			cfg.breakpoints.forEach(function (bp, i) {
				if (index === -1 || bp.width > cfg.breakpoints[index].width) {
					index = i;
				}
			});
		}
		return index === -1 ? 'responsive' : String(index);
	}

	function isValidDevice(device) {
		return device === 'responsive' || device === 'custom' || Boolean(cfg.breakpoints[Number(device)]);
	}

	function isValidZoom(zoom) {
		return zoom === 'fit' || ZOOMS.indexOf(zoom) !== -1;
	}

	function loadPrefs() {
		var defaults = { active: false, popout: false, device: defaultDevice(), deviceChosen: false, zoom: 'fit', zoomChosen: false, width: null, customWidth: 1280, customHeight: 800 };
		var prefs;
		try {
			prefs = Object.assign({}, defaults, JSON.parse(window.localStorage.getItem(STORE_KEY) || '{}'));
		} catch (e) {
			return defaults;
		}

		// Gespeichertes Geraet nur, wenn es bewusst gewaehlt wurde und es
		// den Breakpoint noch gibt.
		if (!prefs.deviceChosen || !isValidDevice(prefs.device)) {
			prefs.device = defaults.device;
			prefs.deviceChosen = false;
		}

		// Ebenso der Zoom: frueher war 100 % Standard und wurde immer
		// mitgespeichert.
		if (!prefs.zoomChosen || !isValidZoom(prefs.zoom)) {
			prefs.zoom = defaults.zoom;
			prefs.zoomChosen = false;
		}

		return prefs;
	}

	function savePrefs() {
		try {
			window.localStorage.setItem(STORE_KEY, JSON.stringify(prefs));
		} catch (e) {
			// Privater Modus o. ae. - dann eben ohne Gedaechtnis.
		}
	}

	// ------------------------------------------------------------------
	// DOM
	// ------------------------------------------------------------------

	function el(tag, attrs, children) {
		var node = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (key) {
			if (key === 'text') {
				node.textContent = attrs[key];
			} else {
				node.setAttribute(key, attrs[key]);
			}
		});
		(children || []).forEach(function (child) {
			node.appendChild(child);
		});
		return node;
	}

	function iconButton(className, icon, label) {
		return el('button', { type: 'button', class: 'button snd-lp-icon ' + className, title: label, 'aria-label': label }, [
			el('span', { class: 'dashicons dashicons-' + icon, 'aria-hidden': 'true' }),
		]);
	}

	var toggle = el('a', { href: '#', role: 'button', class: 'page-title-action snd-lp-toggle', 'aria-pressed': 'false' }, [
		el('span', { class: 'dashicons dashicons-visibility', 'aria-hidden': 'true' }),
		el('span', { text: t.toggle }),
	]);

	var deviceSelect = el('select', { class: 'snd-lp-device', 'aria-label': t.device }, [
		el('option', { value: 'responsive', text: t.responsive }),
	]);
	cfg.breakpoints.forEach(function (bp, index) {
		deviceSelect.appendChild(el('option', { value: String(index), text: bp.label + ' (' + bp.width + '×' + bp.height + ')' }));
	});
	deviceSelect.appendChild(el('option', { value: 'custom', text: 'Custom' }));

	var widthInput = el('input', { type: 'number', min: '200', max: '3840', 'aria-label': 'Breite' });
	var heightInput = el('input', { type: 'number', min: '200', max: '3840', 'aria-label': 'Hoehe' });

	var zoomSelect = el('select', { class: 'snd-lp-zoom', 'aria-label': t.zoom });
	var fitOption = el('option', { value: 'fit', text: t.fit });
	zoomSelect.appendChild(fitOption);
	ZOOMS.forEach(function (zoom) {
		zoomSelect.appendChild(el('option', { value: String(zoom), text: Math.round(zoom * 100) + ' %' }));
	});

	var status = el('span', { class: 'snd-lp-status', 'data-state': 'connecting', 'aria-live': 'polite', text: t.connecting });
	var reloadButton = iconButton('snd-lp-reload', 'update', t.reload);
	var popoutButton = iconButton('snd-lp-popout', 'external', t.popout);
	var closeButton = iconButton('snd-lp-close', 'no-alt', t.close);

	var notice = el('p', { class: 'snd-lp-notice', hidden: '' });
	var frame = el('iframe', { class: 'snd-lp-frame', title: t.toggle });
	var viewport = el('div', { class: 'snd-lp-viewport' }, [frame]);
	var stage = el('div', { class: 'snd-lp-stage', 'data-mode': 'responsive' }, [viewport]);
	var resizer = el('div', { class: 'snd-lp-resizer', role: 'separator', 'aria-orientation': 'vertical', tabindex: '0' });

	var panel = el('div', { class: 'snd-lp-panel', role: 'region', 'aria-label': t.toggle }, [
		resizer,
		el('div', { class: 'snd-lp-toolbar' }, [
			deviceSelect,
			el('span', { class: 'snd-lp-size' }, [widthInput, document.createTextNode('×'), heightInput]),
			zoomSelect,
			el('span', { class: 'snd-lp-spacer' }),
			status,
			reloadButton,
			popoutButton,
			closeButton,
		]),
		notice,
		stage,
	]);

	function mount() {
		var anchor = document.querySelector('.wrap .page-title-action:last-of-type') || document.querySelector('.wrap .wp-heading-inline');
		if (anchor) {
			anchor.insertAdjacentElement('afterend', toggle);
		}
		document.body.appendChild(panel);
	}

	// ------------------------------------------------------------------
	// Panel-Layout
	// ------------------------------------------------------------------

	function clampWidth(width) {
		var max = Math.max(MIN_PANEL, window.innerWidth - MIN_EDITOR);
		return Math.min(max, Math.max(MIN_PANEL, width));
	}

	function applyPanelWidth() {
		var width = prefs.width ? clampWidth(prefs.width) : Math.round(window.innerWidth / 2);
		document.documentElement.style.setProperty('--snd-lp-width', width + 'px');
	}

	function currentDevice() {
		if (prefs.device === 'custom') {
			return { width: prefs.customWidth, height: prefs.customHeight };
		}
		return cfg.breakpoints[Number(prefs.device)] || null;
	}

	// "Einpassen": Geraet auf die verfuegbare Breite verkleinern, nie
	// vergroessern. Responsive fuellt das Panel ohnehin.
	function effectiveZoom(device) {
		if (prefs.zoom !== 'fit') {
			return prefs.zoom;
		}
		if (!device) {
			return 1;
		}
		var style = window.getComputedStyle(stage);
		var available = stage.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
		return available > 0 ? Math.min(1, available / device.width) : 1;
	}

	function layoutFrame() {
		var device = prefs.device === 'responsive' ? null : currentDevice();

		// Zuerst den Modus setzen - davon haengt das Padding ab, das in die
		// Berechnung von "Einpassen" eingeht.
		stage.setAttribute('data-mode', device ? 'device' : 'responsive');

		var zoom = effectiveZoom(device);
		fitOption.textContent = t.fit + ' (' + Math.round(zoom * 100) + ' %)';

		var width;
		var height;
		if (device) {
			width = device.width;
			height = device.height;
		} else {
			width = Math.floor(stage.clientWidth / zoom);
			height = Math.floor(stage.clientHeight / zoom);
		}

		frame.style.width = width + 'px';
		frame.style.height = height + 'px';
		frame.style.transform = zoom === 1 ? '' : 'scale(' + zoom + ')';
		viewport.style.width = Math.round(width * zoom) + 'px';
		viewport.style.height = Math.round(height * zoom) + 'px';

		if (document.activeElement !== widthInput) {
			widthInput.value = width;
		}
		if (document.activeElement !== heightInput) {
			heightInput.value = height;
		}
	}

	function syncControls() {
		deviceSelect.value = prefs.device;
		zoomSelect.value = String(prefs.zoom);
		if (!zoomSelect.value) {
			prefs.zoom = 'fit';
			zoomSelect.value = 'fit';
		}
	}

	// WordPress berechnet die festgepinnte Editor-Toolbar (editor-expand.js)
	// beim resize-Event neu. Nach jeder Breitenaenderung anstossen.
	var resizeNotify = null;
	function notifyResize() {
		window.clearTimeout(resizeNotify);
		resizeNotify = window.setTimeout(function () {
			window.dispatchEvent(new Event('resize'));
		}, 50);
	}

	function initResizer() {
		var dragging = false;

		resizer.addEventListener('pointerdown', function (event) {
			dragging = true;
			resizer.setPointerCapture(event.pointerId);
			document.body.classList.add('snd-lp-resizing');
		});

		resizer.addEventListener('pointermove', function (event) {
			if (!dragging) {
				return;
			}
			prefs.width = clampWidth(window.innerWidth - event.clientX);
			applyPanelWidth();
		});

		function stop() {
			if (!dragging) {
				return;
			}
			dragging = false;
			document.body.classList.remove('snd-lp-resizing');
			savePrefs();
			notifyResize();
		}

		resizer.addEventListener('pointerup', stop);
		resizer.addEventListener('pointercancel', stop);

		resizer.addEventListener('keydown', function (event) {
			var step = event.shiftKey ? 100 : 20;
			var current = prefs.width || Math.round(window.innerWidth / 2);
			if (event.key === 'ArrowLeft') {
				prefs.width = clampWidth(current + step);
			} else if (event.key === 'ArrowRight') {
				prefs.width = clampWidth(current - step);
			} else {
				return;
			}
			event.preventDefault();
			applyPanelWidth();
			savePrefs();
			notifyResize();
		});
	}

	// ------------------------------------------------------------------
	// Status & Hinweise
	// ------------------------------------------------------------------

	function setStatus(key) {
		status.setAttribute('data-state', key);
		status.textContent = t[key] || key;
	}

	function showNotice(message, type) {
		notice.textContent = message;
		notice.setAttribute('data-type', type || 'warning');
		notice.hidden = false;
	}

	function hideNotice() {
		notice.hidden = true;
	}

	// ------------------------------------------------------------------
	// Vorschau-Fenster (iframe / Pop-up)
	// ------------------------------------------------------------------

	function loadFrame() {
		removeReadyWindow(frame.contentWindow);
		state.frameLoaded = true;
		setStatus('connecting');
		hideNotice();
		frame.src = cfg.previewUrl;
	}

	function unloadFrame() {
		removeReadyWindow(frame.contentWindow);
		state.frameLoaded = false;
		window.clearTimeout(state.handshakeTimer);
		frame.src = 'about:blank';
	}

	// Meldet sich das Frontend nach dem Laden nicht, fehlt dort sehr
	// wahrscheinlich der Client - das soll man nicht raten muessen.
	frame.addEventListener('load', function () {
		if (!state.frameLoaded) {
			return;
		}
		window.clearTimeout(state.handshakeTimer);
		state.handshakeTimer = window.setTimeout(function () {
			if (state.readyWindows.indexOf(frame.contentWindow) === -1) {
				setStatus('error');
				showNotice(t.noHandshake, 'warning');
			}
		}, HANDSHAKE_MS);
	});

	function removeReadyWindow(win) {
		state.sessions.delete(win);
		state.readyWindows = state.readyWindows.filter(function (w) {
			return w !== win;
		});
	}

	function openPopout() {
		var popup = window.open(cfg.previewUrl, 'snd-live-preview-' + cfg.postId);
		if (popup) {
			adoptPopup(popup);
		}
	}

	// Auch fuer Pop-ups, die ein frueherer Seitenaufruf geoeffnet hat: nach
	// dem Speichern laedt der Editor neu, das Pop-up meldet sich aber beim
	// selben Tab (window.opener) wieder und wird hier uebernommen.
	function adoptPopup(popup) {
		state.popup = popup;
		prefs.popout = true;
		savePrefs();
		window.clearTimeout(state.popupFallback);
		unloadFrame();
		document.body.classList.remove('snd-lp-active');
		notifyResize();

		window.clearInterval(state.popupWatcher);
		state.popupWatcher = window.setInterval(function () {
			if (state.popup && state.popup.closed) {
				closePopout();
				if (state.active) {
					showPanel();
				}
			}
		}, 500);
	}

	function closePopout() {
		window.clearInterval(state.popupWatcher);
		window.clearTimeout(state.popupFallback);
		if (state.popup) {
			removeReadyWindow(state.popup);
			if (!state.popup.closed) {
				state.popup.close();
			}
		}
		state.popup = null;
		prefs.popout = false;
		savePrefs();
	}

	function send(win, data) {
		try {
			win.postMessage({ type: TYPE, event: 'update', id: cfg.postId, postType: cfg.postType, data: data }, previewOrigin);
		} catch (e) {
			removeReadyWindow(win);
		}
	}

	function broadcast(data) {
		state.readyWindows = state.readyWindows.filter(function (win) {
			return win && !win.closed;
		});
		state.readyWindows.forEach(function (win) {
			send(win, data);
		});
	}

	window.addEventListener('message', function (event) {
		if (event.origin !== previewOrigin || !event.source) {
			return;
		}

		var message = event.data;
		if (!state.active || !message || message.type !== TYPE || !message.ready) {
			return;
		}

		if (event.source !== frame.contentWindow && event.source !== state.popup) {
			adoptPopup(event.source);
		}

		if (state.readyWindows.indexOf(event.source) === -1) {
			state.readyWindows.push(event.source);
		}

		if (event.source === frame.contentWindow) {
			window.clearTimeout(state.handshakeTimer);
			hideNotice();
		}

		if (state.request === null) {
			setStatus('connected');
		}

		// Das Pop-up meldet sich regelmaessig erneut. Gleiche session =
		// dieselbe Seite, die schon alles hat.
		var known = message.session && state.sessions.get(event.source) === message.session;
		state.sessions.set(event.source, message.session);
		if (known) {
			return;
		}

		// Neu geladene Seite: sofort den aktuellen Formularstand schicken.
		if (state.lastData) {
			send(event.source, state.lastData);
		} else {
			refresh(true);
		}
	});

	// ------------------------------------------------------------------
	// Formular -> REST -> postMessage
	// ------------------------------------------------------------------

	function serialize() {
		if (window.tinymce && typeof window.tinymce.triggerSave === 'function') {
			try {
				window.tinymce.triggerSave();
			} catch (e) {
				// Editor noch nicht bereit - Textarea-Wert reicht.
			}
		}

		var params = new URLSearchParams();
		new FormData(form).forEach(function (value, key) {
			// Dateien und Nonces haben in der Vorschau nichts verloren.
			if (typeof value !== 'string' || /nonce|_wp_http_referer/.test(key)) {
				return;
			}
			params.append(key, value);
		});

		return params.toString();
	}

	function refresh(force) {
		if (!state.active) {
			return;
		}

		var body = serialize();
		if (!force && body === state.lastBody) {
			return;
		}
		state.lastBody = body;

		if (state.request) {
			state.request.abort();
		}
		var controller = new AbortController();
		state.request = controller;

		setStatus('updating');

		window.wp
			.apiFetch({
				path: cfg.restPath,
				method: 'POST',
				body: body,
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				signal: controller.signal,
			})
			.then(function (response) {
				if (state.request !== controller) {
					return;
				}
				state.request = null;
				state.lastData = response.data;
				broadcast(response.data);
				setStatus(state.readyWindows.length ? 'connected' : 'connecting');
				if (notice.getAttribute('data-type') === 'error') {
					hideNotice();
				}
			})
			.catch(function (error) {
				if (error && error.name === 'AbortError') {
					return;
				}
				state.request = null;
				// Beim naechsten Durchlauf erneut versuchen.
				state.lastBody = null;
				setStatus('error');
				showNotice(t.error + ': ' + ((error && error.message) || error), 'error');
			});
	}

	function schedule() {
		if (!state.active) {
			return;
		}
		window.clearTimeout(state.timer);
		state.timer = window.setTimeout(function () {
			state.timer = null;
			refresh(false);
		}, cfg.debounce);
	}

	function bindChangeEvents() {
		form.addEventListener('input', schedule, true);
		form.addEventListener('change', schedule, true);

		// ACF aendert die DOM-Struktur (Zeilen hinzufuegen, sortieren,
		// loeschen), ohne dass dabei zwingend input/change feuert.
		if (window.acf && typeof window.acf.addAction === 'function') {
			['append', 'remove', 'sortstop', 'duplicate'].forEach(function (action) {
				window.acf.addAction(action, schedule);
			});
		}

		// TinyMCE schreibt erst beim Speichern in die Textarea zurueck.
		function bindEditor(editor) {
			editor.on('input change undo redo SetContent ExecCommand', schedule);
		}
		window.addEventListener('load', function () {
			if (!window.tinymce) {
				return;
			}
			window.tinymce.on('AddEditor', function (event) {
				bindEditor(event.editor);
			});
			(window.tinymce.editors || []).forEach(bindEditor);
		});

		// Sicherheitsnetz fuer alles, was ohne Event den Wert setzt
		// (Medienauswahl, Farbwaehler, Plugins). Kostet nur ein
		// Serialisieren; ohne Aenderung geht kein Request raus.
		window.setInterval(function () {
			if (state.active && !state.timer && !document.hidden) {
				refresh(false);
			}
		}, POLL_MS);
	}

	// ------------------------------------------------------------------
	// Ein-/Ausblenden
	// ------------------------------------------------------------------

	function showPanel() {
		applyPanelWidth();
		document.body.classList.add('snd-lp-active');
		if (!state.frameLoaded) {
			loadFrame();
		}
		layoutFrame();
		notifyResize();
	}

	function activate() {
		state.active = true;
		prefs.active = true;
		savePrefs();
		toggle.setAttribute('aria-pressed', 'true');

		// War beim letzten Aufruf ein Pop-up offen, kurz warten, ob es sich
		// wieder meldet - sonst blitzt das iframe unnoetig auf.
		if (prefs.popout && !state.popup) {
			state.popupFallback = window.setTimeout(function () {
				prefs.popout = false;
				savePrefs();
				showPanel();
			}, HANDSHAKE_MS);
			return;
		}

		showPanel();
	}

	function deactivate() {
		state.active = false;
		prefs.active = false;
		savePrefs();
		toggle.setAttribute('aria-pressed', 'false');
		closePopout();
		unloadFrame();
		window.clearTimeout(state.timer);
		state.timer = null;
		if (state.request) {
			state.request.abort();
			state.request = null;
		}
		state.lastBody = null;
		state.lastData = null;
		document.body.classList.remove('snd-lp-active');
		notifyResize();
	}

	function bindControls() {
		toggle.addEventListener('click', function (event) {
			event.preventDefault();
			if (state.active) {
				deactivate();
			} else {
				activate();
			}
		});

		closeButton.addEventListener('click', deactivate);
		popoutButton.addEventListener('click', openPopout);

		reloadButton.addEventListener('click', function () {
			state.lastData = null;
			loadFrame();
		});

		deviceSelect.addEventListener('change', function () {
			prefs.device = deviceSelect.value;
			prefs.deviceChosen = true;
			savePrefs();
			layoutFrame();
		});

		zoomSelect.addEventListener('change', function () {
			prefs.zoom = zoomSelect.value === 'fit' ? 'fit' : Number(zoomSelect.value) || 1;
			prefs.zoomChosen = true;
			savePrefs();
			layoutFrame();
		});

		// Eigene Masse eintippen -> automatisch "Custom".
		function onSizeInput() {
			var width = parseInt(widthInput.value, 10);
			var height = parseInt(heightInput.value, 10);
			if (!(width >= 200 && height >= 200)) {
				return;
			}
			prefs.device = 'custom';
			prefs.deviceChosen = true;
			prefs.customWidth = width;
			prefs.customHeight = height;
			deviceSelect.value = 'custom';
			savePrefs();
			layoutFrame();
		}
		widthInput.addEventListener('change', onSizeInput);
		heightInput.addEventListener('change', onSizeInput);

		if (window.ResizeObserver) {
			new window.ResizeObserver(function () {
				if (state.active) {
					layoutFrame();
				}
			}).observe(stage);
		}

		window.addEventListener('resize', function () {
			if (state.active && prefs.width) {
				applyPanelWidth();
			}
		});
	}

	// ------------------------------------------------------------------
	// Start
	// ------------------------------------------------------------------

	mount();
	syncControls();
	initResizer();
	bindControls();
	bindChangeEvents();

	if (cfg.openByDefault || prefs.active) {
		activate();
	}
})();
