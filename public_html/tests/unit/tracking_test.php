<?php
/** @joinery-test
 * name: tracking
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Tracking, the meeting point between things that may need following and the
 * places they are followed, with a made-up source and a made-up tracker.
 *
 * Pinned here:
 *  - a ticket is followed in one place; a finished one can be followed afresh;
 *  - each event a tracker announces reaches the ticket's source, once;
 *  - a source or tracker that throws never stops the other side;
 *  - with no tracker registered there is no button;
 *  - the header line's words and colour, and the inbox's order.
 *
 * Run: php tests/run.php db --filter=tracking
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$suffix = strtolower(LibraryFunctions::random_string(6));
$src = 'trktest.s' . $suffix;
$trk = 'trktest.t' . $suffix;
$heard = array();
$notes = array();

/** Remove every link this run made, whatever state a check left it in. */
function tracking_test_cleanup(string $src): void {
	foreach (new MultiTrackingLink(array('trl_source' => $src)) as $link) {
		$link->permanent_delete();
	}
}
register_shutdown_function('tracking_test_cleanup', $src);

$listen = function (string $event) use (&$heard) {
	return function (string $ref, array $link) use (&$heard, $event) {
		$heard[] = $event . ':' . $ref . ':' . $link['state'] . ':' . $link['detail'];
	};
};

// Pull the plugin bootstraps in once, then forget what they registered: the
// checks below are about this suite's own source and tracker.
Tracking::sources();
Tracking::resetForTests();

section('Nothing registered');
check(Tracking::notice_for(array()) === '', 'no counts, no header line');
check(Tracking::start_links($src, 'a') === '', 'no button for a source that is not here');
check(Tracking::describe($src, 'a') === null, 'a ticket of no source describes as nothing');
$refused = false;
try { Tracking::link($src, 'a', $trk, '1'); } catch (TrackingException $e) { $refused = true; }
check($refused, 'linking with neither side registered is refused');

section('Registration');
Tracking::source('Bad Key', array('label' => 'x'));
check(!Tracking::has_source('Bad Key'), 'a key that is not plugin.thing is not registered');
Tracking::source($src, array(
	'label'    => 'Test things',
	'count'    => function ($session) { return array('needs_you' => 2, 'urgent' => 1, 'sentence' => '2 test things need you.', 'url' => '/admin/x', 'level' => 'danger'); },
	'items'    => function ($session, $limit) {
		return array(
			array('ref' => 'old', 'title' => 'Older', 'when' => '2026-01-01 00:00:00', 'url' => '/admin/x?1'),
			array('ref' => 'new', 'title' => 'Newer', 'when' => '2026-02-01 00:00:00', 'url' => 'https://elsewhere.example/', 'urgent' => true),
			array('ref' => '', 'title' => 'No ref'),
		);
	},
	'describe' => function ($ref, $session) { return $ref === 'gone' ? null : array('title' => 'Thing ' . $ref, 'text' => 'About ' . $ref, 'url' => '/admin/x?ref=' . $ref, 'state' => 'Needs you'); },
	'triage_options' => array('resolved' => 'Resolve'),
	'triage'   => function ($ref, $do, $session) use (&$heard) {
		if ($ref === 'locked') { throw new TrackingException('That one is being followed.'); }
		$heard[] = 'triage:' . $ref . ':' . $do;
	},
	'linked'   => $listen('linked'),
	'finished' => $listen('finished'),
	'reopened' => $listen('reopened'),
	'released' => $listen('released'),
	'dropped'  => $listen('dropped'),
));
check(Tracking::has_source($src), 'a source registers');
check(Tracking::start_links($src, 'a') === '', 'a source with no tracker on the site has no button');

