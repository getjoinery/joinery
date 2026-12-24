<?php
/** @joinery-admin class=keys */
/**
 * admin_backups — the Backups page.
 *
 * @version 1.40 - verifying and rehearsing are offered for a standalone backup too, and their text is true of both kinds;
 *                while nothing has passed a verification, Status no longer says that backups are kept until one does
 * @version 1.39 - Status says what clean-ups after the backups have not finished for days, since when and why
 * @version 1.38 - the How row says the full interval BackupRunner reads, 7 days for a blank one, and says what 0 means
 * @version 1.37 - a refused save of what to keep leaves its form open, with what was typed
 * @version 1.36 - the Keeping row says the windows BackupRunner reads, a blank one included
 * @version 1.35 - says nothing of proving the recovery key while there is none
 * @version 1.34 - storing backups with us is named as the setup step names it
 * @version 1.33 - a verified key root has not recorded yet says on its line that backups still seal to the previous key
 * @version 1.32 - the data root's advice and the encrypted servers' sealing count read the key backups seal to
 *                (root's record where there is one), not the settings key
 * @version 1.31 - a site we host is not sent to its management node's admin to verify a backup; it is told who checks
 *                them (hosting_after_purchase K2)
 * @version 1.30 - a run that failed before it chose full or incremental shows no kind, not 'Full'
 * @version 1.29 - no inline script: the build's reload is data-jy-reload-after, the download button assets/js/admin-backups-download.js
 * @version 1.28 - the data-root confirm is the submit button's 'confirm' option (no inline handler)
 * @version 1.27 - a site its management node backs up says where to verify a backup now
 * @version 1.26 - a build that had to step up through /profile/verify-stepup (authenticator codes, no passkey) resumes on return
 *                 instead of being forgotten; remembered in sessionStorage (which no other site can set) for 3 minutes,
 *                 only on the #download return, and never sent round the step-up twice
 * @version 1.25 - Download a backup: a whole-site backup sealed to the recovery key, built here in the background
 *                and downloaded as one file, on every site with a proven recovery key, managed or not
 * @version 1.24 - A recovery key never proven says so, not 'was last proven never' (B21)
 * @version 1.23 - Where the server has a TPM2 chip, the data root's line says what the chip's slot protects and
 *                offers the stricter way: encrypt asking for the key at every boot, or stop the chip opening an
 *                encrypted one (B43)
 * @version 1.22 - Encrypt's confirm says who stops again when it finishes: the services (B59)
 * @version 1.21 - Encrypt's confirm says its services stop again for a few seconds when it finishes (B45)
 * @version 1.20 - the Data root line: encrypted, what opened it, whose key its break-glass copy is sealed
 *                 to, advice, and Encrypt the data root on a server not hosted by an operator (WP4)
 * @version 1.19 - on a management node, the encrypted servers it hosts sealed to this key, and those not yet
 *                 (specs/hosted_data_promise_disk_encryption.md D8)
 * @version 1.18 - Verify on the recovery-key line opens the backup recovery key's own card
 * @version 1.17 - the Status box says when no backup of the site's own has finished off-site for two nights, or
 *                 none has passed verification for a day past the interval (specs/storage_targets.md F1, F2)
 * @version 1.17 - getjoinery backup storage: its row shows as the service, with Test and no Edit or Delete, and the
 *                box offers it (one button once connected, the setup step to connect) (specs/easy_signup_completion.md WP4)
 * @version 1.16 - the target form is BackupTargetForm, shared with the setup wizard and the management node;
 *                 every provider in StorageProvider's catalogue, named by its label
 * @version 1.15 - one approval panel for every scope (ApprovalChallengePanel)
 * @version 1.14 - retention reads as days of backups kept offsite; Recent backups lists only backups that
 *                still exist
 * @version 1.13 - the target form shows the key ID, region and endpoint; a stored secret is a locked field with Reset
 * @version 1.12 - the target form's bucket and key fields say what each must be; Save proves it
 * @version 1.11 - the Offloaded files box carries the figures: what each backup holds in backup storage and when
 *                 it was last indexed, what is still to copy from the file store, what waits on this
 *                 server for a backup before its local copy goes, and the same-account line when the
 *                 file store and this site's target share an access key
 * @version 1.10 - the Offloaded files box: what the daily file-store check found, "N offloaded files are
 *                 missing from the file store; the backup holds M of them", and Bring them back — run
 *                 here on a site with a backup of its own, named as the management node's job otherwise
 * @version 1.9 - the Keeping row says what a run leaves on this server (a chain run's metadata
 *                artifact, a standalone archive's envelope); archives and dumps stream to the
 *                bucket and there is no local copy to remove
 * @version 1.8 - a verify that proved nothing either way (skipped, or refused before it read
 *                anything) shows as "Last attempt" in the Status box and "not verified" / "since
 *                then" on the run's row, so a verify a person started never vanishes without a word
 * @version 1.7 - verified restorable: the Status box's fourth row (the last backup proven
 *                restorable, with the recovery-key ceremony beside it), the "Verify the newest
 *                backup" and "Rehearse a restore" buttons, and each run's Availability says whether
 *                it was verified restorable or failed verification
 * @version 1.6 - the Status box reads the three milestones; Recent backups is one row per run
 */
// PathHelper, Globalvars, SessionControl, DbConnector, ThemeHelper,
// PluginHelper are always pre-loaded — never require them.

require_once(PathHelper::getIncludePath('adm/logic/admin_backups_logic.php'));
require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/BackupRunner.php'));
require_once(PathHelper::getIncludePath('includes/BackupVerifier.php'));

$page_vars = process_logic(admin_backups_logic(array_merge($_GET, $_POST)));

$session      = $page_vars['session'];
$settings     = $page_vars['settings'];
$targets      = $page_vars['targets'];
$history      = $page_vars['history'];
$milestones   = $page_vars['milestones'];
$ceremony     = $page_vars['ceremony'];
$verify_every = $page_vars['verify_every'];
$safety       = $page_vars['safety'];
$recovery     = $page_vars['recovery'];
$plan         = $page_vars['plan'];
$plan_problem = $page_vars['plan_problem'];
$default_slug = $page_vars['default_slug'];
$task         = $page_vars['task'];
$is_managed   = $page_vars['is_managed'];
$manager_url  = $page_vars['manager_url'];
$approvals    = $page_vars['approvals'];
$inventory      = $page_vars['inventory'];
$objects_source = $page_vars['objects_source'];
$objects_status = $page_vars['objects_status'];
$cleanup        = $page_vars['cleanup'];
$download       = $page_vars['download'];
$download_offer = $page_vars['download_offer'];

$page = new AdminPage();
$page->admin_header(array(
	'menu-id'        => 'backups',
	'page_title'     => 'Backups',
	'readable_title' => 'Backups',
	'breadcrumbs'    => array('Backups' => ''),
	'session'        => $session,
));

