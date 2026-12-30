<?php
/**
 * StagedRolloutRunner - moves a StagedRollout along, stage by stage.
 *
 * specs/agent_recipes_and_vocabulary.md, "staged_rollout {release, order}".
 * The plane takes a release (the newest one this management node has
 * published, which is what a node's apply pulls) and the nodes in stages,
 * applies with each node's own apply_update, and counts a node done only when
 * its structured apply result (JobResultProcessor::apply_result) says: job
 * completed, deploy tier passed, the release's version reported, no rollback.
 * A stage starts only when every node of the one before is done. Within a
 * stage the nodes go at once, one at a time on each machine
 * (FleetBackupPolicy::machine_key: container sites share their host): an
 * upgrade's syntax sweep, unpacking and tests load the machine it runs on.
 *
 * A rollout started by hand gives every node a stage of its own, so it goes
 * one node at a time in the order given. Deploy to all managed nodes has two:
 * the nodes in each one's Deploy order (deploy_all_plan).
 *
 * The first miss halts the rollout and names the node and the reason: nothing
 * further is started, the applies already under way are still judged, and it
 * ends halted once none is left running. Stop ends it at once: an apply in
 * flight finishes on its node, and nothing further is queued.
 *
 * A rollout moves on when a node reports one of its jobs (job_finished(), from
 * the agent channel). The AdvanceStagedRollouts task calls advance() every tick
 * and the page on load, for what no report brings: a wait that is over, a node
 * that never answered, a report that came while another mover held the lock. It
 * is idempotent, and every state it moves between is saved before the next is
 * entered, so a crash between two calls resumes where it stood.
 *
 * The words a rollout needs from each node are declared here
 * (AgentVocabulary: one place, the standard state when a node lacks them).
 *
 * @version 1.23 - plan_of_publish(): the nodes a publish job rolls out to, for the job's page and the Upgrades page
 * @version 1.22 - a rollout moves on when a node reports, not at the next minute's task (job_finished), and starts the
 *                next stage in the pass that ends the one before: a node took three minutes for one minute's work.
 *                A management node is asked where its own rollout stands every two minutes throughout
 * @version 1.21 - a halt or a stop ends a step whose apply was never queued, its readiness or page checks still out or
 *                not, as skipped: a newer release published during those checks left the rollout running for good
 * @version 1.20 - stopping a rollout waits for the step in progress with no database time limit
 * @version 1.19 - a node whose agent went silent before the rollout started is skipped, not waited for: a machine
 *                already gone says nothing about the release (silent_skip)
 * @version 1.18 - a rollout takes its nodes one at a time in each node's Deploy order (mgn_rollout_order); a publish
 *                names the nodes it is rolled out to (posted_nodes, node_boxes), the two stage boxes are gone
 * @version 1.17 - a management node in the usual stages republishes and rolls out to its own nodes, and its step
 *                waits on its report (pass_on; specs/release_from_one_page.md WP4)
 * @version 1.16 - a rollout with no publish (start_plan), the first node alone or all
 *                (plan_stages, deploy_stages on a publish job), and a rollout asked for with a publish root carries
 *                out (request_deploy, start_requested_deploy; specs/release_from_one_page.md WP2, WP3)
 * @version 1.15 - a site with a dormant or stopped copy is passed over (copy_skip), not updated: the release made
 *                its copy unusable, and the move had to start again
 * @version 1.14 - a release-serving node is upgraded like any other and not republished: what getjoinery offers
 *                the public is published there by hand (owner, 12-06); 1.13's republish step is gone
 * @version 1.13 - a node that hands out releases (a management node of this one, getjoinery) is republished after
 *                its apply, with this plane's notes for the release, and its step passes only once that publish
 *                completes: a rollout no longer leaves it running the new release and offering the old one
 * @version 1.12 - a node set to upgrade from another site than this plane (JobResultProcessor source_elsewhere) is
 *                skipped with the reason, not failed: the rollout carries on and its stage counts it done
 * @version 1.11 - a rollout halts before its next node once this plane serves a newer release than the one it was
 *                started for: an apply takes whatever is served, so it would send out a release nobody chose to
 *                deploy everywhere (0.8.663's rollout gave xandy 0.8.664)
 * @version 1.10 - stages: a stage's nodes go at once, one per machine, and the next stage waits for all of them;
 *                deploy to all managed nodes tests a release on the nodes marked mgn_rollout_first (or, with
 *                none marked, the first site) before the rest. A miss lets the applies under way finish and be
 *                judged before the rollout halts (srl_halt_reason is set while it is still running)
 * @version 1.9 - deploy_all_plan() does not list a node whose agent moved away
 * @version 1.8 - copy_hold(): a node's step waits while a copy of its site is being made, switching over, or
 *                switched and not yet kept, so the copy and its site keep one release
 * @version 1.7 - the page_probe gate: a rollout may name up to MAX_PROBE_PAGES pages; each node renders them before
 *                its apply and again after it passes the apply gate, and halts when a page got worse (it answers an
 *                error status it did not before, raises more PHP errors, or fails to load an asset it loaded)
 * @version 1.6 - gate(): a node that reports a release past the rollout's (it follows a newer upgrade source) passes
 * @version 1.5 - a node whose agent offers upgrade_preflight is asked whether an upgrade would stop before it
 *                started, before its apply is queued; a failing check halts the rollout at that node with the
 *                check's reason, with nothing changed (specs/release_file_repair.md)
 * @version 1.4 - gate(): a node that refused to run its upgrade script as modified (or with an unusable manifest)
 *                halts with a reason that names the file and says another release will not fix it
 * @version 1.3 - deploy to all managed nodes: a publish job carrying deploy_all starts a rollout over every
 *                eligible node once it completes (start_pending_deploy_all, deploy_all_for_publish)
 * @version 1.2 - node_refusal() refuses a node in an install state (ManagedNode::is_operational())
 * @version 1.1 - review 2026-09-23: one mover at a time (a PostgreSQL advisory lock around start and
 *                every step, B16); a node whose apply has not finished in APPLY_WAIT_MINUTES halts the
 *                rollout by name, and the nodes after a halt or a stop are marked skipped (B17); the
 *                release is the newest PUBLISHED version, the one a node's apply pulls, not this
 *                plane's VERSION file (B20).
 * @version 1.0
 */
class StagedRolloutRunner {

	/** The words each node in a rollout must report. */
	const DECLARED_WORDS = ['apply_update'];

	/** How long one node's apply may take, from queueing, before the rollout halts on it. */
	const APPLY_WAIT_MINUTES = 90;

	/** How long a node may take to answer its readiness check before the rollout halts at it. */
	const PREFLIGHT_WAIT_MINUTES = 15;

	/** How many pages a rollout may check on each node. */
	const MAX_PROBE_PAGES = 5;

	/** How long one round of a node's page checks may take before the rollout halts at it. */
	const PROBE_WAIT_MINUTES = 15;

	/** The advisory lock every mover takes: a node's report, the task tick and the page load never race. */
	const LOCK_KEY = 7720230923;

	/** Take the rollout lock; false when another mover holds it. */
	private static function lock(): bool {
		$db = DbConnector::get_instance()->get_db_link();
		return (bool)$db->query('SELECT pg_try_advisory_lock(' . self::LOCK_KEY . ')')->fetchColumn();
	}

	private static function unlock(): void {
		DbConnector::get_instance()->get_db_link()->query('SELECT pg_advisory_unlock(' . self::LOCK_KEY . ')');
	}

	/**
	 * The release a rollout applies: the newest version this management node
	 * has PUBLISHED, which is what a node's apply_update pulls. Null when
	 * nothing is published.
	 */
	public static function published_release() {
		foreach (new MultiUpgrade(array(), array('upgrade_id' => 'DESC'), 1) as $u) {
			return (int)$u->get('upg_major_version') . '.' . (int)$u->get('upg_minor_version') . '.' . (int)$u->get('upg_patch_version');
		}
		return null;
	}

	/**
	 * Why a node's update waits, or null when it need not: a copy of its site is
	 * being made, or is switching over, or has switched and is not yet kept. The
	 * copy installs the release the site runs and must run that release, and while
	 * a switch-over's way back is open the old server would go back to data a
	 * newer release wrote. A dormant or stopped copy does not make the rollout
	 * wait, since it can stay that way for days: its site is passed over
	 * (copy_skip()).
	 */
	public static function copy_hold($node): ?string {
		if (!$node || !$node->key) {
			return null;
		}
		$copy = SiteCopy::live_for_source((int)$node->key);
		if (!$copy || in_array($copy->status(), array(SiteCopy::STATUS_DORMANT, SiteCopy::STATUS_HALTED), true)) {
			return null;
		}
		return 'held: a copy of this site is ' . strtolower($copy->status_label())
			. ', so its update waits until the copy is dormant or the switch-over is kept';
	}

