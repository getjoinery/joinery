<?php
/** @joinery-test
 * name: incident_reconciler
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/tests/**.php, public_html/plugins/**tests/*.php]
 */
/**
 * The reconciler and the first plane source (incident_triage.md WP2).
 *
 * What is worth testing, on a throwaway node, with the signals caught so no
 * real superadmin is told anything:
 *   - plane:site_down opens one critical incident when uptime monitoring has
 *     stored 'down', with what the check saw as evidence, and tells the
 *     superadmins once: never per tick;
 *   - a changed detail refreshes the incident with no event and no signal;
 *   - the site answering again clears it, with an event, and as nobody had
 *     looked it is resolved on the same pass, saying so;
 *   - down again within the hour reopens the same incident as new and tells
 *     them again; an ignored one reopens still ignored and silent;
 *   - resolved while still happening and still happening a day later goes
 *     back to new, says so on its timeline and tells them; younger, ignored
 *     or cleared ones are left alone;
 *   - after the hour it is a new incident with the next id;
 *   - monitoring switched off clears it, saying so;
 *   - a node in an install state is not watched: nothing opens on it, and an
 *     active incident on it is cleared, saying so;
 *   - a warning source sends incident.opened, a critical one
 *     incident.opened_critical;
 *   - an open warning that becomes critical tells them once more: not again
 *     while it stays, nor when it falls back and rises the same day; again a
 *     day later; an ignored one tells nobody, and one that opened critical
 *     has been told already;
 *   - a source that throws leaves its incident as it was;
 *   - a second pass while one holds the lock does nothing;
 *   - a node removed from the dashboard has every active incident cleared,
 *     an agent's case too, saying so; a live node's are left alone;
 *   - a node that goes takes its incidents and their timelines with it, by
 *     its model or (at the next pass) by raw SQL, and its deletion waits for
 *     a running pass;
 *   - a full pass leaves a test's fixture nodes alone, and a harness process
 *     rings no bell unless its suite stands in; every node a test names
 *     carries the fixture prefix.
 *   - a node whose agent moved away keeps its site-down incident (measured
 *     from outside) and has what its agent reported cleared, saying why;
 *   - a node whose alerts are off opens its incidents and tells nobody: a box
 *     in our test cloud account by default, any node turned off; a test box
 *     turned on is told about.
 *
 * Run: php plugins/server_manager/tests/incident_reconciler_test.php
 *
 * @version 1.13 - a verdict's parts: a new one is told whatever was decided before (IncidentReconciler::grew)
 * @version 1.12 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives; the
 *                naming check takes the helper as well as the prefix
 * @version 1.11 - an unasked goodbye is a warning on a server its owner added
 * @version 1.10 - plane:agent_left_unasked: marked at a goodbye that is not a move asked from here finishing, cleared by
 *                 a person or a new join, and kept on a disabled node
 * @version 1.9 - a node whose agent moved away is asked only the sources that need no agent
 * @version 1.8 - a source that is an IncidentSourceEveryOccurrenceNew opens anew, even within the hour after Ignored
 * @version 1.7 - a node whose alerts are off tells nobody (ManagedNode::sends_alerts()); this suite's node has them on
 * @version 1.6 - the incident signal is addressed by its declared audience, not a recipient list
 * @version 1.5 - a full pass leaves fixture nodes alone, removed nodes kept in it; fixture node names carry the
 *                prefix, and outside a test process no node takes it
 * @version 1.5 - an open warning that becomes critical (IncidentReconciler::worsened)
 * @version 1.4 - a cleared incident nobody had settled is resolved (settle_cleared)
 * @version 1.3 - an unproven fix goes back to new after a day (return_unproven); Looking is gone
 * @version 1.2 - a removed node's incidents, of any source, are cleared
 * @version 1.1 - a node's deletion and its incidents (site_copy.md B41)
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$node = new ManagedNode(NULL);
$node->set('mgn_name', harness_fixture_name('reconciler'));
$node->set('mgn_slug', 'harnesstest-rec-' . bin2hex(random_bytes(3)));
$node->set('mgn_host', '192.0.2.43');
$node->set('mgn_ssh_user', 'root');
$node->set('mgn_site_url', 'https://reconciler.example');
$node->set('mgn_alerts', 'on');
$node->set('mgn_enabled', true);
$node->set('mgn_uptime_enabled', true);
$node->set('mgn_uptime_last_status', 'up');
$node->save();
$node->load();
harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $node->key);
$node_id = (int)$node->key;

// Hold the reconciler's lock for the whole test: the live task on this box
// (another connection) then skips its passes, so it never sees this node down
// and tells real superadmins. An advisory lock is re-entrant on one
// connection, so this test's own passes still run.
$main = DbConnector::get_instance()->get_db_link();
$main->query('SELECT pg_advisory_lock(' . IncidentReconciler::LOCK_KEY . ')');

$booted_dispatch = IncidentReconciler::$dispatch;
$signals = array();
IncidentReconciler::$dispatch = function ($signal, $payload) use (&$signals) { $signals[] = array($signal, $payload); };

$site_down = new IncidentSourceSiteDown();
$sources = array($site_down->name() => $site_down);
$pass = function (?array $srcs = null) use (&$sources, $node_id) {
	return IncidentReconciler::run($srcs ?? $sources, array($node_id));
};
$set = function (array $cols) use ($node) {
	foreach ($cols as $k => $v) { $node->set($k, $v); }
	$node->save();
	$node->load();
};
$incidents = function (string $source = 'plane:site_down') use ($node_id): array {
	$out = array();
	foreach (new MultiIncidentRecord(array('node_id' => $node_id, 'source' => $source), array('inc_incident_record_id' => 'ASC')) as $r) {
		harness_register_row('inc_incident_records', 'inc_incident_record_id', $r->key);
		$out[] = $r;
	}
	return $out;
};
$kinds = function (int $id): array {
	return array_map(function ($e) { return (string)$e->get('ine_kind'); }, IncidentEvent::for_incident($id));
};

// ---------------------------------------------------------------------------
section('A site that is up opens nothing');

$c = $pass();
check($c['opened'] === 0 && count($incidents()) === 0 && count($signals) === 0, 'Up: no incident, no signal', json_encode($c));

// ---------------------------------------------------------------------------
section('Down opens one critical incident and tells the superadmins once');

$set(array('mgn_uptime_last_status' => 'down', 'mgn_uptime_down_since' => gmdate('Y-m-d H:i:s', time() - 120),
	'mgn_uptime_down_reason' => 'HTTP 502 from https://reconciler.example'));
$c = $pass();
$rows = $incidents();
check($c['opened'] === 1 && count($rows) === 1, 'One incident opened', json_encode($c));
$inc = $rows[0] ?? null;
if ($inc !== null) {
	$detail = $inc->get('inc_detail');
	if (is_string($detail)) { $detail = json_decode($detail, true); }
	check($inc->is_open() && $inc->is_critical() && $inc->title() === 'The site does not answer'
		&& $inc->triage() === IncidentRecord::TRIAGE_NEW && (int)$inc->get('inc_node_case_id') === 1,
		'Active, critical, plainly titled, new, the first of its source on the node');
	check(($detail['What the check saw'] ?? '') === 'HTTP 502 from https://reconciler.example' && ($detail['Site'] ?? '') === 'https://reconciler.example',
		'Its evidence is what the check saw and the site', json_encode($detail));
	check($kinds((int)$inc->key) === array('opened'), 'One opened event');
	check(count($signals) === 1 && $signals[0][0] === IncidentReconciler::SIGNAL_CRITICAL
		&& (int)$signals[0][1]['incident_id'] === (int)$inc->key
		&& (SignalBus::signals()[IncidentReconciler::SIGNAL_CRITICAL]['notify']['audience'] ?? '') === 'superadmins'
		&& $signals[0][1]['link'] === '/admin/server_manager/incident?id=' . (int)$inc->key,
		'One incident.opened_critical, to the superadmins, linking the incident', json_encode($signals));
	check(strpos((string)($signals[0][1]['detail'] ?? ''), 'What the check saw: HTTP 502 from https://reconciler.example') !== false
		&& strpos((string)(SignalBus::signals()[IncidentReconciler::SIGNAL_CRITICAL]['notify']['body_template'] ?? ''), '{detail}') !== false,
		'The notification carries the evidence', json_encode($signals[0][1]['detail'] ?? null));
}
$signals = array();
$c = $pass();
check($c['opened'] === 0 && $c['refreshed'] === 0 && count($incidents()) === 1 && count($signals) === 0,
	'Still down on the next tick: nothing new, no signal', json_encode($c));

// ---------------------------------------------------------------------------
section('A changed detail refreshes; answering again clears');

$set(array('mgn_uptime_down_reason' => 'connection refused'));
$c = $pass();
if ($inc !== null) {
	$inc->load();
	$detail = $inc->get('inc_detail');
	if (is_string($detail)) { $detail = json_decode($detail, true); }
	check($c['refreshed'] === 1 && ($detail['What the check saw'] ?? '') === 'connection refused'
		&& $kinds((int)$inc->key) === array('opened') && count($signals) === 0,
		'The evidence follows the check, with no event and no signal', json_encode($c));
}
$set(array('mgn_uptime_last_status' => 'up', 'mgn_uptime_down_since' => null, 'mgn_uptime_down_reason' => null));
$c = $pass();
if ($inc !== null) {
	$inc->load();
	$ev = IncidentEvent::for_incident((int)$inc->key);
	check($c['cleared'] === 1 && !$inc->is_open() && $kinds((int)$inc->key) === array('opened', 'cleared', 'triage')
		&& (string)$ev[1]->get('ine_text') === 'The site answers again.',
		'Cleared with an event', json_encode($c));
	check($c['settled'] === 1 && $inc->triage() === IncidentRecord::TRIAGE_RESOLVED && !$inc->needs_you()
		&& (int)$inc->get('inc_triage_usr_user_id') === 0 && (string)end($ev)->get('ine_text') === IncidentReconciler::SETTLED_TEXT,
		'Cleared before anyone looked, it is resolved on the same pass, by nobody, saying so', json_encode($c));
}

// ---------------------------------------------------------------------------
section('Back within the hour reopens the same incident');

if ($inc !== null) {
	IncidentTriage::set($inc, IncidentRecord::TRIAGE_RESOLVED, (int)make_user('rec_' . bin2hex(random_bytes(3)), 10)->key);
}
$set(array('mgn_uptime_last_status' => 'down', 'mgn_uptime_down_since' => gmdate('Y-m-d H:i:s')));
$c = $pass();
$rows = $incidents();
if ($inc !== null) {
	$inc->load();
	check($c['reopened'] === 1 && count($rows) === 1 && $inc->is_open() && $inc->triage() === IncidentRecord::TRIAGE_NEW
		&& end($rows)->key == $inc->key && array_slice($kinds((int)$inc->key), -1) === array('reopened'),
		'Reopened, the same incident, new again', json_encode($c));
	check(count($signals) === 1 && $signals[0][0] === IncidentReconciler::SIGNAL_CRITICAL, 'They are told once more');
}
$signals = array();
if ($inc !== null) {
	IncidentTriage::set($inc, IncidentRecord::TRIAGE_IGNORED, (int)make_user('rec2_' . bin2hex(random_bytes(3)), 10)->key);
	$set(array('mgn_uptime_last_status' => 'up'));
	$pass();
	$set(array('mgn_uptime_last_status' => 'down'));
	$c = $pass();
	$inc->load();
	check($c['reopened'] === 1 && $inc->is_open() && $inc->triage() === IncidentRecord::TRIAGE_IGNORED && count($signals) === 0,
		'An ignored incident reopens still ignored, and nobody is told', json_encode($c));
}

// ---------------------------------------------------------------------------
section('A fix that is still happening a day later is news again');

if ($inc !== null) {
	$resolver = (int)make_user('rec3_' . bin2hex(random_bytes(3)), 10)->key;
	$resolved_ago = function (int $seconds) use ($inc) {
		$inc->load();
		$inc->set('inc_triage_time', gmdate('Y-m-d H:i:s', time() - $seconds));
		$inc->save();
	};
	IncidentTriage::set($inc, IncidentRecord::TRIAGE_RESOLVED, $resolver);
	$resolved_ago(IncidentReconciler::PROOF_WINDOW - 3600);
	$c = $pass();
	$inc->load();
	check($c['unproven'] === 0 && $inc->awaiting_proof() && count($signals) === 0,
		'Resolved 23 hours ago and still happening: still waiting', json_encode($c));

	$resolved_ago(IncidentReconciler::PROOF_WINDOW + 60);
	$c = $pass();
	$inc->load();
	$ev = IncidentEvent::for_incident((int)$inc->key);
	$last = end($ev);
	check($c['unproven'] === 1 && $inc->is_open() && $inc->triage() === IncidentRecord::TRIAGE_NEW && $inc->needs_you()
		&& (int)$inc->get('inc_triage_usr_user_id') === 0,
		'A day later it is new again, set by nobody', json_encode($c));
	check((string)$last->get('ine_kind') === 'triage' && (string)$last->get('ine_text') === IncidentReconciler::UNPROVEN_TEXT
		&& !empty($last->data()['unproven']) && ($last->data()['from'] ?? '') === 'resolved',
		'Its timeline says it was still happening a day after it was resolved', json_encode($last->data()));
	check(strpos(IncidentViews::timeline(array($last)), 'Back to New.') !== false, 'and the timeline shows it as Back to New');
	check(count($signals) === 1 && $signals[0][0] === IncidentReconciler::SIGNAL_CRITICAL
		&& strpos((string)$signals[0][1]['summary'], IncidentReconciler::UNPROVEN_TEXT) === 0,
		'They are told once, saying why', json_encode($signals[0][1]['summary'] ?? null));
	$c = $pass();
	check($c['unproven'] === 0 && count($signals) === 1, 'The next pass sends nothing more');

	IncidentTriage::set($inc, IncidentRecord::TRIAGE_IGNORED, $resolver);
	$resolved_ago(IncidentReconciler::PROOF_WINDOW + 60);
	$c = $pass();
	$inc->load();
	check($c['unproven'] === 0 && $inc->triage() === IncidentRecord::TRIAGE_IGNORED, 'Ignored stays ignored, however long it happens');

	IncidentTriage::set($inc, IncidentRecord::TRIAGE_RESOLVED, $resolver);
	$resolved_ago(IncidentReconciler::PROOF_WINDOW + 60);
	$set(array('mgn_uptime_last_status' => 'up'));
	$c = $pass();
	$inc->load();
	check($c['cleared'] === 1 && $c['unproven'] === 0 && !$inc->is_open() && $inc->triage() === IncidentRecord::TRIAGE_RESOLVED,
		'A fix whose condition cleared on the same pass is proven, never sent back', json_encode($c));
	$set(array('mgn_uptime_last_status' => 'down'));
}
$signals = array();

// ---------------------------------------------------------------------------
section('After the hour it is a new incident');

$set(array('mgn_uptime_last_status' => 'up'));
$pass();
if ($inc !== null) {
	$inc->load();
	$inc->set('inc_closed_time', gmdate('Y-m-d H:i:s', time() - IncidentReconciler::REOPEN_WINDOW - 60));
	$inc->save();
}
$set(array('mgn_uptime_last_status' => 'down'));
$c = $pass();
$rows = $incidents();
check($c['opened'] === 1 && count($rows) === 2 && (int)$rows[1]->get('inc_node_case_id') === 2 && $rows[1]->triage() === IncidentRecord::TRIAGE_NEW
	&& count($signals) === 1, 'A new incident with the next id, and a signal', json_encode($c));
$second = $rows[1] ?? null;

// ---------------------------------------------------------------------------
section('Monitoring off, and a node no longer watched');

// What the newest cleared event said (a settle line may follow it).
$cleared_text = function (array $ev): string {
	foreach (array_reverse($ev) as $e) {
		if ((string)$e->get('ine_kind') === 'cleared') { return (string)$e->get('ine_text'); }
	}
	return '';
};

$set(array('mgn_uptime_enabled' => false));
$c = $pass();
if ($second !== null) {
	$second->load();
	$ev = IncidentEvent::for_incident((int)$second->key);
	check($c['cleared'] === 1 && !$second->is_open() && strpos($cleared_text($ev), 'turned off') !== false,
		'Monitoring switched off clears it, saying so', $cleared_text($ev));
}
$set(array('mgn_uptime_enabled' => true));
$pass();
$open_now = array_values(array_filter($incidents(), function ($r) { return $r->is_open(); }));
check(count($open_now) === 1, 'Setup: an active incident again', (string)count($open_now));
$set(array('mgn_install_state' => 'copy'));
$c = $pass();
$open_now = array_values(array_filter($incidents(), function ($r) { return $r->is_open(); }));
$all = $incidents();
$ev = isset($rows) && count($all) ? IncidentEvent::for_incident((int)end($all)->key) : array();
check($c['cleared'] === 1 && count($open_now) === 0 && strpos($cleared_text($ev), 'no longer watched') !== false,
	'A node in an install state: its active incident is cleared, saying so', json_encode($c));
$before = count($incidents());
$c = $pass();
check(count($incidents()) === $before && $c['opened'] + $c['reopened'] === 0, 'Nothing opens on it while it is in that state');
$set(array('mgn_install_state' => null, 'mgn_uptime_last_status' => 'up'));
$pass();

// ---------------------------------------------------------------------------
section('A warning source, and a source that throws');

class ReconcilerTestWarning implements IncidentSource {
	public static $holds = true;
	public static $throws = false;
	public function name(): string { return 'plane:harness_warning'; }
	public function evaluate(ManagedNode $node): ?array {
		if (self::$throws) { throw new RuntimeException('cannot decide'); }
		return self::$holds ? array('title' => 'A harness warning', 'severity' => 'warning', 'detail' => array('x' => 1)) : null;
	}
	public function cleared_text(ManagedNode $node): string { return 'gone'; }
}
$warn = new ReconcilerTestWarning();
$signals = array();
$pass(array($warn->name() => $warn));
$w = $incidents('plane:harness_warning');
check(count($w) === 1 && !$w[0]->is_critical() && count($signals) === 1 && $signals[0][0] === IncidentReconciler::SIGNAL_WARNING,
	'A warning opens with incident.opened', json_encode($signals));
ReconcilerTestWarning::$throws = true;
$c = $pass(array($warn->name() => $warn));
$w = $incidents('plane:harness_warning');
check($c['cleared'] === 0 && count($w) === 1 && $w[0]->is_open(), 'A source that throws leaves its incident as it was', json_encode($c));
ReconcilerTestWarning::$throws = false;
ReconcilerTestWarning::$holds = false;
$pass(array($warn->name() => $warn));

// ---------------------------------------------------------------------------
section('An open warning that becomes critical is told once per rise');

class ReconcilerTestRising implements IncidentSource {
	public static $severity = 'warning';
	public function name(): string { return 'plane:harness_rising'; }
	public function evaluate(ManagedNode $node): ?array {
		return self::$severity === '' ? null
			: array('title' => 'A harness condition', 'severity' => self::$severity, 'detail' => array('Level' => self::$severity));
	}
	public function cleared_text(ManagedNode $node): string { return 'gone'; }
}
$rising = new ReconcilerTestRising();
$rise = function (string $severity) use ($pass, $rising, &$signals): array {
	ReconcilerTestRising::$severity = $severity;
	$signals = array();
	$pass(array($rising->name() => $rising));
	return array_map(function ($s) { return $s[0]; }, $signals);
};
$rise('warning');
$r = $incidents('plane:harness_rising')[0] ?? null;
check($rise('warning') === array(), 'Setup: a warning that stays a warning says nothing more');
$got = $rise('critical');
check($got === array(IncidentReconciler::SIGNAL_CRITICAL) && strpos((string)$signals[0][1]['summary'], 'It became critical on ') === 0
	&& $signals[0][1]['severity'] === 'critical', 'It becomes critical: one incident.opened_critical, saying so', json_encode($signals));
if ($r !== null) {
	$id = (int)$r->key;
	$ev = IncidentEvent::for_incident($id);
	check($kinds($id) === array('opened', 'worsened') && strpos(IncidentViews::timeline(array(end($ev))), 'Became critical.') !== false,
		'and its timeline says it became critical', json_encode($kinds($id)));
	check($rise('critical') === array(), 'Still critical on the next pass: nothing more');
	$told = array_merge($rise('warning'), $rise('critical'), $rise('warning'), $rise('critical'));
	check($told === array() && $kinds($id) === array('opened', 'worsened'), 'Back and forth the same day: nothing more', json_encode($told));
	$rise('warning');
	foreach (IncidentEvent::for_incident($id) as $e) {
		$e->set('ine_time', gmdate('Y-m-d H:i:s', time() - IncidentReconciler::WORSENED_WINDOW - 60));
		$e->save();
	}
	check($rise('critical') === array(IncidentReconciler::SIGNAL_CRITICAL), 'A rise a day after the last one is told');

	$r->load();
	IncidentTriage::set($r, IncidentRecord::TRIAGE_IGNORED, (int)make_user('rec4_' . bin2hex(random_bytes(3)), 10)->key);
	$rise('warning');
	foreach (IncidentEvent::for_incident($id) as $e) {
		$e->set('ine_time', gmdate('Y-m-d H:i:s', time() - IncidentReconciler::WORSENED_WINDOW - 60));
		$e->save();
	}
	check($rise('critical') === array(), 'An ignored incident that becomes critical tells nobody');

	// Cleared, past the hour, then a new one that opens critical at once.
	$rise('');
	$r->load();
	$r->set('inc_closed_time', gmdate('Y-m-d H:i:s', time() - IncidentReconciler::REOPEN_WINDOW - 60));
	$r->save();
	check($rise('critical') === array(IncidentReconciler::SIGNAL_CRITICAL), 'Setup: a new incident opens critical, told');
	check(array_merge($rise('warning'), $rise('critical')) === array(), 'One told as critical when it opened is not told again when it falls and rises');
	$rise('');
	$incidents('plane:harness_rising');
}
$signals = array();

// ---------------------------------------------------------------------------
section('A node whose agent moved away is asked only what needs no agent');

ReconcilerTestWarning::$holds = true;
$pass(array($warn->name() => $warn));
$set(array('mgn_uptime_enabled' => true, 'mgn_uptime_last_status' => 'down', 'mgn_uptime_down_since' => gmdate('Y-m-d H:i:s')));
$pass();
$open_of = function (string $source) use ($incidents): array {
	return array_values(array_filter($incidents($source), function ($r) { return $r->is_open(); }));
};
check(count($open_of('plane:harness_warning')) === 1 && count($open_of('plane:site_down')) === 1, 'Before it leaves, both hold');
$key_before = (string)$node->get('mgn_agent_public_key');
$set(array('mgn_agent_public_key' => '', 'mgn_agent_left_time' => gmdate('Y-m-d H:i:s'), 'mgn_agent_left_to' => ''));
check($node->agent_moved_away() !== null, 'The node reads as moved away');
$both = array($warn->name() => $warn, $site_down->name() => $site_down);
$c = $pass($both);
$w = $incidents('plane:harness_warning');
$w_last = $w ? IncidentEvent::for_incident((int)$w[count($w) - 1]->key) : array();
$w_text = $w_last ? (string)$w_last[count($w_last) - 1]->get('ine_body') : '';
check(count($open_of('plane:harness_warning')) === 0, 'What its agent reported is no longer watched: that incident is cleared', json_encode($c));
check(strpos(json_encode(array_map(function ($e) { return $e->export_as_array(); }, $w_last)), 'disconnected itself') !== false,
	'and its timeline says the agent disconnected itself', $w_text);
check(count($open_of('plane:site_down')) === 1, 'The check from outside still holds: site down stays open');
$before = count($incidents('plane:harness_warning'));
$pass($both);
check(count($incidents('plane:harness_warning')) === $before && count($open_of('plane:harness_warning')) === 0, 'Nothing of that source opens on it again');

// Its last report, frozen at the goodbye, said the data root was stopped by
// hand. That keeps site down quiet only while the report is fresh.
$stopped_report = json_encode(array('data_root_stopped' => array('at' => gmdate('Y-m-d H:i:s', time() - 30000), 'services' => array())));
$set(array('mgn_last_host_report' => $stopped_report, 'mgn_last_host_report_time' => gmdate('Y-m-d H:i:s', time() - 3600),
	'mgn_uptime_down_since' => gmdate('Y-m-d H:i:s', time() - 7200)));
check($site_down->evaluate($node) === null, 'A report an hour old naming a stop by hand keeps site down quiet, as on any node');
$set(array('mgn_last_host_report_time' => gmdate('Y-m-d H:i:s', time() - JobResultProcessor::STATUS_STALE_AFTER_SECONDS - 60)));
check($site_down->evaluate($node) !== null, 'Once that report is stale the frozen stop no longer hides a site that is down');
$set(array('mgn_last_host_report' => null, 'mgn_last_host_report_time' => null));

// Which sources still apply is a decision made for each. A goodbye is signed
// by the machine's own key, so an alarm only a person may clear (never_do)
// must be among them, and so must this management node's own conditions.
$still = array();
foreach (IncidentSources::all() as $name => $src) {
	if ($src instanceof IncidentSourceWithoutAgent) { $still[] = $name; }
}
sort($still);
$expected = array('plane:buyer_mail_failed', 'plane:certificate', 'plane:cloud_account_key', 'plane:customer_backups',
	'plane:data_root_locked', 'plane:fix_ahead_of_ubuntu', 'plane:fix_list_malformed', 'plane:machine_transfer', 'plane:monitoring_broken', 'plane:never_do',
	'plane:package_fix_ubuntu_newer', 'plane:release_log', 'plane:release_log_blind', 'plane:release_log_entry',
	'plane:release_log_tail_blind', 'plane:site_build_failed', 'plane:site_down', 'plane:site_no_relay_slot', 'plane:test_cloud_cleanup', 'plane:agent_left_unasked');
sort($expected);
check($still === $expected, 'The sources still asked about a node whose agent moved away are the listed ones',
	'extra: ' . implode(', ', array_diff($still, $expected)) . '; missing: ' . implode(', ', array_diff($expected, $still)));

// A goodbye nothing here asked for is an alarm of its own, and only a person clears it.
$unasked = new IncidentSourceAgentLeftUnasked();
check($unasked instanceof IncidentSourceEveryOccurrenceNew, 'Each unasked goodbye is its own incident');
$set(array('mgn_agent_left_time' => gmdate('Y-m-d H:i:s', time() - 3600), 'mgn_agent_left_to' => 'https://other.example', 'mgn_agent_left_unasked' => false));
check($unasked->evaluate($node) === null, 'A goodbye that followed a move asked from here raises nothing');
$set(array('mgn_agent_public_key' => $key_before, 'mgn_agent_left_time' => null, 'mgn_agent_left_to' => null, 'mgn_agent_paired_time' => gmdate('Y-m-d H:i:s')));
AgentChannelEndpoint::recordLeave($node);
$node->load();
$v = $unasked->evaluate($node);
check($node->agent_left_unasked() && $v !== null && $v['severity'] === 'critical' && strpos($v['title'], 'disconnected itself') !== false,
	'A goodbye with no move asked since the agent was paired is marked, and is critical', json_encode($v));
// A server its owner added: its owner's own Disconnect makes the same goodbye, so it is a warning that says so.
$set(array('mgn_owner_usr_user_id' => 1));
$v = $unasked->evaluate($node);
check($v !== null && $v['severity'] === 'warning' && strpos($v['title'], 'its owner may have pressed Disconnect') !== false
	&& strpos($v['detail']['Then'], 'Its owner disconnected it') !== false,
	'On a server its owner added the same goodbye is a warning naming the owner\'s Disconnect', json_encode($v));
$set(array('mgn_owner_usr_user_id' => null));
check($unasked->evaluate($node)['severity'] === 'critical', 'and critical again on any other machine');
$job = new ManagementJob(NULL);
$job->set('mjb_mgn_managed_node_id', (int)$node->key);
$job->set('mjb_job_type', 'move_to_plane');
$job->set('mjb_status', 'completed');
$job->set('mjb_commands', json_encode(array()));
$job->set('mjb_parameters', json_encode(array('management_node' => 'https://other.example')));
$job->save();
$set(array('mgn_agent_public_key' => $key_before, 'mgn_agent_left_time' => null, 'mgn_agent_left_to' => null,
	'mgn_agent_left_unasked' => false, 'mgn_agent_paired_time' => gmdate('Y-m-d H:i:s', time() - 60)));
AgentChannelEndpoint::recordLeave($node);
$node->load();
check(!$node->agent_left_unasked() && $node->agent_moved_away()['to'] === 'https://other.example' && $unasked->evaluate($node) === null,
	'The same goodbye after a move this management node asked for is not marked');
// The move job completes when the join is filed; the agent stays until the other side decides. A later
// plain leave is not that move (reviewer2 D1): the goodbye says where it is going, and must name it.
$again = function ($said) use ($set, $node, $key_before) {
	$set(array('mgn_agent_public_key' => $key_before, 'mgn_agent_left_time' => null, 'mgn_agent_left_to' => null,
		'mgn_agent_left_unasked' => false, 'mgn_agent_paired_time' => gmdate('Y-m-d H:i:s', time() - 60)));
	AgentChannelEndpoint::recordLeave($node, $said);
	$node->load();
	return array($node->agent_left_unasked(), $node->agent_moved_away()['to']);
};
check($again('') === array(true, ''), 'A plain leave after a move that was asked and never finished is marked, and names nowhere');
check($again('https://elsewhere.example') === array(true, ''), 'So is a goodbye naming another management node than the one asked for');
check($again('https://OTHER.example/') === array(false, 'https://other.example'), 'A goodbye naming the one asked for is that move, case and a trailing slash aside');
check($again(null) === array(false, 'https://other.example'), 'An agent too old to say is judged by the move job alone');
$job->permanent_delete();
$set(array('mgn_agent_left_unasked' => true, 'mgn_agent_left_to' => null));
check($unasked->evaluate($node) !== null, 'The mark stands however long ago the goodbye was');
$set(array('mgn_agent_left_unasked' => false, 'mgn_agent_public_key' => null));
check($unasked->evaluate($node) === null && $unasked->cleared_text($node) === 'A person answered for the goodbye.', 'A person answering for it clears it, saying so');
$set(array('mgn_agent_left_unasked' => true, 'mgn_agent_public_key' => 'a-key'));
check($unasked->evaluate($node) === null && strpos($unasked->cleared_text($node), 'joined') !== false, 'An agent that joined again clears it too');
// Unticking Enabled (level 8) must not clear what needs a name (reviewer2 D3).
$set(array('mgn_agent_public_key' => null, 'mgn_agent_left_time' => gmdate('Y-m-d H:i:s'), 'mgn_agent_left_unasked' => true));
IncidentReconciler::run(null, array((int)$node->key));
$open_goodbye = IncidentRecord::open_for((int)$node->key, IncidentSourceAgentLeftUnasked::NAME);
$set(array('mgn_enabled' => false));
IncidentReconciler::run(null, array((int)$node->key));
$still_open = IncidentRecord::open_for((int)$node->key, IncidentSourceAgentLeftUnasked::NAME);
check($open_goodbye !== null && $still_open !== null && (int)$still_open->key === (int)$open_goodbye->key,
	'A disabled node keeps its unanswered goodbye an open incident');
$set(array('mgn_agent_left_unasked' => false));
IncidentReconciler::run(null, array((int)$node->key));
check(IncidentRecord::open_for((int)$node->key, IncidentSourceAgentLeftUnasked::NAME) === null, 'and it clears once a person has answered for it');
$set(array('mgn_enabled' => true, 'mgn_agent_left_time' => null));
check(SmActionLevels::level('node_detail', 'agent_left_accept') === 10, 'Answering for a goodbye clears a security incident: superadmin');
$set(array('mgn_agent_left_unasked' => false, 'mgn_agent_public_key' => null));

$set(array('mgn_agent_public_key' => $key_before, 'mgn_agent_left_time' => null, 'mgn_agent_left_to' => null,
	'mgn_uptime_last_status' => 'up', 'mgn_uptime_down_since' => null));
ReconcilerTestWarning::$holds = false;
$pass($both);

// ---------------------------------------------------------------------------
section('A source whose every occurrence is new never reopens');

class ReconcilerTestEveryNew implements IncidentSourceEveryOccurrenceNew {
	public static $holds = true;
	public function name(): string { return 'plane:harness_every_new'; }
	public function evaluate(ManagedNode $node): ?array {
		return self::$holds ? array('title' => 'A harness finding', 'severity' => 'critical', 'detail' => array('x' => 1)) : null;
	}
	public function cleared_text(ManagedNode $node): string { return 'marked safe'; }
}
$every = new ReconcilerTestEveryNew();
$signals = array();
$pass(array($every->name() => $every));
$e = $incidents('plane:harness_every_new');
if ($e) {
	IncidentTriage::set($e[0], IncidentRecord::TRIAGE_IGNORED, (int)make_user('rec3_' . bin2hex(random_bytes(3)), 10)->key);
}
ReconcilerTestEveryNew::$holds = false;
$pass(array($every->name() => $every));
ReconcilerTestEveryNew::$holds = true;
$signals = array();
$c = $pass(array($every->name() => $every));
$e = $incidents('plane:harness_every_new');
check($c['opened'] === 1 && $c['reopened'] === 0 && count($e) === 2 && $e[1]->triage() === IncidentRecord::TRIAGE_NEW
	&& count($signals) === 1 && $signals[0][0] === IncidentReconciler::SIGNAL_CRITICAL,
	'Back within the hour, even after Ignored, it is a new incident and they are told', json_encode($c));
check(new IncidentSourceNeverDo() instanceof IncidentSourceEveryOccurrenceNew, 'The never-do list is such a source');
ReconcilerTestEveryNew::$holds = false;
$pass(array($every->name() => $every));

// ---------------------------------------------------------------------------
section('Something new in an open incident is told, whatever was decided about the old (fork_security_notice.md D9)');

class ReconcilerTestParts implements IncidentSource {
	/** @var array|null the parts the verdict carries; null leaves the key out */
	public static $parts = array('a');
	public static $gone = false;
	public function name(): string { return 'plane:harness_parts'; }
	public function evaluate(ManagedNode $node): ?array {
		if (self::$gone) { return null; }
		$v = array('title' => 'A harness condition of parts', 'severity' => 'warning', 'detail' => array('x' => 1));
		if (self::$parts !== null) { $v['parts'] = self::$parts; }
		return $v;
	}
	public function cleared_text(ManagedNode $node): string { return 'gone'; }
}
$parted = new ReconcilerTestParts();
// One pass with these parts; the summaries of what the superadmins were told.
$with = function (?array $parts) use ($pass, $parted, &$signals): array {
	ReconcilerTestParts::$parts = $parts;
	ReconcilerTestParts::$gone = false;
	$signals = array();
	$pass(array($parted->name() => $parted));
	return array_map(function ($s) { return (string)$s[1]['summary']; }, $signals);
};
$gone = function () use ($pass, $parted, &$signals) {
	ReconcilerTestParts::$gone = true;
	$signals = array();
	$pass(array($parted->name() => $parted));
};
$newest = function () use ($incidents): ?IncidentRecord {
	$all = $incidents('plane:harness_parts');
	return $all ? end($all) : null;
};
// Past the hour in which a cleared incident reopens: the next one is new.
$age_out = function () use ($newest) {
	$r = $newest();
	$r->set('inc_closed_time', gmdate('Y-m-d H:i:s', time() - IncidentReconciler::REOPEN_WINDOW - 60));
	$r->save();
};
$grew_uid = (int)make_user('rec5_' . bin2hex(random_bytes(3)), 10)->key;

