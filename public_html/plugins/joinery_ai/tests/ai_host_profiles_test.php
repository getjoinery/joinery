<?php
/** @joinery-test
 * name: joinery_ai_ai_host_profiles
 * tier: safe
 * env: any
 * needs: []
 */
/**
 * ai_host_profiles.json: what a paired computer is told to run
 * (specs/joinery_ai_mac_host_installer.md D7, D12; specs/joinery_local_ai_windows.md W5).
 *
 *  - the file parses and every profile names a model, a minimum memory and a source
 *  - a Hugging Face source is pinned: a 40-hex revision, and each file a path,
 *    a size and a 64-hex SHA-256 (the digest Ollama stores it under)
 *  - a file left out on small graphics cards names the card size as whole GB
 *  - an Ollama source names a tag that is the profile's model
 *  - the file ranks the profiles, smallest model first, for Macs and for PCs
 *  - a Mac takes the last profile it meets; one below every profile gets none
 *  - a profile for PCs only is never a Mac's
 *  - a profile whose model cannot do everything says what, and so do the pages
 *  - a Windows PC is matched on the windows block (card and main memory); one
 *    below it gets none and the sentence saying what it lacks
 *  - every Ollama setting is an OLLAMA_ name, and Ollama's cloud is off
 *  - a profile's own settings go to a Mac that takes it, and to no Windows PC
 *  - every profile's model is graded by the reference file, not the size ladder
 *  - the Joinery Local AI app's copy of the file is the same
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$raw = json_decode((string)file_get_contents(PathHelper::getIncludePath(AiHostProfiles::FILE)), true);
check(is_array($raw) && !empty($raw['profiles']), 'ai_host_profiles.json parses and lists profiles', json_last_error_msg());

$bad = array();
$keys = array();
$optional = array_values((array)($raw['optional'] ?? array()));
foreach (array_merge(AiHostProfiles::all(), $optional) as $p) {
	$k = (string)($p['key'] ?? '');
	if ($k === '' || isset($keys[$k])) $bad[] = "profile key '$k' missing or repeated";
	$keys[$k] = true;
	if (array_key_exists('min_memory_gb', $p) ? (!is_int($p['min_memory_gb']) || $p['min_memory_gb'] <= 0) : !isset($p['windows'])) $bad[] = "$k: no min_memory_gb, and no windows block";
	if (array_key_exists('cannot', $p) && (trim((string)$p['cannot']) === '' || preg_match('/[.]$|^[A-Z]/', (string)$p['cannot']))) $bad[] = "$k: cannot is not a few words that follow 'to'";
	if (trim((string)($p['model'] ?? '')) === '') $bad[] = "$k: no model";
	if ((int)($p['download_bytes'] ?? 0) <= 0) $bad[] = "$k: no download_bytes";
	$src = $p['source'] ?? array();
	switch ((string)($src['kind'] ?? '')) {
		case 'ollama':
			if ((string)($src['tag'] ?? '') !== (string)$p['model']) $bad[] = "$k: the Ollama tag is not the profile's model";
			break;
		case 'huggingface':
			if (!preg_match('#^[\w.\-]+/[\w.\-]+$#', (string)($src['repo'] ?? ''))) $bad[] = "$k: repo";
			if (!preg_match('/^[0-9a-f]{40}$/', (string)($src['revision'] ?? ''))) $bad[] = "$k: revision is not a pinned commit";
			if (empty($src['files'])) $bad[] = "$k: no files";
			$sum = 0;
			foreach ((array)($src['files'] ?? array()) as $f) {
				if (trim((string)($f['path'] ?? '')) === '' || strpos((string)$f['path'], '..') !== false) $bad[] = "$k: a file path";
				if ((int)($f['size'] ?? 0) <= 0) $bad[] = "$k: " . ($f['path'] ?? '?') . ' has no size';
				if (!preg_match('/^[0-9a-f]{64}$/', (string)($f['sha256'] ?? ''))) $bad[] = "$k: " . ($f['path'] ?? '?') . ' has no SHA-256';
				if (array_key_exists('skip_if_gpu_memory_gb_at_most', $f) && (!is_int($f['skip_if_gpu_memory_gb_at_most']) || $f['skip_if_gpu_memory_gb_at_most'] <= 0)) $bad[] = "$k: " . ($f['path'] ?? '?') . ' has a card size that is not a whole number of GB';
				$sum += (int)($f['size'] ?? 0);
			}
			if (abs($sum - (int)($p['download_bytes'] ?? 0)) > 1000000) $bad[] = "$k: download_bytes is not the files' total ($sum)";
			break;
		default:
			$bad[] = "$k: source kind '" . ($src['kind'] ?? '') . "' is not ollama or huggingface";
	}
}
check(!$bad, 'every profile is complete and every download pinned', implode('; ', $bad));

// The app's source is beside public_html in the project, and not on a site.
$apps_copy = dirname(rtrim(PathHelper::getBasePath(), '/')) . '/sync/jla/ai_host_profiles.json';
if (is_file($apps_copy)) {
	check(file_get_contents($apps_copy) === file_get_contents(PathHelper::getIncludePath(AiHostProfiles::FILE)),
		'the app carries the same list (copy ai_host_profiles.json to sync/jla/, and the app needs a new version)');
}

$all = AiHostProfiles::all();
$ranked = function (array $sizes) { $s = array_values($sizes); $sorted = $s; sort($sorted); return count($s) > 1 && $s === $sorted && count(array_unique($s)) === count($s); };
$mac_sizes = array_column($all, 'min_memory_gb');
$pc_sizes = array_column(array_column($all, 'windows'), 'min_total_gb');
check($ranked($mac_sizes) && $ranked($pc_sizes), 'each profile asks more than the one before it, of a Mac and of a PC', json_encode(array($mac_sizes, $pc_sizes)));
$min = (int)min($mac_sizes);
check($min > 0 && AiHostProfiles::forComputer('macos', $min - 1, null, null) === null, 'a Mac below every profile gets none');
check(AiHostProfiles::shortfall('macos', $min - 1, null, null) === "This Mac needs $min GB of memory or more (it has " . ($min - 1) . ').',
	'and is told what it lacks', (string)AiHostProfiles::shortfall('macos', $min - 1, null, null));
$top = end($all);
check(AiHostProfiles::forComputer('macos', 512, null, null)['key'] === $top['key'], 'a large Mac takes the largest profile');
check(AiHostProfiles::forComputer('macos', 32, null, null)['model'] === 'qwen4-35b-a3b-ud-q3kxl' && AiHostProfiles::forComputer('macos', 16, null, null)['model'] === 'qwen3.5:9b-nvfp4',
	'32 GB takes the 35B, 16 GB the 9B');
check(AiHostProfiles::forComputer('macos', 8, null, null)['model'] === 'gemma4:e2b-it-qat' && AiHostProfiles::forComputer('macos', 12, null, null)['model'] === 'gemma4:e2b-it-qat',
	'8 GB takes Gemma E2B');
check(AiHostProfiles::forComputer('macos', 32, 4, 'NVIDIA x')['model'] === 'qwen4-35b-a3b-ud-q3kxl' && AiHostProfiles::forComputer('', 16, null, null)['model'] === 'qwen3.5:9b-nvfp4'
	&& AiHostProfiles::shortfall('macos', 32, null, null) === null,
	'a Mac (or a computer that names no platform) is matched on memory alone, a card or none');

// ---------------------------------------------------------------------------
section('A Windows PC: the windows block');
// ---------------------------------------------------------------------------
$wbad = array();
$with_windows = 0;
foreach (AiHostProfiles::all() as $p) {
	if (!array_key_exists('windows', $p)) continue;
	$with_windows++;
	$w = $p['windows'];
	$k = (string)$p['key'];
	if (!is_array($w)) { $wbad[] = "$k: windows is not an object"; continue; }
	foreach (array('min_total_gb', 'min_memory_gb', 'min_gpu_memory_gb') as $f) {
		if (!is_int($w[$f] ?? null) || $w[$f] <= 0) $wbad[] = "$k: windows.$f is not a whole number of GB";
	}
	if (is_int($w['min_total_gb'] ?? null) && is_int($w['min_memory_gb'] ?? null) && is_int($w['min_gpu_memory_gb'] ?? null)
			&& $w['min_total_gb'] < $w['min_memory_gb'] + $w['min_gpu_memory_gb']) $wbad[] = "$k: windows.min_total_gb is below its two parts";
	if (!in_array($w['gpu'] ?? null, array('nvidia'), true)) $wbad[] = "$k: windows.gpu names no maker measured (nvidia)";
	$extra = array_diff(array_keys($w), array('min_total_gb', 'min_memory_gb', 'min_gpu_memory_gb', 'gpu', 'no_card_min_memory_gb'));
	if (array_key_exists('no_card_min_memory_gb', $w) && (!is_int($w['no_card_min_memory_gb']) || $w['no_card_min_memory_gb'] <= (int)($w['min_memory_gb'] ?? 0))) $wbad[] = "$k: windows.no_card_min_memory_gb is no whole number of GB above min_memory_gb";
	if ($extra) $wbad[] = "$k: windows has unknown keys " . implode(', ', $extra);
}
check($with_windows > 0 && !$wbad, 'every windows block is whole', implode('; ', $wbad));
$q35 = null;
foreach (AiHostProfiles::all() as $p) if ($p['model'] === 'qwen4-35b-a3b-ud-q3kxl') $q35 = $p;
check(($q35['windows'] ?? null) === array('min_total_gb' => 48, 'min_memory_gb' => 16, 'min_gpu_memory_gb' => 6, 'gpu' => 'nvidia'),
	'the 35B asks a PC for 48 GB together, 16 GB of main memory and an NVIDIA card with 6 GB', json_encode($q35['windows'] ?? null));
$by = array_column(AiHostProfiles::all(), null, 'key');
check(isset($by['qwen35-9b']) && !isset($by['qwen35-9b']['windows']) && ($by['qwen35-9b-pc']['windows'] ?? null) === array('min_total_gb' => 24, 'min_memory_gb' => 16, 'min_gpu_memory_gb' => 8, 'gpu' => 'nvidia')
	&& !isset($by['qwen35-9b-pc']['min_memory_gb']), 'the 9B has a build for Macs and one for PCs, which asks for an NVIDIA card with 8 GB and 16 GB of main memory');
check(($by['gemma4-e2b']['windows'] ?? null) === array('min_total_gb' => 12, 'min_memory_gb' => 8, 'min_gpu_memory_gb' => 4, 'gpu' => 'nvidia', 'no_card_min_memory_gb' => 16),
	'Gemma E2B asks a PC for an NVIDIA card with 4 GB and 8 GB of main memory, or 16 GB with no card', json_encode($by['gemma4-e2b']['windows'] ?? null));
check(strpos((string)$raw['_comment'], 'windows') !== false && strpos((string)$raw['_comment'], 'T1000') !== false
	&& strpos((string)$raw['_comment'], 'not measurements') !== false, 'the file says the windows numbers are defaults and what was measured');

// ---------------------------------------------------------------------------
section('A Windows PC: which profile, or what it lacks');
// ---------------------------------------------------------------------------
$card = 'NVIDIA T1000 8GB';
foreach (array(array(6, 48), array(8, 64), array(16, 32), array(32, 16)) as list($gpu_gb, $mem)) {
	$p = AiHostProfiles::forComputer('windows', $mem, $gpu_gb, $card);
	check(($p['model'] ?? '') === 'qwen4-35b-a3b-ud-q3kxl' && AiHostProfiles::shortfall('windows', $mem, $gpu_gb, $card) === null,
		"a {$gpu_gb} GB card with {$mem} GB takes the 35B", json_encode($p['key'] ?? null));
}
foreach (array('qwen3.5:9b-q4km' => array(array(8, 16), array(8, 32), array(24, 16), array(12, 32)),
	'gemma4:e2b-it-qat' => array(array(4, 8), array(6, 16), array(6, 32), array(4, 64), array(32, 8))) as $model => $pcs) {
	foreach ($pcs as list($gpu_gb, $mem)) {
		$p = AiHostProfiles::forComputer('windows', $mem, $gpu_gb, $card);
		check(($p['model'] ?? '') === $model, "a {$gpu_gb} GB card with {$mem} GB takes $model", json_encode($p['key'] ?? null));
	}
}
$cases = array(
	array('4 GB card, 4 GB',   4,  4,    $card,               'This PC needs 8 GB of main memory or more (it has 4).'),
	array('a 2 GB card, 8 GB', 8,  2,    'NVIDIA T400',       'This PC needs 16 GB of main memory or more (it has 8), or an NVIDIA graphics card with 4 GB or more (its card has 2 GB).'),
	array('no card, 8 GB',     8,  null, null,                'This PC needs 16 GB of main memory or more (it has 8), or an NVIDIA graphics card with 4 GB or more.'),
	array('a card of another maker, 12 GB', 12, 16, 'AMD Radeon RX 7800', 'This PC needs 16 GB of main memory or more (it has 12), or an NVIDIA graphics card with 4 GB or more.'),
);
foreach ($cases as list($label, $mem, $gpu_gb, $gpu, $want)) {
	$said = AiHostProfiles::shortfall('windows', $mem, $gpu_gb, $gpu);
	check(AiHostProfiles::forComputer('windows', $mem, $gpu_gb, $gpu) === null && $said === $want,
		"$label takes nothing and is told so", (string)$said);
}
check(AiHostProfiles::forComputer('Windows', 64, 8, $card) !== null, 'the platform is read without regard to case');
foreach (array(array('no card, 16 GB', 16, null, null), array('no card, 128 GB', 128, null, null), array('a 2 GB card, 16 GB', 16, 2, 'NVIDIA T400'),
	array('a card of another maker, 32 GB', 32, 16, 'AMD Radeon RX 7800')) as list($label, $mem, $gpu_gb, $gpu)) {
	$p = AiHostProfiles::forComputer('windows', $mem, $gpu_gb, $gpu);
	check(($p['key'] ?? '') === 'gemma4-e2b' && AiHostProfiles::shortfall('windows', $mem, $gpu_gb, $gpu) === null, "$label takes Gemma E2B on its processor", json_encode($p['key'] ?? null));
}
AiHostProfiles::setDataForTests(array('profiles' => array(array('key' => 'card-only', 'model' => 'm', 'windows' => array('min_total_gb' => 48, 'min_memory_gb' => 16, 'min_gpu_memory_gb' => 6, 'gpu' => 'nvidia')))));
check(AiHostProfiles::forComputer('windows', 128, null, null) === null
	&& AiHostProfiles::shortfall('windows', 32, null, null) === 'This PC needs an NVIDIA graphics card with 6 GB or more, and 48 GB of graphics and main memory together (it has 32).',
	'a profile that does not say it runs without a card needs the card however much memory there is', (string)AiHostProfiles::shortfall('windows', 32, null, null));
check(AiHostProfiles::requirement('windows') === 'Requires an NVIDIA graphics card with at least 6 GB of VRAM, and 42 GB of system RAM.', 'and so does its requirement', (string)AiHostProfiles::requirement('windows'));

AiHostProfiles::setDataForTests(array('profiles' => array(array('key' => 'mac-only', 'min_memory_gb' => 16, 'model' => 'm'))));
check(AiHostProfiles::forComputer('windows', 128, 24, $card) === null
	&& AiHostProfiles::shortfall('windows', 128, 24, $card) === 'No model this site offers runs on a Windows PC yet.',
	'a profile without a windows block is never offered to a PC');
check(AiHostProfiles::requirement('windows') === null && AiHostProfiles::requirement('macos') === 'Requires Apple silicon and at least 16 GB of memory.',
	'a model that can do everything adds no second sentence', (string)AiHostProfiles::requirement('macos'));
AiHostProfiles::setDataForTests(array('profiles' => array(array('key' => 'pc-only', 'model' => 'm', 'windows' => array('min_total_gb' => 12, 'min_memory_gb' => 8, 'min_gpu_memory_gb' => 4, 'gpu' => 'nvidia')))));
check(AiHostProfiles::forComputer('macos', 512, null, null) === null && AiHostProfiles::requirement('macos') === null
	&& AiHostProfiles::shortfall('macos', 512, null, null) === 'This site offers no model for a computer of its own yet.', 'nor one without min_memory_gb to a Mac');
AiHostProfiles::setDataForTests(null);

$takes = (int)(AiHostProfiles::installers()['macos']['min_memory_gb'] ?? 0);
$mac_line = $takes >= 16 ? 'Requires Apple silicon and at least ' . $takes . ' GB of memory.' : 'Requires Apple silicon and at least 8 GB of memory. To check mail for phishing it needs 16 GB.';
check($takes > 0, 'the Mac installer says the least memory it takes');
check(AiHostProfiles::requirement('windows') === 'Requires at least 16 GB of system RAM, or an NVIDIA graphics card with at least 4 GB of VRAM, and 8 GB of system RAM. To check mail for phishing it needs an NVIDIA card with 8 GB of VRAM and 16 GB of RAM.'
	&& AiHostProfiles::requirement('macos') === $mac_line, 'the requirement lines read from the profiles, a Mac\'s never below what the installer takes',
	AiHostProfiles::requirement('windows') . ' ' . AiHostProfiles::requirement('macos'));
check(AiHostProfiles::forComputer('windows', 8, 4, $card)['key'] === 'gemma4-e2b' && AiHostProfiles::forComputer('windows', 16, 8, $card)['key'] === 'qwen35-9b-pc',
	'and a PC that has what each sentence asks gets that model');
$graded = array();
foreach (AiHostProfiles::all() as $p) {
	$capable = AiModelRequirement::tierRank(AiEndpointRegistry::referenceEntryFor((string)$p['model'])['tier'] ?? '') >= AiModelRequirement::tierRank(AiModelRequirement::TIER_CAPABLE);
	if ($capable === (AiHostProfiles::cannot((string)$p['key']) !== null)) $graded[] = $p['key'];
}
check(!$graded && AiHostProfiles::cannot('') === null && AiHostProfiles::cannot('gone') === null,
	'a profile says its model cannot check for phishing exactly when the grade keeps that job from it', implode(', ', $graded));

// ---------------------------------------------------------------------------
section('Models offered beside a computer\'s own');
// ---------------------------------------------------------------------------
$obad = array();
$own_models = array_column(AiHostProfiles::all(), 'model');
foreach ($optional as $o) {
	$k = (string)($o['key'] ?? '');
	if (trim((string)($o['label'] ?? '')) === '' || trim((string)($o['about'] ?? '')) === '') $obad[] = "$k: no label or about";
	if (in_array($o['model'] ?? '', $own_models, true)) $obad[] = "$k: is already a profile's own model";
	if (!in_array($o['thinking'] ?? 'optional', array('optional', 'always'), true)) $obad[] = "$k: thinking";
	$files = (array)($o['source']['files'] ?? array());
	if ($files && !array_filter($files, function ($f) { return !isset($f['role']); })) $obad[] = "$k: only helper files";
	foreach ($files as $f) if (isset($f['role']) && $f['role'] !== 'draft') $obad[] = "$k: an unknown file role";
}
check($optional && !$obad, 'each has its words and its files', implode('; ', $obad));
$offered = function (...$c) { return array_column(AiHostProfiles::optionalFor(...$c), 'model'); };
check($offered('macos', 32, null, null) === array('muse-glimmer-1.5-30b') && AiHostProfiles::forComputer('macos', 32, null, null)['model'] === 'qwen4-35b-a3b-ud-q3kxl',
	'a 32 GB Mac runs Qwen4 as its own model and is offered Muse beside it', json_encode($offered('macos', 32, null, null)));
check($offered('macos', 24, null, null) === array(), 'a Mac with less memory is not offered it');
check($offered('windows', 128, 24, $card) === array(), 'nor is a PC: it was never measured on one');

// ---------------------------------------------------------------------------
section('The hash beside each download');
// ---------------------------------------------------------------------------
$pins = AiHostProfiles::installers();
check(isset($pins['macos'], $pins['windows']), 'both installers are named', implode(', ', array_keys($pins)));
foreach (array('in full' => AiHostProfiles::downloadHtml(), 'in the setup wizard' => AiHostProfiles::downloadHtml(true)) as $where => $html) {
	$missing = array();
	foreach ($pins as $platform => $pin) {
		$command = $platform === 'windows' ? 'Get-FileHash "$HOME\\Downloads\\' . $pin['file'] . '"' : 'shasum -a 256 ~/Downloads/' . $pin['file'];
		if (strpos($html, '>' . $pin['sha256'] . '<') === false) $missing[] = "$platform hash";
		if (strpos($html, '>' . htmlspecialchars($command) . '<') === false) $missing[] = "$platform command";
	}
	check(substr_count($html, 'Requires at least 16 GB of system RAM, or an NVIDIA') === 1 && substr_count($html, 'Requires Apple') === 1, "what each computer needs is said once $where");
	check(!$missing, "each installer's SHA-256 and the command to compare it are shown $where", implode(', ', $missing));
}

$env = AiHostProfiles::ollamaEnv(null, 'macos');
check(count($env) === count((array)$raw['ollama_env']), 'every Ollama setting is an OLLAMA_ name');
check(($env['OLLAMA_NO_CLOUD'] ?? '') === 'true', 'Ollama\'s cloud models are switched off');

// What each kind of computer is really given, by the profile it takes.
$envFor = function (string $platform, int $memory_gb, ?int $gpu_gb = null, ?string $gpu = null) {
	return AiHostProfiles::ollamaEnv(AiHostProfiles::forComputer($platform, $memory_gb, $gpu_gb, $gpu), $platform);
};
$window = array('OLLAMA_CONTEXT_LENGTH' => '131072');
check($envFor('macos', 32) === array_merge($env, $window), 'a 32 GB Mac gets the 131,072-token window, and every other setting as it is', json_encode($envFor('macos', 32)));
check($envFor('macos', 128) === array_merge($env, $window), 'and so does a larger Mac');
check($env['OLLAMA_CONTEXT_LENGTH'] === '24576' && $envFor('macos', 16) === $env, 'a 16 GB Mac keeps the smaller window', json_encode($envFor('macos', 16)));
check($envFor('macos', 8) === $env, 'and so does an 8 GB one', json_encode($envFor('macos', 8)));
$pc = array('windows', 64, 8, 'NVIDIA T1000');
check((AiHostProfiles::forComputer(...$pc)['ollama_env'] ?? array()) === $window && $envFor(...$pc) === $env,
	'a Windows PC keeps it too, though its profile has a larger one for a Mac', json_encode($envFor(...$pc)));
$bad = array();
foreach (AiHostProfiles::all() as $p) {
	foreach ((array)($p['ollama_env'] ?? array()) as $k => $v) {
		if (!preg_match('/^OLLAMA_[A-Z_]+$/', (string)$k) || !is_string($v)) $bad[] = $p['key'] . ": $k";
	}
}
check(!$bad, 'every setting inside a profile is an OLLAMA_ name with a text value', implode(', ', $bad));

$ungraded = array();
foreach (array_merge(AiHostProfiles::all(), $optional) as $p) {
	if (AiEndpointRegistry::referenceEntryFor((string)$p['model']) === null) $ungraded[] = $p['model'];
}
check(!$ungraded, 'every profile model has a reference entry', implode(', ', $ungraded));

harness_finish();
