<?php
/**
 * node_detail — Updates tab partial.
 *
 * Included by views/admin/node_detail.php in the shell's scope; the shell
 * owns node loading, the tab whitelist, and the permission gate. Lives under
 * includes/ (not views/) so it is not reachable as a standalone URL.
 *
 * In scope: $node, $page, $session, $base_url, $node_name, $page_regex,
 * $skip_joinery, $tab.
 *
 * @version 1.20 - a node ahead of what this management node offers is called ahead, not up to date
 * @version 1.19 - a site with a copy shows why it is not updated in place of the Apply Update button
 * @version 1.18 - Publish Release is offered for this management node itself only: another node is upgraded
 *                from here and publishes its own releases from its own Upgrades page
 * @version 1.18 - Take releases from here is offered only when the node says it takes releases from another site, which is named
 * @version 1.17 - Take releases from here: a site still pointed at another upgrade source is moved to this
 *                management node by its agent (follow_plane_upgrade_source, agent 1.143.0)
 * @version 1.16 - Publish Release on another node says the newest release that node serves, asked live, and
 *                offers Auto-notes drafted from the releases after it
 * @version 1.15 - a node with no site says which host report script it last ran (host_report 1.51), the one script
 *                 version its report carries
 * @version 1.14 - on a management node that serves no releases, a node is compared with what this site's upgrade
 *                source offers, which is where the node's own update comes from; Publish Release on this site's own
 *                node is offered only where it publishes (SmPublishing)
 * @version 1.13 - a node is compared with the release this management node OFFERS (DeploymentHelper::servedVersion),
 *                not the one it runs: applied here but not yet published here, a release reaches no node
 * @version 1.12 - this site's own node offers no Publish of a version it has already published (the publisher
 *                refuses it), only Apply and publish while its upgrade source offers a newer one
 * @version 1.11 - Deploy to all managed nodes is described by StagedRolloutRunner::deploy_all_description (its two stages)
 * @version 1.10 - Apply and publish beside Publish, while the node is behind: the apply, then the publish of the
 *                 version it reaches (ApplyAndPublish); Auto-notes then drafts through that version
 * @version 1.9 - Publish Release on this site's own node offers the Auto-notes button
 * @version 1.8 - this management node's own row is compared with the version its upgrade source offers, not with itself
 * @version 1.7 - Publish Release on this management node itself is not offered while its repositories have uncommitted work
 * @version 1.6 - Publish Release on This Node offers Deploy to all managed nodes, as the Upgrades page does
 * @version 1.5 - Upgrade All Sites on This Host is offered only when more than one site shares the host
 * @version 1.4 - the fact arrives at poll (agent 1.37.0), so the unreported sentence says the next poll settles it
 * @version 1.3 - Publish Release is offered only to a management node (the node's own report that Server
 *                Manager is active); an agent that has not reported either way gets one sentence
 * @version 1.2 - a node that hosts no site gets one sentence in place of the version box and both
 *                apply buttons: there is no release to apply, and its agent updates itself
 * @version 1.1 - Publish release on this node: for a node whose agent carries the publish_upgrade
 *                primitive, the version it runs and release notes, dispatched as the node's own
 *                agent's job (specs/publish_as_node_action.md)
 * @version 1.0
 */

	// A machine with no site: nothing here applies to it. Its agent keeps
	// itself current from this management node, and the scripts it runs
	// arrive in the support bundle on the same clock.
	if (!$node->hosts_site()) {
		$page->begin_box(['title' => 'Updates']);
		echo '<p class="mb-0">This node hosts no Joinery site, so there is no release to apply here. '
			. 'Its agent (' . htmlspecialchars((string)($node->get('mgn_agent_version') ?: 'version unknown'))
			. ') updates itself from this management node, and the scripts it runs arrive in the '
			. 'support bundle the same way.</p>';
		$upd_hr = json_decode((string)$node->get('mgn_last_host_report'), true);
		$upd_hr = is_array($upd_hr) ? JobResultProcessor::sanitise_host_report($upd_hr) : null;
		if ($upd_hr && $upd_hr['script_version'] !== null) {
			$upd_at = (int)($upd_hr['generated_at'] ?? 0);
			echo '<p class="mb-0 mt-2">Host report script: <strong>' . htmlspecialchars($upd_hr['script_version']) . '</strong>'
				. ($upd_at > 0 ? ' <span class="text-muted small">(from the host report ' . htmlspecialchars(LibraryFunctions::time_ago(gmdate('Y-m-d H:i:s', $upd_at), $session->get_timezone())) . ')</span>' : '')
				. '</p>';
		}
		$page->end_box();
		return;
	}

	// A node takes its releases from this management node, so it is current
	// when it runs the release this node OFFERS: the one its ?serve-upgrade
	// answers with. A release applied here is not offered until it is also
	// published here, so the running version is the wrong yardstick; a plane
	// that serves no releases keeps it (its nodes upgrade from elsewhere).
	// This node's own row is compared with
	// where this node takes ITS releases from: compared with itself it would
	// always read current. The origin takes releases from nowhere; it publishes.
	$settings = Globalvars::get_instance();
	$local_version = $settings->get_setting('system_version') ?: '-';
	$offer_error = '';
	$ahead = false;
	if ($node->is_self() && !DeploymentHelper::isOriginNode()) {
		$node_version = $local_version;
		$source = trim((string)$settings->get_setting('upgrade_source'));
		$offered = ReleaseProvenance::offered($source);
		$offer_error = $offered['error'];
		$compare_label = 'Upgrade source (' . ($source !== '' ? $source : 'none set') . ') offers';
		$compare_version = $offered['version'] !== '' ? $offered['version'] : 'unknown';
		$up_to_date = $offered['version'] !== '' ? ($node_version === $offered['version']) : null;
	} else {
		$node_version = $node->get('mgn_joinery_version') ?: 'Unknown';
		$served = DeploymentHelper::servedVersion();
		if ($served !== '') {
			$compare_label = 'This management node offers';
			$compare_version = $served;
			if ($local_version !== '-' && version_compare($local_version, $served) > 0) {
				$offer_error = 'This management node runs ' . $local_version . ' but offers its nodes ' . $served
					. ': ' . $local_version . ' has been applied here and not published here. An update now installs '
					. $served . '. Publish ' . $local_version . ' first, on this site\'s own Upgrades page '
					. '(/admin/server_manager/publish_upgrade).';
			}
		} elseif (!DeploymentHelper::isOriginNode()) {
			// This management node serves no releases, so the node takes its
			// own from its upgrade source, as this one does: the yardstick is
			// what that source offers, not the release this node happens to run.
			$source = trim((string)$settings->get_setting('upgrade_source'));
			$offered = ReleaseProvenance::offered($source);
			$offer_error = $offered['error'];
			$compare_label = 'Upgrade source (' . ($source !== '' ? $source : 'none set') . ') offers';
			$compare_version = $offered['version'] !== '' ? $offered['version'] : 'unknown';
		} else {
			$compare_label = 'Management Node Version';
			$compare_version = $local_version;
		}
		$up_to_date = $compare_version === 'unknown' ? null
			: (($node_version === $compare_version)
				|| (preg_match('/^\d+\.\d+\.\d+$/', $node_version) && version_compare($node_version, $compare_version) >= 0));
		// Ahead is not the same as up to date: a node updated from here gets the older release.
		$ahead = preg_match('/^\d+\.\d+\.\d+$/', $node_version) && preg_match('/^\d+\.\d+\.\d+$/', $compare_version)
			&& version_compare($node_version, $compare_version) > 0;
		if ($ahead && $offer_error === '') {
			$offer_error = 'This node runs ' . $node_version . ', newer than the ' . $compare_version . ' this management node offers. '
				. 'A node updated from here gets ' . $compare_version . ' until this management node has ' . $node_version . ' to offer.';
		}
	}

	$pageoptions = ['title' => 'Version Status'];
	$page->begin_box($pageoptions);
