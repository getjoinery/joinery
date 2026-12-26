<?php
/**
 * ForkSecurityTrackingSource — the security fixes this site's local forks
 * lack, as things that need someone (fork_security_notice.md): the line at
 * the top of every admin page and the entries in Needs You.
 *
 * Core's own source (Tracking::CORE_SOURCES). A ticket is one fix of one
 * fork, ref "plugin/store/1.4.2". Nothing settles one from the inbox: it
 * ends when the copy lists the fix, is switched off, or takes updates again.
 * Following one on a card takes it out of the inbox while the card is open;
 * a card finished with the fix still lacking puts it back.
 *
 * It reads the section the site recorded within the last hour and shows what
 * of it still stands (ForkSecurity::standing()). It asks nothing of the
 * upgrade source, because count() runs on every admin page. A viewer who may
 * not open the Plugins page is answered before anything is read.
 *
 * @version 1.0
 */
class ForkSecurityTrackingSource implements TrackingSource {
	const KEY = 'core.fork_security';

	/** @var array|null what waits, worked out once a request */
	private static $waiting = null;

	/** Forget what this request worked out (a link changed; tests). */
	public static function forget(): void {
		self::$waiting = null;
	}

	public function key(): string {
		return self::KEY;
	}

	public function label(): string {
		return 'Security fixes a local fork lacks';
	}

	private static function may($session): bool {
		return Access::permits('config:read', $session);
	}

	/**
	 * The recorded fixes that still stand: rows (ref => ref, type, name,
	 * copy, version, line, since, followed) and left_out, what the record
	 * counted and did not name. A record that lists nothing reads only the
	 * setting it is in.
	 */
	private static function waiting(): array {
		if (self::$waiting !== null) {
			return self::$waiting;
		}
		$out = array('rows' => array(), 'left_out' => 0);
		$section = ForkSecurity::recorded();
		if ($section === null || ($section['lacking'] === array() && $section['more'] === 0)) {
			return self::$waiting = $out;
		}
		$standing = ForkSecurity::standing($section);
		$out['left_out'] = (int)$standing['more'];
		$followed = array();
		if ($standing['lacking'] !== array()) {
			foreach (new MultiTrackingLink(array('trl_source' => self::KEY, 'trl_state' => TrackingLink::STATE_OPEN)) as $link) {
				$followed[(string)$link->get('trl_source_ref')] = true;
			}
		}
		foreach ($standing['lacking'] as $fork) {
			$out['left_out'] += (int)$fork['more'];
			foreach ($fork['fixes'] as $fix) {
				$ref = ForkSecurity::ref($fork['type'], $fork['name'], $fix['version']);
				$out['rows'][$ref] = array('ref' => $ref, 'type' => $fork['type'], 'name' => $fork['name'], 'copy' => $fork['version'],
					'version' => $fix['version'], 'line' => $fix['line'], 'since' => $fix['since'], 'followed' => isset($followed[$ref]));
			}
		}
		return self::$waiting = $out;
	}

	/** The header line's sentence. Pure, so the wording can be tested. */
	public static function sentence(int $forks, int $fixes, bool $at_least): string {
		if ($fixes <= 0) {
			return 'Local forks here lack security fixes.';
		}
		if ($forks === 1 && $fixes === 1 && !$at_least) {
			return 'A local fork lacks a security fix.';
		}
		return ($at_least ? 'At least ' : '') . $forks . ' local fork' . ($forks === 1 ? ' lacks ' : 's lack ')
			. $fixes . ' security fix' . ($fixes === 1 ? '' : 'es') . '.';
	}

	private static function title(array $row): string {
		return ucfirst($row['type']) . ' ' . $row['name'] . ' (local fork) lacks security fix ' . $row['version'];
	}

	private static function page(string $type): string {
		return $type === 'theme' ? '/admin/admin_themes' : '/admin/admin_plugins';
	}

	public function count($session): ?array {
		if (!self::may($session)) {
			return null;
		}
		$waiting = self::waiting();
		$fixes = 0;
		$forks = array();
		foreach ($waiting['rows'] as $row) {
			if (!$row['followed']) {
				$fixes++;
				$forks[$row['type'] . '/' . $row['name']] = true;
			}
		}
		$n = $fixes + $waiting['left_out'];
		if ($n <= 0) {
			return null;
		}
		return array(
			'needs_you' => $n,
			'urgent'    => 0,
			'sentence'  => self::sentence(count($forks), $fixes, $waiting['left_out'] > 0),
			'url'       => '/admin/admin_updates',
			'link'      => 'Review',
			'level'     => 'warning',
		);
	}

	public function items($session, int $limit): array {
		if (!self::may($session)) {
			return array();
		}
		$out = array();
		foreach (self::waiting()['rows'] as $row) {
			if ($row['followed']) {
				continue;
			}
			if (count($out) >= $limit) {
				break;
			}
			$out[] = array(
				'ref'    => $row['ref'],
				'title'  => self::title($row),
				'detail' => rtrim($row['line'], '. ') . '.' . ($row['copy'] !== '' ? ' The copy here is ' . $row['copy'] . '.' : ''),
				'when'   => $row['since'],
				'url'    => self::page($row['type']),
				'urgent' => false,
			);
		}
		return $out;
	}

	public function describe(string $ref, $session): ?array {
		if (!self::may($session)) {
			return null;
		}
		$row = self::waiting()['rows'][$ref] ?? null;
		if ($row === null) {
			return null;
		}
		return array(
			'title' => self::title($row),
			'text'  => rtrim($row['line'], '. ') . '.' . ($row['copy'] !== '' ? ' The copy here is ' . $row['copy'] . '.' : '')
				. "\n\n" . ForkSecurity::WAY_OUT,
			'url'   => self::page($row['type']),
			'state' => 'lacking' . ($row['since'] !== '' ? ' since ' . substr($row['since'], 0, 10) : ''),
		);
	}

	/** Nothing settles one from the inbox. */
	public function triageOptions(): array {
		return array();
	}

	/** @throws TrackingException */
	public function triage(string $ref, string $do, $session): void {
		throw new TrackingException('This is not settled here. ' . ForkSecurity::WAY_OUT);
	}

	/** The link is the whole state: followed while its link is open. */
	public function on(string $event, string $ref, array $link): void {
		self::forget();
	}
}
