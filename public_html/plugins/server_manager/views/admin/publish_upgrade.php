<?php
/** @joinery-admin class=config */
/**
 * Server Manager — Upgrades
 * URL: /admin/server_manager/publish_upgrade
 *
 * One page for a release from publish to every node: the release and any
 * rollout under way at the top, with Publish and roll out (the notes drafted
 * by ReleaseNotesDrafter, then the publish with Deploy to all managed nodes);
 * under Options, the publish form itself (notes, version, deploy or not) and
 * a rollout in an order given by hand; recent rollouts; the upgrade history.
 * /admin/server_manager/rollouts sends here.
 *
 * A publish is a job of this management node's OWN agent: the plane pairs to
 * itself, and the form dispatches the publish_upgrade primitive to that node.
 * There is no plane-local queue and no other transport — the signing key is
 * root-only, and the root agent is its one reader.
 *
 * @version 1.31 - how far a publish is rolled out is two unticked boxes, one per stage, named by their nodes; the
 *                published release is rolled out in the usual stages with no publish (start_plan); a site that
 *                republishes publishes with the notes the release came with and may ask for its rollout
 *                (specs/release_from_one_page.md WP2, WP3)
 * @version 1.30 - a site managed elsewhere that does not run the release it received says it has nothing to publish,
 *                and why (DeploymentHelper::publishes())
 * @version 1.29 - a site managed elsewhere that republishes what it received publishes here again: the form asks
 *                root (RootRequest kind publish_upgrade) and shows that run; its management node upgrades it
 *                but does not publish for it
 * @version 1.28 - a rollout does not republish a site managed elsewhere, so the advice no longer says it does
 * @version 1.27 - a site managed elsewhere links to that management node's Server Manager, and is told a rollout
 *                there republishes it
 * @version 1.26 - an edited publisher no longer sends the operator to a shell when this node's agent runs
 *                the signed copy of it (agent 1.143.0, signed_copy.go)
 * @version 1.25 - a site whose agent answers to another management node is told to publish from there, even
 *                when it keeps an old record of itself (found live: getjoinery after the handover to dev was told
 *                to publish from a shell)
 * @version 1.24 - a release that changes agent words publishes like any other: no list of unproven words, no
 *                Publish these without a live run box, and Publish and roll out is offered for it
 * @version 1.23 - the Staged rollout page is merged in: the rollout under way and Stop, the hand-ordered rollout
 *                under Options, recent rollouts; Publish and roll out drafts the notes and publishes with
 *                Deploy to all managed nodes in one press
 * @version 1.22 - when a publish has to run from a shell, the page still writes its notes (Auto-notes) and
 *                hands over the whole command with them in it, ready to copy
 * @version 1.21 - the publish job is created by ApplyAndPublish::createPublishJob(): a second press while one runs is refused
 * @version 1.20 - saved messages are shown once, by the admin header (they were shown twice)
 * @version 1.19 - a site that does not publish (SmPublishing) sees only the sentence saying so, and its POSTs do nothing
 * @version 1.18 - the archives on disk are counted whole: the releases this management node applied, which
 *                carry no release record here, are counted beside the published ones and said
 * @version 1.17 - a site that republishes is offered Apply and publish while its upgrade source offers a newer
 *                release, and no Republish of a version it has already published (the publisher refuses it):
 *                the button that made getjoinery's 0.8.538 publish fail as 'Version 0.8.537 already exists'
 * @version 1.16 - Deploy to all managed nodes is described by StagedRolloutRunner::deploy_all_description (its two stages)
 * @version 1.15 - the changed agent words with no recorded run on a real machine are listed, and a publish of them
 *                needs the Publish these without a live run box (AgentLiveProofs; fleet_security_patching WP7, Q5)
 * @version 1.14 - the Auto-notes button comes from ReleaseNotesDrafter::buttonHtml(), shared with the node page
 * @version 1.13 - Auto-notes: a button drafts the release notes with joinery_ai (ReleaseNotesDrafter)
 * @version 1.12 - the form is not offered while the core or agent repository has uncommitted work, with the files named;
 *                a post that gets past it is refused the same way
 * @version 1.11 - "Deploy to all managed nodes": the publish job carries deploy_all, and once it completes a
 *                 staged rollout of the release starts over every eligible node (StagedRolloutRunner)
 * @version 1.10 - the page checks the publisher script against the signed release manifest before
 *                 offering the form: the agent runs only files that match the release, and the one
 *                 file a publish cannot sign for itself ahead of time is publish_upgrade.php, so an
 *                 edit to it means one publish from a shell under sudo (agent_local_queue_retirement.md, G1)
 * @version 1.9 - a site that is another management node's node says so, naming that node from its
 *                own agent's credential: its releases are a node action there
 *                (specs/publish_as_node_action.md)
 * @version 1.8.1 - the no-self-node advice leads with the Management Node page, which files the join
 *                  with no shell; the CLI form is the aside
 * @version 1.8 - publishing dispatches to the plane's own node (ManagedNode::self_node()) as the
 *                publish_upgrade primitive; the page says what to do when there is no such node
 *                or its agent is too old (specs/agent_local_queue_retirement.md, G1)
 * @version 1.7
 */
require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('data/upgrades_class.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/data/management_jobs_class.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/data/managed_nodes_class.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/JobCommandBuilder.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/UpgradeRetention.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/SmAdminCsrf.php'));

// Opens at 8 (its header); deleting a release or pruning archives needs 10 (Q8).
$session = SessionControl::get_instance();
$session->set_return();
SmActionLevels::refuse_post('publish_upgrade', $session, '/admin/server_manager/publish_upgrade');
// A site that does not publish has no releases to list, keep or delete here.
if (!SmPublishing::enabled()) {
	SmPublishing::render_off_page($session, 'Upgrades');
	return;
}

$page_regex = '/\/admin\/server_manager/';
$static_dir = dirname(PathHelper::getIncludePath('')) . '/static_files';
// getIncludePath('') returns public_html/; its dirname is the site root
$archive_dir = rtrim($static_dir, '/');

// ── Delete upgrade ──
if ($_POST && ($_POST['action'] ?? '') === 'delete_upgrade') {
	if (!SmAdminCsrf::valid()) { header('Location: /admin/server_manager/publish_upgrade'); exit; }
	$delete_id = intval($_POST['upgrade_id'] ?? 0);
	if ($delete_id) {
		try {
			$u = new Upgrade($delete_id, TRUE);
			if ($u->key) {
				$archive_filename = $u->get('upg_name');
				$archive_path = $archive_dir . '/' . $archive_filename;
				if (file_exists($archive_path)) {
					@unlink($archive_path);
				}
				$version_string = $u->get('upg_major_version') . '.' . $u->get('upg_minor_version') . '.' . $u->get('upg_patch_version');
				$u->permanent_delete();
				$session->save_message(new DisplayMessage(
					"Upgrade $version_string deleted.", 'Success', $page_regex,
					DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
				));
			}
		} catch (Exception $e) {
			$session->save_message(new DisplayMessage(
				'Delete failed: ' . $e->getMessage(), 'Error', $page_regex,
				DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
			));
		}
	}
	header('Location: /admin/server_manager/publish_upgrade');
	exit;
}

