<?php
/**
 * FleetObjectRestore — the management node's side of bringing a node's
 * offloaded files home, one page of signed links at a time.
 *
 * A node never lists its manager-profile backup storage and never holds a read credential, so
 * every object it brings home arrives by a link this plane signed
 * (specs/implemented/backup_offloaded_files.md § Restore). A link is a few hundred bytes
 * and a job is ManagementJob::MAX_PARAMS_BYTES, so a store is many small jobs,
 * and the loop is driven from here:
 *
 *   1. A SURVEY job — the restore_objects primitive with the run's index link
 *      and its epochs' envelope links, and no object links. The node answers
 *      with the names it would bring home (RESTORE_OBJECTS_WANT, capped;
 *      RESTORE_OBJECTS_MORE when there are more), having HEADed its file
 *      bucket in missing mode and tried each envelope: the files it has no
 *      key for are named last, because a page of them ends the loop.
 *   2. A PAGE job per slice of that answer, filled to the byte ceiling: the
 *      object links plus the envelope of each epoch the page's objects are
 *      sealed under. Each page is issued when the one before it reports, so a
 *      link never sits in a queue past its expiry.
 *   3. When the pages are done and the survey said there was more, a new
 *      survey; the names already home are local rows now, so it names the
 *      next thousand. When a survey names nothing, or every file the first
 *      survey counted has been sent once, the loop is over.
 *
 * The loop's state is the job records: a page job names its origin (the
 * survey whose answer it pages) and its cursor into that answer; the survey's
 * result holds the names. Nothing is carried per page beyond that, so ten
 * thousand names are stored once. A page on which some files did not come home
 * does not end the loop: the node carried on past them, so the next page is
 * issued, the number is carried from job to job, and the loop ends as failed.
 * A job that failed as a whole, or a page the node gave up on, ends the loop
 * there with its own result saying why. Running Bring them back again picks up
 * where it stopped, because a restored file's row says local and is not wanted
 * twice, and the node names the files it has not yet tried first.
 *
 * The dashboard's chain restore starts this in missing mode as its last step
 * (JobResultProcessor::process_restore_chain); Bring them back on a node's
 * Backups tab starts it by hand.
 *
 * @version 1.3 - a later survey's names already sent in this loop are passed over by name (not_sent_yet()): files that
 *                failed before are listed ahead of untried ones without a key, which were never asked for
 * @version 1.2 - a survey carries the envelope links (survey_envelopes()), so files the node cannot open are on the
 *                last pages and never keep back the ones it can
 * @version 1.1 - a page that lost some files is followed by the next; the loop counts them, sends each file once,
 *                and ends as failed when any did not come home
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/BackupObjectRestore.php'));
require_once(PathHelper::getIncludePath('includes/BackupObjects.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/JobCommandBuilder.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/data/management_jobs_class.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/data/managed_nodes_class.php'));

class FleetObjectRestore {

	/** The job type every survey and page carries. */
	const JOB_TYPE = 'restore_objects';

	/** The two steps a restore_objects job record names. */
	const STEP_SURVEY = 'survey';
	const STEP_PAGE   = 'page';

	/**
	 * One page of links, filled to the job's byte ceiling. Pure: the index,
	 * the names in order, the params the page is added to, and a signer.
	 *
	 * Names are taken from the front of $names until the next one would push
	 * the encoded params over ManagementJob::MAX_PARAMS_BYTES or the page
	 * reaches BackupObjectRestore::PAGE_MAX. A name the index does not mark
	 * stored is passed over (the node would refuse the whole page for it) and
	 * counted as taken, so the cursor moves past it. Each epoch a taken object
	 * is sealed under gets its envelope link once.
	 *
	 * @param array    $index  the run's decoded objects index
	 * @param array    $names  candidate names, in order
	 * @param array    $params the primitive params so far (chain_id, profile, seq, mode, index_url)
	 * @param callable $sign   fn(string $relname): string — a signed GET for objects/… in backup storage
	 * @return array ['params' => the params with object_urls and epoch_envelope_urls, 'count' => n names consumed,
	 *                'unindexed' => n passed over]
	 */
	public static function page(array $index, array $names, array $params, callable $sign) {
		$entries = BackupObjects::index_entries($index);
		$objects = [];
		$envelopes = [];
		$count = 0;
		$unindexed = 0;
		foreach ($names as $name) {
			$name = (string)$name;
			if (!isset($entries[$name])) {
				$count++;
				$unindexed++;
				continue;
			}
			if (count($objects) >= BackupObjectRestore::PAGE_MAX) {
				break;
			}
			$epoch = (string)$entries[$name]['epoch'];
			$try_objects   = $objects + [$name => $sign(BackupObjects::object_relname($epoch, $name))];
			$try_envelopes = $envelopes + (isset($envelopes[$epoch]) ? [] : [$epoch => $sign(BackupObjects::envelope_relname_in($index, $epoch))]);
			$size = strlen((string)json_encode($params + ['epoch_envelope_urls' => $try_envelopes, 'object_urls' => $try_objects]));
			if ($size > ManagementJob::MAX_PARAMS_BYTES) {
				if (!$objects) {
					throw new Exception('The link for ' . $name . ' alone would put the job over the '
						. ManagementJob::MAX_PARAMS_BYTES . '-byte limit.');
				}
				break;
			}
			$objects   = $try_objects;
			$envelopes = $try_envelopes;
			$count++;
		}
		if ($objects) {
			ksort($envelopes);
			$params['epoch_envelope_urls'] = $envelopes;
			$params['object_urls']         = $objects;
		}
		return ['params' => $params, 'count' => $count, 'unindexed' => $unindexed];
	}

	/**
	 * A survey's envelope links: one for each epoch the index has files stored
	 * under, the newest first, as many as a request takes and the job's byte
	 * ceiling holds. The files of an epoch left out are named last, as if it
	 * had no key. Pure.
	 *
	 * @param array    $params the primitive params so far
	 * @param callable $sign   fn(string $relname): string, as page() takes it
	 * @return array the params, with epoch_envelope_urls when there is one
	 */
	public static function survey_envelopes(array $index, array $params, callable $sign): array {
		$epochs = array_unique(array_map('strval', array_column(BackupObjects::index_entries($index), 'epoch')));
		rsort($epochs);
		$links = [];
		foreach (array_slice($epochs, 0, BackupObjectRestore::MAX_EPOCHS) as $epoch) {
			$try = $links + [$epoch => $sign(BackupObjects::envelope_relname_in($index, $epoch))];
			if (strlen((string)json_encode($params + ['epoch_envelope_urls' => $try])) > ManagementJob::MAX_PARAMS_BYTES) { break; }
			$links = $try;
		}
		if ($links) {
			ksort($links);
			$params['epoch_envelope_urls'] = $links;
		}
		return $params;
	}

	/**
	 * Start the loop: a survey of the run. $params: chain_id (required),
	 * profile (default manager), seq (default the newest in backup storage), mode
	 * (default missing). $root is the job this loop is the last step of (a
	 * chain restore), recorded on every job of the loop. A survey the loop
	 * itself issues also carries 'todo', how many files it has still to send,
	 * 'failed', how many did not come home so far, and 'after', the survey
	 * before it.
	 *
	 * @return ManagementJob the survey job
	 * @throws Exception when the node cannot take the primitive or the run has no index
	 */
	public static function start($node, array $params, $created_by, $root = null) {
		$built = JobCommandBuilder::build_restore_objects($node, [
			'chain_id' => (string)($params['chain_id'] ?? ''),
			'profile'  => (string)($params['profile'] ?? ''),
			'seq'      => $params['seq'] ?? '',
			'mode'     => (string)($params['mode'] ?? BackupObjectRestore::MODE_MISSING),
		]);
		$record = [
			'chain_id' => $built['params']['chain_id'],
			'profile'  => $built['params']['profile'],
			'seq'      => $built['params']['seq'],
			'mode'     => $built['params']['mode'],
			'step'     => self::STEP_SURVEY,
			'root'     => $root !== null ? (int)$root : null,
			'todo'     => isset($params['todo']) ? (int)$params['todo'] : null,
			'failed'   => (int)($params['failed'] ?? 0),
			'after'    => isset($params['after']) ? (int)$params['after'] : null,
		];
		return ManagementJob::createFromBuild($node->key, self::JOB_TYPE, $built, $record, $created_by);
	}

	/**
	 * What follows a finished restore_objects job: the first page after a
	 * survey that named anything, the next page while the survey's answer has
	 * more, a new survey when the answer was capped, and nothing when the loop
	 * is over or the job failed. $verdict is the job's parsed contract
	 * (JobResultProcessor::parse_restore_objects_result).
	 *
	 * The first survey's count is what the loop sends, and each file is sent
	 * once in a loop, never again and again: one that failed is wanted still
	 * and named again by a later survey, and is passed over there. What a later
	 * survey, itself capped, had no room to name counts as not brought home.
	 *
	 * @param int $failed set to how many files the loop has not brought home so far
	 * @return ManagementJob|null the job issued, or null with $why saying why none was
	 */
	public static function continue_after($job, array $verdict, &$why = '', &$failed = 0) {
		$record = $job->get('mjb_parameters');
		if (is_string($record)) { $record = json_decode($record, true); }
		$record = is_array($record) ? $record : [];
		$step = (string)($record['step'] ?? '');
		$failed = (int)($record['failed'] ?? 0) + (int)($verdict['failed'] ?? 0);

		if (($verdict['result'] ?? '') !== BackupObjectRestore::RESULT_OK
				&& ($step !== self::STEP_PAGE || empty($verdict['failed']) || !empty($verdict['untried']))) {
			$why = 'the job did not succeed, so no further page was issued';
			return null;
		}
		if ($step !== self::STEP_SURVEY && $step !== self::STEP_PAGE) {
			$why = 'the job record names no step of the loop';
			return null;
		}
		$node = new ManagedNode((int)$job->get('mjb_mgn_managed_node_id'), TRUE);
		if (!$node->key) {
			$why = 'the node is gone';
			return null;
		}
		$created_by = $job->get('mjb_created_by');

		if ($step === self::STEP_SURVEY) {
			$names = (array)($verdict['want'] ?? []);
			if (!$names) {
				$why = 'the survey named nothing to bring home';
				return null;
			}
			$origin = (int)$job->key;
			$answer = $verdict;
			$asked  = $record;
			$next   = 0;
		} else {
			// A page: the next slice of its origin's answer, or a fresh survey.
			$origin_job = new ManagementJob((int)($record['origin'] ?? 0), TRUE);
			if (!$origin_job->key) {
				$why = 'the survey this page came from is gone';
				return null;
			}
			$origin = (int)$origin_job->key;
			$answer = $origin_job->get('mjb_result');
			if (is_string($answer)) { $answer = json_decode($answer, true); }
			$answer = is_array($answer) ? $answer : [];
			$asked  = $origin_job->get('mjb_parameters');
			if (is_string($asked)) { $asked = json_decode($asked, true); }
			$asked  = is_array($asked) ? $asked : [];
			$names  = (array)($answer['want'] ?? []);
			$next   = (int)($record['cursor'] ?? 0) + max(1, (int)($record['count'] ?? 0));
		}
		$todo  = isset($asked['todo']) ? (int)$asked['todo'] : max(count($names), (int)($answer['wanted'] ?? 0));
		$names = array_slice(self::not_sent_yet($names, (int)($asked['after'] ?? 0)), 0, $todo);
		$left  = $todo - count($names);
		if (!$names) {
			if (!empty($answer['more'])) { $failed += $left; }
			$why = 'the survey named only files this restore has already asked for';
			return null;
		}
		$record['failed'] = $failed;

		// The next page with anything on it. A slice the index no longer
		// marks stored is passed over rather than sent as an empty page —
		// which the node would read as a survey.
		while ($next < count($names)) {
			list($page, $consumed) = self::page_job($node, $record, $origin, $next, array_slice($names, $next), $created_by);
			if ($page !== null) {
				return $page;
			}
			$next += max(1, $consumed);
		}
		if (!empty($answer['more']) && $left > 0) {
			return self::start($node, ['todo' => $left, 'after' => $origin] + $record, $created_by, $record['root'] ?? null);
		}
		$why = 'every page of the survey is done';
		return null;
	}

	/**
	 * $names without those the loop has sent: what each survey before this one
	 * named, up to what that one had to send. $after is the survey before it,
	 * 0 for the first.
	 */
	private static function not_sent_yet(array $names, int $after): array {
		$surveys = [];
		while ($after > 0 && !isset($surveys[$after])) {
			$survey = new ManagementJob($after, TRUE);
			$surveys[$after] = [];
			if (!$survey->key) { break; }
			$record = $survey->get('mjb_parameters');
			if (is_string($record)) { $record = json_decode($record, true); }
			$answer = $survey->get('mjb_result');
			if (is_string($answer)) { $answer = json_decode($answer, true); }
			$surveys[$after] = [(array)($answer['want'] ?? []), $record['todo'] ?? null];
			$after = (int)($record['after'] ?? 0);
		}
		// Oldest first: what a survey had to send is what is left of its own
		// names once the ones before it are taken out.
		$sent = [];
		foreach (array_reverse($surveys) as $survey) {
			if (!$survey) { continue; }
			$own = array_values(array_diff($survey[0], array_keys($sent)));
			foreach ($survey[1] === null ? $own : array_slice($own, 0, (int)$survey[1]) as $name) { $sent[(string)$name] = true; }
		}
		return array_values(array_filter($names, function ($name) use ($sent) { return !isset($sent[(string)$name]); }));
	}

	/**
	 * One page job: the builder takes what fits from the front of $names; the
	 * record says which slice. [null, n] when the slice's front carries
	 * nothing the index marks stored (n names to move past).
	 */
	private static function page_job($node, array $record, $origin, $cursor, array $names, $created_by) {
		$built = JobCommandBuilder::build_restore_objects($node, [
			'chain_id' => (string)$record['chain_id'],
			'profile'  => (string)$record['profile'],
			'seq'      => $record['seq'],
			'mode'     => (string)$record['mode'],
			'names'    => $names,
		]);
		if (empty($built['params']['object_urls'])) {
			return [null, (int)$built['count']];
		}
		$page_record = [
			'chain_id' => $built['params']['chain_id'],
			'profile'  => $built['params']['profile'],
			'seq'      => $built['params']['seq'],
			'mode'     => $built['params']['mode'],
			'step'     => self::STEP_PAGE,
			'origin'   => (int)$origin,
			'cursor'   => (int)$cursor,
			'count'    => (int)$built['count'],
			'root'     => isset($record['root']) ? (int)$record['root'] : null,
			'failed'   => (int)($record['failed'] ?? 0),
		];
		return [ManagementJob::createFromBuild($node->key, self::JOB_TYPE, $built, $page_record, $created_by), (int)$built['count']];
	}
}
