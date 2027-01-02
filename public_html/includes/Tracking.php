<?php
/**
 * Tracking — the meeting point between things that may need following and the
 * places they can be followed.
 *
 * Two roles, each a class a plugin declares in its plugin.json (contracts
 * tracking_source and tracking_tracker; the interfaces TrackingSource and
 * TrackingTracker say what each answers). No plugin names another: each talks
 * to this class.
 *
 *   A SOURCE has things that may need following: a received fault, an
 *   incident. It offers each as a titled thing with a link and a ticket, the
 *   ticket being a ref only the source understands.
 *
 *   A TRACKER can follow a thing and say when it is finished. A card on a
 *   board is one.
 *
 * This class keeps the links between tickets and tracked things
 * (TrackingLink) and carries the messages. It defines no meaning: a tracker
 * never learns what a ticket is, and only the source that issued a ticket
 * decides what "finished" does to it. It never judges access either: every
 * callable that shows something receives the session and answers for its own
 * viewer.
 *
 * A callable that throws is logged and skipped, and the caller's own action
 * stands: a card still moves when a source could not react to it.
 *
 * A test stands a made-up source or tracker up in code, as an object
 * (Tracking::add()) or as an array of functions (Tracking::source(),
 * Tracking::tracker()); one registered in code holds its key over a declared
 * one.
 *
 * Source spec (Tracking::source($key, $spec)); every entry but label is
 * optional:
 *   label     string, the source's name ("Problem reports from sites")
 *   count     fn($session): array  needs_you, urgent, sentence, url, link,
 *             level ('info'|'warning'|'danger'), for what this viewer may read
 *   items     fn($session, int $limit): array of rows
 *             ref, title, detail, when (UTC 'Y-m-d H:i:s'), url, urgent
 *   describe  fn(string $ref, $session): ?array  title, text, url, state;
 *             null when it is gone or this viewer may not read it
 *   triage_options  array do => words, the choices triage accepts
 *   triage    fn(string $ref, string $do, $session): void; refuses a tracked
 *             ticket and a viewer who may not write, by throwing
 *   linked, finished, reopened, released, dropped
 *             fn(string $ref, array $link): void  the events; $link is
 *             TrackingLink::as_array()
 *
 * Tracker spec (Tracking::tracker($key, $spec)):
 *   label     string, the button's words ("Make a card")
 *   start     fn(string $source, string $ref): string  the same-site path of
 *             the tracker's page for starting on this ticket; the button adds
 *             back=, the page the person was on
 *   describe  fn(string $ref, $session): ?array  label, url; null when it is
 *             gone or closed to this viewer
 *   note      fn(string $ref, string $text): void  record a line on it
 *   released  fn(string $ref, string $detail): void  optional
 *
 * See docs/tracking.md.
 *
 * @version 1.3.1 - core's source of what a restore kept (RestoredPackagesTrackingSource)
 * @version 1.3.0 - core's own sources (CORE_SOURCES), read with the declared ones and first
 * @version 1.2.1 - same_site() asks SessionControl::is_local_path()
 * @version 1.2.0 - release_finished(): a release ships what the tracker holds finished
 * @version 1.1.0 - sources and trackers are declared classes (TrackingSource, TrackingTracker); no bootstrap is loaded
 * @version 1.0.0
 */

/** A refusal with a message a person can read. */
class TrackingException extends Exception {}

class Tracking {
	const INBOX_URL = '/admin/admin_tracking';

	/** The events a source hears. */
	const EVENTS = array('linked', 'finished', 'reopened', 'released', 'dropped');

	/**
	 * Core's own sources: key => class. Read with the declared ones and
	 * before them, so each holds its key over a plugin's; contracts.json
	 * reserves the keys, so a plugin that declares one is refused.
	 */
	const CORE_SOURCES = array('core.fork_security' => 'ForkSecurityTrackingSource', 'core.restored_packages' => 'RestoredPackagesTrackingSource');

