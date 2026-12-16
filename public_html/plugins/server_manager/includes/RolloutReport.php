<?php
/**
 * RolloutReport: where this management node's own rollout of a release
 * stands, as the node that manages it is told (specs/release_from_one_page.md
 * WP4).
 *
 * A management node that is itself managed is asked, in its manager's
 * rollout, to republish the release it was handed and roll it out to its own
 * nodes (request()), and then how that went (answer()). What it says back is
 * a status from a fixed list, four counts, and for a rollout that did not
 * finish a reason from a fixed list. No node name and no free text: this
 * node's nodes are its own business, and on a node that hosts customers they
 * are customers' sites.
 *
 * @version 1.0
 */
class RolloutReport {

	const STATUSES = array('none', 'pending', 'running', 'completed', 'halted');
	const REASONS  = array('', 'node_failed', 'stopped', 'refused', 'other');

	/**
	 * The answer for $version, from the rollout asked for with its publish
	 * and the rollout that ask started. Pure.
	 *
	 * @param array|null $request StagedRolloutRunner::deploy_request()
	 * @param array|null $rollout array('status' => srl_status, 'steps' => steps) of the rollout the request started
	 */
	public static function answer(string $version, ?array $request, ?array $rollout): array {
		$out = array('status' => 'none', 'passed' => 0, 'failed' => 0, 'skipped' => 0, 'left_out' => 0, 'reason' => '');
		if ($request === null || (string)($request['version'] ?? '') !== $version) {
			return $out;
		}
		$outcome = (string)($request['outcome'] ?? '');
		if ($outcome === '') {
			$out['status'] = 'pending';
			return $out;
		}
		// Nothing to roll out to: a management node with no node of its own.
		if ($outcome === 'empty') {
			$out['status'] = 'completed';
			return $out;
		}
		if ($outcome !== 'started' || $rollout === null) {
			$out['left_out'] = max(0, (int)($request['left_out'] ?? 0));
			$out['status'] = 'halted';
			$out['reason'] = $outcome === 'refused' ? 'refused' : 'other';
			return $out;
		}
		$out['left_out'] = max(0, (int)($request['left_out'] ?? 0));
		foreach ((array)($rollout['steps'] ?? array()) as $step) {
			$verdict = (string)($step['verdict'] ?? '');
			if (isset($out[$verdict]) && in_array($verdict, array('passed', 'failed', 'skipped'), true)) {
				$out[$verdict]++;
			}
		}
		switch ((string)($rollout['status'] ?? '')) {
			case StagedRollout::STATUS_RUNNING:
				$out['status'] = 'running';
				break;
			case StagedRollout::STATUS_COMPLETED:
				$out['status'] = 'completed';
				break;
			case StagedRollout::STATUS_STOPPED:
				$out['status'] = 'halted';
				$out['reason'] = 'stopped';
				break;
			default:
				$out['status'] = 'halted';
				$out['reason'] = $out['failed'] > 0 ? 'node_failed' : 'other';
		}
		return $out;
	}

	/**
	 * A node's rollout_status answer as its manager keeps it: every value
	 * held to its list or to a whole number, whatever the node sent. Pure.
	 *
	 * @return array read (bool), then answer()'s keys
	 */
	public static function from_output(string $text): array {
		$out = array('read' => false, 'status' => 'none', 'passed' => 0, 'failed' => 0, 'skipped' => 0, 'left_out' => 0, 'reason' => '');
		foreach (array_reverse(preg_split('/\r?\n/', $text)) as $line) {
			$d = json_decode(trim($line), true);
			if (!is_array($d) || !isset($d['status'], $d['passed'], $d['failed']) || !in_array($d['status'], self::STATUSES, true)) {
				continue;
			}
			$out['read'] = true;
			$out['status'] = $d['status'];
			foreach (array('passed', 'failed', 'skipped', 'left_out') as $k) {
				$out[$k] = (is_int($d[$k] ?? null) && $d[$k] >= 0) ? min($d[$k], 100000) : 0;
			}
			$out['reason'] = in_array($d['reason'] ?? '', self::REASONS, true) ? (string)$d['reason'] : 'other';
			break;
		}
		return $out;
	}