// ── Toggle Keep (exempt a release from retention pruning) ──
if ($_POST && ($_POST['action'] ?? '') === 'toggle_keep') {
	if (!SmAdminCsrf::valid()) { header('Location: /admin/server_manager/publish_upgrade'); exit; }
	$keep_id = intval($_POST['upgrade_id'] ?? 0);
	if ($keep_id) {
		try {
			$u = new Upgrade($keep_id, TRUE);
			if ($u->key) {
				$now_kept = !$u->get('upg_keep');
				$u->set('upg_keep', $now_kept);
				$u->save();
				$version_string = UpgradeRetention::versionString($u);
				$session->save_message(new DisplayMessage(
					$now_kept
						? "Upgrade $version_string will be kept — retention will not remove its archive."
						: "Upgrade $version_string is no longer pinned; retention may remove its archive.",
					'Success', $page_regex,
					DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
				));
			}
		} catch (Exception $e) {
			$session->save_message(new DisplayMessage(
				'Could not update: ' . $e->getMessage(), 'Error', $page_regex,
				DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
			));
		}
	}
	header('Location: /admin/server_manager/publish_upgrade');
	exit;
}

// ── Reclaim old archives now ──
if ($_POST && ($_POST['action'] ?? '') === 'prune_archives') {
	if (!SmAdminCsrf::valid()) { header('Location: /admin/server_manager/publish_upgrade'); exit; }
	try {
		$report = UpgradeRetention::prune();
		if ($report['keep_count'] === 0) {
			$msg = 'Retention is set to keep all archives; nothing removed.';
		} elseif (empty($report['removed'])) {
			$msg = 'Nothing to reclaim — every archive on disk is protected.';
		} else {
			$msg = 'Reclaimed ' . UpgradeRetention::formatBytes($report['bytes']) . ' from '
				. count($report['removed']) . ' archive(s). Release history kept.';
		}
		if (!empty($report['failed'])) {
			$msg .= ' Could not remove: ' . implode(', ', $report['failed']) . '.';
		}
		$session->save_message(new DisplayMessage(
			$msg, 'Retention', $page_regex,
			DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
		));
	} catch (Exception $e) {
		$session->save_message(new DisplayMessage(
			'Retention aborted: ' . $e->getMessage(), 'Error', $page_regex,
			DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
		));
	}
	header('Location: /admin/server_manager/publish_upgrade');
	exit;
}