?>
	<div class="row mb-3">
		<div class="col-md-4">
			<strong>Current Version:</strong> <?php echo htmlspecialchars($node_version); ?>
		</div>
		<div class="col-md-4">
			<strong><?php echo htmlspecialchars($compare_label); ?>:</strong> <?php echo htmlspecialchars($compare_version); ?>
		</div>
		<div class="col-md-4">
			<?php if ($up_to_date === null): ?>
				<span class="badge bg-secondary">Not known</span>
			<?php elseif ($ahead): ?>
				<span class="badge bg-info">Ahead of this management node</span>
			<?php elseif ($up_to_date): ?>
				<span class="badge bg-success">Up to date</span>
			<?php else: ?>
				<span class="badge bg-warning">Update available</span>
			<?php endif; ?>
		</div>
	</div>
	<?php if ($offer_error !== ''): ?>
		<div class="jy-callout jy-callout-warning"><?php echo htmlspecialchars($offer_error); ?></div>
	<?php endif; ?>
	<?php $held_copy = $node->key ? SiteCopy::live_for_source((int)$node->key) : null; ?>
	<?php if ($held_copy): ?>
		<div class="jy-callout jy-callout-warning">This site is not updated while it has a copy (<?php echo htmlspecialchars(strtolower($held_copy->status_label())); ?>): a new release would leave the copy unusable. Switch over to the copy and keep it, or discard it on the <a href="/admin/server_manager/node_detail?mgn_managed_node_id=<?php echo (int)$node->key; ?>&amp;tab=copy">Copy tab</a>, then update. A rollout passes this site over until then.</div>
	<?php else: ?>
	<div class="mt-2">
		<form method="post" class="svm-inline-form" id="apply_update_form">
			<input type="hidden" name="action" value="apply_update">
			<?php echo SmAdminCsrf::field(); ?>
			<button type="button" class="btn btn-sm btn-outline-primary" data-jy-confirm="<?php echo htmlspecialchars('Apply update to ' . $node->get('mgn_name') . '?', ENT_QUOTES); ?>" data-jy-submit="apply_update_form">Apply Update</button>
		</form>
	</div>
	<?php endif; ?>
