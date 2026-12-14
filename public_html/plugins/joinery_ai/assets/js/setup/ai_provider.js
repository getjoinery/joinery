/*
 * The AI assistant step, one question a screen (plugins/joinery_ai/includes/setup_steps/ai_provider.php):
 * where the assistant runs, then that choice's own fields. The forms are the
 * ones the page already has and post what they always posted; a screen only
 * decides which part shows. The wizard's own bar carries the one main button:
 * Continue, then the showing form's own Save.
 * Loaded by views/setup.php for this step.
 *
 * @version 1.1 - the A computer of mine screen asks the server what is already listening (joinery_ai/detect_local),
 *                offers each found address, and shows Joinery Local AI when nothing answered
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

	// A computer of mine: what is already listening on this site's server. Asked
	// once a page; the address field stays, for a server somewhere else.
	var detectBox = flow.querySelector('[data-ai-detect]');
	var detectStatus = flow.querySelector('[data-ai-detect-status]');
	var detectList = flow.querySelector('[data-ai-detect-list]');
	var detectApps = flow.querySelector('[data-ai-detect-apps]');
	// A site that already has a model or a paired computer is not offered the app again.
	if (detectApps && detectApps.hasAttribute('data-not-needed')) { detectApps = null; }
	var address = flow.querySelector('[name="joinery_ai_local_base_url"]');
	var detectAsked = false;
	function sameAddress(a, b) { return a.trim().replace(/\/+$/, '') === b.trim().replace(/\/+$/, ''); }
	function drawFound(found) {
		detectList.textContent = '';
		found.forEach(function (server) {
			var row = document.createElement('p');
			var names = server.count
				? server.count + ' model' + (server.count === 1 ? '' : 's') + ' (' + server.models.join(', ')
					+ (server.count > server.models.length ? ', …' : '') + ')'
				: 'no models on it yet';
			row.appendChild(document.createTextNode(server.name + ' at ' + server.url + ': ' + names + ' '));
			if (address && !sameAddress(address.value, server.url)) {
				var use = document.createElement('button');
				use.type = 'button';
				use.className = 'btn btn-secondary btn-sm';
				use.textContent = 'Use this address';
				use.addEventListener('click', function () { address.value = server.url; drawFound(found); });
				row.appendChild(use);
			} else if (address) {
				row.appendChild(document.createTextNode('(the address below)'));
			}
			detectList.appendChild(row);
		});
	}
	function detect() {
		if (detectAsked || !detectBox || !detectStatus || !window.joineryApi) { return; }
		detectAsked = true;
		detectStatus.textContent = 'Looking for an AI server on this site’s server…';
		joineryApi.post('joinery_ai/detect_local', {}).then(function (data) {
			var found = data.found || [];
			if (found.length) {
				// An empty address takes the first one found; a typed one is left alone.
				if (address && address.value.trim() === '') { address.value = found[0].url; }
				detectStatus.textContent = 'Found ' + found.length + ' AI server' + (found.length === 1 ? '' : 's')
					+ ' on this site’s server. Running one somewhere else? Type its address below.';
				drawFound(found);
				// Typing another address brings each found one's button back.
				if (address) { address.addEventListener('input', function () { drawFound(found); }); }
			} else {
				detectStatus.textContent = 'No AI server answered on this site’s server (ports '
					+ (data.ports || []).join(', ') + '). If one runs somewhere else, type its address below.';
				if (detectApps) { detectApps.classList.remove('d-none'); }
			}
		}).catch(function (e) {
			detectStatus.textContent = 'Could not look for an AI server: ' + (e.message || 'no answer') + '.';
			if (detectApps) { detectApps.classList.remove('d-none'); }
		});
	}

	var screen = 1;
	function show(n) {
		screen = n;
		flow.classList.toggle('setup-flow-fields', n === 2);
		choices.classList.toggle('d-none', n !== 1);
		if (decline) { decline.classList.toggle('d-none', n !== 1); }
		if (testRow) { testRow.classList.toggle('d-none', n !== 2); }
		if (saveRow) { saveRow.classList.add('d-none'); }
		if (copy) { copy.classList.toggle('d-none', n !== 1); }
		if (heading) { heading.textContent = n === 1 ? 'AI Integration' : chosenLabel(); }
		var own = n === 2 ? ownButton() : null;
		if (own) { own.classList.add('d-none'); }
		main.textContent = own ? own.textContent.trim() : 'Continue';
		if (n === 2 && chosen() && chosen().value === 'local') { detect(); }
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