check(IncidentReconciler::verdict_parts(array('title' => 'x')) === null && IncidentReconciler::verdict_parts(array('parts' => 'a')) === null
	&& IncidentReconciler::verdict_parts(array('parts' => array())) === array(), 'a verdict without parts carries none; an empty list is a list');
check(IncidentReconciler::verdict_parts(array('parts' => array('a', ' a ', '', array('x'), 7, str_repeat('p', 300)))) === array('a', '7', str_repeat('p', 200)),
	'names are text, none twice, each cut to 200 characters');
$p200 = array();
for ($i = 1; $i <= 200; $i++) { $p200[] = 'p' . $i; }
$swapped = array_merge(array_slice($p200, 1), array('q'));
list($after, $new) = IncidentReconciler::parts_after($p200, $swapped);
check($new === array('q') && $after === $swapped, '200 held, one gone and one new: the new one is news, and every part the verdict names is kept');
list($after2, $new2) = IncidentReconciler::parts_after($after, $swapped);
check($new2 === array() && $after2 === $after, 'so the same verdict again is no news');
list($after3, $new3) = IncidentReconciler::parts_after(array('a', 'b', 'c'), array('a'));
check($new3 === array() && $after3 === array('a', 'b', 'c'), 'a part that went away stays held');

$told = $with(array('a'));
$p = $newest();
if ($p === null) {
	check(false, 'Setup: the parts incident opened');
} else {
	$pid = (int)$p->key;
	check(count($told) === 1 && strpos($told[0], 'It started on ') === 0 && $p->parts() === array('a'), 'an incident opens holding the parts it was told with', json_encode($told));
	check($with(array('a')) === array() && $kinds($pid) === array('opened'), 'the same parts again: nothing');

	IncidentTriage::set($p, IncidentRecord::TRIAGE_IGNORED, $grew_uid);
	$told = $with(array('a', 'b'));
	$p = $newest();
	$ev = IncidentEvent::for_incident($pid);
	check(count($told) === 1 && strpos($told[0], 'Something new appeared on ') === 0 && strpos($told[0], ': b.') !== false,
		'an ignored incident that gains a part tells the superadmins once, naming it', json_encode($told));
	check($p->triage() === IncidentRecord::TRIAGE_NEW && $p->parts() === array('a', 'b') && array_slice($kinds($pid), -2) === array('grew', 'triage'),
		'and it is New again, holding both', json_encode($kinds($pid)));
	$lines = IncidentViews::timeline(array_slice($ev, -2));
	check(strpos($lines, 'Something new.') !== false && strpos($lines, 'New: b.') !== false && strpos($lines, 'Back to New.') !== false
		&& strpos($lines, 'Something new appeared.') !== false && strpos($lines, 'set it to') === false,
		'its timeline says what is new and why it is back, in its own words', strip_tags($lines));
	check($with(array('a', 'b')) === array(), 'the next pass: nothing more');

	IncidentTriage::set($p, IncidentRecord::TRIAGE_SNOOZED, $grew_uid, 24);
	$told = $with(array('a', 'b', 'c'));
	$p = $newest();
	check(count($told) === 1 && $p->triage() === IncidentRecord::TRIAGE_NEW && !$p->get('inc_snooze_until'), 'the same from Snoozed, and the snooze is over');
	IncidentTriage::set($p, IncidentRecord::TRIAGE_RESOLVED, $grew_uid);
	$told = $with(array('a', 'b', 'c', 'd'));
	$p = $newest();
	check(count($told) === 1 && $p->triage() === IncidentRecord::TRIAGE_NEW, 'and from Resolved');
	$told = $with(array('a', 'b', 'c', 'd', 'e'));
	$p = $newest();
	check(count($told) === 1 && $p->triage() === IncidentRecord::TRIAGE_NEW, 'a New incident that gains a part stays New and is told');
	check($with(array('a')) === array() && $with(array('a', 'b')) === array() && $newest()->parts() === array('a', 'b', 'c', 'd', 'e'),
		'a part that leaves and comes back in the same incident is not news twice', json_encode($newest()->parts()));
	$told = $with(array('a', str_repeat('L', 300)));
	check(count($told) === 1 && in_array(str_repeat('L', 200), $newest()->parts(), true), 'a 300-character part is held cut');

	// Followed on a card: the card hears, nobody else, and it stays Tracked.
	Tracking::sources();
	$grew_trk = 'rectest.t' . bin2hex(random_bytes(3));
	$grew_notes = array();
	Tracking::tracker($grew_trk, array(
		'label'    => 'Follow it',
		'start'    => function ($source, $ref) { return '/profile/x/track'; },
		'describe' => function ($ref, $session) { return array('label' => 'Thing ' . $ref, 'url' => '/profile/x?c=' . $ref); },
		'note'     => function ($ref, $text) use (&$grew_notes) { $grew_notes[] = $text; },
	));
	$grew_links_gone = function () {
		foreach (new MultiTrackingLink(array('trl_source' => IncidentTracking::SOURCE)) as $link) {
			if (strpos((string)$link->get('trl_tracker'), 'rectest.') === 0) {
				$link->permanent_delete();
			}
		}
	};
	register_shutdown_function($grew_links_gone);
	$p = $newest();
	Tracking::link(IncidentTracking::SOURCE, (string)$pid, $grew_trk, '71', $grew_uid);
	$grew_notes = array();
	$told = $with(array('a', 'f'));
	$p = $newest();
	check($told === array() && count($grew_notes) === 1 && strpos($grew_notes[0], 'Something new appeared on ') === 0
		&& $p->triage() === IncidentRecord::TRIAGE_TRACKED, 'one followed on a card: the card gets the note, it stays Tracked, nobody else is told',
		json_encode(array($told, $grew_notes, $p->triage())));

	// It comes back within the hour with a new part: told once, as coming back.
	$gone();
	$grew_notes = array();
	$told = $with(array('a', 'g'));
	$p = $newest();
	check($told === array() && count($grew_notes) === 1 && strpos($grew_notes[0], 'It came back on ') === 0 && in_array('g', $p->parts(), true)
		&& array_slice($kinds($pid), -2) === array('reopened', 'grew'), 'a followed incident that comes back with a new part: one note, not two', json_encode($grew_notes));
	Tracking::unlink(IncidentTracking::SOURCE, (string)$pid);
	$grew_links_gone();
	$gone();
	$told = $with(array('a', 'h'));
	$p = $newest();
	check(count($told) === 1 && strpos($told[0], 'It came back on ') === 0 && in_array('h', $p->parts(), true),
		'one that comes back with a new part is told once, not twice', json_encode($told));
	IncidentTriage::set($p, IncidentRecord::TRIAGE_IGNORED, $grew_uid);
	$gone();
	$told = $with(array('a', 'i'));
	$p = $newest();
	check(count($told) === 1 && strpos($told[0], 'Something new appeared on ') === 0 && $p->triage() === IncidentRecord::TRIAGE_NEW,
		'an ignored one that comes back with a new part goes to New and is told once', json_encode($told));
	IncidentTriage::set($p, IncidentRecord::TRIAGE_IGNORED, $grew_uid);
	$gone();
	check($with(array('a', 'i')) === array() && $newest()->triage() === IncidentRecord::TRIAGE_IGNORED, 'and one that comes back with nothing new stays ignored, as before');

	// 200 parts, then one gone and one new, the same verdict on two passes.
	$with($p200);
	$first_pass = $with($swapped);
	$second_pass = $with($swapped);
	check(count($first_pass) === 1 && $second_pass === array() && count($newest()->parts()) === 200 && array_diff($swapped, $newest()->parts()) === array(),
		'200 parts, one gone and one new: one notice, and none on the next pass', count($first_pass) . ', ' . count($second_pass));

	// An incident from before parts were kept takes them without news.
	$p = $newest();
	$p->set('inc_parts', null);
	$p->save();
	check($with(array('x', 'y')) === array() && $newest()->parts() === array('x', 'y'), 'an incident that holds none takes a verdict\'s parts without news');

	// One opened with nothing named tells the first names.
	$gone();
	$age_out();
	$told = $with(array());
	$q = $newest();
	check(count($told) === 1 && (int)$q->key !== $pid && $q->parts() === array(), 'an incident opened with no part named holds an empty list, which is not none',
		var_export($q->get('inc_parts'), true));
	IncidentTriage::set($q, IncidentRecord::TRIAGE_IGNORED, $grew_uid);
	$told = $with(array('n1'));
	check(count($told) === 1 && $newest()->triage() === IncidentRecord::TRIAGE_NEW, 'so the first names after it are news');

	// A source that gives no parts behaves as it always did.
	$gone();
	$age_out();
	$with(null);
	$n = $newest();
	IncidentTriage::set($n, IncidentRecord::TRIAGE_IGNORED, $grew_uid);
	check($n->parts() === null && $with(null) === array() && $newest()->triage() === IncidentRecord::TRIAGE_IGNORED && $kinds((int)$n->key) === array('opened', 'triage'),
		'a source that gives no parts holds none and is refreshed as before', json_encode($kinds((int)$n->key)));
	$gone();
	$incidents('plane:harness_parts');
}
$signals = array();