Tracking::tracker($trk, array(
	'label'    => 'Make a test thing',
	'start'    => function ($source, $ref) { return '/profile/x/track?source=' . urlencode($source) . '&ref=' . urlencode($ref); },
	'describe' => function ($ref, $session) { return $ref === 'closed' ? null : array('label' => 'Thing ' . $ref . ', in Doing', 'url' => '/profile/x?c=' . $ref); },
	'note'     => function ($ref, $text) use (&$notes) { $notes[] = $ref . ':' . $text; },
	'released' => function ($ref, $detail) use (&$notes) { $notes[] = 'released:' . $ref . ':' . $detail; },
));
$buttons = Tracking::start_links($src, 'a');
check(strpos($buttons, 'Make a test thing') !== false && strpos($buttons, '/profile/x/track?source=') !== false, 'with a tracker the button appears', $buttons);

section('Describing a ticket');
$d = Tracking::describe($src, 'a');
check($d !== null && $d['title'] === 'Thing a' && $d['url'] === '/admin/x?ref=a', 'the source describes its ticket');
check(Tracking::describe($src, 'gone') === null, 'a ticket the source will not describe is nothing');

section('One place per ticket');
$link = Tracking::link($src, 'a', $trk, '41', 0);
check($link->key > 0 && $heard === array('linked:a:open:'), 'linking tells the source', implode(' | ', $heard));
$refused = false;
try { Tracking::link($src, 'a', $trk, '42'); } catch (TrackingException $e) { $refused = true; }
check($refused, 'a ticket being followed cannot be followed a second time');
Tracking::link($src, 'b', $trk, '41');
check(count(Tracking::links_of($trk, '41')) === 2, 'one tracked thing holds two tickets');
check(Tracking::open_link_for($src, 'a') !== null, 'the ticket has an open link');

section('Where a ticket is followed');
$w = Tracking::where($src, 'a');
check($w !== null && $w['available'] && $w['label'] === 'Thing 41, in Doing' && $w['state'] === 'open', 'the tracker says where');
check(strpos(Tracking::where_html($src, 'a'), 'Followed on <a href="/profile/x?c=41">') === 0, 'and as one line', Tracking::where_html($src, 'a'));
check(Tracking::where($src, 'never') === null, 'a ticket with no link is followed nowhere');

section('Notes');
check(Tracking::note($src, 'a', 'Reported again') && $notes === array('41:Reported again'), 'a note reaches the tracked thing');
check(!Tracking::note($src, 'never', 'x'), 'a note about a ticket with no link goes nowhere');

section('Finished, reopened, released');
$heard = array();
check(Tracking::finished($trk, '41') === 2, 'finishing tells both tickets');
check($heard === array('finished:a:done:', 'finished:b:done:'), 'each hears it once, as done', implode(' | ', $heard));
check(Tracking::finished($trk, '41') === 0, 'finishing again tells nobody');
check(Tracking::open_link_for($src, 'a') === null && Tracking::link_for($src, 'a') !== null, 'the link stays, done');
$heard = array();
check(Tracking::reopened($trk, '41') === 2 && $heard[0] === 'reopened:a:open:', 'reopening tells them', implode(' | ', $heard));
$heard = array();
$notes = array();
check(Tracking::released($trk, '41', '0.8.750') === 2, 'a release tells both tickets');
check($heard === array('released:a:open:0.8.750', 'released:b:open:0.8.750'), 'with the version', implode(' | ', $heard));
check($notes === array('released:41:0.8.750'), 'and the tracker hears it once');
check(Tracking::released($trk, '999', '0.8.750') === 0 && count($notes) === 2, 'a release of a thing with no tickets still reaches the tracker');
check(strpos(Tracking::where_html($src, 'a'), 'released in 0.8.750') !== false, 'where says the version');

section('A finished ticket can be followed afresh');
Tracking::finished($trk, '41');
$heard = array();
$again = Tracking::link($src, 'a', $trk, '77');
check((string)$again->get('trl_tracker_ref') === '77' && $heard === array('linked:a:open:'), 'the old link is replaced', implode(' | ', $heard));
check(count(Tracking::links_of($trk, '41')) === 1, 'and no longer on the old thing');

