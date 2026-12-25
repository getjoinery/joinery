<?php
/** @joinery-test
 * name: observe_word_ask
 * tier: db
 * env: dev-only
 * needs: []
 */

/**
 * Asking a node one observe word from off the node page (ObserveWordAsk), and
 * the API action a working session uses for it (server_manager/ask_node).
 *
 *   - The list holds observe words only: every word is a look (7) on the node
 *     page's own action levels, so an operate word cannot slip in.
 *   - build() refuses a word off the list and a value outside the builder's
 *     closed set, and refuses a node that does not report the word.
 *   - ask() queues one job on the node's list with who asked recorded, and a
 *     node that never answers comes back 'waiting', not failed.
 *   - ask_node is reachable only by a scoped machine key at the look level,
 *     and refuses an unknown slug, a word off the list, and a word the node
 *     does not report, before anything is queued.
 *   - SupportNodeTools narrows the same list and offers only what it holds.
 *   - Only WAIT_SLOTS web requests wait on a node at once; past that ask()
 *     answers 'busy' and queues nothing, and a command-line run is never held.
 *   - site_validations: a second ask within ten minutes queues nothing and
 *     gets the last job; the support desk never offers it; its answer keeps
 *     only words of the right shape.
 *
 * @version 1.6 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.5 - a node with no paired agent is refused, and offers nothing
 * @version 1.4 - site_validations: Re-run keeps the ten minutes too
 * @version 1.3 - site_validations: dropped rows counted; every declared word fits the kept shape (R20)
 * @version 1.2 - site_validations: asked at most once in ten minutes, never by the support desk, its answer held to shape
 * @version 1.1 - the places to wait
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('plugins/server_manager/logic/ask_node_logic.php'));

function owa_node(array $fields = array()) {
	$node = new ManagedNode(NULL);
	$suffix = bin2hex(random_bytes(3));
	$node->set('mgn_name', harness_fixture_name('OWA ' . $suffix));
	$node->set('mgn_slug', 'harnessowa-' . $suffix);
	$node->set('mgn_host', '192.0.2.41');
	$node->set('mgn_web_root', '/var/www/html/owa/public_html');
	$node->set('mgn_agent_public_key', base64_encode(random_bytes(32)));
	$node->set('mgn_agent_version', AgentVocabulary::FLOOR);
	$node->set('mgn_agent_primitives', 'apply_update,check_status,host_report,site_log,schema_probe,restart_unit');
	$node->set('mgn_agent_log_access', 'on');
	foreach ($fields as $k => $v) { $node->set($k, $v); }
	$node->save();
	$node->load();
	harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $node->key);
	return $node;
}

function owa_refused(callable $fn) {
	try { $fn(); } catch (\Throwable $e) { return $e->getMessage(); }
	return '';
}

$node = owa_node();

// ---------------------------------------------------------------------------
section('The list holds observe words only');

$looks = SmActionLevels::PAGES['node_detail'];
$not_looks = array();
foreach (ObserveWordAsk::WORDS as $w) {
	if (($looks[$w] ?? 10) !== 7) { $not_looks[] = $w; }
}
check(!$not_looks, 'every ObserveWordAsk word is a look (7) on the node page', implode(', ', $not_looks));
check(!array_diff(SupportNodeTools::WORDS, ObserveWordAsk::WORDS),
	'the support desk list is a subset of the shared list', implode(', ', array_diff(SupportNodeTools::WORDS, ObserveWordAsk::WORDS)));

// ---------------------------------------------------------------------------
section('build(): the builder\'s closed sets, nothing else');

check(strpos(owa_refused(function () use ($node) { ObserveWordAsk::build($node, 'restart_unit', array('unit' => 'cron')); }),
	'not an observe word') !== false, 'an operate word is refused, though the node reports it');
check(owa_refused(function () use ($node) { ObserveWordAsk::build($node, 'site_log', array('file' => '/etc/shadow')); }) !== '',
	'a site_log file outside the compiled list is refused');
check(owa_refused(function () use ($node) { ObserveWordAsk::build($node, 'disk_usage', array()); }) !== '',
	'a word the node does not report is refused');
$built = ObserveWordAsk::build($node, 'host_report', array());
check(($built['primitive'] ?? null) === 'host_report', 'a reported observe word builds its own primitive', var_export($built, true));

// An ask naming a parameter the word does not take is refused, never dropped
// (specs/agent_disk_diagnosis.md WP7): disk_usage asked about a path answered
// about the site tree and said nothing.
$not_refused = array();
foreach (ObserveWordAsk::WORDS as $w) {
	$said = owa_refused(function () use ($node, $w) { ObserveWordAsk::build($node, $w, array('path' => '/var/lib')); });
	if (strpos($said, "'$w' does not take 'path'") !== 0) { $not_refused[] = $w; }
}
check(!$not_refused, 'every word refuses a parameter it does not take, before anything is built', implode(', ', $not_refused));
check(owa_refused(function () use ($node) { ObserveWordAsk::build($node, 'disk_usage', array('path' => '/var/lib')); })
	=== "'disk_usage' does not take 'path'. It takes no parameters.", 'a word that takes nothing says so');
check(owa_refused(function () use ($node) { ObserveWordAsk::build($node, 'schema_probe', array('table' => 'usr_users', 'tabel' => 'x')); })
	=== "'schema_probe' does not take 'tabel'. It takes: table.", 'a word that takes some names them, so a misspelling is seen');
check(strpos(owa_refused(function () use ($node) { ObserveWordAsk::build($node, 'host_report', array('<b>$(x)</b>' => 1)); }), "'bx/b'") === false
	&& strpos(owa_refused(function () use ($node) { ObserveWordAsk::build($node, 'host_report', array('<b>$(x)</b>' => 1)); }), "does not take 'bxb'") !== false,
	'the refusal says back only the safe characters of what it was handed');
// The list is held to what build() reads: a key read and not listed would be
// refused for ever, and one listed and not read would be dropped unsaid again.
$owa_source = (string)file_get_contents(PathHelper::getIncludePath('plugins/server_manager/includes/ObserveWordAsk.php'));
$build_at = strpos($owa_source, 'public static function build(');
$build_source = substr($owa_source, $build_at, strpos($owa_source, 'public static function ask(') - $build_at);
$drift = array();
foreach (ObserveWordAsk::WORDS as $w) {
	$case_at = strpos($build_source, "case '$w':");
	if ($case_at === false) { $drift[] = "$w has no case"; continue; }
	$case_end = strpos($build_source, 'break;', $case_at);
	preg_match_all('/\$in\[\'([a-z_]+)\'\]|\$whole\(\'([a-z_]+)\'\)/', substr($build_source, $case_at, $case_end - $case_at), $m);
	$read = array_values(array_unique(array_filter(array_merge($m[1], $m[2]))));
	$listed = ObserveWordAsk::KEYS[$w] ?? array();
	sort($read); sort($listed);
	if ($read !== $listed) { $drift[] = "$w reads [" . implode(',', $read) . '] and lists [' . implode(',', $listed) . ']'; }
}
check(!$drift, 'KEYS names exactly the parameters build() reads for each word', implode('; ', $drift));
check(!array_diff(array_keys(ObserveWordAsk::KEYS), ObserveWordAsk::WORDS), 'KEYS names no word that cannot be asked');
// A number refuses text: a date given as since was read as 2026 seconds after 1970, and answered.
$number = function (string $word, array $in) use ($node) { return owa_refused(function () use ($node, $word, $in) { ObserveWordAsk::build($node, $word, $in); }); };
$let_by = array();
foreach (array('2026-12-24 00:00:00', '24h', '1.5', 'x', array(1)) as $text) {
	if ($number('site_log', array('file' => 'error', 'lines' => $text)) !== 'lines is a whole number of lines.') { $let_by[] = json_encode($text); }
}
check(!$let_by, 'text where a number belongs is refused, not read as the digits it starts with', implode(', ', $let_by));
check($number('site_log_count', array('since' => '2026-12-24')) === 'since is a whole number of seconds since 1970 (UTC).', 'a date given as since is told what since is');
check($number('site_log', array('file' => 'error', 'lines' => '50')) === $number('site_log', array('file' => 'error', 'lines' => 50))
	&& strpos($number('site_log', array('file' => 'error', 'lines' => '')), 'whole number') === false, 'digits as text, and an empty one, are taken');
preg_match_all('/\(int\)\(?\$in\[\'([a-z_]+)\'\]/', $build_source, $m);
check($m[1] && !array_diff($m[1], array_keys(ObserveWordAsk::NUMBERS)), 'every parameter build() reads as a number is in NUMBERS',
	implode(', ', array_diff($m[1], array_keys(ObserveWordAsk::NUMBERS))));
check(ObserveWordAsk::unknownParameter('schema_probe', array('table' => 'usr_users')) === null
	&& ObserveWordAsk::unknownParameter('disk_usage', array('path' => '/')) === "'disk_usage' does not take 'path'. It takes no parameters.",
	'unknownParameter() says the same thing without building anything');
// The support desk spends one of a thread's daily reads per ask: an ask that
// never leaves must be refused before the read is taken.
$snt_source = (string)file_get_contents(PathHelper::getIncludePath('plugins/support_desk/includes/SupportNodeTools.php'));
$asks_at = strpos($snt_source, 'ObserveWordAsk::unknownParameter(');
$takes_at = strpos($snt_source, 'SupportThread::takeNodeRead(');
check($asks_at !== false && $takes_at !== false && $asks_at < $takes_at,
	'the support desk refuses an unknown parameter before it spends a read');
check((ObserveWordAsk::ONCE_IN_MINUTES['package_signatures'] ?? 0) === 10,
	'package_signatures is asked at most once in ten minutes: the node itself does not space the asks');

check(ObserveWordAsk::offered($node) === array('host_report', 'check_status', 'site_log', 'schema_probe'),
	'offered() is the list intersected with what the node reported, in list order', implode(',', ObserveWordAsk::offered($node)));
check(SupportNodeTools::offered($node) === array('host_report', 'site_log', 'schema_probe'),
	'the support desk offers its narrower list', implode(',', SupportNodeTools::offered($node)));

// ---------------------------------------------------------------------------
section('ask(): one job, who asked recorded, a silent node is waiting');

$asked = ObserveWordAsk::ask($node, 'schema_probe', array('table' => 'usr_users'), 'harness:owa', null, 0);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $asked['job']->key);
check($asked['status'] === 'waiting', 'a node that has not answered comes back waiting', $asked['status']);
$params = json_decode((string)$asked['job']->get('mjb_parameters'), true) ?: array();
check(($params['requested_by'] ?? '') === 'harness:owa' && ($params['table'] ?? '') === 'usr_users',
	'the job records who asked beside the word\'s own parameters', var_export($params, true));
check((int)$asked['job']->get('mjb_mgn_managed_node_id') === (int)$node->key && $asked['job']->get('mjb_job_type') === 'schema_probe',
	'the job is on the node\'s own list, typed as the word');

// ---------------------------------------------------------------------------
section('ask_node: who may call it, and what it refuses before queueing');

$d = ask_node_logic_descriptor();
check(($d['auth']['requires_scoped_key'] ?? false) === true && ($d['auth']['requires_machine_key'] ?? false) === true
	&& ($d['auth']['min_user_permission'] ?? null) === 7,
	'only a scoped machine key, at the look level', var_export($d['auth'], true));

require_once(PathHelper::getIncludePath('plugins/server_manager/logic/mail_test_send_logic.php'));
$md = mail_test_send_logic_descriptor();
check(($md['auth']['requires_scoped_key'] ?? false) === true && ($md['auth']['min_user_permission'] ?? null) === 8,
	'mail_test_send: only a scoped machine key, at the change level', var_export($md['auth'], true));
check(!in_array('mail_test_send', ObserveWordAsk::WORDS, true), 'ask_node cannot reach the operate word');

function owa_jobs($node) {
	return count(new MultiManagementJob(array('node_id' => (int)$node->key)));
}
$before = owa_jobs($node);
$r = ask_node_logic(array('node' => 'no-such-node-' . bin2hex(random_bytes(3)), 'word' => 'host_report'));
check($r->error !== null && strpos((string)$r->error, 'No node') !== false, 'an unknown slug is refused', (string)$r->error);
$r = ask_node_logic(array('node' => $node->get('mgn_slug'), 'word' => 'restart_unit', 'params' => array('unit' => 'cron')));
check($r->error !== null && strpos((string)$r->error, 'not an observe word') !== false, 'an operate word is refused', (string)$r->error);
$r = ask_node_logic(array('node' => $node->get('mgn_slug'), 'word' => 'disk_usage'));
check($r->error !== null && strpos((string)$r->error, 'does not report') !== false, 'a word the node does not report is refused', (string)$r->error);
$r = ask_node_logic(array('node' => $node->get('mgn_slug'), 'word' => 'host_report', 'params' => 'not json'));
check($r->error !== null && strpos((string)$r->error, 'params') !== false, 'params that are not an object are refused', (string)$r->error);
$r = ask_node_logic(array('node' => $node->get('mgn_slug')));
check($r->error !== null && strpos((string)$r->error, 'or neither') !== false, 'a node with no word is refused, naming the list', (string)$r->error);
check(owa_jobs($node) === $before, 'none of the refusals queued a job');

section('A node whose agent moved to another management node');
// Its row keeps the words its agent last reported; nothing here collects a job.
$moved = owa_node(array('mgn_agent_public_key' => null, 'mgn_enabled' => false,
	'mgn_agent_left_time' => '2026-12-06 14:43:53', 'mgn_agent_left_to' => 'https://plane.example.com'));
check(ObserveWordAsk::offered($moved) === array(), 'it offers no words, though its row still lists them');
$r = ask_node_logic(array('node' => $moved->get('mgn_slug'), 'word' => 'check_status', 'wait' => 1));
check($r->error !== null && strpos((string)$r->error, 'no agent paired') !== false
	&& strpos((string)$r->error, 'moved to plane.example.com on 2026-12-06') !== false, 'an ask says where its agent went', (string)$r->error);
check(owa_jobs($moved) === 0, 'and queues nothing');
$paused = owa_node(array('mgn_enabled' => false));
check(in_array('host_report', ObserveWordAsk::offered($paused), true), 'a switched-off node whose agent is still here is still asked');

section('ask_node with neither node nor word: the list of nodes');

$r = ask_node_logic(array());
$listed = null;
foreach (($r->data['nodes'] ?? array()) as $row) {
	if ($row['node'] === $node->get('mgn_slug')) { $listed = $row; }
}
check($r->error === null && $listed !== null, 'the list names the node by its slug', (string)$r->error);
check(($listed['words'] ?? null) === ObserveWordAsk::offered($node) && ($listed['agent_version'] ?? null) === AgentVocabulary::FLOOR,
	'  with the words it offers and its agent version', var_export($listed, true));
$leak = json_encode($r->data['nodes'] ?? array());
check(strpos($leak, '192.0.2.41') === false && strpos($leak, (string)$node->get('mgn_agent_public_key')) === false
	&& strpos($leak, '/var/www/html/owa') === false,
	'  and never its address, key or paths', '');
check(owa_jobs($node) === $before, '  listing queues no job');

section('Only a few web requests wait on a node at once');
$held = array();
for ($i = 0; $i < ObserveWordAsk::WAIT_SLOTS; $i++) {
	$held[] = ObserveWordAsk::takeWaitSlot(true);
}
check(count(array_filter($held, 'is_resource')) === ObserveWordAsk::WAIT_SLOTS, 'each of the places to wait can be taken');
$extra = ObserveWordAsk::takeWaitSlot(true);
check($extra === null, '  and one more is refused while they are held');
check(ObserveWordAsk::takeWaitSlot(false) === true, '  a command-line run is never held back');
ObserveWordAsk::releaseWaitSlot(array_pop($held));
$again = ObserveWordAsk::takeWaitSlot(true);
check(is_resource($again), '  a released place is free again');
ObserveWordAsk::releaseWaitSlot($again);
foreach ($held as $h) { ObserveWordAsk::releaseWaitSlot($h); }

section('site_validations: at most once in ten minutes, and not for the support desk');
check(!in_array('site_validations', SupportNodeTools::WORDS, true), 'the support desk\'s tool turns never run it');
$sv_node = owa_node(array('mgn_agent_primitives' => 'check_status,host_report,site_validations'));
check(in_array('site_validations', ObserveWordAsk::offered($sv_node), true), 'a node that reports it offers it');
check(strpos(owa_refused(function () use ($node) { ObserveWordAsk::build($node, 'site_validations', array()); }), 'cannot run its settings checks') !== false,
	'a node whose agent lacks it is refused');
check(ObserveWordAsk::build($sv_node, 'site_validations', array()) === array('primitive' => 'site_validations', 'params' => array()),
	'the plane passes nothing to it');
check(strpos(owa_refused(function () use ($sv_node) { ObserveWordAsk::build($sv_node, 'site_validations', array('check' => 'stripe.live.key')); }),
	"does not take 'check'. It takes no parameters.") !== false, 'and an ask that names a check is refused, not answered about every check');
check(ObserveWordAsk::recentJob($sv_node, 'site_validations') === null, 'no job yet');
$first = ObserveWordAsk::ask($sv_node, 'site_validations', array(), 'harness:owa', null, 0);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $first['job']->key);
check($first['status'] === 'waiting' && empty($first['reused']), 'the first ask queues a job', $first['status']);
$count = owa_jobs($sv_node);
$second = ObserveWordAsk::ask($sv_node, 'site_validations', array(), 'harness:owa', null, 0);
check(owa_jobs($sv_node) === $count && !empty($second['reused']) && (int)$second['job']->key === (int)$first['job']->key
	&& $second['status'] === 'waiting', 'a second ask queues nothing: it gets the first job, still running', var_export(array($count, owa_jobs($sv_node), $second['status']), true));
$first['job']->set('mjb_status', 'completed');
$first['job']->save();
$third = ObserveWordAsk::ask($sv_node, 'site_validations', array(), 'harness:owa', null, 0);
check(!empty($third['reused']) && $third['status'] === 'completed' && owa_jobs($sv_node) === $count, 'once it finished, its answer');
$rerun_refused = '';
try { $first['job']->rerun(null); } catch (ManagementJobException $e) { $rerun_refused = $e->getMessage(); }
check(strpos($rerun_refused, 'job #' . $first['job']->key) !== false && owa_jobs($sv_node) === $count,
	'the job page\'s Re-run is refused inside the ten minutes too, naming the last job', $rerun_refused);
$first['job']->set('mjb_create_time', gmdate('Y-m-d H:i:s', time() - 11 * 60));
$first['job']->save();
check(ObserveWordAsk::recentJob($sv_node, 'site_validations') === null, 'after ten minutes a new ask runs again');
check(ObserveWordAsk::recentJob($sv_node, 'host_report') === null, 'other words have no such limit');
$again = $first['job']->rerun(null);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $again->key);
check((int)$again->key !== (int)$first['job']->key && $again->get('mjb_job_type') === 'site_validations', 'after ten minutes Re-run queues a new job');

section('site_validations: the answer keeps words of the right shape only');
$text = "PHP Warning: something\n" . 'VALIDATIONS=' . json_encode(array('version' => 1, 'checks' => array(
	array('id' => 'stripe.test.key', 'status' => 'pass', 'reason' => 'ok', 'detail' => array()),
	array('id' => 'stripe.live.webhook', 'status' => 'fail', 'reason' => 'missing_events', 'detail' => array('charge.dispute.created', 'acct 1 at https://x.example')),
	array('id' => 'hosting.tasks', 'status' => 'fail', 'reason' => 'task_inactive', 'detail' => array('SendQueuedEmails')),
	array('id' => 'acct_1JMuwJ x', 'status' => 'pass', 'reason' => 'ok', 'detail' => array()),
	array('id' => 'email.primary', 'status' => 'broken', 'reason' => 'ok', 'detail' => array()),
	array('id' => 'email.fallback', 'status' => 'warn', 'reason' => 'Key refused: sk_live_x', 'detail' => array()),
	array('id' => 'composer.autoload', 'status' => 'pass', 'reason' => 'ok', 'detail' => array(), 'message' => 'kept?'),
))) . "\n";
$r = SiteValidationsResult::from_output($text);
$pj = ManagementJob::createFromBuild((int)$sv_node->key, 'site_validations', array('primitive' => 'site_validations', 'params' => array()), null, null);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $pj->key);
$pj->set('mjb_status', 'completed');
$pj->set('mjb_output', "=== [Step 1/1] site_validations ===\n" . json_encode(array('api_version' => '1.0', 'data' => array('output' => $text))));
$pj->save();
JobResultProcessor::process($pj);
check(json_decode((string)$pj->get('mjb_result'), true) === $r, 'a finished job keeps the same answer as its result');
check($r['read'] === true && $r['version'] === 1, 'the VALIDATIONS line is read past other output');
check(array_column($r['checks'], 'id') === array('stripe.live.webhook', 'hosting.tasks', 'stripe.test.key', 'composer.autoload'),
	'rows off shape are dropped, failures first', json_encode(array_column($r['checks'], 'id')));
check($r['checks'][0]['detail'] === array('charge.dispute.created') && $r['checks'][1]['detail'] === array('SendQueuedEmails'),
	'a detail word off shape is dropped; a task class name is kept', json_encode($r['checks']));
check(strpos(json_encode($r), 'kept?') === false && strpos(json_encode($r), 'acct_') === false, 'nothing but the four fields is kept');
check($r['dropped'] === 3 && strpos(SiteValidationsResult::summary($r), '3 checks could not be read') !== false,
	'the rows dropped are counted and said', SiteValidationsResult::summary($r));
check(SiteValidationsResult::from_output("ERROR: no line\n")['read'] === false, 'no line: not read');

section('site_validations: every word a release declares fits the shape this node keeps');
// A word off the shape would make its row vanish here; hold every declared
// word to it, so a new reason fails a suite rather than a card.
$sv_words = array('run', 'unknown_check', 'ok', 'error');
$sv_detail = array();
foreach (SiteValidations::classes() as $class) {
	foreach ($class::CHECKS as $id => $spec) {
		$sv_words[] = $id;
		$sv_words = array_merge($sv_words, $spec['reasons']);
		$sv_detail = array_merge($sv_detail, SiteValidations::detail_words($spec));
	}
}
$off = array();
foreach ($sv_words as $w) { if (!preg_match(SiteValidationsResult::ID_SHAPE, $w)) { $off[] = $w; } }
foreach ($sv_detail as $w) { if (!preg_match(SiteValidationsResult::DETAIL_SHAPE, $w)) { $off[] = $w; } }
check(!$off && count($sv_words) > 20, 'every id, reason and detail word fits', implode(', ', $off));
$most_detail = 0;
foreach (SiteValidations::classes() as $class) {
	foreach ($class::CHECKS as $spec) { $most_detail = max($most_detail, count(SiteValidations::detail_words($spec))); }
}
$total = 0;
foreach (SiteValidations::classes() as $class) { $total += count($class::CHECKS); }
check($total <= SiteValidationsResult::MAX_CHECKS && $most_detail <= SiteValidationsResult::MAX_DETAIL,
	'no more checks, or detail words a check, than this node keeps', $total . ' / ' . $most_detail);
$many = array();
for ($i = 0; $i < 100; $i++) { $many[] = array('id' => 'x.' . $i, 'status' => 'pass', 'reason' => 'ok', 'detail' => array()); }
check(count(SiteValidationsResult::sanitise(array('version' => 1, 'checks' => $many))['checks']) === SiteValidationsResult::MAX_CHECKS, 'at most 64 checks');
$card = SiteValidationsResult::card_html(SiteValidationsResult::sanitise(array('checks' => array(
	array('id' => 'x.y', 'status' => 'fail', 'reason' => 'a<b', 'detail' => array())))));
check(strpos($card, 'a<b') === false, 'a reason off shape never reaches the card');
check(SiteValidationsResult::page_for('stripe.live.key') === 'Payment Settings' && SiteValidationsResult::page_for('hosting.fulfil') === 'Provisioning Setup',
	'each row names the page that owns it');

harness_finish();