	/**
	 * Why a node's update is passed over, or null: its site has a dormant or
	 * stopped copy. A copy must run its site's exact release, so a release
	 * that reached the site would leave the copy fit only to be discarded,
	 * and the move it is for to be started again. The site is updated once
	 * the switch-over is kept or the copy is discarded.
	 */
	public static function copy_skip($node): ?string {
		if (!$node || !$node->key) {
			return null;
		}
		$copy = SiteCopy::live_for_source((int)$node->key);
		if (!$copy || !in_array($copy->status(), array(SiteCopy::STATUS_DORMANT, SiteCopy::STATUS_HALTED), true)) {
			return null;
		}
		return 'not updated: this site has a copy (' . strtolower($copy->status_label()) . '), and a new release would leave the '
			. 'copy unusable. Switch over to the copy or discard it, then update this site';
	}

	/**
	 * Why a node's update is passed over, or null: its agent has been silent
	 * for as long as opens the plane:agent_silent incident, and since before
	 * this rollout started, so its silence says nothing about the release. One
	 * that fell silent since the start is waited for, and halts the rollout.
	 *
	 * Never before the release has passed on a node of this rollout (the nodes
	 * that go first are there to try it, and a silent one tried nothing), never
	 * a management node (its own nodes would miss the release), and never a
	 * node something of this rollout is already queued on.
	 */
	private static function silent_skip(StagedRollout $rollout, ManagedNode $node, array $steps, $pos): ?string {
		if (!empty($steps[$pos]['preflight_job_id']) || !empty($steps[$pos]['probes_before'])
				|| !in_array('passed', array_column($steps, 'verdict'), true)
				|| $node->is_management_node()) {
			return null;
		}
		$last = strtotime(trim((string)$node->get('mgn_agent_last_poll')) . ' UTC');
		$started = strtotime((string)$rollout->get('srl_create_time') . ' UTC');
		if (trim((string)$node->get('mgn_agent_last_poll')) === '' || !$last || !$started || $last >= $started
				|| time() - $last < IncidentSourceAgentSilent::SILENT_AFTER) {
			return null;
		}
		return 'not updated: its agent has not checked in since ' . gmdate('Y-m-d H:i', $last)
			. ' UTC, before this rollout started. Update it once it checks in again, or remove the node if its server is gone';
	}

	/**
	 * Why a node cannot be in a rollout, or null when it can.
	 */
	public static function node_refusal($node, bool $checks_pages = false) {
		if ($node->get('mgn_delete_time')) {
			return 'it has been removed';
		}
		if (!$node->hosts_site()) {
			return 'it hosts no Joinery site, so there is no release to apply';
		}
		if (!$node->is_operational()) {
			return 'it is not a working site (' . $node->install_state_label() . ')';
		}
		$missing = AgentVocabulary::missing_words($node, self::DECLARED_WORDS);
		if ($missing || !JobCommandBuilder::has_primitive($node, 'apply_update')) {
			return AgentVocabulary::needs_newer_agent_text($node, $missing ?: self::DECLARED_WORDS);
		}
		if ($checks_pages && !JobCommandBuilder::has_primitive($node, 'page_probe')) {
			return 'it cannot render a page to check: ' . AgentVocabulary::needs_newer_agent_text($node, ['page_probe']);
		}
		return null;
	}

	/**
	 * The pages a rollout checks, from what the operator typed: one per line,
	 * a path, optionally after its viewer ("admin /admin/admin_users"; the
	 * viewer is anonymous otherwise). Each is held to page_probe's own shape.
	 *
	 * @return array<int, array{page: string, viewer: string}>
	 * @throws StagedRolloutException naming the line that is not a page
	 */
	public static function parse_probe_pages(string $text): array {
		$pages = array();
		foreach (preg_split('/\r?\n/', $text) as $line) {
			$line = trim($line);
			if ($line === '') { continue; }
			$parts = preg_split('/\s+/', $line);
			$viewer = (count($parts) > 1) ? strtolower($parts[0]) : 'anonymous';
			$page = (count($parts) > 1) ? $parts[1] : $parts[0];
			try {
				$built = JobCommandBuilder::build_page_probe_primitive(null, $page, $viewer);
			} catch (Exception $e) {
				throw new StagedRolloutException('Pages to check: ' . $e->getMessage());
			}
			$key = $built['params']['viewer'] . ' ' . $built['params']['page'];
			$pages[$key] = array('page' => $built['params']['page'], 'viewer' => $built['params']['viewer']);
		}
		if (count($pages) > self::MAX_PROBE_PAGES) {
			throw new StagedRolloutException('Pages to check: at most ' . self::MAX_PROBE_PAGES . ' pages, so each node\'s check stays short.');
		}
		return array_values($pages);
	}

	/**
	 * Start a rollout of the release this management node serves over the
	 * given nodes, in the given order, one node at a time.
	 *
	 * @param int[] $node_ids ordered, first applied first
	 * @throws StagedRolloutException naming what refused
	 */
	public static function start(array $node_ids, $user_id, array $probe_pages = array()) {
		return self::start_stages(array_map(function ($id) { return array($id); }, array_values($node_ids)), $user_id, $probe_pages);
	}

	/**
	 * Start a rollout in stages: each stage's nodes at once, one per machine,
	 * and each stage only once every node of the one before has taken the
	 * release well.
	 *
	 * @param int[][] $stages the node ids of each stage, first stage first
	 * @param bool $in_plan a rollout from a publish form's node boxes or a recorded ask, where a management node also republishes and rolls out to its own nodes (pass_on)
	 * @throws StagedRolloutException naming what refused
	 */
	public static function start_stages(array $stages, $user_id, array $probe_pages = array(), bool $in_plan = false) {
		if (!self::lock()) {
			throw new StagedRolloutException('A rollout is being started or moved right now; try again in a moment.');
		}
		try {
			return self::start_locked($stages, $user_id, $probe_pages, $in_plan);
		} finally {
			self::unlock();
		}
	}

	private static function start_locked(array $stages, $user_id, array $probe_pages = array(), bool $in_plan = false) {
		if (StagedRollout::running()) {
			throw new StagedRolloutException('A rollout is already running; stop it or let it finish first.');
		}
		$release = (string)self::published_release();
		if (!preg_match('/^\d+\.\d+\.\d+$/', $release)) {
			throw new StagedRolloutException('This management node has published no release to roll out.');
		}
		$steps = array();
		$seen = array();
		$stage = 0;
		foreach ($stages as $node_ids) {
			$added = false;
			foreach ((array)$node_ids as $id) {
				$id = (int)$id;
				if ($id <= 0 || isset($seen[$id])) { continue; }
				$seen[$id] = true;
				try {
					$node = new ManagedNode($id, TRUE);
				} catch (Exception $e) {
					throw new StagedRolloutException("Node #{$id} does not exist.");
				}
				$why = self::node_refusal($node, (bool)$probe_pages);
				if ($why !== null) {
					throw new StagedRolloutException("'{$node->get('mgn_name')}' cannot be in a rollout: {$why}");
				}
				$steps[] = array('node_id' => $id, 'name' => (string)$node->get('mgn_name'),
					'stage' => $stage, 'machine' => FleetBackupPolicy::machine_key($node),
					'job_id' => null, 'verdict' => 'pending', 'reason' => '')
					// From a publish form or a recorded ask a management node also republishes and
					// rolls out to its own nodes; in a rollout started by start() it
					// is upgraded and nothing more.
					+ ($in_plan && $node->is_management_node() ? array('pass_on' => true) : array());
				$added = true;
			}
			if ($added) {
				$stage++;
			}
		}
		if (!$steps) {
			throw new StagedRolloutException('Choose at least one node.');
		}
		$rollout = new StagedRollout(NULL);
		$rollout->set('srl_release', $release);
		$rollout->set_steps($steps);
		$rollout->set('srl_position', 0);
		$rollout->set('srl_status', StagedRollout::STATUS_RUNNING);
		$rollout->set('srl_created_by', $user_id ?: null);
		$rollout->set('srl_probe_pages', $probe_pages ? array_values($probe_pages) : null);
		$rollout->save();
		$rollout->load();
		self::advance_locked($rollout);
		return $rollout;
	}

	/** How long after a deploy-all publish completes its rollout may still start: a late start is a surprise, not a convenience. */
	const DEPLOY_ALL_WINDOW_HOURS = 24;