<?php
	// A site takes releases from its own upgrade source. One still pointed
	// elsewhere (a fleet that moved management nodes) reinstalls that source's
	// release on every apply; its agent can point it here instead, without the
	// site's settings page and whatever release the site runs.
	// Offered only where it would change something: the node's last status
	// check says it takes releases from another site.
	$source_elsewhere = ManagedNode::source_elsewhere($node->reported_upgrade_source(),
		(string)parse_url((string)LibraryFunctions::get_absolute_url(''), PHP_URL_HOST));
	if (!$node->is_self() && $source_elsewhere !== '' && DeploymentHelper::servedVersion() !== ''
			&& JobCommandBuilder::has_primitive($node, 'follow_plane_upgrade_source')):
?>
	<div class="mt-3">
		<form method="post" class="svm-inline-form" id="follow_plane_source_form">
			<input type="hidden" name="action" value="follow_plane_upgrade_source">
			<?php echo SmAdminCsrf::field(); ?>
			<button type="button" class="btn btn-sm btn-outline-secondary" data-jy-confirm="<?php echo htmlspecialchars('Set the upgrade source of ' . $node->get('mgn_name') . ' to this management node?', ENT_QUOTES); ?>" data-jy-submit="follow_plane_source_form">Take releases from here</button>
		</form>
		<p class="text-muted small mt-2 mb-0">This site takes its releases from <strong><?php echo htmlspecialchars($source_elsewhere); ?></strong>, not from
			this management node, so an update applied from here installs what that site offers. This button sets the site's upgrade source to this
			management node, through its agent. The agent writes this node's own address and nothing else.</p>
	</div>
