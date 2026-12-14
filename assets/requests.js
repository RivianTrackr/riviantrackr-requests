/**
 * Owner requests: board filters, votes, the post form with its duplicate
 * check, and reports. Pages are cached for everyone, so this asks
 * admin-ajax rtr_state who is signed in before anything personal shows.
 */
(() => {
	'use strict';

	// Account tab: "Show all" opens the rows past the first few.
	document.querySelectorAll('[data-rtr-more]').forEach((btn) => {
		const more = btn.textContent;
		btn.addEventListener('click', () => {
			const open = btn.getAttribute('aria-expanded') !== 'true';
			btn.previousElementSibling.querySelectorAll('[data-rtr-extra]').forEach((li) => {
				li.hidden = !open;
			});
			btn.setAttribute('aria-expanded', String(open));
			btn.textContent = open ? btn.dataset.less : more;
		});
	});

	// Account tab: Unfollow takes the row away.
	document.querySelectorAll('[data-rtr-following]').forEach((box) => {
		box.addEventListener('click', async (e) => {
			const btn = e.target.closest('[data-rtr-unfollow]');
			if (!btn || btn.disabled) {
				return;
			}
			btn.disabled = true;
			try {
				const res = await fetch(box.dataset.rest, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': box.dataset.nonce },
					body: JSON.stringify({ id: Number(btn.dataset.rtrUnfollow), on: 0 }),
				});
				if (!res.ok) {
					throw new Error(String(res.status));
				}
				btn.closest('li').remove();
				const list = box.querySelector('.rtr-acct-list');
				const more = box.querySelector('[data-rtr-more]');
				// Keep the same number of rows showing: the next hidden one moves up.
				const next = list.querySelector('li[data-rtr-extra][hidden]');
				if (next) {
					next.hidden = false;
					next.removeAttribute('data-rtr-extra');
				}
				if (more && !list.querySelector('li[data-rtr-extra]')) {
					more.remove();
				}
				if (!list.children.length) {
					list.remove();
					box.querySelector('[data-rtr-following-empty]').hidden = false;
				}
			} catch (err) {
				btn.disabled = false;
			}
		});
	});

	const root = document.querySelector('[data-rtr-board], [data-rtr-single]');
	if (!root) {
		return;
	}

	const cfg = {
		ajax: root.dataset.rtrAjax,
		rest: root.dataset.rtrRest,
		login: root.dataset.rtrLogin,
		signup: root.dataset.rtrSignup,
	};
	const $ = (sel, el = root) => el.querySelector(sel);
	const $$ = (sel, el = root) => Array.from(el.querySelectorAll(sel));
	const text = (key, el = root) => {
		const t = el.querySelector('template[data-rtr-t="' + key + '"]') || document.querySelector('template[data-rtr-t="' + key + '"]');
		return t ? t.innerHTML.trim() : '';
	};
	const decode = (html) => {
		const t = document.createElement('textarea');
		t.innerHTML = html;
		return t.value;
	};

	let state = { signedIn: false, votes: new Set(), follows: new Set(), counts: {}, nonce: '', userId: 0, moderator: false };

	/* ───────────── State ───────────── */

	const ready = fetch(cfg.ajax + '?action=rtr_state', { credentials: 'same-origin', cache: 'no-store' })
		.then((r) => r.json())
		.then((json) => {
			const d = (json && json.data) || {};
			state = {
				signedIn: !!d.signedIn,
				votes: new Set((d.votes || []).map(Number)),
				follows: new Set((d.follows || []).map(Number)),
				counts: d.counts || {},
				nonce: d.nonce || '',
				userId: Number(d.userId || 0),
				moderator: !!d.moderator,
			};
			showEdit();
			paintVotes();
			if (root.matches('[data-rtr-board]')) {
				apply();
			}
			resume();
		})
		.catch(() => {});

	function paintVotes() {
		$$('[data-rtr-vote]', document).forEach((btn) => {
			const id = Number(btn.dataset.rtrVote);
			btn.setAttribute('aria-pressed', state.votes.has(id) ? 'true' : 'false');
			if (id in state.counts) {
				setCount(id, state.counts[id]);
			}
		});
		paintFollow();
	}

	// Follow sits on the request page. Voters already hear when it ships, so it hides for them.
	function paintFollow() {
		$$('[data-rtr-follow]', document).forEach((btn) => {
			const id = Number(btn.dataset.rtrFollow);
			btn.hidden = state.votes.has(id);
			btn.setAttribute('aria-pressed', state.follows.has(id) ? 'true' : 'false');
		});
	}

	document.addEventListener('click', async (e) => {
		const btn = e.target.closest('[data-rtr-follow]');
		if (!btn) {
			return;
		}
		e.preventDefault();
		await ready;
		const id = Number(btn.dataset.rtrFollow);
		if (!state.signedIn) {
			askToSignIn('', '', 'follow-title');
			return;
		}
		const on = !state.follows.has(id);
		on ? state.follows.add(id) : state.follows.delete(id);
		paintFollow();
		try {
			await post('follow', { id, on: on ? 1 : 0 });
			toast(text(on ? 'followed' : 'unfollowed'));
		} catch (err) {
			on ? state.follows.delete(id) : state.follows.add(id);
			paintFollow();
			toast(err.message !== 'error' ? err.message : text('error'));
		}
	});

	function setCount(id, n) {
		$$('[data-rtr-vote="' + id + '"] [data-rtr-count]', document).forEach((el) => {
			el.textContent = String(n);
		});
		const row = $('.rtr-row[data-id="' + id + '"]');
		if (row) {
			row.dataset.votes = String(n);
		}
	}

	// Live character count under each field with a min and max length.
	function counters(f) {
		if (!f) {
			return;
		}
		const fmt = (n) => n.toLocaleString();
		f.querySelectorAll('.rtr-field[maxlength][data-min]').forEach((field) => {
			const out = document.createElement('p');
			out.className = 'rtr-count';
			field.after(out);
			const min = Number(field.dataset.min);
			const max = Number(field.maxLength);
			const update = () => {
				const n = field.value.trim().length;
				out.textContent = n === 0 ? '' : n < min ? `${fmt(min - n)} more characters needed` : `${fmt(n)} / ${fmt(max)}`;
			};
			field.addEventListener('input', update);
			f.addEventListener('reset', () => setTimeout(update));
			update();
		});
	}

	function picked(f) {
		return [...f.querySelectorAll('input[name="vehicle"]:checked')].map((i) => i.value);
	}

	async function post(route, body) {
		const res = await fetch(cfg.rest + route, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': state.nonce },
			body: JSON.stringify(body),
		});
		const json = await res.json().catch(() => ({}));
		if (!res.ok) {
			const err = new Error((json && json.message) || 'error');
			err.status = res.status;
			throw err;
		}
		return json;
	}

	function toast(msg) {
		const el = $('[data-rtr-toast]');
		if (!el || !msg) {
			return;
		}
		el.textContent = decode(msg);
		el.hidden = false;
		clearTimeout(toast.timer);
		toast.timer = setTimeout(() => {
			el.hidden = true;
		}, 4000);
	}

	/* ───────────── Sign in ───────────── */

	function here(param, value) {
		const url = new URL(window.location.href);
		url.hash = '';
		if (param) {
			url.searchParams.set(param, value);
		}
		return url.toString();
	}

	function withRedirect(base, back) {
		const url = new URL(base, window.location.href);
		url.searchParams.set('redirect_to', back);
		return url.toString();
	}

	function askToSignIn(param, value, titleKey) {
		const dialog = $('[data-rtr-dialog]');
		const back = here(param, value);
		if (!dialog || typeof dialog.showModal !== 'function') {
			window.location.href = withRedirect(cfg.login, back);
			return;
		}
		$('[data-rtr-signin]', dialog).href = withRedirect(cfg.login, back);
		$('[data-rtr-join]', dialog).href = withRedirect(cfg.signup, back);
		const title = $('[data-rtr-dialog-title]', dialog);
		title.dataset.default = title.dataset.default || title.innerHTML;
		title.innerHTML = titleKey ? text(titleKey) || title.dataset.default : title.dataset.default;
		dialog.showModal();
	}

	document.addEventListener('click', (e) => {
		if (e.target.closest('[data-rtr-close]')) {
			e.target.closest('dialog').close();
		} else if (e.target.matches('dialog.rtr-dialog')) {
			e.target.close(); // Backdrop.
		}
	});

	/* What's new opens as a dialog on the board; the link stays a plain link
	   to the page without JS or <dialog>. A dot shows until this browser has
	   opened the newest release, remembered in localStorage. */
	const wnLink = $('[data-rtr-wn]');
	const wnDialog = document.querySelector('[data-rtr-wn-dialog]');
	if (wnLink && wnDialog && typeof wnDialog.showModal === 'function') {
		const SEEN_KEY = 'rtr_seen_version';
		const latest = wnLink.dataset.version || '';
		const seen = () => {
			try {
				return window.localStorage.getItem(SEEN_KEY) || '';
			} catch (err) {
				return '';
			}
		};
		const paintDot = () => {
			$('.rtr-wn-dot', wnLink).hidden = !latest || latest === seen();
		};
		paintDot();
		wnLink.addEventListener('click', (e) => {
			e.preventDefault();
			wnDialog.showModal();
			try {
				window.localStorage.setItem(SEEN_KEY, latest);
			} catch (err) {
				// Private mode: the dot shows every visit.
			}
			paintDot();
		});
	}

	/** Finish what a signed-out reader started, once they're back. */
	function resume() {
		const url = new URL(window.location.href);
		const voteId = Number(url.searchParams.get('rtr_vote'));
		const wantsPost = url.searchParams.get('rtr_post') === '1';
		if (!voteId && !wantsPost) {
			return;
		}
		url.searchParams.delete('rtr_vote');
		url.searchParams.delete('rtr_post');
		history.replaceState(null, '', url.toString());
		if (!state.signedIn) {
			return;
		}
		if (voteId) {
			const btn = $('[data-rtr-vote="' + voteId + '"]', document);
			if (btn) {
				btn.scrollIntoView({ block: 'center' });
				if (!state.votes.has(voteId) && !btn.disabled) {
					vote(voteId, true);
				}
			}
		}
		if (wantsPost) {
			openForm();
		}
	}

	/* ───────────── Votes ───────────── */

	async function vote(id, on, note = '') {
		const before = state.votes.has(id);
		const count = Number(($('[data-rtr-vote="' + id + '"] [data-rtr-count]', document) || {}).textContent || 0);
		on ? state.votes.add(id) : state.votes.delete(id);
		setCount(id, Math.max(0, count + (on === before ? 0 : on ? 1 : -1)));
		paintVotes();
		try {
			const res = await post('vote', { id, on: on ? 1 : 0, note });
			setCount(id, res.votes);
			return res;
		} catch (err) {
			before ? state.votes.add(id) : state.votes.delete(id);
			setCount(id, count);
			paintVotes();
			toast(err.message !== 'error' ? err.message : text('error'));
			throw err;
		}
	}

	document.addEventListener('click', async (e) => {
		const btn = e.target.closest('[data-rtr-vote]');
		if (!btn || btn.disabled) {
			return;
		}
		e.preventDefault();
		await ready;
		const id = Number(btn.dataset.rtrVote);
		if (!state.signedIn) {
			askToSignIn('rtr_vote', id);
			return;
		}
		vote(id, !state.votes.has(id)).catch(() => {});
	});

	/* ───────────── Reports ───────────── */

	document.addEventListener('click', async (e) => {
		const btn = e.target.closest('[data-rtr-report]');
		if (!btn) {
			return;
		}
		e.preventDefault();
		await ready;
		if (!state.signedIn) {
			askToSignIn('', '', 'report-title');
			return;
		}
		const dialog = $('[data-rtr-report-dialog]');
		if (!dialog || typeof dialog.showModal !== 'function') {
			return;
		}
		const form = $('[data-rtr-report-form]', dialog);
		const kind = btn.dataset.rtrReport;
		form.reset();
		form.dataset.kind = kind;
		form.dataset.id = btn.dataset.id;
		const heading = $('[data-rtr-report-heading]', dialog);
		heading.textContent = kind === 'comment' ? heading.dataset.comment : heading.dataset.request;
		$$('[data-rtr-request-only]', dialog).forEach((l) => (l.hidden = kind === 'comment'));
		form.elements.note.placeholder = '';
		$('[data-rtr-msg]', form).hidden = true;
		reportBtn = btn;
		dialog.showModal();
	});

	let reportBtn = null;
	const reportForm = $('[data-rtr-report-form]');
	if (reportForm) {
		// The note's hint only shows for Duplicate, where a link helps.
		reportForm.addEventListener('change', (e) => {
			if (e.target.name === 'reason') {
				const note = reportForm.elements.note;
				note.placeholder = e.target.value === 'duplicate' ? note.dataset.duplicate : '';
			}
		});
		reportForm.addEventListener('submit', async (e) => {
			e.preventDefault();
			const msg = $('[data-rtr-msg]', reportForm);
			const reason = (reportForm.querySelector('input[name="reason"]:checked') || {}).value || '';
			if (!reason) {
				msg.textContent = text('report-pick');
				msg.hidden = false;
				return;
			}
			const submit = $('button[type="submit"]', reportForm);
			submit.disabled = true;
			try {
				await post('report', { kind: reportForm.dataset.kind, id: Number(reportForm.dataset.id), reason, note: reportForm.elements.note.value.trim() });
				reportForm.closest('dialog').close();
				if (reportBtn) {
					reportBtn.disabled = true;
				}
				toast(text('reported'));
			} catch (err) {
				msg.textContent = err.message !== 'error' ? err.message : text('error');
				msg.hidden = false;
			} finally {
				submit.disabled = false;
			}
		});
	}

	/* ───────────── Edit (request page: the author while Open, moderators always) ───────────── */

	function showEdit() {
		const btn = $('[data-rtr-edit]');
		if (!btn) {
			return;
		}
		// Only moderators edit; members can't change a request once posted.
		if (state.moderator) {
			btn.hidden = false;
		}
	}

	// Moderators get status, release, source and closed reason, fetched so they never sit in the cached page.
	async function loadMod(dialog, id) {
		const slot = $('[data-rtr-mod]', dialog);
		if (!state.moderator || !slot || slot.dataset.loaded) {
			return;
		}
		const res = await fetch(cfg.ajax + '?action=rtr_mod_form&id=' + id, { credentials: 'same-origin', cache: 'no-store' });
		const json = await res.json().catch(() => ({}));
		if (!json.success) {
			return;
		}
		slot.innerHTML = json.data.html;
		slot.dataset.loaded = '1';
		slot.hidden = false;
		const title = $('#rtr-edit-title', dialog);
		title.textContent = title.dataset.rtrModTitle;
	}

	document.addEventListener('click', async (e) => {
		const btn = e.target.closest('[data-rtr-edit]');
		const dialog = $('[data-rtr-edit-dialog]');
		if (!btn || !dialog || typeof dialog.showModal !== 'function') {
			return;
		}
		e.preventDefault();
		await loadMod(dialog, btn.dataset.rtrEdit).catch(() => {});
		dialog.showModal();
	});

	// Moderators: delete moves the request to the trash, then back to the board.
	document.addEventListener('click', async (e) => {
		const btn = e.target.closest('[data-rtr-delete]');
		if (!btn || !window.confirm(btn.dataset.confirm)) {
			return;
		}
		e.preventDefault();
		const msg = $('[data-rtr-msg]', btn.closest('form'));
		btn.disabled = true;
		try {
			const res = await post('delete', { id: Number(btn.dataset.rtrDelete) });
			window.location.href = res.url || '/';
		} catch (err) {
			btn.disabled = false;
			if (msg) {
				msg.textContent = decode(err.message !== 'error' ? err.message : text('error'));
				msg.hidden = false;
			}
		}
	});

	const editForm = $('[data-rtr-edit-form]');
	counters(editForm);
	if (editForm) {
		editForm.addEventListener('submit', async (e) => {
			e.preventDefault();
			const msg = $('[data-rtr-msg]', editForm);
			const save = $('button[type="submit"]', editForm);
			msg.hidden = true;
			save.disabled = true;
			try {
				const body = {
					id: Number(editForm.dataset.id),
					type: editForm.elements.type.value,
					title: editForm.elements.title.value,
					details: editForm.elements.details.value,
					vehicle: picked(editForm),
				};
				if (editForm.elements.status) {
					['status', 'update_id', 'source_url', 'source_label', 'closed_reason', 'closed_note', 'official'].forEach((k) => {
						body[k] = editForm.elements[k].value;
					});
				}
				const res = await post('edit', body);
				const url = new URL(res.url || window.location.href);
				url.searchParams.set('edited', String(Date.now()));
				window.location.href = url.toString();
			} catch (err) {
				save.disabled = false;
				msg.textContent = decode(err.message !== 'error' ? err.message : text('error'));
				msg.hidden = false;
			}
		});
	}

	/* ───────────── Board ───────────── */

	const board = root.matches('[data-rtr-board]') ? root : null;
	const PAGE = 25;
	const view = { tab: 'top', type: '', vehicle: '', q: '', limit: PAGE };

	function apply() {
		const list = $('[data-rtr-rows]');
		if (!list) {
			return;
		}
		const words = view.q.toLowerCase().split(/\s+/).filter(Boolean);
		const rows = $$('.rtr-row', list);
		const shown = rows.filter((row) => {
			const status = row.dataset.status;
			const ok =
				// Planned (with In early access, like the header count) and Shipped list only those; Top and New list everything not shipped.
				(view.tab === 'planned'
					? status === 'planned' || status === 'early'
					: view.tab === 'shipped'
						? status === 'shipped'
						: status !== 'shipped' && status !== 'closed' && (view.tab !== 'trending' || Number(row.dataset.trend) > 0)) &&
				(!view.type || row.dataset.type === view.type) &&
				// A request with no models picked is for every model, so it shows under each one.
				(!view.vehicle || !row.dataset.vehicle || row.dataset.vehicle.split(' ').includes(view.vehicle)) &&
				words.every((w) => row.dataset.text.includes(w));
			row.hidden = !ok;
			return ok;
		});
		const byVotes = (a, b) => Number(b.dataset.votes) - Number(a.dataset.votes) || b.dataset.date.localeCompare(a.dataset.date);
		const byDate = (a, b) => b.dataset.date.localeCompare(a.dataset.date);
		// Trending: most member votes in the last few weeks, then all-time votes.
		const byTrend = (a, b) => Number(b.dataset.trend) - Number(a.dataset.trend) || byVotes(a, b);
		const order = view.tab === 'top' ? byVotes : view.tab === 'trending' ? byTrend : byDate;
		rows.sort(order).forEach((row) => list.appendChild(row));
		// Show the first view.limit matches; Show more adds PAGE at a time.
		shown.sort(order).forEach((row, i) => {
			row.hidden = i >= view.limit;
		});
		const more = $('[data-rtr-more]');
		more.hidden = shown.length <= view.limit;
		const btn = $('button', more);
		btn.textContent = btn.dataset.label.replace('%d', String(Math.min(PAGE, shown.length - view.limit)));
		$('[data-rtr-empty]').hidden = shown.length > 0;
		$$('[data-rtr-empty-for]').forEach((el) => {
			el.hidden = el.dataset.rtrEmptyFor !== (['planned', 'shipped', 'trending'].includes(view.tab) ? view.tab : 'open');
		});
	}

	// A new tab, type or search starts again from the first page.
	function refilter() {
		view.limit = PAGE;
		apply();
	}

	if (board) {
		const initial = new URL(window.location.href).searchParams.get('tab');
		if (['trending', 'new', 'planned', 'shipped'].includes(initial)) {
			view.tab = initial;
			$$('[data-rtr-tab]').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.rtrTab === initial)));
		}
		apply();

		$$('[data-rtr-tab]').forEach((btn) =>
			btn.addEventListener('click', () => {
				view.tab = btn.dataset.rtrTab;
				$$('[data-rtr-tab]').forEach((b) => b.setAttribute('aria-pressed', String(b === btn)));
				const url = new URL(window.location.href);
				view.tab === 'top' ? url.searchParams.delete('tab') : url.searchParams.set('tab', view.tab);
				history.replaceState(null, '', url.toString());
				refilter();
			})
		);
		$$('[data-rtr-type]').forEach((btn) =>
			btn.addEventListener('click', () => {
				view.type = view.type === btn.dataset.rtrType ? '' : btn.dataset.rtrType;
				$$('[data-rtr-type]').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.rtrType === view.type)));
				refilter();
			})
		);
		const vehicle = $('[data-rtr-vehicle]');
		const startVehicle = new URL(window.location.href).searchParams.get('vehicle') || '';
		if ([...vehicle.options].some((o) => o.value === startVehicle)) {
			vehicle.value = startVehicle;
			view.vehicle = startVehicle;
			vehicle.parentElement.classList.toggle('is-on', startVehicle !== '');
			apply();
		}
		vehicle.addEventListener('change', () => {
			view.vehicle = vehicle.value;
			vehicle.parentElement.classList.toggle('is-on', view.vehicle !== '');
			const url = new URL(window.location.href);
			view.vehicle ? url.searchParams.set('vehicle', view.vehicle) : url.searchParams.delete('vehicle');
			history.replaceState(null, '', url.toString());
			refilter();
		});
		const q = $('[data-rtr-q]');
		q.addEventListener('input', () => {
			view.q = q.value.trim();
			refilter();
		});
		$('[data-rtr-more] button').addEventListener('click', () => {
			view.limit += PAGE;
			apply();
		});
	}

	/* ───────────── Post form ───────────── */

	const form = $('[data-rtr-form]');
	counters(form);
	let checkedFor = '';

	function message(msg) {
		const el = $('[data-rtr-msg]', form);
		el.textContent = msg ? decode(msg) : '';
		el.hidden = !msg;
	}

	function draft() {
		return {
			type: form.elements.type.value,
			title: form.elements.title.value.trim(),
			details: form.elements.details.value.trim(),
			vehicle: picked(form),
		};
	}

	const key = (d) => [d.type, d.title, d.details].join('\u0000');

	const postDialog = form && form.closest('dialog');

	function openForm() {
		if (typeof postDialog.showModal === 'function') {
			postDialog.showModal();
		} else {
			postDialog.setAttribute('open', '');
		}
		// On a phone the keyboard would cover the sheet before it is seen, so
		// focus the title only where there is a real pointer.
		if (window.matchMedia('(hover: hover)').matches) {
			form.elements.title.focus();
		}
	}

	function closeForm() {
		if (postDialog.open) {
			postDialog.close();
		}
	}

	/** Runs however the sheet closes: Cancel, the close button, Escape or the backdrop. */
	function resetForm() {
		$('[data-rtr-sim]', form).hidden = true;
		message('');
		checkedFor = '';
		setSubmit('continue');
	}

	function setSubmit(mode) {
		const btn = $('[data-rtr-submit]', form);
		btn.dataset.mode = mode;
		// With matches showing, the choice is Vote instead or Mine is different.
		btn.hidden = mode === 'post';
	}

	function busy(on) {
		$$('button', form).forEach((b) => (b.disabled = on));
		form.setAttribute('aria-busy', String(on));
	}

	if (form) {
		$('[data-rtr-open]').addEventListener('click', async () => {
			await ready;
			state.signedIn ? openForm() : askToSignIn('rtr_post', '1', 'post-title');
		});
		$('[data-rtr-cancel]', form).addEventListener('click', closeForm);
		postDialog.addEventListener('close', resetForm);
		$('[data-rtr-different]', form).addEventListener('click', () => submit());
		form.addEventListener('input', () => {
			if (checkedFor && checkedFor !== key(draft())) {
				$('[data-rtr-sim]', form).hidden = true;
				checkedFor = '';
				setSubmit('continue');
			}
		});

		form.addEventListener('submit', async (e) => {
			e.preventDefault();
			const d = draft();
			if (d.title.length < 10 || d.details.length < 20) {
				message(text(d.title.length < 10 ? 'short-title' : 'short-details'));
				return;
			}
			if (checkedFor === key(d)) {
				if ($('[data-rtr-submit]', form).dataset.mode !== 'post') {
					submit(); // A retry after a failed post.
				}
				return;
			}
			message('');
			busy(true);
			const head = $('[data-rtr-sim-head]', form);
			$('[data-rtr-sim]', form).hidden = false;
			head.textContent = decode(text('checking'));
			$('[data-rtr-sim-list]', form).innerHTML = '';
			$('[data-rtr-sim-by]', form).textContent = '';
			try {
				const res = await post('check', d);
				checkedFor = key(d);
				if (!res.matches || !res.matches.length) {
					$('[data-rtr-sim]', form).hidden = true;
					busy(false);
					submit();
					return;
				}
				showMatches(res, d);
				setSubmit('post');
			} catch (err) {
				$('[data-rtr-sim]', form).hidden = true;
				message(err.message !== 'error' ? err.message : text('error'));
			}
			busy(false);
		});
	}

	function showMatches(res, d) {
		const same = res.matches.some((m) => m.relation === 'same');
		$('[data-rtr-sim-head]', form).textContent = decode(text(same ? 'same' : 'related'));
		$('[data-rtr-sim-by]', form).textContent = decode(text(res.source === 'claude' ? 'claude' : 'keywords'));
		const list = $('[data-rtr-sim-list]', form);
		list.innerHTML = '';
		res.matches.forEach((m) => {
			const row = document.createElement('div');
			row.className = 'rtr-sim__row';
			const info = document.createElement('div');
			const a = document.createElement('a');
			a.href = m.url;
			a.textContent = m.title;
			a.target = '_blank';
			a.rel = 'noopener';
			const meta = document.createElement('span');
			meta.className = 'rtr-small';
			meta.textContent = m.votes + ' ' + (m.votes === 1 ? 'vote' : 'votes') + (m.status !== 'open' ? ' · ' + m.status_label : '');
			info.append(a, meta);
			if (m.reason) {
				const why = document.createElement('span');
				why.className = 'rtr-sim__why';
				why.textContent = m.reason;
				info.append(why);
			}
			const btn = document.createElement('button');
			btn.type = 'button';
			btn.className = 'rtr-btn rtr-btn--ghost';
			btn.textContent = decode(text('instead'));
			btn.disabled = state.votes.has(Number(m.id)) || m.status === 'shipped' || m.status === 'closed';
			btn.addEventListener('click', () => voteInstead(m, d));
			row.append(info, btn);
			list.append(row);
		});
		let note = $('[data-rtr-note]', form);
		if (!note) {
			const label = document.createElement('label');
			label.className = 'rtr-check';
			label.innerHTML = '<input type="checkbox" data-rtr-note checked> <span></span>';
			label.querySelector('span').textContent = decode(text('note'));
			list.after(label);
			note = $('[data-rtr-note]', form);
		}
	}

	async function voteInstead(m, d) {
		busy(true);
		const note = $('[data-rtr-note]', form);
		try {
			await vote(Number(m.id), true, note && note.checked ? d.title + '\n\n' + d.details : '');
			form.reset();
			closeForm();
			toast(text('voted'));
			window.location.href = m.url;
		} catch (err) {
			busy(false);
		}
	}

	async function submit() {
		busy(true);
		message('');
		try {
			const res = await post('submit', draft());
			if (res.status === 'publish' && res.url) {
				window.location.href = res.url;
				return;
			}
			form.reset();
			closeForm();
			toast(text('held'));
		} catch (err) {
			message(err.message !== 'error' ? err.message : text('error'));
		}
		busy(false);
	}
})();