$edit_id = (int)($_GET['edit'] ?? 0);
$tz = $session->get_timezone();

$when = function ($utc) use ($tz) {
	return $utc ? LibraryFunctions::convert_time($utc, 'UTC', $tz, 'M j, Y g:i A T') : '—';
};

// ── An act waiting on a person ──────────────────────────────────────────────
// FIRST, above everything, when there is one. An agent has claimed a job that
// will erase live data, has run nothing, and is holding it open until somebody
// here says yes with the recovery key. It is the most urgent thing this page can
// be showing, and it is showing it because the agent asked — not because a
// management node did.
//
// The page renders exactly one approval ceremony at a time —
// recovery-readiness.js binds one #rr-approval-config, and two key boxes on one
// screen is how a person answers the wrong one. all_pending() is in precedence
// order (a removal outranks a restore); any other waits and says so.
if ($approvals) {
	$first = array_key_first($approvals);
	$page->begin_box(array('title' => ApprovalChallenge::scope($first)['box_title']));
	ApprovalChallengePanel::render($page, $first, $approvals[$first]);
	if (count($approvals) > 1) {
		echo '<p class="text-muted small mt-3">Another approval is also waiting. It will be shown '
		   . 'here once this one is answered or expires.</p>';
	}
	$page->end_box();
}

// ── Status ──────────────────────────────────────────────────────────────────
// One box that answers "am I backed up?", because that is the only question
// this page exists to answer.
$page->begin_box(array('title' => 'Status'));

$active = !empty($task['sct_is_active']);
if ($is_managed) {
	// A management node owns this site's backup arrangements. The local "no target
	// configured" warning is not this admin's problem to fix — there is nothing
	// to configure here — so it is replaced by a plain statement of who runs the
	// backups. The offsite/last-run facts below still come from what actually
	// happened, which is the honest confirmation that the arrangement is working.
	echo '<div class="alert alert-info mb-2">This site\'s backups are managed by '
	   . ($manager_url !== ''
	       ? '<code>' . htmlspecialchars($manager_url) . '</code>'
	       : 'a management node')
	   . '. Where they go and how often they run are set there; how long they are kept is this site\'s '
	   . 'choice, under <a href="#keep" class="alert-link">How long backups are kept</a>.</div>';
} elseif ($plan_problem !== '') {
	echo '<div class="alert alert-warning mb-2">' . htmlspecialchars($plan_problem) . '</div>';
} elseif (!$active) {
	echo '<div class="alert alert-warning mb-2">Everything is configured, but the Backup task is switched off, '
	   . 'so nothing runs on a schedule. '
	   . '<a href="/admin/admin_scheduled_tasks" class="alert-link">Turn it on</a>.</div>';
} else {
	echo '<div class="alert alert-success mb-2">Backing up ' . htmlspecialchars($plan['project']) . ' '
	   . ($plan['type'] === 'database' ? '(database only)' : '(whole site)')
	   . ' to <strong>' . htmlspecialchars($plan['target']->get('bkt_name')) . '</strong>, '
	   . 'keeping ' . (int)$plan['keep_days'] . ' days of backups.</div>';
}

// What this site's own backups are missing; both need a person. Once one has
// passed, retention keeps it and everything newer until a newer one passes.
// Until then the window alone decides what goes.
if (!$is_managed) {
	foreach ($safety as $gap) {
		$since = $gap['since'] !== null ? gmdate('Y-m-d H:i:s', $gap['since']) : null;
		if ($gap['kind'] === 'offsite') {
			echo '<div class="alert alert-danger mb-2"><strong>No backup this site took has finished going offsite '
			   . ($since !== null ? 'since ' . htmlspecialchars($when($since)) : 'yet') . '.</strong> '
			   . 'Nothing newer is in backup storage. Recent backups below says why the runs failed.</div>';
		} else {
			echo '<div class="alert alert-warning mb-2"><strong>No backup this site took has passed verification '
			   . ($since !== null ? 'since ' . htmlspecialchars($when($since)) : 'yet') . '.</strong> '
			   . ($since !== null ? 'Backups are kept until a newer one passes, so storage grows meanwhile. '
			                      : 'Until one passes, nothing shows that a backup can be restored. ')
			   . 'Use Verify the newest backup below, and fix what it reports.</div>';
		}
	}
}

// What the clean-up after the backups has not finished for days, whoever took
// them: the backups are good, and what is past its time stays.
foreach ($cleanup as $profile => $standing) {
	echo '<div class="alert alert-warning mb-2"><strong>Clearing away what is past its time does not finish after '
	   . ($profile === BackupProfile::MANAGER ? 'the management node\'s backups' : 'this site\'s backups') . '.</strong> '
	   . 'Not finished: ' . htmlspecialchars(BackupCleanup::words($standing, $when)) . '. ' . BackupCleanup::MEANWHILE . '</div>';
}

// The three facts this box exists to answer, each read from the runs still
// held offsite: when the last backup was, when the last FULL backup was, and
// how far back the oldest one held reaches. Whoever took the run, it opens with
// this site's recovery key, so the row says who rather than sorting by whom.
$describe = function ($h) use ($when) {
	if (!$h) { return '<span class="text-muted">none yet</span>'; }
	if ((string)$h->get('bkh_type') === 'database') {
		$kind = 'database only';
	} else {
		$kind = ((string)$h->get('bkh_chain_id') !== '' && (int)$h->get('bkh_chain_seq') > 0) ? 'incremental' : 'full';
	}
	$by = ($h->get('bkh_profile') === BackupProfile::MANAGER) ? 'the management node' : 'this site';
	return htmlspecialchars($when($h->get('bkh_start_time')))
	   . ' <span class="text-muted small">&middot; ' . $kind
	   . ' &middot; ' . htmlspecialchars(BackupRunner::human($h->get('bkh_bytes')))
	   . ' &middot; by ' . $by . '</span>';
};
$oldest_note = '';
if ($milestones['oldest'] && $milestones['oldest']->get('bkh_profile') === BackupProfile::MANAGER) {
	// This machine witnessed the upload; the management node cleans its own
	// shelf up on its own schedule and does not report that back here.
	$oldest_note = ' <span class="text-muted small">(as recorded here &mdash; the management node cleans up '
	             . 'old backups on its own schedule)</span>';
}
echo '<table class="table mb-0"><tbody>';
echo '<tr><th>Last backup</th><td>' . $describe($milestones['newest']) . '</td></tr>';
echo '<tr><th>Last full backup</th><td>' . $describe($milestones['full']) . '</td></tr>';
echo '<tr><th>Oldest backup still held</th><td>' . $describe($milestones['oldest']) . $oldest_note . '</td></tr>';