// ---------------------------------------------------------------------------
section('A node whose alerts are off opens its incidents and tells nobody');

// A box in our test cloud account is made and thrown away by the dozen; left
// automatic it is quiet. Any node can be turned off, and a test box on.
$alerts = function (string $hosted, string $choice) use ($set, $warn, $incidents, &$signals, $pass): array {
	$set(array('mgn_cloud_account' => $hosted, 'mgn_alerts' => $choice));
	ReconcilerTestWarning::$holds = true;
	$signals = array();
	$pass(array($warn->name() => $warn));
	$open = count(array_filter($incidents('plane:harness_warning'), function ($r) { return $r->is_open(); }));
	$told = count($signals);
	ReconcilerTestWarning::$holds = false;
	$pass(array($warn->name() => $warn));
	// Past the reopen window, so the next case opens afresh rather than reopening.
	foreach ($incidents('plane:harness_warning') as $r) {
		$r->set('inc_closed_time', gmdate('Y-m-d H:i:s', time() - IncidentReconciler::REOPEN_WINDOW - 60));
		$r->save();
	}
	return array($open, $told);
};
check($alerts(CloudAccounts::TEST, '') === array(1, 0), 'A test cloud box left automatic: the incident opens, nobody is told');
check($alerts(CloudAccounts::TEST, 'on') === array(1, 1), 'A test cloud box with its alerts on is told about');
check($alerts(CloudAccounts::MAIN, '') === array(1, 1), 'Any other node left automatic is told about');
check($alerts(CloudAccounts::MAIN, 'off') === array(1, 0), 'And any node with its alerts off is not');
$set(array('mgn_cloud_account' => CloudAccounts::MAIN, 'mgn_alerts' => 'on'));

