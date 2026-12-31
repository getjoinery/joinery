/**
 * The GoWild Search form: To offers only the airports Frontier sells flights to
 * from the one in From, the return cannot be before the day to leave, and the
 * button says that a search is under way. The server checks the same things.
 *
 * @version 1.0.0
 */
(function () {
	'use strict';
	var form = document.getElementById('gowild_search');
	if (!form) { return; }
	var field = function (name) { return form.elements[name]; };
	var from = field('from'), to = field('to'), leave = field('leave'), back = field('return'), button = field('btn_search');
	var sold = JSON.parse(form.getAttribute('data-sold-to'));
	var every = Array.prototype.slice.call(to.options);
	var label = button.textContent;

	function fitDestinations() {
		var codes = (sold[from.value] || '').split(' ');
		var chosen = to.value;
		to.replaceChildren.apply(to, every.filter(function (option) { return option.value === '' || codes.indexOf(option.value) !== -1; }));
		to.value = codes.indexOf(chosen) !== -1 ? chosen : '';
	}
	function fitReturn() {
		if (!leave.value) { return; }
		back.min = leave.value;
		if (back.value && back.value < leave.value) { back.value = leave.value; }
	}
	from.addEventListener('change', fitDestinations);
	leave.addEventListener('change', fitReturn);
	fitDestinations();

	form.addEventListener('submit', function (event) {
		// After the checks of the form itself, which may have stopped it.
		setTimeout(function () { if (!event.defaultPrevented) { button.textContent = 'Searching\u2026'; button.disabled = true; } }, 0);
	});
	window.addEventListener('pageshow', function () { button.textContent = label; button.disabled = false; });
})();
