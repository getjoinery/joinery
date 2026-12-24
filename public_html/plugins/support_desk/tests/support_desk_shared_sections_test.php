<?php
/** @joinery-test
 * name: support_desk_shared_sections
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 * covers: [public_html/plugins/support_desk/includes/SupportDocIndex.php, public_html/plugins/support_desk/data/doc_sections_class.php, public_html/plugins/support_desk/data/doc_releases_class.php]
 */
/**
 * Releases share the documentation sections they have in common.
 *
 * Every release's documents stay indexed, because a site may ask from any of
 * them, and one release differs from the next in a few sections: a section is
 * stored once, and each release lists the rows it reads.
 *
 * Pinned here:
 *  - a second release adds a row only for each section that changed;
 *  - only a section with the same kind, document, heading, part and text is shared;
 *  - each release finds and reads its own wording, and nothing of the other's;
 *  - a document reads in its own order when an early section is the newest row;
 *  - a release with rows of its own reads the same before and after the sweep
 *    moves it to shared rows, and none of its own rows are left;
 *  - a release that cannot be moved keeps its rows, and the others still move;
 *  - the rows of no release (`current`) are found from every release and are
 *    left alone by the move.
 *
 * Run: php tests/run.php test-db --filter=support_desk_shared_sections
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();

if (!class_exists('SupportDocIndex')) {
	section('Shared sections');
	check(true, 'skipped: the support_desk plugin is not active on this site (nothing to test)');
	harness_finish();
	return;
}
require_once(__DIR__ . '/support_desk_test_support.php');

const SDX_OLD = '9.9.910';     // rows of its own, as a release indexed before sections were shared
const SDX_ONE = '9.9.911';
const SDX_TWO = '9.9.912';
const SDX_BAD = '9.9.913';     // cannot be moved: its one section has more words than the search index takes

$db = DbConnector::get_instance()->get_db_link();
support_desk_forget_releases(array(SDX_OLD, SDX_ONE, SDX_TWO, SDX_BAD));
$releases_before = SupportDocRelease::releases();
$forget = function () use ($db, $releases_before) {
	// The releases this node holds are written below too: every row made here goes.
	support_desk_forget_releases(array_values(array_diff(SupportDocRelease::releases(), $releases_before)));
	$db->prepare('DELETE FROM sds_doc_sections WHERE sds_release = ? AND sds_path = ?')->execute(array(SupportDocSection::CURRENT, 'page/zz-shared-sections'));
};
harness_defer($forget);

$count = function (string $release) use ($db): int {
	$q = $db->prepare('SELECT count(*) FROM sds_doc_sections WHERE sds_release = ?');
	$q->execute(array($release));
	return (int)$q->fetchColumn();
};
$tree = function (string $name, array $files): string {
	$dir = harness_scratch_dir($name) . '/public_html';
	foreach ($files as $path => $text) {
		@mkdir(dirname($dir . '/' . $path), 0700, true);
		file_put_contents($dir . '/' . $path, $text);
	}
	return $dir;
};
$bees = "# Zzbees\n\nAbout the apiary.\n\n## Hive\n\nThe hive holds %s frames.\n\n## Smoker\n\nLight the smoker first.\n\n## Honey\n\nSpin the frames.\n";
$wax = "# Zzwax\n\n## Candles\n\nPour the beeswax slowly.\n";
$wording = function (string $release, string $path, string $heading) {
	$r = SupportDocIndex::readSection($release, $path, $heading);
	return is_array($r) ? ($r['text'] ?? null) : null;
};

// ---------------------------------------------------------------------------
section('A second release adds only what changed');

$one = SupportDocIndex::buildFromTree(SDX_ONE, $tree('sdx_one', array('docs/zzbees.md' => sprintf($bees, 'ten'), 'docs/zzwax.md' => $wax)));
$shared_after_one = $count(SupportDocSection::SHARED);
check($one['built'] && $one['sections'] === 5, 'the first release is indexed', $one['message']);
$two = SupportDocIndex::buildFromTree(SDX_TWO, $tree('sdx_two', array('docs/zzbees.md' => sprintf($bees, 'twelve'))));
check($two['built'] && $two['sections'] === 4, 'the second counts every section it has', $two['message']);
check($count(SupportDocSection::SHARED) === $shared_after_one + 1, 'and stores a row for the one section that changed',
	($count(SupportDocSection::SHARED) - $shared_after_one) . ' rows added');
check($count(SDX_ONE) === 0 && $count(SDX_TWO) === 0, 'neither has rows of its own');
$same = array('doc', 'docs/a.md', 'A > B', 0, 'text');
$hashes = array(SupportDocSection::hashOf(...$same));
foreach (array('faq', 'docs/b.md', 'A > C', 1, 'other text') as $i => $other) {
	$hashes[] = SupportDocSection::hashOf(...array_replace($same, array($i => $other)));
}
check(count(array_unique($hashes)) === 6, 'sections of another kind, document, heading, part or text are never one row');

// ---------------------------------------------------------------------------
section('Each release reads its own wording');

check(strpos((string)$wording(SDX_ONE, 'docs/zzbees.md', 'Hive'), 'ten frames') !== false
	&& strpos((string)$wording(SDX_TWO, 'docs/zzbees.md', 'Hive'), 'twelve frames') !== false, 'a changed section, opened');
$found = function (string $release, string $words): array { return array_column(SupportDocIndex::search($release, $words), 'body'); };
check($found(SDX_ONE, 'hive frames holds') === array('The hive holds ten frames.')
	&& $found(SDX_TWO, 'hive frames holds') === array('The hive holds twelve frames.'), 'a changed section, searched');
check($found(SDX_TWO, 'zzbees honey') === array('Spin the frames.'), 'a section searched by the words of its heading');
check(count($found(SDX_ONE, 'beeswax')) === 1 && $found(SDX_TWO, 'beeswax') === array()
	&& SupportDocIndex::readSection(SDX_TWO, 'docs/zzwax.md', '') === null, 'a document one release lacks is not found from it');
$whole = (string)$wording(SDX_TWO, 'docs/zzbees.md', '');
check(preg_match('/apiary.*twelve frames.*smoker first.*Spin the frames/s', $whole) === 1,
	'a whole document reads in its own order, though its changed section is the newest row', $whole);

// ---------------------------------------------------------------------------
section('A release with rows of its own moves to shared ones');

$db->prepare('INSERT INTO sdr_doc_releases (sdr_release, sdr_source, sdr_sections, sdr_map) VALUES (?, ?, 4, ?)')
	->execute(array(SDX_OLD, SupportDocRelease::SOURCE_TREE, '- docs/zzbees.md: Zzbees'));
$own = $db->prepare('INSERT INTO sds_doc_sections (sds_release, sds_kind, sds_path, sds_heading, sds_part, sds_body, sds_search_text)
	VALUES (?, ?, ?, ?, ?, ?, ?)');
foreach (SupportDocIndex::sectionsOf('docs/zzbees.md', sprintf($bees, 'nine')) as $s) {
	$own->execute(array(SDX_OLD, SupportDocSection::KIND_DOC, 'docs/zzbees.md', $s['heading'], $s['part'], $s['body'], $s['heading'] . "\n" . $s['body']));
}
$own->execute(array(SupportDocSection::CURRENT, SupportDocSection::KIND_PAGE, 'page/zz-shared-sections', 'Public page: Zz', 0, 'Our quokka policy.', 'Our quokka policy.'));
$reads = function () use ($wording, $found): array {
	return array($wording(SDX_OLD, 'docs/zzbees.md', ''), $wording(SDX_OLD, 'docs/zzbees.md', 'Hive'),
		$found(SDX_OLD, 'hive frames holds'), $found(SDX_OLD, 'smoker'), $found(SDX_OLD, 'quokka'));
};
$before = $reads();
check(strpos((string)$before[1], 'nine frames') !== false && $before[2] === array('The hive holds nine frames.')
	&& $before[4] === array('Our quokka policy.'), 'it reads its own rows, and the rows of no release', json_encode($before));
$shared_before = $count(SupportDocSection::SHARED);
check(SupportDocIndex::shareSections(SDX_OLD) === true, 'it moves');
check($count(SDX_OLD) === 0 && $count(SupportDocSection::SHARED) === $shared_before + 1, 'its own rows are gone and one new section is shared');
check($reads() === $before, 'it reads exactly as before', json_encode($reads()));
check(SupportDocIndex::shareSections(SDX_OLD) === false, 'a release that has moved is left alone');

// ---------------------------------------------------------------------------
section('The sweep moves what is left');

$db->prepare('UPDATE sdr_doc_releases SET sdr_section_ids = NULL WHERE sdr_release = ?')->execute(array(SDX_OLD));
foreach (SupportDocIndex::sectionsOf('docs/zzbees.md', sprintf($bees, 'nine')) as $s) {
	$own->execute(array(SDX_OLD, SupportDocSection::KIND_DOC, 'docs/zzbees.md', $s['heading'], $s['part'], $s['body'], $s['heading'] . "\n" . $s['body']));
}
// Moved first, as the newest: its row was stored with other search text than its body's.
$db->prepare('INSERT INTO sdr_doc_releases (sdr_release, sdr_source, sdr_sections) VALUES (?, ?, 1)')->execute(array(SDX_BAD, SupportDocRelease::SOURCE_TREE));
$own->execute(array(SDX_BAD, SupportDocSection::KIND_DOC, 'docs/zzbees.md', 'Zzbees', 0, implode(' ', array_map(function ($i) { return 'zzw' . $i; }, range(1, 150000))), 'Zzbees'));
// A test database may hold releases of the older shape already.
$older = function () use ($db): int { return (int)$db->query('SELECT count(*) FROM sdr_doc_releases WHERE sdr_section_ids IS NULL')->fetchColumn(); };
$older_before = $older();
// The releases this node holds stand as indexed already: reading their archives is not what this pins.
$held = array_merge(array((string)LibraryFunctions::get_joinery_version()), array_slice(SupportDocIndex::heldReleases(), 0, SupportDocIndex::ARCHIVES_KEPT));
foreach (array_diff(array_unique($held), SupportDocRelease::releases()) as $version) {
	$db->prepare("INSERT INTO sdr_doc_releases (sdr_release, sdr_source, sdr_section_ids) VALUES (?, ?, '{}')")
		->execute(array($version, SupportDocRelease::SOURCE_ARCHIVE));
}
$said = implode(' ', SupportDocIndex::sweep());
check(strpos($said, 'Releases moved to shared sections: ' . ($older_before - 1) . '.') !== false, 'the sweep says so', $said);
check(strpos($said, 'Release ' . SDX_BAD . ' was not moved to shared sections: ') !== false && $count(SDX_BAD) === 1,
	'and names the one it could not move, which keeps its own row', $said);
check($count(SDX_OLD) === 0 && $wording(SDX_OLD, 'docs/zzbees.md', '') === $before[0], 'and the release still reads the same');
check($older() === 1, 'no other release has rows of its own any more');

harness_finish();