	/**
	 * The nodes "Deploy to all managed nodes" rolls a release out to, in its
	 * two stages, and the ones it leaves out with why. This management node is
	 * the release's source, a node that hosts no site has nothing to apply, a
	 * node whose agent moved away is managed elsewhere, and a test's fixture
	 * node is nobody's site; those are not listed at all. A disabled node or
	 * one the rollout would refuse is listed as left out, so "all" never
	 * quietly means "some".
	 *
	 * The nodes come in each one's Deploy order (mgn_rollout_order), lowest
	 * first; a node with none comes after every numbered one, in the order
	 * the list has them. A rollout applies them one at a time in that order,
	 * so the node you would least mind breaking gets the lowest number.
	 * first is the first of them and rest the others.
	 *
	 * @param ManagedNode[]|null $candidates the nodes to consider; null is every node on record
	 * @return array{nodes: ManagedNode[], first: ManagedNode[], rest: ManagedNode[], left_out: array<int, array{name: string, reason: string}>}
	 */
	public static function deploy_all_plan(?array $candidates = null): array {
		if ($candidates === null) {
			$candidates = array();
			foreach (new MultiManagedNode(array('deleted' => false), array('mgn_name' => 'ASC')) as $node) {
				if ($node->is_self() || ManagedNode::is_fixture_name((string)$node->get('mgn_name'))) { continue; }
				$candidates[] = $node;
			}
		}
		$ordered = array();
		$left_out = array();
		foreach ($candidates as $at => $node) {
			if (!$node->hosts_site() || $node->agent_moved_away() !== null) { continue; }
			$name = (string)$node->get('mgn_name');
			if (!$node->get('mgn_enabled')) {
				$left_out[] = array('name' => $name, 'reason' => 'it is disabled');
				continue;
			}
			$why = self::node_refusal($node);
			if ($why !== null) {
				$left_out[] = array('name' => $name, 'reason' => $why);
				continue;
			}
			$order = $node->get('mgn_rollout_order');
			$ordered[] = array($order === null || $order === '' ? PHP_INT_MAX : (int)$order, $at, $node);
		}
		// By Deploy order; a node with none comes after, as the list has it.
		usort($ordered, function ($a, $b) { return array($a[0], $a[1]) <=> array($b[0], $b[1]); });
		$nodes = array_column($ordered, 2);
		return array('nodes' => $nodes, 'first' => array_slice($nodes, 0, 1), 'rest' => array_slice($nodes, 1), 'left_out' => $left_out);
	}

	/**
	 * What Deploy to all managed nodes will do, in a sentence, for the pages
	 * that offer it: the nodes of each stage, and (unless the page lists them
	 * itself) the nodes it leaves out.
	 */
	public static function deploy_all_description(array $plan, bool $with_left_out = true): string {
		$names = function (array $nodes) {
			return implode(', ', array_map(function ($n) { return (string)$n->get('mgn_name'); }, $nodes));
		};
		if (!$plan['nodes']) {
			$text = 'No managed node can take a rollout right now.';
		} else {
			$text = 'Once the publish completes, the release is applied one node at a time, in this order: ' . $names($plan['nodes'])
				. '. The first upgrade that fails stops anything not yet started.';
		}
		foreach ($with_left_out ? $plan['left_out'] : array() as $lo) {
			$text .= ' Left out: ' . $lo['name'] . ' (' . $lo['reason'] . ').';
		}
		return $text;
	}

	/**
	 * The rollout a publish job asked for as it stands now: deploy_all_plan(),
	 * held to the nodes ticked when they were (deploy_stages).
	 *
	 * @param ManagedNode[]|null $candidates as deploy_all_plan()'s
	 */
	public static function plan_of_publish(array $params, ?array $candidates = null): array {
		$plan = self::deploy_all_plan($candidates);
		$chosen = $params['deploy_stages'] ?? null;
		if (is_array($chosen)) {
			$plan['nodes'] = array_values(array_filter($plan['nodes'], function ($n) use ($chosen) { return in_array((int)$n->key, $chosen, true); }));
		}
		return $plan;
	}

	/**
	 * Start the rollout of every completed deploy-all publish that has not had
	 * one yet. What the scheduled task calls each tick. Only this management
	 * node's own publishes count — a publish is a job of its own agent — and
	 * only those that finished within DEPLOY_ALL_WINDOW_HOURS.
	 */
	public static function start_pending_deploy_all() {
		// A release published here with a rollout asked for by its record
		// (a publish root carried out, which is no job of this site's agent).
		$from_record = self::start_requested_deploy() ? 1 : 0;
		$self = ManagedNode::self_node();
		if (!$self) {
			return $from_record;
		}
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare("SELECT mjb_management_job_id FROM mjb_management_jobs
			WHERE mjb_mgn_managed_node_id = ? AND mjb_job_type = 'publish_upgrade' AND mjb_status = 'completed'
			  AND mjb_delete_time IS NULL AND mjb_parameters->>'deploy_all' = 'true'
			  AND mjb_parameters->>'deploy_all_outcome' IS NULL
			  AND mjb_completed_time > now() AT TIME ZONE 'UTC' - make_interval(hours => ?)
			ORDER BY mjb_management_job_id");
		$q->execute(array((int)$self->key, self::DEPLOY_ALL_WINDOW_HOURS));
		$started = 0;
		foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
			if (self::deploy_all_for_publish(new ManagementJob((int)$id, TRUE))) {
				$started++;
			}
		}
		return $started + $from_record;
	}

	/** How far a rollout may go by a word: the first node in order alone, or all of them. */
	const STAGES_FIRST = 'first';
	const STAGES_ALL = 'all';

	/** The setting that holds the rollout asked for with a publish that is no job of this site's agent. */
	const REQUEST_SETTING = 'server_manager_deploy_requested';

	/** How long a rollout asked for with a publish waits for that publish: after this it is refused, not started late. */
	const REQUEST_WAIT_MINUTES = 60;

	/** Past this many nodes a publish form offers one box for all of them, not a box each. */
	const NODE_BOXES_MAX = 20;

	/**
	 * The nodes a posted publish form asks the release to be rolled out to:
	 * '' for none, 'all' (the one box of a long list), or the ids ticked,
	 * held to the plan's own nodes. Pure.
	 *
	 * @param array $plan deploy_all_plan()
	 * @return string|int[]
	 */
	public static function posted_nodes(array $post, array $plan) {
		if (!empty($post['deploy_all'])) {
			return self::STAGES_ALL;
		}
		$ids = array();
		foreach ($plan['nodes'] as $n) {
			if (!empty($post['deploy_node_' . (int)$n->key])) {
				$ids[] = (int)$n->key;
			}
		}
		// The ids, even when every box is ticked: a node left out when the
		// boxes were shown does not join because it became eligible since.
		return $ids ?: '';
	}

	/**
	 * A rollout choice as code passes it on: '' for none, 'all', 'first'
	 * (the first node in order alone) or a list of node ids. TRUE and any
	 * other non-empty value are 'all', what a recorded deploy_all with no
	 * nodes named has always meant. Pure.
	 *
	 * @return string|int[]
	 */
	public static function stages_of($deploy) {
		if (is_array($deploy)) {
			$ids = array_values(array_unique(array_filter(array_map('intval', $deploy), function ($id) { return $id > 0; })));
			return $ids ?: '';
		}
		if ($deploy === self::STAGES_FIRST) {
			return self::STAGES_FIRST;
		}
		return empty($deploy) ? '' : self::STAGES_ALL;
	}

	/**
	 * The boxes that say which nodes a publish is rolled out to, unticked,
	 * in rollout order: Select all and a box for each node, or, past
	 * NODE_BOXES_MAX nodes, one box for all of them. posted_nodes() reads them.
	 */
	public static function node_boxes($fw, array $plan): void {
		$left = '';
		foreach ($plan['left_out'] as $lo) {
			$left .= '<div class="small text-muted">Left out: ' . htmlspecialchars($lo['name']) . ' (' . htmlspecialchars($lo['reason']) . ')</div>';
		}
		if (!$plan['nodes']) {
			echo '<p class="small text-muted">No managed node can take a rollout right now, so this publishes and upgrades nothing.</p>' . $left;
			return;
		}
		$how = 'Ticked nodes are upgraded once the publish completes, one at a time in this order; the first upgrade that fails stops the rest. With none ticked the release is published and nothing is upgraded.';
		if (count($plan['nodes']) > self::NODE_BOXES_MAX) {
			$fw->checkboxinput('deploy_all', 'Publish to all nodes', array('checked' => false,
				'helptext' => count($plan['nodes']) . ' nodes. ' . $how));
			echo $left;
			return;
		}
		echo '<div class="svm-node-boxes" data-node-boxes>';
		$fw->checkboxinput('deploy_select_all', 'Select all', array('checked' => false));
		foreach ($plan['nodes'] as $n) {
			$fw->checkboxinput('deploy_node_' . (int)$n->key, (string)$n->get('mgn_name'), array('checked' => false));
		}
		echo '<div class="small text-muted mb-2">' . htmlspecialchars($how) . '</div>' . $left . '</div>';
		echo PageScript::src('plugins/server_manager/assets/js/publish-node-boxes.js');
	}

	/** The ids chosen that the plan no longer holds (disabled, removed, or refused since they were ticked). Pure. */
	public static function missing_from_plan(array $plan, $which): array {
		if (!is_array($which)) {
			return array();
		}
		$held = array_map(function ($n) { return (int)$n->key; }, $plan['nodes']);
		return array_values(array_diff($which, $held));
	}

