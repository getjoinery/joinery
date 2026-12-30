<?php
/**
 * ApplyAndPublish — apply the release a management node's upgrade source
 * offers, then publish it from that node, as one request.
 *
 * Publish Release on the node page republishes the version the node runs.
 * When its upgrade source offers a newer one, the operator would apply it,
 * wait, come back and publish. Apply and publish queues the apply with the
 * publish that is to follow it recorded on the job (then_publish: the notes,
 * the version the apply is expected to reach, whether to deploy to every
 * managed node afterwards). Nothing about the publish is sent to the node
 * with the apply.
 *
 * Once the apply has finished, advance() judges it with the staged rollout's
 * gate (job completed, deploy tier passed, no rollback, at least the expected
 * version) and queues the publish of the version the node reports, through
 * queuePublish(), the path the Publish button takes too. What became of it is
 * written into then_publish on the apply job: outcome 'started' with the
 * publish job, or 'refused' with the reason. The AdvanceStagedRollouts task
 * advances it every run.
 *
 * @version 1.8 - publishUnderWay(): the publish queued or running, for the Upgrades page
 * @version 1.7 - createPublishJob(): on the site that writes new release numbers the agent builds itself first, as a
 *                job queued ahead of the publish, so the publish runs under the newest agent; queueAgentUpdate() is
 *                that job by itself, the Upgrades page's Update agent button
 * @version 1.6 - the rollout that follows a publish is carried as its stages ('first' or 'all'), not a yes or no
 * @version 1.5 - request() refuses release notes too long for the publish before the apply is queued
 * @version 1.4 - this management node's own release only: request() refuses another node before the apply is
 *                queued (JobCommandBuilder::build_publish_upgrade() refuses its publish), since a management node
 *                upgrades another node but does not publish for it
 * @version 1.3 - createPublishJob(): one publish at a time per node, under its own lock; a second press of Publish
 *                (two jobs a second apart, 0.8.662) is refused while the first is queued or running
 * @version 1.2 - publishedHere(): whether this site already holds a version, the publisher's own refusal
 *                asked before a form offers to republish it
 * @version 1.1 - followUp() says where the publish it started stands (publish_status)
 * @version 1.0
 */

class ApplyAndPublish {

	const LOCK_KEY = 7720231022;

	/** Held while a publish job is checked for and created: one at a time per plane. */
	const PUBLISH_LOCK_KEY = 7720231126;

	/** An apply older than this is no longer followed by its publish. */
	const WINDOW_HOURS = 24;

	/** The job states an apply does not leave. */
	const FINISHED = array('completed', 'failed', 'cancelled');

	/**
	 * Queue a publish of $node's own release: the one way the node page
	 * queues one, whether the operator pressed Publish or an apply finished.
	 * The builder refuses a node without the primitive; the publisher on the
	 * node keeps every rule about the number (may this site mint it,
	 * duplicate, downgrade).
	 *
	 * @param array $params release_notes, major, minor, patch
	 */
	public static function queuePublish(ManagedNode $node, array $params, $deploy, $uid): ManagementJob {
		if ($node->is_self() && !DeploymentHelper::mayMintReleaseVersion()
				&& self::publishedHere(LibraryFunctions::get_joinery_version())) {
			throw new Exception(LibraryFunctions::get_joinery_version() . ' is already published here, and a site '
				. 'that republishes what it received has no other number to publish. Use Apply and publish to bring '
				. 'in the newer release.');
		}
		$built = JobCommandBuilder::build_publish_upgrade($node, $params);
		self::assertCommitted($node);
		// Recorded on the job, never sent to the node: the plane starts the
		// rollout itself once the publish completes.
		$stages = StagedRolloutRunner::stages_of($deploy);
		if ($node->is_self() && $stages !== '') {
			$params['deploy_all'] = true;
			$params['deploy_stages'] = $stages;
		}
		return self::createPublishJob($node, $built, $params, $uid);
	}

