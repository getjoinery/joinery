/*
 * The AI assistant step, one question a screen (plugins/joinery_ai/includes/setup_steps/ai_provider.php):
 * where the assistant runs, then that choice's own fields. The forms are the
 * ones the page already has and post what they always posted; a screen only
 * decides which part shows. The wizard's own bar carries the one main button:
 * Continue, then the showing form's own Save.
 * Loaded by views/setup.php for this step.
 *
 * @version 1.0
 */
(function () {
	var flow = document.querySelector('[data-ai-flow]');
	var card = flow ? flow.closest('.setup-card') : null;
	var nav = card ? card.querySelector('.setup-nav') : null;
	var choices = document.getElementById('ai_choice_container');
	if (!flow || !card || !nav || !choices) { return; }

	var heading = card.querySelector('h1');
	var copy = card.querySelector('.setup-copy');
	var stepTitle = heading ? heading.textContent : '';
	var radios = Array.prototype.slice.call(choices.querySelectorAll('input[type="radio"]'));
	var panels = ['hosted', 'local', 'mac', 'cloud'].map(function (key) { return document.getElementById('setup-ai-' + key); });
	var saveRow = flow.querySelector('[data-ai-flow-save]');
	var testRow = flow.querySelector('[data-ai-flow-test]');
	var decline = flow.querySelector('[data-ai-flow-decline]');
	var KEY = 'setup_ai_flow_screen';

	function chosen() { return radios.filter(function (r) { return r.checked; })[0] || null; }
	// A row's name is its label without the line of explanation under it.
	function chosenLabel() {
		var radio = chosen();
		var label = radio ? choices.querySelector('label[for="' + radio.id + '"]') : null;
		if (!label) { return stepTitle; }
		var text = '';
		label.childNodes.forEach(function (node) { if (node.nodeType === 3) { text += node.textContent; } });
		return text.trim() || stepTitle;
	}
	// The showing choice's own Save: the free credit has its own form.
	function ownButton() {
		var radio = chosen();
		var hosted = document.getElementById('btn_ai_privacy_save');
		return (radio && radio.value === 'hosted' && hosted) ? hosted : document.getElementById('btn_ai_save');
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

	var screen = 1;
	function show(n) {
		screen = n;
		flow.classList.toggle('setup-flow-fields', n === 2);
		choices.classList.toggle('d-none', n !== 1);
		if (decline) { decline.classList.toggle('d-none', n !== 1); }
		if (testRow) { testRow.classList.toggle('d-none', n !== 2); }
		if (saveRow) { saveRow.classList.add('d-none'); }
		if (copy) { copy.classList.toggle('d-none', n !== 1); }
		if (heading) { heading.textContent = n === 1 ? 'Where should the assistant run?' : chosenLabel(); }
		var own = n === 2 ? ownButton() : null;
		if (own) { own.classList.add('d-none'); }
		main.textContent = own ? own.textContent.trim() : 'Continue';
	}
	main.addEventListener('click', function () {
		if (screen === 1) {
			if (chosen()) { show(2); }
			return;
		}
		try { sessionStorage.setItem(KEY, '2'); } catch (e) {}
		ownButton().click();
	});
	if (back) {
		back.addEventListener('click', function (e) {
			if (screen > 1) { e.preventDefault(); show(1); }
		});
	}
	flow.addEventListener('submit', function (e) {
		if (e.target !== decline) { try { sessionStorage.setItem(KEY, '2'); } catch (err) {} }
	});

	// A save comes back to the screen it was posted from.
	var start = parseInt(flow.getAttribute('data-start'), 10) || 1;
	try {
		if (sessionStorage.getItem(KEY) === '2') { start = 2; }
		sessionStorage.removeItem(KEY);
	} catch (e) {}
	if (start === 2 && !chosen()) { start = 1; }
	show(start);
	window.addEventListener('pagehide', function () { if (heading) { heading.textContent = stepTitle; } });
})();