	/**
	 * The node ids of each stage a plan's rollout runs: one node a stage, in
	 * the plan's order, for all of them, the first alone, or the ids chosen.
	 * Reads a node only to name one that is missing.
	 *
	 * @param array $plan deploy_all_plan()
	 * @param string|int[] $which stages_of()
	 * @return int[][]
	 * @throws StagedRolloutException when a node chosen by id is not in the plan: a rollout never goes on without a node chosen to go first
	 */
	public static function plan_stages(array $plan, $which): array {
		$missing = self::missing_from_plan($plan, $which);
		if ($missing) {
			$names = array();
			foreach ($missing as $id) {
				try {
					$names[] = (string)(new ManagedNode((int)$id, TRUE))->get('mgn_name');
				} catch (Exception $e) {
					$names[] = 'node #' . (int)$id;
				}
			}
			throw new StagedRolloutException(implode(', ', $names) . ' ' . (count($names) === 1 ? 'was' : 'were')
				. ' chosen for this rollout and can no longer take one, so nothing was started: a rollout does not go on to the nodes after one that was to go before them.');
		}
		$stages = array();
		// No choice is no node: never read as all of them.
		if ($which !== self::STAGES_ALL && $which !== self::STAGES_FIRST && !is_array($which)) {
			return $stages;
		}
		foreach ($plan['nodes'] as $n) {
			if (is_array($which) && !in_array((int)$n->key, $which, true)) {
				continue;
			}
			$stages[] = array((int)$n->key);
			if ($which === self::STAGES_FIRST) {
				break;
			}
		}
		return $stages;
	}

	/**
	 * Roll the published release out to the nodes chosen, with no publish.
	 *
	 * @throws StagedRolloutException naming what refused
	 */
	public static function start_plan($which, $user_id) {
		$plan = self::deploy_all_plan();
		if (!$plan['nodes']) {
			throw new StagedRolloutException('No managed node can take a rollout right now.');
		}
		return self::start_stages(self::plan_stages($plan, self::stages_of($which)), $user_id, array(), true);
	}

	/**
	 * Ask for a rollout of $version once it is published here: what a publish
	 * that root carries out (RootRequest publish_upgrade) records in place of
	 * the job parameters a publish of this site's own agent carries. One at a
	 * time: a newer ask replaces an older one.
	 *
	 * @param string $asked_by who asked: 'operator', or the management node that filed the publish
	 */
	public static function request_deploy(string $version, $which, $user_id, string $asked_by = 'operator'): void {
		if (!preg_match('/^\d+\.\d+\.\d+$/', $version)) {
			throw new StagedRolloutException('A rollout is asked for a release by its number.');
		}
		$stages = self::stages_of($which);
		if ($stages === '') {
			throw new StagedRolloutException('A rollout is asked for with the nodes it covers.');
		}
		Setting::put(self::REQUEST_SETTING, json_encode(array(
			'version'  => $version,
			'stages'   => $stages,
			'asked_at' => time(),
			'asked_by' => mb_substr($asked_by, 0, 255),
			'user_id'  => $user_id ? (int)$user_id : null,
		)));
	}

	/**
	 * Tie the rollout just asked for to the publish that carries it: the root
	 * request's id, so the ask ends with that publish if it fails. The ask is
	 * recorded first and the publish filed second, so a record that cannot be
	 * written leaves no publish filed.
	 */
	public static function request_deploy_publish(string $request_id): void {
		$request = self::deploy_request();
		if ($request !== null && !isset($request['outcome'])) {
			Setting::put(self::REQUEST_SETTING, json_encode(array('request_id' => $request_id) + $request));
		}
	}

	/** End the rollout just asked for: its publish could not be filed. */
	public static function request_deploy_withdraw(string $why): void {
		$request = self::deploy_request();
		if ($request !== null && !isset($request['outcome'])) {
			Setting::put(self::REQUEST_SETTING, json_encode($request + array('outcome' => 'refused', 'reason' => $why)));
		}
	}

	/** The rollout asked for with a publish, with what became of it; null when none was. */
	public static function deploy_request(): ?array {
		$r = json_decode((string)Globalvars::get_instance()->get_setting(self::REQUEST_SETTING), true);
		return is_array($r) && isset($r['version'], $r['asked_at']) ? $r : null;
	}

	/**
	 * What to do with a rollout asked for with a publish: 'start' once its
	 * release is the newest published here, 'wait' while it is not yet,
	 * 'refuse' (with why) once its own publish has failed, the wait is over
	 * or a newer release is published, 'done' when it already has an outcome.
	 * Pure.
	 *
	 * @param string $publish_state the state of the root request that carries its publish (RootRequest::status), '' when it has none
	 * @return array{0:string, 1:string} the verdict and, for refuse, the reason
	 */
	public static function request_verdict(array $request, string $published, bool $rollout_running, int $now, string $publish_state = ''): array {
		if (isset($request['outcome'])) {
			return array('done', '');
		}
		$version = (string)$request['version'];
		// Its own publish failed: a later publish of the same number is not the one this was asked with.
		if ($publish_state === 'failed') {
			return array('refuse', 'the publish it was asked with failed');
		}
		if ($published === $version) {
			return $rollout_running ? array('wait', '') : array('start', '');
		}
		if ($published !== '' && version_compare($published, $version, '>')) {
			return array('refuse', 'a newer release, ' . $published . ', is published here');
		}
		if ($now - (int)$request['asked_at'] > self::REQUEST_WAIT_MINUTES * 60) {
			return array('refuse', $version . ' was not published here within ' . self::REQUEST_WAIT_MINUTES . ' minutes of the ask');
		}
		return array('wait', '');
	}

	/** Start the rollout asked for with a publish, once that publish has landed. */
	public static function start_requested_deploy(): bool {
		if (self::deploy_request() === null || !self::lock()) {
			return false;
		}
		try {
			// Read under the lock: what is written back is this copy.
			$request = self::deploy_request();
			if ($request === null || isset($request['outcome'])) {
				return false;
			}
			$publish_state = !empty($request['request_id']) ? (string)RootRequest::status((string)$request['request_id'])['state'] : '';
			list($verdict, $why) = self::request_verdict($request, (string)self::published_release(), (bool)StagedRollout::running(), time(), $publish_state);
			if ($verdict === 'wait' || $verdict === 'done') {
				return false;
			}
			if ($verdict === 'start') {
				$plan = self::deploy_all_plan();
				if (!$plan['nodes'] && !$plan['left_out']) {
					// No node of its own: there is nothing to roll out, which is done, not refused.
					Setting::put(self::REQUEST_SETTING, json_encode($request + array('outcome' => 'empty')));
					return false;
				}
				try {
					$rollout = self::start_locked(self::plan_stages($plan, self::stages_of($request['stages'] ?? true)), $request['user_id'] ?? null, array(), true);
					Setting::put(self::REQUEST_SETTING, json_encode($request + array('outcome' => 'started',
						'rollout_id' => (int)$rollout->key, 'left_out' => count($plan['left_out']))));
					return true;
				} catch (StagedRolloutException $e) {
					$why = $plan['nodes'] ? $e->getMessage() : 'no managed node can take a rollout';
				}
			}
			Setting::put(self::REQUEST_SETTING, json_encode($request + array('outcome' => 'refused', 'reason' => $why,
				'left_out' => isset($plan) ? count($plan['left_out']) : 0)));
			return false;
		} finally {
			self::unlock();
		}
	}

	/**
	 * Start the rollout a completed deploy-all publish asked for, and write
	 * what became of it onto the publish job (deploy_all_outcome: started or
	 * refused, with the rollout, the nodes left out, or the reason). Waits —
	 * returns false and records nothing — while the publish has not completed
	 * or another rollout is running; the next tick tries again.
	 *
	 * @param ManagedNode[]|null $candidates passed to deploy_all_plan(); null is every node on record
	 * @return bool whether a rollout was started
	 */
	public static function deploy_all_for_publish(ManagementJob $job, ?array $candidates = null): bool {
		if (!self::lock()) {
			return false;
		}
		try {
			$job->load();
			$params = self::job_params($job);
			if (empty($params['deploy_all']) || isset($params['deploy_all_outcome'])
				|| (string)$job->get('mjb_status') !== 'completed') {
				return false;
			}
			if (StagedRollout::running()) {
				return false;
			}
			$version = (string)($params['version'] ?? '');
			$release = (string)self::published_release();
			if ($version === '' || $release !== $version) {
				self::record_deploy_all($job, $params, array('deploy_all_outcome' => 'refused',
					'deploy_all_reason' => 'the newest published release is ' . ($release ?: 'nothing')
						. ', not ' . ($version ?: 'the version this publish named') . ', so this publish is not what a node would apply'));
				return false;
			}
			$plan = self::deploy_all_plan($candidates);
			$key = function ($n) { return (int)$n->key; };
			$ids = array_map($key, $plan['nodes']);
			try {
				$rollout = self::start_locked(self::plan_stages($plan, self::stages_of($params['deploy_stages'] ?? true)),
					$job->get('mjb_created_by'), array(), true);
			} catch (StagedRolloutException $e) {
				self::record_deploy_all($job, $params, array('deploy_all_outcome' => 'refused',
					'deploy_all_reason' => $ids ? $e->getMessage() : 'no managed node can take a rollout',
					'deploy_all_left_out' => $plan['left_out']));
				return false;
			}
			self::record_deploy_all($job, $params, array('deploy_all_outcome' => 'started',
				'deploy_all_rollout_id' => (int)$rollout->key, 'deploy_all_left_out' => $plan['left_out']));
			return true;
		} finally {
			self::unlock();
		}
	}

	/** A job's recorded parameters, decoded. */
	public static function job_params($job): array {
		$params = $job->get('mjb_parameters');
		if (is_string($params)) {
			$params = json_decode($params, true);
		}
		return is_array($params) ? $params : array();
	}

