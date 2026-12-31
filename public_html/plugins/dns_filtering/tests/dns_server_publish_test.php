<?php
/** @joinery-test
 * name: dns_server_publish
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * timeout: 60
 * covers: [public_html/plugins/dns_filtering/provisioning/dns_server_update.sh, public_html/plugins/dns_filtering/provisioning/scrolldaddy-dns.service]
 *
 * A DNS server takes its two programs, the DNS program and its Caddy, from the
 * released dns_filtering package (specs/dns_servers_update_themselves.md WP2).
 * DnsServerPublisher and DnsCaddyPublisher build them at publish time. What is
 * checked here:
 *
 *   1. The publishers and the updater agree on where each file is (two
 *      languages, no shared constant).
 *   2. Publish, the release statement and the verifier reach both programs.
 *   3. A change in one of the DNS program's own packages, which sit in folders
 *      under its source, is a change of the program.
 *   4. The versions the program and its settings file say agree with what reads
 *      them.
 *   5. When this tree has the binaries, they are usable and stamped with the
 *      source beside them.
 *
 * The build itself is GoBinaryPublisher's (relay_sealer_publish). Nothing here
 * compiles anything.
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$provisioning = PathHelper::getIncludePath('plugins/dns_filtering/provisioning');
$updater = (string)@file_get_contents($provisioning . '/dns_server_update.sh');
$programs = array(
	'DnsServerPublisher' => array('dns-server', 'dns-server-bin', 'scrolldaddy-dns'),
	'DnsCaddyPublisher'  => array('caddy', 'caddy-bin', 'scrolldaddy-caddy'),
);

section('The publishers and the updater agree on the files');
check($updater !== '', 'dns_server_update.sh is readable');
foreach ($programs as $publisher => list($source, $bin, $binary)) {
	check($publisher::SOURCE_SUBDIR === 'public_html/plugins/dns_filtering/provisioning/' . $source
		&& is_file($provisioning . '/' . $source . '/main.go') && is_file($provisioning . '/' . $source . '/go.sum'),
		$publisher . ' builds provisioning/' . $source);
	check($publisher::BIN_SUBDIR === 'public_html/plugins/dns_filtering/provisioning/' . $bin && $publisher::BINARY === $binary,
		'  into provisioning/' . $bin . ' as ' . $binary . '-<uname -m>');
	check(strpos($updater, '${PKG}/provisioning/' . $bin . '/' . $binary . '-$(uname -m)') !== false,
		'  and the updater takes it from there');
	check(array_keys($publisher::ARCHES) === array('x86_64'), '  for x86_64, which every DNS server is');
}
foreach (array('scrolldaddy-dns.service', 'scrolldaddy.env.example', 'dns.json.example') as $file) {
	check(is_file($provisioning . '/' . $file) && strpos($updater, '${PKG}/provisioning/' . $file) !== false,
		'The updater takes ' . $file . ' from the package too');
}

section('Publish, the statement and the verifier reach them');
$publishers = GoBinaryPublisher::pluginPublishers();
foreach ($programs as $publisher => list($source, $bin, $binary)) {
	check(in_array($publisher, $publishers, true), $publisher . ' is a plugin Go program publish builds', json_encode($publishers));
	check(in_array($publisher::SOURCE_SUBDIR . '/', ReleaseCommit::JOINERY_HELD_DIRS, true),
		'  its source is held: an uncommitted change there refuses a publish');
	check(ReleaseCommit::joineryFileShips($publisher::BIN_SUBDIR . '/' . $binary . '-x86_64', array()),
		'  a built binary ships though git ignores it');
	check($publisher::artifactName('x86_64') === $binary . '/x86_64', '  the statement names it ' . $binary . '/x86_64');
	check(!PackageSignature::excluded('provisioning/' . $bin . '/' . $binary . '-x86_64'), '  and the package\'s signed list names it');
}

section('A change in a package of its own is a change of the program');
$copy = harness_scratch_dir('dns_server_publish');
mkdir($copy . '/internal/a', 0755, true);
file_put_contents($copy . '/main.go', "package main\n");
file_put_contents($copy . '/go.mod', "module x\n");
file_put_contents($copy . '/internal/a/a.go', "package a\n");
$first = GoBinaryPublisher::sourceHash($copy);
file_put_contents($copy . '/internal/a/a_test.go', "package a\n");
file_put_contents($copy . '/notes.txt', "x\n");
check(GoBinaryPublisher::sourceHash($copy) === $first, 'A test and a note change nothing');
file_put_contents($copy . '/internal/a/a.go', "package a // changed\n");
$second = GoBinaryPublisher::sourceHash($copy);
check($second !== $first, 'An edit in a folder below does');
mkdir($copy . '/internal/b');
rename($copy . '/internal/a/a.go', $copy . '/internal/b/a.go');
check(GoBinaryPublisher::sourceHash($copy) !== $second, 'And so does the same file in another folder');
check(GoBinaryPublisher::sourceHash($copy . '/nothing-here') === hash('sha256', ''), 'A source that is not there is an empty one');

section('What the program says and what reads it');
$main = (string)file_get_contents($provisioning . '/dns-server/main.go');
check(preg_match('/^const version = "(\d+\.\d+\.\d+)"$/m', $main, $m) === 1, 'The program\'s version is written in main.go, three numbers', $m[1] ?? '');
check(strpos($main, 'fmt.Printf("scrolldaddy-dns %s\n", version)') !== false && strpos($updater, "'s/^scrolldaddy-dns ") !== false,
	'  and --version says it after the name, which the updater reads');
$handler = (string)file_get_contents($provisioning . '/dns-server/internal/doh/handler.go');
check(strpos($handler, '"/var/lib/scrolldaddy-update/update.json"') !== false
	&& strpos($updater, 'STATE="${TROOT}/var/lib/scrolldaddy-update"') !== false && strpos($updater, 'RECORD="${STATE}/update.json"') !== false,
	'The updater\'s record is the file the program passes on in /health');
$unit = (string)file_get_contents($provisioning . '/scrolldaddy-dns.service');
check(strpos($unit, "\nExecStart=/usr/local/bin/scrolldaddy-dns\n") !== false && strpos($updater, 'DNS_BIN="${TROOT}/usr/local/bin/scrolldaddy-dns"') !== false,
	'The service runs the program the updater swaps');
check(strpos($unit, "\nEnvironmentFile=/etc/scrolldaddy/scrolldaddy.env\n") !== false && strpos($unit, "\nUser=scrolldaddy\n") !== false
	&& strpos($unit, "\nStateDirectory=scrolldaddy\n") !== false, '  with the settings, user and state folder the updater tries a new one with');

section('This tree, as it stands');
foreach ($programs as $publisher => list($source, $bin, $binary)) {
	$dir = $provisioning . '/' . $bin;
	if (is_dir($dir) && is_file($dir . '/' . $publisher::STAMP_FILE)) {
		check($publisher::binariesPresent($dir) === null, $binary . ': the binary in this tree is usable', (string)$publisher::binariesPresent($dir));
		check($publisher::readStamp($dir) === $publisher::sourceHash($provisioning . '/' . $source), '  and carries the stamp of the source beside it');
	} else {
		check(true, $binary . ': no published binary in this working copy yet (a publish makes it)');
	}
}

harness_finish();
