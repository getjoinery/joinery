<?php
/** @joinery-test
 * name: vault_declared_hooks
 * tier: db
 * env: dev-only
 * needs: []
 * covers: includes/VaultDeclaredHooks.php, includes/VaultConsumers.php, includes/VaultUnlock.php, includes/VaultDeferredWork.php, data/files_class.php, includes/PluginContracts.php, contracts.json, public_html/plugins/**plugin.json
 *
 * A plugin's vault hooks are entries in its plugin.json (VaultDeclaredHooks).
 * This suite pins the order the hooks run in (VaultChainSweep stores a
 * position in the re-seal list), shows an obligation is met by entries, and
 * shows every read site failing closed when a plugin's part cannot be read:
 * a rotation refuses, the window takes the hardened caps, a rotation commit
 * is refused, a file is not served as stored. A wipe cannot refuse, and one
 * that throws does not stop the rest.
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

/** The hooks the fixture plugins name. Each records that it ran. */
class WdhHooks {
	public static $ran = array();
	public static function resealA(int $user_id, VaultKey $old_key, int $old_generation, string $new_public_key, int $new_generation): void { self::$ran[] = 'resealA'; }
	public static function resealB(int $user_id, VaultKey $old_key, int $old_generation, string $new_public_key, int $new_generation): void { self::$ran[] = 'resealB'; }
	public static function wipeA(int $user_id, ?string $scope): void { self::$ran[] = 'wipeA'; }
	public static function wipeThrows(int $user_id, ?string $scope): void { self::$ran[] = 'wipeThrows'; throw new RuntimeException('wipe exploded'); }
	public static function caps(int $user_id): array { return array('idle' => 600, 'absolute' => 3600); }
	public static function capsThrow(int $user_id): array { throw new RuntimeException('caps exploded'); }
	public static function hasWork(int $user_id): bool { return false; }
	public static function drain(int $user_id, VaultKey $key, float $deadline): int { return 0; }
	public static function changed(int $user_id, string $phase): void { self::$ran[] = 'changed:' . $phase; }
	public static function allow(int $user_id): ?string { return null; }
	public static function open(string $ciphertext, File $file): string { return $ciphertext; }
	public static function stream(File $file, $size_key = null) { return null; }
}

/** One label per re-seal: its models, its class::method, or the file a closure is written in. */
function wdh_reseal_labels(): array {
	$out = array();
	foreach (VaultUnlock::resealCallbacks() as $callback) {
		$models = VaultUnlock::modelResealClasses($callback);
		if ($models !== null) {
			$out[] = 'models ' . implode(',', $models);
		} elseif (is_array($callback)) {
			$out[] = $callback[0] . '::' . $callback[1];
		} else {
			$out[] = 'code ' . basename((string)(new ReflectionFunction($callback))->getFileName());
		}
	}
	return $out;
}

/** The deferred-work consumer ids, in the order they run. */
function wdh_work_ids(): array {
	$load = new ReflectionMethod('VaultDeferredWork', 'loadConsumers');
	$load->invoke(null);
	$consumers = new ReflectionProperty('VaultDeferredWork', 'consumers');
	return array_keys($consumers->getValue());
}

function wdh_run_wipes(): void {
	$run = new ReflectionMethod('VaultUnlock', 'runWipeCallbacks');
	$run->invoke(null, 1, null);
}

/** What the fixture plugins leave unmet; core's consumers cannot register twice in one process and are left out. */
function wdh_unmet(bool $include_inactive = false): array {
	return array_filter(VaultConsumers::unmetObligations($include_inactive), function ($name) {
		return strpos($name, 'wdh_') === 0;
	}, ARRAY_FILTER_USE_KEY);
}

function wdh_hardened(array $caps): bool {
	return $caps['idle'] === VaultUnlock::HARDENED_IDLE_CAP_SECONDS && $caps['absolute'] === VaultUnlock::HARDENED_ABSOLUTE_CAP_SECONDS;
}

function wdh_rotation_refuses(): bool {
	try {
		VaultUnlock::resealCallbacks();
		return false;
	} catch (RuntimeException $e) {
		return true;
	}
}

