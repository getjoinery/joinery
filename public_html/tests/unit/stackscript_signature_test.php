<?php
/** @joinery-test
 * name: stackscript_signature
 * tier: safe
 * env: any
 * needs: []
 * covers: [maintenance_scripts/install_tools/linode_stackscript_wrapper.sh, public_html/includes/PackageSignature.php]
 *
 * The StackScript pasted at Linode runs what the download server hands it as
 * root, so it first checks that the release is exactly one we signed. Its own
 * text is run here, with a key made here, against releases signed the way the
 * publisher signs them: the genuine one is handed on to, and nothing in any
 * other is run. Each case is put to PackageSignature too, whose rule the
 * script follows, but for one thing the script adds: a release that is ours and
 * older than the script allows is refused, since it could be handed out for what
 * has been fixed since.
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$lab = harness_scratch_dir('stackscript_signature');
$script = PathHelper::getSiteRoot() . '/maintenance_scripts/install_tools/linode_stackscript_wrapper.sh';
$text = (string)@file_get_contents($script);
$pair = sodium_crypto_sign_keypair();
$ours = array('secret' => sodium_crypto_sign_secretkey($pair), 'public' => sodium_crypto_sign_publickey($pair));
$pair = sodium_crypto_sign_keypair();
$other = array('secret' => sodium_crypto_sign_secretkey($pair), 'public' => sodium_crypto_sign_publickey($pair));
$pub = base64_encode($ours['public']);

section('The script can be run here');

// Its key, its folder on the server and its log become the lab's; the rest is
// the text as it is pasted. apt-get and curl are stand-ins on the PATH.
$bin = $lab . '/bin';
mkdir($bin);
file_put_contents($bin . '/apt-get', "#!/bin/sh\nexit 0\n");
file_put_contents($bin . '/curl', "#!/bin/sh\nwhile [ \$# -gt 0 ]; do [ \"\$1\" = -o ] && out=\"\$2\"; shift; done\ncp " . escapeshellarg($lab . '/served.tar.gz') . " \"\$out\"\n");
chmod($bin . '/apt-get', 0755);
chmod($bin . '/curl', 0755);
$swap = function (string $what, string $with) use (&$text) {
	$text = str_replace($what, $with, $text, $times);
	check($times === 1, 'the script holds, once: ' . $what, $times . ' times');
};
preg_match('/^RELEASE_KEYS="[^"]+"$/m', $text, $m);
$swap($m[0] ?? 'RELEASE_KEYS=', 'RELEASE_KEYS="${TEST_KEYS:?}"');
preg_match('/^OLDEST_RELEASE="(\d+\.\d+\.\d+)"$/m', $text, $m);
$oldest = $m[1] ?? '';
$swap('OLDEST_RELEASE="' . $oldest . '"', 'OLDEST_RELEASE="0.8.808"');
$tree_version = trim((string)@file_get_contents(PathHelper::getIncludePath('VERSION')));
check($oldest !== '' && version_compare($oldest, $tree_version, '<='),
	'the oldest release it installs is not above the release of this tree, or every install would stop', $oldest . ' / ' . $tree_version);
$swap('WORKDIR="/opt/joinery-install"', 'WORKDIR=' . escapeshellarg($lab . '/work'));
$swap('/var/log/stackscript.log', $lab . '/stackscript.log');
file_put_contents($lab . '/stackscript.sh', $text);

/**
 * A release signed by $keys, then changed by $after($dir), put to the script.
 * Returns [whether its handoff ran, the script's exit code, what it said, PackageSignature's verdict].
 */
