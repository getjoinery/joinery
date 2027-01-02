<?php
/** @joinery-test
 * name: restored_packages
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/includes/RestoredPackages.php, public_html/includes/RestoredPackagesTrackingSource.php, public_html/includes/PackageInstallPage.php, public_html/includes/ForkRecord.php, public_html/plugins/**plugin.json]
 */
/**
 * The plugins and themes a restore keeps out of its backup (RestoredPackages):
 * which ones, which of the server's copies make way, and the owner's three
 * answers on the Plugins and Themes pages.
 *
 * The backup, the server's tree and the folder the copies wait in are scratch
 * ones; the release key is made here. What needs the installer and a database
 * of its own is in tests/integration/package_replace_run_test.php, and the two
 * restore scripts are in tests/backups/restore_data_only_gate.sh.
 *
 * Run: php tests/run.php db --only=tests/core/restored_packages_test.php
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

if (!class_exists('TreeManifestPublisher')) {
	harness_skip('TreeManifestPublisher is not available here (server_manager inactive)');
	harness_finish();
}
$tmp = harness_scratch_dir('restored_packages') . '/run-' . getmypid();
harness_remove_tree($tmp);
mkdir($tmp, 0770, true);
harness_defer(function () use ($tmp) { RestoredPackages::$root_for_tests = null; harness_remove_tree($tmp); });
$pair = sodium_crypto_sign_keypair();
$keys = array('secret' => sodium_crypto_sign_secretkey($pair), 'public' => sodium_crypto_sign_publickey($pair));

/** A package under a site root, as Joinery ships it; $then changes it afterwards. */
$package = function (string $site, string $type, string $name, array $manifest = array(), ?callable $then = null, bool $listed = true) use ($keys): string {
	$dir = "$site/public_html/" . RestoredPackages::PARENTS[$type] . "/$name";
	mkdir("$dir/views", 0770, true);
	file_put_contents("$dir/$type.json", json_encode($manifest + array('name' => $name, 'version' => '1.0.0', 'receives_upgrades' => true), JSON_PRETTY_PRINT));
	file_put_contents("$dir/views/a.php", "<?php // $name " . ($manifest['version'] ?? '1.0.0') . "\n");
	if ($listed) { TreeManifestPublisher::write($dir, $site, $keys); }
	if ($then !== null) { $then($dir); }
	return $dir;
};
$mark = function (string $dir): void {
	$file = is_file("$dir/plugin.json") ? "$dir/plugin.json" : "$dir/theme.json";
	file_put_contents($file, str_replace('"receives_upgrades": true', '"receives_upgrades": false', (string)file_get_contents($file)));
};
$edit = function (string $dir): void { file_put_contents("$dir/views/a.php", "<?php // changed here\n"); };
$fork = function (string $dir) use ($mark, $edit): void { $mark($dir); $edit($dir); };

// ---------------------------------------------------------------------------
section('Which of a backup\'s packages are kept, and which of the server\'s make way');

$from = "$tmp/backup";
$here = "$tmp/server";
$older = array('version' => '0.9.0');
$want = array();
/** One package: in the backup, on the server (null: none), and what is done with it. */
$case = function (string $name, string $want_do, callable $backup, ?callable $server, string $type = 'plugin') use (&$want, $from, $here): void {
	$backup($from, $type, $name);
	if ($server !== null) { $server($here, $type, $name); }
	if ($want_do !== '') { $want["$type $name"] = $want_do; }
};
$as = function (array $manifest = array(), ?callable $then = null, bool $listed = true) use ($package): callable {
	return function (string $site, string $type, string $name) use ($package, $manifest, $then, $listed) { $package($site, $type, $name, $manifest, $then, $listed); };
};
$case('same', '', $as(), $as());
$case('shippedolder', '', $as($older), $as());
$case('shippedgone', 'keep', $as(), null);
$case('forked', 'out', $as(array(), $fork), $as());
$case('forkedgone', 'keep', $as(array(), $fork), null);
$case('markonly', 'keep', $as(array(), $mark), $as());
$case('forksame', '', $as(array(), $fork), $as(array(), $fork));
$case('forkboth', 'keep', $as($older, $fork), $as(array(), $fork));
$case('edited', 'keep', $as(array(), $edit), $as());
$case('ownmade', 'keep', $as(array(), null, false), null);
$case('ownsame', '', $as(array(), null, false), $as(array(), null, false));
$case('sayssystem', 'keep', $as(array('is_system' => true), $fork), null);
$case('sayssystemhere', 'out', $as(array('is_system' => true), $fork), $as());
$case('system', '', $as(array(), $fork), $as(array('is_system' => true)));
$case('serverpart', 'keep', $as(array(), $fork), $as(array('host_installer' => 'provisioning/x.sh')));
$case('refused', 'keep', $as(array(), $fork), $as());
$case('look', 'out', $as(array(), $fork), $as(), 'theme');
$case('lookmade', 'keep', $as(array(), null, false), null, 'theme');
// What is no package: nothing of it is read, and links are not followed.
mkdir("$from/public_html/plugins/nomanifest");
mkdir("$from/public_html/plugins/linkmanifest");
symlink("$from/public_html/plugins/ownmade/plugin.json", "$from/public_html/plugins/linkmanifest/plugin.json");
symlink("$from/public_html/plugins/ownmade", "$from/public_html/plugins/linked");
mkdir("$from/public_html/plugins/old.replaced.20260101");
mkdir("$from/public_html/plugins/.original");