// ---------------------------------------------------------------------------
section('the real tree: the hooks run in the order the bootstraps registered them in');
// ---------------------------------------------------------------------------
// Recorded from the tree before the five plugin bootstraps were removed
// (specs/declared_registration.md, WP6). VaultChainSweep keys a consumer's own
// re-seal by its index in this list and stores it, so the list may only grow
// at the end of a plugin's or a core consumer's own run.
$five = array('mailbox', 'messenger', 'joinery_ai', 'server_manager', 'vault');
$all_active = true;
foreach ($five as $plugin) {
	$all_active = $all_active && PluginHelper::isPluginActive($plugin);
}
if ($all_active) {
	$hooks = VaultDeclaredHooks::get();
	check($hooks['unreadable'] === null && array_filter($hooks['unusable']) === array(),
		'every vault hook the shipped plugins declare is read and can be called', json_encode($hooks['unusable']));
	check(wdh_reseal_labels() === array(
		'MailboxVaultHooks::reseal',
		'models MailboxContact,MailboxContactIndexKey,MailboxSendAttempt',
		'MessengerVaultHooks::reseal',
		'models AiConversation,AiConversationMessage,RecipeRun,AiQueuedAction',
		'code DriveSealed.php',
		'models CalendarEntry',
		'code DirectSpoolDrain.php',
		'models ApiIdempotencyKey',
	), 'the eight re-seals are in the recorded order', json_encode(wdh_reseal_labels()));
	check(wdh_work_ids() === array(
		'mailbox_parse', 'mailbox_promoted_reseal', 'mailbox_spam_learn', 'mailbox_spam_backfill',
		'mailbox_fortress_raise', 'mailbox_fortress_lowered', 'mailbox_contact_level', 'mailbox_export',
		'mailbox_fts_fold', 'mailbox_inline_flag_backfill', 'mailbox_inline_backfill',
		'ai_pipeline', 'ai_chat_level', 'drive_level', 'calendar_level', 'joinery_direct_spool', 'vault_chain_sweep',
	), 'the seventeen deferred-work consumers are in the recorded order', json_encode(wdh_work_ids()));
	check(count($hooks['wipes']) === 2 && count($hooks['caps']) === 1, 'two wipes and one window-cap provider are declared');
	check(VaultUnlock::clientResealsFor('mail') === array(
			'classes' => array('InboundEmailMessage', 'MailboxSearchKey'), 'scripts' => array('plugins/mailbox/assets/mailbox-reseal.js'))
		&& VaultUnlock::clientResealsFor('passwords') === array('classes' => array(), 'scripts' => array('plugins/vault/assets/js/vault-reseal.js')),
		'the mail and passwords scopes re-seal what they did');
	check(VaultConsumers::unmetObligations() === array() && VaultConsumers::unmetClientReseals('mail') === array()
		&& VaultConsumers::unmetClientReseals('passwords') === array(),
		'every active consumer meets what it owes', json_encode(VaultConsumers::unmetObligations()));
	check(File::source_opens_through_hook('email_attachment') && File::source_opens_through_hook('messenger_attachment')
		&& File::source_opens_through_hook('ai_chat_upload') && !File::source_opens_through_hook(File::SOURCE_USER_UPLOAD),
		'the three plugin file tags open through their declared hooks');
} else {
	check(true, 'the five plugins with vault hooks are not all active on this box; the order is pinned where they are');
}
foreach (array_keys(harness_plugin_manifests(PathHelper::getIncludePath('plugins'))) as $manifest_path) {
	$plugin = basename(dirname((string)$manifest_path));
	check(VaultDeclaredHooks::errorsFor($plugin) === array(),
		"{$plugin}: what it owes the vault and what it lists agree", json_encode(VaultDeclaredHooks::errorsFor($plugin)));
	check(!is_file(dirname((string)$manifest_path) . '/includes/bootstrap.php') && !isset(json_decode((string)file_get_contents((string)$manifest_path), true)['bootstrap']),
		"{$plugin}: no bootstrap file and no bootstrap key");
}