// The fourth fact: has any of this been PROVEN restorable, and when. A pass is
// dated and named by level; a failure newer than the last pass is shown in red
// beside it with the reason, because a backup that failed to open is the one
// to know about. The recovery-key ceremony sits beside it on purpose: the
// verify proves the archives are sound with the key this machine holds, the
// ceremony proves the private key a person holds opens an envelope — together
// they are the proof, and neither alone is.
$verified = $milestones['verified'];
$verify_failed = $milestones['verify_failed'];
echo '<tr><th>Last verified restorable</th><td>';
if ($verified) {
	echo htmlspecialchars($when($verified->get('bkh_verify_time')))
	   . ' <span class="text-muted small">&middot; ' . htmlspecialchars(BackupVerifier::level_name((int)$verified->get('bkh_verify_level')) ?: 'verified')
	   . ' &middot; the ' . ((string)$verified->get('bkh_type') === 'database' ? 'database-only ' : '') . 'backup of '
	   . htmlspecialchars($when($verified->get('bkh_start_time')))
	   . ((string)$verified->get('bkh_verify_message') !== ''
	       ? ' &middot; ' . htmlspecialchars((string)$verified->get('bkh_verify_message')) : '')
	   . '</span>';
} else {
	echo '<span class="text-muted">never</span>';
	if ($verify_every > 0 && $milestones['newest']) {
		echo ' <span class="text-muted small">&middot; the newest backup is opened and read every '
		   . (int)$verify_every . ' days</span>';
	} elseif ($verify_every <= 0) {
		echo ' <span class="text-muted small">&middot; scheduled verification is switched off</span>';
	}
}
// A site its management node backs up is verified from there: the
// management node holds the links to its backup storage, not this site.
// A site we host is run by its buyer, who has no way into the host's admin:
// they are told who checks it instead (hosting_after_purchase K2).
if ($is_managed && HostedPlanNotice::hostedHere()) {
	echo '<div class="text-muted small">Your host checks these backups on a schedule. To have one checked now, '
	   . (SupportChatClient::enabled() ? 'ask your host in the Help panel.' : 'ask your host\'s support.') . '</div>';
} elseif ($is_managed) {
	echo '<div class="text-muted small">To verify a backup now, use <strong>Verify the newest backup</strong> on this site\'s '
	   . 'Backups tab at its management node'
	   . ($manager_url !== '' ? ' (<a href="' . htmlspecialchars(rtrim($manager_url, '/') . '/admin/server_manager') . '">'
	       . htmlspecialchars($manager_url) . '</a>)' : '')
	   . '.</div>';
}
if ($verify_failed) {
	echo '<div class="text-danger small">Verification failed ' . htmlspecialchars($when($verify_failed->get('bkh_verify_time')))
	   . ': ' . htmlspecialchars((string)$verify_failed->get('bkh_verify_message') ?: 'no reason recorded') . '</div>';
}
// A verify that proved nothing either way (skipped, or refused before it
// read anything) is neither of the above, and is still what became of the
// button a person pressed.
if (!empty($milestones['verify_attempt'])) {
	echo '<div class="text-muted small">Last attempt: '
	   . htmlspecialchars((string)$milestones['verify_attempt']->get('bkh_verify_message')) . '</div>';
}
// With no key there is nothing to prove: the Recovery key row below makes one.
if ($recovery['state'] !== 'unconfigured') {
	echo '<div class="text-muted small">Your recovery key '
	   . ($ceremony ? 'was last proven ' . htmlspecialchars($when($ceremony)) : 'has never been proven')
	   . ' &mdash; <a href="/admin/admin_recovery_readiness">prove it</a>. The two together are the proof: the '
	   . 'verification shows the archives open and read with the key this machine holds; the ceremony shows '
	   . 'your own private key opens them.</div>';
}
echo '</td></tr>';

// When did a backup last run, and who ran it. A plane-backed node's local task
// never runs — its backups are dispatched by the management node, which writes no
// local task row — so falling back to the newest management-node run tells the
// truth instead of showing a dash under a task nobody scheduled here.
$local_task_ran = function () use ($when, $task) {
	echo htmlspecialchars($when($task['sct_last_run_time'] ?? null));
	if (!empty($task['sct_last_run_message'])) {
		echo ' &mdash; ' . htmlspecialchars($task['sct_last_run_message']);
	}
};
$last_mgr_run = null;
foreach ($history as $h) {
	if ($h->get('bkh_profile') === BackupProfile::MANAGER) { $last_mgr_run = $h; break; }
}

echo '<tr><th>Task last ran</th><td>';
if (!empty($task['sct_is_active'])) {
	// An active local task is what runs backups here; its own last run is the truth.
	$local_task_ran();
} elseif ($last_mgr_run) {
	// No active local task, but a management node is taking backups — report its
	// last run rather than a dash or a stale local time from before this node
	// was managed.
	echo '<span class="text-muted">A management node runs your backups</span> &mdash; last ran '
	   . htmlspecialchars($when($last_mgr_run->get('bkh_start_time')));
} elseif (!empty($task['sct_last_run_time'])) {
	// A local task that has run but is switched off — the run is real, the alert
	// above says it is paused.
	$local_task_ran();
} else {
	echo '&mdash;';
}
echo '</td></tr>';