// ---------------------------------------------------------------------------
section('One pass at a time');

$main->query('SELECT pg_advisory_unlock(' . IncidentReconciler::LOCK_KEY . ')');
$settings = Globalvars::get_instance();
$other = new PDO('pgsql:host=localhost port=5432 dbname=' . $settings->get_setting('dbname'),
	$settings->get_setting('dbusername'), $settings->get_setting('dbpassword'));
// Waits for the lock: the site's own scheduled pass may hold it for a moment
// between this test letting go and the other connection asking.
$other->query('SELECT pg_advisory_lock(' . IncidentReconciler::LOCK_KEY . ')');
$held = (int)$main->query('SELECT count(*) FROM pg_locks WHERE locktype = \'advisory\' AND granted'
	. ' AND ((classid::bigint << 32) | objid::bigint) = ' . IncidentReconciler::LOCK_KEY
	. ' AND database = (SELECT oid FROM pg_database WHERE datname = current_database())' // pg_locks lists every database's
	. ' AND pid <> pg_backend_pid()')->fetchColumn() === 1;
check($held, 'Setup: another connection holds the lock');
$c = $pass();
check($c['busy'] === true, 'A pass while another holds the lock does nothing', json_encode($c));
$other->query('SELECT pg_advisory_unlock(' . IncidentReconciler::LOCK_KEY . ')');
$other = null;
$main->query('SELECT pg_advisory_lock(' . IncidentReconciler::LOCK_KEY . ')');
$c = $pass();
check($c['busy'] === false, 'Once released, a pass runs');