	private static function record_deploy_all(ManagementJob $job, array $params, array $outcome) {
		$job->set('mjb_parameters', json_encode(array_merge($params, $outcome)));
		$job->save();
	}

	/** Stop now: an apply in flight finishes on its node; nothing further is queued. */
	public static function stop(StagedRollout $rollout, $user_id) {
		// Waits for a step in progress rather than racing it: a step saves the
		// whole row, and would write "running" back over a stop.
		DbConnector::without_time_limits(function () { // a step in progress may take minutes
			DbConnector::get_instance()->get_db_link()->query('SELECT pg_advisory_lock(' . self::LOCK_KEY . ')');
		});
		try {
			$rollout->load();
			self::stop_locked($rollout, $user_id);
		} finally {
			self::unlock();
		}
	}

	private static function stop_locked(StagedRollout $rollout, $user_id) {
		if (!$rollout->is_running()) {
			return;
		}
		$rollout->set('srl_status', StagedRollout::STATUS_STOPPED);
		$rollout->set('srl_stopped_by', $user_id ?: null);
		$rollout->set('srl_finish_time', gmdate('Y-m-d H:i:s'));
		$rollout->set_steps(self::skip_pending($rollout->steps()));
		$rollout->save();
	}

	/** Move every running rollout along. What the scheduled task calls. */
	public static function advance_all() {
		$moved = 0;
		foreach (new MultiStagedRollout(array('status' => StagedRollout::STATUS_RUNNING, 'deleted' => false)) as $r) {
			self::advance($r);
			$moved++;
		}
		return $moved;
	}

	/**
	 * A node posted a job's result: when the job is a rollout's, move that
	 * rollout on now instead of at the next task tick. Never throws; a rollout
	 * that cannot move here moves at the next tick.
	 */
	public static function job_finished(ManagementJob $job): void {
		try {
			$id = (int)(self::job_params($job)['staged_rollout_id'] ?? 0);
			if ($id <= 0) {
				return;
			}
			$rollout = new StagedRollout($id, TRUE);
			if ($rollout->key && !$rollout->get('srl_delete_time')) {
				self::advance($rollout);
			}
		} catch (Throwable $e) {
			error_log('StagedRolloutRunner: advancing on job #' . (int)$job->key . "'s result failed: " . $e->getMessage());
		}
	}

	/**
	 * Move a rollout as far as it can go now, under the lock: a stage that is
	 * done starts the next one in the same pass.
	 */
	public static function advance(StagedRollout $rollout) {
		if (!self::lock()) {
			return; // another mover is taking this step
		}
		try {
			$rollout->load();
			self::advance_locked($rollout);
		} finally {
			self::unlock();
		}
	}

	/** advance_stage() until the current stage has something to wait for. Each pass that goes on is one stage further. */
	private static function advance_locked(StagedRollout $rollout) {
		while (self::advance_stage($rollout)) {
			// The next stage starts now.
		}
	}

	/**
	 * One pass over the current stage: every step under way is moved (judged,
	 * or left waiting); then, while nothing has failed, a step not yet begun
	 * starts on each machine with none running; then the stage is done when
	 * every step passed, and the rollout when the last stage is. A failed step
	 * stops anything further from starting, and the rollout ends halted once
	 * no step of the stage is still running.
	 *
	 * @return bool whether the stage is done and another follows it
	 */
	private static function advance_stage(StagedRollout $rollout): bool {
		if (!$rollout->is_running()) {
			return false;
		}
		$steps = $rollout->steps();
		$stage = (int)$rollout->get('srl_position');
		$in_stage = array();
		$later = false;
		foreach ($steps as $i => $s) {
			$at = self::step_stage($s, $i);
			if ($at === $stage) {
				$in_stage[] = $i;
			} elseif ($at > $stage) {
				$later = true;
			}
		}
		if (!$in_stage) {
			self::finish($rollout, StagedRollout::STATUS_COMPLETED, null);
			return false;
		}

		$busy = array();
		foreach ($in_stage as $i) {
			if (self::passing_on($steps[$i]) && !self::halting($rollout)) {
				self::advance_step($rollout, $steps, $i);
				continue;
			}
			if (self::halting($rollout) && empty($steps[$i]['job_id'])) {
				continue; // its checks must not go on to an apply; ended below
			}
			if (self::under_way($steps[$i])) {
				self::advance_step($rollout, $steps, $i);
				if (self::under_way($steps[$i])) {
					$busy[self::step_machine($steps[$i])] = true;
				}
			}
		}
		foreach ($in_stage as $i) {
			if (self::halting($rollout)) {
				break;
			}
			$v = (string)$steps[$i]['verdict'];
			$begun = $v === 'pending' || ($v === 'running' && !self::under_way($steps[$i]) && !self::passing_on($steps[$i]));
			$machine = self::step_machine($steps[$i]);
			if (!$begun || isset($busy[$machine])) {
				continue;
			}
			self::advance_step($rollout, $steps, $i);
			if (self::under_way($steps[$i])) {
				$busy[$machine] = true;
			}
		}

		if (self::halting($rollout)) {
			// Only an apply on its node is waited for. A step without one is
			// over: nothing would ever queue it.
			$steps = self::skip_pending($steps);
			$rollout->set_steps($steps);
			$open = false;
			foreach ($in_stage as $i) {
				$open = $open || self::under_way($steps[$i]);
			}
			if ($open) {
				$rollout->save();
			} else {
				self::finish($rollout, StagedRollout::STATUS_HALTED, (string)$rollout->get('srl_halt_reason'));
			}
			return false;
		}
		$all_passed = true;
		foreach ($in_stage as $i) {
			$all_passed = $all_passed && in_array($steps[$i]['verdict'], array('passed', 'skipped'), true);
		}
		if (!$all_passed) {
			return false;
		}
		$rollout->set('srl_position', $stage + 1);
		$rollout->save();
		if (!$later) {
			self::finish($rollout, StagedRollout::STATUS_COMPLETED, null);
		}
		return $later;
	}

	/** A step's stage; a step recorded before stages existed is a stage of its own. */
	private static function step_stage(array $step, $index): int {
		return isset($step['stage']) ? (int)$step['stage'] : (int)$index;
	}

	/** The machine a step's apply loads; one recorded before stages carried none is its node's own. */
	private static function step_machine(array $step): string {
		return (string)($step['machine'] ?? ('node:' . (int)$step['node_id']));
	}

	/**
	 * Whether something of this step is running on its node: its readiness
	 * check, its page checks or its apply. A step held by a copy, or not yet
	 * begun, is not: it occupies no machine.
	 */
	private static function under_way(array $step): bool {
		return ($step['verdict'] ?? '') === 'running' && !self::passing_on($step)
			&& (!empty($step['job_id']) || !empty($step['preflight_job_id']) || !empty($step['probes_before']));
	}

	/**
	 * Whether a step's node has taken its apply and is now rolling the
	 * release out to its own nodes. Nothing of this rollout runs on its
	 * machine then, so it holds none, and a halt or a stop here does not
	 * wait for it: that rollout is the node's own and carries on there.
	 */
	private static function passing_on(array $step): bool {
		return ($step['verdict'] ?? '') === 'running' && !empty($step['pass_on_since']);
	}

	/** Whether a step has failed and the rollout is only waiting for the applies under way. */
	/**
	 * Why a rollout must not start another node: this plane serves a newer
	 * release than the one it was started for. A node's apply installs
	 * whatever is served (apply_update names no version), so carrying on
	 * would send that newer release to every node left, which was never
	 * chosen. Null when the served release is the rollout's own.
	 */
	public static function newer_release_served(StagedRollout $rollout): ?string {
		$release = (string)$rollout->get('srl_release');
		$served = DeploymentHelper::servedVersion() ?: LibraryFunctions::get_joinery_version();
		if (!preg_match('/^\d+\.\d+\.\d+$/', $release) || !preg_match('/^\d+\.\d+\.\d+$/', (string)$served)
				|| version_compare($served, $release, '<=')) {
			return null;
		}
		return $served . ' was published here after this rollout of ' . $release . ' started, and the nodes left would be '
			. 'given ' . $served . ' instead. Start a rollout of ' . $served . ' to send it to them.';
	}

	private static function halting(StagedRollout $rollout): bool {
		return $rollout->is_running() && (string)$rollout->get('srl_halt_reason') !== '';
	}

