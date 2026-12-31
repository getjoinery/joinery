<?php
/** @joinery-test
 * name: incident_sources
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/dns_filtering/provisioning/dns_server_update.sh]
 */
/**
 * This management node's own incident sources (incident_triage.md WP3).
 *
 * For each source, on a throwaway node: the condition holds exactly when the
 * stored facts say it does, with the severity the spec gives it, and does not
 * hold otherwise; and every source is registered from the bootstrap. The
 * three backup sources split NodeMonitorHealth::fleet_backup_health() by its
 * kind, so for any state exactly one of them (or none) holds, matching the
 * dashboard's panel. One reconciler pass over all of them on the node runs
 * clean (signals caught, the reconciler's lock held so the live task on this
 * box never sees the node).
 *
 * Run: php plugins/server_manager/tests/incident_sources_test.php
 *
 * @version 1.20 - plane:dns_server: a DNS server's updates, its old lists and the sites it gets no answer from
 * @version 1.19 - plane:recovery_key_changed: two checks half an hour apart that say the keys differ, or that the record cannot be read
 * @version 1.18 - a node with no backup yet is told its first run comes at once
 * @version 1.17 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.16 - plane:security_fix_pending: a report held until the publishing site's next publish does not read as a check that stopped
 * @version 1.15 - plane:copy_holds_updates: a warning once a site's copy is three days old, since the site takes no release
 *                meanwhile; gone when the copy is finished or discarded
 * @version 1.14 - plane:docker_series: a warning while a host's report shows a newer Docker release series than the installed one
 * @version 1.13 - plane:parser_jail: critical when a run through the parser jail is refused, with the launcher's reason
 * @version 1.12 - plane:security_fix_pending measures a wait to the machine's last look, not the plane's clock
 * @version 1.11 - plane:backups_stopped waits two days, not a week, for a new node with no recovery key
 * @version 1.10 - plane:site_refresh: a host running site containers with no nightly timer on (fleet_security_patching WP4)
 * @version 1.9 - plane:site_refresh: a site left down by a container replacement (critical), one rolled back, a
 *                base that did not build, or an engine host with no passing check for two days (multi_tenant_host_hardening D9)
 * @version 1.8 - plane:site_code_unverified: a site whose only failure is wrong_release is a warning to upgrade;
 *                beside any other failure it stays critical
 * @version 1.7 - plane:kernel_warning (a warning on a host that refuses unsigned code, never elsewhere) and
 *                plane:kernel_settings (a warning naming each setting not held), multi_tenant_host_hardening D7, D1
 * @version 1.6 - plane:cloud_account_key is registered (its conditions: escrow_tier2_test, B77)
 * @version 1.5 - the node's alerts are on: a hand-made node on dev is a test cloud box, which is quiet by default
 * @version 1.4 - plane:site_code_unverified: critical for a failed code check, naming each package; a warning
 *                for a running site not checked on a host that refuses unsigned code (host_restrictions D8)
 * @version 1.3 - plane:release_log_entry and plane:release_log_tail_blind (release_transparency O5)
 * @version 1.2 - plane:agent_update_refused (release_transparency O7)
 * @version 1.2 - plane:mail_gateway: quiet with no site on or a failed unit; critical when a site does not
 *                answer or its certificate is under a week; a warning for restarts and a two-week certificate
 * @version 1.1 - plane:machine_transfer is registered (its conditions: machine_transfer_test)
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$main = DbConnector::get_instance()->get_db_link();
$main->query('SELECT pg_advisory_lock(' . IncidentReconciler::LOCK_KEY . ')');
$signals = array();
IncidentReconciler::$dispatch = function ($signal, $payload) use (&$signals) { $signals[] = $signal; };

$node = new ManagedNode(NULL);
$node->set('mgn_name', harness_fixture_name('incident sources'));
$node->set('mgn_slug', 'harnesstest-src-' . bin2hex(random_bytes(3)));
$node->set('mgn_host', '192.0.2.44');
$node->set('mgn_ssh_user', 'root');
$node->set('mgn_site_url', 'https://sources.example');
$node->set('mgn_alerts', 'on');
$node->set('mgn_enabled', true);
$node->set('mgn_uptime_enabled', true);
$node->set('mgn_uptime_last_status', 'up');
$node->set('mgn_uptime_last_check', gmdate('Y-m-d H:i:s'));
$node->set('mgn_uptime_last_conclusive', gmdate('Y-m-d H:i:s'));
$node->save();
$node->load();
harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $node->key);
$node_id = (int)$node->key;

$set = function (array $cols) use ($node) {
	foreach ($cols as $k => $v) { $node->set($k, $v); }
	$node->save();
	$node->load();
	IncidentBackupVerdict::forget();
};

// ---------------------------------------------------------------------------
section('Every source is registered');

$names = array_keys(IncidentSources::all());
foreach (array('plane:site_down', 'plane:backup_failed', 'plane:backups_stopped', 'plane:backup_unverified', 'plane:failed_units',
	'plane:certificate', 'plane:agent_silent', 'plane:unmanageable', 'plane:monitoring_broken', 'plane:machine_transfer',
	'plane:release_log', 'plane:release_log_blind', 'plane:agent_update_refused',
	'plane:release_log_entry', 'plane:release_log_tail_blind', 'plane:mail_gateway', 'plane:site_code_unverified',
	'plane:cloud_account_key', 'plane:kernel_warning', 'plane:kernel_settings', 'plane:site_refresh',
	'plane:security_fix_pending', 'plane:old_code_serving', 'plane:parser_jail', 'plane:docker_series', 'plane:copy_holds_updates',
	'plane:recovery_key_changed', 'plane:fork_security', 'plane:dns_server') as $want) {
	check(in_array($want, $names, true), $want . ' is registered');
}

// The release-log watch belongs to this management node's own node only
// (its conditions are release_statement_test's).
check((new IncidentSourceReleaseLog())->evaluate($node) === null && (new IncidentSourceReleaseLogBlind())->evaluate($node) === null
	&& (new IncidentSourceReleaseLogEntry())->evaluate($node) === null && (new IncidentSourceReleaseLogTailBlind())->evaluate($node) === null,
	'The release-log sources say nothing about any other node');

// ---------------------------------------------------------------------------
section('Failed units');

$units = new IncidentSourceFailedUnits();
$set(array('mgn_last_host_report' => JobResultProcessor::sanitise_host_report(array('failed_units' => array('fail2ban.service', 'x.service')))));
$v = $units->evaluate($node);
check($v !== null && $v['severity'] === 'warning' && $v['title'] === '2 services on the machine failed'
	&& $v['detail']['Failed units'] === 'fail2ban.service, x.service', 'A report naming failed units holds, a warning', json_encode($v));
$set(array('mgn_last_host_report' => JobResultProcessor::sanitise_host_report(array('failed_units' => array()))));
check($units->evaluate($node) === null, 'A report naming none does not');
$set(array('mgn_last_host_report' => JobResultProcessor::sanitise_host_report(array())));
check($units->evaluate($node) === null, 'A report that could not list units does not');
$set(array('mgn_last_host_report' => null));
check($units->evaluate($node) === null, 'No report does not');

// ---------------------------------------------------------------------------
section('Kernel warnings on a host that runs strangers\' sites');

$kw = new IncidentSourceKernelWarning();
$kr = function ($warnings, $restrictions) {
	return JobResultProcessor::sanitise_host_report(array(
		'kernel_events_24h' => array('oom' => 0, 'enospc' => 0, 'io_error' => 0, 'kernel_warning' => $warnings),
		'host_restrictions' => $restrictions));
};
$set(array('mgn_last_host_report' => $kr(3, array('unsigned_packages' => 'refuse'))));
$v = $kw->evaluate($node);
check($v !== null && $v['severity'] === 'warning' && $v['title'] === 'The kernel logged 3 warnings'
	&& strpos($v['detail']['Look'], "_TRANSPORT=kernel") !== false, 'Three on a host that refuses unsigned code: a warning, saying where to look', json_encode($v));
$set(array('mgn_last_host_report' => $kr(1, array('unsigned_packages' => 'refuse'))));
check(($kw->evaluate($node)['title'] ?? '') === 'The kernel logged a warning', 'One: said as one');
$set(array('mgn_last_host_report' => $kr(0, array('unsigned_packages' => 'refuse'))));
check($kw->evaluate($node) === null, 'None in the last day: nothing');
$set(array('mgn_last_host_report' => $kr(5, 'none')));
check($kw->evaluate($node) === null && strpos($kw->cleared_text($node), 'no longer runs other people') !== false,
	'Five on a machine that refuses nothing (one owner\'s): noted on the node page, not an alarm');
$set(array('mgn_last_host_report' => JobResultProcessor::sanitise_host_report(array(
	'kernel_events_24h' => array('oom' => 0, 'enospc' => 0, 'io_error' => 0), 'host_restrictions' => array('unsigned_packages' => 'refuse')))));
check($kw->evaluate($node) === null, 'A report too old to count them: nothing');
$set(array('mgn_last_host_report' => JobResultProcessor::sanitise_host_report(array(
	'kernel_events_24h' => 'unknown', 'host_restrictions' => array('unsigned_packages' => 'refuse')))));
check($kw->evaluate($node) === null, 'A journal the report could not read: nothing');

// ---------------------------------------------------------------------------
section('The connection table (demona, 2026-11-29)');

$ctab = new IncidentSourceConnectionTable();
$cr = function ($table, $drops) {
	$in = array('conntrack' => $table);
	if ($drops !== null) {
		$in['kernel_events_24h'] = array('oom' => 0, 'enospc' => 0, 'io_error' => 0, 'kernel_warning' => 0, 'conntrack_full' => $drops, 'syn_flood' => 0);
	}
	return JobResultProcessor::sanitise_host_report($in);
};
$set(array('mgn_last_host_report' => $cr(array('count' => 7680, 'max' => 7680), 7227)));
$v = $ctab->evaluate($node);
check($v !== null && $v['severity'] === 'critical' && $v['title'] === 'The connection table is 100% full'
	&& strpos($v['detail']['Connection table'], '7,680 of 7,680') !== false && strpos($v['detail']['In the last day'], '7,227') !== false,
	'Full, with drops: critical, naming both', json_encode($v));
$set(array('mgn_last_host_report' => $cr(array('count' => 850, 'max' => 1000), 0)));
$v = $ctab->evaluate($node);
check($v !== null && $v['severity'] === 'warning' && $v['title'] === 'The connection table is 85% full', '85% with no drop: a warning', json_encode($v));
$set(array('mgn_last_host_report' => $cr(array('count' => 300, 'max' => 65536), 12)));
$v = $ctab->evaluate($node);
check($v !== null && $v['severity'] === 'warning' && strpos($v['title'], 'dropped connections') !== false,
	'Grown and quiet now, but the last day held drops: a warning until the day passes', json_encode($v));
$set(array('mgn_last_host_report' => $cr(array('count' => 300, 'max' => 65536), 0)));
check($ctab->evaluate($node) === null && strpos($ctab->cleared_text($node), 'below 80%') !== false, 'Below 80% and no drop: nothing');
$set(array('mgn_last_host_report' => $cr('absent', null)));
check($ctab->evaluate($node) === null, 'No table and an older report: nothing');
$set(array('mgn_last_host_report' => $cr(array('count' => 300, 'max' => 65536, 'tcp_established_seconds' => 432000, 'tcp_loose' => 1), 0)));
$v = $ctab->evaluate($node);
check($v !== null && $v['severity'] === 'warning' && $v['title'] === 'The connection table\'s settings are not held'
	&& strpos($v['detail']['Not held'], 'kept 120 hours, not 6') !== false, 'The 6 hour limit refused: a warning saying so', json_encode($v));
$set(array('mgn_last_host_report' => $cr(array('count' => 300, 'max' => 65536, 'tcp_established_seconds' => 21600, 'tcp_loose' => 0), 0)));
$v = $ctab->evaluate($node);
check($v !== null && strpos($v['detail']['Not held'], 'loose pickup is off') !== false, 'Loose pickup off: a warning (reviewer2 B4)', json_encode($v));
$set(array('mgn_last_host_report' => $cr(array('count' => 300, 'max' => 65536, 'tcp_established_seconds' => 21600, 'tcp_loose' => 1), 0)));
check($ctab->evaluate($node) === null, 'Everything held, quiet: nothing');
$set(array('mgn_last_host_report' => $cr(array('count' => 95, 'max' => 7680, 'tcp_established_seconds' => 432000, 'tcp_loose' => 1, 'up_seconds' => 60), 0)));
check($ctab->evaluate($node) === null, 'A minute after a boot, before the converger\'s first tick: the kernel\'s defaults are not a refused setting (joinerydemo, 2026-12-02)');
$set(array('mgn_last_host_report' => $cr(array('count' => 95, 'max' => 7680, 'tcp_established_seconds' => 432000, 'tcp_loose' => 1, 'up_seconds' => IncidentSourceConnectionTable::BOOT_GRACE_SECONDS), 0)));
check($ctab->evaluate($node) !== null, '  past the grace, the same report is a warning');

// ---------------------------------------------------------------------------
section('Kernel settings not held');

$ks = new IncidentSourceKernelSettings();
$hk = function ($h) { return JobResultProcessor::sanitise_host_report(array('hardening' => $h)); };
$set(array('mgn_last_host_report' => $hk(array('state' => 'drift', 'pinned' => 38, 'unread' => 0, 'drift' => array(
	array('key' => 'kernel.yama.ptrace_scope', 'live' => '0', 'want' => '1'),
	array('key' => 'net.ipv4.conf.all.accept_redirects', 'live' => '1', 'want' => '0'))))));
$v = $ks->evaluate($node);
check($v !== null && $v['severity'] === 'warning' && $v['title'] === '2 kernel settings are looser than pinned'
	&& $v['detail']['Settings'] === 'kernel.yama.ptrace_scope is 0, not 1; net.ipv4.conf.all.accept_redirects is 1, not 0',
	'Two loosened: a warning naming each, its live value and the pinned one', json_encode($v));
$set(array('mgn_last_host_report' => $hk(array('state' => 'drift', 'pinned' => 38, 'unread' => 0, 'drift' => array(
	array('key' => 'kernel.x; rm -rf /', 'live' => '0', 'want' => '1'),
	array('key' => 'kernel.kptr_restrict', 'live' => '<b>', 'want' => '2'))))));
$v = $ks->evaluate($node);
check($v !== null && $v['detail']['Settings'] === 'kernel.kptr_restrict is unknown, not 2',
	'A key that is not a sysctl name is dropped, and a value that is not a word reads unknown', json_encode($v));
$after_boot = function ($seconds) {
	return JobResultProcessor::sanitise_host_report(array(
		'generated_at' => 1798102000 + $seconds,
		'last_boot'    => array('booted_at' => 1798102000, 'previous_end' => 'reboot'),
		'hardening'    => array('state' => 'drift', 'pinned' => 41, 'unread' => 0, 'drift' => array(
			array('key' => 'net.ipv6.conf.eth0.accept_redirects', 'live' => '1', 'want' => '0')))));
};
$set(array('mgn_last_host_report' => $after_boot(89)));
check($ks->evaluate($node) === null, 'A minute and a half after a boot, before the converger\'s first run: the kernel\'s own values are not a loosened setting (heartloom, 2026-12-25)');
check(strpos($ks->cleared_text($node), 'just restarted') !== false, '  and an incident it closes does not say the settings are held', $ks->cleared_text($node));
$set(array('mgn_last_host_report' => $after_boot(IncidentSourceKernelSettings::BOOT_GRACE_SECONDS)));
$v = $ks->evaluate($node);
check($v !== null && $v['title'] === 'A kernel setting is looser than pinned', '  past the grace, the same report is a warning', json_encode($v));
$set(array('mgn_last_host_report' => $hk(array('state' => 'ok', 'pinned' => 38, 'unread' => 1, 'drift' => array()))));
check($ks->evaluate($node) === null, 'Every setting held: nothing');
$set(array('mgn_last_host_report' => $hk('unknown')));
check($ks->evaluate($node) === null, 'A container, or a report that could not read them: nothing');
$set(array('mgn_last_host_report' => JobResultProcessor::sanitise_host_report(array())));
check($ks->evaluate($node) === null && JobResultProcessor::sanitise_host_report(array())['hardening'] === null,
	'A report from before the field: nothing');

// ---------------------------------------------------------------------------
section('A recovery key that is not the recorded one');

$rks = new IncidentSourceRecoveryKeyChanged();
$rk_old = str_repeat('a', 64);
$rk_new = str_repeat('b', 64);
$rk_said = function (array $over) use ($rk_old) {
	return array('recovery_key' => JobResultProcessor::status_recovery_key($over + array('recorded' => true, 'fingerprint' => $rk_old,
		'how' => 'first seen', 'pinned_time' => '2026-11-01 08:00:00')));
};
$rk_differs = $rk_said(array('site_fingerprint' => $rk_new, 'matches' => false));
$rk_agrees = $rk_said(array('site_fingerprint' => $rk_old, 'matches' => true));
$rk_check = function ($before, array $said, string $time) use ($set) {
	$after = JobResultProcessor::fold_status_data($before, $said, 'primitive', $time);
	$set(array('mgn_last_status_data' => json_encode($after)));
	return $after;
};
$st = $rk_check(null, $rk_agrees, '2026-12-01 09:00:00');
check($rks->evaluate($node) === null && !isset($st[JobResultProcessor::RECOVERY_KEY_WRONG_SINCE]), 'The two keys agree: nothing');
$st = $rk_check($st, $rk_differs, '2026-12-01 10:00:00');
check($rks->evaluate($node) === null && $st[JobResultProcessor::RECOVERY_KEY_WRONG_SINCE] === '2026-12-01 10:00:00',
	'The first check that says they differ raises nothing: the change may be being confirmed');
$st = $rk_check($st, $rk_differs, '2026-12-01 10:05:00');
check($rks->evaluate($node) === null, 'nor does another five minutes on');
$st = $rk_check($st, array('load_1m' => 0.2), '2026-12-01 12:00:00');
check($rks->evaluate($node) === null, 'nor a later check that did not compare them');
$st = $rk_check($st, $rk_differs, '2026-12-01 12:30:00');
$v = $rks->evaluate($node);
check($v !== null && $v['severity'] === 'warning' && $v['detail']['Since'] === '2026-12-01 10:00:00 UTC'
	&& $v['detail']['The site\'s key'] === str_repeat('b', 16) && strpos($v['detail']['Recorded key'], str_repeat('a', 16)) === 0
	&& !isset($v['detail']['Declined']), 'A later check that still says so: a warning, with both keys and since when', json_encode($v));
$st = $rk_check($st, $rk_said(array('site_fingerprint' => $rk_new, 'matches' => false, 'declined_fingerprint' => $rk_new,
	'declined_time' => '2026-12-01 13:00:00')), '2026-12-01 13:30:00');
check(strpos($rks->evaluate($node)['detail']['Declined'] ?? '', '2026-12-01 13:00:00') !== false, 'A change that was declined says so');
$st = $rk_check($st, $rk_agrees, '2026-12-01 14:30:00');
check($rks->evaluate($node) === null && !isset($st[JobResultProcessor::RECOVERY_KEY_WRONG_SINCE])
	&& strpos($rks->cleared_text($node), 'are the same') !== false, 'Confirmed: gone, and the clock with it');
$st = $rk_check($st, $rk_differs, '2026-12-01 15:30:00');
check($rks->evaluate($node) === null, 'A second change starts its own clock');
$st = $rk_check(null, array(JobResultProcessor::RECOVERY_KEY_WRONG_SINCE => '2020-01-01 00:00:00') + $rk_differs, '2026-12-01 16:00:00');
check($st[JobResultProcessor::RECOVERY_KEY_WRONG_SINCE] === '2026-12-01 16:00:00', 'A node does not set the clock');
$st = $rk_check(null, array(JobResultProcessor::RECOVERY_KEY_WRONG_SINCE => '2020-01-01 00:00:00', 'load_1m' => 0.2), '2026-12-01 16:00:00');
check(!isset($st[JobResultProcessor::RECOVERY_KEY_WRONG_SINCE]), 'nor in a check that says nothing of the key', json_encode($st));
$rk_broken = array('recovery_key' => JobResultProcessor::status_recovery_key(array('recorded' => false, 'error' => 'root\'s record is unusable')));
$st = $rk_check(null, $rk_broken, '2026-12-01 09:00:00');
$st = $rk_check($st, $rk_broken, '2026-12-01 10:00:00');
$v = $rks->evaluate($node);
check($v !== null && $v['severity'] === 'critical' && strpos($v['detail']['Fix'], 'recovery-key accept') !== false,
	'A record root cannot read: critical, with the fix', json_encode($v));
check(JobResultProcessor::status_recovery_key($st['recovery_key'])['unusable'] === true, 'which the stored status still says when it is read back, as the node page does');
$rk_check($st, $rk_said(array('site_fingerprint' => null)), '2026-12-01 11:00:00');
check($rks->evaluate($node) === null && strpos($rks->cleared_text($node), 'compares no') !== false, 'A site with no proven key: nothing to compare (its missing backups are another incident)');

// ---------------------------------------------------------------------------
section('The parser jail cannot run');

$pj = new IncidentSourceParserJail();
$hj = function ($j) { return JobResultProcessor::sanitise_host_report(array('parser_jail' => $j)); };
$set(array('mgn_last_host_report' => $hj(array('state' => 'refused', 'reason' => 'joinery-jail: Landlock ABI 4 on this kernel; the fence needs 6 or later'))));
$v = $pj->evaluate($node);
check($v !== null && $v['severity'] === 'critical' && $v['detail']['Reason'] === 'joinery-jail: Landlock ABI 4 on this kernel; the fence needs 6 or later'
	&& strpos($v['detail']['Fix'] ?? '', 'Ubuntu 26.04') !== false,
	'A kernel below the jail\'s floor: critical, the launcher\'s words, and the upgrade as the fix (docker-prod, 2026-12-02)', json_encode($v));
check(strpos($v['detail']['Fix'], 'Linux 6.12') !== false && strpos($v['detail']['Fix'], 'already runs Ubuntu 26.04') !== false
	&& strpos($v['detail']['Fix'], 'upgrade that host') !== false,
	'The fix names the kernel, and for a machine already on Ubuntu 26.04 the host it runs on (node joinery, 2026-12-13)', $v['detail']['Fix']);
$set(array('mgn_last_host_report' => $hj(array('state' => 'refused', 'reason' => 'joinery-jail: user joinery-jail does not exist'))));
$v = $pj->evaluate($node);
check($v !== null && !isset($v['detail']['Fix']) && $v['detail']['Reason'] === 'joinery-jail: user joinery-jail does not exist',
	'Any other refusal: still an incident, with no kernel advice', json_encode($v));
$set(array('mgn_last_host_report' => $hj(array('state' => 'refused', 'reason' => '<script>"x"</script>'))));
$v = $pj->evaluate($node);
check($v !== null && $v['detail']['Reason'] === 'scriptx/script', 'A reason is plain text: markup and quotes dropped', json_encode($v));
$set(array('mgn_last_host_report' => $hj(array('state' => 'refused'))));
$v = $pj->evaluate($node);
check($v !== null && $v['detail']['Reason'] === 'the launcher gave none', 'A refusal with no reason still opens', json_encode($v));
$set(array('mgn_last_host_report' => $hj(array('state' => 'ok'))));
check($pj->evaluate($node) === null, 'A run went through: nothing');
$set(array('mgn_last_host_report' => $hj('none')));
check($pj->evaluate($node) === null, 'No launcher on the machine (a site container host): nothing');
$set(array('mgn_last_host_report' => $hj(array('state' => 'broken'))));
check($pj->evaluate($node) === null && $hj(array('state' => 'broken'))['parser_jail'] === 'unknown', 'Anything not its shape: unknown, nothing');
$set(array('mgn_last_host_report' => JobResultProcessor::sanitise_host_report(array())));
check($pj->evaluate($node) === null && JobResultProcessor::sanitise_host_report(array())['parser_jail'] === null,
	'A report from before the field: nothing');
$again = $hj(array('state' => 'refused', 'reason' => 'joinery-jail: Landlock ABI 4'));
check(JobResultProcessor::sanitise_host_report($again)['parser_jail'] === $again['parser_jail'], 'A stored reading reads back the same');

// ---------------------------------------------------------------------------
section('Docker has a newer release series than the host runs');

$dsr = new IncidentSourceDockerSeries();
$hd = function ($ds) {
	return JobResultProcessor::sanitise_host_report(array('security_pending' => array('checked_at' => '2026-12-03T10:00:00Z', 'check' => 'ok',
		'pending' => 0, 'critical' => 0, 'packages' => array(), 'docker_series' => $ds, 'scheduled' => true)));
};
$set(array('mgn_last_host_report' => $hd(array('installed' => '5:29.10.1-1~ubuntu.26.04~resolute', 'newest' => '5:29.11.0-1~ubuntu.26.04~resolute', 'first_seen' => '2026-12-03T09:00:00Z'))));
$v = $dsr->evaluate($node);
check($v !== null && $v['severity'] === 'warning' && $v['title'] === 'Docker 29.11 is out; this host runs 29.10, which automatic updates will not leave'
	&& strpos($v['detail']['Move'], 'docker stop $ids; apt-get install docker-ce=5:29.11.0-1~ubuntu.26.04~resolute docker-ce-cli=5:29.11.0-1~ubuntu.26.04~resolute') !== false
	&& strpos($v['detail']['Newest'], 'first seen 2026-12-03T09:00:00Z') !== false,
	'A newer series: a warning naming both series, and the move with the sites stopped around it', json_encode($v));
$set(array('mgn_last_host_report' => $hd(array('installed' => '5:29.10.1";$(id)', 'newest' => '5:29.11.0<b>'))));
check($dsr->evaluate($node) === null,
	'A version with any character Debian does not allow is not read, so none reaches the command the incident shows');
$set(array('mgn_last_host_report' => $hd(null)));
check($dsr->evaluate($node) === null, 'No newer series: nothing');
$set(array('mgn_last_host_report' => $hd(array('installed' => '5:29.10.1'))));
check($dsr->evaluate($node) === null, 'A reading missing its newest version: nothing');
$set(array('mgn_last_host_report' => JobResultProcessor::sanitise_host_report(array())));
check($dsr->evaluate($node) === null, 'A report with no security check: nothing');
$again = $hd(array('installed' => '5:29.10.1', 'newest' => '5:29.11.0', 'first_seen' => '2026-12-03T09:00:00Z'));
check(JobResultProcessor::sanitise_host_report($again)['security_pending'] === $again['security_pending'], 'A stored reading reads back the same');
check(IncidentSourceDockerSeries::series('5:29.10.1-1~ubuntu.26.04~resolute') === '29.10' && IncidentSourceDockerSeries::series('2.4.2-4') === '2.4',
	'A version\'s series: the first two numbers, after any epoch');

// ---------------------------------------------------------------------------
section('The nightly replacement of a host\'s site containers');

$srs = new IncidentSourceSiteRefresh();
$now = strtotime('2026-10-17T12:00:00Z');
$rf = function (array $over = array()) {
	return JobResultProcessor::sanitise_host_report(array('site_refresh' => array_merge(array(
		'installed_at' => '2026-10-10T01:00:00Z', 'checked_at' => '2026-10-17T01:40:00Z', 'checked_ok_at' => '2026-10-17T01:40:00Z',
		'check' => 'ok', 'check_error' => '', 'base_version' => '2.2', 'base_id' => '88bf90ef691d', 'base_built_at' => '2026-10-17T01:42:00Z',
		'base_due' => 'no', 'ran_at' => '2026-10-17T01:40:00Z', 'run' => 'nothing_due', 'run_error' => '', 'pending' => 0, 'pending_security' => 0,
		'sites' => 3, 'sites_due' => 0, 'security_packages' => array(), 'replaced' => array(), 'passed_over' => array(), 'holds' => array(),
		'scheduled' => true), $over)));
};
$set(array('mgn_last_host_report' => $rf()));
check($srs->evaluate($node, $now) === null, 'Checked last night, nothing held: nothing');
$hold = function ($site, $outcome = 'rolled_back', $base = '88bf90ef691d') {
	return array('site' => $site, 'outcome' => $outcome, 'reason' => 'the new container stopped (exited) before it was healthy and answering',
		'at' => '2026-10-17T01:52:00Z', 'base' => $base);
};
$set(array('mgn_last_host_report' => $rf(array('run' => 'incomplete', 'holds' => array($hold('wd5'))))));
$v = $srs->evaluate($node, $now);
check($v !== null && $v['severity'] === 'warning' && $v['title'] === 'wd5\'s container replacement was rolled back'
	&& strpos($v['detail']['Sites'], 'wd5 rolled back at 2026-10-17T01:52:00Z: the new container stopped') === 0
	&& strpos($v['detail']['Effect'], 'goes on replacing its other sites') !== false,
	'One site rolled back: a warning naming it and why; the host goes on with the others', json_encode($v));
$set(array('mgn_last_host_report' => $rf(array('run' => 'held', 'holds' => array($hold('wd5'), $hold('sb'))))));
$v = $srs->evaluate($node, $now);
check($v !== null && $v['severity'] === 'warning' && $v['title'] === '2 sites\' container replacements were rolled back on the same base'
	&& strpos($v['detail']['Effect'], 'stopped replacing') !== false, 'Two rolled back on the same base: the host has stopped', json_encode($v));
$set(array('mgn_last_host_report' => $rf(array('run' => 'held', 'holds' => array($hold('wd5', 'down'))))));
$v = $srs->evaluate($node, $now);
check($v !== null && $v['severity'] === 'critical' && strpos($v['title'], 'wd5 is down') === 0, 'A site left down: critical', json_encode($v));
$set(array('mgn_last_host_report' => $rf(array('holds' => array($hold('wd5', 'rolled_back', '111111111111'))))));
check($srs->evaluate($node, $now) === null, 'A hold on an older base (lifted at the next run): nothing');
$set(array('mgn_last_host_report' => $rf(array('holds' => array($hold('wd5', 'down', '111111111111'))))));
$v = $srs->evaluate($node, $now);
check($v !== null && $v['severity'] === 'critical', 'A site left down on an older base is still down: still critical', json_encode($v));
$set(array('mgn_last_host_report' => $rf(array('run' => 'base_failed', 'run_error' => 'only 100 bytes free', 'pending_security' => 9,
	'security_packages' => array('apache2', 'curl')))));
$v = $srs->evaluate($node, $now);
check($v !== null && $v['severity'] === 'warning' && $v['detail']['What'] === 'only 100 bytes free' && strpos($v['detail']['Pending'], '9 security fixes wait (apache2, curl)') === 0,
	'A base that did not build: a warning with why and what waits', json_encode($v));
$set(array('mgn_last_host_report' => $rf(array('checked_ok_at' => '2026-10-14T01:40:00Z', 'check' => 'failed', 'check_error' => 'apt-get update failed in the check container'))));
$v = $srs->evaluate($node, $now);
check($v !== null && $v['severity'] === 'warning' && strpos($v['title'], 'since 2026-10-14T01:40:00Z') !== false
	&& strpos($v['detail']['What'], 'apt-get update failed') !== false, 'No check passed for three days: a warning with the last failure', json_encode($v));
$set(array('mgn_last_host_report' => $rf(array('checked_ok_at' => '2026-10-16T13:00:00Z', 'check' => 'failed'))));
check($srs->evaluate($node, $now) === null, 'One night\'s failed check, the last good one under two days old: nothing');
$set(array('mgn_last_host_report' => $rf(array('checked_at' => '', 'checked_ok_at' => '', 'installed_at' => '2026-10-13T00:00:00Z', 'ran_at' => '', 'run' => ''))));
$v = $srs->evaluate($node, $now);
check($v !== null && strpos($v['title'], 'since 2026-10-13T00:00:00Z') !== false, 'A timer installed four days ago that never checked: a warning', json_encode($v));
$set(array('mgn_last_host_report' => $rf(array('checked_ok_at' => '2026-10-01T00:00:00Z', 'scheduled' => false))));
check($srs->evaluate($node, $now) === null, 'Not scheduled on this host: an old check alone is not an alarm');
$set(array('mgn_last_host_report' => JobResultProcessor::sanitise_host_report(array('site_refresh' => 'none'))));
check($srs->evaluate($node, $now) === null, 'Never ran (not an engine host): nothing');
$set(array('mgn_last_host_report' => JobResultProcessor::sanitise_host_report(array())));
check($srs->evaluate($node, $now) === null, 'A report from before the field: nothing');
// A host that runs site containers and no timer (docker-prod before WP4, B10).
$two_sites = array(array('name' => 'phillyzouk', 'state' => 'running'), array('name' => 'scrolldaddy', 'state' => 'running'));
$set(array('mgn_last_host_report' => JobResultProcessor::sanitise_host_report(array('site_refresh' => 'none', 'containers' => $two_sites))));
$v = $srs->evaluate($node, $now);
check($v !== null && $v['severity'] === 'warning' && strpos($v['title'], 'nightly timer is not on') !== false
	&& $v['detail']['Sites'] === 'phillyzouk, scrolldaddy',
	'Site containers and no check ever run: a warning naming them (docker-prod before WP4)', json_encode($v));
$set(array('mgn_last_host_report' => JobResultProcessor::sanitise_host_report(array('site_refresh' => array_merge(
	JobResultProcessor::sanitise_host_report(array('site_refresh' => array('scheduled' => false)))['site_refresh']), 'containers' => $two_sites))));
$v = $srs->evaluate($node, $now);
check($v !== null && strpos($v['title'], 'nightly timer is not on') !== false, 'Site containers and the timer switched off: the same warning', json_encode($v));
$set(array('mgn_last_host_report' => JobResultProcessor::sanitise_host_report(array('containers' => $two_sites))));
check($srs->evaluate($node, $now) === null, 'A report from before the field, with containers: nothing (it does not say)');
$set(array('mgn_last_host_report' => JobResultProcessor::sanitise_host_report(array('site_refresh' => 'none', 'containers' => 'none'))));
check($srs->evaluate($node, $now) === null, 'No timer and no site containers (a bare-metal machine): nothing');

// ---------------------------------------------------------------------------
section('A security fix waiting past its time (WP6)');

$sfp = new IncidentSourceSecurityFixPending();
$now = strtotime('2026-10-22T14:00:00Z');
$sp = function (array $packages, array $over = array()) {
	return JobResultProcessor::sanitise_host_report(array('security_pending' => array_merge(array(
		'installed_at' => '2026-10-20T00:00:00Z', 'checked_at' => '2026-10-22T13:50:00Z', 'checked_ok_at' => '2026-10-22T13:50:00Z',
		'check' => 'ok', 'check_error' => '', 'lists_at' => '2026-10-22T13:49:00Z', 'lists_error' => '',
		'at_once_at' => '2026-10-22T13:20:00Z', 'at_once_outcome' => 'failed', 'at_once_refresh_at' => '',
		'pending' => count($packages), 'critical' => 0, 'packages' => $packages, 'scheduled' => true), $over)));
};
$pkg = function ($name, $critical, $first) { return array('package' => $name, 'installed' => '1', 'candidate' => '2', 'critical' => $critical, 'first_seen' => $first); };
$set(array('mgn_last_host_report' => $sp(array($pkg('php8.3-fpm', true, '2026-10-22T13:30:00Z'), $pkg('curl', false, '2026-10-22T02:00:00Z')))));
check($sfp->evaluate($node, $now) === null, 'a critical fix seen half an hour ago and another fix twelve hours ago: nothing yet');
$set(array('mgn_last_host_report' => $sp(array($pkg('php8.3-fpm', true, '2026-10-22T12:30:00Z')))));
$v = $sfp->evaluate($node, $now);
check($v !== null && $v['severity'] === 'critical' && strpos($v['detail']['Waiting'], 'php8.3-fpm 2 (waiting since 2026-10-22T12:30:00Z)') === 0
	&& strpos($v['detail']['What'], 'installed at once at 2026-10-22T13:20:00Z: failed') !== false,
	'a critical fix waiting an hour and a half: critical, with the at-once install\'s outcome', json_encode($v));
// getjoinery 2026-11-26: the report was sent at the look that first saw the fix, before the at-once
// install took it a minute later; the plane read that report for an hour, until the next one.
$set(array('mgn_last_host_report' => $sp(array($pkg('apache2', true, '2026-10-22T12:50:00Z')),
	array('checked_at' => '2026-10-22T12:50:00Z', 'checked_ok_at' => '2026-10-22T12:50:00Z', 'at_once_at' => '2026-10-21T03:00:00Z'))));
check($sfp->evaluate($node, $now) === null, 'a report from the look that first saw a critical fix, read 70 minutes later: nothing (the wait runs to the look)');
// Publishing box 2026-12-17: a host_report.sh committed after the last publish is not run until the
// next one, so the last report stands. It showed the check passing; three hours on it read as stopped.
$set(array('mgn_last_host_report' => $sp(array(), array('checked_at' => '2026-10-22T10:03:00Z', 'checked_ok_at' => '2026-10-22T10:03:00Z')),
	'mgn_last_host_report_time' => '2026-10-22 10:27:00', 'mgn_script_trust' => 'ok'));
$v = $sfp->evaluate($node, $now);
check($v !== null && strpos($v['title'], 'No look for security fixes has passed since') === 0, 'no pass for four hours: a warning', json_encode($v));
$set(array('mgn_script_trust' => 'unpublished_file'));
check($sfp->evaluate($node, $now) === null, 'the same on a site whose report is held until its next publish, the report showing a pass: nothing');
check(strpos($sfp->cleared_text($node), 'held until its next publish') !== false, 'and it clears saying the report is held');
$set(array('mgn_last_host_report' => $sp(array(), array('checked_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 600), 'checked_ok_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 600))),
	'mgn_last_host_report_time' => gmdate('Y-m-d H:i:s', time() - 300)));
check(strpos($sfp->cleared_text($node), 'held until') === false,
	'a site in that state for another script, its reports still arriving, clears with the ordinary words (reviewer2 D1)', $sfp->cleared_text($node));
$set(array('mgn_last_host_report' => $sp(array(), array('checked_at' => '2026-10-22T10:03:00Z', 'checked_ok_at' => '2026-10-22T10:03:00Z')),
	'mgn_last_host_report_time' => '2026-10-22 13:50:00'));
$v = $sfp->evaluate($node, $now);
check($v !== null && strpos($v['title'], 'No look for security fixes') === 0, 'a report that itself shows no pass for over three hours still raises there', json_encode($v));
$set(array('mgn_script_trust' => 'ok', 'mgn_last_host_report_time' => null));

$set(array('mgn_last_host_report' => $sp(array($pkg('apache2', true, '2026-10-22T12:58:00Z')))));
$v = $sfp->evaluate($node, $now);
check($v !== null && $v['severity'] === 'critical' && $v['title'] === '1 critical security fix was still not installed at the next hourly check',
	'the next hourly look, 52 minutes on (the timer spreads over 15), still sees it: critical', json_encode($v));
$set(array('mgn_last_host_report' => $sp(array($pkg('apache2', true, '2026-10-22T13:20:00Z')))));
check($sfp->evaluate($node, $now) === null, 'seen 30 minutes before the last look: nothing yet');
$set(array('mgn_last_host_report' => $sp(array($pkg('curl', false, '2026-10-21T11:55:00Z')))));
check($sfp->evaluate($node, $now) === null, 'any fix: just under 26 hours to the last look, just over to the plane\'s clock: nothing yet');
$set(array('mgn_last_host_report' => $sp(array($pkg('linux-image-6.8.0-90-generic', true, '2026-10-22T11:00:00Z')))));
check($sfp->evaluate($node, $now) === null, 'the kernel, waiting three hours: nothing (the night installs it; nothing acts sooner)');
$set(array('mgn_last_host_report' => $sp(array($pkg('linux-image-6.8.0-90-generic', true, '2026-10-19T00:00:00Z')))));
$v = $sfp->evaluate($node, $now);
check($v !== null && $v['severity'] === 'warning' && strpos($v['detail']['Waiting'], 'linux-image') === 0,
	'the kernel package still waiting after days: the nightly run failed (a full /boot), a warning (reviewer2 G3)', json_encode($v));
$set(array('mgn_last_host_report' => $sp(array($pkg('curl', false, '2026-10-21T08:00:00Z')))));
$v = $sfp->evaluate($node, $now);
check($v !== null && $v['severity'] === 'warning' && strpos($v['title'], 'waited over a day') !== false, 'any fix waiting thirty hours: a warning', json_encode($v));
$set(array('mgn_last_host_report' => $sp(array(), array('checked_ok_at' => '2026-10-22T09:00:00Z', 'check' => 'failed', 'check_error' => 'the simulated upgrade failed'))));
$v = $sfp->evaluate($node, $now);
check($v !== null && $v['severity'] === 'warning' && strpos($v['detail']['What'], 'the simulated upgrade failed') !== false,
	'no check passed in five hours: a warning with the last failure', json_encode($v));
// A machine that cannot reach a mirror: apt answers 0 on the lists it has, and no fix waits on them.
$dead = array('lists_at' => '2026-10-19T09:00:00Z', 'lists_error' => 'not every package list was refreshed: Failed to fetch http://mirror.example/InRelease');
$set(array('mgn_last_host_report' => $sp(array(), $dead + array('lists_failing_since' => '2026-10-22T13:50:00Z'))));
check($sfp->evaluate($node, $now) === null, 'one refresh that failed, on lists three days old (a machine just switched on): nothing, the next hour tries again');
$set(array('mgn_last_host_report' => $sp(array(), $dead + array('lists_failing_since' => '2026-10-22T10:30:00Z'))));
$v = $sfp->evaluate($node, $now);
check($v !== null && $v['severity'] === 'warning' && $v['title'] === 'The package lists have not all been refreshed since 2026-10-19T09:00:00Z'
	&& strpos($v['detail']['What'], 'http://mirror.example/') !== false,
	'every refresh failing for over three hours: a warning, since when, naming the address', json_encode($v));
$set(array('mgn_last_host_report' => $sp(array($pkg('php8.3-fpm', true, '2026-10-22T12:30:00Z')), $dead + array('lists_failing_since' => '2026-10-22T10:30:00Z'))));
check(($sfp->evaluate($node, $now)['severity'] ?? '') === 'critical', 'a critical fix the old lists do name is still what it says first');
$set(array('mgn_last_host_report' => $sp(array(), array('checked_ok_at' => '2026-10-22T09:00:00Z', 'scheduled' => false))));
check($sfp->evaluate($node, $now) === null, 'an old check where the hourly check is off: nothing here');
$set(array('mgn_last_host_report' => JobResultProcessor::sanitise_host_report(array('security_pending' => 'none'))));
check($sfp->evaluate($node, $now) === null, 'no check ever ran (a node not on this release yet): nothing');

// ---------------------------------------------------------------------------
section('Old code still serving (WP6)');

$ocs = new IncidentSourceOldCodeServing();
$php = function ($current, $installed_at) {
	return array('php' => array('packages' => array(array('name' => 'php8.5-fpm', 'version' => '8.5.4-0ubuntu1.5', 'installed_at' => $installed_at)),
		'fpm' => array(array('binary' => '/usr/sbin/php-fpm8.5', 'running_current' => $current, 'started_at' => 1761000000))));
};
$set(array('mgn_last_host_report' => null, 'mgn_last_status_data' => $php(false, $now - 3600)));
$v = $ocs->evaluate($node, $now);
check($v !== null && $v['severity'] === 'critical' && strpos($v['title'], 'php-fpm8.5') !== false,
	'a php-fpm on a binary replaced an hour ago: critical', json_encode($v));
$set(array('mgn_last_status_data' => $php(false, $now - 120)));
check($ocs->evaluate($node, $now) === null, 'replaced two minutes ago (an install still reloading it): nothing yet');
$set(array('mgn_last_status_data' => $php(true, $now - 3600)));
check($ocs->evaluate($node, $now) === null, 'on the installed binary: nothing');
$set(array('mgn_last_status_data' => null, 'mgn_last_host_report' => JobResultProcessor::sanitise_host_report(array(
	'unattended_upgrades_last_run' => $now - 7200,
	'services_needing_restart' => array('source' => 'needrestart', 'services' => array('dbus.service', 'apache2.service'))))));
$v = $ocs->evaluate($node, $now);
check($v !== null && $v['detail']['What'] === 'apache2.service', 'needrestart naming Apache: critical; dbus (no site serves it) is not named', json_encode($v));
$set(array('mgn_last_host_report' => JobResultProcessor::sanitise_host_report(array(
	'unattended_upgrades_last_run' => $now - 60,
	'services_needing_restart' => array('source' => 'needrestart', 'services' => array('apache2.service'))))));
check($ocs->evaluate($node, $now) === null, 'the automatic updates ran a minute ago: their own restarts still under way, nothing yet');
$set(array('mgn_last_host_report' => JobResultProcessor::sanitise_host_report(array(
	'unattended_upgrades_last_run' => $now - 7200,
	'services_needing_restart' => array('source' => 'proc', 'services' => array('/usr/sbin/php-fpm8.5', '/usr/lib/postgresql/17/bin/postgres', '/usr/sbin/cron'))))));
$v = $ocs->evaluate($node, $now);
check($v !== null && $v['detail']['What'] === '/usr/sbin/php-fpm8.5; /usr/lib/postgresql/17/bin/postgres',
	'a machine without needrestart names binaries: PHP-FPM and PostgreSQL match, cron does not (reviewer2 d)', json_encode($v));
$set(array('mgn_last_host_report' => null, 'mgn_last_status_data' => null));

// ---------------------------------------------------------------------------
section('Mail apps gateway');

$mg = new IncidentSourceMailGateway();
$gw = function (array $over = array(), array $site = array()) {
	$g = array_merge(array('version' => '1.0.0', 'state' => 'active', 'restarts' => 0, 'up_seconds' => 86400, 'connections' => 4,
		'sites' => array(array_merge(array('site' => 'shop', 'name' => 'mail.shop.example', 'imap' => 'ok', 'submission' => 'ok',
			'days_left' => 60), $site))), $over);
	return JobResultProcessor::sanitise_host_report(array('mail_gateway' => $g));
};
$set(array('mgn_last_host_report' => JobResultProcessor::sanitise_host_report(array('mail_gateway' => 'none'))));
check($mg->evaluate($node) === null, 'Not installed: nothing');
$set(array('mgn_last_host_report' => $gw(array('state' => 'inactive', 'sites' => array()))));
check($mg->evaluate($node) === null, 'Installed with no site turned on, and stopped: nothing');
$set(array('mgn_last_host_report' => $gw()));
check($mg->evaluate($node) === null, 'Running, every site answering, certificate fine: nothing');
$set(array('mgn_last_host_report' => $gw(array('state' => 'inactive'), array('imap' => 'no_answer', 'submission' => 'no_answer'))));
$v = $mg->evaluate($node);
check($v !== null && $v['severity'] === 'critical' && $v['title'] === 'The mail apps gateway is not running',
	'A site on and the unit stopped: critical', json_encode($v));
$set(array('mgn_last_host_report' => $gw(array(), array('imap' => 'no_answer'))));
$v = $mg->evaluate($node);
check($v !== null && $v['severity'] === 'critical' && $v['title'] === 'The mail apps gateway does not answer mail programs'
	&& $v['detail']['Not answering'] === 'mail.shop.example: IMAP (993)', 'Running but not greeting on 993: critical, naming the site', json_encode($v));
$set(array('mgn_last_host_report' => $gw(array('state' => 'failed'), array('imap' => 'no_answer', 'submission' => 'no_answer'))));
check($mg->evaluate($node) === null, 'The unit failed outright: left to plane:failed_units, one incident for one fault');
$set(array('mgn_last_host_report' => $gw(array('restarts' => 5, 'up_seconds' => 120))));
$v = $mg->evaluate($node);
check($v !== null && $v['severity'] === 'warning' && $v['title'] === 'The mail apps gateway keeps restarting', 'Five restarts, up two minutes: a warning', json_encode($v));
$set(array('mgn_last_host_report' => $gw(array('restarts' => 5, 'up_seconds' => 7200))));
check($mg->evaluate($node) === null, 'Restarts long ago, up two hours since: nothing');
$set(array('mgn_last_host_report' => $gw(array(), array('days_left' => 10))));
$v = $mg->evaluate($node);
check($v !== null && $v['severity'] === 'warning' && $v['title'] === 'A mail apps certificate is about to expire', 'Ten days on the certificate: a warning', json_encode($v));
$set(array('mgn_last_host_report' => $gw(array(), array('days_left' => 3))));
check(($mg->evaluate($node)['severity'] ?? '') === 'critical', 'Three days: critical');
$set(array('mgn_last_host_report' => null));
check($mg->evaluate($node) === null, 'No report: nothing');

// ---------------------------------------------------------------------------
section('Site code unverified (host_restrictions D8)');

$code = new IncidentSourceSiteCodeUnverified();
$now = time();
$ok_at = gmdate('Y-m-d\TH:i:s\Z', $now - 3600);
$site_c = function (string $name, $check, string $state = 'running') {
	$c = array('name' => $name, 'state' => $state, 'health' => 'healthy', 'answers' => 'yes');
	if ($check !== null) { $c['code_check'] = $check; }
	return $c;
};
$hr = function (array $containers, $restrictions = array('unsigned_packages' => 'refuse')) use ($now) {
	$r = array('containers' => $containers, 'generated_at' => $now);
	if ($restrictions !== null) { $r['host_restrictions'] = $restrictions; }
	return JobResultProcessor::sanitise_host_report($r);
};
$set(array('mgn_last_host_report' => $hr(array($site_c('acme', array('state' => 'ok', 'at' => $ok_at, 'failures' => array()))))));
check($code->evaluate($node) === null, 'Every site checked and ok: nothing');
$set(array('mgn_last_host_report' => $hr(array(
	$site_c('acme', array('state' => 'failed', 'at' => $ok_at, 'failures' => array(
		array('kind' => 'core', 'name' => '', 'verdict' => 'tampered', 'file' => 'public_html/includes/MailIdentityGuard.php'),
		array('kind' => 'plugin', 'name' => 'mailbox', 'verdict' => 'extra_file', 'file' => 'includes/relay_admin.php'),
		array('kind' => 'theme', 'name' => 'pagey', 'verdict' => 'unsigned', 'file' => '<script>'),
	))),
	$site_c('other', array('state' => 'ok', 'at' => $ok_at, 'failures' => array())),
))));
$v = $code->evaluate($node);
check($v !== null && $v['severity'] === 'critical' && $v['title'] === 'Code on site acme is not what was shipped'
	&& $v['detail']['Site acme'] === 'core: a file was changed: public_html/includes/MailIdentityGuard.php; '
		. 'plugin mailbox: a file was added: includes/relay_admin.php; theme pagey: not built by Joinery (no signature)'
	&& !isset($v['detail']['Site other']),
	'A failed check: critical, naming the site and each package in plain words, and no other site', json_encode($v));
$set(array('mgn_last_host_report' => $hr(array(
	$site_c('acme', array('state' => 'failed', 'at' => $ok_at, 'failures' => array(array('kind' => 'core', 'name' => '', 'verdict' => 'missing_file', 'file' => 'x.php')))),
	$site_c('beta', array('state' => 'failed', 'at' => $ok_at, 'failures' => array())),
))));
$v = $code->evaluate($node);
check($v !== null && $v['title'] === 'Code on 2 sites is not what was shipped' && $v['detail']['Site beta'] === 'the check failed without naming a package',
	'Two sites failing: one incident naming both; a failure with no package listed is still a failure', json_encode($v));
$set(array('mgn_last_host_report' => $hr(array($site_c('acme', 'none'), $site_c('stale', array('state' => 'ok', 'at' => gmdate('Y-m-d\TH:i:s\Z', $now - 3 * 86400), 'failures' => array())),
	$site_c('weird', array('state' => 'bogus')), $site_c('stopped', 'none', 'exited'), $site_c('old', null)))));
$v = $code->evaluate($node);
check($v !== null && $v['severity'] === 'warning'
	&& strpos($v['detail']['Not checked'], 'acme: no check on record') !== false
	&& strpos($v['detail']['Not checked'], 'stale: last checked') !== false
	&& strpos($v['detail']['Not checked'], 'weird: the check could not be read') !== false
	&& strpos($v['detail']['Not checked'], 'old: no check on record') !== false
	&& strpos($v['detail']['Not checked'], 'stopped') === false,
	'A restricted host: a running site with no check, a stale one or an unreadable one is a warning; a stopped site is not', json_encode($v));
$set(array('mgn_last_host_report' => $hr(array($site_c('acme', 'none')), 'none')));
check($code->evaluate($node) === null, 'A host that does not refuse unsigned code: no check on record is nothing');
$set(array('mgn_last_host_report' => $hr(array($site_c('acme', 'none')), 'unknown')));
check(($code->evaluate($node)['severity'] ?? '') === 'warning', 'A host whose restrictions file cannot be read counts as restricted');
$set(array('mgn_last_host_report' => $hr(array($site_c('acme', array('state' => 'failed', 'at' => $ok_at,
	'failures' => array(array('kind' => 'plugin', 'name' => 'x', 'verdict' => 'tampered', 'file' => 'a.php'))))), 'none')));
check(($code->evaluate($node)['severity'] ?? '') === 'critical', 'A failed check is critical whatever the host says of its restrictions');
$mismatch = array('kind' => 'core', 'name' => '', 'verdict' => 'wrong_release', 'file' => 'public_html/VERSION');
$set(array('mgn_last_host_report' => $hr(array($site_c('sb', array('state' => 'failed', 'at' => $ok_at, 'failures' => array($mismatch)))))));
$v = $code->evaluate($node);
check($v !== null && $v['severity'] === 'warning' && $v['title'] === 'Site sb\'s release manifest does not match its code'
	&& $v['detail']['Site sb'] === 'core: its release manifest is another release\'s than its code'
	&& strpos($v['detail']['Release mismatch'] ?? '', 'Upgrade the site') !== false
	&& strpos($v['detail']['What to do'] ?? '', 'Find out how') === false,
	'A site whose only failure is a manifest of another release: a warning that says to upgrade, not tampering', json_encode($v));
$set(array('mgn_last_host_report' => $hr(array(
	$site_c('sb', array('state' => 'failed', 'at' => $ok_at, 'failures' => array($mismatch))),
	$site_c('sc', array('state' => 'failed', 'at' => $ok_at, 'failures' => array($mismatch,
		array('kind' => 'plugin', 'name' => 'x', 'verdict' => 'tampered', 'file' => 'a.php')))),
))));
$v = $code->evaluate($node);
check($v !== null && $v['severity'] === 'critical' && $v['title'] === 'Code on site sc is not what was shipped'
	&& isset($v['detail']['Site sb'], $v['detail']['Release mismatch'])
	&& $v['detail']['Site sc'] === 'core: its release manifest is another release\'s than its code; plugin x: a file was changed: a.php',
	'A mismatch beside a changed file is still critical, and the mismatched site is named too', json_encode($v));
// Past the report's shared failure budget (host_report 1.49) a site lists none
// and says how many it left out and whether all are a release mismatch.
$set(array('mgn_last_host_report' => $hr(array(
	$site_c('sd', array('state' => 'failed', 'at' => $ok_at, 'failures' => array(), 'omitted' => 3, 'wrong_release_only' => true)),
))));
$v = $code->evaluate($node);
check($v !== null && $v['severity'] === 'warning' && isset($v['detail']['Release mismatch'])
	&& $v['detail']['Site sd'] === 'and 3 more the host report does not list',
	'A site whose unlisted failures are all a release mismatch is a mismatch, saying how many', json_encode($v));
$set(array('mgn_last_host_report' => $hr(array(
	$site_c('se', array('state' => 'failed', 'at' => $ok_at, 'failures' => array($mismatch), 'omitted' => 4, 'wrong_release_only' => false)),
))));
$v = $code->evaluate($node);
check($v !== null && $v['severity'] === 'critical'
	&& $v['detail']['Site se'] === 'core: its release manifest is another release\'s than its code; and 4 more the host report does not list',
	'A listed mismatch with unlisted failures that are not all one is critical: the list alone would have read as a mismatch', json_encode($v));
$set(array('mgn_last_host_report' => JobResultProcessor::sanitise_host_report(array())));
check($code->evaluate($node) === null, 'A report with no containers: nothing');
$set(array('mgn_last_host_report' => null));

// ---------------------------------------------------------------------------
section('Certificate');

$cert = new IncidentSourceCertificate();
check($cert->evaluate($node) === null, 'No stored problem: nothing');
$set(array('mgn_cert_problem' => array('reason' => 'overdue', 'title' => 'TLS certificate renewal is overdue',
	'not_after' => time() + 20 * 86400, 'detail' => array('Host' => 'sources.example'))));
$v = $cert->evaluate($node);
check($v !== null && $v['severity'] === 'warning' && $v['title'] === 'TLS certificate renewal is overdue' && $v['detail']['Host'] === 'sources.example',
	'Overdue with 20 days left: a warning, with the stored diagnosis', json_encode($v));
$set(array('mgn_cert_problem' => array('reason' => 'expiring', 'title' => 'The TLS certificate expires soon', 'not_after' => time() + 3 * 86400, 'detail' => array())));
check(($cert->evaluate($node)['severity'] ?? '') === 'critical', 'Three days left: critical');
$set(array('mgn_cert_problem' => array('reason' => 'uncovered', 'title' => 'The origin certificate does not cover sources.example', 'detail' => array())));
check(($cert->evaluate($node)['severity'] ?? '') === 'warning', 'Another name\'s certificate: a warning');
$ph = function ($since) {
	return array('reason' => 'placeholder', 'title' => 'The origin still serves its placeholder certificate for sources.example',
		'since' => $since, 'detail' => array('Host' => 'sources.example'));
};
$set(array('mgn_ssl_state' => 'active', 'mgn_cert_problem' => $ph(time() - 3600)));
check($cert->evaluate($node) === null, 'The placeholder for an hour: nothing yet, a new site waits for its name (B112)');
$set(array('mgn_cert_problem' => $ph(time() - IncidentSourceCertificate::PLACEHOLDER_GRACE_SECONDS - 60)));
$v = $cert->evaluate($node);
check(($v['severity'] ?? '') === 'warning' && strpos($v['title'] ?? '', 'placeholder certificate') !== false,
	'The placeholder for over a day: a warning', json_encode($v));
$set(array('mgn_ssl_state' => 'pending'));
check($cert->evaluate($node) === null, 'Not while this plane is still provisioning the certificate, which says what it waits on');
$set(array('mgn_ssl_state' => 'active'));
$set(array('mgn_uptime_enabled' => false));
check($cert->evaluate($node) === null && strpos($cert->cleared_text($node), 'turned off') !== false,
	'Not watched while uptime monitoring (which checks it) is off, and says so when it clears');
$set(array('mgn_uptime_enabled' => true, 'mgn_cert_problem' => null));

// ---------------------------------------------------------------------------
section('Agent silent');

$silent = new IncidentSourceAgentSilent();
check($silent->evaluate($node) === null, 'An unpaired node: nothing');
$set(array('mgn_agent_public_key' => base64_encode(str_repeat("\x05", 32))));
check($silent->evaluate($node) === null, 'Paired, never checked in: nothing yet');
$set(array('mgn_agent_last_poll' => gmdate('Y-m-d H:i:s', time() - 3600)));
check($silent->evaluate($node) === null, 'Last check-in an hour ago: nothing');
$set(array('mgn_agent_last_poll' => gmdate('Y-m-d H:i:s', time() - 3 * 3600)));
$v = $silent->evaluate($node);
check($v !== null && $v['severity'] === 'critical', 'Three hours silent: critical', json_encode($v));
$set(array('mgn_agent_quiet_time' => gmdate('Y-m-d H:i:s', time() - 2 * 3600)));
check($silent->evaluate($node) === null && $silent->cleared_text($node) === 'The node is being deleted.',
	'Being deleted after its last check-in: nothing, and the clear says why');
$set(array('mgn_agent_quiet_time' => null, 'mgn_agent_last_poll' => gmdate('Y-m-d H:i:s'), 'mgn_agent_public_key' => null));

// ---------------------------------------------------------------------------
section('Agent update refused');

$refused = new IncidentSourceAgentUpdateRefused();
$set(array('mgn_agent_update_state' => 'unlogged', 'mgn_agent_update_offered' => '1.66.0', 'mgn_agent_version' => '1.65.0'));
check($refused->evaluate($node) === null, 'An unpaired node: nothing, whatever it last said');
$set(array('mgn_agent_public_key' => base64_encode(str_repeat("\x05", 32))));
$v = $refused->evaluate($node);
check($v !== null && $v['severity'] === 'critical' && strpos($v['title'], 'not in the public log') !== false
	&& $v['detail']['Version refused'] === '1.66.0' && $v['detail']['Running'] === '1.65.0',
	'A release not in the public log: critical, naming both versions', json_encode($v));
$set(array('mgn_agent_update_state' => 'verify_failed', 'mgn_agent_update_offered' => ''));
$v = $refused->evaluate($node);
check($v !== null && $v['severity'] === 'critical' && strpos($v['detail']['Version refused'], 'not named') === 0,
	'A failed verification: critical, and an unreadable manifest names no version', json_encode($v));
$set(array('mgn_agent_update_state' => 'version_rejected', 'mgn_agent_update_offered' => '1.66.0'));
check(($refused->evaluate($node)['severity'] ?? '') === 'warning', 'A version that failed to start here: a warning');
foreach (array('', 'none', 'current', 'update_pending', 'fetch_failed', 'unsigned_build', 'no_binary') as $state) {
	$set(array('mgn_agent_update_state' => $state));
	check($refused->evaluate($node) === null, "Update state '{$state}': nothing");
}
check(strpos($refused->cleared_text($node), 'v1.66.0') !== false, 'The clear names the version now on offer');
$ago = function (int $seconds) { return gmdate('Y-m-d H:i:s', time() - $seconds); };
$last_poll = $node->get('mgn_agent_last_poll');
foreach (array('fetch_failed', 'update_pending') as $state) {
	$set(array('mgn_agent_update_state' => $state, 'mgn_agent_last_poll' => $ago(30), 'mgn_agent_update_since' => $ago(86400 - 600)));
	check($refused->evaluate($node) === null, "'{$state}' for a little under a day: nothing");
	$set(array('mgn_agent_update_since' => $ago(86400 + 60)));
	$v = $refused->evaluate($node);
	check(($v['severity'] ?? '') === 'warning' && strpos($v['title'], 'for a day') !== false && $v['detail']['On offer'] === '1.66.0'
		&& $v['detail']['Running'] === '1.65.0' && strpos($v['detail']['Since'], gmdate('Y-m-d', time() - 86460)) === 0,
		"'{$state}' for a day: a warning naming both versions and since when", json_encode($v));
}
$set(array('mgn_agent_update_since' => $ago(90600), 'mgn_agent_last_poll' => $ago(90000)));
check($refused->evaluate($node) === null, 'ten minutes of it, then a machine that is off for 25 hours: nothing, it is not trying');
$set(array('mgn_agent_last_poll' => null));
check($refused->evaluate($node) === null, 'no check-in on record: nothing');
$set(array('mgn_agent_last_poll' => $ago(30)));
foreach (array('none', 'current', 'unsigned_build', 'no_binary') as $state) {
	$set(array('mgn_agent_update_state' => $state));
	check($refused->evaluate($node) === null, "'{$state}' however long: nothing");
}
$set(array('mgn_agent_update_state' => 'verify_failed'));
check(($refused->evaluate($node)['severity'] ?? '') === 'critical', 'A refusal is still told as the refusal it is');
$set(array('mgn_agent_update_state' => 'current'));
check($refused->cleared_text($node) === 'The agent is up to date (v1.66.0).', 'The clear of an agent that took it says so', $refused->cleared_text($node));
$set(array('mgn_agent_last_poll' => $last_poll, 'mgn_agent_update_since' => null, 'mgn_agent_update_state' => null, 'mgn_agent_update_offered' => null, 'mgn_agent_version' => null, 'mgn_agent_public_key' => null));

// ---------------------------------------------------------------------------
section('Unseal daemon');

$ud = new IncidentSourceUnsealDaemon();
$set(array('mgn_agent_unseal_daemon' => 'held', 'mgn_agent_public_key' => null));
check($ud->evaluate($node) === null, 'An unpaired node: nothing, whatever it last said');
$set(array('mgn_agent_public_key' => base64_encode(str_repeat("\x05", 32))));
$v = $ud->evaluate($node);
check($v !== null && $v['severity'] === 'critical' && strpos($v['title'], 'held') !== false
	&& strpos($v['detail']['What to do'], 'lift --all') !== false, 'Held: critical, and the lift is root\'s', json_encode($v));
foreach (array('down', 'previous', 'unlocked', 'swap_refused') as $state) {
	$set(array('mgn_agent_unseal_daemon' => $state));
	$v = $ud->evaluate($node);
	check(($v['severity'] ?? '') === 'warning' && ($v['detail']['State'] ?? '') === $state, "'{$state}': a warning");
}
foreach (array('', 'absent', 'running', 'restarting') as $state) {
	$set(array('mgn_agent_unseal_daemon' => $state));
	check($ud->evaluate($node) === null, "'{$state}': nothing");
}
check(strpos($ud->cleared_text($node), 'restarting') !== false, 'The clear says what the node reports now');
$set(array('mgn_agent_unseal_daemon' => null, 'mgn_agent_public_key' => null));

// ---------------------------------------------------------------------------
section('A built site whose agent was never let in; an email to its buyer that failed for good');

$na = new IncidentSourceAgentNotAdmitted();
$bm = new IncidentSourceBuyerMailFailed();
$set(array('mgn_agent_public_key' => null));
check($na->evaluate($node) === null && $bm->evaluate($node) === null, 'A node no order built: nothing from either');
$nr = new IncidentSourceSiteNoRelaySlot();
check($nr->name() === 'plane:site_no_relay_slot' && $nr->evaluate($node) === null, 'No relay slot: nothing for a node no order built');
$ia_run = bin2hex(random_bytes(4));
$ia_row = new CustomerCloudProvision(NULL);
$ia_row->set('cvp_origin', 'admin');
$ia_row->set('cvp_usr_user_id', (int)make_user('IaBuyer' . $ia_run)->key);
$ia_row->set('cvp_domain', 'ia-' . $ia_run . '.example');
$ia_row->set('cvp_slug', 'ia-' . $ia_run . '-example');
$ia_row->set('cvp_status', 'done');
$ia_row->set('cvp_buyer_email', 'ia-' . $ia_run . '@example.com');
$ia_row->set('cvp_mgn_managed_node_id', (int)$node->key);
$ia_row->save();
$ia_row->load();
harness_register_row('cvp_customer_cloud_provisions', 'cvp_customer_cloud_provision_id', $ia_row->key);
check($nr->evaluate($node) === null, 'No relay slot: nothing for a site that was never handed the fleet\'s settings');
// A failed build: named on the plane's own node, with the reason it stopped on.
$bf = new IncidentSourceSiteBuildFailed();
check($bf->name() === 'plane:site_build_failed' && $bf->evaluate($node) === null, 'Failed build: nothing on a node that is not this management node');
$bf_before = IncidentSourceSiteBuildFailed::condition();
check($bf_before === null || !isset($bf_before['detail']['ia-' . $ia_run . '.example']), 'Failed build: a built site is not named');
$ia_row->set('cvp_status', 'failed');
$ia_row->set('cvp_error', 'The account refused another server.');
$ia_row->save();
$bf_v = IncidentSourceSiteBuildFailed::condition();
check($bf_v !== null && $bf_v['severity'] === 'critical'
	&& strpos((string)($bf_v['detail']['ia-' . $ia_run . '.example'] ?? ''), 'The account refused another server.') === 0
	&& strpos((string)$bf_v['detail']['ia-' . $ia_run . '.example'], 'Retry install') !== false,
	'Failed build: critical, naming the site, its reason, and where to retry one that has a node', json_encode($bf_v));
$ia_row->set('cvp_status', 'done');
$ia_row->set('cvp_error', null);
$ia_row->save();
$bf_after = IncidentSourceSiteBuildFailed::condition();
check($bf_after === null || !isset($bf_after['detail']['ia-' . $ia_run . '.example']), 'Failed build: gone once it is built');
$ia_job = new ManagementJob(NULL);
$ia_job->set('mjb_mgn_managed_node_id', (int)$node->key);
$ia_job->set('mjb_job_type', 'install_node');
$ia_job->set('mjb_status', 'completed');
$ia_job->set('mjb_commands', json_encode(array()));
$ia_job->set('mjb_completed_time', gmdate('Y-m-d H:i:s', time() - 60));
$ia_job->save();
$ia_job->load();
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $ia_job->key);
check($na->evaluate($node) === null, 'Built a minute ago: its agent is still given time');
$ia_job->set('mjb_completed_time', gmdate('Y-m-d H:i:s', time() - IncidentSourceAgentNotAdmitted::WAIT_SECONDS - 60));
$ia_job->save();
$v = $na->evaluate($node);
check($v !== null && $v['severity'] === 'critical' && ($v['detail']['Site'] ?? '') === 'ia-' . $ia_run . '.example',
	'Built long ago with no agent paired: critical, naming the site', json_encode($v));
$set(array('mgn_agent_public_key' => base64_encode(str_repeat("\x06", 32))));
check($na->evaluate($node) === null && strpos($na->cleared_text($node), 'let in') !== false, 'Once its agent is in: nothing');
$set(array('mgn_agent_public_key' => null));

$ia_mail = function (int $status) use ($ia_run) {
	$m = new QueuedEmail(NULL);
	$m->set('equ_status', $status);
	$m->set('equ_to', 'ia-' . $ia_run . '@example.com');
	$m->set('equ_from', 'support@elsewhere.example');
	$m->set('equ_from_name', 'Elsewhere');
	$m->set('equ_to_name', 'Buyer');
	$m->set('equ_subject', 'Your site is ready: ia-' . $ia_run . '.example');
	$m->set('equ_body', 'x');
	$m->set('equ_timestamp', gmdate('Y-m-d H:i:s'));
	$m->save();
	$m->load();
	harness_register_row('equ_queued_emails', 'equ_queued_email_id', $m->key);
	return $m;
};
$ia_mail(QueuedEmail::PERMANENT_FAILURE);
$v = $bm->evaluate($node);
check($v !== null && $v['severity'] === 'warning' && strpos((string)($v['detail']['Email'] ?? ''), 'Your site is ready') !== false
	&& ($v['detail']['From'] ?? '') === 'support@elsewhere.example',
	'The ready email failed for good: a warning naming the email and the From address it used', json_encode($v));
$ia_mail(QueuedEmail::SENT);
check($bm->evaluate($node) === null, 'A later one that was sent closes it');
// A send-once notice about the site that failed for good: its next pass
// revives the row (Locked, then Error sending), and the alarm stays open
// through that and through a later email, until the notice itself is sent.
$ia_db = DbConnector::get_instance()->get_db_link();
$ia_q = $ia_db->prepare("INSERT INTO equ_queued_emails (equ_from, equ_from_name, equ_to, equ_to_name, equ_subject, equ_status,
	equ_retry_count, equ_timestamp, equ_entity_type, equ_entity_id, equ_once_key, equ_given_up_time)
	VALUES ('s@example.com', 's', ?, 'b', 'Setting up failed', ?, 0, now(), 'cvp_customer_cloud_provisions', ?, 'setup:failed', now())
	RETURNING equ_queued_email_id");
$ia_q->execute(array('ia-' . $ia_run . '@example.com', QueuedEmail::PERMANENT_FAILURE, (int)$ia_row->key));
$ia_once = (int)$ia_q->fetchColumn();
harness_register_row('equ_queued_emails', 'equ_queued_email_id', $ia_once);
check($bm->evaluate($node) !== null, 'A send-once notice about the site that failed for good opens it');
$ia_db->prepare('UPDATE equ_queued_emails SET equ_status = ? WHERE equ_queued_email_id = ?')
	->execute(array(QueuedEmail::ERROR_SENDING, $ia_once));
$ia_mail(QueuedEmail::SENT);
check($bm->evaluate($node) !== null, 'and it stays open when its next pass revives the row and another email goes (reviewer2 F2)');
$ia_db->prepare("UPDATE equ_queued_emails SET equ_status = ?, equ_service = 'dry_run' WHERE equ_queued_email_id = ?")
	->execute(array(QueuedEmail::DELETED, $ia_once));
check($bm->evaluate($node) === null, 'withdrawn by a suppression, it holds nothing open (reviewer2 N1)');
$ia_db->prepare('UPDATE equ_queued_emails SET equ_status = ?, equ_given_up_time = NULL WHERE equ_queued_email_id = ?')
	->execute(array(QueuedEmail::SENT, $ia_once));
check($bm->evaluate($node) === null, 'until the notice itself is sent');
// The node goes back to being one no order built, for the sections below.
$ia_row->set('cvp_mgn_managed_node_id', null);
$ia_row->save();

// ---------------------------------------------------------------------------
section('Support bundle refused');

$bundle = new IncidentSourceAgentBundleRefused();
$set(array('mgn_agent_bundle_state' => 'unlogged', 'mgn_agent_bundle_version' => 'abc123'));
check($bundle->evaluate($node) === null, 'An unpaired node: nothing, whatever it last said');
$set(array('mgn_agent_public_key' => base64_encode(str_repeat("\x05", 32))));
$v = $bundle->evaluate($node);
check($v !== null && $v['severity'] === 'critical' && strpos($v['title'], 'not in the public log') !== false
	&& $v['detail']['Bundle installed'] === 'abc123',
	'A bundle not in the public log: critical, naming the bundle the machine keeps', json_encode($v));
$set(array('mgn_agent_bundle_state' => 'verify_failed', 'mgn_agent_bundle_version' => ''));
$v = $bundle->evaluate($node);
check($v !== null && $v['severity'] === 'critical' && $v['detail']['Bundle installed'] === 'none',
	'A bundle that failed verification: critical', json_encode($v));
foreach (array('', 'current') as $state) {
	$set(array('mgn_agent_bundle_state' => $state));
	check($bundle->evaluate($node) === null, "Bundle state '{$state}': nothing");
}
$set(array('mgn_agent_bundle_state' => null, 'mgn_agent_bundle_version' => null, 'mgn_agent_public_key' => null));

// ---------------------------------------------------------------------------
section('Unmanageable');

$um = new IncidentSourceUnmanageable();
check($um->evaluate($node) === null, 'Scripts verify (no state): nothing');
$set(array('mgn_script_trust' => 'untrusted_manifest', 'mgn_script_trust_since' => gmdate('Y-m-d H:i:s', time() - 600)));
$v = $um->evaluate($node);
check($v !== null && $v['severity'] === 'critical' && $v['title'] === 'This node can no longer be managed', 'An unverifiable manifest: critical', json_encode($v));
$set(array('mgn_script_trust' => 'untrusted_file'));
check(($um->evaluate($node)['title'] ?? '') === 'A file on this node does not match its release', 'A file that does not match its release says so');
$set(array('mgn_script_trust' => 'ok'));
check($um->evaluate($node) === null, 'Verified again: nothing');

// ---------------------------------------------------------------------------
section('Monitoring broken');

$mb = new IncidentSourceMonitoringBroken();
check($mb->evaluate($node) === null, 'Concluding checks: nothing');
$set(array('mgn_uptime_last_error' => 'monitoring host could not resolve sources.example (timeout)'));
$v = $mb->evaluate($node);
check($v !== null && $v['severity'] === 'warning' && strpos($v['detail']['Why'], 'could not resolve') !== false,
	'A check that cannot conclude: a warning, saying why', json_encode($v));
$set(array('mgn_uptime_enabled' => false));
check($mb->evaluate($node) === null && strpos($mb->cleared_text($node), 'is off') !== false, 'Monitoring off: nothing, and the clear says so');
$set(array('mgn_uptime_enabled' => true, 'mgn_uptime_last_error' => null));

// ---------------------------------------------------------------------------
section('Backups: one kind at a time, as the dashboard judges');

$backup_sources = array('failed' => new IncidentSourceBackupFailed(), 'stopped' => new IncidentSourceBackupsStopped(),
	'unverified' => new IncidentSourceBackupUnverified());
FleetBackupPolicy::assume_task_state('on');
$holding = function () use ($backup_sources, $node): array {
	$out = array();
	foreach ($backup_sources as $kind => $src) {
		if ($src->evaluate($node) !== null) { $out[] = $kind; }
	}
	return $out;
};
check($holding() === array(), 'A node with no site root is not backed up from here: no backup incident');
check(strpos($backup_sources['failed']->cleared_text($node), 'no longer backed up from here') !== false,
	'and a clear on such a node says it is no longer backed up from here');
$set(array('mgn_web_root' => '/var/www/html/sources/public_html', 'mgn_create_time' => gmdate('Y-m-d H:i:s', time() - 10 * 86400),
	'mgn_last_status_data' => array('backup_recovery_state' => 'missing'), 'mgn_backup_recovery_fpr' => ''));
check($holding() === array('stopped') && IncidentBackupVerdict::for_node($node)['kind'] === 'stopped',
	'No recovery key on the node: backups cannot run, so backups have stopped', json_encode($holding()));
// A new site has had no chance to set one up, and only its own administrator
// can: the panel says so at once, the incident waits two days (seen on every
// new test box, 2026-10-17).
$set(array('mgn_create_time' => gmdate('Y-m-d H:i:s', time() - 86400)));
check($holding() === array() && IncidentBackupVerdict::for_node($node)['label'] === 'Cannot be backed up: no verified recovery key on the node',
	'A day-old node with no recovery key: the dashboard says so, no incident yet', json_encode($holding()));
$set(array('mgn_create_time' => gmdate('Y-m-d H:i:s', time() - 3 * 86400)));
check($holding() === array('stopped'), 'Past its first two days, the same node opens it', json_encode($holding()));
// From here on the node holds a proven key, so each case is judged on its runs.
$set(array('mgn_last_status_data' => array('backup_recovery_state' => 'proven'), 'mgn_backup_recovery_fpr' => str_repeat('ab', 16)));
check($holding() === array() && strpos($backup_sources['stopped']->cleared_text($node), 'Its first run starts as soon as the node is free') !== false,
	'Its key just proven: the incident clears, saying the first run is still to come', $backup_sources['stopped']->cleared_text($node));
$set(array('mgn_backups_resumed_time' => gmdate('Y-m-d H:i:s', time() - 9 * 86400)));
// The task that sends the runs is paused or off on this management node: the
// node's backups have stopped from that moment, whatever its last run says
// (the publishing box, 2026-12-18).
$set(array('mgn_last_backup_outcome' => 'success', 'mgn_last_backup_time' => gmdate('Y-m-d H:i:s', time() - 3600),
	'mgn_create_time' => gmdate('Y-m-d H:i:s', time() - 3600)));
FleetBackupPolicy::assume_task_state('off');
IncidentBackupVerdict::forget();
$v = $backup_sources['stopped']->evaluate($node);
check($holding() === array('stopped') && $v['severity'] === 'critical' && strpos($v['title'], 'Fleet Backups task is switched off here') !== false,
	'Fleet Backups task off: a new node backed up an hour ago opens backups stopped at once, naming the task', json_encode($v));
FleetBackupPolicy::assume_task_state('on');
$set(array('mgn_create_time' => gmdate('Y-m-d H:i:s', time() - 3 * 86400)));
$kinds_seen = array();
foreach (array(
	array('failed', gmdate('Y-m-d H:i:s', time() - 3600)),
	array('success', gmdate('Y-m-d H:i:s', time() - 3600)),
	array('success', gmdate('Y-m-d H:i:s', time() - 5 * 86400)),
	array('warning', gmdate('Y-m-d H:i:s', time() - 3600)),
	array(null, null),
) as $case) {
	$set(array('mgn_last_backup_outcome' => $case[0], 'mgn_last_backup_time' => $case[1]));
	$health = IncidentBackupVerdict::for_node($node);
	$expect = ($health !== null && !empty($health['is_problem'])) ? array($health['kind']) : array();
	$kinds_seen[$health['kind'] ?? 'none'] = true;
	$label = 'outcome ' . var_export($case[0], true) . ($case[1] ? ', ' . round((time() - strtotime($case[1] . ' UTC')) / 3600) . 'h ago' : ', never')
		. ': the dashboard says ' . ($health['label'] ?? 'nothing');
	check($holding() === $expect, $label . '; exactly its kind holds (' . implode(',', $expect ?: array('none')) . ')',
		json_encode(array('holding' => $holding(), 'kind' => $health['kind'] ?? null)));
	if ($expect) {
		$v = $backup_sources[$expect[0]]->evaluate($node);
		check($v['title'] === $health['label'] && $v['severity'] === ($expect[0] === 'unverified' ? 'warning' : 'critical'),
			'with the dashboard\'s label and the spec\'s severity');
	}
}
ksort($kinds_seen);
check(array_keys($kinds_seen) === array('failed', 'ok', 'stopped', 'unverified'),
	'The cases reached every kind: failed, ok, stopped and unverified', json_encode(array_keys($kinds_seen)));
$set(array('mgn_backup_policy' => array('enabled' => false), 'mgn_last_backup_outcome' => 'failed', 'mgn_last_backup_time' => gmdate('Y-m-d H:i:s')));
check($holding() === array(), 'Fleet backups switched off for the node: somebody\'s decision, no incident');
$set(array('mgn_backup_policy' => null, 'mgn_last_backup_outcome' => null, 'mgn_last_backup_time' => null, 'mgn_web_root' => null));

// ---------------------------------------------------------------------------
section('A copy that holds its site\'s updates for days');

$held = new IncidentSourceCopyHoldsUpdates();
check($held->evaluate($node) === null, 'A site with no copy does not hold');
$copy = new SiteCopy(NULL);
$copy->set('scp_source_node_id', $node_id);
$copy->set('scp_release', '0.8.1');
$copy->set('scp_status', SiteCopy::STATUS_DORMANT);
$copy->set('scp_create_time', gmdate('Y-m-d H:i:s'));
$copy->save();
harness_register_row('scp_site_copies', 'scp_site_copy_id', $copy->key);
check($held->evaluate($node) === null, 'A copy made today does not hold');
$copy->set('scp_create_time', gmdate('Y-m-d H:i:s', time() - (IncidentSourceCopyHoldsUpdates::WAIT_DAYS * 86400 + 60)));
$copy->save();
$v = $held->evaluate($node);
check($v !== null && $v['severity'] === 'warning' && strpos($v['title'], 'not updated') !== false
	&& $v['detail']['Copy'] === $copy->status_label() && strpos($v['detail']['Look'], 'Copy tab') !== false,
	'A dormant copy three days old holds, a warning naming the copy and the Copy tab', json_encode($v));
$copy->set('scp_status', SiteCopy::STATUS_SWITCHED);
$copy->save();
check($held->evaluate($node) !== null, 'So does a switch-over never kept');
$copy->set('scp_status', SiteCopy::STATUS_FINISHED);
$copy->save();
check($held->evaluate($node) === null && strpos($held->cleared_text($node), 'no copy any more') !== false,
	'A kept switch-over does not, and the timeline says the site takes releases again');
$copy->set('scp_status', SiteCopy::STATUS_DISCARDED);
$copy->save();
check($held->evaluate($node) === null, 'Nor a discarded copy');

// ---------------------------------------------------------------------------
section('A local fork that lacks a security fix (fork_security_notice.md)');

$fks = new IncidentSourceForkSecurity();
$fix = function (string $version, string $line = 'A coupon could be used twice', string $since = '2026-12-27 09:00:04') {
	return array('version' => $version, 'line' => $line, 'since' => $since);
};
$fork = function (string $name, array $fixes, int $more = 0, string $type = 'plugin') {
	return array('type' => $type, 'name' => $name, 'version' => '1.4.1', 'fixes' => $fixes, 'more' => $more);
};
$says = function ($fork_security, bool $with_key = true) use ($set) {
	$checks = array('checked' => '2026-12-27 10:00:07', 'checks' => array());
	if ($with_key) { $checks['fork_security'] = $fork_security; }
	$set(array('mgn_last_status_data' => array('plugin_checks' => $checks)));
};
$set(array('mgn_last_status_data' => array('php' => array())));
check($fks->evaluate($node) === null && IncidentSourceForkSecurity::lacking_of(array('php' => array())) === null, 'no plugin_checks: the site did not say, nothing');
$says(null, false);
check($fks->evaluate($node) === null && $fks->cleared_text($node) === 'The site no longer says what its local forks lack.',
	'plugin_checks without fork_security (an older Joinery): nothing, and a clear says the site no longer says');
$says('none');
check($fks->evaluate($node) === null && $fks->cleared_text($node) === 'The site no longer says what its local forks lack.', 'a section that is not one reads as not said');
$says(array('lacking' => array(), 'more' => 0));
check($fks->evaluate($node) === null && $fks->cleared_text($node) === 'The site reports no local fork in use that lacks a security fix.',
	'an empty list: nothing, and a clear says the site reports none');

$says(array('lacking' => array($fork('store', array($fix('1.4.2')))), 'more' => 0));
$v = $fks->evaluate($node);
check($v !== null && $v['title'] === 'A local fork lacks a security fix: store 1.4.2' && $v['severity'] === 'warning'
	&& ($v['detail']['1. Plugin store'] ?? '') === 'copy at 1.4.1; lacks 1.4.2: A coupon could be used twice (since 2026-12-27)'
	&& $v['parts'] === array('plugin/store/1.4.2'), 'one fix: its title, a warning, one numbered row and one part', json_encode($v));
check(($v['detail']['Reported'] ?? '') === '2026-12-27 10:00:07 UTC' && strpos($v['detail']['Then'] ?? '', 'list it all the same if the copy does not need it') !== false
	&& !isset($v['detail']['Upgrade source']) && !isset($v['detail']['Not named']) && !isset($v['detail']['Not readable']),
	'with when it was reported and what ends it; no upgrade source row when the node said none');
$own_url = (string)$node->get('mgn_site_url');
$node->set('mgn_site_url', LibraryFunctions::get_absolute_url());
check($node->is_self() && $fks->evaluate($node) === null, 'this management node\'s own node: nothing, whatever its record says');
$node->set('mgn_site_url', $own_url);

$says(array('lacking' => array($fork('store', array($fix('1.4.2'), $fix('1.4.5', 'A second hole'))), $fork('look', array($fix('2.0.1')), 0, 'theme')), 'more' => 0));
$v = $fks->evaluate($node);
check($v['title'] === '2 local forks lack 3 security fixes' && isset($v['detail']['2. Theme look'])
	&& $v['parts'] === array('plugin/store/1.4.2', 'plugin/store/1.4.5', 'theme/look/2.0.1'), 'two forks: the counted title, a row each, a part a fix', json_encode($v));
$says(array('lacking' => array(), 'more' => 3));
$v = $fks->evaluate($node);
check($v !== null && $v['title'] === "Local forks lack security fixes the site's report had no room to name" && $v['parts'] === array()
	&& strpos($v['detail']['Not named'] ?? '', '3 more local forks') === 0, 'a report with no room to name any: its own title, no part', json_encode($v));

$says(array('lacking' => array($fork('store', array(), 2)), 'more' => 0));
$v = $fks->evaluate($node);
check($v !== null && $v['title'] === "Local forks lack security fixes the site's report had no room to name" && $v['parts'] === array()
	&& ($v['detail']['1. Plugin store'] ?? '') === 'copy at 1.4.1; lacks 2 more', 'a fork with a count and no fix named is still raised, with its row', json_encode($v));
$says(array('lacking' => array($fork('store', array($fix('1.4.2'))), $fork('other', array(), 3)), 'more' => 0));
$v = $fks->evaluate($node);
check($v['title'] === 'A local fork lacks a security fix: store 1.4.2' && ($v['detail']['2. Plugin other'] ?? '') === 'copy at 1.4.1; lacks 3 more',
	'and beside one that names a fix, the title counts what is named', json_encode($v));

$name_128 = str_repeat('n', 128);
$says(array('more' => 0, 'lacking' => array(
	$fork('with/slash', array($fix('1.0.1'))), $fork($name_128 . 'n', array($fix('1.0.1'))), $fork('core', array($fix('1.0.1')), 0, 'core'),
	$fork($name_128, array($fix('1.0.1'), $fix('1.0', 'two numbers'), $fix('1.0.2', str_repeat('z', 300)))))));
$v = $fks->evaluate($node);
$row = $v['detail']['1. Plugin ' . $name_128] ?? '';
check(count($v['parts']) === 2 && strpos($row, '1.0.2: ' . str_repeat('z', 200) . ' (since') !== false && strpos($row, str_repeat('z', 201)) === false,
	'a 128-character name is kept and a 300-character line is cut', json_encode(array_keys($v['detail'])));
check(strpos($v['detail']['Not readable'] ?? '', '4 entries') === 0, 'a name with a slash, one of 129 characters, a type that is not one and a version of two numbers are counted as not readable',
	(string)($v['detail']['Not readable'] ?? ''));
$inc_probe = new IncidentRecord(NULL);
$inc_probe->set('inc_source', 'plane:fork_security');
$long_fixes = array();
for ($i = 1; $i <= 5; $i++) { $long_fixes[] = $fix('1.0.' . $i, str_repeat('L', 200)); }
$says(array('more' => 0, 'lacking' => array($fork('store', $long_fixes, 2))));
$v = $fks->evaluate($node);
$row = $v['detail']['1. Plugin store'] ?? '';
check(mb_strlen($row) <= IncidentSourceForkSecurity::VALUE_MAX && substr($row, -10) === 'and 3 more' && substr_count($row, str_repeat('L', 200)) === 4
	&& count($v['parts']) === 5, 'five long lines: whole fixes within the 1000 characters an evidence value may be, the rest counted, every fix still a part',
	mb_strlen($row) . ': ' . substr($row, -30));
$thirty = array();
for ($i = 1; $i <= 30; $i++) { $thirty[] = $fork(sprintf('f%02d', $i), array($fix('1.0.1'))); }
$says(array('more' => 0, 'lacking' => $thirty));
$v = $fks->evaluate($node);
check(count(preg_grep('/^\d+\. Plugin f/', array_keys($v['detail']))) === 20 && strpos($v['detail']['Not named'] ?? '', '10 more local forks') === 0,
	'30 forks give 20 rows and count the rest', json_encode(array_keys($v['detail'])));

// One pass: the incident opens holding its parts; a second fix is news to someone who ignored the first.
$fk_signals = array();
$fk_dispatch = IncidentReconciler::$dispatch;
IncidentReconciler::$dispatch = function ($signal, $payload) use (&$fk_signals) { $fk_signals[] = (string)$payload['summary']; };
$fk_pass = function () use ($fks, $node_id, &$fk_signals) {
	$fk_signals = array();
	return IncidentReconciler::run(array($fks->name() => $fks), array($node_id));
};
$fk_open = function () use ($node_id) {
	$r = (new MultiIncidentRecord(array('node_id' => $node_id, 'source' => 'plane:fork_security'), array('inc_incident_record_id' => 'DESC')))->first();
	if ($r !== null) { harness_register_row('inc_incident_records', 'inc_incident_record_id', $r->key); }
	return $r;
};
$says(array('lacking' => array($fork('store', array($fix('1.4.2')))), 'more' => 0));
$c = $fk_pass();
$fk = $fk_open();
check($c['opened'] === 1 && $fk !== null && $fk->parts() === array('plugin/store/1.4.2') && count($fk_signals) === 1, 'the incident opens, told once, holding its part', json_encode($c));
if ($fk !== null) {
	IncidentTriage::set($fk, IncidentRecord::TRIAGE_IGNORED, (int)make_user('fks_' . bin2hex(random_bytes(3)), 10)->key);
	$says(array('lacking' => array($fork('store', array($fix('1.4.2'), $fix('1.4.5', 'A second hole')))), 'more' => 0));
	$fk_pass();
	$fk = $fk_open();
	check($fk->triage() === IncidentRecord::TRIAGE_NEW && count($fk_signals) === 1 && strpos($fk_signals[0], 'plugin/store/1.4.5') !== false
		&& $fk->parts() === array('plugin/store/1.4.2', 'plugin/store/1.4.5'), 'a second fix puts an ignored incident back to New and tells the superadmins', json_encode($fk_signals));
	$says(null, false);
	$c = $fk_pass();
	$fk = $fk_open();
	$cleared_words = '';
	foreach (IncidentEvent::for_incident((int)$fk->key) as $e) {
		if ((string)$e->get('ine_kind') === IncidentEvent::KIND_CLEARED) { $cleared_words = (string)$e->get('ine_text'); }
	}
	check($c['cleared'] === 1 && $cleared_words === 'The site no longer says what its local forks lack.',
		'a site that stops saying clears it with words that do not say fixed', $cleared_words);
}
IncidentReconciler::$dispatch = $fk_dispatch;
$set(array('mgn_last_status_data' => array('php' => array())));

// ---------------------------------------------------------------------------
section('A DNS server and its own updates (dns_servers_update_themselves.md)');

$dnss = new IncidentSourceDnsServer();
$dns_ok = array('status' => 'ok', 'source_ok' => true, 'service_uptime_seconds' => 900, 'service_version' => '2.1.0', 'blocklists_stale' => 0,
	'caddy_version' => '2.11.9', 'update_state' => 'current', 'update_package' => '0.9.20',
	'update_since' => '2027-01-02T06:15:00Z', 'update_checked' => '2027-01-10T09:15:00Z');
$dns_says = function (array $more, array $without = array(), $at = '2027-01-10 12:00:00') use ($set, $dns_ok, $dnss, $node) {
	$set(array('mgn_last_status_data' => JobResultProcessor::fold_status_data(null,
		array_diff_key(array_merge($dns_ok, $more), array_flip($without)), NodeHealthProbe::TRANSPORT, $at)));
	return $dnss->evaluate($node);
};
$dns_page = function () use ($node) { return implode(' / ', IncidentSourceDnsServer::page_lines(NodeHealthProbe::last_said($node->get('mgn_last_status_data')))); };
$all_updates = array('update_state', 'update_since', 'update_checked', 'update_package', 'caddy_version', 'service_version', 'blocklists_stale');

check($dns_says(array()) === null, 'a server that is current says nothing');
check($dns_page() === 'DNS program 2.1.0 · Caddy 2.11.9 · from package 0.9.20 / Up to date. Last looked 2027-01-10 09:15 UTC.', 'its page says what it runs', $dns_page());
check($dnss->cleared_text($node) === 'The server reports its updates, its lists and its sites are in order.', 'and a clear says it is in order');
check($dns_says(array('service_uptime_seconds' => 9999999), $all_updates) === null && $dns_page() === ''
	&& $dnss->cleared_text($node) === 'The server no longer says how its updates, its lists and its sites are.', 'an older program says none of it: nothing');
check($dns_says(array('update_state' => 'held', 'update_reason' => 'held', 'update_checked' => '2027-01-01T06:00:00Z')) === null
	&& strpos($dns_page(), 'Updates are held on the server') !== false, 'a held server: nothing, and the page says it is held');

$v = $dns_says(array('update_state' => 'rolled_back', 'update_reason' => 'dns_once', 'update_tried' => '0.9.21', 'update_since' => '2027-01-10T09:15:00Z'));
check($v !== null && $v['title'] === 'A DNS server put an update back: package 0.9.21' && $v['severity'] === 'warning' && $v['parts'] === array('put back 0.9.21')
	&& strpos($v['detail']['Put back'], 'the previous one is back and serving, and the new one is tried once more on a later night. The other DNS server waits meanwhile.') !== false
	&& $v['detail']['Runs'] === 'DNS program 2.1.0, Caddy 2.11.9, package 0.9.20',
	'an update put back: at once, a warning', json_encode($v));
check(strpos($v['detail']['Possible cause'], 'a server too busy to answer') !== false && strpos($v['detail']['Possible cause'], 'put_back') === false,
	'  it says that load may be the cause', json_encode($v));
check(strpos($dns_page(), 'Package 0.9.21 was put back: the new DNS program did not serve; the previous one is back and serving, and the new one is tried once more on a later night.') !== false,
	'  and the page that it is tried once more', $dns_page());
$v = $dns_says(array('update_state' => 'rolled_back', 'update_reason' => 'caddy', 'update_tried' => '0.9.21'));
check($v !== null && $v['severity'] === 'warning' && $v['parts'] === array('put back twice 0.9.21')
	&& strpos($v['detail']['Put back'], 'not tried again. The other DNS server does not try the package either.') !== false
	&& strpos($v['detail']['Possible cause'], 'delete /var/lib/scrolldaddy-update/put_back') !== false,
	'put back a second time: a new part, so it is told again, with what to do', json_encode($v));
$v = $dns_says(array('update_state' => 'rolled_back', 'update_reason' => 'caddy_down', 'update_tried' => '0.9.21'));
check($v !== null && $v['severity'] === 'critical' && $v['parts'] === array('put back 0.9.21', 'does not serve since 0.9.21'),
	'and critical when the old one does not serve either, with a part of its own: it is told also when the put-back was ignored', json_encode($v));
$v = $dns_says(array('update_state' => 'refused', 'update_reason' => 'signature'));
check($v !== null && $v['parts'] === array('refused signature'), 'a refused package: at once', json_encode($v));

foreach (array(array('waiting', 'peer_down'), array('not_ready', 'prime'), array('cannot_look', 'server')) as list($state, $reason)) {
	$new = $dns_says(array('update_state' => $state, 'update_reason' => $reason, 'update_since' => '2027-01-07T12:00:01Z'));
	$old = $dns_says(array('update_state' => $state, 'update_reason' => $reason, 'update_since' => '2027-01-07T11:59:59Z'));
	check($new === null && $old !== null && $old['parts'] === array('behind') && $old['title'] === 'A DNS server has not been able to update for 3 days'
		&& strpos($old['detail']['Not updated'], IncidentSourceDnsServer::REASONS[$state][$reason]) !== false, "$state: only after three days", json_encode($old));
}
check($dns_says(array('update_state' => 'waiting', 'update_reason' => 'peer_put_back', 'update_since' => '2027-01-01T06:00:00Z')) === null,
	'one that waits because the other put it back: the other one\'s incident says it');

check($dns_says(array('update_state' => 'swapping', 'update_reason' => 'dns', 'update_since' => '2027-01-01T06:00:00Z')) === null
	&& strpos($dns_page(), 'An update is being put in.') !== false, 'one that is changing a program: nothing, and the page says so', $dns_page());

check($dns_says(array('update_checked' => '2027-01-07T12:00:01Z')) === null, 'three days without a look are not yet told');
$v = $dns_says(array('update_checked' => '2027-01-07T11:59:59Z'));
check($v !== null && $v['parts'] === array('not looking') && strpos($v['detail']['Not looking'], '2027-01-07 11:59 UTC') !== false, 'more are', json_encode($v));
$v = $dns_says(array('service_uptime_seconds' => 259201), array('update_state', 'update_since', 'update_checked', 'update_package'));
check($v !== null && strpos($v['detail']['Not looking'], 'never looked') !== false, 'and an updater that never looked, once the program has run three days', json_encode($v));
check($dns_says(array('service_uptime_seconds' => 3600), array('update_state', 'update_since', 'update_checked', 'update_package')) === null, '  but not on its first day');

$v = $dns_says(array('blocklists_stale' => 1, 'blocklists_stale_names' => 'malware'));
check($v !== null && $v['parts'] === array('old lists') && strpos($v['detail']['Old lists'], 'malware: ') === 0, 'an old list, by its category', json_encode($v));
check($dns_says(array('source_down_since' => '2027-01-10T11:30:00Z')) === null, 'a site that has not answered for half an hour: nothing');
$v = $dns_says(array('source_down_since' => '2027-01-10T10:30:00Z'));
check($v !== null && $v['parts'] === array('site'), '  for an hour and a half: told', json_encode($v));
$set(array('mgn_last_status_data' => JobResultProcessor::fold_status_data($node->get('mgn_last_status_data'), $dns_ok, NodeHealthProbe::TRANSPORT, '2027-01-10 12:05:00')));
check($dnss->evaluate($node) === null, '  and it ends when the server no longer says so');
$v = $dns_says(array('update_state' => 'refused', 'update_reason' => 'something_new', 'blocklists_stale' => 1, 'source_down_since' => '2027-01-10T10:30:00Z'));
check($v !== null && $v['title'] === 'A DNS server refused the released package, and 2 more' && $v['parts'] === array('refused something_new', 'old lists', 'site')
	&& strpos($v['detail']['Refused'], 'no reason given') !== false && strpos($v['detail']['Old lists'], '1 categories') === 0,
	'several at once: one incident with a part for each; a reason without words is said to have none', json_encode($v));
// The words cover what the updater writes, both ways.
$updater = (string)file_get_contents(PathHelper::getIncludePath('plugins/dns_filtering/provisioning/dns_server_update.sh'));
preg_match_all('/(?:finish (waiting|cannot_look|rolled_back)|(not_ready)|(refuse)|record (waiting)) ([a-z_]+)(?= |$)/m', $updater, $m, PREG_SET_ORDER);
$written = array('rolled_back' => array('dns', 'caddy', 'dns_once', 'caddy_once', 'dns_down', 'caddy_down'));
foreach ($m as $w) {
	$state = $w[1] ?: ($w[2] ?: ($w[3] ? 'refused' : $w[4]));
	$written[$state][] = $w[5];
}
foreach (IncidentSourceDnsServer::REASONS as $state => $words) {
	$has = array_unique($written[$state] ?? array());
	$known = array_keys($words);
	sort($has); sort($known);
	check($has === $known, "every reason the updater gives for $state has words, and none has words it never gives", json_encode(array($has, $known)));
}
$set(array('mgn_last_status_data' => array('php' => array())));

// ---------------------------------------------------------------------------
section('One pass with every source');

$c = IncidentReconciler::run(null, array($node_id));
check($c['busy'] === false && $c['opened'] === 0, 'A healthy node opens nothing', json_encode($c));
$set(array('mgn_last_host_report' => JobResultProcessor::sanitise_host_report(array('failed_units' => array('x.service'))),
	'mgn_script_trust' => 'untrusted_manifest'));
$c = IncidentReconciler::run(null, array($node_id));
$open = array();
foreach (new MultiIncidentRecord(array('node_id' => $node_id, 'status' => 'open')) as $r) {
	harness_register_row('inc_incident_records', 'inc_incident_record_id', $r->key);
	$open[] = (string)$r->get('inc_source');
}
sort($open);
check($open === array('plane:failed_units', 'plane:unmanageable') && $c['opened'] === 2,
	'Two conditions, two incidents', json_encode($open));
check(count($signals) === 2 && in_array(IncidentReconciler::SIGNAL_CRITICAL, $signals, true) && in_array(IncidentReconciler::SIGNAL_WARNING, $signals, true),
	'One signal each, by severity', json_encode($signals));
$set(array('mgn_last_host_report' => null, 'mgn_script_trust' => 'ok'));
$c = IncidentReconciler::run(null, array($node_id));
check($c['cleared'] === 2, 'Both clear when the facts do', json_encode($c));

IncidentReconciler::$dispatch = null;
$main->query('SELECT pg_advisory_unlock(' . IncidentReconciler::LOCK_KEY . ')');
harness_finish();