// ---------------------------------------------------------------------------
section('A node that goes takes its incidents and their timelines with it (site_copy.md B41)');

$down_node = function (string $tag) use ($site_down) {
	$n = new ManagedNode(NULL);
	$n->set('mgn_name', harness_fixture_name('reconciler ' . $tag));
	$n->set('mgn_slug', 'harnesstest-rec-' . $tag . '-' . bin2hex(random_bytes(3)));
	$n->set('mgn_host', '192.0.2.44');
	$n->set('mgn_ssh_user', 'root');
	$n->set('mgn_site_url', 'https://reconciler-' . $tag . '.example');
	$n->set('mgn_enabled', true);
	$n->set('mgn_uptime_enabled', true);
	$n->set('mgn_uptime_last_status', 'down');
	$n->save();
	$n->load();
	harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $n->key);
	IncidentReconciler::run(array($site_down->name() => $site_down), array((int)$n->key));
	$inc = IncidentRecord::open_for((int)$n->key, $site_down->name());
	if ($inc) {
		harness_register_row('inc_incident_records', 'inc_incident_record_id', $inc->key);
	}
	return array($n, $inc);
};
$left = function (int $inc_id) use ($main): array {
	$i = $main->prepare('SELECT count(*) FROM inc_incident_records WHERE inc_incident_record_id = ?');
	$i->execute(array($inc_id));
	$e = $main->prepare('SELECT count(*) FROM ine_incident_events WHERE ine_inc_incident_record_id = ?');
	$e->execute(array($inc_id));
	return array((int)$i->fetchColumn(), (int)$e->fetchColumn());
};