	/**
	 * Create a publish job for $node unless one is already queued or running
	 * there: a second press of Publish would only fail on the number the first
	 * one takes. The check and the create share one lock, so two requests a
	 * second apart cannot both pass. Every publish job is created here.
	 *
	 * On the site that writes new release numbers the agent builds itself
	 * first (JobCommandBuilder::build_build_own_agent()): that job is made
	 * ahead of the publish, after the check, so a second press makes neither.
	 * A node's jobs are handed out oldest first and one at a time, so the
	 * publish is claimed by the agent the first job left running: the newest,
	 * with whatever fix it carries for a publish. The publish does not wait on
	 * how that job ended. A source that does not compile is refused by the
	 * publisher's own agent step for the same reason, and an agent that did
	 * not keep running is refused there too (AgentDistPublisher::publish()).
	 * A site that republishes what it received gets the publish job alone.
	 */
	public static function createPublishJob(ManagedNode $node, array $built, ?array $params, $uid): ManagementJob {
		$db = DbConnector::get_instance()->get_db_link();
		$db->query('SELECT pg_advisory_lock(' . self::PUBLISH_LOCK_KEY . ')');
		try {
			if (($running = self::unfinished($node, 'publish_upgrade')) !== null) {
				throw new Exception('A publish is already under way (job #' . (int)$running->key . '). '
					. 'Its page says when it is done; publish again after that if you need another release.');
			}
			if (JobCommandBuilder::can_build_own_agent($node)) {
				// One already queued or running is the one this publish follows.
				$agent = self::unfinished($node, 'build_own_agent')
					?? ManagementJob::createFromBuild($node->key, 'build_own_agent', JobCommandBuilder::build_build_own_agent($node), null, $uid);
				$params = (array)$params;
				$params['after_agent_update'] = (int)$agent->key;
			}
			return ManagementJob::createFromBuild($node->key, 'publish_upgrade', $built, $params, $uid);
		} finally {
			$db->query('SELECT pg_advisory_unlock(' . self::PUBLISH_LOCK_KEY . ')');
		}
	}

	/**
	 * Have $node's own agent build itself from the agent's source and restart
	 * into it, with no release: the Upgrades page's Update agent button. The
	 * builder refuses every site but the one that writes new release numbers.
	 * One at a time, under the publish's lock: a second press is told about
	 * the first.
	 */
	public static function queueAgentUpdate(ManagedNode $node, $uid): ManagementJob {
		$built = JobCommandBuilder::build_build_own_agent($node);
		$db = DbConnector::get_instance()->get_db_link();
		$db->query('SELECT pg_advisory_lock(' . self::PUBLISH_LOCK_KEY . ')');
		try {
			if (($running = self::unfinished($node, 'build_own_agent')) !== null) {
				throw new Exception('An agent update is already under way (job #' . (int)$running->key . '). '
					. 'Its page says what it did.');
			}
			return ManagementJob::createFromBuild($node->key, 'build_own_agent', $built, null, $uid);
		} finally {
			$db->query('SELECT pg_advisory_unlock(' . self::PUBLISH_LOCK_KEY . ')');
		}
	}

	/**
	 * The publish queued or running on $node, for the Upgrades page: a rollout
	 * has no record until its release is published, so until then this is the
	 * only sign of either. Null when there is none.
	 *
	 * @return array{job_id:int, version:string, status:string, since:string, then:string}|null
	 *         since: 'queued 5:34 PM' or 'started 5:35 PM'; then: what is rolled out after it, in a sentence
	 */
	public static function publishUnderWay(ManagedNode $node): ?array {
		$job = self::unfinished($node, 'publish_upgrade');
		if ($job === null) {
			return null;
		}
		$params = StagedRolloutRunner::job_params($job);
		$started = (string)$job->get('mjb_started_time') !== '';
		return array(
			'job_id' => (int)$job->key,
			'version' => (string)($params['version'] ?? ''),
			'status' => (string)$job->get('mjb_status'),
			'since' => ($started ? 'started ' : 'queued ') . $job->get_local($started ? 'mjb_started_time' : 'mjb_create_time', 'M j, g:i A'),
			'then' => !empty($params['deploy_all'])
				? StagedRolloutRunner::deploy_all_description(StagedRolloutRunner::plan_of_publish($params), false)
				: 'No node was ticked, so nothing is upgraded after it.',
		);
	}