	/** @var array<string, array> */
	private static $sources = array();
	/** @var array<string, array> */
	private static $trackers = array();
	/** @var int|null the PluginContracts generation the declared ones were read at */
	private static $booted = null;
	/** @var array{sources:array<string,true>,trackers:array<string,true>} the keys that came from declarations */
	private static $declared = array('sources' => array(), 'trackers' => array());
	/** @var bool a test said to leave the declared ones out */
	private static $skip_declared = false;

	// ------------------------------------------------------------------
	// Registration
	// ------------------------------------------------------------------

	public static function source(string $key, array $spec): void {
		if (self::is_key($key)) {
			self::$sources[$key] = $spec;
			unset(self::$declared['sources'][$key]);   // registered in code now: a re-read leaves it
		}
	}

	public static function tracker(string $key, array $spec): void {
		if (self::is_key($key)) {
			self::$trackers[$key] = $spec;
			unset(self::$declared['trackers'][$key]);
		}
	}

	/** Register a source or a tracker object in code, under its own key. */
	public static function add(object $thing): void {
		if ($thing instanceof TrackingSource) {
			self::source($thing->key(), self::source_spec($thing));
		}
		if ($thing instanceof TrackingTracker) {
			self::tracker($thing->key(), self::tracker_spec($thing));
		}
	}

	/** A source object as the spec the rest of this class reads. */
	private static function source_spec(TrackingSource $source): array {
		$spec = array(
			'label'          => $source->label(),
			'count'          => array($source, 'count'),
			'items'          => array($source, 'items'),
			'describe'       => array($source, 'describe'),
			'triage_options' => $source->triageOptions(),
			'triage'         => array($source, 'triage'),
		);
		foreach (self::EVENTS as $event) {
			$spec[$event] = function (string $ref, array $link) use ($source, $event) {
				$source->on($event, $ref, $link);
			};
		}
		return $spec;
	}

	/** A tracker object as the spec the rest of this class reads. */
	private static function tracker_spec(TrackingTracker $tracker): array {
		return array(
			'label'    => $tracker->label(),
			'start'    => array($tracker, 'start'),
			'describe' => array($tracker, 'describe'),
			'note'     => array($tracker, 'note'),
			'released' => array($tracker, 'released'),
			'finished_before' => array($tracker, 'finished_before'),
		);
	}

	/** A key is "{plugin}.{thing}": lowercase letters, digits and underscores each side. */
	public static function is_key(string $key): bool {
		return (bool)preg_match('/^[a-z0-9_]{1,31}\.[a-z0-9_]{1,31}$/', $key);
	}

	/** A ref is non-empty text that fits its column. */
	public static function is_ref(string $ref): bool {
		return $ref !== '' && mb_strlen($ref) <= TrackingLink::REF_MAX;
	}

	/**
	 * Read core's own sources, then the declared sources and trackers: each
	 * a class of an active plugin, made with no arguments. Read once, and again when the set of
	 * active plugins changed in this process. One whose key is registered in
	 * code is left out; one whose key is not a key, differs from what the
	 * object answers, or that throws as it is read is logged and left out
	 * alone, so the others and the pages that follow things still work.
	 */
	private static function boot(): void {
		if (self::$skip_declared) {
			return;
		}
		$generation = PluginContracts::generation();
		if (self::$booted === $generation) {
			return;
		}
		self::$booted = $generation;
		foreach (array('tracking_source' => 'sources', 'tracking_tracker' => 'trackers') as $contract => $side) {
			foreach (self::$declared[$side] as $key => $unused) {
				unset(self::${$side}[$key]);
			}
			self::$declared[$side] = array();
			foreach ($side === 'sources' ? self::CORE_SOURCES : array() as $key => $class) {
				if (isset(self::$sources[$key])) {
					continue;
				}
				try {
					$object = new $class();
					if (!self::is_key($key) || !($object instanceof TrackingSource) || $object->key() !== $key) {
						throw new \RuntimeException('that is not a key, or not the key the class answers');
					}
					self::$sources[$key] = self::source_spec($object);
					self::$declared['sources'][$key] = true;
				} catch (\Throwable $e) {
					error_log("[Tracking] core's source '{$key}' ({$class}): " . $e->getMessage() . '; left out.');
				}
			}
			try {
				$made_all = PluginContracts::instances($contract);
			} catch (\Throwable $e) {
				error_log('[Tracking] declared ' . $contract . ' entries could not be read: ' . $e->getMessage());
				continue;
			}
			foreach ($made_all as $made) {
				$key = $made['entry']['key'];
				if (isset(self::${$side}[$key])) {
					continue;
				}
				try {
					if (!self::is_key($key) || $made['object']->key() !== $key) {
						throw new \RuntimeException('that is not a key, or not the key the class answers');
					}
					self::${$side}[$key] = $side === 'sources' ? self::source_spec($made['object']) : self::tracker_spec($made['object']);
					self::$declared[$side][$key] = true;
				} catch (\Throwable $e) {
					error_log("[Tracking] plugin '{$made['entry']['_plugin']}' declares {$contract} '{$key}' (" . get_class($made['object'])
						. '): ' . $e->getMessage() . '; left out.');
				}
			}
		}
	}