// An agent's case on a node removed from the dashboard: the agent is refused
// from then on, so only the plane can close it.
$agent_case = function (ManagedNode $n): IncidentRecord {
	$inc = new IncidentRecord(NULL);
	$inc->set('inc_mgn_managed_node_id', (int)$n->key);
	$inc->set('inc_source', 'recipe:harness_case');
	$inc->set('inc_node_case_id', 1);
	$inc->set('inc_title', 'A harness agent case');
	$inc->save();
	$inc->load();
	harness_register_row('inc_incident_records', 'inc_incident_record_id', $inc->key);
	return $inc;
};
list($removed_node, $removed_site) = $down_node('removed');
$removed_case = $agent_case($removed_node);
$live_case = $agent_case($node);
$removed_node->soft_delete();
$n = IncidentReconciler::clear_removed(array((int)$removed_node->key, $node_id));
$removed_case->load();
$live_case->load();
$ev = IncidentEvent::for_incident((int)$removed_case->key);
check($n === ($removed_site ? 2 : 1) && !$removed_case->is_open()
	&& strpos((string)$removed_case->get('inc_close_reason'), 'removed from the dashboard') !== false
	&& (string)end($ev)->get('ine_kind') === 'cleared',
	'A removed node: its agent case and its plane incident are cleared, saying so', 'cleared ' . $n);