$may = function (string $type, string $name): bool { return $name !== 'refused'; };
$found = RestoredPackages::judge("$from/public_html", "$here/public_html", $may);
$got = array();
foreach ($found['packages'] as $p) { $got[$p['type'] . ' ' . $p['name']] = $p['do']; }
foreach ($want + $got as $name => $_) {
	check(($want[$name] ?? 'nothing') === ($got[$name] ?? 'nothing'), "$name: " . ($want[$name] ?? 'nothing'), $got[$name] ?? 'nothing');
}
check(array_diff(array('same', 'shippedolder', 'forksame', 'ownsame'), array_map(function ($n) { return substr($n, 7); }, array_keys($got))) === array('same', 'shippedolder', 'forksame', 'ownsame'),
	'what this server has as it was, or Joinery\'s own of another release, is no question');
$notes = implode("\n", $found['notes']);
check(count($found['notes']) === 3 && strpos($notes, 'plugins/nomanifest') !== false && strpos($notes, 'plugins/linkmanifest') !== false && strpos($notes, 'plugin system is part of the system') !== false,
	'the two with no manifest of their own and the system\'s one are named, not kept', $notes);
mkdir("$tmp/linked/public_html", 0770, true);
symlink("$from/public_html/plugins", "$tmp/linked/public_html/plugins");
check(RestoredPackages::judge("$tmp/linked/public_html", "$here/public_html") === array('packages' => array(), 'notes' => array()), 'a plugins folder that is a link is not read');

RestoredPackages::$root_for_tests = $here;
$sh = function (string $a, string $b): void { exec('cp -a ' . escapeshellarg($a) . ' ' . escapeshellarg($b), $o, $rc); if ($rc !== 0) { throw new RuntimeException("cp $a"); } };
check(!RestoredPackages::stepOut('plugin', 'forked') && is_dir("$here/public_html/plugins/forked"), 'no copy makes way for a fork that is not kept');
mkdir("$here/uploads/restored_packages/plugin", 0770, true);
foreach (array('forked', 'serverpart', 'system', 'forkboth', 'edited') as $n) { $sh("$from/public_html/plugins/$n", "$here/uploads/restored_packages/plugin/$n"); }
RestoredPackages::choose('plugin', 'forked');
check(!RestoredPackages::stepOut('plugin', 'forked') && is_dir("$here/public_html/plugins/forked"), 'nor once the owner has chosen Joinery\'s version');
unlink(RestoredPackages::path('plugin', 'forked') . '.shipped');
check(!RestoredPackages::stepOut('plugin', 'edited') && is_dir("$here/public_html/plugins/edited"), 'nor for a changed copy without the fork mark');
check(RestoredPackages::stepOut('plugin', 'forked') && !is_dir("$here/public_html/plugins/forked")
	&& is_file("$here/public_html/plugins/" . PackageSignature::ORIGINAL_DIR . '/forked.next/plugin.json'), 'a copy that makes way is kept as Joinery\'s copy of the fork');
