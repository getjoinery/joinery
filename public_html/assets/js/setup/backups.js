/*
 * The backups step's storage question, one screen at a time
 * (includes/setup_steps/backups.php): where backups go, as rows, then a storage
 * account's own fields. The forms are the ones the page already has and post
 * what they always posted; a screen only decides which part shows. The
 * wizard's own bar carries the one main button. With Joinery's storage chosen
 * that button is its form's own, so there is no second screen.
 * Loaded by views/setup.php for this step.
 *
 * @version 1.0
 */
(function () {
	var flow = document.querySelector('[data-backup-flow]');
	var card = flow ? flow.closest('.setup-card') : null;
	var nav = card ? card.querySelector('.setup-nav') : null;
	var rows = flow ? flow.querySelector('[data-bk-rows]') : null;
	var own = flow ? flow.querySelector('[data-bk-own]') : null;
	if (!flow || !card || !nav || !rows || !own) { return; }

	var heading = card.querySelector('h1');
	var copy = card.querySelector('.setup-copy');
	var stepTitle = heading ? heading.textContent : '';
	var joinery = flow.querySelector('[data-bk-joinery]');
	var joineryButton = joinery ? joinery.querySelector('button[type="submit"]') : null;
	var saveButton = document.getElementById('btn_save_target');
	var saveRow = flow.querySelector('[data-bk-save]');
	var choices = Array.prototype.slice.call(rows.querySelectorAll('.setup-choice'));
	var KEY = 'setup_backup_flow_screen';

	function chosen() {
		var row = choices.filter(function (b) { return b.getAttribute('aria-checked') === 'true'; })[0];
		return row ? row.value : 'own';
	}

	var back = nav.querySelector('a.setup-skip');
	var main = document.createElement('button');
	main.type = 'button';
	main.className = 'btn btn-primary setup-flow-main';
	nav.appendChild(main);
	nav.classList.add('setup-nav-flow');
	// A finished step's own Continue is a quiet link here: the bar has one main button.
	var onward = nav.querySelector('a.btn-primary');
	if (onward) { onward.className = 'setup-skip'; }

	// With one way to store them there is no question to ask: the fields are the step.
	var single = choices.length < 2;
	var screen = 1;
	function show(n) {
		screen = single ? 2 : n;
		rows.classList.toggle('d-none', screen !== 1);
		own.classList.toggle('d-none', screen !== 2);
		if (joinery) { joinery.classList.add('d-none'); }
		if (saveRow) { saveRow.classList.add('d-none'); }
		if (saveButton) { saveButton.classList.add('d-none'); }
		if (copy) { copy.classList.toggle('d-none', screen !== 1 && !single); }
		if (heading) { heading.textContent = screen === 1 ? 'Where should backups go?' : 'Your storage account'; }
		main.textContent = screen === 2 ? saveButton.textContent.trim()
			: (chosen() === 'joinery' && joineryButton ? joineryButton.textContent.trim() : 'Continue');
	}
	choices.forEach(function (b) {
		b.addEventListener('click', function () {
			choices.forEach(function (other) { other.setAttribute('aria-checked', other === b ? 'true' : 'false'); });
			show(1);
		});
	});
	main.addEventListener('click', function () {
		if (screen === 1) {
			if (chosen() === 'joinery' && joineryButton) { joineryButton.click(); return; }
			show(2);
			return;
		}
		try { sessionStorage.setItem(KEY, '2'); } catch (e) {}
		saveButton.click();
	});
	if (back) {
		back.addEventListener('click', function (e) {
			if (screen > 1 && !single) { e.preventDefault(); show(1); }
		});
	}

	// A save that comes back (a refused key) reopens on the fields it was posted from.
	var start = parseInt(flow.getAttribute('data-start'), 10) || 1;
	try {
		if (sessionStorage.getItem(KEY) === '2') { start = 2; }
		sessionStorage.removeItem(KEY);
	} catch (e) {}
	if (start === 2) {
		choices.forEach(function (b) { b.setAttribute('aria-checked', b.value === 'own' ? 'true' : 'false'); });
	}
	show(start);
	window.addEventListener('pagehide', function () { if (heading) { heading.textContent = stepTitle; } });
})();