<?php endif; ?>
<?php
	// Sites that share this machine: the same placement record, or the same
	// address (the action refuses the latter until they are grouped). One site
	// alone has no "all" to upgrade, so the button is not offered.
	$host_sites = [$node->key => true];
	$host_id = (int)$node->get('mgn_mgh_managed_host_id');
	$sharing = $host_id
		? new MultiManagedNode(['host_id' => $host_id, 'enabled' => true, 'deleted' => false])
		: new MultiManagedNode(['host' => (string)$node->get('mgn_host'), 'enabled' => true, 'deleted' => false]);
	foreach ($sharing as $other) {
		if ($other->hosts_site()) $host_sites[$other->key] = true;
	}
	if ($host_id) {
		foreach (new MultiManagedNode(['host' => (string)$node->get('mgn_host'), 'enabled' => true, 'deleted' => false]) as $other) {
			if ($other->hosts_site()) $host_sites[$other->key] = true;
		}
	}
	if (count($host_sites) > 1):
?>
	<hr>
	<div class="mt-3">
		<form method="post" class="svm-inline-form" id="upgrade_all_form">
			<input type="hidden" name="action" value="apply_update_all_on_host">
			<?php echo SmAdminCsrf::field(); ?>
			<button type="button" class="btn btn-sm btn-warning" data-jy-confirm="Queue an upgrade job for every enabled site on host <?php echo htmlspecialchars($node->get('mgn_host'), ENT_QUOTES); ?>?" data-jy-submit="upgrade_all_form">Upgrade All Sites on This Host</button>
		</form>
		<p class="text-muted small mt-2 mb-0">
			Queues one independent upgrade job per enabled, non-deleted site that shares this host
			(<code><?php echo htmlspecialchars($node->get('mgn_host')); ?></code>).
			Jobs run as the agent picks them up; one site failing does not affect the others.
			Disable a site first to skip it.
		</p>
	</div>