// ---------------------------------------------------------------------------
// Fixture plugins, in a scratch folder the readers are pointed at.
// ---------------------------------------------------------------------------
$dir = harness_scratch_dir('vault_declared_hooks');

$manifest_a = array(
	'name' => 'wdh_a',
	// (the file tag is listed with the contracts below)
	'vaultConsumer' => array('order' => 20, 'reseals' => true, 'caches' => true, 'client_reseals' => array('wdh_scope')),
	'contracts' => array(
		'file_source' => array(array('tag' => 'wdh_tag', 'label' => 'Fixture files')),
		'vault_reseal' => array(array('class' => 'WdhHooks', 'method' => 'resealA')),
		'vault_reseal_model' => array(array('class' => 'CalendarEntry')),
		'vault_wipe' => array(array('class' => 'WdhHooks', 'method' => 'wipeThrows'), array('class' => 'WdhHooks', 'method' => 'wipeA')),
		'vault_window_caps' => array(array('class' => 'WdhHooks', 'method' => 'caps')),
		'vault_client_reseal' => array(
			array('scope' => 'wdh_scope', 'class' => 'CalendarEntry'),
			array('scope' => 'wdh_scope', 'script' => 'plugins/wdh_a/assets/reseal.js'),
		),
		'vault_client_rotation' => array(array('scope' => 'wdh_scope', 'class' => 'WdhHooks', 'method' => 'changed')),
		'vault_client_rotation_commit' => array(array('scope' => 'wdh_scope', 'class' => 'WdhHooks', 'method' => 'allow')),
		'vault_deferred_work' => array(
			array('id' => 'wdh_a_first', 'class' => 'WdhHooks', 'has_work' => 'hasWork', 'drain' => 'drain', 'foreground' => true),
			array('id' => 'wdh_a_long', 'class' => 'WdhHooks', 'has_work' => 'hasWork', 'drain' => 'drain', 'lane' => 'long'),
		),
		'file_decrypt' => array(array('source' => 'wdh_tag', 'class' => 'WdhHooks', 'method' => 'open')),
		'file_decrypt_stream' => array(array('source' => 'wdh_tag', 'class' => 'WdhHooks', 'method' => 'stream')),
	),
);
$manifest_b = array(
	'name' => 'wdh_b',
	'vaultConsumer' => array('order' => 10, 'reseals' => true),
	'contracts' => array(
		'vault_reseal' => array(array('class' => 'WdhHooks', 'method' => 'resealB')),
		'vault_deferred_work' => array(array('id' => 'wdh_b_work', 'class' => 'WdhHooks', 'has_work' => 'hasWork', 'drain' => 'drain')),
	),
);

/** Write the fixture plugins and point every reader at them. A string is written as it is (a manifest that does not parse). */
$stand_up = function (array $plugins, ?array $active = null) use ($dir) {
	foreach ((array)glob($dir . '/*', GLOB_ONLYDIR) as $old) {
		@unlink($old . '/plugin.json');
		@rmdir($old);
	}
	foreach ($plugins as $name => $manifest) {
		@mkdir($dir . '/' . $name, 0770, true);
		file_put_contents($dir . '/' . $name . '/plugin.json', is_string($manifest) ? $manifest : json_encode($manifest));
	}
	$active = $active ?? array_keys($plugins);
	PluginContracts::resetForTests();
	PluginContracts::useForTest($dir, $active);
	FileSourceDeclarations::usePluginDirForTest($dir);
	VaultUnlock::resetForTests();
	VaultConsumers::resetForTests();
	VaultDeferredWork::resetForTests(true);
	$seam = array();
	foreach ($plugins as $name => $manifest) {
		$seam[$name] = array(
			'declaration' => is_array($manifest) ? ($manifest['vaultConsumer'] ?? null) : null,
			'active'      => in_array($name, $active, true),
			'bootstrap'   => null,
			'lists'       => VaultDeclaredHooks::manifestLists($name),
		);
	}
	VaultConsumers::setPluginDeclarationsForTests($seam);
	// Core's consumer files are already included in this process and cannot
	// register again; mark the loader done so only the fixtures are read.
	$loaded = new ReflectionProperty('PluginBootstraps', 'loaded');
	$loaded->setValue(null, true);
	WdhHooks::$ran = array();
};

