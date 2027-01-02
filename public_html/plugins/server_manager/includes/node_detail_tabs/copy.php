<?php
/**
 * node_detail — Copy tab partial (specs/site_copy.md WP8).
 *
 * Copy this site onto a new server and keep it there, dormant and current:
 * the preflight, the two ways to get the new server (this management node
 * creates it, or the owner brings one and runs the command shown), the join,
 * each copy run's steps, the census comparison, the look link, Copy again and
 * Discard. A copy comes from the running site, or from its backups alone when
 * its server is dead (WP10). Then the switch-over: Switch over, Move the
 * address, the way back and Keep the switch-over, the address moving through
 * the proxy (WP7a, asking for the DNS token, which is held, sealed, until the
 * switch-over ends), by an IP swap at Linode (WP12), or, from backups, by the owner's own DNS
 * change.
 * SiteCopyRunner does the work, moved by the Advance Site Copies task; this
 * page only shows it, and reloads itself while a copy is moving.
 *
 * In scope: $node, $page, $session, $base_url, $node_name, $page_regex,
 * $skip_joinery, $tab.
 *
 * @version 1.51 - the approval the copy waits for names the new server's address; the switch-over says before the press
 *                 whether the old server will forward
 * @version 1.50 - a switch-over whose copy starts first says so: its stage, its press, the records its owner changes
 *                 once it has started, and a start tried again before the address has moved; another DNS token can be
 *                 entered in place of the held one
 * @version 1.49 - an IPv6 address is put in brackets by IpAddress::inUrl(), the one rule for it
 * @version 1.48 - the rows and boxes that ask for something stand out again: their classes had no rule
 * @version 1.47 - says how long visitors take to follow through the proxy, and that a move that did not finish was put back
 * @version 1.46 - no look box once the copy is the site; the steps' names are the runner's (SiteCopyRunner::STEP_NAMES)
 * @version 1.45 - a site the copy serves is not called frozen while the old server is let go; every step has a name
 * @version 1.44 - a proof asked at the copy's own address does not say the site's name reached the copy
 * @version 1.43 - the Switch-over box trimmed: what still names the old address folds away, one line says when
 *                 Keep opens, the way back says what is lost and nothing more
 * @version 1.42 - a switch-over shows its three stages, which one this is and whether it waits on a press, above the
 *                 steps and in its box; the frozen line is not shown once the address names the copy and it is
 *                 starting; a press after the first uses the DNS token held for the switch-over and asks for none
 * @version 1.41 - a dormant copy's tab says only what a press needs: finished steps fold away, the ways not open
 *                 fold into one line, what will still name the old address folds under each way, and every
 *                 paragraph is cut to its facts; the agent key shows only while a join or an export needs it
 * @version 1.40 - the look at a copy on its own server is one link at the copy's address; the hosts-file line is the
 *                 second way, for a passkey sign-in, and stays the only way for a copy on a shared host
 * @version 1.39 - the start of a copy says only what a choice needs: reasons and refused ways sit behind a disclosure
 * @version 1.38 - whether a hand copy's install.sh keeps root login is read from its release against KEEP_ROOT_LOGIN_MIN_VERSION
 * @version 1.37 - names the variables node_detail.php sets; the switch-over wording flags start false
 * @version 1.36 - the reload while a copy runs is data-jy-reload-after
 * @version 1.35 - a press that asks first is submitbutton's confirm; the button posts copy_confirm=1 (no inline handler)
 * @version 1.34 - the root-login sentence only for a release whose install.sh turns it off (B115)
 * @version 1.33 - the owner's own-server command says it turns root SSH login off, and how to keep it
 * @version 1.32 - an old container whose host did not answer is said owed, before and after the switch-over is kept (B103)
 * @version 1.31 - a kept IP swap whose copy's IPv6 was not named in reverse DNS says what to do (B45)
 * @version 1.30 - a container source's certificate staged by its host for the export, and cleared, are named
 * @version 1.29 - the ended note and the 'current as of' line give their times in UTC, as the rest of the tab does (B35)
 * @version 1.28 - a new server's plans are those the region shown sells (B31)
 * @version 1.27 - a manual switch's way back names each record to point back at the DNS host, before going back and
 *                  (in the notes) after, while DNS still names the copy (B28)
 * @version 1.26 - a DNS switch's records say the TTL the DNS host holds while they move, which can be longer
 *                  than the one asked for (B12)
 * @version 1.25 - each way the address can move lists what would still name this server's address after it
 *                (SiteCopyAddressFacts); the switch-over shows the list it started with and the copy's reverse DNS
 * @version 1.24 - a dormant copy made at an older release than its site's says so at once (stale_release)
 * @version 1.23 - a settle that stopped offers to try letting go of the old server again, or to keep the
 *                 switch-over as it is
 * @version 1.22 - every way the address can move is shown for each target before the copy is made (D6); the
 *                switch by DNS records, with its watch, and by hand for a running site too (D1); a copy onto a host
 *                comes from the running site or its backups (D5), and hosts with no agent are named once together;
 *                the encryption line replaces the Data root encrypted tick (specs/site_copy_final_test.md E1)
 * @version 1.21 - the region and size fields are each provider's, shown for the account chosen, from its driver; the
 *                swap names its provider (specs/site_copy_anything_to_anything.md D2, D8)
 * @version 1.20 - a copy onto a host's switch-over is described, confirmed and undone as the freeze and final copy it
 *                 is, not as a dead source's switch as of its last backup (B21); its discard says its host removes the
 *                 container, not that a server waits to be deleted at a provider (B23)
 * @version 1.19 - a site neither way can copy yet lists each way's reasons under its name, so a container
 *                 site's (from its backups) is shown (B18)
 * @version 1.18 - Copy onto a host: the hosts that can take a copy as a container, and why the others cannot; a copy
 *                 being installed on its host; its key page reached at the site's name through one hosts-file line;
 *                 the labels of the host's quiet steps (specs/site_container_engine.md D9)
 * @version 1.17 - an AAAA record left at the copy is named while DNS still names it, and not after the owner points
 *                it back (SiteCopyRunner::went_back_notes, B66)
 * @version 1.16 - the ended copy's banner keeps what going back noted (an AAAA record still at the copy): the copy is
 *                discarded minutes after, and the note went with it (B63)
 * @version 1.15 - a copy from the running site backs it up first: the note says so, and the step has its label (B53)
 * @version 1.14 - "Data root encrypted" on the new-server form where data_root_encryption_offered is on, ticked when
 *                 the first account offered is one of ours (specs/hosted_data_promise_disk_encryption.md C-2)
 * @version 1.13 - the Cloud account list is every account held, ours first with the default chosen (cloud_accounts_list)
 * @version 1.12 - the key page's note asks the owner to check the date the backup's provider says it was stored, says
 *               when a copy's release is too old for its page to show it, and the taken key's step shows the date the
 *               copy read
 * @version 1.11 - the source's root SSH keys are listed by fingerprint with a tick to carry them to the copy (WP15)
 * @version 1.10 - a kept switch-over's old container is named until it is removed and its host holds no
 *                  certificate of it, with Remove it from the host here (B5); no longer for a week only
 * @version 1.9 - the key step is one link, the copy's key look path, on a copy whose release answers it; a container
 *                 source's old container is stopped by the switch-over, and an irreversible press asks in the system
 *                 modal instead of a checkbox
 * @version 1.8 - a kept switch-over from a container points at Permanently Delete Site on the old row instead of
 *                 naming a server to delete (B58, site_copy.md WP14); the old row names the site by its name
 * @version 1.7 - the key step is two links at the copy's own address, opening in a new window: no hosts-file line
 * @version 1.6 - the size is a choice of plans with the source's own size chosen
 * @version 1.5 - cloud accounts named as the provider names them; an expired connection is not offered (B47)
 * @version 1.4 - the start box says what each way of copying needs in one line each; a copy from backups is not
 *                 only for a dead server: its start asks nothing, and the switch-over asks that the old server is off
 * @version 1.3 - the IP swap, the owner's own DNS change, and a copy from backups (site_copy.md WP12, WP10)
 * @version 1.2 - the switch-over and the way back
 * @version 1.1 - the region falls back to us-east
 * @version 1.0
 */
/**
 * Set by views/admin/node_detail.php, which includes this tab.
 * @var AdminPage $page
 * @var SessionControl $session
 * @var string $base_url
 */

$copy_h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };

$copy_verdict_badge = array(
	'pending' => 'secondary', 'running' => 'primary', 'passed' => 'success', 'failed' => 'danger', 'skipped' => 'secondary',
	'owed' => 'warning',
);
// An old container's stop its host did not take up (B103), in plain words.
$copy_owed_note = function (array $owed) use ($copy_h): string {
	return 'Its old container was not stopped: ' . $copy_h($owed['why'] ?? '') . '. '
		. (!empty($owed['job_id']) ? 'The stop stays queued on that host and runs if it answers again; until then, should it come back, '
			. 'the old container may start with it. ' : '')
		. 'Remove the old container with <strong>Permanently Delete Site</strong> on its old record.';
};

// A dormant copy's own row, or a switched-over site's old server, points at
// the tab where the copy is run.
if (in_array(trim((string)$node->get('mgn_install_state')), array('copy', 'retired'), true)) {
	$page->begin_box(['title' => 'Site copy']);
	$src_id = (int)$node->get('mgn_copy_of_node_id');
	echo '<p>' . (trim((string)$node->get('mgn_install_state')) === 'retired'
		? 'This is the old server of a site that switched over to a new one. The switch-over is kept or undone from the Copy tab of the site: '
		: 'This server is a dormant copy. It is made, refreshed and discarded from the Copy tab of the site it copies: ');
	$src_name = '';
	try { $src_name = (string)(new ManagedNode($src_id, TRUE))->get('mgn_name'); } catch (Exception $e) { }
	echo '<a href="/admin/server_manager/node_detail?mgn_managed_node_id=' . $src_id . '&tab=copy">'
		. $copy_h($src_name !== '' ? $src_name : 'the site') . '</a>.</p>';
	if (trim((string)$node->get('mgn_install_state')) === 'retired' && trim((string)$node->get('mgn_container_name')) !== '') {
		echo '<p>Once the switch-over is kept, remove this old container with <strong>Permanently Delete Site</strong> in '
			. 'the Actions menu. Its host removes it once it has held it stopped for ' . JobCommandBuilder::MOVED_SITE_MIN_DAYS
			. ' days and the domain reaches the new server, and removes nothing before.</p>';
	}
	$page->end_box();
	return;
}

