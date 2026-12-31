/**
 * The Translation Queue tab of the AutoPoly dashboard.
 *
 * The server prints a skeleton of the card (views/queue.php) and gives this script `window.atfpQueue` (routes, nonce, languages,
 * texts). Every text that comes from a job (a title, a message, a warning line) is put in with textContent, never as HTML.
 */
(function () {
	'use strict';

	var data = window.atfpQueue;

	if (!data) {
		return;
	}

	var i18n = data.i18n;
	var STORAGE_KEY = 'atfpQueuePerPage';
	var FINAL = ['done', 'done_warn', 'failed', 'cancelled', 'skipped'];
	var RUNNING = ['claimed', 'translating', 'writing', 'browser_run'];
	var COLUMNS = ['job_id', 'title', 'language', 'provider', 'state', 'progress', 'message', 'queued', 'actions'];
	var VIEWS = [
		{ key: 'all', states: '' },
		{ key: 'open', states: 'open' },
		{ key: 'done', states: 'done,done_warn' },
		{ key: 'failed', states: 'failed' },
		{ key: 'stopped', states: 'cancelled,skipped' }
	];
	// The sort a column starts with when it is clicked the first time.
	var FIRST_ORDER = { job_id: 'desc', queued: 'desc' };
	var SKELETON_ROWS = 6;
	var MAX_WARNINGS = 20;
	var WARNING_LENGTH = 120;

	/**
	 * Call one route of the queue.
	 *
	 * @param {string} method GET or POST.
	 * @param {string} path   Route below `queue/`.
	 * @param {Object} params Query (GET) or JSON body (POST).
	 * @return {Promise<Object>} The decoded answer.
	 */
	function request(method, path, params) {
		var url = data.routeUrl + '/' + path;
		var options = {
			method: method,
			credentials: 'same-origin',
			headers: { Accept: 'application/json', 'X-WP-Nonce': data.nonce }
		};

		if ('GET' === method) {
			var query = new URLSearchParams();

			Object.keys(params || {}).forEach(function (key) {
				if ('' !== params[key]) {
					query.set(key, String(params[key]));
				}
			});

			url += (url.indexOf('?') < 0 ? '?' : '&') + query.toString();
		} else {
			options.headers['Content-Type'] = 'application/json';
			options.body = JSON.stringify(params || {});
		}

		return fetch(url, options).then(function (response) {
			if (!response.ok) {
				throw new Error('request failed');
			}

			return response.json();
		});
	}

	/**
	 * Make an element with text.
	 *
	 * @param {string}          tag  Tag name.
	 * @param {string}          cls  Class name (may be empty).
	 * @param {string}          text Text (may be empty).
	 * @param {Array|undefined} kids Child nodes.
	 * @return {HTMLElement}
	 */
	function el(tag, cls, text, kids) {
		var node = document.createElement(tag);

		if (cls) {
			node.className = cls;
		}

		if (text) {
			node.textContent = text;
		}

		(kids || []).forEach(function (kid) {
			node.appendChild(kid);
		});

		return node;
	}

	function fill(template) {
		var args = Array.prototype.slice.call(arguments, 1);
		var index = 0;

		return String(template).replace(/%(\d+\$)?[sd]/g, function (match, position) {
			return String(position ? args[parseInt(position, 10) - 1] : args[index++]);
		});
	}

	function chipKind(state) {
		if ('done' === state) {
			return 'success';
		}

		if ('failed' === state) {
			return 'error';
		}

		return RUNNING.indexOf(state) > -1 ? 'info' : 'warning';
	}

	function parseTime(value) {
		var date = new Date(String(value).replace(' ', 'T') + 'Z');

		return isNaN(date.getTime()) ? null : date;
	}

	/**
	 * A time as words: "3 minutes ago". Older than a week it is the date.
	 *
	 * @param {Date} date The time.
	 * @return {string}
	 */
	function ago(date) {
		var seconds = Math.round((date.getTime() - Date.now()) / 1000);
		var steps = [['day', 86400], ['hour', 3600], ['minute', 60]];

		if (Math.abs(seconds) < 45) {
			return i18n.justNow;
		}

		if (Math.abs(seconds) > 7 * 86400 || 'function' !== typeof Intl.RelativeTimeFormat) {
			return date.toLocaleDateString();
		}

		var formatter = new Intl.RelativeTimeFormat(document.documentElement.lang || undefined, { numeric: 'auto' });

		for (var i = 0; i < steps.length; i++) {
			if (Math.abs(seconds) >= steps[i][1]) {
				return formatter.format(Math.round(seconds / steps[i][1]), steps[i][0]);
			}
		}

		return formatter.format(Math.round(seconds / 60), 'minute');
	}

	var root = document.getElementById('atfp-queue');

	if (!root) {
		return;
	}

	var viewsBox = root.querySelector('[data-views]');
	var rowsBox = root.querySelector('[data-rows]');
	var messageBox = root.querySelector('[data-message]');
	var infoBox = root.querySelector('[data-info]');
	var pageBox = root.querySelector('[data-page]');
	var liveBox = root.querySelector('[data-live]');
	var perPageSelect = root.querySelector('[data-per-page]');
	var sortSelect = root.querySelector('[data-sort-select]');
	var prevButton = root.querySelector('[data-prev]');
	var nextButton = root.querySelector('[data-next]');
	var clearButton = root.querySelector('[data-clear-finished]');
	var restartAllButton = root.querySelector('[data-restart-all]');
	var cancelAllButton = root.querySelector('[data-cancel-all]');
	var headers = root.querySelectorAll('th[data-sort-key]');

	var state = { view: 'all', page: 1, perPage: data.perPage[0], orderby: 'job_id', order: 'desc', timer: 0, open: {}, token: 0, last: null };

	try {
		var saved = parseInt(window.localStorage.getItem(STORAGE_KEY), 10);

		if (data.perPage.indexOf(saved) > -1) {
			state.perPage = saved;
		}
	} catch (error) {
		// The choice is just not remembered.
	}

	function say(text, isError) {
		messageBox.textContent = text || '';
		messageBox.hidden = !text;
		messageBox.className = 'atfp-queue__message' + (text ? (isError ? ' is-error' : ' is-info') : '');
	}

	function countOf(counts, key) {
		var sum = function (states) {
			return states.reduce(function (total, name) {
				return total + (parseInt(counts[name], 10) || 0);
			}, 0);
		};

		if ('open' === key) {
			return sum(Object.keys(counts).filter(function (name) {
				return FINAL.indexOf(name) < 0;
			}));
		}

		if ('done' === key) {
			return sum(['done', 'done_warn']);
		}

		if ('failed' === key) {
			return sum(['failed']);
		}

		if ('stopped' === key) {
			return sum(['cancelled', 'skipped']);
		}

		return sum(Object.keys(counts));
	}

	/**
	 * The skeleton of the table body: shimmering bars where the rows will be, so the card keeps its shape while the server answers.
	 */
	function skeletonRows() {
		var widths = ['is-xs', 'is-lg', 'is-md', 'is-md', 'is-pill', 'is-lg', 'is-lg', 'is-md', 'is-btn'];
		var fragment = document.createDocumentFragment();

		for (var row = 0; row < SKELETON_ROWS; row++) {
			var tr = el('tr', 'atfp-queue__skeleton-row');

			tr.setAttribute('aria-hidden', 'true');

			widths.forEach(function (width, index) {
				var td = el('td', '', '', [el('span', 'atfp-sk ' + width)]);

				td.setAttribute('data-label', i18n.columns[COLUMNS[index]]);
				tr.appendChild(td);
			});

			fragment.appendChild(tr);
		}

		return fragment;
	}

	function setLoading(on) {
		root.classList.toggle('is-loading', on);
		root.setAttribute('aria-busy', on ? 'true' : 'false');
	}

	function renderViews(counts) {
		viewsBox.textContent = '';

		VIEWS.forEach(function (view) {
			var current = state.view === view.key;
			var button = el('button', 'atfp-queue__view' + (current ? ' is-current' : ''), '', [
				el('span', '', i18n.views[view.key]),
				el('span', 'atfp-queue__count', String(countOf(counts, view.key)))
			]);

			button.type = 'button';
			button.setAttribute('aria-pressed', current ? 'true' : 'false');
			button.addEventListener('click', function () {
				if (state.view === view.key) {
					return;
				}

				state.view = view.key;
				state.page = 1;

				// Show Restart All only on the Failed and the Cancelled or skipped views, at once when the view changes.
				if (restartAllButton) {
					restartAllButton.hidden = 'failed' !== state.view && 'stopped' !== state.view;
				}

				load(true);
			});

			viewsBox.appendChild(el('li', '', '', [button]));
		});
	}

	function renderSort() {
		headers.forEach(function (th) {
			var key = th.getAttribute('data-sort-key');
			var active = key === state.orderby;

			th.setAttribute('aria-sort', active ? ('asc' === state.order ? 'ascending' : 'descending') : 'none');
			th.classList.toggle('is-sorted', active);
			th.classList.toggle('is-asc', active && 'asc' === state.order);
			th.classList.toggle('is-desc', active && 'desc' === state.order);
		});

		var wanted = state.orderby + ':' + state.order;
		var found = false;

		Array.prototype.forEach.call(sortSelect.options, function (option) {
			if (option.getAttribute('data-custom')) {
				option.remove();
			} else if (option.value === wanted) {
				found = true;
			}
		});

		if (!found) {
			var custom = el('option', '', i18n.columns[state.orderby] + ('asc' === state.order ? ' ↑' : ' ↓'));

			custom.value = wanted;
			custom.setAttribute('data-custom', '1');
			sortSelect.appendChild(custom);
		}

		sortSelect.value = wanted;
	}

	function setSort(key) {
		if (state.orderby === key) {
			state.order = 'asc' === state.order ? 'desc' : 'asc';
		} else {
			state.orderby = key;
			state.order = FIRST_ORDER[key] || 'asc';
		}

		state.page = 1;
		load(true);
	}

	// The class of a column (the same words as the head of the table in views/queue.php).
	var CELL_CLASS = { job_id: 'id', title: 'post', state: 'status', queued: 'started' };

	function cell(kind, text, kids) {
		var td = el('td', 'is-' + (CELL_CLASS[kind] || kind), text, kids);

		td.setAttribute('data-label', i18n.columns[kind]);

		return td;
	}

	function warningRow(job) {
		var list = el('ul', 'atfp-queue__warning-list');
		var warnings = job.warnings || [];

		warnings.slice(0, MAX_WARNINGS).forEach(function (warning) {
			var label = warning.label ? String(warning.label) : '';
			var excerpt = warning.excerpt ? String(warning.excerpt).slice(0, WARNING_LENGTH) : '';

			list.appendChild(el('li', '', (label ? label + ': ' : '') + excerpt));
		});

		if (warnings.length > MAX_WARNINGS) {
			list.appendChild(el('li', '', fill(i18n.moreLines, warnings.length - MAX_WARNINGS)));
		}

		var td = el('td', '', '', [el('p', '', i18n.warningIntro), list]);

		td.colSpan = 'open' === state.view ? COLUMNS.length : COLUMNS.length - 1;

		return el('tr', 'atfp-queue__warnings', '', [td]);
	}

	function actionButton(label, ariaLabel, handler, cls) {
		var button = el('button', 'button button-small' + (cls ? ' ' + cls : ''), label);

		button.type = 'button';
		button.setAttribute('aria-label', ariaLabel);
		button.addEventListener('click', function () {
			button.disabled = true;
			handler();
		});

		return button;
	}

	function actionLink(label, href) {
		var link = el('a', 'atfp-queue__link', label);

		link.href = href;
		link.target = '_blank';
		link.rel = 'noopener noreferrer';

		return link;
	}

	function jobAction(path, job) {
		request('POST', path, { job_ids: [job.job_id] }).then(function () {
			return load(false);
		}).catch(function () {
			say(i18n.actionFailed, true);
			load(false);
		});
	}

	function postCell(job) {
		var title = job.source_title || i18n.untitled;
		var name;

		if ('post' === job.kind && job.source_id) {
			name = el('a', 'atfp-queue__title', title);
			name.title = title;
			name.href = data.adminUrl + 'post.php?post=' + encodeURIComponent(job.source_id) + '&action=edit';
		} else {
			name = el('span', 'atfp-queue__title', title);
			name.title = title;
		}

		var sub = job.source_type || '';

		return cell('title', '', [el('div', 'atfp-queue__cellbody', '', [name].concat(sub ? [el('span', 'atfp-queue__sub', sub)] : []))]);
	}

	function languageCell(job) {
		var language = data.languages[job.target_lang] || {};
		var kids = [];

		if (language.flag) {
			var flag = el('img', 'atfp-queue__flag');

			flag.src = language.flag;
			flag.alt = '';
			flag.width = 18;
			kids.push(flag);
		}

		kids.push(el('span', '', job.target_language || language.name || job.target_lang));

		return cell('language', '', [el('span', 'atfp-queue__lang', '', kids)]);
	}

	function progressCell(job) {
		var total = parseInt(job.segment_count, 10) || 0;
		var done = Math.min(parseInt(job.segments_done, 10) || 0, total);
		var td = cell('progress', '');

		// A translation that was stopped before it started has no progress to show.
		if (total < 1 || (done < 1 && ['cancelled', 'skipped'].indexOf(job.state) > -1)) {
			td.appendChild(el('span', 'atfp-queue__muted', '—'));

			return td;
		}

		var bar = el('span', 'atfp-queue__bar is-' + chipKind(job.state));
		var fillBar = el('span', 'atfp-queue__bar-fill');

		fillBar.style.width = Math.round((done / total) * 100) + '%';
		bar.appendChild(fillBar);
		td.appendChild(el('div', 'atfp-queue__cellbody', '', [bar, el('span', 'atfp-queue__sub', fill(i18n.lines, done, total))]));

		return td;
	}

	function renderRow(job, rows) {
		var open = FINAL.indexOf(job.state) < 0;
		var actions = cell('actions', '');
		var actionsBody = el('div', 'atfp-queue__cellbody');
		var started = parseTime(job.queued_at);
		var warned = (job.warnings || []).length > 0;
		var shown = job.state;
		var kind = chipKind(shown);
		var chip = el('span', 'atfp-queue__chip is-' + kind + (RUNNING.indexOf(shown) > -1 ? ' is-live' : ''), '', [
			el('span', 'atfp-queue__chip-dot'),
			el('span', '', i18n.states[shown] || shown)
		]);
		var time = el('time', '', started ? ago(started) : String(job.queued_at));

		if (started) {
			time.dateTime = started.toISOString();
			time.title = started.toLocaleString();
			time.setAttribute('data-ts', String(started.getTime()));
		}

		if (job.can_cancel) {
			actionsBody.appendChild(actionButton(i18n.cancel, fill(i18n.cancelLabel, job.job_id), function () {
				jobAction('cancel', job);
			}));
		}

		// A failed, cancelled or skipped translation can only be restarted with AutoPoly Pro: the button is a link to it.
		if (job.can_restart) {
			var restartLink = el('a', 'button button-small atfp-queue__pro', i18n.retry);

			restartLink.href = data.proUrl + 'queue_restart';
			restartLink.target = '_blank';
			restartLink.rel = 'noopener noreferrer';
			restartLink.title = i18n.proHint;
			restartLink.setAttribute('aria-label', fill(i18n.retryLabel, job.job_id));
			actionsBody.appendChild(restartLink);
		}

		if (job.view_url) {
			actionsBody.appendChild(actionLink(i18n.view, job.view_url));
		}

		if (job.edit_url) {
			actionsBody.appendChild(actionLink(i18n.edit, job.edit_url));
		}

		if (warned) {
			var toggle = el('button', 'button-link atfp-queue__link', state.open[job.job_id] ? i18n.hideWarning : i18n.viewWarning);

			toggle.type = 'button';
			toggle.setAttribute('aria-label', fill(i18n.warningLabel, job.job_id));
			toggle.setAttribute('aria-expanded', state.open[job.job_id] ? 'true' : 'false');
			toggle.addEventListener('click', function () {
				if (state.open[job.job_id]) {
					delete state.open[job.job_id];
				} else {
					state.open[job.job_id] = true;
				}

				render(state.last);
			});
			actionsBody.appendChild(toggle);
		}

		actions.appendChild(actionsBody);

		var message = cell('message', '');

		if (job.message) {
			var text = el('span', 'atfp-queue__message-text' + ('failed' === job.state ? ' is-error' : ''), job.message);

			text.title = job.message;

			message.appendChild(text);
		} else {
			message.appendChild(el('span', 'atfp-queue__muted', '—'));
		}

		rows.appendChild(el('tr', open ? 'is-open' : '', '', [
			cell('job_id', '', [el('span', 'atfp-queue__id', '#' + job.job_id)]),
			postCell(job),
			languageCell(job),
			cell('provider', data.providers[job.provider] || job.provider),
			cell('state', '', [chip]),
			progressCell(job),
			message,
			cell('queued', '', [time]),
			actions
		]));

		if (warned && state.open[job.job_id]) {
			rows.appendChild(warningRow(job));
		}
	}

	function emptyRow(title, hint, button) {
		var kids = [el('strong', '', title), el('span', '', hint)];

		if (button) {
			kids.push(button);
		}

		var td = el('td', '', '', [el('div', 'atfp-queue__empty', '', kids)]);

		td.colSpan = 'open' === state.view ? COLUMNS.length : COLUMNS.length - 1;

		return el('tr', 'atfp-queue__empty-row', '', [td]);
	}

	function renderPager(answer) {
		var total = parseInt(answer.total, 10) || 0;
		var from = total > 0 ? (answer.page - 1) * answer.per_page + 1 : 0;
		var to = Math.min(total, answer.page * answer.per_page);

		infoBox.textContent = fill(i18n.rows, from, to, total);
		pageBox.textContent = answer.pages > 1 ? fill(i18n.pageOf, answer.page, answer.pages) : '';
		prevButton.disabled = answer.page <= 1;
		nextButton.disabled = answer.page >= answer.pages;
	}

	function render(answer) {
		var counts = answer.counts || {};

		state.last = answer;

		root.classList.toggle('is-view-open', 'open' === state.view);

		rowsBox.textContent = '';

		if (!answer.jobs.length) {
			if ('all' === state.view) {
				rowsBox.appendChild(emptyRow(i18n.emptyTitle, i18n.emptyHint, null));
			} else {
				var showAll = el('button', 'button', i18n.showAll);

				showAll.type = 'button';
				showAll.addEventListener('click', function () {
					state.view = 'all';
					state.page = 1;
					load(true);
				});
				rowsBox.appendChild(emptyRow(i18n.emptyViewTitle, i18n.emptyViewHint, showAll));
			}
		}

		answer.jobs.forEach(function (job) {
			renderRow(job, rowsBox);
		});

		renderViews(counts);
		renderSort();
		renderPager(answer);
		clearButton.disabled = !(parseInt(answer.clearable, 10) > 0);

		if (restartAllButton) {
			restartAllButton.hidden = ('failed' !== state.view && 'stopped' !== state.view) || countOf(counts, state.view) < 1;
		}

		if (cancelAllButton) {
			cancelAllButton.disabled = countOf(counts, 'open') < 1;
		}

		var live = countOf(counts, 'open') > 0;

		liveBox.hidden = !live;
		liveBox.querySelector('[data-live-text]').textContent = i18n.live;
	}

	function renderError() {
		rowsBox.textContent = '';

		var again = el('button', 'button button-primary', i18n.reload);

		again.type = 'button';
		again.addEventListener('click', function () {
			load(true);
		});
		rowsBox.appendChild(emptyRow(i18n.loadFailed, '', again));
		infoBox.textContent = '';
		pageBox.textContent = '';
	}

	function schedule(counts) {
		window.clearTimeout(state.timer);

		if (countOf(counts, 'open') > 0) {
			state.timer = window.setTimeout(function () {
				load(false);
			}, document.hidden ? data.refreshHidden : data.refreshMs);
		}
	}

	var pendingLoad = null;

	/**
	 * Ask the server for the page of rows that the screen shows.
	 *
	 * @param {boolean} skeleton Show the skeleton while the server answers (a new view, sort or page); a refresh in the background does not.
	 * @return {Promise}
	 */
	function load(skeleton) {
		window.clearTimeout(state.timer);

		var token = ++state.token;
		var view = VIEWS.filter(function (item) {
			return item.key === state.view;
		})[0];

		if (skeleton) {
			setLoading(true);
			rowsBox.textContent = '';
			rowsBox.appendChild(skeletonRows());
		}

		var pending = request('GET', 'list', { page: state.page, per_page: state.perPage, state: view.states, orderby: state.orderby, order: state.order }).then(function (answer) {
			// An older answer that arrives after a newer request is dropped.
			if (token !== state.token) {
				return null;
			}

			// A page past the end (rows were removed) shows the last page.
			if (!answer.jobs.length && answer.total > 0 && state.page > answer.pages) {
				state.page = Math.max(1, answer.pages);

				return load(false);
			}

			render(answer);
			setLoading(false);
			schedule(answer.counts || {});

			return answer;
		}).catch(function () {
			if (token === state.token) {
				setLoading(false);
				renderError();
			}
		});

		pendingLoad = pending;
		pending.then(function () {
			if (pendingLoad === pending) {
				pendingLoad = null;
			}
		});

		return pending;
	}

	data.perPage.forEach(function (choice) {
		var option = el('option', '', String(choice));

		option.value = String(choice);
		option.selected = choice === state.perPage;
		perPageSelect.appendChild(option);
	});

	Object.keys(i18n.sortOptions).forEach(function (value) {
		var option = el('option', '', i18n.sortOptions[value]);

		option.value = value;
		sortSelect.appendChild(option);
	});

	headers.forEach(function (th) {
		th.querySelector('[data-sort]').addEventListener('click', function () {
			setSort(th.getAttribute('data-sort-key'));
		});
	});

	sortSelect.addEventListener('change', function () {
		var parts = sortSelect.value.split(':');

		state.orderby = parts[0];
		state.order = 'asc' === parts[1] ? 'asc' : 'desc';
		state.page = 1;
		load(true);
	});

	perPageSelect.addEventListener('change', function () {
		state.perPage = parseInt(perPageSelect.value, 10);
		state.page = 1;

		try {
			window.localStorage.setItem(STORAGE_KEY, String(state.perPage));
		} catch (error) {
			// The choice is just not remembered.
		}

		load(true);
	});

	prevButton.addEventListener('click', function () {
		state.page = Math.max(1, state.page - 1);
		load(true);
	});

	nextButton.addEventListener('click', function () {
		state.page += 1;
		load(true);
	});

	if (cancelAllButton) {
		cancelAllButton.addEventListener('click', function () {
			if (!window.confirm(i18n.cancelAsk)) {
				return;
			}

			cancelAllButton.disabled = true;

			request('POST', 'cancel-all', { from_queue: true }).then(function (answer) {
				var count = answer && answer.cancelled ? Object.keys(answer.cancelled).length : 0;

				say(count > 0 ? fill(i18n.cancelAllDone, count) : i18n.cancelNone, false);
				load(false);
			}).catch(function () {
				say(i18n.actionFailed, true);
				load(false);
			});
		});
	}

	clearButton.addEventListener('click', function () {
		if (!window.confirm(i18n.clearConfirm)) {
			return;
		}

		clearButton.disabled = true;

		request('POST', 'clear-finished', {}).then(function (answer) {
			say(answer.deleted > 0 ? fill(i18n.cleared, answer.deleted) : i18n.nothingCleared, false);
			state.page = 1;
			load(true);
		}).catch(function () {
			say(i18n.actionFailed, true);
			load(false);
		});
	});

	document.addEventListener('visibilitychange', function () {
		if (!document.hidden && !pendingLoad) {
			load(false);
		}
	});

	// The times are words ("3 minutes ago"): keep them fresh when nothing else refreshes the table.
	window.setInterval(function () {
		Array.prototype.forEach.call(root.querySelectorAll('time[data-ts]'), function (node) {
			node.textContent = ago(new Date(parseInt(node.getAttribute('data-ts'), 10)));
		});
	}, 30000);

	renderSort();
	load(true);
})();