// ---------------------------------------------------------------------------
section('entries become hooks, in declared order, and meet what the plugin owes');
// ---------------------------------------------------------------------------
$stand_up(array('wdh_a' => $manifest_a, 'wdh_b' => $manifest_b));

check(wdh_reseal_labels() === array('WdhHooks::resealB', 'WdhHooks::resealA', 'models CalendarEntry'),
	'a lower order runs first; within a plugin its own re-seals come before its models', json_encode(wdh_reseal_labels()));
check(wdh_work_ids() === array('wdh_b_work', 'wdh_a_first', 'wdh_a_long'), 'deferred work follows the same order', json_encode(wdh_work_ids()));
VaultDeferredWork::register('wdh_core', array('WdhHooks', 'hasWork'), array('WdhHooks', 'drain'));
check(wdh_work_ids() === array('wdh_b_work', 'wdh_a_first', 'wdh_a_long', 'wdh_core'), 'a consumer registered in code outside the loader sorts last');
VaultDeferredWork::register('wdh_a_first', array('WdhHooks', 'hasWork'), array('WdhHooks', 'drain'));
check(count(wdh_work_ids()) === 4, 'and one registered under a declared id stands in for it');

check(VaultDeclaredHooks::meets('wdh_a', 'reseals') && VaultDeclaredHooks::meets('wdh_a', 'caches')
	&& VaultDeclaredHooks::meets('wdh_a', 'client_reseals', 'wdh_scope') && VaultDeclaredHooks::meets('wdh_b', 'reseals'),
	'each obligation is met by the entries');
check(!VaultDeclaredHooks::meets('wdh_b', 'caches') && !VaultDeclaredHooks::meets('wdh_a', 'client_reseals', 'other'),
	'and not where no entry is listed');
check(wdh_unmet(true) === array() && VaultConsumers::unmetClientReseals('wdh_scope') === array(),
	'so nothing is reported unmet', json_encode(wdh_unmet(true)));

check(VaultUnlock::capsForUser(1) === array('idle' => 600, 'absolute' => 3600), 'the declared provider sets the window caps');
check(VaultUnlock::clientResealsFor('wdh_scope') === array('classes' => array('CalendarEntry'), 'scripts' => array('plugins/wdh_a/assets/reseal.js')),
	'the scope re-seals the declared model and loads the declared script');
VaultUnlock::clientRotationChanged(1, 'wdh_scope', 'begin');
check(in_array('changed:begin', WdhHooks::$ran, true), 'the declared rotation listener is told');
check(VaultUnlock::clientRotationCommitRefusal(1, 'wdh_scope') === null, 'the declared commit guard allows the commit');

WdhHooks::$ran = array();
$threw = false;
try { wdh_run_wipes(); } catch (Throwable $e) { $threw = true; }
check(!$threw && WdhHooks::$ran === array('wipeThrows', 'wipeA'), 'a wipe that throws is logged and the next wipe still runs', json_encode(WdhHooks::$ran));

check(File::source_opens_through_hook('wdh_tag') && !VaultDeclaredHooks::sourceBlocked('wdh_tag'), 'the declared tag opens through its hook');

// ---------------------------------------------------------------------------
section('could not read at all: every site takes the closed answer');
// ---------------------------------------------------------------------------
PluginContracts::useUnreadableActiveSetForTest(true);
check(VaultDeclaredHooks::get()['unreadable'] !== null, 'the reader says so');
check(wdh_hardened(VaultUnlock::capsForUser(1)), 'the window takes the hardened caps');
check(wdh_rotation_refuses(), 'the re-seal list throws, so a rotation stops before a key is retired');
check(!VaultDeclaredHooks::meets('wdh_a', 'reseals') && isset(wdh_unmet()['wdh_a']), 'no obligation reads as met');
check(isset(VaultConsumers::unmetClientReseals('wdh_scope')['wdh_a']), 'the client-custody rotation is refused too');
check(is_string(VaultUnlock::clientRotationCommitRefusal(1, 'wdh_scope')), 'a rotation commit is refused');
check(VaultDeclaredHooks::sourceBlocked('wdh_tag') && File::source_opens_through_hook('wdh_tag'),
	'a plugin tag is not served as stored, and a listing treats it as sealed');
