<?php
/** @joinery-test
 * name: joinery_ai_ai_host_profiles
 * tier: safe
 * env: any
 * needs: []
 */
/**
 * ai_host_profiles.json: what a paired Mac is told to run
 * (specs/joinery_ai_mac_host_installer.md D7, D12).
 *
 *  - the file parses and every profile names a model, a minimum memory and a source
 *  - a Hugging Face source is pinned: a 40-hex revision, and each file a path,
 *    a size and a 64-hex SHA-256 (the digest Ollama stores it under)
 *  - an Ollama source names a tag that is the profile's model
 *  - a Mac takes the largest profile it meets; one below every profile gets none
 *  - every Ollama setting is an OLLAMA_ name, and Ollama's cloud is off
 *  - every profile's model is graded by the reference file, not the size ladder
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$raw = json_decode((string)file_get_contents(PathHelper::getIncludePath(AiHostProfiles::FILE)), true);
check(is_array($raw) && !empty($raw['profiles']), 'ai_host_profiles.json parses and lists profiles', json_last_error_msg());

$bad = array();
$keys = array();
foreach (AiHostProfiles::all() as $p) {
	$k = (string)($p['key'] ?? '');
	if ($k === '' || isset($keys[$k])) $bad[] = "profile key '$k' missing or repeated";
	$keys[$k] = true;
	if ((int)($p['min_memory_gb'] ?? 0) <= 0) $bad[] = "$k: no min_memory_gb";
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
				$sum += (int)($f['size'] ?? 0);
			}
			if (abs($sum - (int)($p['download_bytes'] ?? 0)) > 1000000) $bad[] = "$k: download_bytes is not the files' total ($sum)";
			break;
		default:
			$bad[] = "$k: source kind '" . ($src['kind'] ?? '') . "' is not ollama or huggingface";
	}
}
check(!$bad, 'every profile is complete and every download pinned', implode('; ', $bad));

$min = AiHostProfiles::minimumMemoryGb();
check($min !== null && AiHostProfiles::forMemory($min - 1) === null, 'a Mac below every profile gets none');
$all = AiHostProfiles::all();
$top = end($all);
check(AiHostProfiles::forMemory(512)['key'] === $top['key'], 'a large Mac takes the largest profile');
check(AiHostProfiles::forMemory(32)['model'] === 'qwen4-35b-a3b-ud-q3kxl' && AiHostProfiles::forMemory(16)['model'] === 'qwen3.5:9b-nvfp4',
	'32 GB takes the 35B, 16 GB the 9B');

$env = AiHostProfiles::ollamaEnv();
check(count($env) === count((array)$raw['ollama_env']), 'every Ollama setting is an OLLAMA_ name');
check(($env['OLLAMA_NO_CLOUD'] ?? '') === 'true', 'Ollama\'s cloud models are switched off');

$ungraded = array();
foreach (AiHostProfiles::all() as $p) {
	if (AiEndpointRegistry::referenceEntryFor((string)$p['model']) === null) $ungraded[] = $p['model'];
}
check(!$ungraded, 'every profile model has a reference entry', implode(', ', $ungraded));

harness_finish();
