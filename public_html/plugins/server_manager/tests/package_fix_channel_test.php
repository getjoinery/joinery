<?php
/** @joinery-test
 * name: package_fix_channel
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * The package fix channel (specs/package_fixes_automatic.md WP6-WP8): a set is
 * written, signed with a throwaway key, given a stand-in statement, and served;
 * it reads back and verifies; a byte changed is refused; a mirror serves only a
 * wide issue with a higher serial. Nothing reaches the network, the log or the
 * database: the log and the ledger are injected, and state is not saved.
 *
 * Run: php tests/run.php --only=plugins/server_manager/tests/package_fix_channel_test.php
 *
 * @version 1.1 - named test sites: the names are signed, a named mirror serves the tested set at channel/ only
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$scratch = harness_scratch_dir();
$pair = sodium_crypto_sign_keypair();
$keys = array('secret' => sodium_crypto_sign_secretkey($pair), 'public' => sodium_crypto_sign_publickey($pair));
$keys_file = $scratch . '/release_verify_keys';
file_put_contents($keys_file, base64_encode($keys['public']) . "\n");

$line = function ($source, $version, $sha) {
	return array('source' => $source, 'version' => $version, 'ubuntu_base' => preg_replace('/\+joinery\d+$/', '', $version),
		'archive' => 'joinery-fix-' . $source . '-' . $version . '-amd64.tar.xz', 'sha256' => $sha,
		'recipe_sha256' => str_repeat('c', 64), 'changelog_from' => $source . '-common', 'cves' => 'CVE-2026-115560');
};
$a = str_repeat('a', 64);
$b = str_repeat('b', 64);

section('The set: merged, written, hashed');

$tree = array('php8.5' => $line('php8.5', '8.5.4-0ubuntu1.6+joinery1', $a));
$auto = array('php8.5' => $line('php8.5', '8.5.4-0ubuntu1.6+joinery2', $b), 'openssl' => $line('openssl', '3.5.5-1ubuntu3.7+joinery1', $a));
$m = PackageFixChannel::merge($tree, $auto, array());
check(array_keys($m) === array('openssl', 'php8.5') && $m['php8.5']['version'] === '8.5.4-0ubuntu1.6+joinery2',
	'per source the higher version wins; sources from either side are kept', json_encode(array_keys($m)));
$m = PackageFixChannel::merge($tree, $auto, array('php8.5' => array('8.5.4-0ubuntu1.6+joinery2')));
check($m['php8.5']['version'] === '8.5.4-0ubuntu1.6+joinery1', 'a withdrawn version is never offered: the next one down is');
$threw = false;
try {
	PackageFixChannel::merge($tree, array('php8.5' => $line('php8.5', '8.5.4-0ubuntu1.6+joinery1', $b)), array());
} catch (Exception $e) {
	$threw = strpos($e->getMessage(), 'two different builds') !== false;
}
check($threw, 'one version with two different archives is refused, naming it');
check(PackageFixChannel::setHash($tree, array()) !== PackageFixChannel::setHash($tree, array('php8.5' => array('x')))
	&& PackageFixChannel::setHash($tree, array()) === PackageFixChannel::setHash($tree, array()),
	'the set\'s hash changes with a withdrawal and with nothing else');

section('Issued: signed, stated, served');

$site = $scratch . '/site';
mkdir($site . '/static_files/fixes', 0755, true);
$recorded = array();
$statement = function ($facts) {
	return json_encode(array('format' => 1, 'envelope' => array('payload' => base64_encode(json_encode(array('version' => $facts['version'],
		'artifacts' => array('fixes_channel' => $facts['subject']))))), 'entry' => array('log_origin' => 'test.log', 'log_index' => 7))) . "\n";
};
$opts = array('keys' => $keys, 'log' => $statement, 'record' => function ($v, $bytes) use (&$recorded) { $recorded[] = $v; },
	'save' => false, 'state' => array('serial' => 4), 'release' => '0.8.641', 'now' => strtotime('2026-11-22 12:00:00 UTC'),
	'skip_line_check' => true, 'test_sites' => array(), 'keys_file' => $keys_file);
$r = PackageFixChannel::issue($site, $tree, array(), false, $opts);
check($r['status'] === 'issued' && $r['serial'] === 5, 'issued as the next serial', json_encode($r));
check($recorded === array('0.8.641+fixes.5'), 'its statement is recorded in the ledger as the release plus the channel serial', json_encode($recorded));

// A serial whose version the ledger already holds is passed over: one version, one statement.
$spent_site = $scratch . '/site_spent';
mkdir($spent_site . '/static_files/fixes', 0755, true);
$spent_recorded = array();
$r_spent = PackageFixChannel::issue($spent_site, $tree, array(), false, array_merge($opts, array(
	'record' => function ($v, $bytes) use (&$spent_recorded) { $spent_recorded[] = $v; },
	'logged' => function ($v) { return in_array($v, array('0.8.641+fixes.5', '0.8.641+fixes.6'), true); })));
check($r_spent['status'] === 'issued' && $r_spent['serial'] === 7 && $spent_recorded === array('0.8.641+fixes.7'),
	'serials the ledger holds a statement for are passed over', json_encode(array($r_spent['status'], $r_spent['serial'], $spent_recorded)));

// A statement logged and then not recorded still spends its serial: the number is
// written down before the log is asked, where no database is needed.
$lost_site = $scratch . '/site_lost';
mkdir($lost_site . '/static_files/fixes', 0755, true);
$spent_serials = array();
$logged_versions = array();
$lost_opts = array_merge($opts, array(
	'log' => function ($facts) use ($statement, &$logged_versions) { $logged_versions[] = $facts['version']; return $statement($facts); },
	'record' => function ($v, $bytes) { throw new Exception('the ledger is away'); },
	'spend' => function ($serial) use (&$spent_serials) { $spent_serials[] = $serial; }));
$r_lost = PackageFixChannel::issue($lost_site, $tree, array(), false, $lost_opts);
check($r_lost['status'] === 'failed' && $spent_serials === array(5) && $logged_versions === array('0.8.641+fixes.5'),
	'an issue whose record fails after logging has spent its serial first', json_encode(array($r_lost['status'], $spent_serials, $logged_versions)));
$r_next = PackageFixChannel::issue($lost_site, $tree, array(), false, array_merge($opts, array(
	'state' => array('serial' => 4, 'spent' => 5), 'record' => function ($v, $bytes) use (&$logged_versions) { $logged_versions[] = 'recorded ' . $v; })));
check($r_next['status'] === 'issued' && $r_next['serial'] === 6 && in_array('recorded 0.8.641+fixes.6', $logged_versions, true),
	'the next issue takes the serial after the spent one', json_encode(array($r_next['status'], $r_next['serial'], $logged_versions)));
check(($r_next['state']['spent'] ?? null) === 6, 'an issued set records its own serial as spent', json_encode($r_next['state'] ?? null));
$dir = PackageFixChannel::dir($site);
$v = PackageFixChannel::verify($dir, $keys_file);
check($v->signed(), 'it verifies against the release key', $v->line());
$got = PackageFixChannel::read($dir);
check($got !== null && $got['serial'] === 5 && $got['wide'] === false && $got['release'] === '0.8.641'
	&& array_keys($got['lines']) === array('php8.5') && $got['withdrawn'] === array(), 'it reads back whole', json_encode($got));
check(strpos((string)file_get_contents($dir . '/RELEASE_MANIFEST'), 'RELEASE_STATEMENT') !== false, 'the manifest lists the statement');

section('Changed bytes, or a stranger\'s key, are refused');

$tampered = $scratch . '/tampered';
mkdir($tampered);
foreach (PackageFixChannel::SERVED as $f) { copy($dir . '/' . $f, $tampered . '/' . $f); }
file_put_contents($tampered . '/ACTIVE', str_replace('joinery1', 'joinery9', (string)file_get_contents($tampered . '/ACTIVE')));
check(!PackageFixChannel::verify($tampered, $keys_file)->signed(), 'an edited ACTIVE is not ours');
$other = sodium_crypto_sign_keypair();
file_put_contents($scratch . '/other_keys', base64_encode(sodium_crypto_sign_publickey($other)) . "\n");
check(!PackageFixChannel::verify($dir, $scratch . '/other_keys')->signed(), 'nor is one checked against keys that did not sign it');

section('What the web user changed in the served set is not signed next');

// static_files/ is the web user's: root believes what is served there only when it is a set we issued.
$edited = $scratch . '/site_edited';
mkdir($edited . '/static_files/fixes', 0755, true);
PackageFixChannel::issue($edited, $tree, array(), true, $opts);
$edited_dir = PackageFixChannel::dir($edited);
check((PackageFixChannel::served($edited_dir, $keys_file)['serial'] ?? null) === 5, 'a set we issued is read as served');
file_put_contents($edited_dir . '/WITHDRAWN', "openssl 3.5.5-1ubuntu3.7+joinery1\n");
file_put_contents($edited_dir . '/CHANNEL', str_replace('serial=5', 'serial=900', (string)file_get_contents($edited_dir . '/CHANNEL')));
check(PackageFixChannel::served($edited_dir, $keys_file) === null && (PackageFixChannel::read($edited_dir)['serial'] ?? null) === 900,
	'an edited one is not ours, though it still reads');
$r = PackageFixChannel::issue($edited, $tree, array(), true, array('state' => array('serial' => 5)) + $opts);
$got = PackageFixChannel::read($edited_dir);
check($r['serial'] === 6 && $got['withdrawn'] === array(), 'the next set takes neither its withdrawal nor its serial', json_encode($got));
check(strpos($r['message'], 'before it was not a set this server issued') !== false, 'and the run says what it found there', $r['message']);
$record = $r['state'];
file_put_contents($edited_dir . '/WITHDRAWN', "openssl 3.5.5-1ubuntu3.7+joinery1\n");
$r = PackageFixChannel::issue($edited, $tree, array(), true, array('state' => array()) + $opts);
check($r['status'] === 'failed' && strpos($r['message'], 'is gone, so which builds were withdrawn is not known') !== false,
	'with the record gone as well nothing is issued, and it says what to do', $r['message']);
$r = PackageFixChannel::issue($edited, $tree, array(), true, array('state' => array('serial' => 5, 'withdrawn' => array('php8.5' => array('8.5.4-0ubuntu1.6+joinery2')))) + $opts);
check((PackageFixChannel::read($edited_dir)['withdrawn']['php8.5'] ?? null) === array('8.5.4-0ubuntu1.6+joinery2') && $r['state']['withdrawn'] === array('php8.5' => array('8.5.4-0ubuntu1.6+joinery2')),
	'a withdrawal in the record is carried though the served set lost it', $r['message']);
check($record['last_wide'] === array('release' => $record['release'], 'test_sites' => array()), 'the record holds the last set every machine was sent', json_encode($record));
$r = PackageFixChannel::issue($edited, $tree, array(), false, array('state' => array('last_wide' => array('release' => '0.8.1', 'test_sites' => array())) + $record) + $opts);
check($r['status'] === 'issued' && $r['state']['last_wide']['release'] === '0.8.1', 'which a set for the test machines leaves as it was', $r['message']);
$seen = array();
$r = PackageFixChannel::issue($edited, $tree, array(), true, array('state' => array('serial' => 7),
	'log' => function ($facts) use ($statement, $edited, &$seen) { $seen = glob($edited . '/static_files/fixes/{,.}*', GLOB_BRACE); return $statement($facts); }) + $opts);
check($r['status'] === 'issued' && array_values(array_diff(array_map('basename', $seen), array('.', '..', 'channel', 'channel-wide'))) === array(),
	'the set being signed is put together outside the served folder', json_encode($seen));

section('A withdrawal is carried and read');

$r = PackageFixChannel::issue($site, array(), array('php8.5' => array('8.5.4-0ubuntu1.6+joinery1')), true,
	array('state' => array('serial' => 5)) + $opts);
$got = PackageFixChannel::read($dir);
check($r['status'] === 'issued' && $got['serial'] === 6 && $got['wide'] === true && $got['withdrawn'] === array('php8.5' => array('8.5.4-0ubuntu1.6+joinery1')),
	'a wide issue carries the withdrawn build', json_encode($got));

section('A mirror serves only a wide issue with a higher serial');

$upstream_site = $site;
$mirror_site = $scratch . '/mirror';
mkdir($mirror_site . '/static_files/fixes', 0755, true);
$fetcher = function ($url, $dest) use ($upstream_site) {
	$rel = substr($url, strlen('https://up.example'));
	$src = $upstream_site . $rel;
	if (!is_file($src)) { throw new Exception('404 ' . $rel); }
	copy($src, $dest);
};
$mopts = array('upstream' => 'https://up.example', 'fetcher' => $fetcher, 'keys_file' => $scratch . '/release_verify_keys',
	'self' => 'https://mirror.example.com');
// Upstream now: serial 6, wide, no lines (a withdrawal only): nothing to fetch beyond the channel.
$r = PackageFixChannel::mirror($mirror_site, $mopts);
check($r['status'] === 'mirrored', 'a wide issue is mirrored', $r['message']);
check((PackageFixChannel::read(PackageFixChannel::dir($mirror_site))['serial'] ?? null) === 6, 'and served as it was signed');
$r = PackageFixChannel::mirror($mirror_site, $mopts);
check($r['status'] === 'skipped', 'the same serial again: nothing to do', $r['message']);
// Upstream issues serial 7 to its test machines first.
PackageFixChannel::issue($site, array(), array(), false, array('state' => array('serial' => 6)) + $opts);
$r = PackageFixChannel::mirror($mirror_site, $mopts);
check($r['status'] === 'skipped' && (PackageFixChannel::read(PackageFixChannel::dir($mirror_site))['serial'] ?? null) === 6,
	'a test-first issue is not mirrored; the wide one stays served', $r['message']);
check((PackageFixChannel::read(PackageFixChannel::wideDir($site))['serial'] ?? null) === 6 && (PackageFixChannel::read($dir)['serial'] ?? null) === 7,
	'upstream serves the test-first set in channel/ and keeps the last wide one in channel-wide/ (reviewer2 B18)');
// A lower serial than the one served (an old channel replayed) is never taken:
// one signed earlier, served now from another upstream.
$old_site = $scratch . '/old';
mkdir($old_site . '/static_files/fixes', 0755, true);
PackageFixChannel::issue($old_site, array(), array(), true, array('state' => array('serial' => 2)) + $opts);
$upstream_site = $old_site;
$fetcher = function ($url, $dest) use (&$upstream_site) {
	$src = $upstream_site . substr($url, strlen('https://up.example'));
	if (!is_file($src)) { throw new Exception('404'); }
	copy($src, $dest);
};
$mopts['fetcher'] = $fetcher;
$r = PackageFixChannel::mirror($mirror_site, $mopts);
check($r['status'] === 'skipped' && (PackageFixChannel::read(PackageFixChannel::dir($mirror_site))['serial'] ?? null) === 6,
	'a lower serial is never served over a higher one', $r['message']);

section('reviewer2 B18: a withdrawal issued wide, then a test-first set, still reaches the mirror');

$b18 = $scratch . '/b18up';
$b18m = $scratch . '/b18mirror';
mkdir($b18 . '/static_files/fixes', 0755, true);
mkdir($b18m . '/static_files/fixes', 0755, true);
PackageFixChannel::issue($b18, array(), array('php8.5' => array('8.5.4-0ubuntu1.6+joinery9')), true, array('state' => array()) + $opts);
PackageFixChannel::issue($b18, array(), array('php8.5' => array('8.5.4-0ubuntu1.6+joinery9')), false, array('state' => array()) + $opts);
$upstream_site = $b18;
$r = PackageFixChannel::mirror($b18m, $mopts);
$got = PackageFixChannel::read(PackageFixChannel::dir($b18m));
check($r['status'] === 'mirrored' && ($got['withdrawn']['php8.5'] ?? null) === array('8.5.4-0ubuntu1.6+joinery9') && $got['wide'] === true,
	'the mirror serves the wide set with the withdrawal', $r['message']);
check((PackageFixChannel::read(PackageFixChannel::wideDir($b18m))['serial'] ?? null) === $got['serial'], 'and passes it on at channel-wide/ too');

section('The serial and the withdrawals follow what is served, not only the record');

$r = PackageFixChannel::issue($site, array(), array(), true, array('state' => array()) + $opts);
check($r['status'] === 'issued' && $r['serial'] === 8, 'a lost record still issues above the served serial (7)', json_encode($r['serial'] ?? null));
$got = PackageFixChannel::read($dir);
check(($got['withdrawn']['php8.5'] ?? null) === array('8.5.4-0ubuntu1.6+joinery1'), 'and a withdrawal once served is carried again', json_encode($got['withdrawn'] ?? null));
$r = PackageFixChannel::issue($site, array('php8.5' => $line('php8.5', '8.5.4-0ubuntu1.6+joinery1', $a)), array(), true, array('state' => array()) + $opts);
check(!isset(PackageFixChannel::read($dir)['lines']['php8.5']), 'a withdrawn build is never offered again, even when the caller asks');

section('Every line is checked before it is signed');

$static = $site . '/static_files/fixes';
$good = $line('php8.5', '8.5.4-0ubuntu1.6+joinery3', $a);
file_put_contents($static . '/' . $good['archive'], 'bytes');
$good['sha256'] = hash('sha256', 'bytes');
check(PackageFixChannel::lineRefusal($good, $static) === '', 'a whole line whose archive is served with its hash may be signed');
check(strpos(PackageFixChannel::lineRefusal(array('sha256' => str_repeat('0', 64)) + $good, $static), 'not served with that hash') !== false,
	'a hash the served archive does not have is refused');
check(strpos(PackageFixChannel::lineRefusal(array('archive' => '../../etc/passwd') + $good, $static), 'archive') !== false, 'an archive name that leaves static_files is refused');
check(strpos(PackageFixChannel::lineRefusal(array('cves' => 'CVE-2026-1 ; rm') + $good, $static), 'cves') !== false, 'a field not in its shape is refused');
$o = $opts; unset($o['skip_line_check']);
$r = PackageFixChannel::issue($site, array('php8.5' => array('sha256' => str_repeat('0', 64)) + $good), array(), true, array('state' => array()) + $o);
check($r['status'] === 'failed' && strpos($r['message'], 'refusing to sign the set') !== false, 'issue refuses to sign such a set', $r['message']);

section('Named test sites: the publisher names who takes a set while it is tested');

$names_file = $scratch . '/test-sites';
check(PackageFixChannel::testSites($names_file) === array(), 'no file names nobody');
file_put_contents($names_file, "# tried here first\nhttps://Mirror.Example.com/\n\nb.example.org\nmirror.example.com\n");
check(PackageFixChannel::testSites($names_file) === array('b.example.org', 'mirror.example.com'), 'hosts, one per line, lower case, each once, sorted');
file_put_contents($names_file, "mirror.example.com\nnot a host\n");
$threw = '';
try { PackageFixChannel::testSites($names_file); } catch (Exception $e) { $threw = $e->getMessage(); }
check(strpos($threw, 'not a site\'s host name') !== false, 'a line that is not a host stops the read, so a half-read file never names fewer sites', $threw);

$nup = $scratch . '/namedup';
$nm = $scratch . '/namedmirror';
$other = $scratch . '/othermirror';
foreach (array($nup, $nm, $other) as $d) { mkdir($d . '/static_files/fixes', 0755, true); }
$named = array('test_sites' => array('mirror.example.com'), 'state' => array()) + $opts;
$upstream_site = $nup;
$r = PackageFixChannel::issue($nup, array(), array(), true, $named);
$up = PackageFixChannel::read(PackageFixChannel::dir($nup));
check($r['status'] === 'issued' && $up['test_sites'] === array('mirror.example.com')
	&& PackageFixChannel::verify(PackageFixChannel::dir($nup), $keys_file, array('fresh' => false))->signed(),
	'an issue carries the names in CHANNEL, under the signature', json_encode($up['test_sites'] ?? null));
check(PackageFixChannel::read($dir)['test_sites'] === array() && strpos((string)file_get_contents($dir . '/CHANNEL'), 'testsites') === false,
	'with no name the CHANNEL is as it always was');
$r = PackageFixChannel::issue($nup, array(), array(), false, array('test_sites' => array('not a host')) + $named);
check($r['status'] === 'failed' && strpos($r['message'], 'not a host name') !== false, 'a name that is not a host is never signed', $r['message']);
$wide_serial = $up['serial'];
PackageFixChannel::mirror($nm, $mopts);
PackageFixChannel::mirror($other, array('self' => 'other.example.com') + $mopts);
// Upstream issues a set to its test machines first.
$r = PackageFixChannel::issue($nup, array(), array('openssl' => array('3.5.5-1ubuntu3.7+joinery4')), false, $named);
$test_serial = $r['serial'];
$r = PackageFixChannel::mirror($nm, $mopts);
$got = PackageFixChannel::read(PackageFixChannel::dir($nm));
check($r['status'] === 'mirrored' && $got['serial'] === $test_serial && $got['wide'] === false,
	'the named site serves the set being tested, to itself and the machines that fetch from it', $r['message']);
check((PackageFixChannel::read(PackageFixChannel::wideDir($nm))['serial'] ?? null) === $wide_serial,
	'  and still passes on only the set every machine has (channel-wide/)');
check(PackageFixChannel::verify(PackageFixChannel::dir($nm), $keys_file, array('fresh' => false))->signed(), '  served as it was signed');
$r = PackageFixChannel::mirror($nm, $mopts);
check($r['status'] === 'skipped' && PackageFixChannel::read(PackageFixChannel::dir($nm))['serial'] === $test_serial, '  the same set again: nothing to do', $r['message']);
$r = PackageFixChannel::mirror($other, array('self' => 'other.example.com') + $mopts);
check($r['status'] === 'skipped' && PackageFixChannel::read(PackageFixChannel::dir($other))['serial'] === $wide_serial,
	'a site that is not named never serves it (reviewer2 B20, B29 stand)', $r['message']);
// A site that is not named asks upstream for CHANNEL and nothing more, and
// a channel/ that cannot be fetched is no failure of its own (reviewer2 R1).
$asked = array();
$counting = function ($url, $dest) use ($nup, &$asked) {
	$rel = substr($url, strlen('https://up.example'));
	$asked[] = $rel;
	if (!is_file($nup . $rel)) { throw new Exception('404 ' . $rel); }
	copy($nup . $rel, $dest);
};
$r = PackageFixChannel::mirror($other, array('self' => 'other.example.com', 'fetcher' => $counting) + $mopts);
$tested_asks = array_values(array_filter($asked, function ($rel) { return strpos($rel, '/fixes/channel/') !== false; }));
check($tested_asks === array('/static_files/fixes/channel/CHANNEL'), '  and it fetches only CHANNEL from upstream\'s channel/', json_encode($tested_asks));
$no_channel = function ($url, $dest) use ($nup) {
	$rel = substr($url, strlen('https://up.example'));
	if (strpos($rel, '/fixes/channel/') !== false) { throw new Exception('404 ' . $rel); }
	copy($nup . $rel, $dest);
};
$r = PackageFixChannel::mirror($other, array('self' => 'other.example.com', 'fetcher' => $no_channel) + $mopts);
check($r['status'] === 'skipped', '  with upstream\'s channel/ unreachable its run is what it always was, not a failure', $r['status'] . ': ' . $r['message']);
$r = PackageFixChannel::mirror($nm, array('fetcher' => $no_channel) + $mopts);
check($r['status'] === 'failed' && strpos($r['message'], 'the set being tested was not taken') !== false,
	'  the named site, which serves a set naming it, says when it could not ask', $r['message']);
// A set that is not ours, offered as upstream's test set, is refused and said.
$forged = $scratch . '/forged';
mkdir($forged . '/static_files/fixes', 0755, true);
$pair2 = sodium_crypto_sign_keypair();
PackageFixChannel::issue($forged, array(), array(), false, array('keys' => array('secret' => sodium_crypto_sign_secretkey($pair2),
	'public' => sodium_crypto_sign_publickey($pair2)), 'state' => array('serial' => 90)) + $named);
$fresh = $scratch . '/freshmirror';
mkdir($fresh . '/static_files/fixes', 0755, true);
$upstream_site = $nup;
PackageFixChannel::mirror($fresh, $mopts);
$split = function ($url, $dest) use ($nup, $forged) {
	$rel = substr($url, strlen('https://up.example'));
	$src = (strpos($rel, '/channel-wide/') !== false ? $nup : $forged) . $rel;
	if (!is_file($src)) { throw new Exception('404 ' . $rel); }
	copy($src, $dest);
};
$had = PackageFixChannel::read(PackageFixChannel::dir($fresh))['serial'];
$r = PackageFixChannel::mirror($fresh, array('fetcher' => $split) + $mopts);
check($r['status'] === 'failed' && strpos($r['message'], 'not one we issued') !== false && PackageFixChannel::read(PackageFixChannel::dir($fresh))['serial'] === $had,
	'a set for the test machines signed by a stranger is refused, and what is served stays', $r['message']);
// The soak ends: the same set goes to every machine, and the named site serves it at both paths.
$r = PackageFixChannel::issue($nup, array(), array('openssl' => array('3.5.5-1ubuntu3.7+joinery4')), true, $named);
$r = PackageFixChannel::mirror($nm, $mopts);
check($r['status'] === 'mirrored' && PackageFixChannel::read(PackageFixChannel::dir($nm))['wide'] === true
	&& PackageFixChannel::read(PackageFixChannel::wideDir($nm))['serial'] === PackageFixChannel::read(PackageFixChannel::dir($nm))['serial'],
	'once the set goes to every machine the named site serves it at both paths', $r['message']);
// The set every machine has is owed at channel-wide/ even when a later tested set is already served.
$late = $scratch . '/latemirror';
mkdir($late . '/static_files/fixes', 0755, true);
$r = PackageFixChannel::issue($nup, array(), array('openssl' => array('3.5.5-1ubuntu3.7+joinery4', '3.5.5-1ubuntu3.7+joinery5')), false, $named);
$wide_only = function ($url, $dest) use ($nup) {
	$rel = substr($url, strlen('https://up.example'));
	if (strpos($rel, '/channel-wide/') !== false) { throw new Exception('timeout ' . $rel); }
	copy($nup . $rel, $dest);
};
$r = PackageFixChannel::mirror($late, array('fetcher' => $wide_only) + $mopts);
check($r['status'] === 'failed' && PackageFixChannel::read(PackageFixChannel::dir($late))['wide'] === false && !is_dir(PackageFixChannel::wideDir($late)),
	'a run that reached only the tested set serves it and says the other was not mirrored', $r['message']);
$r = PackageFixChannel::mirror($late, $mopts);
check($r['status'] === 'mirrored' && PackageFixChannel::read(PackageFixChannel::wideDir($late))['wide'] === true
	&& PackageFixChannel::read(PackageFixChannel::dir($late))['wide'] === false,
	'  the next run puts the set every machine has at channel-wide/ and leaves the tested one served', $r['message']);

harness_finish();