check(!VaultDeclaredHooks::sourceBlocked(File::SOURCE_DRIVE) && !VaultDeclaredHooks::sourceBlocked(File::SOURCE_USER_UPLOAD), 'core\'s own tags are served');
$threw = false;
try { wdh_run_wipes(); } catch (Throwable $e) { $threw = true; }
check(!$threw, 'a window still closes');
$threw = false;
try { wdh_work_ids(); } catch (Throwable $e) { $threw = true; }
check(!$threw, 'and deferred work asks without throwing');
PluginContracts::useUnreadableActiveSetForTest(false);

// ---------------------------------------------------------------------------
section('one entry that cannot be called leaves its plugin unmet, by name');
// ---------------------------------------------------------------------------
$broken = $manifest_a;
$broken['contracts']['vault_reseal'][] = array('class' => 'WdhHooks', 'method' => 'noSuchMethod');
$broken['contracts']['vault_window_caps'] = array(array('class' => 'WdhHooks', 'method' => 'noSuchMethod'));
$stand_up(array('wdh_a' => $broken, 'wdh_b' => $manifest_b));
check(!VaultDeclaredHooks::meets('wdh_a', 'reseals') && VaultDeclaredHooks::meets('wdh_b', 'reseals'),
	'a plugin with one unusable re-seal does not meet reseals, though its other entries are fine');
check(array_keys(wdh_unmet()) === array('wdh_a'), 'the guard names that plugin and no other', json_encode(wdh_unmet()));
check(wdh_rotation_refuses(), 'and the re-seal list is refused whole, never handed out with one missing');
check(wdh_hardened(VaultUnlock::capsForUser(1)), 'a window-cap provider that cannot be called means the hardened caps');

$broken = $manifest_a;
$broken['contracts']['vault_window_caps'] = array(array('class' => 'WdhHooks', 'method' => 'capsThrow'));
$stand_up(array('wdh_a' => $broken));
check(wdh_hardened(VaultUnlock::capsForUser(1)), 'and so does one that throws');

$broken = $manifest_a;
$broken['contracts']['vault_client_rotation_commit'] = array(array('scope' => 'wdh_scope', 'class' => 'WdhHooks', 'method' => 'noSuchMethod'));
$broken['contracts']['file_decrypt'] = array(array('source' => 'wdh_tag', 'class' => 'WdhHooks', 'method' => 'noSuchMethod'));
$stand_up(array('wdh_a' => $broken, 'wdh_b' => $manifest_b));
check(is_string(VaultUnlock::clientRotationCommitRefusal(1, 'wdh_scope')), 'a commit guard that cannot be called refuses the commit');
check(VaultDeclaredHooks::sourceBlocked('wdh_tag'), 'a file hook that cannot be called blocks its plugin\'s tag');

// ---------------------------------------------------------------------------
section('a plugin Joinery did not build: its entries are not read, and that is not nobody');
// ---------------------------------------------------------------------------
$stand_up(array('wdh_a' => $manifest_a, 'wdh_b' => $manifest_b));
PluginContracts::useNotOursForTest(array('wdh_a'));
check(!VaultDeclaredHooks::meets('wdh_a', 'reseals') && isset(VaultConsumers::unmetObligations()['wdh_a']), 'its reseal obligation reads unmet');
check(wdh_rotation_refuses(), 'a rotation is refused');
check(wdh_hardened(VaultUnlock::capsForUser(1)), 'the window takes the hardened caps');
check(VaultDeclaredHooks::sourceBlocked('wdh_tag'), 'and its file tag is not served as stored');
// An upgrade is not taken back over it: it was so before, and no release replaces its files.
$faults = VaultDeclaredHooks::deployFaults();
check($faults['unusable'] === array() && !isset($faults['unmet']['wdh_a']) && !isset($faults['unmet']['wdh_b']) && $faults['not_ours'] === array('wdh_a'),
	'an upgrade\'s check names it and does not judge it', json_encode($faults));