check(RestoredPackages::stepOut('plugin', 'forked'), 'asked again, it is out of the way');
foreach (array('serverpart' => 'has a part on the server', 'system' => 'is part of the system', 'forkboth' => 'is a fork itself') as $name => $why) {
	check(!RestoredPackages::stepOut('plugin', $name) && is_dir("$here/public_html/plugins/$name"), "one that $why does not, whoever asks");
}
check(!RestoredPackages::stepOut('plugin', '../config') && !RestoredPackages::stepOut('config', 'forked'), 'nor does what is no package');
// A plugin that steps out takes those that need it along, and a part on the server must not lose its plugin that way.
$plugins = array();
foreach (harness_plugin_manifests() as $file => $m) { $plugins[basename(dirname($file))] = $m; }
$odd = array();
foreach ($plugins as $name => $m) {
	if (empty($m['host_installer'])) { continue; }
	foreach (array_filter(array_merge(array_keys($m['depends'] ?? array()), array($m['extends'] ?? ''))) as $needs) {
		if (empty($plugins[$needs]['host_installer']) && empty($plugins[$needs]['is_system'])) { $odd[] = "$name needs $needs"; }
	}
}
check(isset($plugins['mail_apps']['depends']) && $odd === array(), 'no plugin with a part on the server needs one that can step out', implode(', ', $odd));

// ---------------------------------------------------------------------------
section('What waits, and what ends it');

$wait = "$tmp/site";
mkdir("$wait/public_html/plugins", 0770, true);
RestoredPackages::$root_for_tests = $wait;
check(RestoredPackages::waiting() === array(), 'with no restore nothing waits');
$keep = function (string $name, string $type = 'plugin') use ($sh, $from, $wait): void {
	@mkdir("$wait/uploads/restored_packages/$type", 0770, true);
	$sh("$from/public_html/" . RestoredPackages::PARENTS[$type] . "/$name", "$wait/uploads/restored_packages/$type/$name");
};
$names = function (): array { return array_map(function ($w) { return $w['type'] . ' ' . $w['name']; }, RestoredPackages::waiting()); };
foreach (array('forked', 'shippedgone', 'edited', 'ownmade') as $n) { $keep($n); }
$keep('look', 'theme');
symlink('/etc', "$wait/uploads/restored_packages/plugin/linked");
mkdir("$wait/uploads/restored_packages/plugin/not.a.name");
check($names() === array('plugin edited', 'plugin forked', 'plugin ownmade', 'plugin shippedgone', 'theme look'), 'each is listed by kind and name, and no link or other name', implode(', ', $names()));
$w = RestoredPackages::find('plugin', 'forked');
check($w['fork'] && !$w['here'] && !$w['chosen'] && $w['version'] === '1.0.0' && abs($w['since'] - time()) < 86400 * 400, 'a fork, not here, unanswered', json_encode($w));
check(RestoredPackages::isShipped('plugin', 'shippedgone') && !RestoredPackages::isShipped('plugin', 'edited') && !RestoredPackages::isShipped('plugin', 'ownmade')
	&& !RestoredPackages::isShipped('plugin', 'forked'), 'only an unchanged one counts as Joinery\'s');

$sh("$from/public_html/plugins/shippedgone", "$wait/public_html/plugins/shippedgone");
$sh("$here/public_html/plugins/edited", "$wait/public_html/plugins/edited");
RestoredPackages::dropSpares();
check($names() === array('plugin edited', 'plugin forked', 'plugin ownmade', 'theme look'), 'once the upgrade source has sent Joinery\'s, the spare goes; a changed one stays', implode(', ', $names()));

RestoredPackages::settle('plugin', 'edited');
check(RestoredPackages::find('plugin', 'edited') !== null, 'another copy installed is no answer');
harness_remove_tree("$wait/public_html/plugins/edited");
$sh("$from/public_html/plugins/edited", "$wait/public_html/plugins/edited");
$mark("$wait/public_html/plugins/edited");
RestoredPackages::settle('plugin', 'edited');
check(RestoredPackages::find('plugin', 'edited') === null, 'the backup\'s own copy installed is, fork mark or not');

RestoredPackages::choose('plugin', 'forked');
RestoredPackages::settle('plugin', 'forked');
check((RestoredPackages::find('plugin', 'forked')['chosen'] ?? false) === true, 'Joinery\'s version chosen: the copy stays until that is here');
$sh("$here/public_html/plugins/" . PackageSignature::ORIGINAL_DIR . '/forked.next', "$wait/public_html/plugins/forked");
RestoredPackages::settle('plugin', 'forked');
check(RestoredPackages::find('plugin', 'forked') === null && !file_exists(RestoredPackages::path('plugin', 'forked') . '.shipped'), 'and goes with it');
foreach (array('choose', 'discard') as $do) {
	$threw = '';
	try { RestoredPackages::$do('plugin', 'nothere'); } catch (Exception $e) { $threw = $e->getMessage(); }
	check(strpos($threw, 'Nothing was changed') !== false, "$do of one that does not wait is refused", $threw);
}

// ---------------------------------------------------------------------------
section('The panel');