	/** The registered sources: key => label. */
	public static function sources(): array {
		self::boot();
		$out = array();
		foreach (self::$sources as $key => $spec) {
			$out[$key] = (string)($spec['label'] ?? $key);
		}
		return $out;
	}

	/** The registered trackers: key => label. */
	public static function trackers(): array {
		self::boot();
		$out = array();
		foreach (self::$trackers as $key => $spec) {
			$out[$key] = (string)($spec['label'] ?? $key);
		}
		return $out;
	}

	/**
	 * Forget every source and tracker (tests only). The declared ones stay
	 * forgotten, so a test sees only what it stands up; pass true to have
	 * them read again.
	 */
	public static function resetForTests(bool $read_declared = false): void {
		self::$sources = array();
		self::$trackers = array();
		self::$declared = array('sources' => array(), 'trackers' => array());
		self::$booted = null;
		self::$skip_declared = !$read_declared;
	}

	/**
	 * Run one entry of one side's spec. A missing entry, or one that throws,
	 * answers $default; a throw is logged.
	 */
	private static function call(array $registry, string $key, string $entry, array $args, $default = null) {
		$fn = $registry[$key][$entry] ?? null;
		if (!is_callable($fn)) {
			return $default;
		}
		try {
			return call_user_func_array($fn, $args);
		} catch (\Throwable $e) {
			error_log('[Tracking] ' . $key . ' ' . $entry . ' failed: ' . $e->getMessage());
			return $default;
		}
	}

	// ------------------------------------------------------------------
	// Links
	// ------------------------------------------------------------------

	/** The link a ticket has, open or done, or null. */
	public static function link_for(string $source, string $ref): ?TrackingLink {
		if (!self::is_key($source) || !self::is_ref($ref)) {
			return null;
		}
		return (new MultiTrackingLink(array('trl_source' => $source, 'trl_source_ref' => $ref)))->first();
	}

	/** The link a ticket has while it is still being followed, or null. */
	public static function open_link_for(string $source, string $ref): ?TrackingLink {
		$link = self::link_for($source, $ref);
		return $link !== null && $link->get('trl_state') === TrackingLink::STATE_OPEN ? $link : null;
	}

	/** Every ticket a tracked thing holds, oldest first. @return TrackingLink[] */
	public static function links_of(string $tracker, string $ref): array {
		if (!self::is_key($tracker) || !self::is_ref($ref)) {
			return array();
		}
		$out = array();
		foreach (new MultiTrackingLink(array('trl_tracker' => $tracker, 'trl_tracker_ref' => $ref), array('trl_tracking_link_id' => 'ASC')) as $link) {
			$out[] = $link;
		}
		return $out;
	}

