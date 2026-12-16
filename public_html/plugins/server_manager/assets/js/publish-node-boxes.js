/*
 * The node boxes of a publish form (StagedRolloutRunner::node_boxes): Select
 * all ticks and unticks every node's box, and follows them when they are
 * ticked by hand.
 *
 * @version 1.0
 */
(function () {
	document.querySelectorAll('[data-node-boxes]').forEach(function (wrap) {
		if (wrap.dataset.nodeBoxesReady) return;
		wrap.dataset.nodeBoxesReady = '1';
		var all = wrap.querySelector('input[type="checkbox"][name="deploy_select_all"]');
		var nodes = Array.prototype.slice.call(wrap.querySelectorAll('input[type="checkbox"][name^="deploy_node_"]'));
		if (!all || !nodes.length) return;
		all.addEventListener('change', function () {
			nodes.forEach(function (box) { box.checked = all.checked; });
		});
		nodes.forEach(function (box) {
			box.addEventListener('change', function () {
				all.checked = nodes.every(function (b) { return b.checked; });
			});
		});
	});
})();