<?php endif; ?>
<?php
	$page->end_box();

	// A management node builds and signs its own release, as its own agent.
	// Only this management node's own: another node that serves releases (a
	// relay, getjoinery.com) is upgraded from here and publishes from its own
	// Upgrades page (JobCommandBuilder::build_publish_upgrade()). A plain site
	// never publishes, so it sees nothing here; the node itself says which it
	// is (server_manager on its poll, server_manager_active in a check_status report).
	if (!$node->is_self() && JobCommandBuilder::can_publish_release($node)) {
		$page->begin_box(['title' => 'Publishing']);
		$own_page = rtrim((string)$node->get('mgn_site_url'), '/') . '/admin/server_manager/publish_upgrade';
		echo '<p class="mb-0 text-muted">' . htmlspecialchars($node_name) . ' serves releases. This management node '
			. 'upgrades it; what it serves is published on ' . htmlspecialchars($node_name) . ' itself, from '
			. '<a href="' . htmlspecialchars($own_page, ENT_QUOTES) . '">its Upgrades page</a>.</p>';
		$page->end_box();
	} elseif (JobCommandBuilder::can_publish_release($node)) {
		$running = (string)$node->get('mgn_joinery_version');
		$pub_major = $pub_minor = $pub_patch = 0;
		if (preg_match('/^(\d+)\.(\d+)\.(\d+)$/', $running, $pm)) {
			$pub_major = (int)$pm[1]; $pub_minor = (int)$pm[2]; $pub_patch = (int)$pm[3];
		}
		$publish_blocked = $node->is_self() ? AgentDistPublisher::uncommittedAdvice()['lines'] : array();
		// Apply and publish is offered while the node is behind the version
		// shown above: it applies that, then publishes what the node reaches.
		$apply_target = ($up_to_date === false && preg_match('/^\d+\.\d+\.\d+$/', $compare_version)) ? $compare_version : '';
		// This site's own release list is here to read: a version it already
		// published is refused by the publisher, so it is not offered. Another
		// node's list is on that node, whose publish job says so itself.
		$already_published = $node->is_self() && !DeploymentHelper::mayMintReleaseVersion()
			&& ApplyAndPublish::publishedHere($running);
		$page->begin_box(['title' => 'Publish Release on This Node']);
		if ($already_published && $apply_target === '') {
			echo '<p class="text-muted mb-0">' . htmlspecialchars($running) . ' is already published here, and a site that '
				. 'republishes what it received has no other number to publish. Publishing is offered again when its '
				. 'upgrade source offers a newer release.</p>';
			$page->end_box();
		} elseif ($publish_blocked) {
			echo '<div class="jy-callout jy-callout-warning">A release is built from committed work, so there is nothing to publish until these are committed and pushed:<ul class="mb-0"><li>'
				. implode('</li><li>', array_map('htmlspecialchars', $publish_blocked)) . '</li></ul>Reload this page afterwards.</div>';
			$page->end_box();
		} else {
		if (!$node->is_self()) {
			// What the node serves now, asked live as a site upgrading from it
			// would: the number a publish here moves it on from.
			$served = ReleaseProvenance::offered((string)$node->get('mgn_site_url'));
			echo '<p>' . htmlspecialchars($node_name) . ' runs <strong>' . htmlspecialchars($running !== '' ? $running : 'an unknown version') . '</strong>; '
				. ($served['version'] !== ''
					? 'the newest release published there is <strong>' . htmlspecialchars($served['version']) . '</strong>.'
					: 'what it publishes could not be read (' . htmlspecialchars($served['error']) . ').')
				. '</p>';
		}
		echo '<p class="text-muted">Builds and signs release archives from the tree this node runs, as a job of '
			. 'its own agent. The version defaults to what the node is running, which is what a site that received '
			. 'its code republishes; the node refuses a number it may not mint.</p>';
		$pub_form = $page->getFormWriter('publish_on_node_form');
		$pub_form->begin_form();
		$pub_form->hiddeninput('action', '', ['value' => 'publish_upgrade']);
		$pub_form->hiddeninput(SmAdminCsrf::FIELD, '', ['value' => SmAdminCsrf::token()]);
		$pub_form->numberinput('version_major', 'Major', ['required' => true, 'value' => $pub_major, 'min' => 0]);
		$pub_form->numberinput('version_minor', 'Minor', ['required' => true, 'value' => $pub_minor, 'min' => 0]);
		$pub_form->numberinput('version_patch', 'Patch', ['required' => true, 'value' => $pub_patch, 'min' => 0]);
		if ($apply_target !== '') {
			$pub_form->hiddeninput('apply_target', '', ['value' => $apply_target]);
		}
		$pub_form->textarea('release_notes', 'Release notes', ['required' => true, 'rows' => 3,
			'placeholder' => 'What this release carries...']);
		// Ahead of Apply and publish the draft covers the version that brings in.
		echo ReleaseNotesDrafter::buttonHtml('#publish_on_node_form textarea[name="release_notes"]', $apply_target, $node);
		// Only the management node that serves the fleet's release can roll it out.
		if ($node->is_self()) {
			StagedRolloutRunner::node_boxes($pub_form, StagedRolloutRunner::deploy_all_plan());
		}
		if (!$already_published) {
			$pub_form->submitbutton('btn_publish_on_node', 'Publish on ' . htmlspecialchars($node_name));
		}
		if ($apply_target !== '') {
			echo ' ';
			$pub_form->submitbutton('btn_apply_and_publish', 'Apply and publish', ['class' => 'btn btn-outline-primary']);
			echo '<p class="text-muted small mt-2 mb-0">Apply and publish applies ' . htmlspecialchars($apply_target)
				. ' to this node, then publishes the version the node reaches with these notes; the version boxes are not used. '
				. 'The publish starts within a minute of the apply finishing, and only if the apply succeeded '
				. '(its checks passed and nothing was rolled back).</p>';
		}
		$pub_form->end_form();
		$page->end_box();
		}
	} elseif ($node->is_self() && JobCommandBuilder::has_primitive($node, 'publish_upgrade') && !$node->reports_management_status()) {
		// The agent could run a publish but has not yet said whether this is
		// a management node — an agent that predates the fact. Say so rather
		// than silently hiding an action the operator may be looking for.
		$page->begin_box(['title' => 'Publish Release on This Node']);
		echo '<p class="mb-0 text-muted">Publishing is offered once this node reports whether the Server Manager '
			. 'plugin is active there, which its agent does on every poll from 1.37.0 (this one is '
			. htmlspecialchars((string)($node->get('mgn_agent_version') ?: 'not reporting a version'))
			. '). Its next poll settles it.</p>';
		$page->end_box();
	}