check($live_case->is_open(), 'An agent case on a node still listed is left alone');
check(IncidentReconciler::clear_removed(array((int)$removed_node->key)) === 0, 'A second pass finds nothing more to clear');
$live_case->permanent_delete();

list($gone, $gone_inc) = $down_node('model');
check($gone_inc !== null && $left((int)$gone_inc->key) === array(1, 1), 'Setup: a down node has an incident with its opened event');
$gone->permanent_delete();
check($gone_inc !== null && $left((int)$gone_inc->key) === array(0, 0),
	'Deleting the node deletes the incident and its timeline', $gone_inc ? json_encode($left((int)$gone_inc->key)) : '');

list($raw, $raw_inc) = $down_node('raw');
$main->prepare('DELETE FROM mgn_managed_nodes WHERE mgn_managed_node_id = ?')->execute(array((int)$raw->key));
$removed = IncidentReconciler::remove_nodeless();
check($raw_inc !== null && $removed >= 1 && $left((int)$raw_inc->key) === array(0, 0),
	'A node deleted outside its model: the next pass deletes its incident and timeline', 'removed ' . $removed);

// A pass holds the lock while it lists nodes and opens incidents on them; a
// node deleted in between would get an incident with no node.
$main->query('SELECT pg_advisory_unlock(' . IncidentReconciler::LOCK_KEY . ')');
$settings = Globalvars::get_instance();
$other = new PDO('pgsql:host=localhost port=5432 dbname=' . $settings->get_setting('dbname'),
	$settings->get_setting('dbusername'), $settings->get_setting('dbpassword'));
