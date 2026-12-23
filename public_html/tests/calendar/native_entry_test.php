<?php
/** @joinery-test
 * name: native_entry
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Phase 4.1 checkpoint: native calendar entries (cal_entries) + NativeCalendarItemSource.
 *
 *   php tests/calendar/native_entry_test.php
 *
 * A seeded native entry appears on the owner's aggregated feed and, when it
 * blocks availability, in the busy projection; visibility stripping holds.
 * The detail fields (location, link, notes) round-trip through the setter,
 * ride the feed at details and are stripped at busy, the link rule refuses
 * anything but http(s), and the .ics importer maps LOCATION/DESCRIPTION/URL.
 * A repeating entry that runs past midnight or over several days is there
 * until it is over, its last occurrence included, and an ended series is not
 * read for it.
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('includes/PluginHelper.php'));
require_once(PathHelper::getIncludePath('includes/calendar/CalendarSubject.php'));
require_once(PathHelper::getIncludePath('includes/calendar/CalendarItemSourceRegistry.php'));
require_once(PathHelper::getIncludePath('includes/calendar/item_sources/NativeCalendarItemSource.php'));
require_once(PathHelper::getIncludePath('data/entries_class.php'));

$dblink = DbConnector::get_instance()->get_db_link();
$row = $dblink->query("SELECT usr_user_id FROM usr_users WHERE usr_delete_time IS NULL ORDER BY usr_user_id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if (!$row) { harness_skip('no users'); harness_finish(); }
$subject = CalendarSubject::user($row['usr_user_id']);

$start = gmdate('Y-m-d H:i:s', strtotime('+2 days 14:00'));
$end   = gmdate('Y-m-d H:i:s', strtotime('+2 days 16:00'));
$range_start = gmdate('Y-m-d H:i:s', strtotime('+1 day'));
$range_end   = gmdate('Y-m-d H:i:s', strtotime('+4 days'));

section('Create a blocking native entry');
$entry = new CalendarEntry(NULL);
$entry->set('cal_subject_type', $subject->type);
$entry->set('cal_subject_id', $subject->id);
$entry->set('cal_start_utc', $start);
$entry->set('cal_end_utc', $end);
$entry->set('cal_all_day', false);
$entry->set('cal_title', 'Dentist');
$entry->set('cal_blocks_availability', true);
$entry->set('cal_visibility', 'details');
$entry->set('cal_type', 'personal');
$entry->save();
harness_register_row('cal_entries', 'cal_entry_id', (int)$entry->key);
ok('entry saved with an id', (bool)$entry->key);

CalendarItemSourceRegistry::resetCache();
$details = CalendarItemSourceRegistry::getItems($subject, $range_start, $range_end, CalendarItem::VIS_DETAILS);
$mine = array_filter($details, function($i){ return $i->source === 'native'; });
ok('native entry appears on the aggregated feed', count($mine) >= 1);
$found = false;
foreach ($mine as $i) { if ($i->title === 'Dentist' && $i->source_key === 'native:cal-' . $entry->key) { $found = true; } }
ok('entry carries its title + stable source_key at details', $found);

$busy = CalendarItemSourceRegistry::getBusyBlocks($subject, $range_start, $range_end);
$covered = false;
foreach ($busy as $b) { if ($b['start'] <= $start && $b['end'] >= $end) { $covered = true; } }
ok('blocking entry shows up in the busy projection', $covered);

$busy_items = CalendarItemSourceRegistry::getItems($subject, $range_start, $range_end, CalendarItem::VIS_BUSY);
$leak = false;
foreach ($busy_items as $i) { if ($i->source === 'native' && $i->title !== null) { $leak = true; } }
ok('native entry title is stripped at busy visibility', !$leak);

section('Details: location, link, notes (specs/calendar_entry_details.md)');
$entry->set_detail_fields('  Room 4B ', 'https://meet.example.com/abc?pwd=1', "Bring ID\nConfirmation 77");
$entry->save();
$again = new CalendarEntry($entry->key, true);
ok('location trimmed and stored', $again->get('cal_location') === 'Room 4B');
ok('link stored verbatim', $again->get('cal_link') === 'https://meet.example.com/abc?pwd=1');
ok('notes keep their newline', $again->get('cal_notes') === "Bring ID\nConfirmation 77");

$src0 = new NativeCalendarItemSource();
$with = null;
foreach ($src0->getItems($subject, $range_start, $range_end, CalendarItem::VIS_DETAILS) as $i) {
    if ($i->source_key === 'native:cal-' . $entry->key) { $with = $i; }
}
ok('feed item carries location and link at details', $with && $with->location === 'Room 4B' && $with->link === 'https://meet.example.com/abc?pwd=1');
$arr = $with ? $with->toArray() : [];
ok('toArray() exposes location and link', ($arr['location'] ?? null) === 'Room 4B' && ($arr['link'] ?? null) === 'https://meet.example.com/abc?pwd=1');
$stripped = $with ? $with->atVisibility(CalendarItem::VIS_BUSY) : null;
ok('busy visibility strips location and link with the title', $stripped && $stripped->location === null && $stripped->link === null && $stripped->title === null);

$entry->set_detail_fields('', '', '');
$entry->save();
$cleared = new CalendarEntry($entry->key, true);
ok('empty strings clear all three to NULL', $cleared->get('cal_location') === null && $cleared->get('cal_link') === null && $cleared->get('cal_notes') === null);

$refused = 0;
foreach (['javascript:alert(1)', 'ftp://files.example.com/x', 'meet.example.com/abc', 'not a link', 'https://' . str_repeat('a', 2050)] as $bad) {
    try { CalendarEntry::normalize_link($bad); } catch (CalendarEntryException $e) { $refused++; }
}
ok('non-http(s), relative, junk and over-long links are refused', $refused === 5, $refused);
ok('a plain https link passes', CalendarEntry::normalize_link(' https://example.com/a?b=c ') === 'https://example.com/a?b=c');
ok('empty link normalizes to NULL', CalendarEntry::normalize_link('') === null && CalendarEntry::normalize_link(null) === null);
$long = new CalendarEntry(NULL);
$long->set_detail_fields(str_repeat('L', 300), null, str_repeat('N', 12000));
ok('location and notes are capped', mb_strlen($long->get('cal_location')) === 255 && mb_strlen($long->get('cal_notes')) === CalendarEntry::NOTES_MAX_LENGTH);

section('ICS import maps LOCATION / DESCRIPTION / URL');
require_once(PathHelper::getIncludePath('includes/calendar/IcsImporter.php'));
$uid_ok  = 'zzdetail-ok-' . bin2hex(random_bytes(4));
$uid_bad = 'zzdetail-bad-' . bin2hex(random_bytes(4));
$ics = "BEGIN:VCALENDAR\nVERSION:2.0\n"
     . "BEGIN:VEVENT\nUID:$uid_ok\nSUMMARY:Site visit\nDTSTART:20300601T090000Z\nDTEND:20300601T100000Z\n"
     . "LOCATION:12 Main St\, Springfield\nDESCRIPTION:Gate code 4411\\nAsk for Pat\nURL:https://tickets.example.com/v/9\nEND:VEVENT\n"
     . "BEGIN:VEVENT\nUID:$uid_bad\nSUMMARY:Odd link\nDTSTART:20300602T090000Z\nDTEND:20300602T100000Z\n"
     . "URL:ftp://files.example.com/x\nEND:VEVENT\n"
     . "END:VCALENDAR\n";
$summary = IcsImporter::import(IcsImporter::parse($ics), $subject, 'UTC');
$imported = [];
foreach (new MultiCalendarEntry(['subject_type' => $subject->type, 'subject_id' => $subject->id, 'deleted' => false, 'source' => 'ical_import']) as $r) {
    if (in_array($r->get('cal_source_event_id'), [$uid_ok, $uid_bad], true)) {
        harness_register_row('cal_entries', 'cal_entry_id', (int)$r->key);
        $imported[$r->get('cal_source_event_id')] = $r;
    }
}
ok('both events imported', (int)$summary['created'] === 2 && count($imported) === 2, json_encode($summary));
$okrow = $imported[$uid_ok] ?? null;
ok('LOCATION -> cal_location (unescaped)', $okrow && $okrow->get('cal_location') === '12 Main St, Springfield');
ok('DESCRIPTION -> cal_notes with its newline', $okrow && $okrow->get('cal_notes') === "Gate code 4411\nAsk for Pat");
ok('URL -> cal_link', $okrow && $okrow->get('cal_link') === 'https://tickets.example.com/v/9');
$badrow = $imported[$uid_bad] ?? null;
ok('a non-http(s) URL is left out, the event still imports', $badrow && $badrow->get('cal_link') === null);
ok('and is reported as a warning', !empty($summary['warnings']) && strpos(implode(' ', $summary['warnings']), 'link') !== false, json_encode($summary['warnings'] ?? []));

section('Non-blocking entry: on feed, not blocking');
$free = new CalendarEntry(NULL);
$free->set('cal_subject_type', $subject->type);
$free->set('cal_subject_id', $subject->id);
$free->set('cal_start_utc', gmdate('Y-m-d H:i:s', strtotime('+3 days 09:00')));
$free->set('cal_end_utc', gmdate('Y-m-d H:i:s', strtotime('+3 days 09:30')));
$free->set('cal_blocks_availability', false);
$free->set('cal_title', 'Reminder');
$free->save();
harness_register_row('cal_entries', 'cal_entry_id', (int)$free->key);

// Discriminate blocking vs non-blocking against the source directly — the merged
// registry busy projection also contains this user's events, which would mask it.
$src = new NativeCalendarItemSource();
$src_items = $src->getItems($subject, $range_start, $range_end, CalendarItem::VIS_DETAILS);
$blocking = null; $nonblocking = null;
foreach ($src_items as $i) {
    if ($i->source_key === 'native:cal-' . $entry->key) { $blocking = $i; }
    if ($i->source_key === 'native:cal-' . $free->key)  { $nonblocking = $i; }
}
ok('blocking entry reports blocks_availability=true', $blocking && $blocking->blocks_availability === true);
ok('non-blocking entry reports blocks_availability=false', $nonblocking && $nonblocking->blocks_availability === false);

section('Entry written in another zone rides the feed with that zone');
// 9:00 AM Los Angeles on a fixed summer date = 16:00 UTC. The item's UTC
// instant is what the grid places; its timezone is what the popover names.
$la = new CalendarEntry(NULL);
$la->set('cal_subject_type', $subject->type);
$la->set('cal_subject_id', $subject->id);
$la->set('cal_type', 'personal');
$la->set_core_fields('LA standup', false, false, '2030-07-10 09:00:00', '2030-07-10 10:00:00', '2030-07-10 16:00:00', '2030-07-10 17:00:00', 'America/Los_Angeles');
$la->save();
harness_register_row('cal_entries', 'cal_entry_id', (int)$la->key);
$la_item = null;
foreach ($src->getItems($subject, '2030-07-09 00:00:00', '2030-07-12 00:00:00', CalendarItem::VIS_DETAILS) as $i) {
    if ($i->source_key === 'native:cal-' . $la->key) { $la_item = $i; }
}
ok('standalone item carries the entry zone', $la_item && $la_item->timezone === 'America/Los_Angeles' && $la_item->start_utc === '2030-07-10 16:00:00');
ok('toArray() exposes timezone', $la_item && ($la_item->toArray()['timezone'] ?? null) === 'America/Los_Angeles');
ok('busy visibility strips the zone', $la_item && $la_item->atVisibility(CalendarItem::VIS_BUSY)->timezone === null);

$la->set('cal_recurrence_type', 'daily');
$la->set('cal_recurrence_interval', 1);
$la->save();
$occ = null;
foreach ($src->getItems($subject, '2030-07-11 00:00:00', '2030-07-12 00:00:00', CalendarItem::VIS_DETAILS) as $i) {
    if ($i->entry_id === (int)$la->key && $i->occurrence_date === '2030-07-11') { $occ = $i; }
}
ok('recurring occurrence keeps the parent zone and its 9 AM wall-clock', $occ && $occ->timezone === 'America/Los_Angeles' && $occ->start_utc === '2030-07-11 16:00:00');
$la->soft_delete();

section('A repeating entry is there until it is over');
$ny = function (string $local): string { return LibraryFunctions::convert_time($local, 'America/New_York', 'UTC', 'Y-m-d H:i:s'); };
$series = function (string $start, string $end, string $type, ?string $days, ?string $until, bool $all_day = false) use ($subject, $ny): CalendarEntry {
    $e = new CalendarEntry(NULL);
    $e->set('cal_subject_type', $subject->type);
    $e->set('cal_subject_id', $subject->id);
    $e->set('cal_type', 'personal');
    $e->set_core_fields('Away', $all_day, true, $start, $end, $ny($start), $ny($end), 'America/New_York');
    $e->set('cal_recurrence_type', $type);
    $e->set('cal_recurrence_interval', 1);
    $e->set('cal_recurrence_days_of_week', $days);
    $e->set('cal_recurrence_end_date', $until);
    $e->save();
    harness_register_row('cal_entries', 'cal_entry_id', (int)$e->key);
    return $e;
};
/** The occurrence dates of $e the source gives for a window in New York time. */
$seen = function (CalendarEntry $e, string $from, string $to) use ($src, $subject, $ny): string {
    $dates = [];
    foreach ($src->getItems($subject, $ny($from), $ny($to), CalendarItem::VIS_BUSY) as $i) {
        if (strpos((string)$i->source_key, 'native:cal-' . $e->key . '-') === 0) { $dates[] = $i->occurrence_date; }
    }
    return implode(' ', $dates);
};
// Every weekend of January 2031 off: Friday 17:00 to Monday 08:00.
$weekend = $series('2031-01-10 17:00:00', '2031-01-13 08:00:00', 'weekly', '5', '2031-01-24');
$got = $seen($weekend, '2031-01-18 10:00:00', '2031-01-18 18:00:00');
ok('a weekend off is there on Saturday', $got === '2031-01-17', $got);
$got = $seen($weekend, '2031-01-20 07:00:00', '2031-01-20 09:00:00');
ok('and in its last hour', $got === '2031-01-17', $got);
$got = $seen($weekend, '2031-01-20 08:00:00', '2031-01-20 20:00:00');
ok('but not once it is over', $got === '', $got);
$got = $seen($weekend, '2031-01-26 10:00:00', '2031-01-26 18:00:00');
ok('the last weekend is there on Sunday, past the day the series ends', $got === '2031-01-24', $got);
$got = $seen($weekend, '2031-01-17 12:00:00', '2031-01-25 12:00:00');
ok('a longer window has each once', $got === '2031-01-17 2031-01-24', $got);
$trip = $series('2031-01-05 00:00:00', '2031-01-08 00:00:00', 'monthly', null, null, true);
$got = $seen($trip, '2031-02-07 09:00:00', '2031-02-07 17:00:00') . '|' . $seen($trip, '2031-02-08 09:00:00', '2031-02-08 17:00:00');
ok('three days all day: there on the third, gone on the fourth', $got === '2031-02-05|', $got);
$class = $series('2031-01-07 21:00:00', '2031-01-07 22:00:00', 'weekly', '2', '2031-01-28');
$got = $seen($class, '2031-01-28 21:15:00', '2031-01-28 21:45:00');
ok('the last of an evening series is there, though its date has passed in UTC', $got === '2031-01-28', $got);
$loaded = function (string $date) use ($subject): array {
    $ids = [];
    foreach (new MultiCalendarEntry(['subject_type' => $subject->type, 'subject_id' => $subject->id, 'deleted' => false,
        'recurring_only' => true, 'end_date_null_or_gte' => $date]) as $e) { $ids[] = (int)$e->key; }
    return $ids;
};
ok('a series is read until its last occurrence can have ended, and not after',
    in_array((int)$weekend->key, $loaded('2031-01-27'), true) && !in_array((int)$weekend->key, $loaded('2031-01-28'), true)
    && in_array((int)$class->key, $loaded('2031-01-28'), true) && !in_array((int)$class->key, $loaded('2031-01-29'), true)
    && in_array((int)$trip->key, $loaded('2040-01-01'), true));
foreach ([$weekend, $trip, $class] as $e) { $e->soft_delete(); }

// cleanup + confirm the source drops soft-deleted entries
$entry->soft_delete();
$free->soft_delete();
$after = $src->getItems($subject, $range_start, $range_end, CalendarItem::VIS_DETAILS);
$still = false;
foreach ($after as $i) { if ($i->source_key === 'native:cal-' . $entry->key) { $still = true; } }
ok('soft-deleted entry leaves the native source output', !$still);

harness_finish();