	/**
	 * Follow a ticket on a tracked thing. The tracker calls this once its own
	 * thing exists, having checked its own viewer and that the viewer can read
	 * the ticket (describe()). A ticket whose earlier link is done is linked
	 * afresh; one still being followed is refused.
	 *
	 * @throws TrackingException
	 */
	public static function link(string $source, string $ref, string $tracker, string $tracker_ref, int $user_id = 0): TrackingLink {
		self::boot();
		if (!isset(self::$sources[$source]) || !isset(self::$trackers[$tracker]) || !self::is_ref($ref) || !self::is_ref($tracker_ref)) {
			throw new TrackingException('That cannot be followed here.');
		}
		$old = self::link_for($source, $ref);
		if ($old !== null && $old->get('trl_state') === TrackingLink::STATE_OPEN) {
			throw new TrackingException('That is already being followed.');
		}
		$link = SystemBase::rule_checked_write(function () use ($old, $source, $ref, $tracker, $tracker_ref, $user_id) {
			if ($old !== null) {
				$old->permanent_delete();
			}
			$link = new TrackingLink(NULL);
			$link->set('trl_source', $source);
			$link->set('trl_source_ref', $ref);
			$link->set('trl_tracker', $tracker);
			$link->set('trl_tracker_ref', $tracker_ref);
			$link->set('trl_state', TrackingLink::STATE_OPEN);
			$link->set('trl_usr_user_id', $user_id > 0 ? $user_id : null);
			$link->save();
			$link->load();
			return $link;
		});
		self::call(self::$sources, $source, 'linked', array($ref, $link->as_array()));
		return $link;
	}

	/**
	 * Stop following one ticket. A ticket that was still being followed hears
	 * "dropped". True when there was a link.
	 */
	public static function unlink(string $source, string $ref): bool {
		self::boot();
		$link = self::link_for($source, $ref);
		if ($link === null) {
			return false;
		}
		self::remove($link);
		return true;
	}

	/** Delete a link, telling its source when it was still open. */
	private static function remove(TrackingLink $link): void {
		$as = $link->as_array();
		SystemBase::rule_checked_write(function () use ($link) { $link->permanent_delete(); });
		if ($as['state'] === TrackingLink::STATE_OPEN) {
			self::call(self::$sources, $as['source'], 'dropped', array($as['source_ref'], $as));
		}
	}

	// ------------------------------------------------------------------
	// What a tracker announces
	// ------------------------------------------------------------------

	/** The tracked thing is finished: every ticket it still follows hears so. How many did. */
	public static function finished(string $tracker, string $ref): int {
		return self::set_state($tracker, $ref, TrackingLink::STATE_OPEN, TrackingLink::STATE_DONE, 'finished');
	}

	/** A finished thing is being worked on again: its tickets hear so. How many did. */
	public static function reopened(string $tracker, string $ref): int {
		return self::set_state($tracker, $ref, TrackingLink::STATE_DONE, TrackingLink::STATE_OPEN, 'reopened');
	}

	private static function set_state(string $tracker, string $ref, string $from, string $to, string $event): int {
		self::boot();
		$n = 0;
		foreach (self::links_of($tracker, $ref) as $link) {
			if ($link->get('trl_state') !== $from) {
				continue;
			}
			SystemBase::rule_checked_write(function () use ($link, $to) {
				$link->set('trl_state', $to);
				$link->set('trl_done_time', $to === TrackingLink::STATE_DONE ? gmdate('Y-m-d H:i:s') : null);
				$link->save();
			});
			self::call(self::$sources, (string)$link->get('trl_source'), $event, array((string)$link->get('trl_source_ref'), $link->as_array()));
			$n++;
		}
		return $n;
	}

	/**
	 * The tracked thing is gone before it was finished: its tickets are let go
	 * and each still followed hears "dropped". How many links went.
	 */
	public static function dropped(string $tracker, string $ref): int {
		self::boot();
		$links = self::links_of($tracker, $ref);
		foreach ($links as $link) {
			self::remove($link);
		}
		return count($links);
	}