$other->query('SELECT pg_advisory_lock(' . IncidentReconciler::LOCK_KEY . ')');
$waits = new ManagedNode(NULL);
$waits->set('mgn_name', harness_fixture_name('reconciler waits'));
$waits->set('mgn_slug', 'harnesstest-rec-waits-' . bin2hex(random_bytes(3)));
$waits->set('mgn_host', '192.0.2.45');
$waits->set('mgn_ssh_user', 'root');
$waits->save();
$waits->load();
harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $waits->key);
$main->exec("SET lock_timeout = '300ms'");
$refused = false;
try {
	$waits->permanent_delete();
} catch (Throwable $e) {
	$refused = true;
}
$main->exec('RESET lock_timeout');
$still = new ManagedNode((int)$waits->key, TRUE);
check($refused && $still->key, 'Deleting a node waits while a pass holds the lock');
$other->query('SELECT pg_advisory_unlock(' . IncidentReconciler::LOCK_KEY . ')');
$other = null;
$waits->permanent_delete();
$q = $main->prepare('SELECT count(*) FROM mgn_managed_nodes WHERE mgn_managed_node_id = ?');
$q->execute(array((int)$waits->key));
check((int)$q->fetchColumn() === 0, 'and goes through once the pass is done');

section('A full pass leaves a test\'s fixture nodes alone');
check($booted_dispatch !== null, 'A harness process rings no superadmin\'s bell until its suite stands in');
// Disabled, so the scheduled pass opens nothing on it while it exists.
$plain = new ManagedNode(NULL);
$plain->set('mgn_name', 'Reconciler plain ' . bin2hex(random_bytes(3)));
$plain->set('mgn_slug', 'harnesstest-rec-plain-' . bin2hex(random_bytes(3)));
$plain->set('mgn_host', '192.0.2.46');
$plain->set('mgn_ssh_user', 'root');
$plain->set('mgn_enabled', false);
$plain->save();
$plain->load();
harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $plain->key);
$full = IncidentReconciler::full_pass_nodes();
check(!in_array($node_id, $full, true) && in_array((int)$plain->key, $full, true),
	'A node named HarnessTest is outside a full pass; any other is in it');
$plain->soft_delete();
check(in_array((int)$plain->key, IncidentReconciler::full_pass_nodes(), true),
	'A removed node stays in a full pass, so its cleared incidents are still settled');
check(ManagedNode::is_fixture_name('HarnessTest x') && !ManagedNode::is_fixture_name('harnesstest x')
	&& !ManagedNode::is_fixture_name('Site HarnessTest'), 'A fixture name starts with the prefix exactly');

// Outside a test process no node takes the name: nothing would watch it, and
// the harness deletes such rows. A plain PHP process stands for an operator.
$probe_name = harness_fixture_name('operator ' . bin2hex(random_bytes(3)));
$probe = PHP_BINARY . ' -r ' . escapeshellarg('require ' . var_export(PathHelper::getIncludePath('includes/PathHelper.php'), true) . ';'
	. ' $n = new ManagedNode(NULL); $n->set("mgn_name", ' . var_export($probe_name, true) . '); $n->set("mgn_slug", "harnesstest-op-' . bin2hex(random_bytes(3)) . '");'
	. ' $n->set("mgn_host", "192.0.2.47"); $n->set("mgn_ssh_user", "root");'
	. ' try { $n->save(); echo "saved ", $n->key; } catch (Throwable $e) { echo "refused: ", $e->getMessage(); }') . ' 2>&1';
$probe_out = (string)shell_exec($probe);
$probe_rows = $main->prepare('SELECT mgn_managed_node_id FROM mgn_managed_nodes WHERE mgn_name = ?');
$probe_rows->execute(array($probe_name));
foreach ($probe_rows->fetchAll(PDO::FETCH_COLUMN) as $leaked) { harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', (int)$leaked); }
check(strpos($probe_out, "refused: A node's name may not start 'HarnessTest '") !== false,
	'Outside a test process a node is not created with a fixture name', $probe_out);

// Every node a test saves is named with the prefix, or the scheduled pass
// rings every superadmin about it and a killed run's leftover is never reclaimed.
$root = PathHelper::getIncludePath('');
$unnamed = array();
$files = array_merge(glob($root . 'tests/*/*.php'), glob($root . 'tests/*/*/*.php'), glob($root . 'plugins/*/tests/*.php'));
foreach ($files as $file) {
	foreach (file($file) as $i => $line) {
		if (preg_match("/(set\\('mgn_name',|'mgn_name' => )/", $line, $m) && strpos($line, 'HarnessTest ') === false
			&& strpos($line, 'harness_fixture_name(') === false
			&& !($file === __FILE__ && strpos($line, 'Reconciler plain') !== false)) {
			$unnamed[] = substr($file, strlen($root)) . ':' . ($i + 1);
		}
	}
}
check(count($unnamed) === 0, 'Every node a test names starts HarnessTest', implode(', ', $unnamed));

harness_finish();
