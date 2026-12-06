<?php
require_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));

/**
 * PageProbeSweep — remove what a page check left behind.
 *
 * A page check (utils/page_probe.php: the agent's page_probe word, and the AI
 * chat's look at a page) makes a throwaway viewer for one render and deletes
 * it before it returns. A check stopped part-way (a cancelled chat turn, a
 * killed process) leaves the viewer and its grant; the next check sweeps
 * them, and this hourly pass sweeps them when no check comes.
 *
 * @version 1.0.0
 */
class PageProbeSweep implements ScheduledTaskInterface {
	public function run(array $config) {
		try {
			$n = PageProbe::sweep();
			return array('status' => 'success', 'message' => $n ? "Removed $n left-over page check" . ($n === 1 ? '' : 's') . '.' : 'Nothing left over.');
		} catch (Throwable $e) {
			return array('status' => 'error', 'message' => $e->getMessage());
		}
	}
}