PluginContracts::useNotOursForTest(array('wdh_b'));
$stand_up(array('wdh_a' => json_decode(str_replace('wipeA', 'noSuchWipe', json_encode($manifest_a)), true), 'wdh_b' => $manifest_b));
$faults = VaultDeclaredHooks::deployFaults();
check(count($faults['unusable']) === 1 && strpos($faults['unusable'][0], 'wdh_a (vault_wipe: ') === 0 && isset($faults['unmet']['wdh_a']) && !in_array('wdh_a', $faults['not_ours'], true),
	'and still judges a plugin of ours beside it', json_encode($faults));
PluginContracts::useNotOursForTest(null);
$stand_up(array('wdh_a' => $manifest_a, 'wdh_b' => $manifest_b));
$faults = VaultDeclaredHooks::deployFaults();
check($faults['unusable'] === array() && $faults['not_ours'] === array() && !isset($faults['unmet']['wdh_a']), 'with both ours and whole it finds nothing', json_encode($faults));

// ---------------------------------------------------------------------------
section('an active plugin whose manifest does not parse counts against every contract');
// ---------------------------------------------------------------------------
// wdh_b has no window-cap provider, so any cap seen here is the closed answer.
$stand_up(array('wdh_a' => $manifest_a, 'wdh_c' => '{ "name": "wdh_c", '));
$with_a_caps = VaultUnlock::capsForUser(1);
check($with_a_caps === array('idle' => 600, 'absolute' => 3600), 'a stricter declared provider still wins over the hardened caps');
$stand_up(array('wdh_b' => $manifest_b, 'wdh_a' => $manifest_a, 'wdh_c' => '{ "name": "wdh_c", '), array('wdh_b', 'wdh_c'));
check(wdh_hardened(VaultUnlock::capsForUser(1)), 'with no provider read, the window takes the hardened caps');
$stand_up(array('wdh_a' => $manifest_a, 'wdh_c' => '{ "name": "wdh_c", '));
check((VaultDeclaredHooks::get()['unusable']['vault_reseal']['wdh_c'] ?? null) === PluginContracts::UNUSABLE_MANIFEST, 'the reader gives the reason');
check(wdh_rotation_refuses(), 'a rotation is refused');
check(isset(VaultConsumers::unmetObligations()['wdh_c']) && isset(VaultConsumers::unmetClientReseals('any_scope')['wdh_c']),
	'the guard counts it for a re-seal and for every client scope');
check(VaultDeclaredHooks::sourceBlocked('wdh_orphan_tag'), 'a tag in no catalog may be its: not served as stored');
check(!VaultDeclaredHooks::sourceBlocked('wdh_tag') && !VaultDeclaredHooks::sourceBlocked(File::SOURCE_DRIVE),
	'a tag another plugin declares, and core\'s, are served');

// On a real site the plugins entries are read from leave out one whose
// plugin.json does not parse (PluginHelper cannot load it), while its row
// still says active. The rows are what count.
$stand_up(array('wdh_b' => $manifest_b, 'wdh_c' => '{ broken'), array('wdh_b'));
PluginContracts::useActiveRowsForTest(array('wdh_b', 'wdh_c', 'wdh_gone'));
check((VaultDeclaredHooks::get()['unusable']['vault_window_caps']['wdh_c'] ?? null) === PluginContracts::UNUSABLE_MANIFEST,
	'a plugin active by its row, with a manifest that does not parse, is counted though no entry is read from it');
check(!isset(VaultDeclaredHooks::get()['unusable']['vault_window_caps']['wdh_gone']),
	'a row with no plugin.json at all says nothing and is not counted');
check(wdh_rotation_refuses() && wdh_hardened(VaultUnlock::capsForUser(1)) && is_string(VaultUnlock::clientRotationCommitRefusal(1, 'wdh_scope'))
	&& VaultDeclaredHooks::sourceBlocked('wdh_orphan_tag'),
	'so a rotation is refused, the window is hardened, a commit is refused and an orphan tag is not served');
PluginContracts::useActiveRowsForTest(null);
check(VaultDeclaredHooks::get()['unusable']['vault_window_caps'] === array() && !wdh_rotation_refuses(),
	'and with the row gone nothing is held back');