// The recovery-key line carries its own actions once the key is verified, so the
// separate setup box below can disappear entirely — an operator returning to a
// solved problem should not have to scroll past its solution.
$rotating = !empty($_GET['rotate_recovery']);
echo '<tr><th>Recovery key</th><td>';
if ($recovery['is_ready']) {
	echo 'verified (' . htmlspecialchars($recovery['fingerprint']) . '&hellip;)';
	if (!$rotating) {
		echo ' <a href="/admin/admin_recovery_readiness#backup_recovery_key" class="ms-2 small">Verify</a>';
		echo ' <a href="?rotate_recovery=1#recovery-key" class="ms-2 small">Rotate key&hellip;</a>';
	}
	echo RecoveryKeySetupPanel::pending_change_notice((string)$recovery['fingerprint']);
} else {
	echo htmlspecialchars(BackupRecoveryKey::outstanding_summary($recovery));
}
echo '</td></tr>';
// On a management node, the encrypted servers it hosts are sealed to this key
// and follow a rotation (specs/hosted_data_promise_disk_encryption.md D8):
// how many have, and which have not yet. 'Ready' is the key backups and the
// data root seal to (root's record where there is one), not the settings key.
$sealing_ready = BackupRecoveryKey::is_ready();
if ($sealing_ready && class_exists('DataRootEscrowSync')) {
	$sealing = DataRootEscrowSync::sealing_counts();
	$sealing_n = count($sealing['sealed']) + count($sealing['behind']);
	if ($sealing_n > 0) {
		echo '<tr><th>Encrypted servers</th><td>' . count($sealing['sealed']) . ' of ' . $sealing_n . ' sealed to this key';
		if ($sealing['behind']) {
			echo '; not yet: ' . htmlspecialchars(implode(', ', $sealing['behind']))
				. ' <span class="text-muted small">(each is sent this key with its next host report, then seals its copy again within a minute)</span>';
		}
		echo '</td></tr>';
	}
}
// This server's data root (specs/hosted_data_promise_disk_encryption.md WP4):
// whether it is encrypted, what opened it, whose key its break-glass copy is
// sealed to, and on a server not hosted by an operator, encrypting it from here.
// A plain data root is shown only where encrypting it is offered (D-O: a
// release reaches production while the feature is dormant).
$dr = DataRootStatus::read();
$dr_offer = DataRootStatus::encrypt_offer($dr);
if ($dr !== null && (DataRootStatus::encrypted($dr) || $dr_offer['offered'])) {
	$site_fpr = $sealing_ready ? (string)BackupRecoveryKey::key_report()['fingerprint'] : '';
	// $variant names a second form for the same action (its own CSRF token and button).
	$dr_form = function ($action, $label, $confirm, $hidden = array(), $variant = '') use ($page) {
		$fw = $page->getFormWriter($action . $variant . '_form');
		$fw->begin_form();
		$fw->hiddeninput('action', '', array('value' => $action));
		foreach ($hidden as $name => $value) {
			$fw->hiddeninput($name, '', array('value' => $value));
		}
		$fw->submitbutton('btn_' . $action . $variant, $label, array('class' => 'btn btn-sm btn-outline-primary mt-1',
			'confirm' => $confirm));
		$fw->end_form();
	};
	echo '<tr id="data-root"><th>Data root</th><td>';
	if (DataRootStatus::encrypted($dr)) {
		$sealed = DataRootStatus::sealed_to($dr, $site_fpr);
		echo 'Encrypted (LUKS2)';
		if (($dr['reencrypt'] ?? '') !== '') {
			echo '; ' . (array('encrypt' => 'encrypting', 'decrypt' => 'decrypting', 'reencrypt' => 're-encrypting under a new key')[$dr['reencrypt']] ?? 'changing') . ' in the background'
				. (($dr['reencrypt_percent'] ?? '') !== '' ? ', ' . htmlspecialchars($dr['reencrypt_percent']) . '% done' : '');
		}
		$by = DataRootStatus::opened_by($dr);
		if ($by !== '') {
			echo '. Opened at the last boot by ' . htmlspecialchars($by);
		}
		$fpr = (string)($dr['recipient_fingerprint'] ?? '');
		if ($fpr !== '') {
			echo '. Its break-glass copy is sealed to <code>' . htmlspecialchars(substr($fpr, 0, 16)) . '&hellip;</code> ('
				. ($sealed === 'this_site' ? 'this site\'s recovery key' : ($sealed === 'operator' ? 'your operator\'s recovery key' : 'another key')) . ')';
		}
		echo '.';
		$reseal = false;
		foreach (DataRootStatus::advice($dr, $site_fpr, $sealing_ready) as $a) {
			echo '<div class="alert alert-' . htmlspecialchars($a['level']) . ' small mt-2 mb-0">' . htmlspecialchars($a['text']) . '</div>';
			$reseal = $reseal || $a['reseal'];
		}
		// A recovery key that may have been seen (D8): the volume key changes too.
		if ($sealed === 'this_site' && ($dr['reencrypt'] ?? '') === '') {
			$dr_form('data_root_rekey', 'Re-encrypt under a new key…',
				'Re-encrypt this server\'s data root under a new volume key? Do this after rotating a recovery key someone else could have seen: from then on that key opens no copy of its disk. It runs in the background for hours.');
		}
		// A TPM2 chip opens it for whoever boots the server whole (B43).
		if (DataRootStatus::tpm2_chip($dr)) {
			if (DataRootStatus::tpm2_off($dr)) {
				echo '<div class="small text-muted mt-1">Its TPM2 chip is not used: each boot asks for the recovery key. Letting the chip open it again is a command on the server, as root: <code>joinery_data_root.sh tpm2 on</code>.</div>';
			} else {
				echo '<div class="small text-muted mt-1">' . htmlspecialchars(DataRootStatus::TPM2_TEXT) . '</div>';
				if (($dr['reencrypt'] ?? '') === '') {
					$dr_form('data_root_tpm2_off', 'Ask for the key at every boot…',
						'Stop this server\'s TPM2 chip opening its data root? From the next boot it waits for the recovery key, at the console or on its unlock page, before its sites start. Letting the chip back in is a command on the server, as root.');
				}
			}
		}
		if ($reseal) {
			$dr_form('data_root_reseal', 'Seal it to this site\'s recovery key',
				'Seal this server\'s break-glass copy to this site\'s recovery key? Whoever holds the key it is sealed to now can no longer open a copy of its disk made from then on.');
		}
	} else {
		echo 'Not encrypted: a copy of this server\'s disk holds its data in plain text.';
		$offer = $dr_offer;
		if ($offer['offered']) {
			foreach ($offer['reasons'] as $why) {
				echo '<div class="small text-muted mt-1">' . htmlspecialchars($why) . '</div>';
			}
			if ($offer['ready']) {
				$encrypt_confirm = 'Encrypt this server\'s data root where it stands? Its services stop for a few seconds, then it encrypts in the background for hours, and they stop again for a few seconds when it finishes, as its logs move onto it. Its break-glass copy is sealed to this site\'s recovery key, so a reboot part-way, or a lost key slot, opens with that key.';
				if (DataRootStatus::tpm2_chip($dr)) {
					// B43: the chip, or the key at every boot.
					echo '<div class="small text-muted mt-1">' . htmlspecialchars(DataRootStatus::TPM2_TEXT) . '</div>';
					$dr_form('data_root_encrypt', 'Encrypt the data root',
						$encrypt_confirm . ' At each boot its TPM2 chip opens it.');
					$dr_form('data_root_encrypt', 'Encrypt it, asking for the key at every boot',
						$encrypt_confirm . ' Its TPM2 chip is never used: each boot waits for the recovery key, at the console or on its unlock page, before its sites start.',
						array('tpm2' => 'off'), '_keyed');
				} else {
					$dr_form('data_root_encrypt', 'Encrypt the data root', $encrypt_confirm);
				}
			}
		}
	}
	echo '</td></tr>';
}
echo '</tbody></table>';