	/**
	 * A release shipped what a tracked thing was for. Each of its tickets
	 * records $detail (for us a version) and hears "released"; then the
	 * tracker hears it too. How many tickets heard.
	 */
	public static function released(string $tracker, string $ref, string $detail): int {
		self::boot();
		if (!self::is_key($tracker) || !self::is_ref($ref)) {
			return 0;
		}
		$detail = mb_substr(trim($detail), 0, 255);
		$n = 0;
		foreach (self::links_of($tracker, $ref) as $link) {
			SystemBase::rule_checked_write(function () use ($link, $detail) {
				$link->set('trl_detail', $detail);
				$link->save();
			});
			self::call(self::$sources, (string)$link->get('trl_source'), 'released', array((string)$link->get('trl_source_ref'), $link->as_array()));
			$n++;
		}
		self::call(self::$trackers, $tracker, 'released', array($ref, $detail));
		return $n;
	}

	/**
	 * A release made at $time shipped everything a tracker held finished by
	 * then: each such thing is released() with $detail (for us a version).
	 * The tracker alone says which things those are; nothing names them
	 * anywhere else. $time is a database timestamp (UTC).
	 *
	 * @return array{things:int, tickets:int}
	 */
	public static function release_finished(string $tracker, string $detail, string $time): array {
		self::boot();
		$done = array('things' => 0, 'tickets' => 0);
		if (!self::is_key($tracker)) {
			return $done;
		}
		$refs = self::call(self::$trackers, $tracker, 'finished_before', array($time), array());
		foreach (is_array($refs) ? $refs : array() as $ref) {
			if (!self::is_ref((string)$ref)) {
				continue;
			}
			$done['tickets'] += self::released($tracker, (string)$ref, $detail);
			$done['things']++;
		}
		return $done;
	}

	// ------------------------------------------------------------------
	// For a tracker's pages
	// ------------------------------------------------------------------

	/**
	 * A ticket as its source describes it to this viewer: title, text, url,
	 * state. Null when the source is not here, the ticket is gone, or this
	 * viewer may not read it.
	 */
	public static function describe(string $source, string $ref, $session = null): ?array {
		self::boot();
		if (!isset(self::$sources[$source]) || !self::is_ref($ref)) {
			return null;
		}
		$d = self::call(self::$sources, $source, 'describe', array($ref, $session ?: SessionControl::get_instance()));
		if (!is_array($d)) {
			return null;
		}
		return array(
			'title' => (string)($d['title'] ?? ''),
			'text'  => (string)($d['text'] ?? ''),
			'url'   => self::same_site((string)($d['url'] ?? '')),
			'state' => (string)($d['state'] ?? ''),
		);
	}

	/** Whether a source with this key is registered. */
	public static function has_source(string $source): bool {
		self::boot();
		return isset(self::$sources[$source]);
	}

	/** A source's name, or '' when it is not here. */
	public static function source_label(string $source): string {
		self::boot();
		return isset(self::$sources[$source]) ? (string)(self::$sources[$source]['label'] ?? $source) : '';
	}

	// ------------------------------------------------------------------
	// For a source's pages
	// ------------------------------------------------------------------

	/**
	 * Where a ticket is followed, for this viewer, or null when it has no
	 * link: state (open|done), detail, label, url, available. available is
	 * false when the tracker is not here, or the thing is gone or closed to
	 * this viewer; label then says which.
	 */
	public static function where(string $source, string $ref, $session = null): ?array {
		self::boot();
		$link = self::link_for($source, $ref);
		if ($link === null) {
			return null;
		}
		$tracker = (string)$link->get('trl_tracker');
		$out = array(
			'state'     => (string)$link->get('trl_state'),
			'detail'    => (string)$link->get('trl_detail'),
			'label'     => 'something not available here',
			'url'       => '',
			'available' => false,
		);
		if (!isset(self::$trackers[$tracker])) {
			return $out;
		}
		$d = self::call(self::$trackers, $tracker, 'describe', array((string)$link->get('trl_tracker_ref'), $session ?: SessionControl::get_instance()));
		if (!is_array($d)) {
			$out['label'] = 'something you cannot open';
			return $out;
		}
		$out['label'] = (string)($d['label'] ?? '');
		$out['url'] = self::same_site((string)($d['url'] ?? ''));
		$out['available'] = true;
		return $out;
	}