// Read-only: the Advance Site Copies task moves the copy along every tick.
$site_copy = SiteCopy::live_for_source((int)$node->key);

if (!$site_copy) {
	// ── No copy: the preflight, and the two ways to start ──
	$ended_copy = SiteCopy::recently_ended_for_source((int)$node->key);
	$ended_server = $ended_copy ? SiteCopyRunner::server_to_delete($ended_copy) : '';
	// A kept switch-over's old container, until it is removed and its host
	// holds nothing of it: however long that takes.
	foreach (SiteCopyRunner::cleanup_left((int)$node->key) as $left) {
		$old = $left['node'];
		$old_url = '/admin/server_manager/node_detail?mgn_managed_node_id=' . (int)$old->key;
		$old_link = '<a href="' . $copy_h($old_url) . '">its old record</a>';
		if (!$left['removed']) {
			echo '<div class="alert alert-warning border">This site\'s old container is still on its host. Open ' . $old_link
				. ' and choose <strong>Permanently Delete Site</strong>. Its host removes it once it has held it stopped for '
				. JobCommandBuilder::MOVED_SITE_MIN_DAYS . ' days and the domain reaches this server.'
				. ($left['hold_owed'] ? '<br>' . $copy_owed_note($left['hold_owed']) : '') . '</div>';
			continue;
		}
		$old_host = '';
		try {
			$old_host = (string)JobCommandBuilder::decommission_host_node_for($old)->get('mgn_name');
		} catch (Exception $e) {
			// The name only decorates the sentence.
		}
		foreach ($left['certificates'] as $cert_name) {
			echo '<div class="alert alert-warning border">This site\'s old container is removed (' . $old_link . '), but its HTTPS '
				. 'certificate <code>' . $copy_h($cert_name) . '</code> is still on ' . $copy_h($old_host ?: 'its host')
				. ', which keeps trying to renew it.'
				. '<form method="post" action="' . $copy_h($old_url . '&tab=overview') . '" class="mt-2">'
				. '<input type="hidden" name="action" value="remove_site_certificate">'
				. '<input type="hidden" name="cert_name" value="' . $copy_h($cert_name) . '">' . SmAdminCsrf::field()
				. '<button type="submit" class="btn btn-sm btn-outline-danger">Remove it from the host</button></form></div>';
		}
	}
	if ($ended_server !== '') {
		echo '<div class="alert svm-alert-plain">The last copy of this site ended ('
			. $copy_h(strtolower($ended_copy->status_label())) . ', ' . $copy_h(LibraryFunctions::convert_time($ended_copy->get('scp_update_time'), 'UTC', 'UTC', 'M j, H:i')) . ' UTC'
			. '). If you have not yet, delete its server at the provider: <strong>' . $copy_h($ended_server) . '</strong>.</div>';
	}
	// What going back noted outlasts the copy: an AAAA record the owner
	// pointed at the copy still sends IPv6 visitors to that server (B63).
	foreach ($ended_copy ? SiteCopyRunner::went_back_notes($ended_copy->switch_record()) : array() as $note) {
		echo '<div class="alert alert-warning small">When it went back: ' . $copy_h($note) . '</div>';
	}
	// A kept swap whose copy's IPv6 is not named in reverse DNS says what to do (B45).
	$ended_rdns = $ended_copy && $ended_copy->status() === SiteCopy::STATUS_FINISHED
		? (string)($ended_copy->switch_record()['rdns_note'] ?? '') : '';
	if ($ended_rdns !== '' && !IpSwapMove::copy_ipv6_named($ended_rdns)) {
		echo '<div class="alert alert-warning small">When it was kept: ' . $copy_h($ended_rdns) . '</div>';
	}
	$page->begin_box(['title' => 'Copy this site to a new server']);
	// Two places a copy can come from: the running site, or its backups
	// alone. Each has its own preflight.
	$copy_from_notes = array();
	$copy_disk_note = '';
	$copy_from_refusals = array();
	foreach (array(SiteCopy::FROM_SOURCE, SiteCopy::FROM_BACKUPS) as $from) {
		$why = SiteCopyRunner::source_refusals($node, true, $from);
		if (!$why) {
			try {
				$chain = SiteCopyRunner::newest_chain($node, null);
				$copy_from_notes[$from] = ($from === SiteCopy::FROM_SOURCE
					? 'backed up first, so nothing is lost.'
					: 'as of ' . gmdate('M j, H:i', (int)strtotime($chain['time'])) . ' UTC; anything written since is lost.');
				$copy_disk_note = 'The new server needs about ' . BackupRunner::human(SiteCopyRunner::disk_needed($chain)) . ' free.';
			} catch (Exception $e) {
				$why[] = $e->getMessage();
			}
		}
		$copy_from_refusals[$from] = $why;
	}
	$copy_from_options = array();
	if (!$copy_from_refusals[SiteCopy::FROM_SOURCE]) {
		$copy_from_options[SiteCopy::FROM_SOURCE] = 'From this running site';
	}
	if (!$copy_from_refusals[SiteCopy::FROM_BACKUPS]) {
		$copy_from_options[SiteCopy::FROM_BACKUPS] = 'From its backups';
	}
	if (!$copy_from_options) {
		// Both ways, each under its name: a container site's only way is from
		// its backups, so that way's reason is the one its owner acts on. A
		// reason both ways give is said once.
		echo '<div class="alert alert-warning"><strong>This site cannot be copied yet.</strong>';
		$said = array();
		foreach (array(SiteCopy::FROM_SOURCE => 'From this running site', SiteCopy::FROM_BACKUPS => 'From its backups') as $from => $from_label) {
			$lines = array();
			foreach ($copy_from_refusals[$from] as $why) {
				if (!isset($said[$why])) {
					$said[$why] = true;
					$lines[] = '<li>' . $copy_h($why) . '</li>';
				}
			}
			if ($lines) {
				echo '<div class="mt-2">' . $copy_h($from_label) . ':</div><ul class="mb-0">' . implode('', $lines) . '</ul>';
			}
		}
		echo '</div>';
		$page->end_box();
		return;
	}
	echo '<p>The copy stays quiet until you switch over. ' . $copy_h($copy_disk_note) . '</p>';
	echo '<ul>';
	if (isset($copy_from_options[SiteCopy::FROM_SOURCE])) {
		echo '<li><strong>From this running site:</strong> ' . $copy_h($copy_from_notes[SiteCopy::FROM_SOURCE])
			. ' Approved with the recovery key on this site\'s Backups page.</li>';
	} else {
		echo '<li class="text-muted"><strong>From this running site:</strong> not available. '
			. $copy_h(implode(' ', $copy_from_refusals[SiteCopy::FROM_SOURCE])) . '</li>';
	}
	if (isset($copy_from_options[SiteCopy::FROM_BACKUPS])) {
		echo '<li><strong>From its backups:</strong> ' . $copy_h($copy_from_notes[SiteCopy::FROM_BACKUPS])
			. ' The recovery key is typed on the new server\'s page.</li>';
	}
	echo '</ul>';
	$page->end_box();

	// Where the copy comes from, on both start forms: a choice only when both
	// ways are open.
	$copy_from_fields = function ($fw) use ($copy_from_options) {
		if (count($copy_from_options) === 1) {
			$fw->hiddeninput('copy_from', ['value' => (string)array_key_first($copy_from_options)]);
			return;
		}
		$fw->dropinput('copy_from', 'Copy', ['options' => $copy_from_options]);
	};
	// Every way the address could move to a target, before the copy is made
	// (specs/site_copy_anything_to_anything.md D6).
	$copy_methods_html = function (array $target) use ($node, $copy_h) {
		$can = array();
		$cannot = array();
		$swap_provider = (string)($target['provider'] ?? '');
		foreach (SiteCopyMethods::for_target($node, $target) as $method => $why) {
			if ($why) {
				$cannot[] = '<li>Not ' . $copy_h(SiteCopyMethods::label($method, $swap_provider)) . ': '
					. $copy_h(implode(' ', $why)) . '</li>';
			} else {
				$can[] = $copy_h(SiteCopyMethods::label($method, $swap_provider));
			}
		}
		return '<p class="small mb-1"><strong>The address moves</strong> ' . ($can ? implode('; or ', $can) . '.' : 'no way yet.') . '</p>'
			. ($cannot ? '<details class="small text-muted mb-2"><summary>' . count($cannot) . ' other way'
				. (count($cannot) === 1 ? '' : 's') . ' not open</summary><ul class="mb-0">' . implode('', $cannot) . '</ul></details>' : '');
	};

	// Create it for me
	$page->begin_box(['title' => 'Create the new server for me']);
	$src_provision = class_exists('CustomerCloudProvision') ? CustomerCloudProvision::latest_for_node($node->key) : null;
	$settings_g = Globalvars::get_instance();
	$targets = HeldCloudAccounts::targets();
	$account_options = $targets['options'];
	if ($targets['unusable']) {
		echo '<details class="small text-muted mb-2"><summary>' . count($targets['unusable']) . ' account'
			. (count($targets['unusable']) === 1 ? '' : 's') . ' not offered</summary><ul class="mb-0">';
		foreach ($targets['unusable'] as $why) {
			echo '<li>' . $copy_h($why) . '</li>';
		}
		echo '</ul></details>';
	}
	if (!$account_options) {
		echo '<p class="text-muted">No cloud account is available. Add one in '
			. '<a href="/admin/server_manager/provisioning_setup?tab=hosting">Provisioning Setup</a>.</p>';
	} else {
		// Each provider has its own regions and plans: a pair of fields per
		// provider among the accounts, shown for the account chosen.
		$copy_providers = array();
		foreach (array_keys($account_options) as $copy_key) {
			$copy_providers[HeldCloudAccounts::provider_of_key((string)$copy_key) ?: 'linode'][] = (string)$copy_key;
		}
		$copy_rules = array();
		$copy_default_regions = array();
		foreach ($copy_providers as $copy_p => $copy_keys_of) {
			foreach ($copy_keys_of as $copy_key) {
				$copy_rules[$copy_key] = ['show' => ['copy_region_' . $copy_p, 'copy_type_' . $copy_p], 'hide' => []];
				foreach (array_keys($copy_providers) as $copy_other) {
					if ($copy_other !== $copy_p) {
						$copy_rules[$copy_key]['hide'][] = 'copy_region_' . $copy_other;
						$copy_rules[$copy_key]['hide'][] = 'copy_type_' . $copy_other;
					}
				}
			}
		}
		$fw = $page->getFormWriter('copy_new_server_form', [
			'values' => ['copy_account' => $targets['default']],
			'action' => $base_url . '&tab=copy',
		]);
		$fw->begin_form();
		$fw->hiddeninput('action', ['value' => 'copy_new_server']);
		echo SmAdminCsrf::field();
		$copy_from_fields($fw);
		$fw->dropinput('copy_account', 'Cloud account', ['options' => $account_options, 'required' => true,
			'visibility_rules' => count($copy_providers) > 1 ? $copy_rules : []]);
		foreach ($copy_providers as $copy_p => $copy_keys_of) {
			$copy_label = ComputeDriverRegistry::label($copy_p);
			// The plans to choose from, read with the first account of this
			// provider, with this site's own size chosen. A container reports
			// its whole shared server's memory, so a container site is the one
			// most often copied onto a smaller plan.
			$copy_driver = null;
			try {
				$copy_driver = OperatorCloudAccount::driver_for(HeldCloudAccounts::resolve($copy_keys_of[0])['token'], $copy_p);
			} catch (Exception $e) {
				$copy_driver = null;
			}
			$copy_default_region = $copy_driver instanceof CloudInstanceTypes ? $copy_driver->defaultRegion() : '';
			if ($copy_p === ProvisionCustomerCloud::CLOUD_SETTINGS_PROVIDER) {
				$copy_default_region = $settings_g->get_setting('server_manager_customer_cloud_region') ?: $copy_default_region;
			}
			if ($src_provision && (string)$src_provision->get('cvp_provider') === $copy_p && $src_provision->get('cvp_region')) {
				$copy_default_region = (string)$src_provision->get('cvp_region');
			}
			$copy_default_regions[$copy_p] = $copy_default_region;
			// The plans the region shown sells: a provider can withdraw a plan
			// from one region and sell it in another.
			$copy_plans = array();
			if ($copy_driver instanceof CloudInstanceTypes) {
				try {
					$copy_plans = $copy_driver->instanceTypes($copy_default_region);
				} catch (Exception $e) {
					$copy_plans = array();
				}
			}
			$copy_same = '';
			try {
				$copy_same = SiteCopyRunner::same_size_type($node, (string)array_key_last($copy_from_options),
					function () use ($copy_plans) { return $copy_plans; }, $copy_p);
			} catch (Exception $e) {
				$copy_same = '';
			}
			$fw->textinput('copy_region_' . $copy_p, 'Region' . (count($copy_providers) > 1 ? ' at ' . $copy_label : ''),
				['value' => $copy_default_region,
				'helptext' => $copy_default_region !== '' ? '' : $copy_label . '\'s region id.']);
			if ($copy_plans) {
				$copy_plan_options = array();
				foreach ($copy_plans as $plan) {
					$copy_plan_options[$plan['id']] = $plan['id'] . ' — ' . round($plan['memory_mb'] / 1024) . ' GB memory, '
						. round($plan['disk_mb'] / 1024) . ' GB disk' . ($plan['id'] === $copy_same ? ' (this site\'s size)' : '');
				}
				$fw->dropinput('copy_type_' . $copy_p, 'Size' . (count($copy_providers) > 1 ? ' at ' . $copy_label : ''),
					['options' => $copy_plan_options,
					'value' => $copy_same !== '' ? $copy_same : (string)array_key_first($copy_plan_options),
					'helptext' => $node->get('mgn_container_name') ? 'Its size is its whole shared server\'s; a smaller plan often fits.' : '']);
			} else {
				$fw->textinput('copy_type_' . $copy_p, 'Instance type' . (count($copy_providers) > 1 ? ' at ' . $copy_label : ''),
					['value' => $copy_same,
					'helptext' => $copy_label . '\'s plan list did not answer. Its plan id'
						. ($copy_driver instanceof CloudInstanceTypes ? ', such as ' . $copy_driver->defaultInstanceType($copy_default_region) : '') . '.']);
			}
		}
		// The source's root SSH keys: shown by fingerprint, carried only when ticked.
		$copy_keys = SiteCopyRunner::source_root_keys($node);
		$copy_carry = array();
		if ($copy_keys['known'] && $copy_keys['keys']) {
			echo '<p><strong>Root SSH keys on this site\'s server</strong></p><ul>';
			foreach ($copy_keys['keys'] as $k) {
				echo '<li><code>' . $copy_h($k['fingerprint']) . '</code>' . ($k['comment'] !== '' ? ' ' . $copy_h($k['comment']) : '')
					. ($k['carry'] ? '' : ' — has restrictions, not carried') . '</li>';
				if ($k['carry']) {
					$copy_carry[] = $k['fingerprint'];
				}
			}
			echo '</ul>';
			if ($copy_carry) {
				$fw->hiddeninput('copy_key_fingerprints', ['value' => implode(',', $copy_carry)]);
				$fw->checkboxinput('copy_carry_root_keys', 'Carry these SSH keys to the copy (not recommended)', [
					'helptext' => 'Without them root cannot log in to the copy; it is reached through its agent.']);
			}
		} elseif (!$copy_keys['known']) {
			echo '<p class="small text-muted">The copy gets no root SSH keys: this server has not reported its own.</p>';
		}
		// One layer of encryption, never two, decided by where the server is
		// born and never ticked (specs/site_copy_final_test.md E1).
		$copy_said = array();
		foreach (array_keys($account_options) as $copy_key) {
			$copy_mode = strpos((string)$copy_key, 'oca:') === 0 ? 'operator' : 'customer';
			$copy_said[$copy_mode] = SiteCopyRunner::copy_encryption($node, $copy_mode)['says'];
		}
		echo '<p class="small"><strong>Encryption.</strong> ';
		if (count($copy_said) > 1) {
			echo 'In one of our accounts: ' . $copy_h($copy_said['operator']) . ' In its owner\'s account: ' . $copy_h($copy_said['customer']);
		} else {
			echo $copy_h((string)reset($copy_said));
		}
		echo '</p>';
		$fw->submitbutton('btn_copy_new', 'Create the server and copy');
		$fw->end_form();
		// One line when every account moves the address the same ways; else one per account.
		$copy_moves = array();
		foreach ($account_options as $copy_key => $copy_account_label) {
			$copy_p = HeldCloudAccounts::provider_of_key((string)$copy_key) ?: 'linode';
			$copy_moves[(string)$copy_account_label] = $copy_methods_html(array('kind' => SiteCopyMethods::TARGET_MADE,
				'account' => (string)$copy_key, 'provider' => $copy_p, 'region' => (string)($copy_default_regions[$copy_p] ?? '')));
		}
		$copy_moves_same = count(array_unique(array_map('strip_tags', array_map(function ($html) {
			return (string)preg_replace('#<details.*</details>#s', '', $html);
		}, $copy_moves)))) === 1;
		echo '<div class="mt-3">';
		foreach ($copy_moves as $copy_account_label => $copy_move_html) {
			echo $copy_moves_same ? '' : '<p class="small mb-0">' . $copy_h($copy_account_label) . '</p>';
			echo $copy_move_html;
			if ($copy_moves_same) {
				break;
			}
		}
		echo '</div>';
	}
	$page->end_box();

	// I'll bring a server
	$page->begin_box(['title' => 'I\'ll bring a server']);
	echo '<p>Any fresh Ubuntu server. The next page gives the commands to run on it as root. Encryption: its provider\'s.</p>';
	echo $copy_methods_html(array('kind' => SiteCopyMethods::TARGET_BROUGHT));
	$fw = $page->getFormWriter('copy_own_server_form', ['action' => $base_url . '&tab=copy']);
	$fw->begin_form();
	$fw->hiddeninput('action', ['value' => 'copy_own_server']);
	echo SmAdminCsrf::field();
	$copy_from_fields($fw);
	$fw->submitbutton('btn_copy_own', 'Copy to a server I bring', ['class' => 'btn btn-outline-primary']);
	$fw->end_form();
	$page->end_box();

	// Onto a host, as a container there (specs/site_container_engine.md D9):
	// a running site is frozen and copied once more at the switch-over, so
	// nothing written meanwhile is lost; a dead one is not (D5).
	$page->begin_box(['title' => 'Copy onto a host']);
	$copy_host_from = (string)array_key_first($copy_from_options);
	$host_options = array();
	$host_refused = array();
	$host_agentless = array();
	foreach (new MultiManagedHost(array('deleted' => false), array('mgh_name' => 'ASC')) as $copy_host) {
		// A host with no agent of its own takes nothing; named once, together.
		if (!$copy_host->host_node()) {
			$host_agentless[] = (string)$copy_host->get('mgh_name');
			continue;
		}
		$why = SiteCopyRunner::host_refusals($node, $copy_host, $copy_host_from);
		if ($why) {
			$host_refused[(string)$copy_host->get('mgh_name')] = $why;
		} else {
			$host_options[(int)$copy_host->key] = $copy_host->get('mgh_name') . ' (' . $copy_host->get('mgh_host') . ')';
		}
	}
	echo '<p>As a container on one of your engine hosts. The recovery key is typed on the copy\'s page. Encryption: the host\'s.</p>';
	if ($host_options) {
		$fw = $page->getFormWriter('copy_on_host_form', ['action' => $base_url . '&tab=copy']);
		$fw->begin_form();
		$fw->hiddeninput('action', ['value' => 'copy_on_host']);
		echo SmAdminCsrf::field();
		$copy_from_fields($fw);
		$fw->dropinput('copy_host', 'Host', ['options' => $host_options, 'required' => true]);
		$fw->submitbutton('btn_copy_on_host', 'Copy onto this host', ['class' => 'btn btn-outline-primary']);
		$fw->end_form();
		echo '<div class="mt-3">' . $copy_methods_html(array('kind' => SiteCopyMethods::TARGET_HOST)) . '</div>';
	} else {
		echo '<p class="text-muted">No host can take it now.</p>';
	}
	if ($host_refused || $host_agentless) {
		echo '<details class="small text-muted"><summary>Why not ' . (count($host_refused) + count($host_agentless))
			. ' other host' . (count($host_refused) + count($host_agentless) === 1 ? '' : 's') . '</summary><ul class="mb-0">';
		foreach ($host_refused as $host_name => $why) {
			echo '<li><strong>' . $copy_h($host_name) . ':</strong> ' . $copy_h(implode(' ', $why)) . '</li>';
		}
		if ($host_agentless) {
			echo '<li>' . $copy_h('No agent paired here: ' . implode(', ', $host_agentless) . '.') . '</li>';
		}
		echo '</ul></details>';
	}
	$page->end_box();
	return;
}