// A backup on demand — before a risky change, or to prove the setup works
// without waiting for tonight. Only offered when a run could actually work.
if ($plan) {
	$fr = $page->getFormWriter('run_now_form');
	$fr->begin_form();
	$fr->hiddeninput('action', '', array('value' => 'run_backup'));
	$fr->submitbutton('btn_run_backup', 'Run a backup now', array('class' => 'btn btn-sm btn-primary mt-2'));
	$fr->end_form();

	// Prove the newest backup restorable, without restoring it. Two buttons
	// for two levels: opening and reading (what the schedule does), and a
	// rehearsal into scratch and a throwaway database (a person's choice; no
	// schedule runs one). Offered once there is a backup of the site's own to
	// open, a run of a chain or a standalone one, a whole site or its database.
	$newest_own = BackupVerifyLauncher::newest_run();
	if ($newest_own) {
		$fv = $page->getFormWriter('verify_form');
		$fv->begin_form();
		$fv->hiddeninput('action', '', array('value' => 'verify_backup'));
		$fv->hiddeninput('level', '', array('value' => BackupVerifier::LEVEL_READ));
		$fv->submitbutton('btn_verify', 'Verify the newest backup', array('class' => 'btn btn-sm btn-outline-primary mt-2'));
		$fv->end_form();
		$fw3 = $page->getFormWriter('rehearse_form');
		$fw3->begin_form();
		$fw3->hiddeninput('action', '', array('value' => 'verify_backup'));
		$fw3->hiddeninput('level', '', array('value' => BackupVerifier::LEVEL_REHEARSE));
		$fw3->submitbutton('btn_rehearse', 'Rehearse a restore', array('class' => 'btn btn-sm btn-outline-secondary mt-2'));
		$fw3->end_form();
		echo '<p class="text-muted small mt-2 mb-0"><strong>Verify</strong> downloads the newest backup, and for an '
		   . 'incremental one the backups it builds on, opens it with this site\'s own key, reads it to the end and '
		   . 'removes it. <strong>Rehearse</strong> does that, then unpacks the files it holds into a scratch folder and '
		   . 'loads its database into a throwaway one on this server, counts what came back, and deletes both. It needs '
		   . 'free disk of up to about four times what it downloads, checked before the download, and a PostgreSQL role that can '
		   . 'create a database. Nothing on the live site is touched either way.</p>';
	}
}

// A backup to download: the one copy that needs neither backup storage nor a
// management node nor an agent, so it is offered on every site here, managed
// or not. Built in the background (BackupDownload), then downloaded from this
// box while it lasts.
echo '<div id="download" class="mt-3">';
if ($download && $download['status'] === 'building') {
	echo '<p class="mb-1"><strong>Building a backup to download</strong>, started '
	   . htmlspecialchars($when(gmdate('Y-m-d H:i:s', (int)$download['started']))) . '. '
	   . 'A Download button appears here when it is ready; this page checks every 30 seconds.</p>';
	echo '<span hidden data-jy-reload-after="30"></span>';
} elseif ($download && $download['status'] === 'ready') {
	echo '<p class="mb-1"><strong>A backup is ready to download:</strong> '
	   . htmlspecialchars(BackupDownload::download_name($download)) . ', '
	   . htmlspecialchars(BackupRunner::human((int)$download['download_bytes'])) . ', built '
	   . htmlspecialchars($when(gmdate('Y-m-d H:i:s', (int)$download['finished']))) . '. '
	   . 'It is deleted from this server ' . htmlspecialchars($when(gmdate('Y-m-d H:i:s', (int)$download['expires']))) . '.</p>';
	echo '<a class="btn btn-sm btn-primary mt-1" href="/admin/admin_backups?download=backup">Download</a> ';
	echo '<button type="button" class="btn btn-sm btn-outline-secondary mt-1" id="btn_download_delete">Delete it now</button>';
} elseif ($download && $download['status'] === 'failed') {
	echo '<div class="alert alert-warning mb-2">The backup to download was not built: '
	   . htmlspecialchars((string)($download['message'] ?? '')) . '</div>';
}
if (!$download || $download['status'] !== 'building') {
	if ($download_offer === null) {
		echo '<p class="text-muted small mb-0">Download a backup is offered once the recovery key is set up and proven: '
		   . 'the file is sealed to it.</p>';
	} elseif ($download_offer['refusal'] !== '') {
		echo '<p class="text-muted small mb-0">Download a backup is not available: '
		   . htmlspecialchars($download_offer['refusal']) . ' The backup is built on this server before it is downloaded.</p>';
	} else {
		$size_words = (int)$download_offer['estimate'] > 0
			? 'About ' . BackupRunner::human((int)$download_offer['estimate']) . ', judging by the last full backup'
			: 'Its size is not known until it is built';
		if ($download_offer['free'] !== null) {
			$size_words .= ' (' . BackupRunner::human((int)$download_offer['free']) . ' free on this server)';
		}
		$confirm = 'Build a full backup of this site to download? It holds the site\'s files, database and web server '
			. 'configuration, sealed to your recovery key: only your recovery private key opens it. ' . $size_words . '. '
			. ((int)$download_offer['cloud_only'] > 0
				? number_format((int)$download_offer['cloud_only']) . ' offloaded file' . ((int)$download_offer['cloud_only'] === 1 ? ' is' : 's are')
				  . ' only in the cloud file store and not in it. '
				: '')
			. 'It is built on this server first, which can take a while for a large site. A Download button appears here '
			. 'when it is ready, and the file is deleted from this server a day after it is built.'
			. ($download && $download['status'] === 'ready' ? ' The backup ready now is deleted first.' : '');
		echo '<button type="button" class="btn btn-sm btn-outline-primary mt-1" id="btn_download_start" data-confirm="'
		   . htmlspecialchars($confirm) . '">'
		   . ($download && $download['status'] === 'ready' ? 'Build a new backup to download' : 'Download a backup') . '</button>';
		echo '<p class="text-muted small mt-1 mb-0">A full copy of this site in one file, for keeping somewhere of your own. '
		   . 'It never goes to backup storage and does not count as a backup taken.</p>';
	}
}
echo '</div>';
if ($download_offer !== null || ($download && $download['status'] === 'ready')) {
	echo '<script defer src="/assets/js/passkeys.js?v=' . (@filemtime(PathHelper::getIncludePath('assets/js/passkeys.js')) ?: '1') . '"></script>';
	?>
<?php echo PageScript::src('assets/js/admin-backups-download.js'); ?>
	<?php
}
$page->end_box();

// ── Recovery key ────────────────────────────────────────────────────────────
// Only while there is something to do: setting a key, proving possession, or a
// rotation in progress. A verified key needs no box — its line above holds the
// Verify and Rotate actions.
echo '<a id="recovery-key"></a>';
if (!$recovery['is_ready'] || $rotating) {
	$page->begin_box(array('title' => 'Recovery key'));
	require_once(PathHelper::getIncludePath('includes/RecoveryKeySetupPanel.php'));
	RecoveryKeySetupPanel::render($page, array('state' => $recovery));
	$page->end_box();
}