// ── A rollout (the Staged rollout page's own actions) ──
if ($_POST && in_array($_POST['action'] ?? '', ['start_rollout', 'start_plan', 'stop_rollout'], true)) {
	if (!SmAdminCsrf::valid()) { header('Location: /admin/server_manager/publish_upgrade'); exit; }
	$flash = function ($text, $is_error) use ($session, $page_regex) {
		$session->save_message(new DisplayMessage($text, $is_error ? 'Error' : 'Rollout', $page_regex,
			$is_error ? DisplayMessage::MESSAGE_ERROR : DisplayMessage::MESSAGE_ANNOUNCEMENT,
			DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
	};
	if ($_POST['action'] === 'start_plan') {
		try {
			$which = ($_POST['stages'] ?? '') === StagedRolloutRunner::STAGES_FIRST ? StagedRolloutRunner::STAGES_FIRST : StagedRolloutRunner::STAGES_ALL;
			$r = StagedRolloutRunner::start_plan($which, $session->get_user_id());
			$flash('Rollout of ' . $r->get('srl_release') . ' started across ' . count($r->steps()) . ' node(s).', false);
		} catch (StagedRolloutException $e) {
			$flash($e->getMessage(), true);
		}
	} elseif ($_POST['action'] === 'start_rollout') {
		// Each node's position is a number; blank leaves it out. Ties keep the
		// order the list shows.
		$order = array();
		foreach ($_POST as $k => $v) {
			if (preg_match('/^order_(\d+)$/', $k, $m) && trim((string)$v) !== '' && ctype_digit(trim((string)$v))) {
				$order[] = array((int)trim((string)$v), (int)$m[1]);
			}
		}
		usort($order, function ($a, $b) { return $a[0] <=> $b[0]; });
		try {
			$pages = StagedRolloutRunner::parse_probe_pages((string)($_POST['probe_pages'] ?? ''));
			$r = StagedRolloutRunner::start(array_column($order, 1), $session->get_user_id(), $pages);
			$flash('Rollout of ' . $r->get('srl_release') . ' started across ' . count($r->steps()) . ' node(s)'
				. ($pages ? ', checking ' . count($pages) . ' page(s) on each' : '') . '.', false);
		} catch (StagedRolloutException $e) {
			$flash($e->getMessage(), true);
		}
	} else {
		$running = StagedRollout::running();
		if ($running && (int)$running->key === (int)($_POST['rollout_id'] ?? 0)) {
			StagedRolloutRunner::stop($running, $session->get_user_id());
			$flash('Rollout stopped. An apply already running on a node finishes; nothing further is queued.', false);
		}
	}
	header('Location: /admin/server_manager/publish_upgrade');
	exit;
}

// ── Publish upgrade ──
if ($_POST && ($_POST['action'] ?? '') === 'publish_upgrade') {
	if (!SmAdminCsrf::valid()) { header('Location: /admin/server_manager/publish_upgrade'); exit; }
	$release_notes = trim($_POST['release_notes'] ?? '');
	$params = ['release_notes' => $release_notes];
	if (isset($_POST['version_major'], $_POST['version_minor'], $_POST['version_patch'])
		&& $_POST['version_major'] !== '' && $_POST['version_minor'] !== '' && $_POST['version_patch'] !== '') {
		$params['major'] = intval($_POST['version_major']);
		$params['minor'] = intval($_POST['version_minor']);
		$params['patch'] = intval($_POST['version_patch']);
	}
	// Which stages the release is rolled out to once it is published: none,
	// the first (the nodes marked Test releases here first), or both. Recorded
	// on the job, never sent to the node: the plane starts the rollout itself.
	$deploy_stages = StagedRolloutRunner::posted_stages($_POST);
	if ($deploy_stages === null) {
		$session->save_message(new DisplayMessage('The second stage follows the first: tick the first box too, or neither.',
			'Cannot publish', $page_regex, DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
		header('Location: /admin/server_manager/publish_upgrade');
		exit;
	}
	if ($deploy_stages !== '') {
		$params['deploy_all'] = true;
		$params['deploy_stages'] = $deploy_stages;
	}
	if (publish_by_root_request()) {
		// Managed elsewhere, so its agent takes no job from here: root
		// republishes what this site runs (RootRequest kind publish_upgrade).
		// With no notes written, the release's own, as it came.
		try {
			$running_version = LibraryFunctions::get_joinery_version();
			if (ApplyAndPublish::publishedHere($running_version)) {
				throw new Exception($running_version . ' is already published here.');
			}
			if ($release_notes === '') {
				$release_notes = ReleaseNotesDrafter::upstreamNotes(JobCommandBuilder::PUBLISH_NOTES_MAX_BYTES);
			}
			JobCommandBuilder::assert_publish_notes_fit($release_notes);
			// Root's publish is no job of this site's agent, so the rollout
			// that follows it is asked for by record: written first, so a
			// record that cannot be written leaves no publish filed, and
			// tied to the request, so it ends with a publish that fails.
			if ($deploy_stages !== '') {
				StagedRolloutRunner::request_deploy($running_version, $deploy_stages, $session->get_user_id());
			}
			try {
				$request_id = RootRequest::submit('publish_upgrade', array('notes' => $release_notes), (int)$session->get_user_id());
			} catch (Throwable $e) {
				if ($deploy_stages !== '') {
					StagedRolloutRunner::request_deploy_withdraw('its publish could not be filed');
				}
				throw $e;
			}
			if ($deploy_stages !== '') {
				StagedRolloutRunner::request_deploy_publish($request_id);
			}
		} catch (Throwable $e) {
			$session->save_message(new DisplayMessage($e->getMessage(), 'Cannot publish', $page_regex,
				DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
			header('Location: /admin/server_manager/publish_upgrade');
			exit;
		}
		header('Location: /admin/server_manager/publish_upgrade?request=' . urlencode($request_id));
		exit;
	}
	if ($release_notes) {
		$self = ManagedNode::self_node();
		try {
			if (!$self) {
				throw new Exception(publish_self_pairing_advice());
			}
			// Apply what the upgrade source offers, then publish it: the node
			// page's request, made for this site's own node.
			if (isset($_POST['btn_apply_and_publish'])) {
				$job = ApplyAndPublish::request($self, $release_notes, trim((string)($_POST['apply_target'] ?? '')),
					$deploy_stages, $session->get_user_id());
				header('Location: /admin/server_manager/job_detail?job_id=' . $job->key);
				exit;
			}
			$running = LibraryFunctions::get_joinery_version();
			if (!DeploymentHelper::mayMintReleaseVersion() && ApplyAndPublish::publishedHere($running)) {
				throw new Exception($running . ' is already published here, and a site that republishes what it '
					. 'received has no other number to publish. Use Apply and publish to bring in the newer release.');
			}
			if (($blocked = AgentDistPublisher::uncommittedAdvice()['lines'])) {
				throw new Exception('Commit and push first. ' . implode(' ', $blocked));
			}
			$built = JobCommandBuilder::build_publish_upgrade($self, $params);
			$job = ApplyAndPublish::createPublishJob($self, $built, $params, $session->get_user_id());
		} catch (Exception $e) {
			$session->save_message(new DisplayMessage(
				$e->getMessage(), 'Cannot publish', $page_regex,
				DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
			));
			header('Location: /admin/server_manager/publish_upgrade');
			exit;
		}
		header('Location: /admin/server_manager/job_detail?job_id=' . $job->key);
		exit;
	}
}

/** The address of the management node that manages this site, when that is another site; null otherwise. */
function publish_managed_elsewhere_by() {
	// One reader answers "managed by another node" for the page and the publisher.
	return DeploymentHelper::managerHost() !== '' ? ManagedNode::managed_by() : null;
}

/**
 * Whether a publish here is a root request rather than a job of this site's
 * own agent: the site is managed by another management node, whose jobs are
 * the only ones its agent takes, and it republishes what it received, so
 * root signs no new code (RootRequest::KINDS). A management node upgrades a
 * site; publishing what the site serves stays the site's own act.
 */
function publish_by_root_request(): bool {
	return publish_managed_elsewhere_by() !== null && DeploymentHelper::publishes() === DeploymentHelper::PUBLISHES_RECEIVED;
}

/**
 * What an operator does when this management node has no record of itself.
 * Publishing runs on this machine's own agent, so the plane has to be a node
 * of itself first — unless it is already a node of ANOTHER management node,
 * in which case that node publishes it, from its node detail page, and this
 * page says which one. One agent holds one credential; a site cannot be its
 * own node and someone else's.
 */
function publish_self_pairing_advice() {
	$own_url = rtrim((string)LibraryFunctions::get_absolute_url(), '/');
	$manager = ManagedNode::managed_by();
	if ($manager !== null && ($nothing = DeploymentHelper::nothingToPublishText()) !== '') {
		return htmlspecialchars($nothing) . ' <a href="' . htmlspecialchars(rtrim($manager, '/') . '/admin/server_manager', ENT_QUOTES)
			. '">Its Server Manager</a>.';
	}
	if ($manager !== null) {
		$dashboard = htmlspecialchars(rtrim($manager, '/') . '/admin/server_manager', ENT_QUOTES);
		return 'This site is managed by <a href="' . $dashboard . '">' . htmlspecialchars($manager) . '</a>, so its '
			. 'agent takes jobs only from there, and it writes its own releases, which only its own agent may '
			. 'sign. A site that republishes what it received publishes from this page; one that writes its '
			. 'own releases publishes while it is a node of itself.';
	}
	return 'This management node has no record of itself, and a publish runs as a job of this '
		. 'machine\'s own agent. Connect this site to itself: on the Management Node page '
		. '(/admin/admin_management_node) enter ' . $own_url . ' and connect, then approve the request '
		. 'at the top of the Server Manager dashboard. No shell is needed. (The same ask from a shell '
		. 'is: sudo /usr/local/bin/joinery-agent join --management-node=' . $own_url . '.)';
}

// ── Load upgrade history ──
// classify() walks every release (needed to know which fall outside the
// newest-N window) and reports why each archive is protected, if it is.
$retention_error = '';
$rows = [];
try {
	$rows = UpgradeRetention::classify();
} catch (Exception $e) {
	$retention_error = $e->getMessage();
}
$keep_count = UpgradeRetention::getKeepCount();

$on_disk = 0;
$on_disk_bytes = 0;
$reclaimable = 0;
$reclaimable_bytes = 0;
foreach ($rows as $r) {
	if (!$r['archive_exists']) continue;
	$on_disk++;
	$on_disk_bytes += $r['bytes'];
	if ($r['protected_by'] === null) {
		$reclaimable++;
		$reclaimable_bytes += $r['bytes'];
	}
}
// The archives of releases this management node applied carry no release
// record here (UpgradeRetention::keep_applied_archive): counted too, so the
// figure is what the disk holds.
$applied = 0;
$applied_bytes = 0;
$recorded = array_fill_keys(array_map(function ($r) { return (string)$r['filename']; }, $rows), true);
foreach (glob(UpgradeRetention::getArchiveDir() . '/joinery-core-*.tar.gz') ?: array() as $path) {
	if (isset($recorded[basename($path)])) continue;
	$applied++;
	$applied_bytes += (int)@filesize($path);
}
$on_disk += $applied;
$on_disk_bytes += $applied_bytes;
// Default view: the newest 10 releases whose archive is still on disk.
// "Show all" (?show=all) reveals the full history, including releases whose
// archive has already been reclaimed by retention.
$show_all      = (($_GET['show'] ?? '') === 'all');
$default_limit = 10;
$is_reclaimed  = static function ($r) {
	return !$r['archive_exists'] && $r['protected_by'] === null;
};
if ($show_all) {
	$display_rows = $rows;
} else {
	$live_rows    = array_values(array_filter($rows, static function ($r) use ($is_reclaimed) {
		return !$is_reclaimed($r);
	}));
	$display_rows = array_slice($live_rows, 0, $default_limit);
}

// Still needed for next-version auto-detection below.
$upgrades = new MultiUpgrade([], ['upgrade_id' => 'DESC'], 50);
$upgrades->load();

// Auto-detect next version
$current = LibraryFunctions::get_joinery_version();
if ($current !== '' && preg_match('/^(\d+)\.(\d+)\.(\d+)$/', $current, $m)) {
	$next_major = (int)$m[1];
	$next_minor = (int)$m[2];
	$next_patch = (int)$m[3] + 1;
} elseif ($upgrades->count() > 0) {
	$last = $upgrades->get(0);
	$next_major = (int)$last->get('upg_major_version');
	$next_minor = (int)$last->get('upg_minor_version');
	$next_patch = (int)$last->get('upg_patch_version') + 1;
} else {
	$next_major = 0;
	$next_minor = 8;
	$next_patch = 1;
}

// Can this dashboard publish at all? Publishing is a job of this management
// node's own agent, so the plane needs a record of itself whose agent carries
// the primitive. Decided here so the page says what to do instead of offering
// a form whose submit is refused.
$self_node = ManagedNode::self_node();
$cannot_publish = '';
// Set when the one way to publish is a shell command: the page then still drafts the notes and builds that command.
$shell_publish = false;
$shell_publish_command = 'sudo /usr/bin/php ' . PathHelper::getRootDir() . '/plugins/server_manager/includes/publish_upgrade.php';
// A site whose agent answers to another management node publishes from
// there. Its own record of itself, if one is left from before it moved,
// has no agent and must not be read as an agent that predates the primitive.
$root_publish = publish_by_root_request();
$managed_elsewhere = publish_managed_elsewhere_by() !== null;
if ($root_publish) {
	// Published here, by root (publish_by_root_request()); nothing below applies.
} elseif (!$self_node || $managed_elsewhere) {
	$cannot_publish = publish_self_pairing_advice();
} elseif (!JobCommandBuilder::has_primitive($self_node, 'publish_upgrade')) {
	$shell_publish = true;
	$cannot_publish = 'This management node is paired to itself as '
		. htmlspecialchars($self_node->get('mgn_name')) . ', but its agent ('
		. htmlspecialchars((string)$self_node->get('mgn_agent_version') ?: 'not reporting')
		. ') does not carry the publish primitive yet. Publish once from a shell — sudo /usr/bin/php '
		. htmlspecialchars(PathHelper::getRootDir()) . '/plugins/server_manager/includes/publish_upgrade.php '
		. '\'release notes\' — and the agent updates itself to the release that carries it, about a '
		. 'minute after the publish finishes.';
} elseif (!publisher_signed_copy_runs($self_node) && ($publisher_state = publisher_matches_signed_release()) !== '') {
	$cannot_publish = $publisher_state;
	$shell_publish = true;
} elseif (($uncommitted = AgentDistPublisher::uncommittedAdvice()['lines'])) {
	// The job's own first check, asked ahead of it: no point queueing a publish
	// that can only refuse after the tests have run.
	$cannot_publish = 'A release is built from committed work, so there is nothing to publish until these are committed and pushed:<ul class="mb-0"><li>'
		. implode('</li><li>', array_map('htmlspecialchars', $uncommitted)) . '</li></ul>Reload this page afterwards.';
}

/**
 * Whether this node's agent runs the signed copy of an edited publisher
 * (agent 1.143.0): then an edit to publish_upgrade.php publishes from the
 * button like any other, and takes effect from the release after.
 */
function publisher_signed_copy_runs($self_node) {
	$v = AgentVocabulary::version($self_node);
	return $v !== '' && version_compare($v, '1.143.0', '>=');
}

/**
 * Does the publisher script on disk match the hash the signed release
 * manifest holds for it? The agent verifies every script against that
 * manifest before running it as root, and a publish is what re-signs the
 * manifest — so the one file whose edit the button cannot carry is the
 * publisher itself. Returns '' when the two agree or there is no manifest to
 * compare against (a box that has never published has nothing signed yet);
 * otherwise the advice, which is one publish from a shell under sudo.
 */
function publisher_matches_signed_release() {
	$site_root = dirname(PathHelper::getRootDir());
	$manifest  = $site_root . '/RELEASE_MANIFEST';
	$rel       = 'public_html/plugins/server_manager/includes/publish_upgrade.php';
	if (!is_file($manifest)) {
		return '';
	}
	$signed = '';
	$fh = fopen($manifest, 'r');
	if ($fh) {
		while (($line = fgets($fh)) !== false) {
			// sha256sum convention: 64 hex characters, two spaces, the path.
			if (strlen($line) > 66 && substr(rtrim($line, "\r\n"), 66) === $rel) {
				$signed = substr($line, 0, 64);
				break;
			}
		}
		fclose($fh);
	}
	if ($signed === '') {
		return '';
	}
	$on_disk = hash_file('sha256', $site_root . '/' . $rel);
	if ($on_disk === $signed) {
		return '';
	}
	$running = LibraryFunctions::get_joinery_version();
	return 'The publisher itself (plugins/server_manager/includes/publish_upgrade.php) has changed since '
		. 'release ' . htmlspecialchars($running) . ' was signed, and this node\'s agent runs only files that '
		. 'match the signed release. A publish is what signs the manifest, so this one file cannot be '
		. 'carried by the button. Publish once from a shell — sudo /usr/bin/php '
		. htmlspecialchars(PathHelper::getRootDir()) . '/plugins/server_manager/includes/publish_upgrade.php '
		. '\'release notes\' — which signs the changed publisher into the new release; the button works '
		. 'again after that. Every other file publishes from the button as usual.';
}

// On a site running exactly what upstream delivered, the number is not the
// operator's to pick: it republishes the version it is running. Offering the
// next patch here is what made a bumped number one unremarkable click — the
// CLI guard behind this form refuses it, but the form should not invite it.
$may_mint = DeploymentHelper::mayMintReleaseVersion();
if (!$may_mint && $current !== '' && preg_match('/^(\d+)\.(\d+)\.(\d+)$/', $current, $m)) {
	$next_major = (int)$m[1];
	$next_minor = (int)$m[2];
	$next_patch = (int)$m[3];
}

// A site that republishes has two things it can publish: what it runs, once,
// and what its upgrade source offers, by applying it first (Apply and publish,
// as on its node page). Republishing what is already published here only fails.
$already_published = !$may_mint && ApplyAndPublish::publishedHere($current);
$apply_target = '';
$offer_error = '';
if (!$may_mint && !$cannot_publish && !$root_publish) {
	$offered = ReleaseProvenance::offered((string)Globalvars::get_instance()->get_setting('upgrade_source'));
	$offer_error = $offered['error'];
	if (preg_match('/^\d+\.\d+\.\d+$/', $offered['version']) && $offered['version'] !== $current) {
		$apply_target = $offered['version'];
	}
}
$nothing_to_publish = $already_published && $apply_target === '';

// Loading the page is a tick: a rollout moves even if the scheduler is slow.
// Lazy processing, the server's own write: it only moves a rollout a person
// already started (a POST), as the AdvanceStagedRollouts task would.
$running = StagedRollout::running();
if ($running) {
	SystemBase::server_initiated_write(function () use ($running) { StagedRolloutRunner::advance($running); });
	$running->load();
	if (!$running->is_running()) {
		$running = null;
	}
}
// The newest PUBLISHED release: what a node's apply_update pulls.
$published = StagedRolloutRunner::published_release();
$deploy_plan = StagedRolloutRunner::deploy_all_plan();
// One press drafts the notes and publishes, rolled out as far as the boxes
// beside it say. Offered only where a draft can be written.
$one_press = '';
if (!$cannot_publish && !$nothing_to_publish && !$running && !ReleaseNotesDrafter::available()) {
	$one_press = 'Drafting the notes needs the Joinery AI plugin, which is not active here: publish from Options, writing the notes yourself.';
}

$page = new AdminPage();
$page->admin_header([
	'menu-id' => 'server-manager',
	'page_title' => 'Upgrades',
	'readable_title' => 'Upgrades',
	'breadcrumbs' => [
		'Server Manager' => '/admin/server_manager',
		'Upgrades' => '',
	],
	'session' => $session,
]);



$verdict_class = array('passed' => 'text-success', 'failed' => 'text-danger', 'running' => 'text-info', 'pending' => 'text-muted', 'skipped' => 'text-muted');
$render_rollout = function (StagedRollout $r) use ($verdict_class) {
	$status = (string)$r->get('srl_status');
	echo '<p class="mb-1"><strong>' . htmlspecialchars($r->get('srl_release')) . '</strong> — ' . htmlspecialchars($status)
		. ' <small class="text-muted">started ' . htmlspecialchars($r->get_local('srl_create_time', 'M j, g:i A')) . '</small></p>';
	$probe_pages = $r->probe_pages();
	if ($probe_pages) {
		$labels = array();
		foreach ($probe_pages as $p) { $labels[] = $p['page'] . ' (as ' . $p['viewer'] . ')'; }
		echo '<p class="small text-muted mb-1">Pages checked on each node before and after its apply: ' . htmlspecialchars(implode(', ', $labels)) . '</p>';
	}
	if ($r->get('srl_halt_reason')) {
		echo '<div class="alert alert-danger small">' . ($r->is_running() ? 'Halting: ' : 'Halted at ') . htmlspecialchars($r->get('srl_halt_reason'))
			. ($r->is_running() ? '. Nothing further starts; the applies already under way finish and are judged first.' : '') . '</div>';
	}
	echo '<table class="table table-sm mb-2"><thead><tr><th>#</th><th>Node</th><th>Result</th><th>Job</th></tr></thead><tbody>';
	foreach ($r->steps() as $i => $s) {
		$v = (string)$s['verdict'];
		echo '<tr><td>' . ((isset($s['stage']) ? (int)$s['stage'] : $i) + 1) . '</td><td><a href="/admin/server_manager/node_detail?mgn_managed_node_id=' . (int)$s['node_id'] . '">'
			. htmlspecialchars($s['name']) . '</a></td><td class="' . ($verdict_class[$v] ?? '') . '">' . htmlspecialchars($v)
			. ($s['reason'] !== '' ? ' — ' . htmlspecialchars($s['reason']) : '') . '</td><td>'
			. (!empty($s['job_id']) ? '<a href="/admin/server_manager/job_detail?job_id=' . (int)$s['job_id'] . '">#' . (int)$s['job_id'] . '</a>' : '')
			. '</td></tr>';
	}
	echo '</tbody></table>';
};

// ── Release: what runs, what is published, a rollout under way, the one press ──
$page->begin_box(['title' => 'Release']);
echo '<p>This site runs <strong>' . htmlspecialchars($current !== '' ? $current : 'an unknown version') . '</strong>; '
	. ($published !== null ? 'the newest release published here is <strong>' . htmlspecialchars($published) . '</strong>.' : 'nothing is published here yet.') . '</p>';
// A rollout asked for with a publish root carries out: where it stands.
$deploy_request = StagedRolloutRunner::deploy_request();
if ($deploy_request !== null && time() - (int)$deploy_request['asked_at'] < 86400) {
	$dr_version = htmlspecialchars((string)$deploy_request['version']);
	if (!isset($deploy_request['outcome'])) {
		echo '<div class="jy-callout jy-callout-info">A rollout of ' . $dr_version . ' was asked for with its publish, and starts once ' . $dr_version . ' is published here.</div>';
	} elseif ($deploy_request['outcome'] === 'refused') {
		echo '<div class="jy-callout jy-callout-warning">The rollout of ' . $dr_version . ' asked for with its publish did not start: '
			. htmlspecialchars((string)($deploy_request['reason'] ?? '')) . '.</div>';
	}
}
// Roll out what is published, in the usual stages, with no publish.
if (!$running && $published !== null && $deploy_plan['nodes']) {
	$names = function (array $nodes) {
		return implode(', ', array_map(function ($n) { return (string)$n->get('mgn_name'); }, $nodes));
	};
	echo '<div class="mb-3"><strong>Roll out ' . htmlspecialchars($published) . ' without publishing:</strong> ';
	echo AdminPage::action_button('Upgrade ' . $names($deploy_plan['first']), '/admin/server_manager/publish_upgrade', array(
		'hidden'  => array('action' => 'start_plan', 'stages' => StagedRolloutRunner::STAGES_FIRST, SmAdminCsrf::FIELD => SmAdminCsrf::token()),
		'confirm' => 'Upgrade ' . $names($deploy_plan['first']) . ' to ' . $published . ' now?',
		'class'   => 'btn btn-sm btn-outline-primary',
	));
	if ($deploy_plan['rest']) {
		echo ' ' . AdminPage::action_button('Upgrade ' . $names($deploy_plan['first']) . ', then ' . $names($deploy_plan['rest']), '/admin/server_manager/publish_upgrade', array(
			'hidden'  => array('action' => 'start_plan', 'stages' => StagedRolloutRunner::STAGES_ALL, SmAdminCsrf::FIELD => SmAdminCsrf::token()),
			'confirm' => 'Upgrade ' . $names($deploy_plan['first']) . ' to ' . $published . ', and when that has gone well, ' . $names($deploy_plan['rest']) . '?',
			'class'   => 'btn btn-sm btn-outline-primary',
		));
	}
	echo '<div class="small text-muted mt-1">The first upgrade that fails stops anything not yet started.</div></div>';
}
if ($running) {
	echo '<h6>Rollout under way</h6>';
	$render_rollout($running);
	echo '<form method="post" class="svm-inline-form">' . SmAdminCsrf::field()
		. '<input type="hidden" name="action" value="stop_rollout">'
		. '<input type="hidden" name="rollout_id" value="' . (int)$running->key . '">'
		. '<button type="button" class="btn btn-sm btn-outline-danger" data-jy-confirm="Stop this rollout? An apply already running on a node finishes; no further node is started." data-jy-submit="">Stop</button></form>';
} elseif ($root_publish) {
	// Upgraded by its management node, published here: the publish is a root
	// request (publish_by_root_request()), and the page shows that run.
	$manager = (string)publish_managed_elsewhere_by();
	$manager_link = '<a href="' . htmlspecialchars(rtrim($manager, '/') . '/admin/server_manager', ENT_QUOTES) . '">'
		. htmlspecialchars($manager) . '</a>';
	echo AdminPage::root_actor_notice();
	$request_id = (string)($_GET['request'] ?? '');
	if ($request_id !== '') {
		echo '<p>The publish is being carried out by root on this server. The transcript below is what the publisher prints.</p>';
		echo AdminPage::root_request_panel($request_id);
	}
	if ($already_published) {
		echo '<p class="text-muted mb-0">' . htmlspecialchars($current) . ' is already published here. ' . $manager_link
			. ' upgrades this site; publish again once it runs a newer release.</p>';
	} else {
		echo '<p>' . $manager_link . ' upgrades this site; what this site offers the sites that take releases from it '
			. 'is published here. Publishing republishes ' . htmlspecialchars($current) . ', file for file as this site '
			. 'received it, with the notes it came with. Root on this server carries it out, usually within a minute.</p>';
		$fw = $page->getFormWriter('root_publish_form');
		$fw->begin_form();
		$fw->hiddeninput('action', '', ['value' => 'publish_upgrade']);
		$fw->hiddeninput(SmAdminCsrf::FIELD, '', ['value' => SmAdminCsrf::token()]);
		StagedRolloutRunner::stage_boxes($fw, $deploy_plan);
		$fw->submitbutton('btn_submit', 'Publish ' . htmlspecialchars($current));
		echo '<details class="mt-3"><summary>Write other notes</summary><div class="mt-2">';
		$fw->textarea('release_notes', 'Release notes', [
			'rows'        => 6,
			'placeholder' => 'Leave empty to publish with the notes ' . $current . ' came with.',
		]);
		echo ReleaseNotesDrafter::buttonHtml('#root_publish_form textarea[name="release_notes"]');
		echo '</div></details>';
		$fw->end_form();
	}
} elseif ($cannot_publish) {
?>
<?php if ($cannot_publish): ?>
<div class="jy-callout jy-callout-warning"><?php echo $cannot_publish; ?></div>
<?php if ($shell_publish): ?>
<p>Write the notes here, then copy the command below and run it in a shell on this server.</p>
<?php
	$formwriter = $page->getFormWriter('shell_publish_form');
	$formwriter->begin_form();
	$formwriter->textarea('release_notes', 'Release notes', [
		'rows'        => 6,
		'placeholder' => 'Describe what changed in this release...',
	]);
	echo ReleaseNotesDrafter::buttonHtml('#shell_publish_form textarea[name="release_notes"]');
	$formwriter->end_form();
?>
<p class="mb-1"><strong>Command</strong> <button type="button" class="btn btn-sm btn-outline-secondary" id="shell_publish_copy">Copy</button>
	<small class="text-muted" id="shell_publish_copy_status"></small></p>
<pre id="shell_publish_command" style="white-space: pre-wrap; overflow-wrap: anywhere;" data-base="<?php echo htmlspecialchars($shell_publish_command, ENT_QUOTES); ?>" data-notes="#shell_publish_form textarea[name=&quot;release_notes&quot;]"><?php echo htmlspecialchars($shell_publish_command . " ''"); ?></pre>
<?php echo PageScript::src('plugins/server_manager/assets/js/shell-publish-command.js'); ?>
<?php endif; ?>
<?php endif; ?>
<?php
} elseif ($nothing_to_publish) {
	echo '<p class="text-muted mb-0">There is nothing new to publish until the upgrade source offers a newer release'
		. ($offer_error !== '' ? ' (asking it just now: ' . htmlspecialchars($offer_error) . ')' : '') . '.</p>';
} elseif ($one_press !== '') {
	echo '<div class="jy-callout jy-callout-info">' . htmlspecialchars($one_press) . '</div>';
} else {
	// The notes are drafted in the browser (the Auto-notes call), put in the
	// form, and the form is the publish form's own post, Deploy ticked.
	$label = $apply_target !== ''
		? 'Apply ' . $apply_target . ' and publish it'
		: ($may_mint ? 'Write the notes and publish ' . $next_major . '.' . $next_minor . '.' . $next_patch : 'Republish ' . $current);
	$fw = $page->getFormWriter('one_press_form');
	$fw->begin_form();
	$fw->hiddeninput('action', '', ['value' => 'publish_upgrade']);
	$fw->hiddeninput(SmAdminCsrf::FIELD, '', ['value' => SmAdminCsrf::token()]);
	$fw->hiddeninput('version_major', '', ['value' => $next_major]);
	$fw->hiddeninput('version_minor', '', ['value' => $next_minor]);
	$fw->hiddeninput('version_patch', '', ['value' => $next_patch]);
	$fw->hiddeninput('release_notes', '', ['value' => '']);
	StagedRolloutRunner::stage_boxes($fw, $deploy_plan);
	if ($apply_target !== '') {
		$fw->hiddeninput('apply_target', '', ['value' => $apply_target]);
		$fw->hiddeninput('btn_apply_and_publish', '', ['value' => '1']);
	}
	$fw->end_form();
	echo '<p class="mb-2"><button type="button" class="btn btn-primary" id="one_press_btn" data-form="one_press_form"'
		. ' data-through="' . htmlspecialchars($may_mint ? '' : $apply_target, ENT_QUOTES) . '">' . htmlspecialchars($label) . '</button>'
		. ' <small class="text-muted" id="one_press_status"></small></p>';
	echo '<p class="small text-muted mb-0">Writes the release notes from '
		. htmlspecialchars($may_mint ? 'the commits since the last release' : 'the notes of the upstream releases it carries')
		. ' and publishes with them. With a box ticked, the upgrades follow by themselves.</p>';
	echo PageScript::src('plugins/server_manager/assets/js/publish-and-roll-out.js');
}

// ── Options: the publish form itself, and a rollout in an order given by hand ──
$show_publish_form = !$cannot_publish && !$nothing_to_publish && !$root_publish;
if ($show_publish_form || !$running) {
	echo '<details class="mt-3"><summary>Options</summary><div class="mt-2">';
	if ($show_publish_form) {
		echo '<h6>Publish by hand</h6>';
?>
<?php if ($may_mint): ?>
<p class="text-muted">Build upgrade archives from the current management node source code, as a job of this node's own agent (<?php echo htmlspecialchars($self_node->get('mgn_name')); ?>). The version numbers default to the auto-detected next patch; override if you need a specific version.</p>
<?php elseif ($apply_target !== ''): ?>
<div class="jy-callout jy-callout-info">This site runs <?php echo htmlspecialchars($current); ?>, exactly what
its upgrade source delivered, and the source now offers <?php echo htmlspecialchars($apply_target); ?>.
<strong>Apply and publish</strong> brings <?php echo htmlspecialchars($apply_target); ?> in, then publishes it
from here once the apply passes its checks (job completed, nothing rolled back).<?php
	echo $already_published ? ' ' . htmlspecialchars($current) . ' itself is already published here.' : ''; ?></div>
<?php else: ?>
<div class="jy-callout jy-callout-info">This deployment is running exactly the version upstream
delivered (<?php echo htmlspecialchars($current); ?>), so it republishes that version rather than
minting a new number.</div>
<?php endif; ?>
<?php
$formwriter = $page->getFormWriter('publish_form');
$formwriter->begin_form();
$formwriter->hiddeninput('action', '', ['value' => 'publish_upgrade']);
$formwriter->hiddeninput(SmAdminCsrf::FIELD, '', ['value' => SmAdminCsrf::token()]);
$formwriter->numberinput('version_major', 'Major', [
	'required' => true,
	'value'    => $next_major,
	'min'      => 0,
	'readonly' => !$may_mint,
]);
$formwriter->numberinput('version_minor', 'Minor', [
	'required' => true,
	'value'    => $next_minor,
	'min'      => 0,
	'readonly' => !$may_mint,
]);
$formwriter->numberinput('version_patch', 'Patch', [
	'required' => true,
	'value'    => $next_patch,
	'min'      => 0,
	'readonly' => !$may_mint,
]);
$formwriter->textarea('release_notes', 'Release notes', [
	'required'    => true,
	'rows'        => 4,
	'placeholder' => 'Describe what changed in this release...',
]);
echo ReleaseNotesDrafter::buttonHtml('#publish_form textarea[name="release_notes"]', $apply_target);
if ($apply_target !== '') {
	$formwriter->hiddeninput('apply_target', '', ['value' => $apply_target]);
}
StagedRolloutRunner::stage_boxes($formwriter, $deploy_plan);
if (!$already_published) {
	$formwriter->submitbutton('btn_submit', $may_mint ? 'Publish Upgrade' : 'Republish ' . htmlspecialchars($current));
}
if ($apply_target !== '') {
	echo ' ';
	$formwriter->submitbutton('btn_apply_and_publish', 'Apply and publish', ['class' => 'btn btn-primary']);
}
$formwriter->end_form();
	}
	if (!$running) {
		echo '<h6 class="mt-3">Roll out ' . htmlspecialchars($published ?? 'nothing published') . ' in an order you give</h6>';
		echo '<p class="text-muted">Give each node to include a position: 1 is applied first. Put the node you would least mind breaking first. Leave a node blank to leave it out. '
			. 'Each node is applied one at a time, and the next starts only when the last one\'s apply completed, passed its deploy tier, reports the new version and did not roll back.</p>';
		$fw = $page->getFormWriter('rollout_form');
		$fw->begin_form();
		$fw->hiddeninput('action', '', ['value' => 'start_rollout']);
		$fw->hiddeninput(SmAdminCsrf::FIELD, '', ['value' => SmAdminCsrf::token()]);
		$any = false;
		foreach (new MultiManagedNode(array('deleted' => false), array('mgn_name' => 'ASC')) as $node) {
			if (!$node->hosts_site()) { continue; }
			$why = StagedRolloutRunner::node_refusal($node);
			$label = $node->get('mgn_name') . ' — site ' . ($node->get('mgn_joinery_version') ?: 'version unknown')
				. ', agent ' . (AgentVocabulary::version($node) ?: 'unknown');
			if ($why !== null) {
				echo '<div class="small text-muted mb-2">' . htmlspecialchars($label) . ': ' . htmlspecialchars($why) . '</div>';
				continue;
			}
			$any = true;
			$fw->numberinput('order_' . $node->key, $label, ['min' => 1, 'max' => 999]);
		}
		if ($any) {
			// Pages each node renders as a throwaway viewer before and after its
			// apply (page_probe); the rollout halts at a node where one got worse.
			$fw->textbox('probe_pages', 'Pages to check on each node (optional)', [
				'rows' => 3,
				'placeholder' => "/\nadmin /admin/admin_users",
				'helptext' => 'One per line, at most ' . StagedRolloutRunner::MAX_PROBE_PAGES . '. A page path, after admin or member to view it signed in (anonymous otherwise). '
					. 'Each node renders them before its apply and again after; the rollout halts at a node where a page answers an error it did not, raises more PHP errors, or fails to load an asset it loaded.',
			]);
			$fw->submitbutton('btn_start', 'Start rollout');
		} else {
			echo '<p class="text-muted">No node can take a rollout right now.</p>';
		}
		$fw->end_form();
	}
	echo '</div></details>';
}
$page->end_box();

// ── Recent rollouts: the newest open, the rest folded ──
$page->begin_box(['title' => 'Recent rollouts']);
$recent = array();
foreach (new MultiStagedRollout(array('deleted' => false), array('srl_staged_rollout_id' => 'DESC'), 10) as $r) {
	if ($running && (int)$r->key === (int)$running->key) { continue; }
	$recent[] = $r;
}
if (!$recent) {
	echo '<p class="text-muted mb-0">None yet.</p>';
} else {
	$render_rollout(array_shift($recent));
	if ($recent) {
		echo '<details><summary>' . count($recent) . ' earlier rollout' . (count($recent) === 1 ? '' : 's') . '</summary><div class="mt-2">';
		foreach ($recent as $r) {
			$render_rollout($r);
		}
		echo '</div></details>';
	}
}
$page->end_box();

// ── Upgrade History ──
$pageoptions = ['title' => 'Upgrade History'];
$page->begin_box($pageoptions);
?>
<?php if ($retention_error): ?>
	<div class="alert alert-danger" role="alert">
		<strong>Retention unavailable:</strong> <?php echo htmlspecialchars($retention_error); ?>
		Archives are left untouched until this is resolved.
	</div>
<?php endif; ?>
<?php if (empty($rows) && $applied === 0): ?>
	<p class="text-muted mb-0">No upgrades published yet.</p>
<?php else: ?>
	<p class="text-muted">
		<?php if ($keep_count === 0): ?>
			Keeping every archive.
		<?php else: ?>
			Keeping the newest <?php echo (int)$keep_count; ?>.
		<?php endif; ?>
		<?php echo (int)$on_disk; ?> archive<?php echo $on_disk === 1 ? '' : 's'; ?> on disk
		(<?php echo htmlspecialchars(UpgradeRetention::formatBytes($on_disk_bytes)); ?>)<?php if ($applied > 0): ?>,
		<?php echo (int)$applied; ?> of them releases this management node applied<?php endif; ?>.
		<?php if ($reclaimable > 0): ?>
			<?php echo (int)$reclaimable; ?> reclaimable
			(<?php echo htmlspecialchars(UpgradeRetention::formatBytes($reclaimable_bytes)); ?>).
		<?php endif; ?>
	</p>
	<?php if ($reclaimable > 0 && !$retention_error): ?>
		<form method="post" class="svm-inline-form mb-2">
			<?php echo SmAdminCsrf::field(); ?>
			<input type="hidden" name="action" value="prune_archives">
			<button type="button" class="btn btn-sm btn-outline-secondary" data-jy-confirm="Remove <?php echo (int)$reclaimable; ?> old archive file(s) and reclaim <?php echo htmlspecialchars(UpgradeRetention::formatBytes($reclaimable_bytes)); ?>? Release history is kept, and versions in use or marked Keep are never removed." data-jy-submit="">Reclaim old archives</button>
		</form>
	<?php endif; ?>
	<table class="table table-sm mb-0">
		<thead>
			<tr>
				<th>Version</th>
				<th>Published</th>
				<th>Archive</th>
				<th>Release Notes</th>
				<th></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ($display_rows as $r): ?>
				<?php
				$u        = $r['upgrade'];
				$version  = $r['version'];
				$is_kept  = (bool)$u->get('upg_keep');
				?>
				<tr>
					<td>
						<strong><?php echo htmlspecialchars($version); ?></strong>
						<?php if ($r['in_use_by']): ?>
							<br><small class="text-muted">in use by <?php echo htmlspecialchars($r['in_use_by']); ?></small>
						<?php endif; ?>
					</td>
					<td><small><?php echo $u->get_local('upg_create_time', 'M j, Y g:i A'); ?></small></td>
					<td>
						<?php if ($r['archive_exists']): ?>
							<small class="text-muted"><?php echo htmlspecialchars($r['filename']); ?> (<?php echo htmlspecialchars(UpgradeRetention::formatBytes($r['bytes'])); ?>)</small>
							<?php if ($r['protected_by'] === null): ?>
								<br><small class="text-muted">reclaimable</small>
							<?php endif; ?>
						<?php elseif ($r['protected_by'] === null): ?>
							<span class="badge bg-secondary">reclaimed</span>
						<?php else: ?>
							<span class="badge bg-danger">missing</span>
						<?php endif; ?>
					</td>
					<td><small><?php echo nl2br(htmlspecialchars($u->get('upg_release_notes') ?? '')); ?></small></td>
					<td class="text-end">
						<form method="post" class="svm-inline-form">
							<?php echo SmAdminCsrf::field(); ?>
							<input type="hidden" name="action" value="toggle_keep">
							<input type="hidden" name="upgrade_id" value="<?php echo $u->key; ?>">
							<button type="submit" class="btn btn-sm <?php echo $is_kept ? 'btn-secondary' : 'btn-outline-secondary'; ?>" title="<?php echo $is_kept ? 'Retention will never remove this archive' : 'Pin this archive so retention never removes it'; ?>"><?php echo $is_kept ? 'Kept' : 'Keep'; ?></button>
						</form>
						<form method="post" class="svm-inline-form">
							<?php echo SmAdminCsrf::field(); ?>
							<input type="hidden" name="action" value="delete_upgrade">
							<input type="hidden" name="upgrade_id" value="<?php echo $u->key; ?>">
							<button type="button" class="btn btn-sm btn-outline-danger" data-jy-confirm="Delete upgrade <?php echo htmlspecialchars($version); ?>? This removes both the archive file and the database record." data-jy-submit="">Delete</button>
						</form>
					</td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php if (!$show_all && count($rows) > count($display_rows)): ?>
		<p class="text-muted mt-2 mb-0">
			<small>Showing <?php echo count($display_rows); ?> of <?php echo count($rows); ?> releases.</small>
			<a href="/admin/server_manager/publish_upgrade?show=all">Show all</a>
		</p>
	<?php elseif ($show_all && count($rows) > $default_limit): ?>
		<p class="text-muted mt-2 mb-0">
			<small>Showing all <?php echo count($rows); ?> releases.</small>
			<a href="/admin/server_manager/publish_upgrade">Show fewer</a>
		</p>
	<?php endif; ?>
<?php endif; ?>
<?php
$page->end_box();
$page->admin_footer();
