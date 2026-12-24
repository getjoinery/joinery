<?php
/** @joinery-test
 * name: mail_apps_scale
 * tier: test-db
 * slow: true
 * env: dev-only
 * needs: []
 * covers: [plugins/mail_apps/includes/MailAppFolders.php]
 * timeout: 1200
 */
/**
 * A 100,000-message folder (specs/mail_apps_plugin.md § How Thunderbird
 * learns what changed, "Cost"): times what a mail program costs the site, and
 * fails if the check every idle connection repeats is too slow to repeat.
 *
 * Seeds the messages with one bulk INSERT (the arrival pipeline would take
 * hours and measures nothing here), then times:
 *   - the first reconcile, which numbers every message;
 *   - a reconcile with nothing changed — what each IDLE poll pays, every 30 s
 *     per idling folder;
 *   - a reconcile after 100 flag changes made through mailbox;
 *   - the full flag listing every SELECT asks for (Thunderbird does not use
 *     CONDSTORE: F1), and its JSON size.
 * Every row it made is deleted at the end.
 *
 * Budgets (fail above): idle reconcile 1.5 s, changed reconcile 3 s, full
 * listing 6 s. Measured numbers are printed either way.
 *
 * Run: php plugins/mail_apps/tests/mail_apps_scale_test.php [count]
 *
 * @version 1.5 - the numbers table starts as new as on a site's first sync, which then ran for hours; a statement
 *                over two minutes is stopped, so a run fails in minutes and removes its rows
 * @version 1.4 - starts from the statistics a deleted mailbox leaves (the messages table believed empty), which
 *                made the listing take minutes when an earlier run had just removed its rows
 * @version 1.3 - a listing over its limit reports what the planner believed about the three tables it joins
 * @version 1.2 - removes its 100,000 rows itself and checks it did, and first finishes what an earlier
 *                run left (a domain held by its messages that the harness could not delete)
 * @version 1.1 - runs on the copied test database: its 100,000 rows never touch the site's own
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();

if (!class_exists('MailAppContext')) {
	harness_skip('the mail_apps plugin is not active here');
	harness_finish();
}
require_once(__DIR__ . '/lib/mail_apps_fixtures.php');
harness_set_setting_mem('mail_apps_enabled', '1');

$count = 100000;
foreach ($argv ?? array() as $arg) {
	if (ctype_digit((string)$arg) && (int)$arg > 0) { $count = (int)$arg; }
}
$db = DbConnector::get_instance()->get_db_link();

// The bulk rows are this test's alone to remove: the harness's own clean-up
// of an earlier run's fixtures cannot delete a domain 100,000 messages still
// point at, and a domain left enabled becomes the default every other mailbox
// test on this database picks. An earlier run that did not finish removing
// them is finished here, before anything is seeded.
$remove_bulk = function (int $domain_id) use ($db) {
	$db->prepare('DELETE FROM iem_inbound_email_messages WHERE iem_ied_inbound_email_domain_id = ?
		OR iem_iea_inbound_email_alias_id IN (SELECT iea_inbound_email_alias_id FROM iea_inbound_email_aliases WHERE iea_ied_inbound_email_domain_id = ?)')
		->execute(array($domain_id, $domain_id));
};
$left = $db->query("SELECT ied_inbound_email_domain_id FROM ied_inbound_email_domains WHERE ied_domain LIKE 'scale-%.example'")->fetchAll(PDO::FETCH_COLUMN);
$cleared = array();
foreach ($left as $old_id) {
	try {
		$remove_bulk((int)$old_id);
		(new InboundEmailDomain((int)$old_id, TRUE))->permanent_delete();
		$cleared[] = (int)$old_id;
	} catch (\Throwable $e) {
		check(false, 'an earlier run\'s domain ' . (int)$old_id . ' and its messages are removed', $e->getMessage());
	}
}
if ($cleared) { echo '  removed what an earlier run left: domain(s) ' . implode(', ', $cleared) . "\n"; }

$user = make_user('MailAppsScale', 0);
$uid = (int)$user->key;
$domain = mafx_domain('scale');
$alias = mafx_alias($domain, 'big', $uid);
$address = strtolower($alias->get_full_address());
$alias_id = (int)$alias->key;
$domain_id = (int)$domain->key;
// Registered LAST, so it runs FIRST at teardown (the harness unwinds in reverse):
// the bulk rows must go before the mailbox and domain fixtures do. Matched by
// domain as well as mailbox, so rows a mailbox delete already unlinked still go.
// The removal is also done, and checked, at the end of the run; this one is
// for a run that stops before it gets there.
harness_defer(function () use ($remove_bulk, $domain_id) {
	$remove_bulk($domain_id);
	SessionControl::get_instance()->clear_api_user();
});

$timed = function (callable $fn) { $t = microtime(true); $r = $fn(); return array($r, microtime(true) - $t); };

// The planner believes a table empty when its rows were deleted and it was
// analyzed before a vacuum gave its pages back. A mailbox imported next is
// planned on that until autovacuum looks again, so the run starts from there.
$db->exec('INSERT INTO iem_inbound_email_messages (iem_ied_inbound_email_domain_id, iem_iea_inbound_email_alias_id, iem_recipient, iem_received_time)
	SELECT ' . $domain_id . ', ' . $alias_id . ", 'x', now() FROM generate_series(1, 200)");
$remove_bulk($domain_id);
$db->exec('ANALYZE iem_inbound_email_messages, mam_mail_app_messages');
// And what a site's first mail program finds: a numbers table with no rows,
// and no column statistics on any of the three, where earlier runs left some.
$db->exec('VACUUM mau_mail_app_uids');
$db->query("SELECT pg_clear_attribute_stats('public', c.relname::text, a.attname::text, false)
	FROM pg_class c JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum > 0 AND NOT a.attisdropped
	WHERE c.relnamespace = 'public'::regnamespace
	  AND c.relname IN ('mau_mail_app_uids', 'iem_inbound_email_messages', 'mam_mail_app_messages')")->fetchAll();
$db->exec("SET statement_timeout = '120s'");

section("Seeding $count messages");
list(, $seed) = $timed(function () use ($db, $alias_id, $domain, $count, $address) {
	$db->prepare("INSERT INTO iem_inbound_email_messages
		(iem_ied_inbound_email_domain_id, iem_iea_inbound_email_alias_id, iem_sender, iem_recipient, iem_subject,
		 iem_body_plain, iem_body_html, iem_raw_message, iem_message_id_header, iem_direction, iem_is_read,
		 iem_is_archived, iem_received_time, iem_size_bytes)
		SELECT ?, ?, 'sender' || g || '@example.org', ?, 'Message ' || g, 'body ' || g, '', '',
		       '<scale-' || g || '-' || ? || '@example.org>', 'inbound', (g % 3 = 0), false,
		       now() - (g || ' minutes')::interval, 1000
		FROM generate_series(1, ?) g")
		->execute(array((int)$domain->key, $alias_id, $address, bin2hex(random_bytes(4)), $count));
});
printf("  seeded in %.1f s\n", $seed);

$ctx = mafx_context($uid, $address);
$inbox = MailAppFolders::byKey($ctx, 'inbox');

section('First reconcile (numbering every message)');
list($state, $first) = $timed(function () use ($ctx, $inbox) { return MailAppFolders::reconcile($ctx, $inbox); });
printf("  %.2f s, %d numbered\n", $first, $state['numbered']);
check($state['exists'] === $count, "All $count are numbered", json_encode($state));

section('Reconcile with nothing changed (each IDLE poll)');
$idle = array();
for ($i = 0; $i < 5; $i++) {
	list($s, $t) = $timed(function () use ($ctx, $inbox) { return MailAppFolders::reconcile($ctx, $inbox); });
	$idle[] = $t;
}
sort($idle);
printf("  median %.3f s (min %.3f, max %.3f)\n", $idle[2], $idle[0], $idle[4]);
check($idle[2] < 1.5, 'An idle check stays under 1.5 s', sprintf('%.3f s', $idle[2]));

section('Reconcile after 100 flag changes');
$ids = array_map('intval', $db->query("SELECT iem_inbound_email_message_id FROM iem_inbound_email_messages
	WHERE iem_iea_inbound_email_alias_id = $alias_id ORDER BY random() LIMIT 100")->fetchAll(PDO::FETCH_COLUMN));
$ctx->service->setStarred($ids, true);
list($s, $changed) = $timed(function () use ($ctx, $inbox) { return MailAppFolders::reconcile($ctx, $inbox); });
printf("  %.3f s\n", $changed);
$since = MailAppFolders::rows($ctx, $inbox, $s['highest_modseq'] - 1)['messages'];
check(count($since) === 100, 'The 100 changes are found', count($since) . ' found');
check($changed < 3.0, 'A check with changes stays under 3 s', sprintf('%.3f s', $changed));

section('The full flag listing (every SELECT)');
// What the planner believes about the three tables the listing joins, read
// before the listing runs: a listing that takes minutes has been planned on a
// wrong row count, and by the time it ends the statistics have been refreshed.
$planner_view = function () use ($db) {
	$out = array();
	foreach ($db->query("SELECT c.relname, c.reltuples, c.relpages, pg_relation_size(c.oid) / 8192 AS pages_now,
			s.n_live_tup, s.n_dead_tup,
			to_char(greatest(s.last_analyze, s.last_autoanalyze), 'HH24:MI:SS') AS analyzed,
			to_char(greatest(s.last_vacuum, s.last_autovacuum), 'HH24:MI:SS') AS vacuumed
		FROM pg_class c JOIN pg_stat_user_tables s ON s.relid = c.oid
		WHERE c.relname IN ('mau_mail_app_uids', 'iem_inbound_email_messages', 'mam_mail_app_messages')
		ORDER BY c.relname")->fetchAll(PDO::FETCH_ASSOC) as $t) {
		$out[] = sprintf('%s rows=%s pages=%s now=%s live=%s dead=%s analyzed=%s vacuumed=%s', substr($t['relname'], 0, 3),
			$t['reltuples'], $t['relpages'], $t['pages_now'], $t['n_live_tup'], $t['n_dead_tup'], $t['analyzed'] ?: '-', $t['vacuumed'] ?: '-');
	}
	$old = $db->query("SELECT count(*) FROM pg_stat_activity WHERE datname = current_database()
		AND pid <> pg_backend_pid() AND xact_start < now() - interval '30 seconds'")->fetchColumn();
	return implode('; ', $out) . '; other transactions open over 30 s: ' . (int)$old . '; at ' . gmdate('H:i:s');
};
$before_listing = $planner_view();
list($rows, $listing) = $timed(function () use ($ctx, $inbox) { return MailAppFolders::rows($ctx, $inbox); });
$json = strlen(json_encode($rows));
printf("  %.2f s, %.1f MB of JSON\n", $listing, $json / 1048576);
check(count($rows['messages']) === $count, 'Every message is listed');
$believed = (int)$db->query("SELECT reltuples FROM pg_class WHERE oid = 'iem_inbound_email_messages'::regclass")->fetchColumn();
check($believed >= $count * 0.9, 'The first sync left the planner a true count of the messages', "believed $believed");
echo '  planner view before: ' . $before_listing . "\n";
check($listing < 6.0, 'The full listing stays under 6 s', sprintf('%.2f s', $listing)
	. ($listing < 6.0 ? '' : ' | planner view before: ' . $before_listing . ' | after: ' . $planner_view()));

section('Clean-up');
$removed = '';
try { $remove_bulk($domain_id); } catch (\Throwable $e) { $removed = $e->getMessage(); }
$still = (int)$db->query('SELECT count(*) FROM iem_inbound_email_messages WHERE iem_ied_inbound_email_domain_id = ' . (int)$domain_id)->fetchColumn();
check($removed === '' && $still === 0, 'The seeded messages are removed', $removed !== '' ? $removed : $still . ' left');

harness_finish();