	/** where() as one escaped line: "Followed on <a>Card 412, in Building</a>", or ''. */
	public static function where_html(string $source, string $ref, $session = null): string {
		$w = self::where($source, $ref, $session);
		if ($w === null) {
			return '';
		}
		$label = htmlspecialchars($w['label'], ENT_QUOTES, 'UTF-8');
		$thing = $w['url'] !== '' ? '<a href="' . htmlspecialchars($w['url'], ENT_QUOTES, 'UTF-8') . '">' . $label . '</a>' : $label;
		$words = $w['state'] === TrackingLink::STATE_DONE ? 'Finished on ' : 'Followed on ';
		return $words . $thing . ($w['detail'] !== '' ? ', released in ' . htmlspecialchars($w['detail'], ENT_QUOTES, 'UTF-8') : '');
	}

	/**
	 * One link per registered tracker, to its page for starting on this
	 * ticket. '' when no tracker is here.
	 */
	public static function start_links(string $source, string $ref, string $class = 'btn btn-sm btn-outline-primary'): string {
		self::boot();
		if (!isset(self::$sources[$source]) || !self::is_ref($ref)) {
			return '';
		}
		$out = array();
		foreach (self::$trackers as $key => $spec) {
			$url = self::same_site((string)self::call(self::$trackers, $key, 'start', array($source, $ref), ''));
			if ($url === '') {
				continue;
			}
			// Where the person was, so the tracker's page can offer the way back.
			$here = self::same_site((string)($_SERVER['REQUEST_URI'] ?? ''));
			if ($here !== '') {
				$url .= (strpos($url, '?') === false ? '?' : '&') . 'back=' . rawurlencode($here);
			}
			$out[] = '<a class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '" href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">'
				. htmlspecialchars((string)($spec['label'] ?? 'Follow this'), ENT_QUOTES, 'UTF-8') . '</a>';
		}
		return implode(' ', $out);
	}

	/**
	 * Record a line where a ticket is followed: "Reported again on 0.8.746".
	 * False when it has no link or its tracker is not here.
	 */
	public static function note(string $source, string $ref, string $text): bool {
		self::boot();
		$link = self::link_for($source, $ref);
		$text = trim($text);
		if ($link === null || $text === '' || !is_callable(self::$trackers[(string)$link->get('trl_tracker')]['note'] ?? null)) {
			return false;
		}
		self::call(self::$trackers, (string)$link->get('trl_tracker'), 'note', array((string)$link->get('trl_tracker_ref'), mb_substr($text, 0, 2000)));
		return true;
	}

	// ------------------------------------------------------------------
	// The inbox and the header line
	// ------------------------------------------------------------------

	/**
	 * What each source says waits for this viewer: key => needs_you, urgent,
	 * sentence, url, link, level. Sources with nothing waiting are left out.
	 */
	public static function counts($session = null): array {
		self::boot();
		$session = $session ?: SessionControl::get_instance();
		$out = array();
		foreach (self::$sources as $key => $spec) {
			$c = self::call(self::$sources, $key, 'count', array($session));
			if (!is_array($c) || (int)($c['needs_you'] ?? 0) <= 0) {
				continue;
			}
			$n = (int)$c['needs_you'];
			$level = (string)($c['level'] ?? 'warning');
			$out[$key] = array(
				'needs_you' => $n,
				'urgent'    => (int)($c['urgent'] ?? 0),
				'sentence'  => (string)($c['sentence'] ?? ($n . ' ' . ($n === 1 ? 'item needs' : 'items need') . ' you.')),
				'url'       => self::same_site((string)($c['url'] ?? '')),
				'link'      => (string)($c['link'] ?? 'Review'),
				'level'     => in_array($level, array('info', 'warning', 'danger'), true) ? $level : 'warning',
			);
		}
		return $out;
	}

	/** How many things wait for this viewer, across every source: the inbox's menu count. */
	public static function menu_count(): int {
		$n = 0;
		foreach (self::counts() as $c) {
			$n += $c['needs_you'];
		}
		return $n;
	}