section('Dropped and unlinked');
$heard = array();
check(Tracking::dropped($trk, '41') === 1 && $heard === array(), 'dropping a thing whose ticket was done removes the link and tells nobody', implode(' | ', $heard));
check(Tracking::unlink($src, 'a') && $heard === array('dropped:a:open:'), 'unlinking an open ticket tells its source', implode(' | ', $heard));
check(Tracking::link_for($src, 'a') === null && !Tracking::unlink($src, 'a'), 'and the link is gone');

section('A side that throws does not stop the other');
Tracking::source($src, array(
	'label'  => 'Test things',
	'linked' => function ($ref, $link) { throw new RuntimeException('source broke'); },
));
$link = Tracking::link($src, 'c', $trk, '50');
check($link->key > 0, 'the link is made though the source threw');
Tracking::tracker($trk, array('label' => 'x', 'describe' => function () { throw new RuntimeException('tracker broke'); }));
$w = Tracking::where($src, 'c');
check($w !== null && !$w['available'], 'a tracker that throws reads as not available');
Tracking::resetForTests();
Tracking::source($src, array('label' => 'Test things'));
$w = Tracking::where($src, 'c');
check($w !== null && !$w['available'] && $w['label'] === 'something not available here', 'a tracker that is not here says so');
check(Tracking::unlink($src, 'c'), 'and the ticket can still be unlinked');

section('The header line and the inbox');
$counts = array(
	'a.a' => array('needs_you' => 3, 'urgent' => 0, 'sentence' => '3 incidents need you.', 'url' => '/admin/a', 'link' => 'Review', 'level' => 'warning'),
	'b.b' => array('needs_you' => 1, 'urgent' => 0, 'sentence' => '1 problem report needs you.', 'url' => '/admin/b', 'link' => 'Read it', 'level' => 'info'),
);
$line = Tracking::notice_for($counts);
check(strpos($line, 'alert-warning') !== false && strpos($line, '3 incidents need you. 1 problem report needs you.') !== false, 'sentences join, the highest level colours it', $line);
check(strpos($line, 'All in one list') !== false, 'two sources get the inbox link');
$counts['a.a']['level'] = 'danger';
check(strpos(Tracking::notice_for($counts), 'alert-danger') !== false, 'danger wins');
unset($counts['b.b']);
check(strpos(Tracking::notice_for($counts), 'All in one list') === false, 'one source links only to its own page');

Tracking::source($src, array(
	'label' => 'Test things',
	'items' => function ($session, $limit) {
		return array(
			array('ref' => 'old', 'title' => 'Older', 'when' => '2026-01-01 00:00:00', 'url' => '/admin/x?1'),
			array('ref' => 'new', 'title' => 'Newer', 'when' => '2026-02-01 00:00:00', 'url' => 'https://elsewhere.example/', 'urgent' => true),
			array('ref' => '', 'title' => 'No ref'),
		);
	},
	'triage_options' => array('resolved' => 'Resolve'),
	'triage' => function ($ref, $do, $session) use (&$heard) {
		if ($ref === 'locked') { throw new TrackingException('That one is being followed.'); }
		$heard[] = 'triage:' . $ref . ':' . $do;
	},
));
$mine = array_values(array_filter(Tracking::inbox(), function ($r) use ($src) { return $r['source'] === $src; }));
check(count($mine) === 2 && $mine[0]['ref'] === 'new', 'the inbox is newest first and drops a row with no ref');
check($mine[0]['url'] === '', 'a link off the site is dropped');
check($mine[0]['triage_options'] === array('resolved' => 'Resolve'), 'rows carry the source\'s choices');

section('Triage through the inbox');
$heard = array();
Tracking::triage($src, 'new', 'resolved');
check($heard === array('triage:new:resolved'), 'a choice reaches the source');
$message = '';
try { Tracking::triage($src, 'locked', 'resolved'); } catch (TrackingException $e) { $message = $e->getMessage(); }
check($message === 'That one is being followed.', 'the source\'s refusal is the message');
$refused = false;
try { Tracking::triage($src, 'new', 'explode'); } catch (TrackingException $e) { $refused = true; }
check($refused, 'a choice the source does not offer is refused');

Tracking::resetForTests();
harness_finish();