	/**
	 * Move one step along by at most one of: wait while a copy holds it, ask
	 * its node whether it can take an upgrade, render its pages before, queue
	 * its apply, judge the finished apply, render its pages after, pass it.
	 * A failure marks it failed (fail_step); the rollout is ended by
	 * advance_stage().
	 */
	private static function advance_step(StagedRollout $rollout, array &$steps, $pos) {
		$step = $steps[$pos];

		try {
			$node = new ManagedNode((int)$step['node_id'], TRUE);
		} catch (Exception $e) {
			$node = null;
		}
		if (!$node || !$node->key) {
			self::fail_step($rollout, $steps, $pos, 'the node no longer exists');
			return;
		}

		if (empty($step['job_id'])) {
			$newer = self::newer_release_served($rollout);
			if ($newer !== null) {
				if (!self::halting($rollout)) {
					$rollout->set('srl_halt_reason', $newer);
					$rollout->save();
				}
				return;
			}
			$held = self::copy_hold($node);
			if ($held !== null) {
				if (($steps[$pos]['reason'] ?? '') !== $held) {
					$steps[$pos]['verdict'] = 'running';
					$steps[$pos]['reason'] = $held;
					$rollout->set_steps($steps);
					$rollout->save();
				}
				return;
			}
			$passed_over = self::copy_skip($node) ?? self::silent_skip($rollout, $node, $steps, $pos);
			if ($passed_over !== null) {
				$steps[$pos]['verdict'] = 'skipped';
				$steps[$pos]['reason'] = $passed_over;
				$rollout->set_steps($steps);
				$rollout->save();
				return;
			}
			$why = self::node_refusal($node, (bool)$rollout->probe_pages());
			if ($why !== null) {
				self::fail_step($rollout, $steps, $pos, $why);
				return;
			}
			$pre = self::preflight($rollout, $node, $steps, $pos);
			if ($pre === 'wait') {
				return;
			}
			if ($pre !== null) {
				self::fail_step($rollout, $steps, $pos, $pre);
				return;
			}
			// The pages as they render before the apply: what the check after
			// it is measured against.
			$probe = self::probe_round($rollout, $node, $steps, $pos, 'probes_before');
			if ($probe === 'wait') {
				return;
			}
			if ($probe !== null) {
				self::fail_step($rollout, $steps, $pos, $probe);
				return;
			}
			try {
				$built = JobCommandBuilder::build_apply_update($node);
				$job = ManagementJob::createFromBuild($node->key, 'apply_update', $built,
					array('staged_rollout_id' => (int)$rollout->key), $rollout->get('srl_created_by'));
			} catch (Exception $e) {
				self::fail_step($rollout, $steps, $pos, 'the apply could not be queued: ' . $e->getMessage());
				return;
			}
			$steps[$pos]['job_id'] = (int)$job->key;
			$steps[$pos]['verdict'] = 'running';
			$steps[$pos]['reason'] = '';
			$rollout->set_steps($steps);
			$rollout->save();
			return;
		}

		try {
			$job = new ManagementJob((int)$step['job_id'], TRUE);
		} catch (Exception $e) {
			self::fail_step($rollout, $steps, $pos, 'its apply job is gone');
			return;
		}
		if (!in_array((string)$job->get('mjb_status'), JobResultProcessor::TERMINAL_STATUSES, true)) {
			// Still applying - or never claimed. A node that has not finished
			// in the budget halts the rollout by name rather than holding it
			// running for ever.
			$queued = strtotime((string)$job->get('mjb_create_time') . ' UTC');
			if ($queued && time() - $queued > self::APPLY_WAIT_MINUTES * 60) {
				self::fail_step($rollout, $steps, $pos, 'its apply has not finished in ' . self::APPLY_WAIT_MINUTES
					. ' minutes (status ' . $job->get('mjb_status') . '; is its agent claiming jobs?)');
			}
			return;
		}
		JobResultProcessor::process_if_due($job);
		$job->load();
		$skip = self::skip_reason($job);
		if ($skip !== null) {
			$steps[$pos]['verdict'] = 'skipped';
			$steps[$pos]['reason'] = mb_substr($skip, 0, 500);
			$rollout->set_steps($steps);
			$rollout->save();
			return;
		}
		$why = self::gate($job, (string)$rollout->get('srl_release'));
		if ($why !== null) {
			self::fail_step($rollout, $steps, $pos, $why);
			return;
		}
		// The same pages after the apply, held against how they rendered before.
		$probe = self::probe_round($rollout, $node, $steps, $pos, 'probes_after');
		if ($probe === 'wait') {
			return;
		}
		if ($probe !== null) {
			self::fail_step($rollout, $steps, $pos, $probe);
			return;
		}
		if ($rollout->probe_pages()) {
			$why = self::probe_verdict(self::probe_jobs($steps[$pos]['probes_before'] ?? array()),
				self::probe_jobs($steps[$pos]['probes_after'] ?? array()), $rollout->probe_pages());
			if ($why !== null) {
				self::fail_step($rollout, $steps, $pos, $why);
				return;
			}
		}
		if (!empty($steps[$pos]['pass_on'])) {
			$on = self::pass_on($rollout, $node, $steps, $pos);
			if ($on[0] === 'wait') {
				if (($steps[$pos]['reason'] ?? '') !== $on[1]) {
					$steps[$pos]['reason'] = $on[1];
					$rollout->set_steps($steps);
					$rollout->save();
				}
				return;
			}
			if ($on[0] === 'fail') {
				self::fail_step($rollout, $steps, $pos, 'applied, but ' . $on[1]);
				return;
			}
			$steps[$pos]['verdict'] = 'passed';
			$steps[$pos]['reason'] = $on[1];
			$rollout->set_steps($steps);
			$rollout->save();
			return;
		}
		$steps[$pos]['verdict'] = 'passed';
		$steps[$pos]['reason'] = '';
		$rollout->set_steps($steps);
		$rollout->save();
	}

	/** How long a management node's agent has to take up the words after its apply (it replaces itself from the release). */
	const PASS_ON_AGENT_MINUTES = 15;
	/** How long a management node has to take the ask to republish. */
	const PASS_ON_ASK_MINUTES = 15;
	/** How long it may say nothing readable, or that it has no rollout of the release, since it last said otherwise. */
	const PASS_ON_SILENT_MINUTES = 30;
	/**
	 * How often it is asked where its own rollout stands: every second tick. Short of 120, so that a tick a second
	 * early still asks.
	 */
	const PASS_ON_ASK_EVERY_SECONDS = 100;

	/**
	 * A management node in a rollout, after its apply proved good: it
	 * republishes the release there and rolls it out to its own nodes, and
	 * this step waits for that (specs/release_from_one_page.md WP4). The node
	 * files its own publish request (request_publish) and is then asked where
	 * its rollout stands (rollout_status) until it says completed or halted.
	 * A rollout running there is waited for without limit: it bounds itself.
	 *
	 * @return array{0:string, 1:string} 'pass', 'wait' or 'fail', and the sentence for it
	 */
	private static function pass_on(StagedRollout $rollout, ManagedNode $node, array &$steps, $pos): array {
		$release = (string)$rollout->get('srl_release');
		$by = $rollout->get('srl_created_by');
		$extra = array('staged_rollout_id' => (int)$rollout->key);
		$save = function () use ($rollout, &$steps) {
			$rollout->set_steps($steps);
			$rollout->save();
		};
		$now = time();

		// 1. The ask.
		if (empty($steps[$pos]['publish_job_id'])) {
			if (empty($steps[$pos]['pass_on_since'])) {
				$steps[$pos]['pass_on_since'] = $now;
				$save();
			}
			if (!JobCommandBuilder::has_primitive($node, 'request_publish') || !JobCommandBuilder::has_primitive($node, 'rollout_status')) {
				// Its agent replaces itself from the release it just took.
				return $now - (int)$steps[$pos]['pass_on_since'] > self::PASS_ON_AGENT_MINUTES * 60
					? array('fail', 'its agent cannot be asked to republish. ' . AgentVocabulary::needs_newer_agent_text($node, ['request_publish', 'rollout_status']))
					: array('wait', 'applied; waiting for its agent to update before asking it to republish');
			}
			try {
				$job = ManagementJob::createFromBuild($node->key, 'request_publish',
					JobCommandBuilder::build_request_publish($node, self::STAGES_ALL), $extra, $by);
			} catch (Exception $e) {
				return array('fail', 'it could not be asked to republish: ' . $e->getMessage());
			}
			$steps[$pos]['publish_job_id'] = (int)$job->key;
			$save();
			return array('wait', 'applied; asking it to republish the release there');
		}

		// 2. Whether it took the ask.
		if (empty($steps[$pos]['asked_at'])) {
			try {
				$job = new ManagementJob((int)$steps[$pos]['publish_job_id'], TRUE);
			} catch (Exception $e) {
				return array('fail', 'the ask to republish is gone');
			}
			$status = (string)$job->get('mjb_status');
			if (!in_array($status, JobResultProcessor::TERMINAL_STATUSES, true)) {
				$queued = strtotime((string)$job->get('mjb_create_time') . ' UTC');
				return ($queued && $now - $queued > self::PASS_ON_ASK_MINUTES * 60)
					? array('fail', 'it has not taken the ask to republish in ' . self::PASS_ON_ASK_MINUTES . ' minutes')
					: array('wait', 'applied; asking it to republish the release there');
			}
			JobResultProcessor::process_if_due($job);
			$job->load();
			$took = json_decode((string)$job->get('mjb_result'), true);
			if (!is_array($took) || empty($took['ok'])) {
				$words = array('writes_own_releases' => 'it writes its own releases', 'nothing_to_publish' => 'it does not run the release it received',
					'not_managed' => 'it says no other management node manages it', 'no_notes' => 'it could not read the release\'s notes from its upgrade source');
				$word = is_array($took) ? (string)($took['reason'] ?? '') : '';
				return array('fail', 'it refused to republish' . (isset($words[$word]) ? ': ' . $words[$word] : '') . ' (job #' . (int)$job->key . ')');
			}
			// A node past the rollout's release passed the apply gate; it passes on what it runs.
			if (!preg_match('/^\d+\.\d+\.\d+$/', (string)$took['version']) || version_compare((string)$took['version'], $release, '<')) {
				return array('fail', 'it republishes ' . ($took['version'] !== '' ? $took['version'] : 'an unnamed version') . ', not ' . $release . ' or later');
			}
			$steps[$pos]['pass_on_version'] = (string)$took['version'];
			$steps[$pos]['asked_at'] = $now;
			$save();
		}

		// 3. Where its own rollout stands.
		$release = (string)($steps[$pos]['pass_on_version'] ?? $release);
		$answer = array('read' => false);
		if (!empty($steps[$pos]['status_job_id'])) {
			try {
				$job = new ManagementJob((int)$steps[$pos]['status_job_id'], TRUE);
				if (!in_array((string)$job->get('mjb_status'), JobResultProcessor::TERMINAL_STATUSES, true)) {
					return array('wait', (string)($steps[$pos]['reason'] ?? '') ?: 'republishing; waiting to hear where its own rollout stands');
				}
				JobResultProcessor::process_if_due($job);
				$job->load();
				$read = json_decode((string)$job->get('mjb_result'), true);
				if ((string)$job->get('mjb_status') === 'completed' && is_array($read)) {
					$answer = $read;
					// Silence is counted from the last time the node said its rollout was asked for or under way.
					if (!empty($read['read']) && in_array($read['status'] ?? '', array('pending', 'running'), true)
							&& (int)($steps[$pos]['heard_job_id'] ?? 0) !== (int)$job->key) {
						$steps[$pos]['heard_job_id'] = (int)$job->key;
						$steps[$pos]['heard_at'] = $now;
						$save();
					}
				}
			} catch (Exception $e) {
				// Asked again below.
			}
		}
		$waited = $now - max((int)$steps[$pos]['asked_at'], (int)($steps[$pos]['heard_at'] ?? 0));
		$verdict = RolloutReport::step_verdict($answer + array('status' => 'none', 'passed' => 0, 'failed' => 0, 'skipped' => 0, 'left_out' => 0, 'reason' => ''),
			$waited, self::PASS_ON_SILENT_MINUTES * 60);
		if ($verdict[0] !== 'wait') {
			return $verdict;
		}
		if ($now - (int)($steps[$pos]['status_asked_at'] ?? 0) >= self::PASS_ON_ASK_EVERY_SECONDS) {
			try {
				$job = ManagementJob::createFromBuild($node->key, 'rollout_status',
					JobCommandBuilder::build_rollout_status($node, $release), $extra, $by);
				$steps[$pos]['status_job_id'] = (int)$job->key;
				$steps[$pos]['status_asked_at'] = $now;
				$save();
			} catch (Exception $e) {
				return array('fail', 'it could not be asked where its rollout stands: ' . $e->getMessage());
			}
		}
		return $verdict;
	}