harness_remove_tree("$wait/uploads/restored_packages");
harness_remove_tree("$wait/public_html/plugins");
mkdir("$wait/public_html/plugins", 0770, true);
foreach (array('forked', 'edited', 'ownmade', 'shippedgone') as $n) { $keep($n); }
$sh("$here/public_html/plugins/edited", "$wait/public_html/plugins/edited");
file_put_contents("$wait/uploads/restored_packages/plugin/ownmade/plugin.json", json_encode(array('name' => 'ownmade', 'version' => '"><script>x</script>')));
$page = new class { public function getFormWriter($id) { return new FormWriterV2HTML5($id); } };
$rows = array();
foreach (PackageInstallPage::restored('plugin') as $r) { $rows[$r['name']] = $r; }
// What the upgrade source publishes, and a host that takes no unsigned code, are the site's; each has its own check below.
foreach ($rows as $n => $r) { $rows[$n]['available'] = $n === 'forked'; $rows[$n]['refusal'] = ''; }
$html = PackageInstallPage::restored_html(array_values($rows), '/admin/admin_plugins', $page);
$one = array();
foreach (array_slice(explode('<h5>', $html), 1) as $part) { $one[strtok(strip_tags($part), ' "')] = $part; }
$text = function (string $n) use (&$one): string { return preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $one[$n] ?? '')), ENT_QUOTES)); };
$asks = function (string $n) use (&$one): array { preg_match_all('~name="action" value="([a-z_]+)"~', $one[$n] ?? '', $m); return $m[1]; };
check(PackageInstallPage::restored_html(array(), '/x', $page) === '', 'with nothing waiting there is none');
check(strpos($text('forked'), "A local fork of Joinery's plugin.") !== false && strpos($text('forked'), 'It is off until you answer, and its data is kept. Do not uninstall it') !== false
	&& strpos($text('forked'), 'Put back my version') !== false && $asks('forked') === array('restored_put_back', 'restored_use_shipped', 'restored_discard'), 'a fork: what it is, that it is off, and its three answers', $text('forked'));
check(strpos($text('edited'), 'Not as Joinery shipped it, and not marked as a local fork') !== false && strpos($text('edited'), 'so do files changed in a break-in') !== false
	&& strpos($text('edited'), 'goes on running') !== false && strpos($text('edited'), 'my version') === false && $asks('edited') === array('restored_put_back', 'restored_discard'),
	'one changed with no mark is never called the owner\'s', $text('edited'));
check(strpos($text('ownmade'), 'nothing to compare it with') !== false && strpos($html, '<script>') === false, 'one made for the site, and nothing a manifest says is HTML', $text('ownmade'));
check(strpos($text('shippedgone'), 'As Joinery shipped it') !== false, 'one Joinery sends no longer', $text('shippedgone'));
check(strpos($html, 'restoring after a break-in') !== false && substr_count($html, 'name="_csrf_token"') === 9, 'it warns about a break-in, and every button carries the token', (string)substr_count($html, 'name="_csrf_token"'));
$html = PackageInstallPage::restored_html(array(array('refusal' => 'Not on this host.') + $rows['edited']), '/x', $page);
check(strpos($html, 'Not on this host.') !== false && strpos($html, 'restored_put_back') === false && strpos($html, 'restored_discard') !== false, 'where it cannot be put back the panel says why and offers no button for it');
RestoredPackages::choose('plugin', 'forked');
$rows['forked'] = RestoredPackages::find('plugin', 'forked') + $rows['forked'];
$rows['forked']['chosen'] = true;
$html = PackageInstallPage::restored_html(array($rows['forked']), '/x', $page);
check(strpos($html, 'it is not installed yet. This copy goes once it is.') !== false && strpos($html, 'restored_use_shipped') !== false, 'once chosen it says so, and can be asked again should the install have failed');
unlink(RestoredPackages::path('plugin', 'forked') . '.shipped');

// ---------------------------------------------------------------------------
section('The answers');