// ── A copy exists ──
$copy_status = $site_copy->status();
$copy_node = SiteCopyRunner::copy_row($site_copy, false);
$copy_provision = SiteCopyRunner::provision($site_copy);

$page->begin_box(['title' => 'Copy of this site']);
$status_class = array('waiting' => 'info', 'copying' => 'primary', 'dormant' => 'success', 'halted' => 'warning');
echo '<p><span class="badge bg-' . ($status_class[$copy_status] ?? 'secondary') . '">' . $copy_h($site_copy->status_label()) . '</span> ';
echo 'Release ' . $copy_h($site_copy->get('scp_release'));
if ($copy_node) {
	echo ' · server <a href="/admin/server_manager/node_detail?mgn_managed_node_id=' . (int)$copy_node->key . '">'
		. $copy_h($copy_node->get('mgn_name')) . '</a> at ' . $copy_h($copy_node->get('mgn_host'));
	if ($copy_node->get('mgn_agent_public_key') && in_array($copy_status, array(SiteCopy::STATUS_WAITING, SiteCopy::STATUS_COPYING), true)) {
		$fpr = AgentJoinRequest::fingerprint((string)base64_decode((string)$copy_node->get('mgn_agent_public_key')));
		echo ' · agent key <code>' . $copy_h(AgentJoinRequest::display_fingerprint($fpr)) . '</code>';
	}
}
echo '</p>';
if ($site_copy->get('scp_last_copied_time')) {
	echo '<p>As of the backup of <strong>' . $copy_h(LibraryFunctions::convert_time($site_copy->get('scp_chain_time'), 'UTC', 'UTC', 'M j, H:i'))
		. ' UTC</strong>.</p>';
}
if ($copy_status === SiteCopy::STATUS_HALTED && $site_copy->get('scp_halt_reason')) {
	echo '<div class="alert alert-warning"><strong>Stopped.</strong> ' . $copy_h($site_copy->get('scp_halt_reason')) . '</div>';
}
// A site that took a release since its copy was made: said as soon as it is
// known, not first at the Refresh or the switch-over.
$copy_stale = $copy_status === SiteCopy::STATUS_DORMANT ? SiteCopyRunner::stale_release($site_copy) : null;
if ($copy_stale !== null) {
	echo '<div class="alert alert-warning"><strong>This copy is out of date.</strong> ' . $copy_h($copy_stale) . '</div>';
}