	/**
	 * Ask a node whether an upgrade would stop before it started, before its
	 * apply is queued. Null: carry on and queue the apply (the node passed, or
	 * its agent has no readiness word and is applied as before). 'wait': the
	 * check is queued or still running, look again on the next tick. A string:
	 * the reason to halt at this node, with nothing yet changed on it.
	 */
	private static function preflight(StagedRollout $rollout, ManagedNode $node, array &$steps, $pos) {
		$step = $steps[$pos];
		if (!empty($step['preflight_passed']) || !JobCommandBuilder::has_primitive($node, 'upgrade_preflight')) {
			return null;
		}

		if (empty($step['preflight_job_id'])) {
			try {
				$built = JobCommandBuilder::build_upgrade_preflight($node);
				$job = ManagementJob::createFromBuild($node->key, 'upgrade_preflight', $built,
					array('staged_rollout_id' => (int)$rollout->key), $rollout->get('srl_created_by'));
			} catch (Exception $e) {
				return 'the readiness check could not be queued: ' . $e->getMessage();
			}
			$steps[$pos]['preflight_job_id'] = (int)$job->key;
			$steps[$pos]['verdict'] = 'running';
			$steps[$pos]['reason'] = 'checking it can take an upgrade';
			$rollout->set_steps($steps);
			$rollout->save();
			return 'wait';
		}

		try {
			$job = new ManagementJob((int)$step['preflight_job_id'], TRUE);
		} catch (Exception $e) {
			return 'its readiness check is gone';
		}
		if (!in_array((string)$job->get('mjb_status'), JobResultProcessor::TERMINAL_STATUSES, true)) {
			$queued = strtotime((string)$job->get('mjb_create_time') . ' UTC');
			if ($queued && time() - $queued > self::PREFLIGHT_WAIT_MINUTES * 60) {
				return 'its readiness check has not finished in ' . self::PREFLIGHT_WAIT_MINUTES
					. ' minutes (status ' . $job->get('mjb_status') . '; is its agent claiming jobs?)';
			}
			return 'wait';
		}
		JobResultProcessor::process_if_due($job);
		$job->load();
		$why = self::preflight_verdict($job);
		if ($why !== null) {
			return $why;
		}
		$steps[$pos]['preflight_passed'] = true;
		$steps[$pos]['reason'] = '';
		$rollout->set_steps($steps);
		$rollout->save();
		return null;
	}

	/**
	 * One round of a node's page checks ($round: probes_before or
	 * probes_after): queue a page_probe for each of the rollout's pages, then
	 * wait for all of them. Null: the round is done, or the rollout checks no
	 * pages. 'wait': look again on the next tick. A string: halt here. A
	 * probe that failed is not a halt by itself; probe_verdict() reads it.
	 */
	private static function probe_round(StagedRollout $rollout, ManagedNode $node, array &$steps, $pos, string $round) {
		$pages = $rollout->probe_pages();
		if (!$pages || !empty($steps[$pos][$round . '_done'])) {
			return null;
		}
		$when = ($round === 'probes_before') ? 'before' : 'after';
		if (empty($steps[$pos][$round])) {
			$ids = array();
			try {
				foreach ($pages as $p) {
					$built = JobCommandBuilder::build_page_probe($node, $p['page'], $p['viewer']);
					$job = ManagementJob::createFromBuild($node->key, 'page_probe', $built,
						array('staged_rollout_id' => (int)$rollout->key), $rollout->get('srl_created_by'));
					$ids[] = (int)$job->key;
				}
			} catch (Exception $e) {
				return 'its page checks could not be queued: ' . $e->getMessage();
			}
			$steps[$pos][$round] = $ids;
			$steps[$pos]['verdict'] = 'running';
			$steps[$pos]['reason'] = 'checking its pages ' . $when . ' the apply';
			$rollout->set_steps($steps);
			$rollout->save();
			return 'wait';
		}
		$oldest = null;
		foreach ($steps[$pos][$round] as $id) {
			try {
				$job = new ManagementJob((int)$id, TRUE);
			} catch (Exception $e) {
				return 'one of its page checks is gone';
			}
			if (!in_array((string)$job->get('mjb_status'), JobResultProcessor::TERMINAL_STATUSES, true)) {
				$queued = strtotime((string)$job->get('mjb_create_time') . ' UTC');
				$oldest = ($oldest === null) ? $queued : min($oldest, $queued);
				continue;
			}
			JobResultProcessor::process_if_due($job);
		}
		if ($oldest !== null) {
			if (time() - $oldest > self::PROBE_WAIT_MINUTES * 60) {
				return 'its page checks ' . $when . ' the apply have not finished in ' . self::PROBE_WAIT_MINUTES
					. ' minutes (is its agent claiming jobs?)';
			}
			return 'wait';
		}
		$steps[$pos][$round . '_done'] = true;
		$steps[$pos]['reason'] = '';
		$rollout->set_steps($steps);
		$rollout->save();
		return null;
	}

	/** Job ids to the jobs they name, loaded; a gone job is left out. */
	private static function probe_jobs(array $ids): array {
		$jobs = array();
		foreach ($ids as $id) {
			try {
				$jobs[] = new ManagementJob((int)$id, TRUE);
			} catch (Exception $e) {
				// Gone: probe_verdict reads it as no check.
			}
		}
		return $jobs;
	}