$staging = PathHelper::getSiteRoot() . '/uploads/staging';
if (!is_dir($staging) || !is_writable($staging)) {
	harness_skip('uploads/staging is not writable by this account');
} else {
	$staged_before = scandir($staging);
	harness_defer(function () use ($staging, $staged_before) {
		foreach (array_diff(scandir($staging) ?: array(), $staged_before) as $e) {
			if (preg_match('/^plugin_[0-9a-f]{12}$/', $e) === 1 && array_intersect(array('zzrestoredplug', 'zzrestoredlink'), scandir("$staging/$e") ?: array())) { harness_remove_tree("$staging/$e"); }
		}
	});
	foreach (array('zzrestoredplug', 'zzrestoredlink') as $n) {
		$package($from, 'plugin', $n, array(), $fork);
		$keep($n);
	}
	symlink('/etc/hostname', "$wait/uploads/restored_packages/plugin/zzrestoredlink/views/b.php");
	$queued = count(RootRequest::pending());
	$put = PackageInstallPage::putBack('plugin', 'zzrestoredplug', 1);
	$request = RootRequest::request((string)($put['request_id'] ?? ''));
	$staged = PackageInstallPage::stagedAbsolute((string)($request['args']['staged_dir'] ?? ''));
	check($put['outcome'] === 'queued' && ($request['kind'] ?? '') === RootRequest::PACKAGE_KIND && !isset($request['args']['unsigned_ack']) && !isset($request['args']['replace'])
		&& $staged !== null && is_file("$staged/views/a.php"), 'Put back goes the way of an upload: root is asked, with no yes of the owner\'s in it', json_encode($request));
	check(RestoredPackages::find('plugin', 'zzrestoredplug') !== null, 'and the copy goes on waiting until it is installed');
	$threw = '';
	try { PackageInstallPage::putBack('plugin', 'zzrestoredlink', 1); } catch (Exception $e) { $threw = $e->getMessage(); }
	check(strpos($threw, 'holds a link (views/b.php)') !== false && count(RootRequest::pending()) === $queued + 1 && RestoredPackages::find('plugin', 'zzrestoredlink') !== null,
		'one that holds a link is not put back, and says which', $threw);
	check(array_values(array_diff(scandir($staging), $staged_before)) === array(basename(dirname((string)$staged))), 'and leaves nothing in staging');
}
$threw = '';
try { PackageInstallPage::answerRestored('plugin', array('action' => 'restored_discard', 'package' => 'ownmade'), 1); } catch (Exception $e) { $threw = $e->getMessage(); }
check(strpos($threw, 'request token') !== false && RestoredPackages::find('plugin', 'ownmade') !== null, 'an answer without the panel\'s token is refused', $threw);

// ---------------------------------------------------------------------------
section('Needs You');

/** A session that holds one permission level. */
function rp_session(int $level) {
	return new class($level) {
		private $level;
		public function __construct(int $level) { $this->level = $level; }
		public function get_permission() { return $this->level; }
	};
}
$source = new RestoredPackagesTrackingSource();
$session = rp_session(Access::level('config:read'));
RestoredPackagesTrackingSource::forget();
$count = $source->count($session);
$items = $source->items($session, 50);
check(($count['needs_you'] ?? 0) === count($items) && count($items) === count(RestoredPackages::waiting()) && ($count['urgent'] ?? 1) === 0, 'every package that waits is one thing to answer', json_encode($count));
$one = function (array $w): string {
	$property = new ReflectionProperty(RestoredPackagesTrackingSource::class, 'waiting');
	$property->setValue(null, $w);
	$sentence = (new RestoredPackagesTrackingSource())->count(rp_session(Access::level('config:read')))['sentence'];
	RestoredPackagesTrackingSource::forget();
	return substr($sentence, strpos($sentence, 'decide about') + 12);
};
$off = array('type' => 'plugin', 'here' => false, 'followed' => false);
$on = array('here' => true) + $off;
check(array($one(array($off)), $one(array($on)), $one(array($off, $off)), $one(array($off, $on)), $one(array($off, $off, $on)))
	=== array('; it is off until you do.', '.', '; they are off until you do.', '; 1 of them is off until you do.', '; 2 of them are off until you do.'), 'the line says how many are off', $one(array($off)));
check(in_array('plugin/forked', array_column($items, 'ref'), true) && $source->describe('plugin/forked', $session)['url'] === '/admin/admin_plugins' && $source->describe('plugin/none', $session) === null,
	'each leads to the page that answers it');
check(Tracking::has_source(RestoredPackagesTrackingSource::KEY) && $source->triageOptions() === array(), 'it is one of core\'s sources, and nothing is settled from the inbox');
RestoredPackages::choose('plugin', 'forked');
RestoredPackagesTrackingSource::forget();
check(!in_array('plugin/forked', array_column($source->items($session, 50), 'ref'), true), 'one that is answered is gone from it');
$session = rp_session(Access::level('config:read') - 1);
check($source->count($session) === null && $source->items($session, 50) === array() && $source->describe('plugin/edited', $session) === null, 'whoever may not open those pages is told nothing');

harness_finish();