	/** $node's job of $type that is queued or running, or null. */
	private static function unfinished(ManagedNode $node, string $type): ?ManagementJob {
		foreach (new MultiManagementJob(array('node_id' => (int)$node->key, 'job_type' => $type)) as $job) {
			if (!in_array((string)$job->get('mjb_status'), self::FINISHED, true)) {
				return $job;
			}
		}
		return null;
	}

	/**
	 * The agent update a publish job was queued behind, with where it stands:
	 * ['job_id' => int, 'status' => string], or null when it has none. Only
	 * createPublishJob() writes the note, so only a publish job carries one.
	 */
	public static function agentUpdateAhead($job): ?array {
		$id = (int)(StagedRolloutRunner::job_params($job)['after_agent_update'] ?? 0);
		if ($id <= 0) {
			return null;
		}
		$ahead = (new MultiManagementJob(array('mjb_management_job_id' => $id)))->first();
		return $ahead ? array('job_id' => $id, 'status' => (string)$ahead->get('mjb_status')) : null;
	}

	/**
	 * Whether this site already holds a published release of $version. The
	 * publisher refuses a second one (publish_upgrade.php, the same query), so
	 * a site running a version it has already republished has nothing to
	 * publish until it applies a newer one: the forms offer Apply and publish,
	 * never a Republish that can only fail.
	 */
	public static function publishedHere(string $version): bool {
		if (!preg_match('/^(\d+)\.(\d+)\.(\d+)$/', $version, $m)) {
			return false;
		}
		$existing = new MultiUpgrade(
			array('major_version' => (int)$m[1], 'minor_version' => (int)$m[2], 'patch_version' => (int)$m[3]),
			array(),
			1
		);
		return count($existing) > 0;
	}

	/**
	 * Queue the apply, with the publish that is to follow it recorded on the
	 * job. $target is the version the node's upgrade source offers now.
	 */
	public static function request(ManagedNode $node, string $notes, string $target, $deploy, $uid): ManagementJob {
		if (!JobCommandBuilder::can_publish_release($node)) {
			throw new Exception('This node does not publish releases, so there is nothing to publish after an apply.');
		}
		if (!$node->is_self()) {
			throw new Exception($node->get('mgn_name') . ' publishes its own releases, from its own Upgrades page; '
				. 'this management node upgrades it but does not publish for it.');
		}
		$notes = trim($notes);
		if ($notes === '') {
			throw new Exception('A publish carries release notes.');
		}
		// The publish that follows would be refused for these; refused before the apply.
		JobCommandBuilder::assert_publish_notes_fit($notes);
		if (!preg_match('/^\d+\.\d+\.\d+$/', $target)) {
			throw new Exception('Which version the apply brings in is not known, so it cannot be followed by a publish.');
		}
		// What the publish would refuse after the apply, refused before it.
		self::assertCommitted($node);
		$built = JobCommandBuilder::build_apply_update($node);
		return ManagementJob::createFromBuild($node->key, 'apply_update', $built, array('then_publish' => array(
			'release_notes' => $notes,
			'target'        => $target,
			'deploy_all'    => StagedRolloutRunner::stages_of($deploy) !== '' && $node->is_self(),
			'deploy_stages' => $node->is_self() ? StagedRolloutRunner::stages_of($deploy) : '',   // 'all', 'first' or node ids
		)), $uid);
	}