	/**
	 * The page gate: null when no page got worse with the apply, else why.
	 * A page worse after is one that answers an error status (400 or more, or
	 * none) it did not answer before, raises more PHP errors than it did, or
	 * fails to load an asset it loaded. A page the node could not render after
	 * the apply halts too; one it could not render before has nothing to be
	 * held against, so after must be clean on its own. Public so the test can
	 * hold it to those rules.
	 *
	 * @param ManagementJob[] $before page_probe jobs, in any order
	 * @param ManagementJob[] $after  page_probe jobs, in any order
	 * @param array<int, array{page: string, viewer: string}> $pages
	 */
	public static function probe_verdict(array $before, array $after, array $pages) {
		$read = function (array $jobs) {
			$by = array();
			foreach ($jobs as $job) {
				$r = json_decode((string)$job->get('mjb_result'), true);
				if ((string)$job->get('mjb_status') === 'completed' && is_array($r) && !empty($r['read'])) {
					$by[($r['viewer'] ?? '') . ' ' . ($r['page'] ?? '')] = $r;
				}
			}
			return $by;
		};
		$b = $read($before);
		$a = $read($after);
		$errors = function ($r) {
			$n = 0;
			foreach ((array)($r['warnings'] ?? array()) as $w) {
				if (is_array($w) && ($w['type'] ?? '') === 'error') { $n++; }
			}
			return $n;
		};
		$bad = function ($status) { return !is_int($status) || $status <= 0 || $status >= 400; };
		foreach ($pages as $p) {
			$key = $p['viewer'] . ' ' . $p['page'];
			$label = $p['page'] . ' (as ' . $p['viewer'] . ')';
			if (!isset($a[$key])) {
				return 'its page check of ' . $label . ' after the apply did not run, so the apply cannot be judged by it';
			}
			$after_r = $a[$key];
			$before_r = $b[$key] ?? null;
			if ($bad($after_r['status'] ?? null) && ($before_r === null || !$bad($before_r['status'] ?? null))) {
				return $label . ' answers ' . (int)($after_r['status'] ?? 0)
					. ($before_r !== null ? ' after the apply; it answered ' . (int)$before_r['status'] . ' before' : ' after the apply');
			}
			$errs_after = $errors($after_r);
			$errs_before = ($before_r !== null) ? $errors($before_r) : 0;
			if ($errs_after > $errs_before) {
				return $label . ' raises ' . $errs_after . ' PHP error' . ($errs_after === 1 ? '' : 's')
					. ' after the apply (' . $errs_before . ' before)';
			}
			$assets_before = array();
			foreach ((array)($before_r['failed_assets'] ?? array()) as $fa) {
				if (is_array($fa)) { $assets_before[(string)($fa['path'] ?? '')] = true; }
			}
			$new_assets = array();
			foreach ((array)($after_r['failed_assets'] ?? array()) as $fa) {
				if (is_array($fa) && !isset($assets_before[(string)($fa['path'] ?? '')])) { $new_assets[] = (string)$fa['path']; }
			}
			if ($new_assets || (int)($after_r['failed_assets_unnamed'] ?? 0) > (int)($before_r['failed_assets_unnamed'] ?? 0)) {
				return $label . ' fails to load ' . ($new_assets ? implode(', ', array_slice($new_assets, 0, 5)) : 'assets')
					. ' after the apply';
			}
		}
		return null;
	}

	/**
	 * The verdict on a finished readiness check: null when every check passed,
	 * else why the node cannot take an upgrade yet. Public so the test holds it
	 * to the checks the agent reports.
	 */
	public static function preflight_verdict($job) {
		if ((string)$job->get('mjb_status') !== 'completed') {
			$err = trim((string)$job->get('mjb_error_message'));
			return 'its readiness check ' . $job->get('mjb_status') . ($err !== '' ? ': ' . $err : '');
		}
		$result = json_decode((string)$job->get('mjb_result'), true);
		if (!is_array($result) || empty($result['read'])) {
			return 'the node sent no readable readiness answer, so it cannot be judged';
		}
		if (!empty($result['ok'])) {
			return null;
		}
		$failing = array();
		foreach ((array)($result['checks'] ?? array()) as $c) {
			if (is_array($c) && empty($c['ok'])) {
				$failing[] = ($c['check'] ?? '?') . ': ' . ($c['reason'] ?? '');
			}
		}
		return 'it cannot take an upgrade yet (' . ($failing ? implode('; ', $failing) : 'a check failed') . '); nothing has been changed on it';
	}

	/**
	 * Why a node's apply is skipped rather than judged: the node is set to
	 * upgrade from another site than this management node, so it was offered
	 * the version it runs. That is the site's setting to change, not a failed
	 * upgrade, and the rollout carries on past it. Null for any other apply.
	 */
	public static function skip_reason($job): ?string {
		if ((string)$job->get('mjb_status') !== 'completed') {
			return null;
		}
		$result = json_decode((string)$job->get('mjb_result'), true);
		$source = is_array($result) ? trim((string)($result['source_elsewhere'] ?? '')) : '';
		if ($source === '') {
			return null;
		}
		$why = trim((string)$job->get('mjb_error_message'));
		return $why !== '' ? $why : 'it upgrades from ' . $source . ', not from this management node';
	}

	/**
	 * The gate between nodes: null when the apply proved good, else why not.
	 * Public so the test can hold it to the spec's four conditions.
	 */
	public static function gate($job, $release) {
		if ((string)$job->get('mjb_status') !== 'completed') {
			$err = trim((string)$job->get('mjb_error_message'));
			// The node's agent refused to run the upgrade script: a different
			// problem from an upgrade that ran and failed, with a different
			// remedy, so it is named.
			$trust = NodeMonitorHealth::classify_script_trust($err);
			if ($trust === 'untrusted_file') {
				$file = NodeMonitorHealth::refused_path($err);
				return 'the node refused to run its upgrade: ' . ($file !== '' ? $file : 'a deployment file')
					. ' on the node is not the file the installed release signed. Another release will not fix it;'
					. ' that file has to be put back to the installed release\'s version on the node, then the rollout started again';
			}
			if ($trust === 'untrusted_manifest') {
				$err .= ' (the node\'s release manifest cannot be used; its agent fetches a good one from this management node, so check the node\'s trust state before starting again)';
			}
			return 'the apply job ' . $job->get('mjb_status') . ($err !== '' ? ': ' . $err : '');
		}
		$result = json_decode((string)$job->get('mjb_result'), true);
		$apply = is_array($result) ? ($result['apply'] ?? null) : null;
		if (!is_array($apply)) {
			return 'the node sent no structured apply result, so the apply cannot be judged';
		}
		if (!empty($apply['rolled_back']['rolled_back'])) {
			return 'it rolled back at ' . ($apply['rolled_back']['step'] ?? 'an unnamed step')
				. (!empty($apply['rolled_back']['schema_ahead_of_code']) ? ', leaving the schema ahead of the code' : '');
		}
		if (($apply['outcome'] ?? '') !== 'completed') {
			return 'the apply did not complete';
		}
		if (($apply['deploy_tier']['verdict'] ?? '') !== 'passed') {
			$failed = (array)($apply['deploy_tier']['failed_tests'] ?? array());
			return 'the deploy tier ' . ($apply['deploy_tier']['verdict'] ?? 'did not run')
				. ($failed ? ' (' . implode(', ', $failed) . ')' : '');
		}
		// A node upgrades from the source IT is configured with (apply_update takes
		// no version), so one that follows a newer source - the developers site
		// follows dev - legitimately lands past the release this rollout offers.
		// That is a good apply; only a node short of the release, or one that
		// reports none, is not.
		$after = $apply['version_after'] ?? null;
		if (!is_string($after) || !preg_match('/^\d+\.\d+\.\d+$/', $after) || version_compare($after, $release, '<')) {
			return 'it reports version ' . ($after ?? 'unknown') . ', not ' . $release . ' or later';
		}
		return null;
	}

	/**
	 * Every step whose apply was not queued, marked skipped: the rollout will
	 * not reach it. That is a step not begun, one a copy held, and one whose
	 * readiness or page checks are still out. Those checks only read; the
	 * jobs are left to finish or lapse on the node, and nothing takes their
	 * answer up, so none leads to an apply.
	 */
	private static function skip_pending(array $steps): array {
		foreach ($steps as $i => $s) {
			$v = $s['verdict'] ?? '';
			if (self::passing_on($s)) {
				$steps[$i]['reason'] = 'applied; its own rollout carries on there and was not waited for (stop it on that node)';
			} elseif ($v === 'running' && empty($s['job_id'])) {
				if (self::under_way($s)) {
					$steps[$i]['reason'] = 'the rollout ended during its checks; nothing was changed on it';
				}
			} elseif ($v !== 'pending') {
				continue;
			}
			$steps[$i]['verdict'] = 'skipped';
		}
		return $steps;
	}

	/**
	 * Mark a step failed. The first failure is the rollout's halt reason, and
	 * from then on nothing further starts; advance_stage() ends the rollout
	 * once no step is still running.
	 */
	private static function fail_step(StagedRollout $rollout, array &$steps, $pos, $why) {
		$steps[$pos]['verdict'] = 'failed';
		$steps[$pos]['reason'] = mb_substr((string)$why, 0, 500);
		$rollout->set_steps($steps);
		if (!self::halting($rollout)) {
			$rollout->set('srl_halt_reason', mb_substr(($steps[$pos]['name'] ?? ('node #' . $steps[$pos]['node_id'])) . ': ' . $why, 0, 1000));
		}
		$rollout->save();
	}

	private static function finish(StagedRollout $rollout, $status, $reason) {
		$rollout->set('srl_status', $status);
		$rollout->set('srl_halt_reason', $reason !== null ? mb_substr((string)$reason, 0, 1000) : null);
		$rollout->set('srl_finish_time', gmdate('Y-m-d H:i:s'));
		$rollout->save();
	}
}