$try = function (?array $keys, ?callable $after = null, ?string $trusted = null, ?string $version = "0.8.820\n") use ($lab, $bin, $pub) {
	$dir = $lab . '/release';
	exec('rm -rf ' . escapeshellarg($dir) . ' ' . escapeshellarg($lab . '/ran'));
	mkdir($dir . '/maintenance_scripts/install_tools', 0755, true);
	mkdir($dir . '/public_html/plugins', 0755, true);
	mkdir($dir . '/public_html/theme', 0755, true);
	mkdir($dir . '/config', 0755, true);
	$tools = $dir . '/maintenance_scripts/install_tools';
	file_put_contents($tools . '/linode_stackscript.sh', "#!/bin/bash\necho \"mail=\${JOINERY_MAIL_API_KEY}\" > " . escapeshellarg($lab . '/ran') . "\n");
	file_put_contents($tools . '/default_Globalvars_site.php', "<?php // template\n");
	file_put_contents($dir . '/public_html/serve.php', "<?php // serve\n");
	file_put_contents($dir . '/public_html/a file with spaces.txt', "x\n");
	if ($version !== null) {
		file_put_contents($dir . '/public_html/VERSION', $version);
	}
	if ($keys !== null) {
		TreeManifestPublisher::write($dir, $dir, $keys);
	}
	copy($tools . '/default_Globalvars_site.php', $dir . '/config/default_Globalvars_site.php');
	if ($after !== null) {
		$after($dir);
	}
	exec('tar czf ' . escapeshellarg($lab . '/served.tar.gz') . ' -C ' . escapeshellarg($dir) . ' . 2>&1', $said, $rc);
	if ($rc !== 0) {
		throw new Exception('tar: ' . implode(' ', $said));
	}
	$trusted = $trusted ?? $pub;
	$said = array();
	exec('env PATH=' . escapeshellarg($bin . ':/usr/bin:/bin') . ' TEST_KEYS=' . escapeshellarg($trusted)
		. ' JOINERY_MAIL_API_KEY_PASSWORD=k1 bash ' . escapeshellarg($lab . '/stackscript.sh') . ' 2>&1', $said, $rc);
	file_put_contents($lab . '/keys', str_replace(' ', "\n", $trusted) . "\n");
	$verdict = PackageSignature::verify($dir, $lab . '/keys', array('fresh' => true));
	return array(is_file($lab . '/ran'), $rc, implode("\n", $said), $verdict);
};

section('A release we signed is handed on to');

list($ran, $rc, $said, $verdict) = $try($ours);
check($ran && $rc === 0, 'the genuine release passes and its install script runs', $said);
check(trim((string)@file_get_contents($lab . '/ran')) === 'mail=k1', 'with the form\'s fields handed over');
check($verdict->signed(), 'PackageSignature says the same', $verdict->line());
list($ran, , $said, $verdict) = $try($other, null, $pub . ' ' . base64_encode($other['public']));
check($ran && $verdict->signed(), 'while two keys are listed, a release by the second passes', $said . ' / ' . $verdict->line());
list($ran, , $said, $verdict) = $try($ours, function ($dir) { unlink($dir . '/config/default_Globalvars_site.php'); rmdir($dir . '/config'); });
check($ran && $verdict->signed(), 'the config template may be absent', $said . ' / ' . $verdict->line());

section('Nothing in any other release is run');

