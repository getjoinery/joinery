<?php
/**
 * RestoredPackagesTrackingSource - the plugins and themes a restore took out
 * of its backup and kept for the owner to answer about (RestoredPackages), as
 * things that need someone: the line at the top of every admin page and the
 * entries in Needs You.
 *
 * Core's own source (Tracking::CORE_SOURCES). A ticket is one package, ref
 * "plugin/shop". It ends with an answer on the Plugins or Themes page, which
 * deletes the copy or installs it, and nowhere else. Following one on a card
 * takes it out of the inbox while the card is open.
 *
 * @version 1.0
 */
class RestoredPackagesTrackingSource implements TrackingSource {
	const KEY = 'core.restored_packages';

	/** @var array|null ref => what waits and nobody follows, once a request */
	private static $waiting = null;

	/** Forget what this request worked out (a link changed; tests). */
	public static function forget(): void {
		self::$waiting = null;
	}

	public function key(): string {
		return self::KEY;
	}

	public function label(): string {
		return 'Plugins and themes a restore kept';
	}

	private static function may($session): bool {
		return Access::permits('config:read', $session);
	}

	/** ref => one of RestoredPackages::waiting(), with 'followed'. */
	private static function waiting(): array {
		if (self::$waiting !== null) {
			return self::$waiting;
		}
		$out = array();
		foreach (RestoredPackages::waiting() as $w) {
			if (!$w['chosen']) {
				$out[$w['type'] . '/' . $w['name']] = $w + array('followed' => false);
			}
		}
		if ($out !== array()) {
			foreach (new MultiTrackingLink(array('trl_source' => self::KEY, 'trl_state' => TrackingLink::STATE_OPEN)) as $link) {
				if (isset($out[(string)$link->get('trl_source_ref')])) {
					$out[(string)$link->get('trl_source_ref')]['followed'] = true;
				}
			}
		}
		return self::$waiting = $out;
	}

	/** The same without the ones somebody follows. */
	private static function open(): array {
		return array_filter(self::waiting(), function (array $w): bool { return !$w['followed']; });
	}

	private static function title(array $w): string {
		return ucfirst($w['type']) . ' ' . $w['name'] . ' from your backup waits for your answer';
	}

	private static function detail(array $w): string {
		return ($w['here'] ? 'The copy on this server goes on running.'
				: ($w['type'] === 'plugin' ? 'It is off until you answer, and its data is kept.' : 'It is on no page until you answer.'))
			. ' Put the backup\'s copy back, ' . ($w['here'] ? 'or discard it.' : 'use Joinery\'s version where there is one, or discard it.');
	}

	private static function page(string $type): string {
		return $type === 'theme' ? '/admin/admin_themes' : '/admin/admin_plugins';
	}

	public function count($session): ?array {
		$open = self::may($session) ? self::open() : array();
		if ($open === array()) {
			return null;
		}
		$n = count($open);
		$off = count(array_filter($open, function (array $w): bool { return !$w['here']; }));
		return array(
			'needs_you' => $n,
			'urgent'    => 0,
			'sentence'  => 'A restore kept ' . $n . ' plugin' . ($n === 1 ? ' or theme' : 's or themes') . ' from the backup for you to decide about'
				. ($off > 0 ? '; ' . ($off < $n ? $off . ' of them ' . ($off === 1 ? 'is' : 'are') : ($n === 1 ? 'it is' : 'they are')) . ' off until you do.' : '.'),
			'url'       => self::page(reset($open)['type']),
			'link'      => 'Decide',
			'level'     => 'warning',
		);
	}

	public function items($session, int $limit): array {
		$out = array();
		foreach (self::may($session) ? array_slice(self::open(), 0, $limit, true) : array() as $ref => $w) {
			$out[] = array(
				'ref'    => $ref,
				'title'  => self::title($w),
				'detail' => self::detail($w),
				'when'   => gmdate('Y-m-d H:i:s', $w['since']),
				'url'    => self::page($w['type']),
				'urgent' => false,
			);
		}
		return $out;
	}

	public function describe(string $ref, $session): ?array {
		$w = self::may($session) ? (self::waiting()[$ref] ?? null) : null;
		return $w === null ? null : array(
			'title' => self::title($w),
			'text'  => self::detail($w),
			'url'   => self::page($w['type']),
			'state' => 'waiting since ' . gmdate('Y-m-d', $w['since']),
		);
	}

	/** Nothing settles one from the inbox. */
	public function triageOptions(): array {
		return array();
	}

	/** @throws TrackingException */
	public function triage(string $ref, string $do, $session): void {
		throw new TrackingException('This is answered on the Plugins or Themes page, under From your backup.');
	}

	/** The link is the whole state: followed while its link is open. */
	public function on(string $event, string $ref, array $link): void {
		self::forget();
	}
}