// ── Offloaded files ─────────────────────────────────────────────────────────
// Files whose bytes live in the file bucket are in no archive; each is on the
// backup storage once, and the daily check asks the bucket whether it still has
// every one. Shown once the check has run or a Bring them back has happened,
// so a site that offloads nothing never sees an empty box.
if (BackupObjectsStatus::has_content($objects_status) || CloudStoreInventoryPanel::has_content($inventory)) {
	$page->begin_box(array('title' => 'Offloaded files'));
	// What each backup holds, what is still to copy, what waits here.
	$total = $objects_status['total'];
	echo '<p class="mb-1">' . htmlspecialchars(BackupObjectsStatus::files_words($total['count'], $total['bytes']))
	   . ' live in the cloud file store.</p>';
	foreach (BackupObjectsStatus::shelf_sentences($objects_status) as $line) {
		echo '<p class="mb-1">' . htmlspecialchars($line) . '</p>';
	}
	if (!$objects_status['enabled'] && $total['count'] > 0) {
		echo '<p class="mb-1 text-muted">No backup of this site stores offloaded files yet: a backup target of this site\'s own '
		   . '(with a proven recovery key and a backup type that includes files), or a management node, copies each one to '
		   . 'its backup storage from its next run on.</p>';
	}
	$catchup = BackupObjectsStatus::catchup_sentence($objects_status);
	if ($catchup !== '') {
		echo '<p class="mb-1">' . htmlspecialchars($catchup) . ' <span class="text-muted">Each run copies more, one at a time '
		   . 'inside its budget, until this reaches zero.</span></p>';
	}
	$waiting = BackupObjectsStatus::waiting_sentence($objects_status);
	if ($waiting !== '') {
		echo '<p class="mb-1">' . htmlspecialchars($waiting) . '</p>';
	}
	$same = BackupObjectsStatus::same_account_line($objects_status);
	if ($same !== '') {
		echo '<div class="alert alert-warning mb-2">' . htmlspecialchars($same) . '</div>';
	}
	if (CloudStoreInventoryPanel::has_content($inventory)) {
		echo '<hr class="my-2">';
		echo CloudStoreInventoryPanel::render($inventory, $objects_source, '/admin/admin_backups', $manager_url);
	}
	echo '<p class="text-muted small mt-2 mb-0">Files moved to the cloud file store are served from there and are not '
	   . 'in the backup archives; each is copied to backup storage once instead, and its local copy stays on this server '
	   . 'until every backup that stores offloaded files holds it. Once a day every offloaded file is '
	   . 'checked in the file store. <a href="/admin/admin_cloud_storage">Cloud storage</a></p>';
	$page->end_box();
}

// ── Targets and schedule ────────────────────────────────────────────────────
// Configured here only when this site runs its own backups. On a managed node
// the target, schedule and retention live on the management node, so both boxes
// are hidden rather than offering this admin settings the management node would
// overrule. (The recovery key above stays: it is held on this machine and the
// management node cannot set it.)
if (!$is_managed):

$adding = !empty($_GET['add']);

echo '<a id="targets"></a>';
$page->begin_box(array('title' => 'Where backups go',
	'altlinks' => array('Add a target' => '/admin/admin_backups?add=1#targets')));

$rows = array();
foreach ($targets as $t) { $rows[] = $t; }

if ($rows) {
	echo '<table class="table"><thead><tr>'
	   . '<th>Name</th><th>Provider</th><th>Bucket</th><th>Folder</th><th>Enabled</th><th></th>'
	   . '</tr></thead><tbody>';
	foreach ($rows as $t) {
		$service = $t->is_service();
		echo '<tr>';
		echo '<td>' . htmlspecialchars($t->get('bkt_name')) . '</td>';
		echo '<td>' . htmlspecialchars(StorageProvider::label($t->get('bkt_provider'))) . '</td>';
		// getjoinery keeps these: there is no bucket or folder of this site's to show.
		echo '<td>' . ($service ? '<span class="text-muted">kept by getjoinery</span>' : htmlspecialchars((string)$t->get('bkt_bucket'))) . '</td>';
		echo '<td>' . ($service ? '' : htmlspecialchars((string)$t->get('bkt_path_prefix'))) . '</td>';
		$in_use = (int)$t->key === (int)$settings->get_setting('backup_target_id');
		echo '<td>' . ($t->get('bkt_enabled') ? 'Yes' : 'No') . ($in_use ? ', backups go here' : '') . '</td>';
		echo '<td>';
		if (!$service) {
			echo '<a class="btn btn-sm btn-outline-secondary" href="/admin/admin_backups?edit=' . (int)$t->key . '#targets">Edit</a>';
		}
		if (!$service && !$in_use && $t->get('bkt_enabled')) {
			$fu = $page->getFormWriter('use_' . (int)$t->key);
			$fu->begin_form();
			$fu->hiddeninput('action', '', array('value' => 'use_target'));
			$fu->hiddeninput('bkt_backup_target_id', '', array('value' => (int)$t->key));
			$fu->submitbutton('btn_use_' . (int)$t->key, 'Send backups here', array('class' => 'btn btn-sm btn-outline-primary'));
			$fu->end_form();
		}
		$ft = $page->getFormWriter('test_' . (int)$t->key);
		$ft->begin_form();
		$ft->hiddeninput('action', '', array('value' => 'test_target'));
		$ft->hiddeninput('bkt_backup_target_id', '', array('value' => (int)$t->key));
		$ft->submitbutton('btn_test_' . (int)$t->key, 'Test', array('class' => 'btn btn-sm btn-outline-secondary'));
		$ft->end_form();
		if (!$service) {
			$fd = $page->getFormWriter('del_' . (int)$t->key);
			$fd->begin_form();
			$fd->hiddeninput('action', '', array('value' => 'delete_target'));
			$fd->hiddeninput('bkt_backup_target_id', '', array('value' => (int)$t->key));
			$fd->submitbutton('btn_del_' . (int)$t->key, 'Delete', array('class' => 'btn btn-sm btn-outline-secondary'));
			$fd->end_form();
		}
		echo '</td></tr>';
	}
	echo '</tbody></table>';
}

$editing = null;
if ($edit_id) {
	foreach ($rows as $t) { if ((int)$t->key === $edit_id && !$t->is_service()) { $editing = $t; } }
}

if (!$rows && !$adding) {
	echo '<p class="text-muted mb-0">No target is set up yet, so backups have nowhere to go.</p>';
}

// getjoinery's backup storage, offered while backups do not go there, on a
// site connected to a getjoinery account (ServicesClient::offered()).
$service_target = ServicesClient::serviceTarget();
$service_in_use = $service_target !== null && $service_target->get('bkt_enabled')
	&& (int)Globalvars::get_instance()->get_setting('backup_target_id') === (int)$service_target->key;
if (ServicesClient::offered() && !$service_in_use && !$editing && !$adding) {
	echo '<div class="mt-3"><strong>Or store backups with Joinery.</strong> No storage account or keys: backups are '
	   . 'encrypted here with your recovery key before they leave, and getjoinery keeps them.</div>';
	$fs = $page->getFormWriter('services_shelf_use');
	$fs->begin_form();
	$fs->hiddeninput('action', '', array('value' => 'services_shelf_use'));
	$fs->submitbutton('btn_services_shelf_use', 'Store backups with Joinery', array('class' => 'btn btn-sm btn-outline-primary'));
	$fs->end_form();
}

