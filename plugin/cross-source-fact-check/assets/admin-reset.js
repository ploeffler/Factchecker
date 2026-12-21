/* Factchecker reset: runs the batches one after the other and shows the progress. */
(function () {
	'use strict';
	var cfg = window.factcheckerReset;
	var box = document.querySelector('.fc-reset-job[data-status="running"]');
	if (!cfg || !box) { return; }
	var t = cfg.i18n;
	var status = box.querySelector('.fc-reset-status');
	var stopped = false;
	var nojs = box.querySelector('.fc-reset-nojs');
	if (nojs) { nojs.hidden = true; }

	function post(action) {
		var body = new URLSearchParams({ action: action, nonce: cfg.nonce });
		return fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) { return r.json(); });
	}
	function show(report) {
		Object.keys(report.groups).forEach(function (key) {
			var li = box.querySelector('[data-group="' + key + '"] .fc-reset-count');
			if (li) { li.textContent = report.groups[key].done; }
		});
	}
	function loop() {
		if (stopped) { return; }
		post('factchecker_reset_step').then(function (res) {
			if (!res.success) { status.textContent = t.failed; return; }
			show(res.data);
			if (res.data.status === 'running') { loop(); return; }
			status.textContent = res.data.status === 'done' ? t.done : t.cancelled;
			var cancel = box.querySelector('.fc-reset-cancel');
			if (cancel) { cancel.hidden = true; }
		}).catch(function () { status.textContent = t.failed; });
	}
	var cancelForm = box.querySelector('.fc-reset-cancel');
	if (cancelForm) {
		cancelForm.addEventListener('submit', function (e) {
			e.preventDefault();
			stopped = true;
			post('factchecker_reset_cancel').then(function (res) {
				if (res.success) { show(res.data); status.textContent = t.cancelled; cancelForm.hidden = true; }
			});
		});
	}
	loop();
})();