$handoff = '/maintenance_scripts/install_tools/linode_stackscript.sh';
$cases = array(
	'no signature at all' => array(null, null, 'no signature'),
	'signed by another key' => array($other, null, 'not by a key of ours'),
	'a changed install script' => array($ours, function ($dir) use ($handoff) { file_put_contents($dir . $handoff, "\ntouch /dev/null\n", FILE_APPEND); }, 'changed or is missing'),
	'a changed page' => array($ours, function ($dir) { file_put_contents($dir . '/public_html/serve.php', "<?php // other\n"); }, 'changed or is missing'),
	'a listed file missing' => array($ours, function ($dir) { unlink($dir . '/public_html/serve.php'); }, 'changed or is missing'),
	'a file added' => array($ours, function ($dir) { file_put_contents($dir . '/public_html/extra.php', '<?php'); }, 'not in the signed list'),
	'a file added on a path no list names' => array($ours, function ($dir) { file_put_contents($dir . '/config/Globalvars_site.php', '<?php'); }, 'not in the signed list'),
	'a file added under the list\'s own name, in a folder' => array($ours, function ($dir) { file_put_contents($dir . '/public_html/RELEASE_MANIFEST', 'x'); }, 'not in the signed list'),
	'a file whose name holds the list\'s name on two lines' => array($ours, function ($dir) { file_put_contents($dir . "/RELEASE_MANIFEST\nRELEASE_MANIFEST.sig", 'x'); }, 'not in the signed list'),
	'a line added to the list' => array($ours, function ($dir) { file_put_contents($dir . '/RELEASE_MANIFEST', str_repeat('0', 64) . "  x\n", FILE_APPEND); }, 'not by a key of ours'),
	'another config template' => array($ours, function ($dir) { file_put_contents($dir . '/config/default_Globalvars_site.php', '<?php // other'); }, 'config template'),
	'a link in place of a listed file' => array($ours, function ($dir) {
		rename($dir . '/public_html/serve.php', $dir . '/../same.php');
		symlink($dir . '/../same.php', $dir . '/public_html/serve.php');
	}, 'neither a file nor a folder'),
	'a signature that is not one' => array($ours, function ($dir) { file_put_contents($dir . '/RELEASE_MANIFEST.sig', "!!\n"); }, 'no signature'),
	'an empty list and signature' => array($ours, function ($dir) { file_put_contents($dir . '/RELEASE_MANIFEST', ''); file_put_contents($dir . '/RELEASE_MANIFEST.sig', ''); }, 'not by a key of ours'),
);
foreach ($cases as $what => $case) {
	list($ran, $rc, $said, $verdict) = $try($case[0], $case[1]);
	check(!$ran && $rc !== 0 && strpos($said, 'did not pass the signature check') !== false && strpos($said, $case[2]) !== false,
		$what . ': the install stops, and says why', $said);
	check(!$verdict->signed(), $what . ': PackageSignature refuses it too', $verdict->line());
}

section('A release of ours that is too old');

// The oldest allowed is 0.8.808 here. Numbers are compared as numbers: 0.8.99
// is older than 0.8.808, and 0.8.1000 is not.
foreach (array('0.8.807', '0.8.99', '0.7.900') as $old) {
	list($ran, $rc, $said, $verdict) = $try($ours, null, null, $old . "\n");
	check(!$ran && $rc !== 0 && strpos($said, 'it is release ' . $old) !== false && strpos($said, '0.8.808') !== false,
		$old . ' is refused, and the log says which is the oldest', $said);
	check($verdict->signed(), $old . ' is refused for its age alone: it is signed', $verdict->line());
}
foreach (array('0.8.808', '0.8.1000', '0.10.0', '1.0.0') as $new) {
	list($ran, , $said) = $try($ours, null, null, $new . "\n");
	check($ran, $new . ' passes', $said);
}
foreach (array('no number' => null, 'an empty one' => '', 'words' => "latest\n", 'two' => "0.8.820\n0.8.1\n") as $what => $version) {
	list($ran, $rc, $said) = $try($ours, null, null, $version);
	check(!$ran && $rc !== 0 && strpos($said, 'which release it is') !== false, 'a release that gives ' . $what . ' is refused', $said);
}

section('The check that cannot be made is a refusal');

file_put_contents($bin . '/find', "#!/bin/sh\ncase \"$*\" in *-quit) exit 1;; esac\nexec /usr/bin/find \"$@\"\n");
chmod($bin . '/find', 0755);
list($ran, $rc, $said) = $try($ours);
check(!$ran && $rc !== 0, 'a search for links that fails is not a search that found none', $said);
unlink($bin . '/find');

// A disk that fills up while the two lists are written leaves both short or
// empty, and two empty lists are the same.
file_put_contents($bin . '/sort', "#!/bin/sh\ncat > /dev/null\nexit 1\n");
chmod($bin . '/sort', 0755);
list($ran, $rc, $said) = $try($ours, function ($dir) { file_put_contents($dir . '/public_html/extra.php', '<?php'); });
check(!$ran && $rc !== 0, 'lists that could not be written are not two equal lists', $said);
unlink($bin . '/sort');
file_put_contents($bin . '/openssl', "#!/bin/sh\nexit 127\n");
chmod($bin . '/openssl', 0755);
list($ran, $rc, $said) = $try($ours);
check(!$ran && $rc !== 0, 'no openssl, no install', $said);
unlink($bin . '/openssl');

harness_finish();