// The form only appears when asked for — the Add a target action on this box,
// or a row's Edit button. A page whose default state is a blank credential
// form reads as unfinished setup even on a fully configured site.
if ($editing || $adding) {
	echo '<h6 class="mt-3">' . ($editing ? 'Edit target' : 'Add a target') . '</h6>';
	$fw = $page->getFormWriter('target_form');
	$fw->begin_form();
	$fw->hiddeninput('action', '', array('value' => 'save_target'));
	$fw->hiddeninput('bkt_backup_target_id', '', array('value' => $editing ? (int)$editing->key : ''));
	BackupTargetForm::render($fw, $editing);
	$fw->submitbutton('btn_save_target', $editing ? 'Save target' : 'Add target');
	$fw->end_form();
	echo '<a class="btn btn-sm btn-outline-secondary" href="/admin/admin_backups">Cancel</a>';
}
$page->end_box();

// ── Schedule and retention ──────────────────────────────────────────────────
// A summary once configured, the form only on first setup or behind Edit. The
// configured marker is a chosen target: it is the one setting with no default,
// and the thing that makes every other value here mean something.
$schedule_configured = (int)$settings->get_setting('backup_target_id') > 0;
// A refused save is answered here, with the form still open; an accepted one redirects.
$editing_schedule = !empty($_GET['edit_schedule']) || ($_POST['action'] ?? '') === 'save_schedule' || !$schedule_configured;

echo '<a id="keep"></a>';
$keep_box = array('title' => 'What to keep');
if (!$editing_schedule) {
	$keep_box['altlinks'] = array('Edit' => '/admin/admin_backups?edit_schedule=1#keep');
}
$page->begin_box($keep_box);

if ($editing_schedule) {
	// These are declared settings, so the page must not draw its own fields for
	// them — the declarations in settings.json are the single source of the label,
	// type and help, and a hand-drawn duplicate is exactly how those drift apart.
	// The recovery key lives in its own box above, so it is skipped here.
	require_once(PathHelper::getIncludePath('includes/SettingsFieldRenderer.php'));

	$fw = $page->getFormWriter('schedule_form');
	$fw->begin_form();
	$fw->hiddeninput('action', '', array('value' => 'save_schedule'));
	SettingsFieldRenderer::renderGroup($fw, 'backups', array(
		'source' => 'core',
		'skip'   => array('backup_recovery_public_key', 'backup_recovery_public_key_proven_fpr'),
		// Blank means "follow the project directory name" — show what that
		// resolves to on THIS machine, since the declaration cannot know it.
		'field_options' => array(
			'backup_path_slug' => array('placeholder' => $default_slug),
		),
	));
	$fw->submitbutton('btn_save_schedule', 'Save');
	$fw->end_form();
	if ($schedule_configured) {
		echo '<a class="btn btn-sm btn-outline-secondary" href="/admin/admin_backups">Cancel</a>';
	}
} else {
	$target_name = '';
	$target_id = (int)$settings->get_setting('backup_target_id');
	foreach ($rows as $t) {
		if ((int)$t->key === $target_id) { $target_name = (string)$t->get('bkt_name'); }
	}

	$is_db_only = $settings->get_setting('backup_type') === 'database';
	$is_full    = $is_db_only || $settings->get_setting('backup_mode') === 'full';
	$keep_days  = BackupRunner::keep_days();
	$local_days = BackupRunner::keep_local_days();
	$full_days  = BackupRunner::full_interval_days();
	$slug       = trim((string)$settings->get_setting('backup_path_slug')) ?: $default_slug;
	$excludes   = trim((string)$settings->get_setting('backup_exclude'));

	echo '<table class="table mb-2"><tbody>';
	echo '<tr><th>Backing up</th><td>'
	   . ($is_db_only ? 'Database only' : 'Whole site (files, database, web server config)') . '</td></tr>';
	echo '<tr><th>How</th><td>'
	   . ($is_full ? 'Full every time'
	               : 'Incremental — ' . ($full_days > 0 ? 'a fresh full every ' . $full_days . ' day' . ($full_days === 1 ? '' : 's')
	                                                 : 'no fresh full by age alone'))
	   . '</td></tr>';
	echo '<tr><th>Uploads to</th><td>'
	   . ($target_name !== '' ? htmlspecialchars($target_name) : '<span class="text-muted">missing target</span>')
	   . ', filed under ' . htmlspecialchars($slug) . '</td></tr>';
	// Archives and dumps stream to the bucket and are never on this server;
	// what a run leaves behind is a chain run's metadata artifact or a
	// standalone archive's envelope file, and that is what these two govern.
	echo '<tr><th>Keeping</th><td>' . $keep_days . ' days of backups offsite; what a run leaves on this server '
	   . ($settings->get_setting('backup_delete_local_after_upload') === '1'
	       ? 'is removed once uploaded'
	       : ($local_days > 0 ? 'is kept ' . $local_days . ' days' : 'is kept'))
	   . '</td></tr>';
	if ($excludes !== '') {
		echo '<tr><th>Leaving out</th><td>' . htmlspecialchars($excludes) . '</td></tr>';
	}
	echo '</tbody></table>';
}

echo '<p class="text-muted small mb-0">When backups run is set on '
   . '<a href="/admin/admin_scheduled_tasks">Scheduled Tasks</a>'
   . (!empty($task['sct_frequency'])
       ? ' — currently ' . htmlspecialchars($task['sct_frequency'])
         . ' at ' . htmlspecialchars((string)($task['sct_schedule_time'] ?? ''))
       : '') . '.</p>';
$page->end_box();

endif; // targets + schedule shown only when this site runs its own backups

// ── How long a management node keeps this site's backups ────────────────────
// The management node takes and stores them, but how long they are kept is this
// site's choice: each run reports the window and the management node deletes by
// it, never keeping fewer days than its own minimum. The same setting governs a
// site's own backups, in What to keep above when it takes them.
if ($is_managed):
	echo '<a id="keep"></a>';
	$page->begin_box(array('title' => 'How long backups are kept'));
	$fw = $page->getFormWriter('retention_form');
	$fw->begin_form();
	$fw->hiddeninput('action', '', array('value' => 'save_retention'));
	SettingsFieldRenderer::renderGroup($fw, 'backups', array(
		'source' => 'core',
		'only'   => array('backup_retention_days'),
	));
	$fw->submitbutton('btn_save_retention', 'Save');
	$fw->end_form();
	echo '<p class="text-muted small mb-0">The management node reads this at the next backup and deletes its '
	   . 'older copies of this site by it. It keeps a minimum of its own, so a shorter setting here takes '
	   . 'effect only down to that minimum.</p>';
	$page->end_box();