	/**
	 * A node's request_publish answer as its manager keeps it: whether it
	 * took the ask and the release it runs. Pure.
	 *
	 * @return array{read:bool, ok:bool, version:string, published:string, reason:string}
	 */
	public static function request_from_output(string $text): array {
		$out = array('read' => false, 'ok' => false, 'version' => '', 'published' => '', 'reason' => '');
		foreach (array_reverse(preg_split('/\r?\n/', $text)) as $line) {
			$d = json_decode(trim($line), true);
			if (!is_array($d) || !array_key_exists('ok', $d)) {
				continue;
			}
			$out['read'] = true;
			$out['ok'] = $d['ok'] === true;
			$v = (string)($d['version'] ?? '');
			$out['version'] = preg_match('/^\d+\.\d+\.\d+$/', $v) ? $v : '';
			$out['published'] = in_array($d['published'] ?? '', array('requested', 'already'), true) ? (string)$d['published'] : '';
			$out['reason'] = $out['ok'] ? '' : (in_array($d['reason'] ?? '', self::REFUSALS, true) ? (string)$d['reason'] : 'other');
			break;
		}
		return $out;
	}

	/**
	 * What a manager's step does with a node's answer: 'pass', 'wait' or
	 * 'fail', with the sentence shown for it. $waited is the seconds since
	 * the node last said its rollout was asked for or under way (or since it
	 * took the ask): an answer that cannot be read, and 'none', fail only
	 * after that long. 'pending' is waited for: the node ends its own ask.
	 * Pure.
	 *
	 * @return array{0:string, 1:string}
	 */
	public static function step_verdict(array $answer, int $waited, int $silent_limit): array {
		$counts = $answer['passed'] . ' upgraded, ' . $answer['skipped'] . ' skipped, ' . $answer['left_out'] . ' left out';
		if (empty($answer['read'])) {
			return $waited > $silent_limit
				? array('fail', 'it has not said where its own rollout stands for ' . (int)($silent_limit / 60) . ' minutes')
				: array('wait', 'republishing; waiting to hear where its own rollout stands');
		}
		switch ($answer['status']) {
			case 'completed':
				return array('pass', 'republished there and rolled out to its own nodes: ' . $counts);
			case 'running':
				return array('wait', 'rolling out to its own nodes: ' . $counts . ' so far');
			case 'halted':
				$why = array('node_failed' => 'an upgrade failed on one of its nodes', 'stopped' => 'it was stopped there',
					'refused' => 'it could not be started there', 'other' => 'it did not finish', '' => 'it did not finish');
				return array('fail', 'its own rollout halted: ' . $why[$answer['reason']] . ' (' . $counts . ', ' . $answer['failed'] . ' failed)');
			case 'pending':
				return array('wait', 'republishing; its own rollout starts once the release is published there');
			default:   // none
				return $waited > $silent_limit
					? array('fail', 'it has had no rollout of this release for ' . (int)($silent_limit / 60) . ' minutes')
					: array('wait', 'republishing; its own rollout has not started yet');
		}
	}

	/**
	 * Whether an ask already recorded is the one being made again: the same
	 * release, and not yet over (waiting to start, or its rollout running).
	 * One that finished, halted or was refused is over, and asking again is a
	 * new ask: a second rollout of a release must not read the first one's
	 * answer, and a retry after a halt must be able to run. One made for the
	 * first stage alone does not stand for an ask for all. Pure.
	 */
	public static function ask_stands(?array $existing, string $version, string $status, string $deploy = 'all'): bool {
		return $existing !== null && (string)($existing['version'] ?? '') === $version
			&& in_array($status, array('pending', 'running'), true)
			// An ask for the first stage alone does not answer for all of them.
			&& ((string)($existing['stages'] ?? '') === StagedRolloutRunner::STAGES_ALL || (string)($existing['stages'] ?? '') === $deploy);
	}

