<?php
/** @joinery-test
 * name: large_mail_reading
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * What the mail list and an opened conversation cost does not grow with the
 * size of the mails in them (MailboxService::fetchAndDecryptContent(),
 * textsLeftOut()).
 *
 * The pages are asked for in a child process with the web server's memory
 * limit, so a page that loads too much ends the child, not the suite.
 *
 * Run: php plugins/mailbox/tests/large_mail_reading_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(__DIR__ . '/../../../tests/lib/vault_fixtures.php');

if (($argv[1] ?? '') === 'child') {
	$service = new MailboxService(MailboxViewer::forUser((int)$argv[3], 5));
	$before = memory_get_peak_usage();
	$answer = $argv[2] === 'list'
		? $service->listThreads((int)$argv[4])
		: $service->getThread((int)$argv[4], (string)$argv[5], false, (int)($argv[6] ?? 0));
	$rows = $argv[2] === 'list' ? $answer['threads'] : $answer;
	$short = array();
	foreach ($rows as $r) {
		$short[] = array('id' => $r['latest_id'] ?? $r['id'], 'snippet' => $r['snippet'] ?? null, 'left' => $r['text_left_out'] ?? null,
			'to' => strlen($r['to'] ?? ''), 'reply_to' => $r['reply_to'] ?? null, 'plain' => strlen($r['body_plain'] ?? ''), 'says' => mb_substr($r['body_plain'] ?? '', 0, 90), 'html' => strlen($r['body_html'] ?? ''));
	}
	$bytes = strlen((string)json_encode($rows));
	echo "\nCHILD " . json_encode(array('rows' => $short, 'bytes' => $bytes, 'mb' => (int)round((memory_get_peak_usage() - $before) / 1048576)));
	exit(0);
}

require_once(__DIR__ . '/lib/mailbox_test_fixture.php');
mailbox_purge_domains('largemail-%', 'lgm\_%@example.test', true);
harness_defer(function () { mailbox_purge_domains('largemail-%', 'lgm\_%@example.test', true); });

$db = DbConnector::get_instance()->get_db_link();
$suffix = bin2hex(random_bytes(4));
$domain = new InboundEmailDomain(NULL);
$domain->set('ied_domain', 'largemail-' . $suffix . '.example');
$domain->set('ied_is_enabled', true);
$domain->save();
$user_id = (int)mailbox_make_user('lgm_' . $suffix . '@example.test', 5, 'Large');
$alias = function (string $name) use ($domain, $suffix, $user_id): int {
	$a = new InboundEmailAlias(NULL);
	$a->set('iea_ied_inbound_email_domain_id', (int)$domain->key);
	$a->set('iea_alias', $name . $suffix);
	$a->set('iea_delivery_mode', InboundEmailAlias::MODE_STORE);
	$a->set('iea_is_enabled', true);
	$a->prepare();
	$a->save();
	InboundEmailMailboxGrant::sync_for_alias((int)$a->key, array($user_id));
	return (int)$a->key;
};
// Bodies are written by the database itself (repeat()), so a row of megabytes costs the test nothing.
$n = 0;
$put = function (int $alias_id, string $thread, string $plain_sql, string $html_sql, array $more = array()) use ($db, $domain, $suffix, &$n): int {
	$n++;
	$cols = array_merge(array('iem_sender' => 'a@out.example', 'iem_subject' => 'Mail ' . $n), $more);
	$q = $db->prepare("INSERT INTO iem_inbound_email_messages (iem_ied_inbound_email_domain_id, iem_iea_inbound_email_alias_id,
			iem_recipient, iem_message_id_header, iem_thread_key, iem_received_time, iem_body_plain, iem_body_html, " . implode(', ', array_keys($cols)) . ")
		VALUES (?, ?, 'r@in.example', ?, ?, now() - interval '1 day' + (? || ' seconds')::interval, $plain_sql, $html_sql, "
			. implode(', ', array_fill(0, count($cols), '?')) . ") RETURNING iem_inbound_email_message_id");
	$q->execute(array_merge(array((int)$domain->key, $alias_id, '<lgm' . $n . '_' . $suffix . '@x>', $thread, $n), array_values($cols)));
	return (int)$q->fetchColumn();
};
$ask = function (...$args) use ($user_id): array {
	array_splice($args, 1, 0, array($user_id));
	$lines = array();
	exec(PHP_BINARY . ' -d memory_limit=128M ' . escapeshellarg(__FILE__) . ' child ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $lines);
	$line = (string)current(array_filter($lines, function ($l) { return strpos($l, 'CHILD ') === 0; }));
	$got = json_decode(substr($line, 6), true);
	return is_array($got) ? $got : array('rows' => array(), 'bytes' => -1, 'mb' => -1, 'died' => substr(implode(' ', $lines), -300));
};
$say = function (array $got): string { return substr((string)json_encode($got), 0, 400); };

section('The list reads only what a preview needs');
$box = $alias('list');
$model = $put($box, 'lgm-l0' . $suffix, "repeat('Words of a large mail. ', 130000)", "'<p>' || repeat('Words in HTML. ', 200000) || '</p>'");
// 3 MB each, copied from the first row as stored.
$big = "(SELECT iem_body_plain FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = $model)";
$big_html = "(SELECT iem_body_html FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = $model)";
for ($i = 1; $i < 20; $i++) { $put($box, 'lgm-l' . $i . $suffix, $big, $big_html); }
for ($i = 20; $i < 23; $i++) { $put($box, 'lgm-l' . $i . $suffix, "''", $big_html); }
$sealed_plain = $put($box, 'lgm-s1' . $suffix, $big, 'NULL', array('iem_content_sealed' => 'true'));
$sealed_html = $put($box, 'lgm-s2' . $suffix, "''", $big_html, array('iem_content_sealed' => 'true'));
$small = $put($box, 'lgm-s3' . $suffix, "'A short mail.'", "'<p>A short mail.</p>'");
$got = $ask('list', $box);
check(count($got['rows']) === 26, 'a page of 26 conversations, 25 of them large, opens', $say($got));
check($got['mb'] >= 0 && $got['mb'] <= 16, 'and takes at most 16 MB', $got['mb'] . ' MB');
$by = array_column($got['rows'], 'snippet', 'id');
check(strpos((string)($by[$small] ?? ''), 'A short mail') === 0, 'a small mail shows its first words', (string)($by[$small] ?? ''));
check(count(array_filter($by, function ($s) { return strpos((string)$s, 'Words of a large mail.') === 0; })) === 20, 'a large one does too');
check(count(array_filter($by, function ($s) { return strpos((string)$s, 'Words in HTML.') === 0; })) === 3, 'and one that is HTML alone');
check(($by[$sealed_plain] ?? '') === MailboxService::LARGE_PLACEHOLDER && ($by[$sealed_html] ?? '') === MailboxService::LARGE_PLACEHOLDER,
	'a sealed large mail is not opened for one line', json_encode(array($by[$sealed_plain] ?? null, $by[$sealed_html] ?? null)));

section('A conversation carries the bodies that fit, from the newest back');
$box = $alias('thread');
$thread = 'lgm-t' . $suffix;
$huge = $put($box, $thread, "repeat('x', 9000000)", 'NULL');
$old = array();
for ($i = 0; $i < 6; $i++) { $old[] = $put($box, $thread, $big, $big_html); }
$heads = $put($box, $thread, "'Many header lines.'", 'NULL', array('iem_raw_headers' => str_repeat("X-Long: header\r\n", 200000)));
$newest = $put($box, $thread, "'The newest.'", 'NULL');
$got = $ask('thread', $box, $thread);
$by = array_column($got['rows'], null, 'id');
check(count($by) === 9, 'every message of it is there', $say($got));
check(($by[$newest]['says'] ?? '') === 'The newest.' && ($by[$heads]['says'] ?? '') === 'Many header lines.', 'the small ones with their text');
check(isset($by[$old[5]]) && $by[$old[5]]['left'] === null && $by[$old[5]]['plain'] > 2900000 && $by[$old[5]]['html'] > 2900000, 'the newest large one whole');
$first = $by[$old[0]] ?? array();
check(($first['left']['alone'] ?? null) === true && $first['html'] === 0 && strpos($first['says'], 'This message is large (6 MB)') === 0,
	'an older one says that it is large and can be asked for', json_encode($first));
check(($by[$huge]['left']['alone'] ?? null) === false && strpos($by[$huge]['says'], 'This message is too large to show (9 MB)') === 0,
	'one over the limit says that it is too large', json_encode($by[$huge] ?? null));
$one = $ask('thread', $box, $thread, $old[0]);
check(count($one['rows']) === 1 && $one['rows'][0]['left'] === null && $one['rows'][0]['plain'] > 2900000, 'asked for alone it comes whole', $say($one));
$one = $ask('thread', $box, 'lgm-other' . $suffix, $old[0]);
check($one['rows'] === array() && !isset($one['died']), 'but only as a message of its own conversation', $say($one));

section('Long address lists count as text, and a long conversation of small mails says that it is long');
$box = $alias('lists');
$thread = 'lgm-a' . $suffix;
$many = implode(', ', array_map(function ($i) { return 'Person ' . $i . ' <p' . $i . '@out.example>'; }, range(1, 28000)));
$listed = array();
$listed[] = $put($box, $thread, "'small'", 'NULL', array('iem_to' => $many, 'iem_reply_to' => 'desk@out.example'));
$to_first = "(SELECT iem_to FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = " . $listed[0] . ")";
for ($i = 1; $i < 40; $i++) {
	$listed[] = $put($box, $thread, "'small'", 'NULL', array('iem_reply_to' => 'desk@out.example'));
}
$db->exec("UPDATE iem_inbound_email_messages SET iem_to = $to_first WHERE iem_inbound_email_message_id IN (" . implode(',', $listed) . ")");
$got = $ask('thread', $box, $thread);
$by = array_column($got['rows'], null, 'id');
check(count($by) === 40, 'forty small mails, each with a million letters in To, open', $say($got));
check(($by[$listed[39]]['to'] ?? 0) > 900000 && !isset($by[$listed[39]]['left']), 'the newest with its list', json_encode($by[$listed[39]] ?? null));
check(($by[$listed[0]]['to'] ?? 1) === 0 && ($by[$listed[0]]['left']['alone'] ?? null) === true && ($by[$listed[0]]['reply_to'] ?? '') === 'desk@out.example',
	'the oldest without it, and still with the address to answer', json_encode($by[$listed[0]] ?? null));
$one = $ask('thread', $box, $thread, $listed[0]);
check(($one['rows'][0]['to'] ?? 0) > 900000 && $one['rows'][0]['left'] === null, 'asked for alone it has its list', $say($one));
$thread = 'lgm-b' . $suffix;
$first = $put($box, $thread, "repeat('word ', 200000)", 'NULL');
$copy = "(SELECT iem_body_plain FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = $first)";
for ($i = 1; $i < 15; $i++) { $put($box, $thread, $copy, 'NULL'); }
$by = array_column($ask('thread', $box, $thread)['rows'], null, 'id');
check(strpos((string)($by[$first]['says'] ?? ''), 'This conversation is long') === 0, 'a message that is not large is not called large', json_encode($by[$first] ?? null));

section('An end-to-end message keeps its sealed bodies back the same way');
$box = $alias('e2e');
$thread = 'lgm-e' . $suffix;
$edge = array('iem_content_sealed' => 'true', 'iem_sealed_key' => str_replace('%', '', InboundEmailMessage::MAIL_KEY_LIKE) . 'x', 'iem_sealed_owner_user_id' => $user_id);
$old_one = $put($box, $thread, "'v1.edge.' || repeat('A', 7000000)", 'NULL', $edge);
$new_one = $put($box, $thread, "'v1.edge.' || repeat('A', 7000000)", 'NULL', $edge);
$rows = array_column((new MailboxService(MailboxViewer::forUser($user_id, 5)))->getThread($box, $thread), null, 'id');
check(isset($rows[$new_one]['sealed']['iem_body_plain']) && !isset($rows[$new_one]['text_left_out']), 'the newest travels sealed and whole');
check(isset($rows[$old_one]['sealed']) && !isset($rows[$old_one]['sealed']['iem_body_plain']) && !empty($rows[$old_one]['text_left_out']['alone'])
	&& strpos($rows[$old_one]['body_plain'], 'This message is large (7 MB)') === 0, 'the older one says so in the clear', json_encode($rows[$old_one]['text_left_out'] ?? null));

harness_finish();
