/*
 * The mail sending step: the record tabs, the provider fields, the Mailgun EU switch and the DNS publish form (includes/setup_steps/mail_send.php).
 * Loaded by views/setup.php for this step.
 *
 * @version 1.2 - back from linking the account, the answers are put back and Save is pressed for the owner
 * @version 1.1 - the form face is three screens over the one form: service rows, the address, the service's fields
 * @version 1.0
 */
// The two ways of adding records are tabs; automatic is the assumed path.
(function () {
	var tabs = document.querySelectorAll('[data-ms-tab]');
	if (!tabs.length) { return; }
	tabs.forEach(function (btn) {
		btn.addEventListener('click', function () {
			tabs.forEach(function (b) { b.setAttribute('aria-selected', b === btn ? 'true' : 'false'); });
			['auto', 'manual'].forEach(function (key) {
				var panel = document.getElementById('setup-ms-tab-' + key);
				if (panel) { panel.classList.toggle('active', btn.getAttribute('data-ms-tab') === key); }
			});
		});
	});
})();

// Only the chosen provider's credential fields are on screen.
(function () {
	var select = document.getElementById('email_service');
	if (!select) { return; }
	function toggle() {
		document.querySelectorAll('.setup-provider-fields').forEach(function (div) {
			div.classList.toggle('d-none', div.getAttribute('data-email-provider') !== select.value);
		});
	}
	select.addEventListener('change', toggle);
	toggle();
})();

// The EU checkbox drives the endpoint value too, not just its visibility:
// ticking fills the standard EU address into an empty field, unticking clears
// it so the save stores nothing. A hidden field still submits, so clearing on
// untick is what makes the checkbox honest.
(function () {
	var box = document.getElementById('mailgun_eu_region');
	var field = document.getElementById('mailgun_eu_api_link');
	if (!box || !field) { return; }
	box.addEventListener('change', function () {
		if (box.checked) {
			if (!field.value) { field.value = 'https://api.eu.mailgun.net'; }
		} else {
			field.value = '';
		}
	});
})();

// The DNS-stage publish form. Ungated host: its credential fields, nothing
// else. Gated host: the amber restriction notice and the three-way radio
// lead, and the choice drives the page — "api" drops the amber and reveals
// the credential form, "manual" grays this tab and lands on the manual one,
// "move" opens the guided Linode transfer below the form.
(function () {
	var provider = document.getElementById('dns_provider');
	if (!provider) { return; }
	var autoTab = document.querySelector('[data-ms-tab="auto"]');
	var manualTab = document.querySelector('[data-ms-tab="manual"]');
	var submitRow = document.getElementById('setup-ms-submit');
	var moveBlock = document.getElementById('setup-ms-move');
	function sync() {
		var key = provider.value;
		var gate = document.querySelector('.setup-ms-gate[data-dns-driver="' + key + '"]');
		var checked = gate ? gate.querySelector('input[type="radio"]:checked') : null;
		var choice = checked ? checked.value : '';
		var mismatch = document.querySelector('.setup-ms-mismatch[data-dns-driver="' + key + '"]');
		// A Linode pick when the domain lives elsewhere means "move me there":
		// the mismatch notice plus the move form replace the publish form.
		var moveInstead = !!(mismatch && mismatch.getAttribute('data-move-instead') === '1');
		document.querySelectorAll('.setup-ms-gate').forEach(function (div) {
			div.classList.toggle('d-none', div.getAttribute('data-dns-driver') !== key);
		});
		document.querySelectorAll('.setup-ms-mismatch').forEach(function (div) {
			div.classList.toggle('d-none', div.getAttribute('data-dns-driver') !== key);
		});
		if (gate) {
			var amber = gate.querySelector('.setup-ms-gate-amber');
			if (amber) { amber.classList.toggle('d-none', choice === 'api'); }
		}
		document.querySelectorAll('.setup-ms-cred').forEach(function (div) {
			var mine = div.getAttribute('data-dns-driver') === key;
			div.classList.toggle('d-none', !mine || (!!gate && choice !== 'api') || moveInstead);
		});
		if (submitRow) { submitRow.classList.toggle('d-none', (!!gate && choice !== 'api') || moveInstead); }
		if (moveBlock) { moveBlock.classList.toggle('d-none', !moveInstead && (!gate || choice !== 'move')); }
		if (autoTab) { autoTab.style.opacity = (gate && choice === 'manual') ? '0.5' : ''; }
		if (gate && choice === 'manual' && manualTab && manualTab.getAttribute('aria-selected') !== 'true') {
			manualTab.click();
		}
	}
	provider.addEventListener('change', sync);
	document.querySelectorAll('.setup-ms-gate input[type="radio"]').forEach(function (radio) {
		radio.addEventListener('change', sync);
	});
	sync();
})();

