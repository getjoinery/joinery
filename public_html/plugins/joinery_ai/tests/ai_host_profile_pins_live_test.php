<?php
/** @joinery-test
 * name: joinery_ai_ai_host_profile_pins_live
 * tier: live
 * env: any
 * needs: []
 * timeout: 120
 */
/**
 * Every Hugging Face file ai_host_profiles.json pins still answers, at its
 * pinned revision, with the size and SHA-256 the file states
 * (specs/joinery_ai_mac_host_installer.md D12, WP6). A Mac refuses a file
 * whose digest differs, so a pin that drifts would stop every new Mac at its
 * download; this finds it first. Reads Hugging Face's public tree listing
 * only, nothing is downloaded.
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

foreach (AiHostProfiles::all() as $p) {
	$src = $p['source'] ?? array();
	if (($src['kind'] ?? '') !== 'huggingface') continue;
	section($p['key']);
	$listed = array();
	$dirs = array_unique(array_map(function ($f) { $d = dirname((string)$f['path']); return $d === '.' ? '' : $d; }, $src['files']));
	foreach ($dirs as $dir) {
		$url = 'https://huggingface.co/api/models/' . $src['repo'] . '/tree/' . $src['revision'] . ($dir === '' ? '' : '/' . $dir);
		$ch = curl_init($url);
		curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_USERAGENT => 'joinery-test'));
		$body = curl_exec($ch);
		$code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
		curl_close($ch);
		check($code === 200, "the listing at the pinned revision answers ($dir)", "HTTP $code");
		foreach ((array)json_decode((string)$body, true) as $entry) {
			if (isset($entry['path'])) $listed[$entry['path']] = $entry;
		}
	}
	foreach ($src['files'] as $f) {
		$e = $listed[$f['path']] ?? null;
		check($e !== null && (int)($e['lfs']['size'] ?? $e['size'] ?? -1) === (int)$f['size']
			&& (string)($e['lfs']['oid'] ?? '') === (string)$f['sha256'],
			$f['path'] . ' has the pinned size and SHA-256', json_encode($e['lfs'] ?? null));
	}
}

harness_finish();