if ($copy_status === SiteCopy::STATUS_WAITING) {
	if ($site_copy->on_host()) {
		$install_job_id = (int)$site_copy->get('scp_install_job_id');
		echo '<p>The host is installing the copy as a container' . ($install_job_id
			? ' (<a href="/admin/server_manager/job_detail?job_id=' . $install_job_id . '">job #' . $install_job_id . '</a>)' : '')
			. ': it builds the copy\'s image, then starts it quiet. Its agent then asks to join, and is let in when it carries '
			. 'the key its install showed.</p>';
	} elseif ($copy_provision) {
		echo '<p>This management node is creating the server (' . $copy_h($copy_provision->get('cvp_instance_type')) . '): <strong>'
			. $copy_h($copy_provision->get('cvp_status')) . '</strong>';
		if ($copy_provision->get('cvp_instance_ip')) {
			echo ' at ' . $copy_h($copy_provision->get('cvp_instance_ip'));
		}
		if ($copy_provision->get('cvp_error')) {
			echo ' — ' . $copy_h($copy_provision->get('cvp_error'));
		}
		echo '. Its install takes a few minutes and ends quiet; its agent then asks to join.</p>';
	} else {
		echo '<p>On a fresh Ubuntu server, as root, run:</p>';
		echo '<pre class="bg-light p-2" style="white-space: pre-wrap; word-break: break-all;">'
			. $copy_h(SiteCopyRunner::owner_command($site_copy)) . '</pre>';
		// Its release's install.sh turns root login off only from KEEP_ROOT_LOGIN_MIN_VERSION (B115).
		$copy_release = (string)$site_copy->get('scp_release');
		$copy_keeps_root = $copy_release !== '' && version_compare($copy_release, JobCommandBuilder::KEEP_ROOT_LOGIN_MIN_VERSION, '<');
		echo '<p>It installs this site\'s release under the same site name and domain, ends quiet, and asks to join here. '
			. ($copy_keeps_root ? ''
				: 'It turns SSH login off for every account on that server (your provider\'s web console still logs in as root); to keep it, add '
				. '<code>--keep-root-login</code> to the <code>install.sh -y -q server</code> line. ')
			. 'Then run <code>joinery-agent status</code> on that server and approve below only the request whose fingerprint is the same.</p>';
	}
	$joins = SiteCopyRunner::candidate_joins($site_copy);
	if ($joins) {
		echo '<table class="table table-sm"><thead><tr><th>Asks to join</th><th>From</th><th>Fingerprint</th><th></th></tr></thead><tbody>';
		foreach ($joins as $request) {
			echo '<tr><td>' . $copy_h($request->get('ajr_claimed_name')) . '</td>';
			echo '<td>' . $copy_h($request->get('ajr_source_ip')) . '</td>';
			echo '<td><code>' . $copy_h(AgentJoinRequest::display_fingerprint((string)$request->get('ajr_fingerprint'))) . '</code></td>';
			echo '<td><form method="post" action="' . $copy_h($base_url . '&tab=copy') . '">';
			echo '<input type="hidden" name="action" value="copy_approve_join">';
			echo '<input type="hidden" name="ajr_agent_join_request_id" value="' . (int)$request->key . '">';
			echo SmAdminCsrf::field();
			echo '<button type="submit" class="btn btn-sm btn-primary">Approve as this copy</button></form></td></tr>';
		}
		echo '</tbody></table>';
	} elseif ($copy_node && $copy_node->get('mgn_agent_public_key')) {
		echo '<p>The copy\'s agent has joined. The first copy run starts when it reports what it can do, within a minute or two.</p>';
	}
}

// A switch-over is three stages, each with its own list of steps. Which one
// this is, and whether it waits on a press, is said above the steps and in
// the Switch-over box: without it a new stage's list reads as starting over.
$copy_stage = 0;
$copy_stage_state = '';
if (SiteCopyRunner::in_switch_over($site_copy) || in_array($copy_status, array(SiteCopy::STATUS_SWITCHED, SiteCopy::STATUS_SETTLING), true)) {
	$copy_stage_phase = (string)($site_copy->switch_record()['phase'] ?? '');
	if ($copy_status === SiteCopy::STATUS_FREEZING) {
		list($copy_stage, $copy_stage_state) = array(1, 'running');
	} elseif ($copy_status === SiteCopy::STATUS_READY) {
		list($copy_stage, $copy_stage_state) = array(2, 'waits for you');
	} elseif ($copy_status === SiteCopy::STATUS_STARTING) {
		list($copy_stage, $copy_stage_state) = array(2, 'running');
	} elseif ($copy_status === SiteCopy::STATUS_SWITCHED) {
		list($copy_stage, $copy_stage_state) = array(3, 'waits for you');
	} elseif ($copy_status === SiteCopy::STATUS_SETTLING) {
		list($copy_stage, $copy_stage_state) = array(3, 'running');
	} elseif ($copy_status === SiteCopy::STATUS_HALTED) {
		list($copy_stage, $copy_stage_state) = array($copy_stage_phase === 'settle' ? 3 : ($copy_stage_phase === 'start' ? 2 : 1), 'stopped');
	}
}
$copy_by_hand = (string)($site_copy->switch_record()['method'] ?? '') === SiteCopyRunner::METHOD_MANUAL;
$copy_stage_names = array(
	1 => $site_copy->from_backups() && !$site_copy->on_host() ? 'Check the copy' : 'Freeze the site and copy it one last time',
	2 => !SiteCopyRunner::starts_first($site_copy) ? 'Move the address and start the copy'
		: ($copy_by_hand ? 'Start the copy' : 'Start the copy and move the address'),
	3 => SiteCopyRunner::starts_first($site_copy) && $copy_by_hand ? 'Change the records and keep the switch-over' : 'Keep the switch-over',
);

