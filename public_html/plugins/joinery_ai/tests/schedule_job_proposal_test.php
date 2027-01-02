<?php
/** @joinery-test
 * name: schedule_job_proposal
 * tier: db
 * env: dev-only
 * needs: [site-data]
 */
/**
 * The email schedule job proposes; the owner writes (specs/security_inventory.md S17).
 *
 * A stranger's message used to become a calendar row with nobody clicking:
 * the job's verdict went straight to CalendarEntryImporter. It now goes to the
 * owner's approval queue as a create_calendar_entry proposal, rendered from
 * the literal arguments, and the entry exists only once the owner approves.
 *
 * What this pins down:
 *
 *  - recordVerdict() writes no calendar entry and queues exactly one pending
 *    recipe-sourced proposal on the job's area, naming the recipe on the card;
 *  - a re-judged message (log-row reset, re-run) replaces its pending proposal
 *    instead of adding a second;
 *  - approving executes under the recipe's scope with no conversation, and the
 *    entry lands tentative on the owner's calendar with email provenance;
 *  - an event that has already ended is never proposed, and a proposal
 *    expires when its event does;
 *  - an all-day event over several days is proposed, shown and saved with its last
 *    day, and expires after it; with no last_day it is one day, whatever end_local says;
 *  - declining writes nothing;
 *  - a proposal whose recipe is gone fails closed on approval.
 *
 * Run: php tests/run.php db --filter=schedule_job_proposal
 *
 * @version 1.5 - whole days: last_day
 * @version 1.4 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.3
 * @changelog 1.3 - location/link/notes on the proposal and card; the link gate
 *   (verbatim in the digest, http(s) only) — specs/calendar_entry_details.md
 * @changelog 1.2 - ended events refused, expiry at event end, fixture date relative
 * @changelog 1.1 - pins the card's when line (owner's zone) and source line (subject, sender, mailbox)
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/PipelineJobRegistry.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ActionQueue.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/data/recipes_class.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/data/ai_queued_actions_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_mailbox_grants_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_messages_class.php'));
require_once(PathHelper::getIncludePath('data/entries_class.php'));
require_once(PathHelper::getIncludePath('includes/calendar/CalendarSubject.php'));

$db = DbConnector::get_instance()->get_db_link();
// An admin of its own: approving writes to the owner's calendar, and a real
// member's calendar is never this test's to make or clean up.
$owner_uid = (int)make_user('schedproposal', 10)->key;

$suffix = gmdate('His') . '-' . mt_rand(1000, 9999);
$domain = new InboundEmailDomain(NULL);
$domain->set('ied_domain', "zzprop-{$suffix}.example");
$domain->set('ied_is_enabled', true);
$domain->set('ied_reject_unmatched', true);
$domain->save();
harness_register_row('ied_inbound_email_domains', 'ied_inbound_email_domain_id', (int)$domain->key);

$alias = new InboundEmailAlias(NULL);
$alias->set('iea_ied_inbound_email_domain_id', (int)$domain->key);
$alias->set('iea_alias', 'zzprop');
$alias->set('iea_delivery_mode', InboundEmailAlias::MODE_STORE);
$alias->set('iea_is_enabled', true);
$alias->prepare();
$alias->save();
$alias_id = (int)$alias->key;
harness_register_row('iea_inbound_email_aliases', 'iea_inbound_email_alias_id', $alias_id);
$address = 'zzprop@' . $domain->get('ied_domain');

$grant = new InboundEmailMailboxGrant(NULL);
$grant->set('ieg_iea_inbound_email_alias_id', $alias_id);
$grant->set('ieg_usr_user_id', $owner_uid);
$grant->save();
harness_register_row('ieg_inbound_email_mailbox_grants', 'ieg_inbound_email_mailbox_grant_id', (int)$grant->key);

$recipe = new Recipe(NULL);
$recipe->set('rcp_name', harness_fixture_name("schedule proposal {$suffix}"));
$recipe->set('rcp_mode', Recipe::MODE_PIPELINE);
$recipe->set('rcp_pipeline_job', 'email_schedule');
$recipe->set('rcp_owner_user_id', $owner_uid);
$recipe->set('rcp_source_config', ['mailbox_aliases' => [$address]]);
$recipe->set('rcp_max_iterations', 5);
$recipe->set('rcp_max_tokens', 5000);
$recipe->assertReadyToRun();
$recipe->save();
harness_register_row('rcp_recipes', 'rcp_recipe_id', (int)$recipe->key);

$mk = function ($subject, $body = 'Meeting Friday 3pm at the office.') use ($domain, $alias_id) {
	$m = new InboundEmailMessage(NULL);
	$m->set('iem_ied_inbound_email_domain_id', (int)$domain->key);
	$m->set('iem_iea_inbound_email_alias_id', $alias_id);
	$m->set('iem_direction', 'inbound');
	$m->set('iem_sender', 'stranger@example.com');
	$m->set('iem_recipient', 'zzprop@example.com');
	$m->set('iem_subject', $subject);
	$m->set('iem_body_plain', $body);
	$m->set('iem_body_html', '');
	$m->set('iem_message_id_header', 'zzprop-' . bin2hex(random_bytes(8)) . '@example.com');
	$m->set('iem_received_time', gmdate('Y-m-d H:i:s'));
	$m->save();
	harness_register_model('InboundEmailMessage', (int)$m->key);
	return (int)$m->key;
};

$pending_for_recipe = function () use ($owner_uid, $recipe) {
	$rows = new MultiAiQueuedAction([
		'owner_user_id'     => $owner_uid,
		'status'            => AiQueuedAction::STATUS_PENDING,
		'aqa_rcp_recipe_id' => (int)$recipe->key,
	]);
	$out = [];
	foreach ($rows as $r) {
		harness_register_model('AiQueuedAction', (int)$r->key);
		$out[] = $r;
	}
	return $out;
};
$entries_for = function (string $item_key) use ($owner_uid) {
	$rows = new MultiCalendarEntry([
		'subject_type' => CalendarSubject::TYPE_USER,
		'subject_id'   => $owner_uid,
		'deleted'      => false,
		'source'       => 'email',
		'source_ref'   => $item_key,
	]);
	$out = [];
	foreach ($rows as $r) {
		harness_register_model('CalendarEntry', (int)$r->key);
		$out[] = $r;
	}
	return $out;
};

$job = PipelineJobRegistry::get('email_schedule');
// The event sits three weeks out, 3 PM New York — a fixed date would slide
// into the past and be refused (see 'an event that has already ended').
$event_day = gmdate('Y-m-d', time() + 21 * 86400);
$event_start = $event_day . ' 15:00:00';
$event_abbr = LibraryFunctions::convert_time($event_start, 'America/New_York', 'America/New_York', 'T');
$verdict = [
	'event_found' => true,
	'title'       => 'Stranger says: board meeting',
	'start_local' => $event_start,
	'timezone'    => 'America/New_York',
	'all_day'     => false,
];

// =====================================================================
section('the verdict becomes a proposal, not a row');
// =====================================================================

$first = $mk('Board meeting Friday');
$job->recordVerdict((string)$first, $verdict, $recipe, 'test-model');

check(count($entries_for((string)$first)) === 0, 'no calendar entry exists after the verdict');
$pending = $pending_for_recipe();
check(count($pending) === 1, 'exactly one pending proposal is queued', count($pending));
if (count($pending) === 1) {
	$row = $pending[0];
	check((string)$row->get('aqa_source_type') === AiQueuedAction::SOURCE_RECIPE, 'sourced from a recipe');
	check((string)$row->get('aqa_tool') === 'create_calendar_entry', 'as a create_calendar_entry call');
	check((string)$row->get('aqa_area') === $job->area(), 'on the job\'s own area page', (string)$row->get('aqa_area'));
	check((int)$row->get('aqa_aic_conversation_id') === 0, 'with no conversation behind it');
	$card = ActionQueue::card($row);
	check(!$card['locked'] && is_array($card['facts'])
		&& strpos((string)$card['facts'][0], 'Stranger says: board meeting') !== false,
		'the card headline is rendered from the literal title', json_encode($card['facts']));
	check(($card['recipe_name'] ?? '') === (string)$recipe->get('rcp_name'),
		'and the card names the proposing recipe');
	// The when line is the owner's own clock: the verdict is 3–4 PM New York,
	// and the card says it in the owner's profile zone, with the New York
	// clock alongside only when that zone keeps a different time.
	$owner_tz = (string)(new User($owner_uid, TRUE))->get('usr_timezone') ?: 'UTC';
	if (!in_array($owner_tz, DateTimeZone::listIdentifiers(), true)) $owner_tz = 'UTC';
	$day_fmt = LibraryFunctions::convert_time($event_start, 'America/New_York', $owner_tz, 'Y')
		=== LibraryFunctions::convert_time(gmdate('Y-m-d H:i:s'), 'UTC', $owner_tz, 'Y') ? 'D, M j' : 'D, M j, Y';
	$expect_when = LibraryFunctions::convert_time($event_start, 'America/New_York', $owner_tz, $day_fmt . ' · g:i A')
		. '–' . LibraryFunctions::convert_time($event_day . ' 16:00:00', 'America/New_York', $owner_tz, 'g:i A T');
	$expect_when = preg_replace('/^(.*\d) (AM|PM)–(\d[^ ]* \2 )/', '$1–$3', $expect_when);
	$when = (string)($card['facts'][1] ?? '');
	check(strpos($when, $expect_when) === 0,
		'the end defaulted to an hour after the start, and the card says both in the owner\'s zone',
		$when . ' vs ' . $expect_when);
	$differs = LibraryFunctions::convert_time($event_start, 'America/New_York', $owner_tz, 'P')
		!== LibraryFunctions::convert_time($event_start, 'America/New_York', 'America/New_York', 'P');
	check((strpos($when, "(3:00–4:00 PM $event_abbr)") !== false) === $differs,
		'the email\'s own clock appears exactly when the owner keeps a different one', $when);
	$source = (string)($card['facts'][2] ?? '');
	check($source === 'From the email “Board meeting Friday” sent by stranger@example.com to ' . $address,
		'the card names the source email by subject, sender and mailbox, not by row id', $source);
	// Three weeks out is past the default expiry, so the default stands.
	$expires = substr((string)$row->get('aqa_expires_time'), 0, 19);
	check($expires <= gmdate('Y-m-d H:i:s', time() + AiQueuedAction::DEFAULT_EXPIRY_DAYS * 86400 + 60)
		&& $expires > gmdate('Y-m-d H:i:s', time() + (AiQueuedAction::DEFAULT_EXPIRY_DAYS - 1) * 86400),
		'a proposal for an event beyond the default expiry keeps the default', $expires);
}

// =====================================================================
section('an event that has already ended is never proposed');
// =====================================================================

// Whatever the model concluded, the job checks the clock itself. The log
// row (written by the runner, not here) is what marks the email judged.
$past = $mk('Last week\'s meeting');
$past_verdict = $verdict;
$past_verdict['start_local'] = gmdate('Y-m-d', time() - 7 * 86400) . ' 15:00:00';
$job->recordVerdict((string)$past, $past_verdict, $recipe, 'test-model');
$before = count($pending_for_recipe());
check($before === 1, 'a meeting last week queues nothing', $before);

$yesterday = $verdict;
$yesterday['all_day'] = true;
$yesterday['start_local'] = gmdate('Y-m-d', time() - 2 * 86400) . ' 00:00:00';
$job->recordVerdict((string)$mk('Deadline that passed'), $yesterday, $recipe, 'test-model');
check(count($pending_for_recipe()) === 1, 'an all-day deadline two days ago queues nothing');

// Still under way: started an hour ago, ends in two — that IS for the calendar.
$live = $verdict;
$live['timezone'] = 'UTC';
$live['start_local'] = gmdate('Y-m-d H:i:s', time() - 3600);
$live['end_local'] = gmdate('Y-m-d H:i:s', time() + 7200);
$live_msg = $mk('Happening now');
$job->recordVerdict((string)$live_msg, $live, $recipe, 'test-model');
$pending = $pending_for_recipe();
check(count($pending) === 2, 'an event still under way is proposed', count($pending));
foreach ($pending as $r) {
	$args = json_decode((string)$r->get('aqa_arguments'), true);
	if (($args['source_ref'] ?? '') !== (string)$live_msg) continue;
	$expires = substr((string)$r->get('aqa_expires_time'), 0, 19);
	check($expires === $live['end_local'],
		'and its proposal expires when the event ends, not a week out', $expires . ' vs ' . $live['end_local']);
	ActionQueue::resolve((int)$r->key, $owner_uid, 'decline');
}

// A small model says "no end stated" by repeating the start.
$no_end = $verdict;
$no_end['timezone'] = 'UTC';
$no_end['start_local'] = $no_end['end_local'] = gmdate('Y-m-d', time() + 86400) . ' 12:00:00';
$told = '';
try { $job->validateVerdict($no_end); } catch (InvalidArgumentException $e) { $told = $e->getMessage(); }
$no_end_msg = $mk('Lunch at noon');
$job->recordVerdict((string)$no_end_msg, $no_end, $recipe, 'test-model');
$ends = null;
foreach ($pending_for_recipe() as $r) {
	$args = json_decode((string)$r->get('aqa_arguments'), true);
	if (($args['source_ref'] ?? '') !== (string)$no_end_msg) continue;
	$ends = $args['end_local'] ?? null;
	ActionQueue::resolve((int)$r->key, $owner_uid, 'decline');
}
check($told === '' && $ends === substr($no_end['start_local'], 0, 10) . ' 13:00:00', 'an end the same as the start is no end stated: the event gets an hour', $told . ' ' . json_encode($ends));
$told = '';
try { $job->validateVerdict(array('end_local' => gmdate('Y-m-d', time() + 86400) . ' 11:00:00') + $no_end); } catch (InvalidArgumentException $e) { $told = $e->getMessage(); }
check($told === 'end_local must be after start_local.', 'an end before the start is still refused', $told);

check(EmailScheduleJob::endsUtc('2030-03-01 00:00:00', null, 'America/New_York', true) === '2030-03-02 05:00:00',
	'an all-day entry ends when its day does, in its own zone');
check(EmailScheduleJob::endsUtc('2030-03-01 15:00:00', '2030-03-01 16:00:00', 'Europe/London', false) === '2030-03-01 16:00:00',
	'a timed entry ends at its stated end, converted to UTC');

// =====================================================================
section('a re-judged message replaces its pending proposal');
// =====================================================================

$changed = $verdict;
$changed['title'] = 'Stranger says: board meeting (moved)';
$changed['start_local'] = gmdate('Y-m-d', time() + 22 * 86400) . ' 15:00:00';
$job->recordVerdict((string)$first, $changed, $recipe, 'test-model');
$pending = $pending_for_recipe();
check(count($pending) === 1, 'still exactly one pending proposal', count($pending));
if (count($pending) === 1) {
	$args = json_decode((string)$pending[0]->get('aqa_arguments'), true);
	check(($args['title'] ?? '') === 'Stranger says: board meeting (moved)'
		&& ($args['start_local'] ?? '') === $changed['start_local'],
		'carrying the newer verdict', json_encode($args));
}

// =====================================================================
section('approving writes the entry, as the owner, with email provenance');
// =====================================================================

if (count($pending) === 1) {
	$resolved = ActionQueue::resolve((int)$pending[0]->key, $owner_uid, 'approve');
	check((string)$resolved->get('aqa_status') === AiQueuedAction::STATUS_APPROVED,
		'the proposal resolves approved', (string)$resolved->get('aqa_result'));
	$entries = $entries_for((string)$first);
	check(count($entries) === 1, 'and one calendar entry now exists', count($entries));
	if (count($entries) === 1) {
		$e = $entries[0];
		check((string)$e->get('cal_status') === 'tentative', 'tentative, as every AI-originated entry is');
		check((int)$e->get('cal_subject_id') === $owner_uid
			&& (string)$e->get('cal_subject_type') === CalendarSubject::TYPE_USER,
			'on the recipe owner\'s own calendar');
		check((string)$e->get('cal_title') === 'Stranger says: board meeting (moved)', 'with the approved title');
		check((string)$e->get('cal_source') === 'email' && (string)$e->get('cal_source_event_id') === (string)$first,
			'and the message as its provenance');
	}
	check(count($pending_for_recipe()) === 0, 'nothing is left pending');
}

// =====================================================================
section('declining writes nothing');
// =====================================================================

$second = $mk('Another dated thing');
$job->recordVerdict((string)$second, $verdict, $recipe, 'test-model');
$pending = $pending_for_recipe();
check(count($pending) === 1, 'the second message queues its own proposal', count($pending));
if (count($pending) === 1) {
	$resolved = ActionQueue::resolve((int)$pending[0]->key, $owner_uid, 'decline');
	check((string)$resolved->get('aqa_status') === AiQueuedAction::STATUS_DECLINED, 'declined');
	check(count($entries_for((string)$second)) === 0, 'and no entry was written');
}

// =====================================================================
section('details ride along; a link must be one the email actually contains');
// =====================================================================

$join = 'https://meet.example.com/j/8812?pwd=abc';
$fourth = $mk('Kickoff call', "Kickoff Friday 3pm. Join: $join  Bring your badge, confirmation #Q-17.");
$detailed = $verdict + ['location' => 'Zoom', 'link' => $join, 'notes' => "Confirmation #Q-17\nBring your badge"];
$job->recordVerdict((string)$fourth, $detailed, $recipe, 'test-model');
$pending = $pending_for_recipe();
check(count($pending) === 1, 'the detailed verdict queues one proposal', count($pending));
if (count($pending) === 1) {
	$args = json_decode((string)$pending[0]->get('aqa_arguments'), true);
	check(($args['location'] ?? '') === 'Zoom' && ($args['notes'] ?? '') === "Confirmation #Q-17\nBring your badge",
		'location and notes are carried as given', json_encode($args));
	check(($args['link'] ?? '') === $join, 'a link that is in the email body is kept verbatim', json_encode($args));
	$facts = ActionQueue::card($pending[0])['facts'];
	$joined = implode("\n", array_map('strval', $facts));
	check(strpos($joined, 'Where: Zoom') !== false, 'the card says where', $joined);
	check(strpos($joined, 'Link: ' . $join) !== false, 'the card shows the whole link', $joined);
	check(strpos($joined, 'Notes: Confirmation #Q-17') !== false, 'the card shows the notes', $joined);
	ActionQueue::resolve((int)$pending[0]->key, $owner_uid, 'decline');
}

$fifth = $mk('Composed link', 'Dinner Friday 3pm. Details at https://real.example.com/reservations/55');
$composed = $verdict + ['link' => 'https://real.example.com/reservations'];  // a prefix, not the listed URL
$job->recordVerdict((string)$fifth, $composed, $recipe, 'test-model');
$pending = $pending_for_recipe();
check(count($pending) === 1, 'a verdict with an unlisted link still proposes the entry', count($pending));
if (count($pending) === 1) {
	$args = json_decode((string)$pending[0]->get('aqa_arguments'), true);
	check(!array_key_exists('link', $args), 'but the link the model composed is dropped', json_encode($args));
	ActionQueue::resolve((int)$pending[0]->key, $owner_uid, 'decline');
}

$digest = "URLS FOUND (2):\n1. https://ok.example.com/a\n2. javascript:alert(1)";
check(EmailScheduleJob::admittedLink('https://ok.example.com/a', $digest) === 'https://ok.example.com/a', 'admittedLink keeps a listed https URL');
check(EmailScheduleJob::admittedLink(' https://ok.example.com/a ', $digest) === 'https://ok.example.com/a', 'and trims it first');
check(EmailScheduleJob::admittedLink('javascript:alert(1)', $digest) === null, 'a listed non-http(s) URL is still refused');
check(EmailScheduleJob::admittedLink('https://ok.example.com/ab', $digest) === null, 'a URL that merely extends a listed one is refused');
$long_link = 'https://tickets.example/' . str_repeat('z', 3000);
$cut_link = (new ReflectionMethod('EmailSecurityDigest', 'cut'))->invoke(null, $long_link, 100);
check(substr($cut_link, -strlen(EmailSecurityDigest::CUT_MARK)) === EmailSecurityDigest::CUT_MARK
	&& EmailScheduleJob::admittedLink($cut_link, "URLS FOUND (1):\n1. " . $cut_link) === null
	&& EmailScheduleJob::admittedLink(substr($cut_link, 0, -1), "URLS FOUND (1):\n1. " . $cut_link) === null,
	'a link the digest shows cut is refused, its mark copied or half copied');
check(EmailScheduleJob::admittedLink('', $digest) === null && EmailScheduleJob::admittedLink(null, $digest) === null, 'no link is no link');
check(count($pending_for_recipe()) === 0, 'nothing is left pending after the details section');

// =====================================================================
section('an event over whole days has its last day');
// =====================================================================

$plus = function (int $days) { return gmdate('Y-m-d', time() + $days * 86400); };
$day_name = function (string $day) { return date(substr($day, 0, 4) === gmdate('Y') ? 'D, M j' : 'D, M j, Y', strtotime($day)); };
$whole = ['event_found' => true, 'title' => 'Conference', 'start_local' => $plus(21) . ' 00:00:00', 'timezone' => 'UTC', 'all_day' => true];
foreach ([
	'three days'                   => [['last_day' => $plus(23)], $plus(23), $day_name($plus(21)) . ' – ' . $day_name($plus(23)) . ' · all day'],
	'an empty last_day'            => [['last_day' => ''], $plus(21), $day_name($plus(21)) . ' · all day'],
	'only an end_local, the day after' => [['end_local' => $plus(22) . ' 00:00:00'], $plus(21), $day_name($plus(21)) . ' · all day'],
	'an end_local before the start' => [['start_local' => $plus(21) . ' 09:00:00', 'end_local' => $plus(21) . ' 00:00:00'], $plus(21), $day_name($plus(21)) . ' · all day'],
] as $label => [$more, $last, $line]) {
	$said = $more + $whole;
	$told = '';
	try { $job->validateVerdict($said); } catch (InvalidArgumentException $e) { $told = $e->getMessage(); }
	$id = $mk('Conference, ' . $label);
	$job->recordVerdict((string)$id, $said, $recipe, 'test-model');
	$pending = $pending_for_recipe();
	$card = $pending ? ActionQueue::card($pending[0]) : ['facts' => []];
	check($told === '' && count($pending) === 1 && ($card['facts'][1] ?? '') === $line, "$label: the card names the days", $told . ' ' . json_encode($card['facts'], JSON_UNESCAPED_UNICODE));
	if (!$pending) { continue; }
	ActionQueue::resolve((int)$pending[0]->key, $owner_uid, 'approve');
	$saved = $entries_for((string)$id);
	$got = $saved ? $saved[0]->get('cal_start_local') . ' to ' . $saved[0]->get('cal_end_local') : 'none';
	check($got === $plus(21) . ' 00:00:00 to ' . gmdate('Y-m-d', strtotime($last . ' UTC') + 86400) . ' 00:00:00', "$label: and those are saved", $got);
}
$no_day = 'last_day must be a date in Y-m-d format, in the years 1000 to 9998.';
foreach (['before the start' => [$plus(20), 'last_day must not be before the day of start_local.'], 'no date' => ['Thursday', $no_day],
		'February 31' => [substr($plus(400), 0, 4) . '-02-31', $no_day], 'December 31, 9999' => ['9999-12-31', $no_day]] as $label => [$last, $want]) {
	$told = '';
	try { $job->validateVerdict(['last_day' => $last] + $whole); } catch (InvalidArgumentException $e) { $told = $e->getMessage(); }
	check($told === $want, "a last day that is $label is refused", $told);
}
foreach (['month 13' => $plus(30), 'the year 9999' => '9999-12-31', '25 o\'clock' => $plus(30)] as $label => $day) {
	$time = $label === 'month 13' ? substr($day, 0, 4) . '-13-01 09:00:00' : $day . ($label === 'the year 9999' ? ' 23:30:00' : ' 25:00:00');
	foreach (['start_local' => ['start_local' => $time], 'end_local' => ['end_local' => $time]] as $field => $change) {
		$timed = $change + ['start_local' => $plus(21) . ' 09:00:00', 'all_day' => false] + $whole;
		$told = '';
		try { $job->validateVerdict($timed); } catch (InvalidArgumentException $e) { $told = $e->getMessage(); }
		check(strpos($told, $field . ' must be a real time') === 0, "$field with $label is refused before it is recorded", $told);
		$done = (new CreateCalendarEntryTool())->execute($timed, new ApprovedActionContext($recipe, $owner_uid));
		check(is_array($done) && !empty($done['is_error']), 'and by the tool, which answers', json_encode($done));
	}
}
check(CreateCalendarEntryTool::name() && strpos((new CreateCalendarEntryTool())->renderProposedAction(['last_day' => 'Thursday'] + $whole, $owner_uid)[1], ' – Thursday · all day') !== false,
	'and a card for one shows it as written');
check(EmailScheduleJob::endsUtc('2030-03-01 00:00:00', null, 'America/New_York', true, '2030-03-03') === '2030-03-04 05:00:00', 'it ends when its last day does');
$id = $mk('Under way');
$job->recordVerdict((string)$id, ['start_local' => $plus(-1) . ' 00:00:00', 'last_day' => $plus(1)] + $whole, $recipe, 'test-model');
$pending = $pending_for_recipe();
check(count($pending) === 1 && substr((string)$pending[0]->get('aqa_expires_time'), 0, 19) === $plus(2) . ' 00:00:00', 'one that began yesterday is proposed, until its last day is over',
	$pending ? (string)$pending[0]->get('aqa_expires_time') : 'none');
if ($pending) { ActionQueue::resolve((int)$pending[0]->key, $owner_uid, 'decline'); }

// =====================================================================
section('a proposal whose recipe is gone fails closed');
// =====================================================================

$third = $mk('Orphaned proposal');
$job->recordVerdict((string)$third, $verdict, $recipe, 'test-model');
$pending = $pending_for_recipe();
check(count($pending) === 1, 'the third message queues a proposal', count($pending));
if (count($pending) === 1) {
	$recipe->set('rcp_delete_time', gmdate('Y-m-d H:i:s'));
	$recipe->save();
	$resolved = ActionQueue::resolve((int)$pending[0]->key, $owner_uid, 'approve');
	check((string)$resolved->get('aqa_status') === AiQueuedAction::STATUS_FAILED,
		'approving fails rather than executing under no scope', (string)$resolved->get('aqa_result'));
	check(strpos((string)$resolved->get('aqa_result'), 'recipe') !== false,
		'and says the recipe is gone', (string)$resolved->get('aqa_result'));
	check(count($entries_for((string)$third)) === 0, 'no entry was written');
}

harness_finish();
