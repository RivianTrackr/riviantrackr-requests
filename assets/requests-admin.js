/**
 * Owner requests admin: a back link, a view link and a one-line description
 * around the title; on the list, fill the Quick Edit type, status and vehicle fields
 * from the hidden data in each row's Status column.
 */
(() => {
	'use strict';
	const screen = window.rtrAdminScreen || {};
	const title = document.querySelector('.wrap h1.wp-heading-inline');
	if (title && screen.back) {
		const back = document.createElement('a');
		back.className = 'rtra-back';
		back.href = screen.back[0];
		back.textContent = screen.back[1];
		title.before(back);
	}
	if (title && screen.view) {
		const view = document.createElement('a');
		view.className = 'rtra-view';
		view.href = screen.view[0];
		view.target = '_blank';
		view.rel = 'noopener';
		view.textContent = screen.view[1];
		title.after(view);
	}
	if (title && screen.subtitle) {
		const sub = document.createElement('p');
		sub.className = 'rtra-subtitle';
		sub.textContent = screen.subtitle;
		(document.querySelector('.wrap .page-title-action') || title).after(sub);
	}
	if (!window.inlineEditPost) {
		return;
	}
	const edit = window.inlineEditPost.edit;
	window.inlineEditPost.edit = function (id) {
		edit.apply(this, arguments);
		const postId = typeof id === 'object' ? parseInt(this.getId(id), 10) : parseInt(id, 10);
		const data = document.getElementById(`rtr-inline-${postId}`);
		const row = document.getElementById(`edit-${postId}`);
		if (!data || !row) {
			return;
		}
		row.querySelector('[name="rtr_type"]').value = data.dataset.type || 'wish';
		row.querySelector('[name="rtr_status"]').value = data.dataset.status || 'open';
		const picked = (data.dataset.vehicle || '').split(', ');
		row.querySelectorAll('[name="rtr_vehicle[]"]').forEach((box) => {
			box.checked = picked.includes(box.value);
		});
	};
})();