$copy_steps = $site_copy->steps();
// A finished run needs no reading: its steps fold away. One under way, stopped or with a step not passed stays open.
$copy_steps_fold = $copy_steps && $copy_status === SiteCopy::STATUS_DORMANT && !SiteCopyRunner::in_switch_over($site_copy)
	&& !array_filter($copy_steps, function ($s) { return ($s['verdict'] ?? '') !== 'passed'; });
if ($copy_steps) {
	if ($copy_steps_fold) {
		echo '<details class="mb-2"><summary>All ' . count($copy_steps) . ' steps passed</summary>';
	}
	if ($copy_stage > 0) {
		// The steps listed are the last stage that ran: the one before, while
		// the next waits on a press.
		$copy_steps_stage = $copy_stage_state === 'waits for you' ? $copy_stage - 1 : $copy_stage;
		echo '<p class="mb-1"><strong>Stage ' . $copy_steps_stage . ' of 3: ' . $copy_h(lcfirst($copy_stage_names[$copy_steps_stage])) . '.</strong>'
			. ($copy_stage_state === 'waits for you' ? ' <span class="text-muted">Finished. Stage ' . $copy_stage . ' waits for you, below.</span>' : '')
			. '</p>';
	}
	echo '<table class="table table-sm"><thead><tr><th>Step</th><th>Job</th><th>State</th><th></th></tr></thead><tbody>';
	foreach ($copy_steps as $s) {
		echo '<tr><td>' . $copy_h(SiteCopyRunner::step_name($s)) . '</td><td>';
		if (!empty($s['job_id'])) {
			echo '<a href="/admin/server_manager/job_detail?job_id=' . (int)$s['job_id'] . '">#' . (int)$s['job_id'] . '</a>';
		}
		echo '</td><td><span class="badge bg-' . ($copy_verdict_badge[$s['verdict']] ?? 'secondary') . '">' . $copy_h($s['verdict']) . '</span></td>';
		echo '<td>' . $copy_h($s['reason'] ?? '') . '</td></tr>';
		if ($s['op'] === 'copy_take_key' && $s['verdict'] === 'running' && $copy_node && $site_copy->on_host()) {
			// A shared host answers by name only: the key page is reached at the
			// site's name, pointed at the host by one hosts-file line.
			$key_domain = SiteCopyRunner::site_domain($node);
			echo '<tr><td colspan="4" class="svm-cell-info"><strong>Waiting for the backup\'s recovery key.</strong> Point your computer at '
				. 'the copy\'s host with one hosts-file line, <code>' . $copy_h($copy_node->get('mgn_host') . ' ' . $key_domain) . '</code>, then '
				. '<a href="' . $copy_h('https://' . $key_domain . $site_copy->get('scp_look_path') . '/key') . '" target="_blank" rel="noopener">open '
				. 'the copy\'s key page</a>, accept the certificate warning (the copy has a placeholder until the switch-over), then check the '
				. 'backup, the date its storage provider says it was stored, and the key\'s fingerprint it names, and paste the recovery key. '
				. 'It stays in your browser; this management node never sees it. Take the hosts-file line out once you are done.</td></tr>';
		} elseif ($s['op'] === 'copy_take_key' && $s['verdict'] === 'running' && $copy_node) {
			// The key page needs no hosts-file line: it answers at the copy's
			// own address, the look link's cookie included (the certificate
			// warning is the copy's placeholder, accepted once).
			$copy_ip = (string)$copy_node->get('mgn_host');
			$copy_ip_host = IpAddress::inUrl((string)$copy_ip);
			$look_url = 'https://' . $copy_ip_host . $site_copy->get('scp_look_path');
			$key_note = 'check the backup, the date its storage provider says it was stored, and the key\'s fingerprint it '
				. 'names, and paste the recovery key. It stays in your browser; this management node never sees it.';
			if (version_compare((string)$site_copy->get('scp_release'), JobCommandBuilder::COPY_KEY_DATE_MIN_VERSION, '<')) {
				// The page comes with the source's release.
				$key_note .= ' This copy\'s release is older than its page\'s stored date, so the page will not show when the '
					. 'backup was stored. The copy still checks the backup at its provider, and the date shows here once the key is taken.';
			}
			if (version_compare((string)$site_copy->get('scp_release'), JobCommandBuilder::COPY_KEY_LOOK_MIN_VERSION, '>=')) {
				// One link: the key look path sets the look cookie and lands on
				// the key page. The copy's home page has no accounts yet.
				echo '<tr><td colspan="4" class="svm-cell-info"><strong>Waiting for the backup\'s recovery key.</strong> '
					. '<a href="' . $copy_h($look_url . '/key') . '" target="_blank" rel="noopener">Open the copy\'s key page</a>, '
					. 'accept the certificate warning (the copy has no certificate of its own yet), then ' . $key_note . '</td></tr>';
			} else {
				echo '<tr><td colspan="4" class="svm-cell-info"><strong>Waiting for the backup\'s recovery key.</strong><ol class="mb-1">'
					. '<li><a href="' . $copy_h($look_url) . '" target="_blank" rel="noopener">Open the copy</a> and accept the certificate '
					. 'warning (the copy has no certificate of its own yet). Close that page: the copy has no accounts yet.</li>'
					. '<li><a href="' . $copy_h('https://' . $copy_ip_host . '/copy-key') . '" target="_blank" rel="noopener">Open its key '
					. 'page</a>, ' . $key_note . '</li></ol></td></tr>';
			}
		}
		if ($s['op'] === 'copy_take_key' && $s['verdict'] === 'passed' && !empty($s['job_id'])) {
			// What the copy read at the backup's provider, relayed through this
			// management node: a record of the run, not the proof (that was the
			// copy's own page).
			try {
				$take_job = new ManagementJob((int)$s['job_id'], TRUE);
				$taken = json_decode((string)$take_job->get('mjb_result'), true);
			} catch (Exception $e) {
				$taken = null;
			}
			if (is_array($taken) && ($taken['stored_at'] ?? '') !== '' && ($taken['stored_time'] ?? '') !== '') {
				echo '<tr><td colspan="4" class="small text-muted">The copy read the backup at ' . $copy_h($taken['stored_at'])
					. ': stored ' . $copy_h(gmdate('Y-m-d H:i', strtotime($taken['stored_time']))) . ' UTC, newest run '
					. $copy_h(gmdate('Y-m-d H:i', strtotime((string)$taken['run_time']))) . ' UTC (as the copy reported it).</td></tr>';
			} elseif (is_array($taken) && ($taken['run_time'] ?? '') !== '') {
				echo '<tr><td colspan="4" class="small text-muted">The copy could not check when the backup was stored: its storage '
					. 'is not at a provider the copy knows.</td></tr>';
			}
		}
		if ($s['op'] === 'copy_export' && $s['verdict'] === 'running') {
			$approve_url = rtrim((string)$node->get('mgn_site_url'), '/') . '/admin/admin_backups';
			// The addresses the site would forward its visitors to, as the job asks for them.
			$asked_to = array();
			if (!empty($s['job_id'])) {
				try {
					$asked = json_decode((string)(new ManagementJob((int)$s['job_id'], TRUE))->get('mjb_parameters'), true);
					$asked_to = is_array($asked) ? array_filter((array)($asked['forward_to'] ?? array()), 'is_string') : array();
				} catch (Exception $e) {
					// The sentence goes without them.
				}
			}
			echo '<tr><td colspan="4" class="svm-cell-info">Waiting for this site\'s owner to approve the export at '
				. '<a href="' . $copy_h($approve_url) . '" target="_blank" rel="noopener">' . $copy_h($approve_url) . '</a>'
				. '. The statement there names the copy by its key fingerprint; it must match the one above.'
				. ($asked_to ? ' It also names the new server\'s address, ' . $copy_h(implode(' and ', $asked_to))
					. ': the only place this site will send its visitors if you switch over.' : '') . '</td></tr>';
		}
	}
	echo '</tbody></table>';
	if ($copy_steps_fold) {
		echo '</details>';
	}
	$owed_hold = $site_copy->switch_record()['hold_owed'] ?? null;
	if (is_array($owed_hold)) {
		echo '<div class="alert alert-warning small">The site runs on the copy. ' . $copy_owed_note($owed_hold) . '</div>';
	}
}

$census = $site_copy->census();
if ($census) {
	if (!empty($census['match'])) {
		echo $site_copy->from_backups()
			? '<p class="text-success">The copy checks out: its key opens, its secrets open, and its stored files answer.</p>'
			: '<p class="text-success">The copy matches this site exactly.</p>';
	} else {
		echo $site_copy->from_backups()
			? '<p>The copy\'s census, judged alone (there is no running site to compare it with):</p>'
			: '<p>The census comparison (this site is live, so rows written since its backup differ, and are expected to):</p>';
		echo '<table class="table table-sm"><thead><tr><th>What</th><th>This site</th><th>The copy</th><th></th></tr></thead><tbody>';
		foreach ((array)($census['differences'] ?? array()) as $d) {
			echo '<tr><td>' . $copy_h($d['what']) . '</td><td>' . $copy_h(is_scalar($d['source']) ? $d['source'] : json_encode($d['source']))
				. '</td><td>' . $copy_h(is_scalar($d['copy']) ? $d['copy'] : json_encode($d['copy'])) . '</td><td>'
				. (!empty($d['blocking']) ? '<span class="badge bg-danger">blocks</span>' : '<span class="badge bg-secondary">expected</span>')
				. '</td></tr>';
		}
		echo '</tbody></table>';
	}
}