// The form face, one question a screen: which service (the select drawn as
// rows), which address, then the chosen service's fields. The form is the one
// the page already has and posts what it always posted; a screen only decides
// which part of it shows. The wizard's own bar carries the one main button:
// Continue on the first two screens, then the form's own button.
(function () {
	var flow = document.querySelector('[data-mail-flow]');
	var select = document.getElementById('email_service');
	var address = document.getElementById('wizard_from_address');
	var card = flow ? flow.closest('.setup-card') : null;
	var nav = card ? card.querySelector('.setup-nav') : null;
	var form = document.getElementById('setup-mail-send');
	if (!flow || !select || !address || !card || !nav || !form) { return; }

	var heading = card.querySelector('h1');
	var copy = card.querySelector('.setup-copy');
	var stepTitle = heading ? heading.textContent : '';
	var top = JSON.parse(flow.getAttribute('data-top') || '[]');
	var notes = JSON.parse(flow.getAttribute('data-notes') || '{}');
	var selectBox = document.getElementById('email_service_container') || select;
	var addressBox = document.getElementById('wizard_from_address_container') || address;
	var saveRow = flow.querySelector('[data-mail-flow-save]');
	var saveButton = document.getElementById('btn_mail_send_save');
	var KEY = 'setup_mail_flow_screen';
	var ANSWERS = 'setup_mail_flow_answers';

	function el(tag, cls, text) {
		var n = document.createElement(tag);
		if (cls) { n.className = cls; }
		if (text != null) { n.textContent = text; }
		return n;
	}
	// "SMTP2GO (recommended)" is a name and a badge.
	function split(text) {
		var m = /^(.*?)\s*\(([^)]*)\)\s*$/.exec(text.trim());
		return m ? { label: m[1], badge: m[2] } : { label: text.trim(), badge: '' };
	}
	function chosenLabel() {
		var opt = select.options[select.selectedIndex];
		return opt && opt.value ? split(opt.textContent).label : 'your email service';
	}

	// Screen 1: the select as rows. The named few first, the rest behind one row.
	var rows = el('div', 'setup-choices');
	rows.setAttribute('role', 'radiogroup');
	rows.setAttribute('aria-label', 'Email service');
	var more = el('div', 'setup-choices setup-choices-more d-none');
	var moreToggle = el('button', 'setup-choice setup-choice-more');
	moreToggle.type = 'button';
	moreToggle.setAttribute('aria-expanded', 'false');
	moreToggle.appendChild(el('span', 'setup-choice-label', 'Another service'));
	var buttons = [];
	function paint() {
		buttons.forEach(function (b) { b.setAttribute('aria-checked', b.value === select.value ? 'true' : 'false'); });
	}
	function row(opt) {
		var parts = split(opt.textContent);
		var b = el('button', 'setup-choice');
		b.type = 'button';
		b.value = opt.value;
		b.setAttribute('role', 'radio');
		var label = el('span', 'setup-choice-label', parts.label);
		if (parts.badge) { label.appendChild(document.createTextNode(' ')); label.appendChild(el('span', 'setup-choice-badge', parts.badge)); }
		b.appendChild(label);
		if (notes[opt.value]) { b.appendChild(el('span', 'setup-choice-note', notes[opt.value])); }
		b.addEventListener('click', function () {
			select.value = opt.value;
			select.dispatchEvent(new Event('change', { bubbles: true }));
			paint();
		});
		buttons.push(b);
		return b;
	}
	var byValue = {};
	var byAll = {};
	Array.prototype.forEach.call(select.options, function (opt) { if (opt.value) { byValue[opt.value] = opt; byAll[opt.value] = true; } });
	top.forEach(function (value) { if (byValue[value]) { rows.appendChild(row(byValue[value])); delete byValue[value]; } });
	Object.keys(byValue).forEach(function (value) { more.appendChild(row(byValue[value])); });
	if (more.children.length) {
		rows.appendChild(moreToggle);
		moreToggle.addEventListener('click', function () {
			var open = moreToggle.getAttribute('aria-expanded') !== 'true';
			moreToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
			more.classList.toggle('d-none', !open);
		});
		// A choice already made among the rest shows open.
		if (more.querySelector('[value="' + select.value + '"]')) { moreToggle.click(); }
	}
	form.insertBefore(more, form.firstChild);
	form.insertBefore(rows, more);
	paint();

	// The address screen's own complaint, under the field.
	var complaint = el('p', 'setup-flow-error d-none', 'Enter a full email address, like name@example.com.');
	complaint.setAttribute('role', 'alert');
	addressBox.appendChild(complaint);

	// The bar: Back steps through the screens before it leaves the step, and
	// the main button is the only primary one.
	var back = nav.querySelector('a.setup-skip');
	var main = el('button', 'btn btn-primary setup-flow-main');
	main.type = 'button';
	nav.appendChild(main);
	nav.classList.add('setup-nav-flow');
	// A finished step's own Continue is a quiet link here: the bar has one main button.
	var onward = nav.querySelector('a.btn-primary');
	if (onward) { onward.className = 'setup-skip'; }

	var screen = 1;
	// The button the third screen presses: the linked-account form's own when
	// it is the one showing, else the form's Save.
	function ownButton() {
		var block = flow.querySelector(':scope > .setup-provider-fields[data-email-provider="' + select.value + '"]');
		var link = block ? block.querySelector('input[name="action"][value="services_connect"]') : null;
		return link ? link.form.querySelector('button[type="submit"]') : saveButton;
	}
	function show(n) {
		screen = n;
		selectBox.classList.add('d-none');
		rows.classList.toggle('d-none', n !== 1);
		more.classList.toggle('d-none', n !== 1 || moreToggle.getAttribute('aria-expanded') !== 'true');
		addressBox.classList.toggle('d-none', n !== 2);
		flow.classList.toggle('setup-flow-fields', n === 3);
		if (saveRow) { saveRow.classList.add('d-none'); }
		if (copy) { copy.classList.toggle('d-none', n !== 1); }
		if (heading) {
			heading.textContent = n === 1 ? 'Which service sends your mail?'
				: n === 2 ? 'What should your email address be?' : 'Connect ' + chosenLabel();
		}
		var own = n === 3 ? ownButton() : null;
		if (own && own !== saveButton) { own.classList.add('d-none'); }
		main.textContent = own ? own.textContent.trim() : 'Continue';
		if (n === 2) { address.focus(); }
		if (n === 3) {
			var first = flow.querySelector('#setup-mail-send .setup-provider-fields:not(.d-none) input:not([type="hidden"]):not([type="checkbox"])');
			if (first) { first.focus(); }
		}
	}
	function forward() {
		if (screen === 1) {
			if (!select.value) { return; }
			show(2);
		} else if (screen === 2) {
			var ok = /^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(address.value.trim());
			complaint.classList.toggle('d-none', ok);
			if (!ok) { address.focus(); return; }
			show(3);
		} else {
			// Linking the account leaves the page: the answers given so far
			// wait here for the return.
			try {
				sessionStorage.setItem(KEY, '3');
				sessionStorage.setItem(ANSWERS, JSON.stringify({ service: select.value, address: address.value }));
			} catch (e) {}
			ownButton().click();
		}
	}
	main.addEventListener('click', forward);
	if (back) {
		back.addEventListener('click', function (e) {
			if (screen > 1) { e.preventDefault(); show(screen - 1); }
		});
	}
	// Enter in a field moves on; it posts only from the last screen.
	form.addEventListener('keydown', function (e) {
		if (e.key === 'Enter' && e.target.tagName === 'INPUT' && screen < 3) { e.preventDefault(); forward(); }
	});
	form.addEventListener('submit', function () { try { sessionStorage.setItem(KEY, '3'); } catch (e) {} });

	// A save that comes back to this face (a refused key, a return from
	// linking the account) reopens on the screen it was posted from.
	var start = parseInt(flow.getAttribute('data-start'), 10) || 1;
	try {
		if (sessionStorage.getItem(KEY) === '3') { start = 3; }
		sessionStorage.removeItem(KEY);
	} catch (e) {}
	// Back from linking the account: the answers given before leaving are
	// put back, and the save the owner was on the way to is pressed for them.
	var kept = null;
	try {
		kept = JSON.parse(sessionStorage.getItem(ANSWERS) || 'null');
		sessionStorage.removeItem(ANSWERS);
	} catch (e) {}
	var linked = flow.getAttribute('data-linked') === '1' && kept && byAll[kept.service];
	if (linked) {
		select.value = kept.service;
		select.dispatchEvent(new Event('change', { bubbles: true }));
		if (kept.address) { address.value = kept.address; }
		paint();
		start = 3;
	}
	if (start === 3 && !select.value) { start = 1; }
	show(start);
	if (linked && ownButton() === saveButton) {
		main.disabled = true;
		main.textContent = 'Setting up email...';
		try { sessionStorage.setItem(KEY, '3'); } catch (e) {}
		saveButton.click();
	}
	// Leaving the step restores the step's own title for a restored page.
	window.addEventListener('pagehide', function () { if (heading) { heading.textContent = stepTitle; } });
})();
