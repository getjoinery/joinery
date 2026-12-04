<?php
/**
 * AiHostProfiles — reads ai_host_profiles.json: which model a paired computer
 * runs for its memory, and the Ollama settings every paired computer uses.
 *
 * A profile lists only what was measured. A computer takes the profile with
 * the highest min_memory_gb it meets; one below every profile gets none and
 * is told why.
 *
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

	/** Stand in for the shipped file; null goes back to it. */
	public static function setDataForTests(?array $data): void {
		self::$data_for_tests = $data;
	}
}
?>