if (!$site_copy->copy_is_the_site() && (string)($site_copy->switch_record()['phase'] ?? '') !== 'start' && $site_copy->get('scp_look_path')
		&& $copy_node && in_array($copy_status, array(SiteCopy::STATUS_DORMANT, SiteCopy::STATUS_HALTED), true)) {
	$domain = SiteCopyRunner::site_domain($node);
	$look_ip = (string)$copy_node->get('mgn_host');
	$hosts_line = '<code>' . $copy_h($look_ip . ' ' . $domain) . '</code>';
	$by_name = '<a href="' . $copy_h('https://' . $domain . $site_copy->get('scp_look_path')) . '" target="_blank" rel="noopener">';
	$stale = 'Close the browser first if it had this site open.';
	$undone = 'Changes made there are undone at the next copy.';
	if ($site_copy->on_host() || filter_var($look_ip, FILTER_VALIDATE_IP) === false) {
		// A shared host answers by name only, so its copy is reached at the
		// site's name, pointed at the host by one hosts-file line.
		echo '<div class="alert svm-alert-plain"><strong>Look at the copy.</strong> Add the hosts-file line '
			. $hosts_line . ', then ' . $by_name . 'open the copy</a>. ' . $undone . ' ' . $stale . '</div>';
	} else {
		// A copy on a server of its own answers at its address, the look
		// link's cookie included: nothing to set up on the owner's computer.
		$look_ip_host = IpAddress::inUrl((string)$look_ip);
		echo '<div class="alert svm-alert-plain"><strong>Look at the copy.</strong> '
			. '<a href="' . $copy_h('https://' . $look_ip_host . $site_copy->get('scp_look_path')) . '" target="_blank" rel="noopener">Open the copy</a> '
			. 'and accept the certificate warning. ' . $undone
			. '<details class="mt-2"><summary>To sign in with a passkey</summary>'
			. '<div class="mt-1">A passkey works only at the site\'s name. Add the hosts-file line ' . $hosts_line . ', then '
			. $by_name . 'open the copy at its name</a>. ' . $stale . ' Take the line out afterwards.</div></details></div>';
	}
}

// Actions
$in_switch = SiteCopyRunner::in_switch_over($site_copy);
echo '<div class="d-flex gap-2 mt-3">';
if (in_array($copy_status, array(SiteCopy::STATUS_DORMANT, SiteCopy::STATUS_HALTED), true) && $copy_node && !$in_switch) {
	echo '<form method="post" action="' . $copy_h($base_url . '&tab=copy') . '">';
	echo '<input type="hidden" name="action" value="copy_again">' . SmAdminCsrf::field();
	echo '<button type="submit" class="btn btn-primary">Copy again</button></form>';
}
if (!$in_switch) {
	echo '<form method="post" action="' . $copy_h($base_url . '&tab=copy') . '" id="copy_discard_form">';
	echo '<input type="hidden" name="action" value="copy_discard">' . SmAdminCsrf::field();
	// A copy onto a host is a container its host removes; any other copy's
	// server is the owner's to delete at its provider (B23).
	$discard_note = $site_copy->on_host()
		? 'Its host removes the copy\'s container and everything in it, and its record leaves the dashboard.'
		: 'Its record leaves the dashboard. The server itself is not deleted: delete it at its provider afterwards.';
	echo '<button type="button" class="btn btn-outline-danger" data-jy-confirm="'
		. htmlspecialchars('Discard this copy? ' . $discard_note, ENT_QUOTES) . '" data-jy-submit="copy_discard_form">Discard the copy</button></form>';
}
echo '</div>';
$page->end_box();

// ── The switch-over (steps 7-10) ──
$copy_switch = $site_copy->switch_record();
$copy_method = (string)($copy_switch['method'] ?? '');
$copy_domain = SiteCopyRunner::site_domain($node);
$copy_dns_class = $copy_domain !== '' ? ProxiedOriginMove::driver_class_for($copy_domain) : null;
// The driver that changes the site's own records (the switch by DNS): any the
// domain's DNS host has, built from a token typed for each press.
$copy_dns_key = $copy_domain !== '' ? SiteCopyMethods::dns_host_key($copy_domain) : '';
$copy_record_class = $copy_dns_key !== '' ? DnsDriverRegistry::get($copy_dns_key) : null;
$copy_address_at_copy = ($copy_switch['address_at'] ?? '') === 'copy';
$copy_swapped = $copy_node && trim((string)$copy_node->get('mgn_install_state')) === 'retired';
$copy_backups = $site_copy->from_backups();
// A copy from backups whose source is gone switches over as of its last
// backup. A copy onto a host comes from backups too, but its source is a
// running container: it is frozen and copied once more, as a running site's
// copy is (B21).
$copy_dead_source = $copy_backups && !$site_copy->on_host();
// The provider the two servers are at, by name, for the swap's wording.
$copy_src_provision = IpSwapMove::provision_of($node);
$copy_swap_at = ComputeDriverRegistry::label((string)($copy_switch['swap']['provider']
	?? ($copy_src_provision ? $copy_src_provision->get('cvp_provider') : '') ?: 'linode'));
$copy_method_names = array();
foreach (array(SiteCopyRunner::METHOD_PROXIED, SiteCopyRunner::METHOD_IP_SWAP, SiteCopyRunner::METHOD_DNS, SiteCopyRunner::METHOD_MANUAL) as $copy_m) {
	$copy_method_names[$copy_m] = SiteCopyMethods::label($copy_m);
}
$copy_method_names[SiteCopyRunner::METHOD_IP_SWAP] = 'by swapping the two servers\' IP addresses at ' . $copy_swap_at;

// One form per press. A DNS token, where one is asked, is the driver's own
// fields, typed for that press and never kept.
$copy_press_form = function ($action, $button, $btn_class, $confirm_label = '', $hidden = array(), $token = false)
		use ($page, $base_url, $copy_dns_class, $copy_record_class, $site_copy) {
	// $token: true for the proxy's host, 'records' for the site's own zone.
	$token_class = $token === 'records' ? $copy_record_class : ($token ? $copy_dns_class : null);
	$fw = $page->getFormWriter('copy_' . $action . '_' . md5(json_encode($hidden)) . '_form', ['action' => $base_url . '&tab=copy']);
	$fw->begin_form();
	$fw->hiddeninput('action', ['value' => $action]);
	foreach ($hidden as $k => $v) {
		$fw->hiddeninput($k, ['value' => $v]);
	}
	echo SmAdminCsrf::field();
	// The token typed at the switch-over's first press is held until it ends:
	// a press after it asks for nothing.
	$held = ($token_class && $action !== 'copy_switch') ? $site_copy->held_dns_credential($token_class) : null;
	if ($held !== null) {
		echo '<p class="small text-muted mb-1">Uses the DNS token entered at ' . htmlspecialchars(gmdate('M j, H:i', (int)$held['held']))
			. ' UTC. It is erased when the switch-over is kept or gone back from.</p>'
			. '<details class="small mb-2"><summary>Use another token</summary>';
	}
	if ($token_class) {
		$guide = $token_class::credentialGuide();
		foreach ($token_class::credentialFields() as $field => $spec) {
			$opts = ['autocomplete' => 'off', 'required' => $held === null, 'help_modal' => $guide,
				'helptext' => in_array($action, array('copy_switch', 'copy_move', 'copy_retry_start'), true)
					? 'Entered once. Held until the switch-over is kept or gone back from, then erased.'
					: 'Used for this press only, and not kept.'];
			$guide = null;
			if (!empty($spec['secret'])) {
				$fw->passwordinput('dns_cred_' . $field, $spec['label'] ?? $field, $opts);
			} else {
				$fw->textinput('dns_cred_' . $field, $spec['label'] ?? $field, $opts);
			}
		}
		if ($held !== null) {
			echo '</details>';
		}
	}
	$btn_opts = ['class' => 'btn ' . $btn_class];
	$btn_name = 'btn_' . $action;
	if ($confirm_label !== '') {
		// A press that cannot be taken back says what it does in the system
		// modal, once. The button is the proof: it posts copy_confirm=1, and
		// only base.js submits it, after the fields check out and the modal's
		// yes. The handler refuses a press without it.
		$btn_name = 'copy_confirm';
		// Several presses can show at once: each button its own id.
		$btn_opts += ['id' => 'copy_confirm_' . $action, 'value' => '1', 'confirm' => $confirm_label,
			'confirm_label' => $button, 'confirm_style' => 'warning'];
	}
	$fw->submitbutton($btn_name, $button, $btn_opts);
	$fw->end_form();
};
$copy_plain_form = function ($action, $button, $btn_class) use ($base_url, $copy_h) {
	echo '<form method="post" action="' . $copy_h($base_url . '&tab=copy') . '" class="svm-inline-form">';
	echo '<input type="hidden" name="action" value="' . $copy_h($action) . '">' . SmAdminCsrf::field();
	echo '<button type="submit" class="btn ' . $copy_h($btn_class) . '">' . $copy_h($button) . '</button></form>';
};
// What still names the old server's address once the site has the copy's
// (SiteCopyAddressFacts): before the switch-over, for each way the address
// can move, and the list the switch-over started with during it.
$copy_facts_list = function (array $facts, string $title) use ($copy_h) {
	if (!$facts) {
		return;
	}
	echo ($title !== '' ? '<p class="small mb-1"><strong>' . $copy_h($title) . '</strong></p>' : '') . '<ul class="small">';
	foreach ($facts as $fact) {
		echo '<li>' . $copy_h($fact) . '</li>';
	}
	echo '</ul>';
};
$copy_records_list = function () use ($copy_switch, $copy_h, $copy_swap_at, $copy_method, $copy_facts_list) {
	if (!empty($copy_switch['records'])) {
		echo '<ul class="small">';
		foreach ((array)$copy_switch['records'] as $r) {
			echo '<li><code>' . $copy_h($r['name']) . '</code> ' . $copy_h($r['type'])
				. ($copy_method === SiteCopyRunner::METHOD_PROXIED ? ' (proxied)' : '') . ': ' . $copy_h($r['from'])
				. ' &rarr; ' . $copy_h($r['to'] !== '' ? $r['to'] : '(the copy has no address of this family)')
				. '</li>';
		}
		echo '</ul>';
	}
	if (!empty($copy_switch['swap'])) {
		$sw = $copy_switch['swap'];
		echo '<ul class="small"><li>This site\'s server (' . $copy_h($copy_swap_at) . ' ' . $copy_h($sw['source']['instance_id']) . ') <code>'
			. $copy_h($sw['source']['ip']) . '</code> &harr; the copy\'s server (' . $copy_h($copy_swap_at) . ' ' . $copy_h($sw['copy']['instance_id'])
			. ') <code>' . $copy_h($sw['copy']['ip']) . '</code>, in ' . $copy_h($sw['region']) . '. Each address keeps its reverse DNS.</li>';
		$v6 = IpSwapMove::ipv6_note($sw);
		if ($v6 !== '') {
			echo '<li>' . $copy_h($v6) . '</li>';
		}
		echo '</ul>';
	}
	$still = (array)($copy_switch['address_facts'] ?? array());
	if ((string)($copy_switch['rdns_note'] ?? '') !== '') {
		$still[] = (string)$copy_switch['rdns_note'];
	}
	if ($still) {
		echo '<details class="small mb-2"><summary>What still names the old address</summary>';
		$copy_facts_list($still, '');
		echo '</details>';
	}
};

