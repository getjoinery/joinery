<?php
/**
 * AiHostProfiles — reads ai_host_profiles.json: which model a paired computer
 * runs for its memory, and the Ollama settings every paired computer uses.
 *
 * A profile lists only what was measured. A computer takes the profile with
 * the highest min_memory_gb it meets; one below every profile gets none and
 * is told why.
 *
 * @version 1.1.0 - installer() and downloadHtml(): the Joinery Local AI installer this code names (local_ai_app.json)
 * @version 1.0.0
 */
class AiHostProfiles {

	const FILE = 'plugins/joinery_ai/ai_host_profiles.json';

	/** @var array|null */
	private static $data = null;

	/** @var array|null stand-in for the shipped file in tests */
	private static $data_for_tests = null;

	private static function data(): array {
		if (self::$data_for_tests !== null) {
			return self::$data_for_tests;
		}
		if (self::$data === null) {
			$raw = @file_get_contents(PathHelper::getIncludePath(self::FILE));
			$decoded = is_string($raw) ? json_decode($raw, true) : null;
			self::$data = is_array($decoded) ? $decoded : array();
		}
		return self::$data;
	}

	/** Every profile, smallest first. */
	public static function all(): array {
		$profiles = array_values(array_filter((array)(self::data()['profiles'] ?? array()), 'is_array'));
		usort($profiles, function ($a, $b) { return (int)($a['min_memory_gb'] ?? 0) <=> (int)($b['min_memory_gb'] ?? 0); });
		return $profiles;
	}

	/** The profile for a computer with $memory_gb of memory, or null when it is below every profile. */
	public static function forMemory(int $memory_gb): ?array {
		$chosen = null;
		foreach (self::all() as $p) {
			if ($memory_gb >= (int)($p['min_memory_gb'] ?? PHP_INT_MAX)) {
				$chosen = $p;
			}
		}
		return $chosen;
	}

	/** The smallest memory any profile takes, for the refusal message. */
	public static function minimumMemoryGb(): ?int {
		$all = self::all();
		return $all ? (int)($all[0]['min_memory_gb'] ?? 0) : null;
	}

	/** Environment every paired computer starts its Ollama with. @return array<string,string> */
	public static function ollamaEnv(): array {
		$env = array();
		foreach ((array)(self::data()['ollama_env'] ?? array()) as $k => $v) {
			if (preg_match('/^OLLAMA_[A-Z_]+$/', (string)$k)) {
				$env[(string)$k] = (string)$v;
			}
		}
		return $env;
	}

	/**
	 * The Joinery Local AI installer this site's code names
	 * (local_ai_app.json, written by the Mac build), or null when none is
	 * named yet. The file is served through /utils/local_ai_app.
	 *
	 * @return array{version:string, file:string, size:int, sha256:string, signed:bool}|null
	 */
	public static function installer(): ?array {
		$v = json_decode((string)@file_get_contents(__DIR__ . '/../local_ai_app.json'), true);
		if (!is_array($v) || !preg_match('/^JoineryLocalAI-\d+\.\d+\.\d+(-[a-z]+\.\d+)?-macos-arm64\.pkg$/', (string)($v['file'] ?? ''))
			|| !preg_match('/^[0-9a-f]{64}$/', (string)($v['sha256'] ?? '')) || (int)($v['size'] ?? 0) <= 0) {
			return null;
		}
		return array('version' => (string)($v['version'] ?? ''), 'file' => (string)$v['file'], 'size' => (int)$v['size'],
			'sha256' => (string)$v['sha256'], 'signed' => !empty($v['signed']));
	}

	/** The download button and what to expect, or a line saying it is not out yet. */
	public static function downloadHtml(): string {
		$pin = self::installer();
		// The download address is core's; a plugin that arrived before its core
		// update would otherwise offer a button that leads to a 404.
		if ($pin === null || !is_file(PathHelper::getBasePath() . 'utils/local_ai_app.php')) {
			return '<p class="jy-muted">The Joinery Local AI installer is not published yet.</p>';
		}
		$html = '<p><a class="btn btn-primary" href="/utils/local_ai_app?file=' . rawurlencode($pin['file']) . '">'
			. 'Download Joinery Local AI' . ($pin['version'] !== '' ? ' ' . htmlspecialchars($pin['version']) : '') . '</a> '
			. '<span class="jy-muted">' . (int)round($pin['size'] / 1048576) . ' MB</span></p>';
		if (!$pin['signed']) {
			$html .= '<p class="jy-muted">Open the downloaded file. The first time, macOS says it cannot check it: open '
				. '<em>System Settings &gt; Privacy &amp; Security</em>, choose <em>Open Anyway</em> beside its name, and run it again.</p>';
		}
		return $html;
	}

	/** Stand in for the shipped file; null goes back to it. */
	public static function setDataForTests(?array $data): void {
		self::$data_for_tests = $data;
	}
}
?>