endif;

// ── Recent backups ──────────────────────────────────────────────────────────
// One row per run, newest first, whoever ran it: a site's own runs and a
// management node's copies of it both seal to this site's recovery key, so they
// belong in one list — each row says what kind of backup it was and who ran it.
// Only this site's own runs carry a Hide action; a management node's records
// are read-only here.
$page->begin_box(array('title' => 'Recent backups'));

$hrows = array();
foreach ($history as $h) { $hrows[] = $h; }

$backup_kind = function ($h) {
	if ((string)$h->get('bkh_type') === 'database') { return 'Database only'; }
	if ((string)$h->get('bkh_chain_id') === '') {
		// A run that stopped before it chose full or incremental has no chain and no kind.
		return ((string)$h->get('bkh_outcome') === 'success') ? 'Full' : '—';
	}
	return ((int)$h->get('bkh_chain_seq') === 0) ? 'Full' : 'Incremental';
};

if (!$hrows) {
	echo '<p class="text-muted mb-0">No backups have run yet.</p>';
} else {
	if ($is_managed) {
		echo '<p class="text-muted small">'
		   . ($manager_url !== '' ? '<code>' . htmlspecialchars($manager_url) . '</code>' : 'A management node')
		   . ' runs this site\'s backups and stores them offsite; they open with this site\'s recovery key. '
		   . 'An incremental backup holds what changed since the run before it and restores together with '
		   . 'the last full backup before it. A restore is started from the management node and approved '
		   . 'on this page.</p>';
	} else {
		echo '<p class="text-muted small">Newest first. Runs this site made itself and runs a management node '
		   . 'made on its behalf both open with this site\'s recovery key. An incremental backup holds what '
		   . 'changed since the run before it and restores together with the last full backup before it.</p>';
	}
	echo '<table class="table"><thead><tr>'
	   . '<th>When</th><th>Backup</th><th>Run by</th><th>Result</th><th>Size</th><th>Availability</th><th></th>'
	   . '</tr></thead><tbody>';
	foreach ($hrows as $h) {
		$outcome    = (string)$h->get('bkh_outcome');
		$is_manager = ($h->get('bkh_profile') === BackupProfile::MANAGER);
		$message    = (string)$h->get('bkh_message');
		echo '<tr>';
		echo '<td>' . htmlspecialchars($when($h->get('bkh_start_time'))) . '</td>';
		echo '<td>' . htmlspecialchars($backup_kind($h)) . '</td>';
		echo '<td>' . ($is_manager
			? 'Management node' . ($manager_url !== ''
				? ' <span class="text-muted small">(' . htmlspecialchars($manager_url) . ')</span>'
				: '')
			: 'This site') . '</td>';
		echo '<td>' . ($outcome === 'failed'
			? '<strong>failed</strong>'
			: htmlspecialchars($outcome));
		// A successful run's message restates the row ("Incremental run 3 of
		// chain-..."); only a warning inside it is worth the reader's eye. A
		// failure's message is the reason, and always shown.
		if ($message !== '' && ($outcome !== 'success' || stripos($message, 'WARNING') !== false)) {
			echo '<div class="small text-muted">' . htmlspecialchars($message) . '</div>';
		}
		echo '</td>';
		echo '<td>' . htmlspecialchars(BackupRunner::human($h->get('bkh_bytes'))) . '</td>';
		// Where the backup is. Every row here still exists: a run retention
		// deleted, or one the admin hid, is not listed.
		//
		// A management node's run is the one case this site cannot answer. It was
		// uploaded with a credential that can neither list nor delete, to a shelf
		// the management node prunes on its own schedule, and that prune is never
		// reported back here — bkh_pruned_time on these rows is stamped by nobody,
		// so they would read Present forever, including backups deleted weeks ago.
		// The row states what this machine actually witnessed, which is the upload,
		// and says who owns the copy from there on.
		// Verified restorable, or failed verification, from the stamp the
		// verify left on this run — shown with the availability, since "still
		// there" and "proven to open" are the two halves of one answer.
		// A skip or a refusal stamps the message only, so the last real
		// result stands and the attempt's reason rides beside it.
		$verify_note = '';
		$verify_message = (string)$h->get('bkh_verify_message');
		$attempt = BackupVerifier::is_attempt_message($verify_message);
		if ((string)$h->get('bkh_verify_time') !== '') {
			$verify_note = ((string)$h->get('bkh_verify_outcome') === 'pass')
				? '<div class="text-success small">verified restorable &middot; ' . htmlspecialchars($when($h->get('bkh_verify_time')))
				  . ' <span class="text-muted">(' . htmlspecialchars(BackupVerifier::level_name((int)$h->get('bkh_verify_level'))) . ')</span></div>'
				: '<div class="text-danger small">verification failed &middot; ' . htmlspecialchars($when($h->get('bkh_verify_time')))
				  . (($verify_message !== '' && !$attempt) ? ' &middot; ' . htmlspecialchars($verify_message) : '')
				  . '</div>';
			if ($attempt) {
				$verify_note .= '<div class="text-muted small">since then: ' . htmlspecialchars($verify_message) . '</div>';
			}
		} elseif ($attempt) {
			$verify_note = '<div class="text-muted small">not verified &middot; ' . htmlspecialchars($verify_message) . '</div>';
		}
		echo '<td>';
		if ($outcome === 'failed') {
			echo '<span class="text-muted">not stored</span>';
		} elseif ($outcome === 'running') {
			echo '<span class="text-muted">in progress</span>';
		} elseif ($is_manager && $h->is_offsite()) {
			echo '<span class="text-muted">Uploaded</span> <span class="text-muted small">&middot; '
			   . htmlspecialchars((string)$h->get('bkh_target_name'))
			   . ', kept for as long as the management node keeps it</span>';
		} elseif ($h->is_offsite()) {
			echo '<span class="text-success">Present</span> <span class="text-muted small">&middot; '
			   . htmlspecialchars((string)$h->get('bkh_target_name')) . '</span>';
		} else {
			echo '<span class="text-success">Present</span> <span class="text-muted small">&middot; local only</span>';
		}
		echo $verify_note;
		echo '</td>';
		echo '<td>';
		// A management node owns its own records; this site hides only its own — and
		// hiding only removes the row from this list, never the stored backup.
		if (!$is_manager) {
			$fh = $page->getFormWriter('delh_' . (int)$h->key);
			$fh->begin_form();
			$fh->hiddeninput('action', '', array('value' => 'delete_history'));
			$fh->hiddeninput('bkh_backup_history_id', '', array('value' => (int)$h->key));
			$fh->submitbutton('btn_delh_' . (int)$h->key, 'Hide', array('class' => 'btn btn-sm btn-outline-secondary'));
			$fh->end_form();
		}
		echo '</td></tr>';
	}
	echo '</tbody></table>';
}
$page->end_box();

$page->admin_footer();