if ($copy_status === SiteCopy::STATUS_DORMANT && !$in_switch) {
	$page->begin_box(['title' => 'Switch over to the copy']);
	$copy_powers_off = false;
	$copy_holds = false;
	if ($copy_dead_source) {
		// The old server is powered off by the switch-over when this management
		// node created it; a container is stopped on its shared server, and kept
		// stopped, once the copy has taken over. Otherwise the owner turns it off.
		$copy_powers_off = ($sp = IpSwapMove::provision_of($node)) && ComputeDriverRegistry::known((string)$sp->get('cvp_provider'))
			&& !$sp->is_transferred();
		$copy_holds = trim((string)$node->get('mgn_container_name')) !== '';
		echo '<p>The copy becomes the site as of the backup above; anything written since is lost. '
			. ($copy_powers_off ? 'The old server is powered off first. '
				: ($copy_holds ? 'The old container is stopped once the copy has taken over. '
				: '<strong>Turn the old server off first.</strong> '))
			. 'Browsers warn until the copy has its certificate. You can go back until the copy takes over, not after.</p>';
	} elseif ($site_copy->on_host()) {
		echo '<p>Three stages, each started by you: this site is frozen and copied one last time; the address moves, the copy '
			. 'starts and the old container is stopped; you keep it. Visitors see a maintenance page between the first and the '
			. 'second. You can go back until you keep it.</p>';
	} else {
		echo '<p>Three stages, each started by you: this site is frozen and copied one last time; the address moves and the copy '
			. 'starts; you keep it. Visitors see a maintenance page between the first and the second. You can go back until you keep it.</p>';
	}
	$why = SiteCopyRunner::switch_refusals($site_copy);
	if ($why) {
		echo '<div class="alert alert-warning"><strong>It cannot switch over yet.</strong><ul class="mb-0">';
		foreach ($why as $w) {
			echo '<li>' . $copy_h($w) . '</li>';
		}
		echo '</ul></div>';
	} else {
		$confirm = $copy_dead_source
			? ($copy_powers_off
				? 'Power the old server off and switch over. Anything written to it after the backup is lost.'
				: ($copy_holds
					? 'Switch over, then stop the old container. Anything written to it after the backup is lost.'
					: 'I have turned the old server off. Switch over: anything written to it after the backup is lost.'))
			: 'Freeze this site now. Visitors see the maintenance page until the switch-over finishes or I go back.';
		// What a visitor gets whose resolver still names the old server.
		$copy_until_dns = function () use ($site_copy, $copy_dead_source) {
			if ($copy_dead_source) {
				return 'Visitors still sent to the old server fail until DNS catches up.';
			}
			$why_not = SiteCopyRunner::no_forward($site_copy);
			return $why_not === '' ? 'Visitors still sent to the old server are forwarded to the copy.'
				: 'Visitors still sent to the old server see its maintenance page until DNS catches up. ' . $why_not;
		};
		$any = false;
		$copy_facts_row = SiteCopyRunner::copy_row($site_copy, false);
		$copy_ways_closed = array();
		foreach (SiteCopyRunner::switch_methods($site_copy) as $method => $method_why) {
			if ($method_why) {
				$copy_ways_closed[] = '<li>' . $copy_h(ucfirst($copy_method_names[$method])) . ': ' . $copy_h(implode(' ', $method_why)) . '</li>';
				continue;
			}
			echo '<hr><h6>Move the address ' . $copy_h($copy_method_names[$method]) . '</h6>';
			$any = true;
			if ($method === SiteCopyRunner::METHOD_PROXIED) {
				echo '<p class="small">Visitors follow within about two minutes; until then some still see the maintenance page. If this server\'s firewall lets only the proxy in, give the new '
					. 'server the same rule first. Needs a DNS token for <strong>' . $copy_h($copy_domain) . '</strong>, entered once and erased when the switch-over ends.</p>';
				$copy_press_form('copy_switch', 'Check the records and start', 'btn-warning', $confirm,
					array('copy_method' => $method), true);
			} elseif ($method === SiteCopyRunner::METHOD_DNS) {
				echo '<p class="small">This management node changes the site\'s A and AAAA records. '
					. $copy_h($copy_until_dns()) . ' Needs a DNS token for <strong>' . $copy_h($copy_domain) . '</strong>, entered once and erased when the switch-over ends.</p>';
				$copy_press_form('copy_switch', 'Check the records and start', 'btn-warning', $confirm,
					array('copy_method' => $method), 'records');
			} elseif ($method === SiteCopyRunner::METHOD_IP_SWAP) {
				echo '<p class="small">The copy takes this server\'s IPv4 address, so no DNS changes and nothing else that names the '
					. 'address has to. Both servers restart, a few minutes. IPv6 addresses do not move.</p>';
				$copy_press_form('copy_switch', 'Check the servers and start', 'btn-warning', $confirm, array('copy_method' => $method));
			} else {
				echo '<p class="small">You change ' . $copy_h($copy_domain) . '\'s DNS records yourself; this page says when to, and when the '
					. 'move has settled. ' . $copy_h($copy_until_dns()) . '</p>';
				$copy_press_form('copy_switch', 'Start, and I will change DNS', 'btn-warning', $confirm, array('copy_method' => $method));
			}
			$copy_way_facts = SiteCopyAddressFacts::for_switch($node, $copy_domain, $method, $copy_facts_row, $site_copy->on_host());
			if ($copy_way_facts) {
				echo '<details class="small mt-2"><summary>What will still name the old address</summary>';
				$copy_facts_list($copy_way_facts, '');
				echo '</details>';
			}
		}
		if (!$any) {
			echo '<p class="text-muted">No way to move this site\'s address is available.</p>';
		}
		if ($copy_ways_closed) {
			echo '<hr><details class="small text-muted"><summary>' . count($copy_ways_closed) . ' other way'
				. (count($copy_ways_closed) === 1 ? '' : 's') . ' not available</summary><ul class="mb-0">' . implode('', $copy_ways_closed) . '</ul></details>';
		}
	}
	$page->end_box();
} elseif ($in_switch || in_array($copy_status, array(SiteCopy::STATUS_SWITCHED, SiteCopy::STATUS_RETURNING), true)) {
	$page->begin_box(['title' => 'Switch-over']);
	if ($copy_stage > 0) {
		echo '<ol class="mb-3">';
		foreach ($copy_stage_names as $n => $name) {
			$mark = $n < $copy_stage ? '<span class="badge bg-success">done</span>'
				: ($n === $copy_stage ? '<span class="badge bg-' . ($copy_stage_state === 'running' ? 'primary' : 'warning') . '">'
					. $copy_h($copy_stage_state) . '</span>' : '<span class="badge bg-secondary">to come</span>');
			echo '<li' . ($n === $copy_stage ? ' class="fw-bold"' : '') . '>' . $copy_h($name) . ' ' . $mark . '</li>';
		}
		echo '</ol>';
	}
	// Frozen is said only while it is true for visitors: once the address
	// names the copy and the copy is starting, they are on their way there.
	$copy_serving_soon = $copy_address_at_copy && $copy_status === SiteCopy::STATUS_STARTING;
	if ($site_copy->frozen_for_visitors()) {
		echo '<p><strong>This site has been frozen since ' . $copy_h($copy_switch['frozen_time']) . ' UTC.</strong> Visitors see the '
			. 'maintenance page.</p>';
	} elseif ($site_copy->visitors_forwarded() && !$copy_address_at_copy) {
		echo '<p><strong>The site runs on the copy.</strong> The old server passes its visitors on to it.</p>';
	} elseif ($copy_serving_soon) {
		echo '<p><strong>The address has moved to the copy.</strong> Visitors reach the site again as soon as the copy has started.</p>';
	}
	echo '<p>The address is at <strong>' . ($copy_address_at_copy ? 'the copy' : 'this site\'s own server') . '</strong>.</p>';
	$copy_records_list();
	if (!empty($copy_switch['no_forward'])) {
		echo '<div class="alert alert-warning small">Visitors whose resolvers still name the old server get its maintenance page until '
			. 'their caches let go: it cannot forward them. ' . $copy_h($copy_switch['no_forward']) . '</div>';
	}
	if (!empty($copy_switch['proof']['proven']) && $copy_status === SiteCopy::STATUS_STARTING) {
		// A proof asked at the copy's own address says nothing about where the
		// name leads for visitors, whose resolvers may still hold the old one.
		$copy_asked_direct = (string)($copy_switch['probe_at'] ?? ($copy_switch['forward_to'] ?? '')) !== '';
		echo '<p class="text-success small">' . ($copy_asked_direct
			? 'The copy answers under the site\'s name at its own address (checked after ' : 'The site\'s name reached the copy (after ')
			. (int)$copy_switch['proof']['seconds'] . ' s).</p>';
	}
	if (!empty($copy_switch['move_failure'])) {
		echo '<div class="alert alert-warning small">The last move did not finish (' . $copy_h($copy_switch['move_failure']) . ')'
			. ($copy_method === SiteCopyRunner::METHOD_IP_SWAP ? '; the addresses were put back.'
				: ($copy_method === SiteCopyRunner::METHOD_PROXIED && !$copy_address_at_copy ? '; the address was put back.' : '.')) . '</div>';
	}
	foreach (SiteCopyRunner::went_back_notes($copy_switch) as $note) {
		echo '<div class="alert alert-warning small">' . $copy_h($note) . '</div>';
	}

	$phase = (string)($copy_switch['phase'] ?? '');
	if ($copy_status === SiteCopy::STATUS_READY) {
		$copy_starts_first = SiteCopyRunner::starts_first($site_copy);
		echo '<p>' . ($copy_dead_source ? 'The copy is ready.' : 'The final copy matches this site exactly.')
			. ($copy_starts_first ? ' Start the copy now' : ' Move the address now') . ($copy_dead_source ? '.' : ': the site is down until you do, or until you go back.') . '</p>';
		if ($copy_method === SiteCopyRunner::METHOD_PROXIED) {
			$copy_press_form('copy_move', 'Move the address to the copy', 'btn-primary', '', array(), true);
		} elseif ($copy_method === SiteCopyRunner::METHOD_IP_SWAP) {
			$copy_press_form('copy_move', 'Swap the addresses now', 'btn-primary');
		} elseif ($copy_method === SiteCopyRunner::METHOD_DNS) {
			if ($copy_starts_first) {
				echo '<p>The old server passes visitors on to the copy as soon as it has started. The records change once the copy holds the '
					. 'site\'s certificate.</p>';
			}
			$copy_press_form('copy_move', $copy_starts_first ? 'Start the copy and change the records' : 'Change the records to the copy',
				'btn-primary', '', array(), 'records');
		} elseif ($copy_starts_first) {
			echo '<p>The old server passes visitors on to the copy as soon as it has started. Leave your DNS records as they are for now: '
				. 'this page says when to change them.</p>';
			$copy_press_form('copy_move', 'Start the copy', 'btn-primary');
		} else {
			$to = (array)($copy_switch['to'] ?? array());
			echo '<p>At your DNS host, point ' . $copy_h($copy_domain) . ' (and any other name served by the old server) at the copy: <code>'
				. $copy_h(implode(', ', $to)) . '</code>. Then press the button; this management node checks that the copy answers at its own '
				. 'address under the site\'s name, and watches the public resolvers until they agree.</p>';
			$copy_press_form('copy_move', 'The address points at the copy', 'btn-primary');
		}
	}
	$copy_watch = is_array($copy_switch['watch'] ?? null) ? $copy_switch['watch'] : array();
	if ($copy_watch && in_array($copy_status, array(SiteCopy::STATUS_SWITCHED, SiteCopy::STATUS_SETTLING), true)) {
		if (($copy_watch['state'] ?? '') === 'watching' && !empty($copy_watch['awaits_records'])) {
			echo '<div class="alert alert-warning"><div><strong>Now change your DNS records.</strong> At your DNS host, change the records above '
				. 'to the copy\'s address, and any other name that leads to the old server, such as the one its mail goes to. Do it now: until then '
				. 'the old server passes visitors on to the copy, but not mail, whose senders give up after a few days. This page sees the change '
				. 'when it is made.</div></div>';
		} elseif (($copy_watch['state'] ?? '') === 'watching') {
			echo '<div class="alert alert-info small"><strong>The address is still moving.</strong> '
				. (!empty($copy_watch['agree']) ? 'Keep opens at ' . $copy_h($copy_watch['wait_until'] ?? '') . ' UTC.'
					: 'Waiting on the public resolvers' . (($copy_watch['waiting_on'] ?? '') !== '' ? ' for ' . $copy_h($copy_watch['waiting_on']) : '') . '.')
				. (($site_copy->source_alive() && !empty($copy_switch['forward_to'])) ? ' The old server forwards its visitors until then.' : '')
				. '</div>';
		} elseif (($copy_watch['state'] ?? '') === 'settled') {
			echo '<p class="small text-success">The move has settled'
				. (!empty($copy_watch['let_go_time']) ? ', and the old server has been let go.' : '.') . '</p>';
		}
	}
	if ($copy_status === SiteCopy::STATUS_SWITCHED) {
		echo '<p>Switched over at ' . $copy_h($copy_switch['switched_time'] ?? '') . ' UTC.</p>';
		if (($copy_watch['state'] ?? '') === 'watching') {
			// Keep opens when the move has settled; the notice above says when.
		} elseif ($copy_method === SiteCopyRunner::METHOD_DNS) {
			$copy_press_form('copy_finish', 'Keep the switch-over', 'btn-success', '', array(), 'records');
		} else {
			$copy_plain_form('copy_finish', 'Keep the switch-over', 'btn-success');
		}
		$copy_old_row = SiteCopyRunner::copy_row($site_copy, false);
		$copy_old_is_container = $copy_old_row && trim((string)$copy_old_row->get('mgn_container_name')) !== '';
		echo '<p class="small text-muted mt-2">' . ($copy_backups ? '' : 'Keeping closes the way back. ') . 'Afterwards, '
			. ($copy_old_is_container ? 'remove the old container with Permanently Delete Site on its record.'
				: 'delete the old server at its provider.') . '</p>';
	}
	if (SiteCopyRunner::start_retries($site_copy)) {
		if ($copy_method === SiteCopyRunner::METHOD_DNS && !$copy_address_at_copy) {
			$copy_press_form('copy_retry_start', 'Try starting the copy again', 'btn-primary', '', array(), 'records');
		} else {
			$copy_plain_form('copy_retry_start', 'Try starting the copy again', 'btn-primary');
		}
	}
	if ($copy_status === SiteCopy::STATUS_HALTED && $phase === 'settle') {
		// The site runs on the copy; what stopped is letting go of the old server.
		echo '<p>The site runs on this server, and its address has moved. Letting go of the old server stopped: until it is let go, '
			. 'the old server may still forward visitors here, and this server believes its forwarded addresses until '
			. SiteCopyRunner::forwarder_trust_hours($site_copy) . ' hours after the copy started.</p>';
		$copy_plain_form('copy_retry_settle', 'Try letting go of the old server again', 'btn-primary');
		echo '<p class="small text-muted mt-2">Or keep the switch-over as it is: the old server is then yours to turn off or delete at '
			. 'its provider.</p>';
		if ($copy_method === SiteCopyRunner::METHOD_DNS) {
			$copy_press_form('copy_finish', 'Keep the switch-over', 'btn-outline-success', '', array(), 'records');
		} else {
			$copy_plain_form('copy_finish', 'Keep the switch-over', 'btn-outline-success');
		}
	}
	$copy_way_back = $copy_status !== SiteCopy::STATUS_RETURNING && ($in_switch || $copy_status === SiteCopy::STATUS_SWITCHED)
		&& !in_array($copy_status, array(SiteCopy::STATUS_STARTING, SiteCopy::STATUS_UNDOING), true)
		&& !($copy_backups && $copy_swapped);
	if ($copy_way_back) {
		echo '<hr><h6>The way back</h6>';
		if ($copy_swapped && $site_copy->on_host()) {
			echo '<p>This site becomes the site again. <strong>Anything written on the copy since it started stays there and not here</strong>: '
				. 'the copy\'s container is held stopped on its host for you to remove.</p>';
		} elseif ($copy_swapped) {
			echo '<p>The old server becomes the site again. <strong>Anything written on the new server since it started is lost.</strong></p>';
		} elseif ($site_copy->on_host()) {
			echo '<p>This site runs again: its host lets it back onto the network, then it leaves its maintenance page. The copy stays '
				. 'a dormant copy.</p>';
		} elseif ($copy_backups) {
			echo '<p>The copy stays a dormant copy, and the old ' . (trim((string)$node->get('mgn_container_name')) !== ''
					? 'container keeps running: it is stopped only once the copy has taken over.' : 'server stays off.') . '</p>';
		} else {
			echo '<p>This site runs again on its own server, as before. The copy stays a dormant copy.</p>';
		}
		$confirm = $copy_swapped ? 'Go back to this server. What was written on the new server since it started is lost.' : '';
		if ($copy_method === SiteCopyRunner::METHOD_PROXIED && $copy_address_at_copy) {
			$copy_press_form('copy_go_back', 'Go back', 'btn-outline-danger', $confirm, array(), true);
		} elseif ($copy_method === SiteCopyRunner::METHOD_DNS && ($copy_address_at_copy || !empty($copy_switch['ttl_lowered']))) {
			$copy_press_form('copy_go_back', 'Go back', 'btn-outline-danger', $confirm, array(), 'records');
		} elseif ($copy_method === SiteCopyRunner::METHOD_MANUAL && $copy_address_at_copy) {
			// Only the owner moves the records back; going back without them
			// leaves the name at a server that no longer serves the site.
			$copy_back = SiteCopyRunner::manual_records_back($copy_switch);
			echo '<p>The records name the copy, and going back does not change them. At your DNS host, point them back at this '
				. 'site\'s own server' . ($copy_back ? ': ' . $copy_h(implode('; ', $copy_back)) : '') . '.</p>';
			if ($confirm !== '') {
				$copy_press_form('copy_go_back', 'Go back', 'btn-outline-danger', $confirm);
			} else {
				$copy_plain_form('copy_go_back', 'Go back', 'btn-outline-danger');
			}
		} elseif ($confirm !== '') {
			$copy_press_form('copy_go_back', 'Go back', 'btn-outline-danger', $confirm);
		} else {
			$copy_plain_form('copy_go_back', 'Go back', 'btn-outline-danger');
		}
	}
	$page->end_box();
}

if (in_array($copy_status, array_merge(array(SiteCopy::STATUS_WAITING), SiteCopy::MOVING_STATUSES), true)) {
	// The run moves on the scheduled task's tick, a node's posted result, or
	// the worker following local steps; the page follows it.
	echo '<span hidden data-jy-reload-after="15"></span>';
}
