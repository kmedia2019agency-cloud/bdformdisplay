/* BDFormDisplay widget.
 * Every value from a submission is written with textContent, never as HTML. */
(function () {
	'use strict';

	var cfg = window.bdfdConfig;
	var root = document.querySelector('[data-bdfd]');
	if (!cfg || !root) {
		return;
	}

	var t = cfg.i18n || {};
	var state = {
		form: cfg.initial.form || 'all',
		unreadOnly: !!cfg.initial.unreadOnly,
		forms: cfg.initial.forms || [],
		rows: cfg.initial.rows || [],
		unread: cfg.initial.unread || 0,
		openId: null,
		loading: false,
		requestId: 0
	};

	var tabsEl = root.querySelector('.bdfd-tabs');
	var listEl = root.querySelector('.bdfd-list');
	var emptyEl = root.querySelector('.bdfd-empty');
	var errorEl = root.querySelector('.bdfd-error');
	var unreadToggle = root.querySelector('.bdfd-unread-only');
	var markAllBtn = root.querySelector('.bdfd-mark-all');
	var liveEl = root.querySelector('.bdfd-live');

	// Difference between the server clock and this browser's clock, so "x mins ago" stays right.
	var clockOffset = cfg.now ? cfg.now * 1000 - Date.now() : 0;
	var rtf = null;
	try {
		rtf = new Intl.RelativeTimeFormat(document.documentElement.lang || undefined, { numeric: 'auto' });
	} catch (e) {
		rtf = null;
	}

	// Status saves run one after another per submission, so quick clicks cannot finish out of order.
	var saveQueues = {};
	var pendingSaves = 0;
	var announcedUnread = cfg.initial.unread || 0;

	function el(tag, className, text) {
		var node = document.createElement(tag);
		if (className) {
			node.className = className;
		}
		if (text !== undefined && text !== null) {
			node.textContent = String(text);
		}
		return node;
	}

	function fmt(str) {
		var args = Array.prototype.slice.call(arguments, 1);
		var i = 0;
		return String(str || '').replace(/%(\d\$)?[sd]/g, function (match, pos) {
			var idx = pos ? parseInt(pos, 10) - 1 : i++;
			return args[idx] !== undefined ? String(args[idx]) : '';
		});
	}

	function isSafeAdminUrl(url) {
		return typeof url === 'string' && url.indexOf(cfg.adminUrl) === 0;
	}

	function isSafeEmail(email) {
		return typeof email === 'string' && /^[^\s@<>"'()?&#%]+@[^\s@<>"'()?&#%]+\.[^\s@<>"'()?&#%]+$/.test(email);
	}

	function showError(message) {
		errorEl.textContent = message || '';
		errorEl.hidden = !message;
	}

	/* Relative time for submissions from the last 24 hours; the date after that. */
	function whenText(ts, day, fallback) {
		if (!rtf || !ts) {
			return fallback;
		}
		var secs = Math.max(0, Math.round((Date.now() + clockOffset) / 1000 - ts));
		if (secs >= 86400) {
			return day || fallback;
		}
		if (secs < 60) {
			return rtf.format(0, 'second');
		}
		if (secs < 3600) {
			return rtf.format(-Math.floor(secs / 60), 'minute');
		}
		return rtf.format(-Math.floor(secs / 3600), 'hour');
	}

	function refreshTimes() {
		var spans = listEl.querySelectorAll('.bdfd-when[data-ts]');
		for (var i = 0; i < spans.length; i++) {
			var s = spans[i];
			var text = whenText(parseInt(s.getAttribute('data-ts'), 10), s.getAttribute('data-day'), s.textContent);
			if (s.textContent !== text) {
				s.textContent = text;
			}
		}
	}

	function updateBadge() {
		if (liveEl && state.unread !== announcedUnread) {
			announcedUnread = state.unread;
			liveEl.textContent = fmt(t.unreadCount, state.unread);
		}
		var badges = document.querySelectorAll('#bdfd_widget .bdfd-badge');
		for (var i = 0; i < badges.length; i++) {
			badges[i].textContent = fmt(t.unreadCount, state.unread);
			badges[i].hidden = state.unread < 1;
		}
		if (markAllBtn) {
			markAllBtn.hidden = state.unread < 1;
		}
	}

	function post(params) {
		var body = new URLSearchParams();
		body.append('nonce', cfg.nonce);
		Object.keys(params).forEach(function (key) {
			body.append(key, params[key]);
		});
		return fetch(cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		}).then(function (res) {
			return res.json().catch(function () {
				return { success: false };
			}).then(function (json) {
				if (!res.ok || !json || !json.success) {
					throw new Error('request_failed');
				}
				return json.data;
			});
		});
	}

	/* ---------- Filters ---------- */

	function renderTabs() {
		tabsEl.textContent = '';
		var total = state.forms.reduce(function (sum, f) {
			return sum + (f.total || 0);
		}, 0);
		var tabs = [{ key: 'all', label: t.allForms, total: total }].concat(state.forms);
		if (state.forms.length < 2) {
			tabs = tabs.slice(0, 1);
		}
		tabs.forEach(function (tab) {
			var btn = el('button', 'button bdfd-tab', tab.label + ' (' + (tab.total || 0) + ')');
			btn.type = 'button';
			var selected = tab.key === state.form;
			btn.setAttribute('aria-pressed', selected ? 'true' : 'false');
			if (selected) {
				btn.classList.add('button-primary');
			}
			btn.addEventListener('click', function () {
				if (state.form !== tab.key) {
					state.form = tab.key;
					load();
				}
			});
			tabsEl.appendChild(btn);
		});
	}

	/* ---------- Rows ---------- */

	function findRow(id) {
		for (var i = 0; i < state.rows.length; i++) {
			if (state.rows[i].id === id) {
				return state.rows[i];
			}
		}
		return null;
	}

	function setStatus(row, status) {
		if (row.status === status) {
			return;
		}
		if (row.saved === undefined) {
			row.saved = row.status; // Last status the server confirmed.
		}
		row.status = status;
		state.unread = Math.max(0, state.unread + (status === 'unread' ? 1 : -1));
		renderList();
		updateBadge();

		var id = row.id;
		pendingSaves++;
		saveQueues[id] = (saveQueues[id] || Promise.resolve())
			.then(function () {
				return post({ action: cfg.actions.status, id: id, status: status });
			})
			.then(
				function (data) {
					row.saved = data.status;
					if (pendingSaves === 1) {
						state.unread = data.unread; // Only trust the server count when nothing else is in flight.
						updateBadge();
					}
				},
				function () {
					if (row.status !== row.saved) {
						var delta = (row.saved === 'unread' ? 1 : 0) - (row.status === 'unread' ? 1 : 0);
						row.status = row.saved;
						state.unread = Math.max(0, state.unread + delta);
						renderList();
						updateBadge();
					}
					showError(t.saveError);
				}
			)
			.then(function () {
				pendingSaves--;
			});
	}

	function deleteRow(row, button) {
		button.disabled = true;
		showError('');
		post({ action: cfg.actions['delete'], id: row.id })
			.then(function (data) {
				state.openId = null;
				state.unread = data.unread;
				updateBadge();
				load(); // Reload so the list fills back up to the latest five.
			})
			.catch(function () {
				button.disabled = false;
				showError(t.deleteError);
			});
	}

	function renderDetails(row, detailsId) {
		var wrap = el('div', 'bdfd-details');
		wrap.id = detailsId;

		var dl = el('dl', 'bdfd-fields');
		(row.fields || []).forEach(function (field) {
			dl.appendChild(el('dt', null, field.label));
			dl.appendChild(el('dd', null, field.value));
		});
		wrap.appendChild(dl);

		if (row.files > 0) {
			wrap.appendChild(el('p', 'bdfd-meta', fmt(t.files, row.files)));
		}
		if (row.page || row.date) {
			wrap.appendChild(el('p', 'bdfd-meta', fmt(t.sentFrom, row.page || row.form, row.date)));
		}

		var actions = el('div', 'bdfd-actions');

		if (isSafeEmail(row.email)) {
			var mail = el('a', 'button button-primary', t.replyByEmail);
			mail.href = 'mailto:' + row.email;
			actions.appendChild(mail);
		}
		if (row.telHref && /^\+?[0-9]+$/.test(row.telHref)) {
			var call = el('a', 'button', fmt(t.call, row.tel));
			call.href = 'tel:' + row.telHref;
			actions.appendChild(call);
		}

		var toggle = el('button', 'button', row.status === 'unread' ? t.markRead : t.markUnread);
		toggle.type = 'button';
		toggle.addEventListener('click', function () {
			setStatus(row, row.status === 'unread' ? 'read' : 'unread');
		});
		actions.appendChild(toggle);

		if (row.canDelete) {
			var del = el('button', 'button bdfd-delete', t.delete);
			del.type = 'button';
			del.addEventListener('click', function () {
				if (window.confirm(fmt(t.deleteConfirm, row.name))) {
					deleteRow(row, del);
				}
			});
			actions.appendChild(del);
		}

		if (isSafeAdminUrl(row.viewUrl)) {
			var view = el('a', 'bdfd-view', t.openFull);
			view.href = row.viewUrl;
			actions.appendChild(view);
		}

		wrap.appendChild(actions);
		return wrap;
	}

	function renderList() {
		listEl.textContent = '';
		emptyEl.hidden = state.rows.length > 0;

		state.rows.forEach(function (row) {
			var isOpen = state.openId === row.id;
			var isUnread = row.status === 'unread';
			var detailsId = 'bdfd-details-' + row.id;

			var li = el('li', 'bdfd-item' + (isUnread ? ' is-unread' : ''));
			var line = el('div', 'bdfd-line');

			var btn = el('button', 'bdfd-row');
			btn.type = 'button';
			btn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
			btn.setAttribute('aria-controls', detailsId);

			var dot = el('span', 'bdfd-dot');
			if (isUnread) {
				dot.setAttribute('role', 'img');
				dot.setAttribute('aria-label', t.unread);
			} else {
				dot.setAttribute('aria-hidden', 'true');
			}
			btn.appendChild(dot);

			var head = el('span', 'bdfd-head');
			head.appendChild(el(isUnread ? 'strong' : 'span', 'bdfd-name', row.name));
			if (row.form) {
				head.appendChild(el('span', 'bdfd-pill', row.form));
			}
			btn.appendChild(head);
			var when = el('span', 'bdfd-when', whenText(row.ts, row.day, row.when));
			if (row.ts) {
				when.setAttribute('data-ts', String(row.ts));
				when.setAttribute('data-day', row.day || row.when || '');
			}
			btn.appendChild(when);
			btn.appendChild(el('span', 'bdfd-summary', row.summary));

			// Opening a submission does NOT change its status; use Mark as read.
			btn.addEventListener('click', function () {
				state.openId = isOpen ? null : row.id;
				renderList();
				var again = listEl.querySelector('[aria-controls="' + detailsId + '"]');
				if (again) {
					again.focus();
				}
			});

			line.appendChild(btn);

			var slot = el('div', 'bdfd-row-action');
			if (isUnread) {
				var quick = el('button', 'button bdfd-mark-read', t.markRead);
				quick.type = 'button';
				quick.setAttribute('aria-label', fmt(t.markReadFor, row.name));
				quick.addEventListener('click', function () {
					setStatus(row, 'read');
					var target = listEl.querySelector('[aria-controls="' + detailsId + '"]');
					if (target) {
						target.focus();
					}
				});
				slot.appendChild(quick);
			}
			line.appendChild(slot);

			li.appendChild(line);
			if (isOpen) {
				li.appendChild(renderDetails(row, detailsId));
			}
			listEl.appendChild(li);
		});
	}

	/* ---------- Loading ---------- */

	function load() {
		var requestId = ++state.requestId;
		state.loading = true;
		listEl.setAttribute('aria-busy', 'true');
		showError('');
		renderTabs();
		post({ action: cfg.actions.list, form: state.form, unread: state.unreadOnly ? '1' : '0' })
			.then(function (data) {
				if (requestId !== state.requestId) {
					return; // A newer filter change is in flight; ignore this stale response.
				}
				state.forms = data.forms || [];
				state.rows = data.rows || [];
				state.unread = data.unread || 0;
				state.form = data.form || 'all';
				if (!findRow(state.openId)) {
					state.openId = null;
				}
				renderTabs();
				renderList();
				updateBadge();
			})
			.catch(function () {
				if (requestId === state.requestId) {
					showError(t.loadError);
				}
			})
			.then(function () {
				if (requestId === state.requestId) {
					state.loading = false;
					listEl.setAttribute('aria-busy', 'false');
				}
			});
	}

	// Marks every unread submission in the current filter as read. Rows stay in the list.
	if (markAllBtn) {
		markAllBtn.addEventListener('click', function () {
			markAllBtn.disabled = true;
			showError('');
			post({ action: cfg.actions.markAll, form: state.form })
				.then(function (data) {
					state.rows.forEach(function (row) {
						row.status = 'read';
						row.saved = 'read';
					});
					state.unread = data.unread;
					renderList();
					updateBadge();
				})
				.catch(function () {
					showError(t.saveError);
				})
				.then(function () {
					markAllBtn.disabled = false;
				});
		});
	}

	unreadToggle.checked = state.unreadOnly;
	unreadToggle.addEventListener('change', function () {
		state.unreadOnly = unreadToggle.checked;
		load();
	});

	renderTabs();
	renderList();
	updateBadge();

	// Keep "x mins ago" current while the Dashboard stays open.
	window.setInterval(function () {
		if (!document.hidden) {
			refreshTimes();
		}
	}, 30000);
	document.addEventListener('visibilitychange', function () {
		if (!document.hidden) {
			refreshTimes();
		}
	});
})();
