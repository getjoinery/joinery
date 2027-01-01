<?php
/** @joinery-test
 * name: ics_event_text
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * What the model reads of an invitation attached to an email: the ICS EVENT block
 * of EmailAttachmentDigest. An event for whole days says its last day, never the
 * day after that the file has; a timed one says its end.
 *
 * Run: php plugins/mailbox/tests/ics_event_text_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/EmailAttachmentDigest.php'));

/** The "start: ... end: ..." line for an invitation with these lines. */
function time_line(string $lines): string {
	$render = new ReflectionMethod('EmailAttachmentDigest', 'renderIcsEvents');
	$used = 0;
	$text = $render->invokeArgs(null, array("BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:x\nSUMMARY:Trip\n" . $lines . "\nEND:VEVENT\nEND:VCALENDAR\n", &$used));
	return trim(explode("\n", $text)[1]);
}

section('Whole days say their last day');
foreach (array(
	'one day'                            => array("DTSTART;VALUE=DATE:20270112\nDTEND;VALUE=DATE:20270113", 'start: 2027-01-12   last day: 2027-01-12'),
	'three days'                         => array("DTSTART;VALUE=DATE:20270112\nDTEND;VALUE=DATE:20270115", 'start: 2027-01-12   last day: 2027-01-14'),
	'over the day the clocks go forward' => array("DTSTART;VALUE=DATE:20270313\nDTEND;VALUE=DATE:20270316", 'start: 2027-03-13   last day: 2027-03-15'),
	'the same start and end'             => array("DTSTART;VALUE=DATE:20270112\nDTEND;VALUE=DATE:20270112", 'start: 2027-01-12   last day: 2027-01-12'),
	'no end at all'                      => array('DTSTART;VALUE=DATE:20270112', 'start: 2027-01-12   last day: 2027-01-12'),
	'a duration of three days'           => array("DTSTART;VALUE=DATE:20270112\nDURATION:P3D", 'start: 2027-01-12   last day: 2027-01-14'),
	'a duration of a day and a half'     => array("DTSTART;VALUE=DATE:20270112\nDURATION:PT36H", 'start: 2027-01-12   last day: 2027-01-13'),
	'midnight to midnight'               => array("DTSTART;TZID=America/New_York:20270112T000000\nDTEND;TZID=America/New_York:20270113T000000", 'start: 2027-01-12 00:00:00 America/New_York   last day: 2027-01-12'),
	'midnight, and a duration of two days' => array("DTSTART;TZID=America/New_York:20270112T000000\nDURATION:P2D", 'start: 2027-01-12 00:00:00 America/New_York   last day: 2027-01-13'),
) as $label => $case) {
	check(time_line($case[0]) === $case[1], $label, time_line($case[0]));
}

section('A timed event says its end');
foreach (array(
	'an hour'                            => array("DTSTART;TZID=America/New_York:20270112T150000\nDTEND;TZID=America/New_York:20270112T160000", 'start: 2027-01-12 15:00:00 America/New_York   end: 2027-01-12 16:00:00'),
	'over two nights'                    => array("DTSTART;TZID=America/New_York:20270112T150000\nDTEND;TZID=America/New_York:20270114T110000", 'start: 2027-01-12 15:00:00 America/New_York   end: 2027-01-14 11:00:00'),
	'from midnight to noon'              => array("DTSTART;TZID=America/New_York:20270112T000000\nDTEND;TZID=America/New_York:20270112T120000", 'start: 2027-01-12 00:00:00 America/New_York   end: 2027-01-12 12:00:00'),
	'midnight to midnight in UTC'        => array("DTSTART:20270112T000000Z\nDTEND:20270113T000000Z", 'start: 2027-01-12 00:00:00 UTC   end: 2027-01-13 00:00:00'),
	'midnight in UTC, and a day'         => array("DTSTART:20270112T000000Z\nDURATION:P1D", 'start: 2027-01-12 00:00:00 UTC   end: 2027-01-13 00:00:00'),
	'midnight to midnight in UTC only'   => array("DTSTART:20270112T000000\nDTEND:20270113T000000Z", 'start: 2027-01-12 00:00:00   end: 2027-01-13 00:00:00'),
	'midnight to midnight in two zones'  => array("DTSTART;TZID=America/New_York:20270112T000000\nDTEND;TZID=Europe/Paris:20270113T000000", 'start: 2027-01-12 00:00:00 America/New_York   end: 2027-01-13 00:00:00'),
	'a duration'                         => array("DTSTART:20270112T150000Z\nDURATION:PT90M", 'start: 2027-01-12 15:00:00 UTC   end: 2027-01-12 16:30:00'),
	'no end'                             => array('DTSTART:20270112T150000Z', 'start: 2027-01-12 15:00:00 UTC   end: (none)'),
) as $label => $case) {
	check(time_line($case[0]) === $case[1], $label, time_line($case[0]));
}

harness_finish();