// A manifest that parses and whose `contracts` block is not an object: its
// file tags (here under the retired key, which is still read) are in the
// catalog, and are still blocked.
$stand_up(array('wdh_g' => array('name' => 'wdh_g', 'fileSources' => array('wdh_g_tag' => array('label' => 'G files')), 'contracts' => array('not', 'an', 'object'))));
check((VaultDeclaredHooks::get()['unusable']['file_decrypt']['wdh_g'] ?? null) === PluginContracts::UNUSABLE_MANIFEST
	&& isset(FileSourceDeclarations::catalog()['wdh_g_tag']) && VaultDeclaredHooks::sourceBlocked('wdh_g_tag'),
	'a plugin with a malformed contracts block has its own tags blocked, though they are in the catalog');

// ---------------------------------------------------------------------------
section('an active plugin that carries the retired bootstrap key is unusable for every vault contract');
// ---------------------------------------------------------------------------
$stand_up(array('wdh_a' => $manifest_a));
check(!VaultDeclaredHooks::sourceBlocked('wdh_tag') && !wdh_rotation_refuses(), 'before: its files are served and a rotation runs');
VaultConsumers::setPluginDeclarationsForTests(array('wdh_a' => array(
	'declaration' => $manifest_a['vaultConsumer'], 'active' => true, 'bootstrap' => 'bootstrap',
	'lists' => VaultDeclaredHooks::manifestLists('wdh_a'))));
VaultUnlock::resetForTests();
VaultDeclaredHooks::resetForTests();
check((VaultDeclaredHooks::get()['unusable']['file_decrypt']['wdh_a'] ?? null) === VaultDeclaredHooks::UNUSABLE_BOOTSTRAP,
	'it is unusable, though every entry it lists reads');
check(VaultDeclaredHooks::sourceBlocked('wdh_tag'), 'its own files are not served as stored bytes');
check(wdh_rotation_refuses(), 'a rotation is refused');
$caps = VaultUnlock::capsForUser(1);
check($caps['idle'] !== null && $caps['idle'] <= VaultUnlock::HARDENED_IDLE_CAP_SECONDS && $caps['absolute'] <= VaultUnlock::HARDENED_ABSOLUTE_CAP_SECONDS,
	'the window is no longer than the hardened caps (the fixture\'s own stricter provider still counts)', json_encode($caps));
check(is_string(VaultUnlock::clientRotationCommitRefusal(1, 'wdh_scope')), 'a commit is refused');
check(isset(VaultConsumers::unmetObligations()['wdh_a']), 'and its obligations read unmet');

// ---------------------------------------------------------------------------
section('the plugins\' declarations cannot be read: both rotation guards refuse');
// ---------------------------------------------------------------------------
$stand_up(array('wdh_b' => $manifest_b));
VaultConsumers::resetForTests();
VaultConsumers::setPluginDeclarationsForTests(array('wdh_bad' => 'not a declaration'));
check((VaultConsumers::unmetObligations(true)[VaultConsumers::PLUGINS_UNREAD] ?? null) === array('reseals'),
	'a switched-off plugin with sealed rows may be among the unread, so the key rotation is refused');
check((VaultConsumers::unmetClientReseals('wdh_scope')[VaultConsumers::PLUGINS_UNREAD] ?? null) === false,
	'and so is a client-custody rotation');
VaultConsumers::setPluginDeclarationsForTests(array());
check(!isset(VaultConsumers::unmetObligations(true)[VaultConsumers::PLUGINS_UNREAD]), 'the failed read is not kept: the next ask reads again');

