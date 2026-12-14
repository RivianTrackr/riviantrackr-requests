/**
 * Owner requests list: a one-line description under the title, and fill the Quick Edit type, status and vehicle fields
 * from the hidden data in each row's Status column.
 */
(() => {
	'use strict';
	const title = document.querySelector('.wrap h1.wp-heading-inline');
	if (title && window.rtrAdminSubtitle) {
		const sub = document.createElement('p');
		sub.className = 'rtra-subtitle';
		sub.textContent = window.rtrAdminSubtitle;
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
