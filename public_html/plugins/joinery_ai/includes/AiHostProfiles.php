<?php
/**
 * AiHostProfiles — reads ai_host_profiles.json: which model a paired computer
 * runs for its memory (and, on a Windows PC, its graphics card), and the
 * Ollama settings every paired computer uses.
 *
 * The file lists the profiles smallest model first and a computer takes the last
 * one it meets; one below every profile gets none and is told what it lacks
 * (shortfall()). A Mac, or any platform but Windows, is matched on
 * min_memory_gb, and a profile without it is for PCs only; a Windows PC on the
 * profile's `windows` block, and a profile without one is never offered to a PC.
 *
 * The Joinery Local AI app has the same rules and a copy of the file, for a
 * computer no site gives a profile (sync/jla/src/profiles.rs): change both.
 *
 * @version 1.8.0 - a PC with no graphics card, by its main memory alone (no_card_min_memory_gb)
 * @version 1.7.0 - the file's order ranks the profiles; cannot() and what a larger computer adds in requirement()
 * @version 1.6.0 - requirement() is one sentence per platform, said once under its download button
 * @version 1.5.1 - the app downloads its model without being paired
 * @version 1.5.0 - downloadHtml() shows each installer's SHA-256 and how to compare it
 * @version 1.4.0 - optionalFor(): models offered to a computer beside its own
 * @version 1.3.0 - downloadHtml(true): the brief form, buttons in a row with the detail folded away
 * @version 1.2.0 - forComputer() and shortfall() (Windows PCs by card and memory); installers() per platform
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

	/** Every profile, smallest model first, as the file lists them. */
	public static function all(): array {
		return array_values(array_filter((array)(self::data()['profiles'] ?? array()), 'is_array'));
	}

	/** What the model of a profile is not good enough for ("check mail for phishing"), or null. */
	public static function cannot(string $key): ?string {
		foreach (self::all() as $p) {
			if ($key !== '' && ($p['key'] ?? null) === $key) {
				return trim((string)($p['cannot'] ?? '')) ?: null;
			}
		}
		return null;
	}

	/**
	 * The profile for a computer, or null when it is below every profile it
	 * could take. A Windows PC is matched against each profile's `windows`
	 * block (graphics card and main memory); a profile without one is never
	 * offered to a PC. Every other platform is matched on its memory against
	 * the top-level min_memory_gb.
	 */
	public static function forComputer(string $platform, int $memory_gb, ?int $gpu_memory_gb, ?string $gpu): ?array {
		$chosen = null;
		foreach (self::all() as $p) {
			if (self::meets($p, $platform, $memory_gb, $gpu_memory_gb, $gpu)) {
				$chosen = $p;
			}
		}
		return $chosen;
	}

	/**
	 * The models a computer may have beside its own one, matched as a profile
	 * is. The app asks the person about each, once there is disk for it.
	 *
	 * @return array[]
	 */
	public static function optionalFor(string $platform, int $memory_gb, ?int $gpu_memory_gb, ?string $gpu): array {
		$out = array();
		foreach ((array)(self::data()['optional'] ?? array()) as $p) {
			if (is_array($p) && self::meets($p, $platform, $memory_gb, $gpu_memory_gb, $gpu)) {
				$out[] = $p;
			}
		}
		return $out;
	}

	/** Does a computer meet what one entry asks? */
	private static function meets(array $p, string $platform, int $memory_gb, ?int $gpu_memory_gb, ?string $gpu): bool {
		if (self::isWindows($platform)) {
			$w = $p['windows'] ?? null;
			return is_array($w) && !self::windowsLacks($w, $memory_gb, $gpu_memory_gb, $gpu);
		}
		return $memory_gb >= (int)($p['min_memory_gb'] ?? PHP_INT_MAX);
	}

	/**
	 * What this computer lacks for the smallest profile it could take, as a
	 * whole sentence for the person ("This PC needs 16 GB of main memory or
	 * more (it has 8), or an NVIDIA graphics card with 4 GB or more."), or null
	 * when a profile fits.
	 */
	public static function shortfall(string $platform, int $memory_gb, ?int $gpu_memory_gb, ?string $gpu): ?string {
		if (self::forComputer($platform, $memory_gb, $gpu_memory_gb, $gpu) !== null) {
			return null;
		}
		if (self::isWindows($platform)) {
			$w = self::smallestWindows();
			if ($w === null) {
				return 'No model this site offers runs on a Windows PC yet.';
			}
			$bare = self::cardFits($w, $gpu_memory_gb, $gpu) ? 0 : (int)($w['no_card_min_memory_gb'] ?? 0);
			return 'This PC needs ' . ($bare > 0 ? $bare . ' GB of main memory or more (it has ' . $memory_gb . '), or ' : '')
				. implode(', and ', self::windowsLacks($w, $memory_gb, $gpu_memory_gb, $gpu)) . '.';
		}
		$least = self::smallestMemory();
		if ($least === null) {
			return 'This site offers no model for a computer of its own yet.';
		}
		return (strtolower($platform) === 'macos' ? 'This Mac' : 'This computer') . ' needs '
			. $least . ' GB of memory or more (it has ' . $memory_gb . ').';
	}

	/** The memory in GB the smallest profile asks of a Mac, or null when none runs there. */
	private static function smallestMemory(bool $whole = false): ?int {
		$sizes = array();
		foreach (self::all() as $p) {
			if (isset($p['min_memory_gb']) && !($whole && !empty($p['cannot']))) $sizes[] = (int)$p['min_memory_gb'];
		}
		return $sizes ? min($sizes) : null;
	}

	/**
	 * The smallest profile's windows block, or null when no profile has one.
	 * $whole passes over a profile whose model cannot do everything.
	 */
	public static function smallestWindows(bool $whole = false): ?array {
		$best = null;
		foreach (self::all() as $p) {
			$w = $p['windows'] ?? null;
			if (is_array($w) && !($whole && !empty($p['cannot'])) && ($best === null || (int)($w['min_total_gb'] ?? 0) < (int)($best['min_total_gb'] ?? 0))) {
				$best = $w;
			}
		}
		return $best;
	}

	private static function isWindows(string $platform): bool {
		return strtolower(trim($platform)) === 'windows';
	}

	/** Is the PC's graphics card of the maker one windows block names? */
	private static function cardIsOfMaker(array $w, ?string $gpu): bool {
		$maker = trim((string)($w['gpu'] ?? ''));
		return $maker === '' || ($gpu !== null && stripos($gpu, $maker) !== false);
	}

	/** Has the PC the graphics card one windows block asks for? */
	private static function cardFits(array $w, ?int $gpu_memory_gb, ?string $gpu): bool {
		return (int)$gpu_memory_gb > 0 && self::cardIsOfMaker($w, $gpu) && (int)$gpu_memory_gb >= (int)($w['min_gpu_memory_gb'] ?? 0);
	}

	/**
	 * What a PC lacks for one windows block, one phrase each (empty when it
	 * meets it). A PC with no graphics card, or one not of the maker the
	 * block names, lacks the card; one with the main memory the block asks of a
	 * PC without a card (no_card_min_memory_gb) lacks nothing.
	 *
	 * @return string[]
	 */
	private static function windowsLacks(array $w, int $memory_gb, ?int $gpu_memory_gb, ?string $gpu): array {
		$lacks = array();
		$bare = (int)($w['no_card_min_memory_gb'] ?? 0);
		if ($bare > 0 && $memory_gb >= $bare) {
			return $lacks;
		}
		$card = max(0, (int)$gpu_memory_gb);
		$maker = strtolower(trim((string)($w['gpu'] ?? '')));
		$min_card = (int)($w['min_gpu_memory_gb'] ?? 0);
		$maker_ok = self::cardIsOfMaker($w, $gpu);
		if (!self::cardFits($w, $gpu_memory_gb, $gpu)) {
			$lacks[] = ($maker === 'nvidia' ? 'an NVIDIA graphics card' : ($maker === '' ? 'a graphics card' : 'a ' . $maker . ' graphics card'))
				. ' with ' . $min_card . ' GB or more' . ($card > 0 && $maker_ok ? ' (its card has ' . $card . ' GB)' : '');
		}
		$min_mem = (int)($w['min_memory_gb'] ?? 0);
		if ($memory_gb < $min_mem) {
			$lacks[] = $min_mem . ' GB of main memory or more (it has ' . $memory_gb . ')';
		}
		// Said only when having the two above would still not be enough.
		$min_total = (int)($w['min_total_gb'] ?? 0);
		if (max($memory_gb, $min_mem) + max($card, $min_card) < $min_total) {
			$lacks[] = $min_total . ' GB of graphics and main memory together (it has ' . ($memory_gb + $card) . ')';
		}
		return $lacks;
	}

	/**
	 * What a computer needs for the smallest profile on $platform, and, when
	 * that one's model cannot do everything, what the smallest that can needs.
	 * Null when none runs there. A Mac is never told less than the installer
	 * offered here takes.
	 */
	public static function requirement(string $platform): ?string {
		$cannot = '';
		foreach (self::all() as $p) {
			if (!empty($p['cannot']) && isset($p[self::isWindows($platform) ? 'windows' : 'min_memory_gb'])) $cannot = (string)$p['cannot'];
		}
		if (self::isWindows($platform)) {
			$least = self::smallestWindows();
			if ($least === null) return null;
			// Main memory that meets the block with the smallest card it takes.
			$ram = function (array $w) { return max((int)($w['min_memory_gb'] ?? 0), (int)($w['min_total_gb'] ?? 0) - (int)($w['min_gpu_memory_gb'] ?? 0)); };
			$whole = $cannot !== '' ? self::smallestWindows(true) : null;
			$bare = (int)($least['no_card_min_memory_gb'] ?? 0);
			return 'Requires ' . ($bare > 0 ? 'at least ' . $bare . ' GB of system RAM, or ' : '')
				. 'an NVIDIA graphics card with at least ' . (int)($least['min_gpu_memory_gb'] ?? 0) . ' GB of VRAM, and ' . $ram($least) . ' GB of system RAM.'
				. ($whole !== null ? ' To ' . $cannot . ' it needs an NVIDIA card with ' . (int)($whole['min_gpu_memory_gb'] ?? 0) . ' GB of VRAM and ' . $ram($whole) . ' GB of RAM.' : '');
		}
		$least = self::smallestMemory();
		if ($least === null) return null;
		// The installer refuses a Mac below its own minimum, which can be higher.
		$least = max($least, self::installers()['macos']['min_memory_gb'] ?? 0);
		$whole = $cannot !== '' ? self::smallestMemory(true) : null;
		return 'Requires Apple silicon and at least ' . $least . ' GB of memory.'
			. ($whole !== null && $whole > $least ? ' To ' . $cannot . ' it needs ' . $whole . ' GB.' : '');
	}

	/**
	 * Environment a paired computer starts its Ollama with: the settings every
	 * computer gets, with those of the profile it takes laid over them. A
	 * profile's own are measured on a Mac and never go to a Windows PC.
	 *
	 * @return array<string,string>
	 */
	public static function ollamaEnv(?array $profile, string $platform): array {
		$own = $profile !== null && !self::isWindows($platform) ? (array)($profile['ollama_env'] ?? array()) : array();
		$env = array();
		foreach (array_merge((array)(self::data()['ollama_env'] ?? array()), $own) as $k => $v) {
			if (preg_match('/^OLLAMA_[A-Z_]+$/', (string)$k)) {
				$env[(string)$k] = (string)$v;
			}
		}
		return $env;
	}

	/** Pin file per platform, written by that platform's build, beside this plugin's plugin.json. */
	const INSTALLER_PINS = array(
		'macos'   => array('pin' => 'local_ai_app.json', 'pattern' => '/^JoineryLocalAI-\d+\.\d+\.\d+(-[a-z]+\.\d+)?-macos-arm64\.pkg$/'),
		'windows' => array('pin' => 'local_ai_app_windows.json', 'pattern' => '/^JoineryLocalAI-\d+\.\d+\.\d+(-[a-z]+\.\d+)?-windows-x64-setup\.exe$/'),
	);

	/**
	 * The Joinery Local AI installers this site's code names, by platform
	 * (macos from local_ai_app.json, windows from local_ai_app_windows.json).
	 * A platform whose pin file is absent or not whole is left out. The files
	 * are served through /utils/local_ai_app.
	 *
	 * @return array<string, array{version:string, file:string, size:int, sha256:string, signed:bool, min_memory_gb:int}>
	 */
	public static function installers(): array {
		$out = array();
		foreach (self::INSTALLER_PINS as $platform => $def) {
			$path = __DIR__ . '/../' . $def['pin'];
			$v = is_file($path) ? json_decode((string)file_get_contents($path), true) : null;
			if (!is_array($v) || !preg_match($def['pattern'], (string)($v['file'] ?? ''))
				|| !preg_match('/^[0-9a-f]{64}$/', (string)($v['sha256'] ?? '')) || (int)($v['size'] ?? 0) <= 0) {
				continue;
			}
			$out[$platform] = array('version' => (string)($v['version'] ?? ''), 'file' => (string)$v['file'], 'size' => (int)$v['size'],
				'sha256' => (string)$v['sha256'], 'signed' => !empty($v['signed']), 'min_memory_gb' => (int)($v['min_memory_gb'] ?? 0));
		}
		return $out;
	}

	/**
	 * A download button per platform with what it needs and what to expect, or
	 * a line saying none is out yet. Brief (the setup wizard): the buttons in
	 * one row, with what each needs folded away under one line.
	 */
	public static function downloadHtml(bool $brief = false): string {
		$pins = self::installers();
		// The download address is core's; a plugin that arrived before its core
		// update would otherwise offer a button that leads to a 404.
		if (!$pins || !is_file(PathHelper::getBasePath() . 'utils/local_ai_app.php')) {
			return '<p class="jy-muted">The Joinery Local AI installer is not published yet.</p>';
		}
		$labels = array('macos' => 'Mac', 'windows' => 'Windows');
		$buttons = array();
		$notes = array();
		foreach ($pins as $platform => $pin) {
			$buttons[$platform] = '<a class="btn btn-primary" href="/utils/local_ai_app?file=' . rawurlencode($pin['file']) . '">'
				. 'Download for ' . $labels[$platform] . ($brief || $pin['version'] === '' ? '' : ' ' . htmlspecialchars($pin['version'])) . '</a>';
			$note = '';
			if ($platform === 'windows') {
				if (!$pin['signed']) {
					$note .= '<p class="jy-muted">Run the downloaded file. The first time, Windows says <em>Windows protected your PC</em>: '
						. 'choose <em>More info</em>, then <em>Run anyway</em>.</p>';
				}
			} elseif (!$pin['signed']) {
				$note .= '<p class="jy-muted">Open the downloaded file. The first time, macOS says it cannot check it: open '
					. '<em>System Settings &gt; Privacy &amp; Security</em>, choose <em>Open Anyway</em> beside its name, and run it again.</p>';
			}
			$notes[$platform] = $note . self::hashHtml($platform, $pin);
		}
		if ($brief) {
			$html = '<p>' . implode(' ', $buttons) . '</p><details><summary class="jy-muted">What each computer needs, and opening the download</summary>';
			foreach ($pins as $platform => $pin) {
				$need = self::requirement($platform);
				$html .= '<p><strong>' . $labels[$platform] . '</strong>' . ($need !== null ? ': ' . htmlspecialchars($need) : '') . '</p>' . $notes[$platform];
			}
			return $html . '</details>';
		}
		$html = '';
		foreach ($pins as $platform => $pin) {
			$html .= '<p>' . $buttons[$platform] . ' <span class="jy-muted">' . max(1, (int)round($pin['size'] / 1048576)) . ' MB</span>';
			$need = self::requirement($platform);
			if ($need !== null) {
				$html .= '<br><small class="jy-muted">' . htmlspecialchars($need) . '</small>';
			}
			$html .= '</p>' . $notes[$platform];
		}
		return $html;
	}

	/** The installer's SHA-256, and the command that gives the downloaded file's. */
	private static function hashHtml(string $platform, array $pin): string {
		$how = $platform === 'windows'
			? array('PowerShell', 'Get-FileHash "$HOME\\Downloads\\' . $pin['file'] . '"')
			: array('Terminal', 'shasum -a 256 ~/Downloads/' . $pin['file']);
		return '<details><summary class="jy-muted">Check the download (SHA-256)</summary>'
			. '<p><code style="overflow-wrap:anywhere">' . htmlspecialchars($pin['sha256']) . '</code></p>'
			. '<p class="jy-muted">To compare, run this in ' . $how[0] . '. The same letters and numbers mean the file is complete and unchanged; capitals do not matter.</p>'
			. '<p><code style="overflow-wrap:anywhere">' . htmlspecialchars($how[1]) . '</code></p></details>';
	}

	/** Stand in for the shipped file; null goes back to it. */
	public static function setDataForTests(?array $data): void {
		self::$data_for_tests = $data;
	}
}
?>
