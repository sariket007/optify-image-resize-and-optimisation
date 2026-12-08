(function () {
	'use strict';

	const cfg = window.optifyConfig;
	if (!cfg) return;

	const i18n = cfg.i18n || {};
	const selectedIds = new Set();
	const stagedItems = new Map();
	let currentPage = 1;
	let currentSearch = '';
	let isBusy = false;

	const el = (id) => document.getElementById(id);

	const modeSel = el('optify-mode');
	const qualityIn = el('optify-quality');
	const maxWIn = el('optify-max-w');
	const maxHIn = el('optify-max-h');
	const searchIn = el('optify-search');
	const searchBtn = el('optify-search-btn');
	const selectedCount = el('optify-selected-count');
	const clearBtn = el('optify-clear-sel');
	const previewBtn = el('optify-preview-btn');
	const mediaBody = el('optify-media-body');
	const pagination = el('optify-pagination');
	const noticeBox = el('optify-notice');
	const progressBox = el('optify-progress');
	const progressFill = el('optify-progress-fill');
	const progressText = el('optify-progress-text');
	const reviewSec = el('optify-review-section');
	const reviewBody = el('optify-review-body');
	const reviewAll = el('optify-review-all');
	const commitBtn = el('optify-commit-btn');
	const discardBtn = el('optify-discard-btn');
	const librarySec = el('optify-library-section');

	const modal = el('optify-compare-modal');
	const modalClose = el('optify-modal-close');
	const modalTitle = el('optify-modal-title');
	const modalDiff = el('optify-modal-diff');
	const modalBeforeMeta = el('optify-modal-before-meta');
	const modalAfterMeta = el('optify-modal-after-meta');
	const modalBeforeImg = el('optify-modal-before-img');
	const modalAfterImg = el('optify-modal-after-img');

	if (!mediaBody) return;

	function post(action, payload = {}) {
		const fd = new FormData();
		fd.append('action', action);
		fd.append('nonce', cfg.nonce);

		Object.entries(payload).forEach(([k, v]) => {
			if (Array.isArray(v)) {
				v.forEach((item) => fd.append(k + '[]', item));
			} else {
				fd.append(k, v);
			}
		});

		return fetch(cfg.ajaxUrl, { method: 'POST', body: fd }).then((r) => r.json());
	}

	function showNotice(msg, type = 'success') {
		noticeBox.className = 'notice notice-' + type;
		noticeBox.querySelector('p').textContent = msg;
		noticeBox.hidden = false;
	}

	function hideNotice() {
		noticeBox.hidden = true;
	}

	function resetProgress() {
		progressFill.style.width = '0%';
		progressText.textContent = '';
		progressBox.hidden = true;
	}

	function updateModeFields() {
		const mode = modeSel.value;
		const showResize = mode === 'resize' || mode === 'resize_crop';
		document.querySelectorAll('.optify-resize-only').forEach((n) => {
			n.hidden = !showResize;
		});
	}

	function updateSelectionUI() {
		const count = selectedIds.size;
		selectedCount.textContent = `${count} / ${cfg.maxBatch} ${i18n.selected || 'selected'}`;
		clearBtn.disabled = count === 0 || isBusy;
		previewBtn.disabled = count === 0 || isBusy;

		mediaBody.querySelectorAll('input[type="checkbox"]').forEach((cb) => {
			const id = Number(cb.value);
			cb.checked = selectedIds.has(id);
			cb.disabled = !cb.checked && count >= cfg.maxBatch;
		});
	}

	function updateReviewHeaderState() {
		const allCbs = reviewBody.querySelectorAll('.optify-approve-cb');
		const checkedCbs = reviewBody.querySelectorAll('.optify-approve-cb:checked');
		const baseLabel = i18n.saveBtn || 'Save Optimized';
		reviewAll.checked = allCbs.length > 0 && checkedCbs.length === allCbs.length;
		commitBtn.textContent = checkedCbs.length > 0 ? `${baseLabel} (${checkedCbs.length})` : baseLabel;
	}

	function esc(str) {
		return String(str ?? '')
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#39;');
	}

	function openCompareModal(id) {
		const item = stagedItems.get(Number(id));
		if (!item || !modal) return;

		const isSmaller = item.diff_bytes >= 0;
		const sign = isSmaller ? '-' : '+';

		modalTitle.textContent = item.filename;
		modalDiff.className = 'optify-modal-diff ' + (isSmaller ? 'optify-diff-saved' : 'optify-diff-larger');
		modalDiff.textContent = `${sign}${item.diff_str} (${sign}${Math.abs(Number(item.diff_pct))}%)`;

		modalBeforeMeta.textContent = `${Number(item.orig_w)} × ${Number(item.orig_h)} · ${item.orig_str}`;
		modalAfterMeta.textContent = `${Number(item.new_w)} × ${Number(item.new_h)} · ${item.new_str}`;

		modalBeforeImg.src = item.orig_url || '';
		modalAfterImg.src = item.staged_url || '';

		modal.hidden = false;
	}

	function closeCompareModal() {
		if (!modal || modal.hidden) return;
		modal.hidden = true;
		modalBeforeImg.src = '';
		modalAfterImg.src = '';
	}

	function loadMedia(page = 1) {
		currentPage = page;
		mediaBody.innerHTML = `<tr><td colspan="6">${esc(i18n.loading || 'Loading...')}</td></tr>`;

		post('optify_fetch_media', { paged: page, search: currentSearch })
			.then((res) => {
				if (!res.success) {
					mediaBody.innerHTML = `<tr><td colspan="6">${esc(i18n.loadFailed || 'Failed to load images.')}</td></tr>`;
					return;
				}

				const { items, total_pages } = res.data;
				if (!items.length) {
					mediaBody.innerHTML = `<tr><td colspan="6">${esc(i18n.noImages || 'No JPEG/PNG images found.')}</td></tr>`;
					pagination.innerHTML = '';
					return;
				}

				mediaBody.innerHTML = items
					.map((item) => {
						const id = Number(item.id);
						const checked = selectedIds.has(id) ? 'checked' : '';
						return `
							<tr>
								<th class="check-column"><input type="checkbox" value="${id}" ${checked}></th>
								<td>${item.thumb ? `<img class="optify-thumb" src="${esc(item.thumb)}" alt="">` : ''}</td>
								<td>${esc(item.filename)}</td>
								<td>${esc(item.dims)}</td>
								<td>${esc(item.size_str)}</td>
								<td>${esc(item.mime)}</td>
							</tr>
						`;
					})
					.join('');

				renderPagination(page, total_pages);
				updateSelectionUI();
			})
			.catch(() => {
				mediaBody.innerHTML = `<tr><td colspan="6">${esc(i18n.networkError || 'Network error loading images.')}</td></tr>`;
			});
	}

	function renderPagination(page, total) {
		if (total <= 1) {
			pagination.innerHTML = '';
			return;
		}
		pagination.innerHTML = `
			<span class="pagination-links">
				<button type="button" class="button" data-page="${Number(page) - 1}" ${page <= 1 ? 'disabled' : ''}>&lsaquo; Prev</button>
				<span class="paging-input">Page ${Number(page)} of ${Number(total)}</span>
				<button type="button" class="button" data-page="${Number(page) + 1}" ${page >= total ? 'disabled' : ''}>Next &rsaquo;</button>
			</span>
		`;
	}

	async function runPreview() {
		if (!selectedIds.size || isBusy) return;

		const mode = modeSel.value;
		const quality = Number(qualityIn.value) || 80;
		const max_w = Number(maxWIn.value) || 0;
		const max_h = Number(maxHIn.value) || 0;

		if (mode === 'resize_crop' && (max_w <= 0 || max_h <= 0)) {
			showNotice(i18n.cropDimsRequired || 'Cropped resize requires both Max Width and Max Height greater than 0.', 'error');
			return;
		}

		isBusy = true;
		hideNotice();
		stagedItems.clear();
		updateSelectionUI();

		const ids = Array.from(selectedIds);

		reviewBody.innerHTML = '';
		reviewSec.hidden = true;
		progressFill.style.width = '0%';
		progressText.textContent = '';
		progressBox.hidden = false;

		let processed = 0;

		for (let i = 0; i < ids.length; i++) {
			const id = ids[i];
			progressText.textContent = `Processing ${i + 1} of ${ids.length}...`;
			progressFill.style.width = `${Math.round((i / ids.length) * 100)}%`;

			try {
				const res = await post('optify_stage_item', {
					id,
					mode,
					quality,
					max_w,
					max_h,
					reset: i === 0 ? 1 : 0,
				});

				if (res.success) {
					stagedItems.set(Number(res.data.id), res.data);
					appendReviewRow(res.data);
					processed++;
				} else {
					appendErrorRow(id, res.data?.message || 'Processing failed.');
				}
			} catch (err) {
				appendErrorRow(id, 'Request timed out or failed.');
			}
		}

		progressFill.style.width = '100%';
		progressText.textContent = `Ready: ${processed} of ${ids.length} staged for review.`;

		isBusy = false;
		librarySec.hidden = true;
		reviewSec.hidden = false;
		commitBtn.disabled = processed === 0;
		updateReviewHeaderState();
		updateSelectionUI();
	}

	function appendReviewRow(item) {
		const id = Number(item.id);
		const isSmaller = item.diff_bytes >= 0;
		const diffClass = isSmaller ? 'optify-diff-saved' : 'optify-diff-larger';
		const sign = isSmaller ? '-' : '+';
		const checked = isSmaller ? 'checked' : '';
		const note = item.has_scaled_dup
			? `<span class="optify-note">${esc(i18n.scaledNote || 'Redundant unscaled original will also be removed')}</span>`
			: '';

		const thumbHtml = item.thumb
			? `<button type="button" class="optify-thumb-btn" data-compare="${id}" title="${esc(i18n.compareBtn || 'Compare')}"><img class="optify-thumb" src="${esc(item.thumb)}" alt=""></button>`
			: '';

		const tr = document.createElement('tr');
		tr.innerHTML = `
			<th class="check-column"><input type="checkbox" class="optify-approve-cb" value="${id}" ${checked}></th>
			<td>${thumbHtml}</td>
			<td>${esc(item.filename)}${note}</td>
			<td>${Number(item.orig_w)} &times; ${Number(item.orig_h)}<br><small>${esc(item.orig_str)}</small></td>
			<td>${Number(item.new_w)} &times; ${Number(item.new_h)}<br><small>${esc(item.new_str)}</small></td>
			<td><span class="${diffClass}">${sign}${esc(item.diff_str)} (${sign}${Math.abs(Number(item.diff_pct))}%)</span></td>
			<td><button type="button" class="button button-small" data-compare="${id}">${esc(i18n.compareBtn || 'Compare')}</button></td>
		`;
		reviewBody.appendChild(tr);
	}

	function appendErrorRow(id, message) {
		const tr = document.createElement('tr');
		tr.innerHTML = `
			<th class="check-column"></th>
			<td>—</td>
			<td>Attachment #${Number(id)}</td>
			<td colspan="4"><span class="optify-diff-larger">${esc(message)}</span></td>
		`;
		reviewBody.appendChild(tr);
	}

	async function commitApproved() {
		if (isBusy) return;

		const approved = Array.from(reviewBody.querySelectorAll('.optify-approve-cb:checked')).map((cb) => Number(cb.value));

		isBusy = true;
		commitBtn.disabled = true;
		discardBtn.disabled = true;

		try {
			const res = await post('optify_commit_batch', { ids: approved });

			if (res.success) {
				const { saved, errors } = res.data;
				let msg = `Saved ${saved} optimized image(s). Staging files cleared.`;
				if (errors && errors.length) {
					msg += ' Errors: ' + errors.join('; ');
				}
				showNotice(msg, errors && errors.length ? 'warning' : 'success');
			} else {
				showNotice(res.data?.message || 'Commit failed.', 'error');
			}
		} catch (err) {
			showNotice(i18n.commitError || 'Network error while saving.', 'error');
		}

		resetToLibrary();
		loadMedia(currentPage);
	}

	async function discardAll() {
		if (isBusy) return;
		isBusy = true;
		try {
			await post('optify_discard_staging');
		} finally {
			showNotice(i18n.discardedMsg || 'Staged previews discarded. Original files untouched.', 'info');
			resetToLibrary();
		}
	}

	function resetToLibrary() {
		isBusy = false;
		closeCompareModal();
		selectedIds.clear();
		stagedItems.clear();
		reviewBody.innerHTML = '';
		reviewSec.hidden = true;
		resetProgress();
		librarySec.hidden = false;
		commitBtn.disabled = false;
		commitBtn.textContent = i18n.saveBtn || 'Save Optimized';
		discardBtn.disabled = false;
		updateSelectionUI();
	}

	modeSel.addEventListener('change', updateModeFields);

	mediaBody.addEventListener('change', (e) => {
		if (e.target.type !== 'checkbox') return;
		const id = Number(e.target.value);
		if (e.target.checked) {
			if (selectedIds.size < cfg.maxBatch) selectedIds.add(id);
		} else {
			selectedIds.delete(id);
		}
		updateSelectionUI();
	});

	pagination.addEventListener('click', (e) => {
		const btn = e.target.closest('button[data-page]');
		if (btn && !btn.disabled) loadMedia(Number(btn.dataset.page));
	});

	searchBtn.addEventListener('click', () => {
		currentSearch = searchIn.value.trim();
		loadMedia(1);
	});

	searchIn.addEventListener('keydown', (e) => {
		if (e.key === 'Enter') {
			e.preventDefault();
			currentSearch = searchIn.value.trim();
			loadMedia(1);
		}
	});

	clearBtn.addEventListener('click', () => {
		selectedIds.clear();
		resetProgress();
		hideNotice();
		updateSelectionUI();
	});

	reviewAll.addEventListener('change', () => {
		reviewBody.querySelectorAll('.optify-approve-cb').forEach((cb) => {
			cb.checked = reviewAll.checked;
		});
		updateReviewHeaderState();
	});

	reviewBody.addEventListener('change', (e) => {
		if (e.target.classList.contains('optify-approve-cb')) {
			updateReviewHeaderState();
		}
	});

	reviewBody.addEventListener('click', (e) => {
		const trigger = e.target.closest('[data-compare]');
		if (trigger) {
			openCompareModal(trigger.dataset.compare);
		}
	});

	if (modal) {
		modal.addEventListener('click', (e) => {
			if (e.target.dataset.close) closeCompareModal();
		});
	}

	if (modalClose) {
		modalClose.addEventListener('click', closeCompareModal);
	}

	document.addEventListener('keydown', (e) => {
		if (e.key === 'Escape') closeCompareModal();
	});

	previewBtn.addEventListener('click', runPreview);
	commitBtn.addEventListener('click', commitApproved);
	discardBtn.addEventListener('click', discardAll);

	updateModeFields();
	loadMedia(1);
})();
