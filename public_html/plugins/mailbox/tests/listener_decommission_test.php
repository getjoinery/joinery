<?php
/** @joinery-test
 * name: listener_decommission
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/mailbox/plugin.json, public_html/plugins/mailbox/provisioning/install_email.sh, public_html/plugins/mailbox/provisioning/provision_dkim.sh, public_html/plugins/mailbox/provisioning/provision_relay_main.sh]
 */
/**
 * Local mail listener decommission (specs/mailbox_listener_decommission.md):
 * the guardrail refusal matrix (pure), the recorded-state resolution, the
 * setting/reality mismatch inversion in the setup checks and the health
 * battery, and the helper runner's not-installed refusal. The
 * mailbox_local_listener setting is overridden in memory only
 * (harness_set_setting_mem) — nothing is persisted, and the root helper is
 * never invoked.
 *
 * Run: php tests/run.php db --filter=listener_decommission
 *
 * @version 1.5 - what the installer reads as the recorded state, with and without a warning from psql
 * @version 1.4 - local mail that came back: what the red box offers with and without a relay
 * @version 1.3 - a silent port 25 passes only while a relay is enabled
 * @version 1.2
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/listener_admin.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailSetupCheck.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailHealth.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/mailbox_relays_class.php'));

section('guardrail refusal matrix');

$good = array(
	'relay_enabled'    => true,
	'cutover_complete' => true,
	'cutover_reason'   => '',
	'spool_error'      => '',
	'outbound_local'   => false,
	'outbound_label'   => '',
);

check(mailbox_listener_guardrail_failures($good) === array(), 'all guardrails green => no refusal');

$f = mailbox_listener_guardrail_failures(array_merge($good, array('relay_enabled' => false)));
check(count($f) === 1 && strpos($f[0], 'No enabled relay') === 0, 'no enabled relay => one refusal naming it', implode(' | ', $f));

$f = mailbox_listener_guardrail_failures(array_merge($good,
	array('cutover_complete' => false, 'cutover_reason' => 'example.com\'s MX does not point at the relay (mx.example.net) yet.')));
check(count($f) === 1 && strpos($f[0], 'example.com') !== false, 'incomplete cutover => refusal carries the blocking domain', implode(' | ', $f));

$f = mailbox_listener_guardrail_failures(array_merge($good, array('cutover_complete' => false, 'cutover_reason' => '')));
check(count($f) === 1 && strpos($f[0], 'MX') !== false, 'incomplete cutover with no reason still refuses in MX terms');

$f = mailbox_listener_guardrail_failures(array_merge($good, array('spool_error' => 'never pulled')));
check(count($f) === 1 && strpos($f[0], 'spool') !== false, 'stale spool pull => refusal');

$f = mailbox_listener_guardrail_failures(array_merge($good,
	array('outbound_local' => true, 'outbound_label' => 'SMTP via this box\'s own Postfix')));
check(count($f) === 1 && strpos($f[0], 'Postfix') !== false, 'local-Postfix outbound => refusal');

$f = mailbox_listener_guardrail_failures(array(
	'relay_enabled' => false, 'cutover_complete' => false, 'cutover_reason' => '',
	'spool_error' => 'stale', 'outbound_local' => true, 'outbound_label' => 'local sendmail',
));
check(count($f) === 2, 'no relay collapses cutover/spool into one refusal; outbound stays its own', implode(' | ', $f));

section('recorded-state resolution');

harness_set_setting_mem('mailbox_local_listener', 'decommissioned');
check(mailbox_listener_setting() === 'decommissioned', 'decommissioned is read back');

harness_set_setting_mem('mailbox_local_listener', 'garbage');
check(mailbox_listener_setting() === 'active', 'anything but decommissioned resolves to active');

harness_set_setting_mem('mailbox_local_listener', 'active');
check(mailbox_listener_setting() === 'active', 'active is read back');

section('setup-check inversion (setting vs reality)');

$listening = mailbox_listener_port25_listening();
$find = function (array $rows, string $id): ?array {
	foreach ($rows as $r) {
		if ($r['id'] === $id) { return $r; }
	}
	return null;
};

harness_set_setting_mem('mailbox_local_listener', 'decommissioned');
$rows = (new InboundEmailSetupCheck())->checkHostLayer();
$port = $find($rows, 'host.port25');
check($port !== null, 'host.port25 row present under decommissioned');
if ($port !== null) {
	$relay_in_use = (MailboxRelay::active() !== null);
	check($port['status'] === ((!$listening && $relay_in_use) ? InboundEmailSetupCheck::PASS : InboundEmailSetupCheck::FAIL),
		'decommissioned inverts port 25: listening=FAIL, silent=PASS while a relay is the way in',
		'listening=' . var_export($listening, true) . ' relay=' . var_export($relay_in_use, true) . ' status=' . $port['status']);
}
$pf = $find($rows, 'host.postfix');
check($pf !== null && in_array($pf['status'], array(InboundEmailSetupCheck::PASS, InboundEmailSetupCheck::FAIL), true),
	'host.postfix row present and decided under decommissioned', $pf ? $pf['status'] : 'missing');

harness_set_setting_mem('mailbox_local_listener', 'active');
$checker = new InboundEmailSetupCheck();
$fronted = ($checker->topology()['mode'] !== 'colocated');
$port = $find($checker->checkHostLayer(), 'host.port25');
check($port !== null, 'host.port25 row present under active');
if ($port !== null) {
	$expected = $fronted ? InboundEmailSetupCheck::INFO
		: ($listening ? InboundEmailSetupCheck::PASS : InboundEmailSetupCheck::FAIL);
	check($port['status'] === $expected,
		'active keeps the topology-aware expectation (fronted=INFO, colocated tracks the listener)',
		'fronted=' . var_export($fronted, true) . ' listening=' . var_export($listening, true) . ' status=' . $port['status']);
}

section('health-battery inversion');

$relay_active = (MailboxRelay::active() !== null);
harness_set_setting_mem('mailbox_local_listener', 'decommissioned');
$threw = false;
try {
	InboundEmailHealth::checkInboundMailServer();
} catch (\Throwable $e) {
	$threw = true;
}
if ($relay_active && $listening) {
	check($threw, 'relay active + decommissioned + port 25 answering => health check fails');
} elseif ($relay_active) {
	check(!$threw, 'relay active + decommissioned + port silent => healthy');
} else {
	harness_skip('decommissioned health-check inversion', 'no active relay on this deployment');
}
harness_set_setting_mem('mailbox_local_listener', 'active');

section('cutover evaluation shape');

$state = (new InboundEmailSetupCheck())->relayCutoverState();
check(is_bool($state['complete']) && is_string($state['reason']), 'relayCutoverState returns {complete,reason}');
check($state['complete'] ? $state['reason'] === '' : $state['reason'] !== '',
	'incomplete cutover always names its blocker', var_export($state, true));

section('listener box rendering');

// A stub page satisfying the begin_box/end_box surface — the render paths are
// pure HTML emission and must not fatal for any state shape.
class ListenerBoxStubPage {
	public function begin_box(array $o): void { echo '<div class="box"><h4>' . htmlspecialchars($o['title'] ?? '') . '</h4>'; }
	public function end_box(): void { echo '</div>'; }
}
require_once(PathHelper::getIncludePath('includes/PublicPageBase.php'));
$render = function (array $state): string {
	ob_start();
	mailbox_listener_box_render(new ListenerBoxStubPage(), $state);
	return (string)ob_get_clean();
};

$html = $render(array('setting' => 'decommissioned', 'listening' => false, 'helper_installed' => true,
	'relay_enabled' => false, 'guardrail_failures' => array()));
check(strpos($html, 'Reinstall local mail') !== false && strpos($html, 'listener_restore') !== false,
	'uninstalled + no relay renders the Reinstall action');
check(strpos($html, 'nothing can deliver mail here') !== false,
	'the reinstall offer names the consequence: no inbound path at all', $html);

$html = $render(array('setting' => 'decommissioned', 'listening' => false, 'helper_installed' => true,
	'relay_enabled' => true, 'guardrail_failures' => array()));
check(trim($html) === '',
	'uninstalled while a relay still receives mail renders nothing — reinstalling has no purpose', $html);

$html = $render(array('setting' => 'decommissioned', 'listening' => true, 'helper_installed' => true,
	'relay_enabled' => true, 'guardrail_failures' => array()));
check(strpos($html, 'answers') !== false && strpos($html, 'listener_decommission') !== false,
	'uninstalled + answering port surfaces the mismatch even with a relay up');
check(strpos($html, 'value="listener_restore"') !== false,
	'and offers to keep it, for an uninstall the server refuses (a cutover not finished)', $html);

$html = $render(array('setting' => 'decommissioned', 'listening' => true, 'helper_installed' => true,
	'relay_enabled' => false, 'guardrail_failures' => array()));
check(strpos($html, 'answers') !== false && strpos($html, 'No relay is enabled') !== false,
	'the mismatch shows with no relay too, and says there is none', $html);
check(strpos($html, 'through your relay') === false && strpos($html, 'listener_decommission') === false,
	'it does not say mail arrives through a relay, nor offer the uninstall the server would refuse', $html);
check(strpos($html, 'value="listener_restore"') !== false && strpos($html, 'Reinstall local mail') !== false,
	'its one button records that local mail is back', $html);
$no_relay = array('relay_enabled' => false) + $good;
check(count(mailbox_listener_guardrail_failures($no_relay)) > 0, 'the uninstall is indeed refused with no relay');

$html = $render(array('setting' => 'active', 'listening' => true, 'helper_installed' => true,
	'relay_enabled' => true, 'guardrail_failures' => array()));
check(strpos($html, 'Uninstall local mail') !== false && strpos($html, 'alert-warning') !== false,
	'green guardrails render the amber uninstall offer');

$html = $render(array('setting' => 'active', 'listening' => true, 'helper_installed' => true, 'relay_enabled' => false,
	'guardrail_failures' => array('No enabled relay fronts this deployment — the listener is its only way to receive mail.')));
check(trim($html) === '',
	'guardrail failures render nothing at all (the Setup rows carry the missing pieces)');

$html = $render(array('setting' => 'active', 'listening' => true, 'helper_installed' => false,
	'relay_enabled' => true, 'guardrail_failures' => array()));
$needs_setup = function (string $html, string $own_action): bool {
	return strpos($html, 'has to be set up for this first') !== false && strpos($html, 'run_mail_setup') !== false
		&& strpos($html, $own_action) === false;
};
check(strpos($html, 'potential security risk') !== false && $needs_setup($html, 'listener_decommission'),
	'helper missing: the uninstall offer keeps its sentence and has the mail setup button in place of its own', $html);
$html = $render(array('setting' => 'decommissioned', 'listening' => true, 'helper_installed' => false,
	'relay_enabled' => true, 'guardrail_failures' => array()));
check(strpos($html, 'came back outside this page') !== false && $needs_setup($html, 'listener_decommission'),
	'helper missing: so does the one for a listener that came back', $html);
$html = $render(array('setting' => 'decommissioned', 'listening' => false, 'helper_installed' => false,
	'relay_enabled' => false, 'guardrail_failures' => array()));
check(strpos($html, 'nothing can deliver mail here') !== false && $needs_setup($html, 'listener_restore'),
	'helper missing: and the reinstall offer', $html);
$html = $render(array('setting' => 'active', 'listening' => true, 'helper_installed' => false,
	'relay_enabled' => false, 'guardrail_failures' => array('No enabled relay fronts this deployment.')));
check(trim($html) === '', 'helper missing and a guardrail failing: still nothing', $html);

section('the state assembler reports the relay fact');

harness_set_setting_mem('mailbox_local_listener', 'decommissioned');
$assembled = mailbox_listener_state();
check(array_key_exists('relay_enabled', $assembled) && is_bool($assembled['relay_enabled']),
	'mailbox_listener_state carries relay_enabled as a bool');
check(is_bool($assembled['postfix_running'] ?? null), 'and whether Postfix runs, which the setup check\'s row looks at');
check($assembled['relay_enabled'] === (MailboxRelay::active() !== null),
	'relay_enabled tracks the active relay, not a re-derivation');
harness_set_setting_mem('mailbox_local_listener', 'active');

section('the declared setting matches the values the code writes');

// A select whose stored value is not one of its declared options renders as the
// FIRST option, and saving that settings page then writes that option back --
// silently flipping the record. With the installer now re-asserting from this
// one value, a silent flip to 'active' re-arms the whole mail stack on the next
// deploy. So the declaration and the code must agree.
$manifest = json_decode((string)@file_get_contents(
	PathHelper::getIncludePath('plugins/mailbox/plugin.json')), true);
$declared = null;
foreach (($manifest['settings'] ?? array()) as $row) {
	if (($row['name'] ?? '') === 'mailbox_local_listener') { $declared = $row; break; }
}
check(is_array($declared), 'mailbox_local_listener is declared in plugin.json');
$options = array_keys($declared['options'] ?? array());
foreach (array('active', 'decommissioned') as $value) {
	check(in_array($value, $options, true),
		"'" . $value . "' is a declared option", implode(', ', $options));
}
check(mailbox_listener_setting() === 'active' || mailbox_listener_setting() === 'decommissioned',
	'the reader only ever resolves to a declared option', mailbox_listener_setting());

$admin_src = (string)@file_get_contents(
	PathHelper::getIncludePath('plugins/mailbox/includes/listener_admin.php'));
preg_match_all("/admin_mailbox_relay_write_setting\('mailbox_local_listener',\s*'([a-z]+)'\)/",
	$admin_src, $writes);
check(!empty($writes[1]), 'found the recorded-state writes in listener_admin.php');
foreach (array_unique($writes[1]) as $written) {
	check(in_array($written, $options, true),
		"the value listener_admin.php writes ('" . $written . "') is a declared option",
		implode(', ', $options));
}

section('the host installer honours the decommission');

// install_email.sh is the mailbox plugin's declared host_installer, so it runs
// on EVERY deploy. Unguarded, its service arming undid the decommission each
// time and the box came back with the whole local mail stack running. These
// checks pin the guard in the shipped source: a future edit that reintroduces a
// bare enable/start of a mail unit fails here rather than on a live node.
$installer = PathHelper::getIncludePath('plugins/mailbox/provisioning/install_email.sh');
$src = (string)@file_get_contents($installer);
check($src !== '', 'install_email.sh is readable', $installer);

check(strpos($src, "stg_name = 'mailbox_local_listener'") !== false,
	'install_email.sh reads the recorded listener state');
check(preg_match('/LISTENER_DECOMMISSIONED=1/', $src) === 1,
	'install_email.sh sets a decommissioned flag from that reading');

// The reading itself, run as it is written, with psql's answer made up.
$from = strpos($src, 'LISTENER_RECORDED="$(db_psql');
$to = $from === false ? false : strpos($src, "\nfi\n", $from);
check($to !== false, 'the reading is found in install_email.sh');
$reads = function (string $says) use ($src, $from, $to): string {
	return trim((string)shell_exec('bash -c ' . escapeshellarg("set -euo pipefail\nDBNAME=x\ndb_psql() { $says; }\n"
		. substr($src, (int)$from, (int)$to - (int)$from + 4) . "echo \"flag=\$LISTENER_DECOMMISSIONED\"") . ' 2>/dev/null | tail -n 1'));
};
$warns = 'echo "WARNING:  database \"x\" has a collation version mismatch" >&2; echo "HINT:  Rebuild all objects" >&2';
check($reads('echo decommissioned') === 'flag=1' && $reads('echo active') === 'flag=0' && $reads(':') === 'flag=0',
	'recorded as decommissioned is read so; active and no row are not');
check($reads("$warns; echo decommissioned") === 'flag=1' && $reads("$warns; echo active") === 'flag=0' && $reads($warns) === 'flag=0',
	'and the same when psql prints a warning before its answer', $reads("$warns; echo decommissioned"));
check($reads('echo "connection refused" >&2; return 2') === '', 'a read that fails stops the installer');

// Every line that ARMS a named mail unit must sit inside a block the guard
// controls. Arming through arm_service() uses "${svc}" and so never matches;
// what this catches is a bare `systemctl enable|start|restart postfix` written
// back in somewhere the flag does not reach — the defect itself.
preg_match_all('/^[^#\n]*systemctl\s+(?:enable|start|restart)\s+(?:postfix)\b/m',
	$src, $bare, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
$unguarded = array();
foreach ($bare as $m) {
	$before = substr($src, max(0, $m[0][1] - 500), min(500, $m[0][1]));
	if (strpos($before, 'LISTENER_DECOMMISSIONED') === false) {
		$unguarded[] = trim($m[0][0]);
	}
}
check(empty($unguarded),
	'no mail unit is armed outside the decommission guard',
	$unguarded ? implode(' | ', $unguarded) : 'every arming site is guarded');

check(count($bare) > 0, 'the arming-site scan actually found arming sites to check',
	count($bare) . ' site(s)');

check(strpos($src, 'ufw allow 25/tcp') !== false && strpos($src, 'ufw deny 25/tcp') !== false,
	'install_email.sh can both open and re-close port 25 at the firewall');

// Adding or removing a signing key must not start anything on a decommissioned
// box: `systemctl restart` starts a disabled unit just as readily as an enabled
// one. rspamd re-reads its list of signing domains on its own, so neither
// script has a reason to touch a service at all.
$dkim_path = PathHelper::getIncludePath('plugins/mailbox/provisioning/provision_dkim.sh');
$dkim_body = (string)@file_get_contents($dkim_path);
check($dkim_body !== '' && preg_match('/^[^#\n]*\b(?:systemctl|service)\b/m', $dkim_body) === 0,
	'provision_dkim.sh starts, restarts and reloads nothing', $dkim_path);
$main_path = PathHelper::getIncludePath('plugins/mailbox/provisioning/provision_relay_main.sh');
$main_body = (string)@file_get_contents($main_path);
$helper = preg_match('/<<\'DKIMREMOVEHELPER\'\n(.*?)\nDKIMREMOVEHELPER/s', $main_body, $hm) === 1 ? $hm[1] : '';
check($helper !== '' && preg_match('/^[^#\n]*\b(?:systemctl|service)\b/m', $helper) === 0,
	'joinery-dkim-remove starts, restarts and reloads nothing', $main_path);
check(preg_match('/^UNITS="postfix"$/m', $main_body) === 1,
	'joinery-mail-listener switches Postfix and nothing else: rspamd stays up for outgoing signing');

section('helper runner');

if (!is_file(mailbox_listener_helper_path())) {
	$run = mailbox_listener_run('off');
	check($run['ok'] === false && strpos($run['message'], 'Run mail setup again') !== false
			&& strpos($run['message'], 'sudo') === false,
		'missing helper refuses and names the button', $run['message']);
} else {
	harness_skip('missing helper refuses and names the button', 'helper installed on this box');
}

section('an answer that comes after the page stopped waiting');

$id = '1700000000-0a1b2c3d';
$came = function (string $verb, string $state, ?int $code, string $text) use ($id) {
	return mailbox_listener_outcome($verb, $id, array('state' => $state, 'exit_code' => $code), $text);
};
check($came('off', 'queued', null, '') === null && $came('off', 'running', null, 'LISTENER_OFF') === null, 'one still waiting changes nothing');
check($came('off', 'done', 0, "stopped\nLISTENER_OFF") === array('listener' => 'decommissioned', 'kept' => '')
	&& $came('on', 'done', 0, 'LISTENER_ON') === array('listener' => 'active', 'kept' => ''), 'one that worked is recorded, and nothing waits');
check($came('off', 'failed', 5, 'port 25 is still let in by rule 3') === array('listener' => null, 'kept' => 'failed-off:' . $id)
	&& $came('off', 'done', 0, 'no marker')['kept'] === 'failed-off:' . $id, 'one that failed is kept as failed, and local mail as it was');
check($came('on', 'unknown', null, '') === array('listener' => null, 'kept' => ''), 'one this server has no record of leaves nothing');

$box = function (string $kept): string {
	harness_set_setting_mem('mailbox_listener_request', $kept);
	ob_start();
	mailbox_listener_box_render(null, array('setting' => 'active', 'guardrail_failures' => array('x'), 'listening' => true, 'helper_installed' => true));
	return (string)ob_get_clean();
};
check(strpos($box('failed-off:' . $id), 'Uninstalling local mail did not finish on the server. It left no account of why.') !== false,
	'the Relay section says that it did not finish', $box('failed-off:' . $id));
check(strpos($box('off:' . $id), 'has been asked for and is not done yet') !== false, 'and a waiting one that it waits');

harness_finish();