	/**
	 * The one header line: each source's sentence, a link to each one's own
	 * page, and a link to the inbox when more than one source speaks. Red
	 * when any source says danger, amber for a warning, blue otherwise. ''
	 * when nothing waits.
	 */
	public static function notice(): string {
		return self::notice_for(self::counts());
	}

	/** The line for a set of counts(). Public and pure so its words and colour can be tested. */
	public static function notice_for(array $counts): string {
		if (!$counts) {
			return '';
		}
		$rank = array('info' => 0, 'warning' => 1, 'danger' => 2);
		$level = 'info';
		$parts = array();
		$links = array();
		foreach ($counts as $c) {
			$parts[] = $c['sentence'];
			if ($c['url'] !== '') {
				$links[] = '<a href="' . htmlspecialchars($c['url'], ENT_QUOTES, 'UTF-8') . '" class="alert-link">' . htmlspecialchars($c['link'], ENT_QUOTES, 'UTF-8') . '</a>';
			}
			if ($rank[$c['level']] > $rank[$level]) {
				$level = $c['level'];
			}
		}
		if (count($counts) > 1) {
			$links[] = '<a href="' . self::INBOX_URL . '" class="alert-link">All in one list</a>';
		}
		return '<div class="alert alert-' . $level . '" role="' . ($level === 'danger' ? 'alert' : 'status') . '"><div class="alert-body"><strong>'
			. htmlspecialchars(implode(' ', $parts), ENT_QUOTES, 'UTF-8') . '</strong> ' . implode(' · ', $links) . '</div></div>';
	}

	/**
	 * Every item that waits for this viewer, from every source, newest first.
	 * Each row: source, source_label, ref, title, detail, when, url, urgent,
	 * triage_options (do => words; empty when the source offers none).
	 */
	public static function inbox($session = null, int $limit = 100): array {
		self::boot();
		$session = $session ?: SessionControl::get_instance();
		$rows = array();
		foreach (self::$sources as $key => $spec) {
			$items = self::call(self::$sources, $key, 'items', array($session, $limit), array());
			$options = is_callable($spec['triage'] ?? null) && is_array($spec['triage_options'] ?? null) ? $spec['triage_options'] : array();
			foreach (is_array($items) ? $items : array() as $item) {
				$ref = (string)($item['ref'] ?? '');
				if (!self::is_ref($ref)) {
					continue;
				}
				$rows[] = array(
					'source'         => $key,
					'source_label'   => (string)($spec['label'] ?? $key),
					'ref'            => $ref,
					'title'          => (string)($item['title'] ?? ''),
					'detail'         => (string)($item['detail'] ?? ''),
					'when'           => (string)($item['when'] ?? ''),
					'url'            => self::same_site((string)($item['url'] ?? '')),
					'urgent'         => !empty($item['urgent']),
					'triage_options' => $options,
				);
			}
		}
		usort($rows, function ($a, $b) { return strcmp($b['when'], $a['when']); });
		return array_slice($rows, 0, $limit);
	}

	/**
	 * Apply one of a source's triage choices to a ticket, as this viewer. The
	 * source refuses what it must (a tracked ticket, a viewer who may not
	 * write) by throwing, and its message is the refusal's.
	 *
	 * @throws TrackingException
	 */
	public static function triage(string $source, string $ref, string $do, $session = null): void {
		self::boot();
		$spec = self::$sources[$source] ?? null;
		if ($spec === null || !is_callable($spec['triage'] ?? null) || !isset(($spec['triage_options'] ?? array())[$do]) || !self::is_ref($ref)) {
			throw new TrackingException('That is not something this can be set to.');
		}
		try {
			call_user_func($spec['triage'], $ref, $do, $session ?: SessionControl::get_instance());
		} catch (TrackingException $e) {
			throw $e;
		} catch (\Throwable $e) {
			throw new TrackingException($e->getMessage());
		}
	}

	/** A same-site path, or '' for anything else: neither side can send a person off the site. */
	public static function same_site(string $url): string {
		return SessionControl::is_local_path($url) ? $url : '';
	}
}