	/** The id of a publish_upgrade root request waiting to be carried out, or null. */
	public static function open_publish_request(): ?string {
		foreach (RootRequest::pending() as $p) {
			if (($p['kind'] ?? '') === 'publish_upgrade') {
				return (string)$p['id'];
			}
		}
		return null;
	}

	/** Why request() refused, as the word its manager is told: the exception's code. */
	const REFUSALS = array(1 => 'writes_own_releases', 2 => 'nothing_to_publish', 3 => 'not_managed', 4 => 'no_notes');

	public static function refusal_word(Throwable $e): string {
		return self::REFUSALS[(int)$e->getCode()] ?? 'other';
	}

	/** answer() for this site as it stands. */
	public static function current(string $version): array {
		$request = StagedRolloutRunner::deploy_request();
		$rollout = null;
		if ($request !== null && !empty($request['rollout_id'])) {
			try {
				$r = new StagedRollout((int)$request['rollout_id'], TRUE);
				$rollout = array('status' => (string)$r->get('srl_status'), 'steps' => $r->steps());
			} catch (Exception $e) {
				$rollout = null;
			}
		}
		return self::answer($version, $request, $rollout);
	}

	/**
	 * Republish the release this site runs and, when asked, roll it out to
	 * this site's own nodes: what the node that manages this one asks for in
	 * its rollout. The same root request this site's own Upgrades page files,
	 * with the notes the release came with.
	 *
	 * Asked twice it is done once: a release already published here is not
	 * published again, and an ask still waiting or running stands (ask_stands()).
	 *
	 * @param string $deploy 'none', 'first' or 'all'
	 * @return array{version:string, published:string} published: 'requested' or 'already'
	 * @throws Exception naming what refused
	 */
	public static function request(string $deploy): array {
		if (!in_array($deploy, array('none', StagedRolloutRunner::STAGES_FIRST, StagedRolloutRunner::STAGES_ALL), true)) {
			throw new Exception('deploy is none, first or all.');
		}
		$publishes = DeploymentHelper::publishes();
		if ($publishes === DeploymentHelper::PUBLISHES_NOTHING) {
			throw new Exception(DeploymentHelper::nothingToPublishText(), 2);
		}
		if ($publishes !== DeploymentHelper::PUBLISHES_RECEIVED) {
			throw new Exception('This site writes its own releases; its management node does not publish for it.', 1);
		}
		$manager = DeploymentHelper::managerHost();
		if ($manager === '') {
			throw new Exception('This site is managed by no other management node.', 3);
		}
		$version = DeploymentHelper::runningVersion();
		$already = ApplyAndPublish::publishedHere($version);
		$notes = '';
		if (!$already) {
			try {
				$notes = ReleaseNotesDrafter::upstreamNotes(JobCommandBuilder::PUBLISH_NOTES_MAX_BYTES);
				JobCommandBuilder::assert_publish_notes_fit($notes);
			} catch (Exception $e) {
				throw new Exception($e->getMessage(), 4);
			}
		}
		// The ask is recorded before the publish is filed and tied to it, as
		// on the Upgrades page; asked again for the same release it stands.
		$ask = $deploy !== 'none' && !self::ask_stands(StagedRolloutRunner::deploy_request(), $version, self::current($version)['status'], $deploy);
		if ($ask) {
			StagedRolloutRunner::request_deploy($version, $deploy, null, $manager);
		}
		if (!$already) {
			try {
				// A publish already waiting or running is the one: a second would fail behind it.
				$request_id = self::open_publish_request()
					?? RootRequest::submit('publish_upgrade', array('notes' => $notes), null);
			} catch (Throwable $e) {
				if ($ask) {
					StagedRolloutRunner::request_deploy_withdraw('its publish could not be filed');
				}
				throw $e;
			}
			if ($ask) {
				StagedRolloutRunner::request_deploy_publish($request_id);
			}
		}
		return array('version' => $version, 'published' => $already ? 'already' : 'requested');
	}
}
