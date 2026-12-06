/*
 * /admin/server_manager/handover: the buttons call the handover_operator
 * action. Check every node draws the table of what can go; Hand over sends the
 * ticked ones; the rest reload the page with what they did.
 *
 * @version 1.0
 */
(function () {
	var notice = document.getElementById('handoverNotice');
	var codeInput = document.getElementById('handover_code');
	var form = codeInput ? codeInput.form : null;

	function say(text, ok) {
		notice.hidden = false;
		notice.className = 'alert ' + (ok ? 'alert-success' : 'alert-danger');
		notice.textContent = text;
		window.scrollTo(0, 0);
	}
	function fail(err) { say((err && err.message) ? err.message : 'That did not work.', false); }
	function confirmThen(button, go) {
		if (button.dataset.confirm && window.JoineryModal) { JoineryModal.confirm(button.dataset.confirm, go); return; }
		if (button.dataset.confirm && !window.confirm(button.dataset.confirm)) { return; }
		go();
	}
	function cell(tr, text, cls) {
		var td = document.createElement('td');
		if (cls) { td.className = cls; }
		td.textContent = text;
		tr.appendChild(td);
		return td;
	}

	if (form) {
		form.addEventListener('submit', function (e) { e.preventDefault(); });
	}

	document.querySelectorAll('[data-handover-do]').forEach(function (button) {
		button.addEventListener('click', function () {
			confirmThen(button, function () {
				var params = { 'do': button.dataset.handoverDo };
				if (button.dataset.key) { params.key_id = parseInt(button.dataset.key, 10); }
				if (button.dataset.row) { params.row_id = parseInt(button.dataset.row, 10); }
				button.disabled = true;
				joineryApi.post('server_manager/handover_operator', params).then(function (data) {
					if (params['do'] === 'issue_code' && data && data.code) {
						document.getElementById('handoverCodeText').textContent = data.code;
						document.getElementById('handoverCode').hidden = false;
						say(data.message || 'Made.', true);
						button.disabled = false;
						return;
					}
					window.location.reload();
				}).catch(function (err) { button.disabled = false; fail(err); });
			});
		});
	});

	var copy = document.getElementById('handoverCopy');
	if (copy) {
		copy.addEventListener('click', function () {
			var text = document.getElementById('handoverCodeText').textContent;
			if (navigator.clipboard) {
				navigator.clipboard.writeText(text).then(function () { copy.textContent = 'Copied'; });
			}
		});
	}

	var check = document.getElementById('handoverCheck');
	if (check) {
		check.addEventListener('click', function () {
			check.disabled = true;
			joineryApi.post('server_manager/handover_operator', { 'do': 'check', code: codeInput.value }).then(function (data) {
				check.disabled = false;
				var body = document.getElementById('handoverRows');
				body.textContent = '';
				(data.nodes || []).forEach(function (n) {
					var tr = document.createElement('tr');
					var tick = document.createElement('td');
					if (!n.refusals.length && !n.under_way) {
						var box = document.createElement('input');
						box.type = 'checkbox';
						box.checked = true;
						box.value = n.node_id;
						box.className = 'handover-pick';
						box.setAttribute('aria-label', 'Hand over ' + n.name);
						tick.appendChild(box);
					}
					tr.appendChild(tick);
					cell(tr, n.name + (n.slug !== n.name ? ' (' + n.slug + ')' : ''));
					cell(tr, n.kind);
					cell(tr, n.under_way ? 'Under way: ' + n.under_way : (n.plan || ''));
					var why = cell(tr, '');
					n.refusals.forEach(function (r) { var d = document.createElement('div'); d.className = 'text-danger'; d.textContent = r; why.appendChild(d); });
					n.warnings.forEach(function (w) { var d = document.createElement('div'); d.className = 'text-warning'; d.textContent = w; why.appendChild(d); });
					if (!n.refusals.length && !n.warnings.length && !n.under_way) { why.textContent = 'Ready'; }
					body.appendChild(tr);
				});
				document.getElementById('handoverChecked').hidden = false;
				notice.hidden = true;
			}).catch(function (err) { check.disabled = false; fail(err); });
		});
	}

	var start = document.getElementById('handoverStart');
	if (start) {
		start.addEventListener('click', function () {
			var ids = Array.prototype.map.call(document.querySelectorAll('.handover-pick:checked'), function (b) { return parseInt(b.value, 10); });
			if (!ids.length) { say('Tick at least one machine.', false); return; }
			confirmThen(start, function () {
				start.disabled = true;
				joineryApi.post('server_manager/handover_operator', { 'do': 'start', code: codeInput.value, node_ids: ids }).then(function (data) {
					say(data.message || 'Started.', true);
					window.setTimeout(function () { window.location.reload(); }, 1500);
				}).catch(function (err) { start.disabled = false; fail(err); });
			});
		});
	}
})();