	/**
	 * The publish an apply job is to be followed by, with what became of it;
	 * null when none. Once the publish has started, publish_status is that
	 * job's own status ('' when the job is gone).
	 */
	public static function followUp($job): ?array {
		if ((string)$job->get('mjb_job_type') !== 'apply_update') {
			return null;
		}
		$then = StagedRolloutRunner::job_params($job)['then_publish'] ?? null;
		if (!is_array($then)) {
			return null;
		}
		if (($then['outcome'] ?? '') === 'started' && !empty($then['publish_job_id'])) {
			$publish = new ManagementJob((int)$then['publish_job_id'], TRUE);
			$then['publish_status'] = (string)$publish->get('mjb_status');
		}
		return $then;
	}

	/** Advance every recent apply whose publish has not started or been refused. What the task calls each run. */
	public static function advanceAll(): int {
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare("SELECT mjb_management_job_id FROM mjb_management_jobs
			WHERE mjb_job_type = 'apply_update' AND mjb_delete_time IS NULL
			  AND mjb_parameters->'then_publish' IS NOT NULL
			  AND mjb_parameters->'then_publish'->>'outcome' IS NULL
			  AND mjb_create_time > now() AT TIME ZONE 'UTC' - make_interval(hours => ?)
			ORDER BY mjb_management_job_id");
		$q->execute(array(self::WINDOW_HOURS));
		$started = 0;
		foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
			if (self::advance(new ManagementJob((int)$id, TRUE))) {
				$started++;
			}
		}
		return $started;
	}

	/**
	 * Start the publish a finished apply is to be followed by, or record why
	 * not. Waits — returns false and records nothing — while the apply is
	 * still running or another caller holds the lock.
	 *
	 * @return bool whether a publish was queued
	 */
	public static function advance(ManagementJob $job): bool {
		$db = DbConnector::get_instance()->get_db_link();
		if (!$db->query('SELECT pg_try_advisory_lock(' . self::LOCK_KEY . ')')->fetchColumn()) {
			return false;
		}
		try {
			$job->load();
			$then = self::followUp($job);
			if ($then === null || isset($then['outcome'])
				|| !in_array((string)$job->get('mjb_status'), self::FINISHED, true)) {
				return false;
			}
			if (JobResultProcessor::process_if_due($job)) {
				$job->load();
			}
			$why = StagedRolloutRunner::gate($job, (string)($then['target'] ?? ''));
			if ($why !== null) {
				self::record($job, $then, array('outcome' => 'refused', 'reason' => 'the apply did not succeed: ' . $why));
				return false;
			}
			// The gate has proved version_after a version at least the target.
			$version = (string)json_decode((string)$job->get('mjb_result'), true)['apply']['version_after'];
			list($major, $minor, $patch) = explode('.', $version);
			try {
				$publish = self::queuePublish(new ManagedNode((int)$job->get('mjb_mgn_managed_node_id'), TRUE), array(
					'release_notes' => (string)$then['release_notes'],
					'major'         => $major,
					'minor'         => $minor,
					'patch'         => $patch,
				), !empty($then['deploy_all']) ? StagedRolloutRunner::stages_of($then['deploy_stages'] ?? true) : '', $job->get('mjb_created_by'));
			} catch (Exception $e) {
				self::record($job, $then, array('outcome' => 'refused', 'reason' => $e->getMessage()));
				return false;
			}
			self::record($job, $then, array('outcome' => 'started', 'version' => $version, 'publish_job_id' => (int)$publish->key));
			return true;
		} finally {
			$db->query('SELECT pg_advisory_unlock(' . self::LOCK_KEY . ')');
		}
	}

	private static function assertCommitted(ManagedNode $node): void {
		if ($node->is_self() && ($blocked = AgentDistPublisher::uncommittedAdvice()['lines'])) {
			throw new Exception('Commit and push first. ' . implode(' ', $blocked));
		}
	}

	private static function record(ManagementJob $job, array $then, array $outcome): void {
		$params = StagedRolloutRunner::job_params($job);
		$params['then_publish'] = array_merge($then, $outcome);
		$job->set('mjb_parameters', json_encode($params));
		$job->save();
	}
}