// ---------------------------------------------------------------------------
section('a switched-off plugin owes what its manifest lists, flag or no flag');
// ---------------------------------------------------------------------------
$no_flag = $manifest_a;
unset($no_flag['vaultConsumer']);
$stand_up(array('wdh_a' => $no_flag, 'wdh_c' => '{ broken'), array());
VaultConsumers::setPluginEverActivatedForTests(array('wdh_a' => true, 'wdh_c' => true));
$unmet = VaultConsumers::unmetObligations(true);
check(in_array('reseals', $unmet['wdh_a'] ?? array(), true), 'a re-seal entry with no reseals flag still blocks a rotation while the plugin is off', json_encode($unmet));
check(in_array('reseals', $unmet['wdh_c'] ?? array(), true), 'so does a switched-off plugin whose manifest does not parse');
check((VaultConsumers::unmetClientReseals('wdh_scope')['wdh_a'] ?? null) === true && (VaultConsumers::unmetClientReseals('wdh_scope')['wdh_c'] ?? null) === true,
	'and both block the client-custody rotation of the scope');
VaultConsumers::setPluginEverActivatedForTests(array());
check(VaultConsumers::unmetClientReseals('wdh_scope') === array(), 'a plugin never switched on here holds nothing and blocks nothing');
VaultConsumers::setPluginEverActivatedForTests(null);

// ---------------------------------------------------------------------------
section('the check at activation: what a plugin owes and what it lists must agree');
// ---------------------------------------------------------------------------
$stand_up(array('wdh_a' => $manifest_a, 'wdh_b' => $manifest_b));
check(VaultDeclaredHooks::errorsFor('wdh_a') === array() && VaultDeclaredHooks::errorsFor('wdh_b') === array(), 'a manifest that agrees has no errors');

$has = function (string $plugin, string $needle): bool {
	foreach (VaultDeclaredHooks::errorsFor($plugin) as $error) {
		if (strpos($error, $needle) !== false) return true;
	}
	return false;
};
$flag_only = array('name' => 'wdh_d', 'vaultConsumer' => array('reseals' => true, 'caches' => true, 'client_reseals' => array('wdh_scope')));
$entry_only = $manifest_a;
unset($entry_only['vaultConsumer']);
$odd = $manifest_a;
$odd['contracts']['vault_client_reseal'] = array(array('scope' => 'wdh_scope', 'script' => 'plugins/other/assets/x.js'), array('scope' => 'wdh_scope'));
$odd['contracts']['vault_deferred_work'] = array(array('id' => 'wdh_odd', 'class' => 'WdhHooks', 'has_work' => 'hasWork', 'drain' => 'drain', 'lane' => 'long', 'foreground' => true));
$odd['contracts']['file_decrypt'] = array(array('source' => File::SOURCE_DRIVE, 'class' => 'WdhHooks', 'method' => 'open'));
$odd['contracts']['vault_reseal_model'] = array(array('class' => 'WdhHooks'));
$stand_up(array('wdh_d' => $flag_only, 'wdh_e' => $entry_only, 'wdh_f' => $odd));
check($has('wdh_d', "'reseals' is true and contracts lists no") && $has('wdh_d', "'caches' is true and contracts lists no")
	&& $has('wdh_d', "names 'wdh_scope' and contracts lists no"), 'a flag with no entry is refused, each of the three');
check($has('wdh_e', "vaultConsumer 'reseals' is not true") && $has('wdh_e', "vaultConsumer 'caches' is not true")
	&& $has('wdh_e', "does not name it"), 'an entry with no flag is refused, each of the three');
check($has('wdh_f', "must be a .js file under plugins/wdh_f/assets/") && $has('wdh_f', "names a 'class' or a 'script'"),
	'a client re-seal entry needs a model or a script of the plugin\'s own');
check($has('wdh_f', 'both foreground and on the long lane'), 'deferred work cannot be both foreground and long');
check($has('wdh_f', "must be a tag this plugin lists under contracts 'file_source'"), 'a file hook names a tag of the plugin\'s own');
check($has('wdh_f', 'is not a model'), 'a re-sealed model is a model');
check(!isset(VaultDeclaredHooks::get()['decrypt'][File::SOURCE_DRIVE]) && !VaultDeclaredHooks::sourceBlocked(File::SOURCE_DRIVE),
	'an entry naming core\'s tag is not used, and core\'s files are still served');

PluginContracts::resetForTests();
FileSourceDeclarations::usePluginDirForTest(null);
VaultConsumers::resetForTests();
VaultUnlock::resetForTests();
VaultDeferredWork::resetForTests(true);

harness_finish();
