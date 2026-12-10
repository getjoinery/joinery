<?php
/**
 * IncidentTracking — incidents as things that can be followed to done.
 *
 * Registers one source with core's Tracking (docs/tracking.md), so an
 * incident can be followed wherever the site follows work (a card on a
 * board) without this plugin knowing what that place is:
 *
 *   server_manager.incident   one incident, by its id
 *
 * It also gives the admin header its incident sentence ("3 incidents need
 * you, 1 still happening.") and the Needs You inbox its incident rows.
 * Superadmins only, as the Incidents pages are.
 *
 * What the events mean here:
 *   linked    triage Tracked: out of Needs you, settled where it is followed
 *   dropped   New again
 *   finished  Resolved. Still happening, it waits for its proof as a
 *             person's Resolve does (IncidentReconciler::return_unproven())
 *   reopened  Tracked again
 *   released  a timeline line naming the release. The triage does not
 *             change: the node has the fix only once it upgrades
 *
 * A tracked incident that clears is resolved by the reconciler, and one that
 * comes back while it is still followed is Tracked again, not New.
 *
 * @version 1.0
 */
class IncidentTracking {
	const SOURCE = 'server_manager.incident';

	/** Register the source. Called from the plugin's bootstrap. */
	public static function register(): void {
		$spec = array(
			'label'          => 'Incidents',
			'count'          => array(__CLASS__, 'count'),
			'items'          => array(__CLASS__, 'items'),
			'describe'       => array(__CLASS__, 'describe'),
			// Everything in the inbox already needs someone, so Reopen is not offered there.
			'triage_options' => array_diff_key(IncidentTriage::do_options(), array(IncidentRecord::TRIAGE_NEW => true)),
			'triage'         => array(__CLASS__, 'triage'),
		);
		foreach (Tracking::EVENTS as $event) {
			$spec[$event] = function (string $ref, array $link) use ($event) {
				self::on($event, $ref, $link);
			};
		}
		Tracking::source(self::SOURCE, $spec);
	}

	private static function may($session): bool {
		return Access::permits(10, $session);
	}

	private static function load(string $ref): ?IncidentRecord {
		return ctype_digit($ref) ? IncidentTriage::load((int)$ref) : null;
	}

	/** The header line's sentence, and how many are urgent: critical and still happening. */
	public static function count($session): array {
		if (!self::may($session)) {
			return array('needs_you' => 0);
		}
		return self::count_for(IncidentRecord::needs_you_counts());
	}

	/** The count for a set of IncidentRecord::needs_you_counts(). Pure, so the wording can be tested. */
	public static function count_for(array $counts): array {
		$need = (int)($counts['needs_you'] ?? 0);
		$active = (int)($counts['active'] ?? 0);
		$critical = (int)($counts['critical'] ?? 0);
		return array(
			'needs_you' => $need,
			'urgent'    => $critical,
			'sentence'  => $need . ' incident' . ($need === 1 ? ' needs' : 's need') . ' you'
				. ($active > 0 ? ', ' . $active . ' still happening' : '') . '.',
			'url'       => IncidentViews::LIST_URL,
			'link'      => 'Review',
			'level'     => $critical > 0 ? 'danger' : 'warning',
		);
	}

	/** The inbox's rows: incidents that need a person, newest first. */
	public static function items($session, int $limit): array {
		if (!self::may($session)) {
			return array();
		}
		$out = array();
		foreach (new MultiIncidentRecord(array('view' => 'needs_you', 'deleted' => false), array('inc_incident_record_id' => 'DESC'), $limit) as $inc) {
			$out[] = array(
				'ref'    => (string)(int)$inc->key,
				'title'  => $inc->title(),
				'detail' => self::detail($inc),
				'when'   => substr((string)($inc->get('inc_opened_time') ?: $inc->get('inc_create_time')), 0, 19),
				'url'    => IncidentViews::url((int)$inc->key),
				'urgent' => $inc->is_critical() && $inc->is_open(),
			);
		}
		return $out;
	}

	private static function detail(IncidentRecord $inc): string {
		$parts = array(IncidentViews::node_label((int)$inc->get('inc_mgn_managed_node_id')));
		$parts[] = $inc->is_open() ? 'still happening' : 'cleared';
		$summary = IncidentViews::summary($inc);
		return implode(', ', $parts) . ($summary !== '' ? '. ' . $summary : '');
	}

	/** One incident for one viewer: title, text, url, state. Null for anyone but a superadmin. */
	public static function describe(string $ref, $session): ?array {
		$inc = self::may($session) ? self::load($ref) : null;
		if ($inc === null) {
			return null;
		}
		$summary = IncidentViews::summary($inc);
		return array(
			'title' => $inc->title(),
			'text'  => ($summary !== '' ? $summary . "\n\n" : '') . 'On ' . IncidentViews::node_label((int)$inc->get('inc_mgn_managed_node_id'))
				. '. ' . IncidentTitles::kind_label((string)$inc->get('inc_source')) . ', ' . ($inc->is_open() ? 'still happening' : 'cleared') . '.',
			'url'   => IncidentViews::url((int)$inc->key),
			'state' => IncidentTriage::label($inc) . ($inc->is_open() && !$inc->awaiting_proof() ? ', still happening' : ''),
		);
	}

	/** @throws TrackingException */
	public static function triage(string $ref, string $do, $session): void {
		if (!Access::permits(SmActionLevels::level('incident', 'triage'), $session) || !self::may($session)) {
			throw new TrackingException('You may not change incidents.');
		}
		$inc = self::load($ref);
		if ($inc === null) {
			throw new TrackingException('That incident is no longer there.');
		}
		try {
			list($state, $hours) = IncidentTriage::parse_do($do);
			IncidentTriage::set($inc, $state, (int)$session->get_user_id(), $hours);
		} catch (IncidentTriageException $e) {
			throw new TrackingException($e->getMessage());
		}
	}

	/** One event from where an incident is followed. $link is TrackingLink::as_array(). */
	public static function on(string $event, string $ref, array $link): void {
		$inc = self::load($ref);
		if ($inc === null) {
			return;
		}
		$t = (string)$inc->get('inc_triage');
		switch ($event) {
			case 'linked':
				IncidentTriage::follow($inc, IncidentRecord::TRIAGE_TRACKED, 'Being followed to done.');
				break;
			case 'dropped':
				if ($t === IncidentRecord::TRIAGE_TRACKED) {
					IncidentTriage::follow($inc, IncidentRecord::TRIAGE_NEW, 'No longer followed.');
				}
				break;
			case 'finished':
				if ($t === IncidentRecord::TRIAGE_TRACKED) {
					IncidentTriage::follow($inc, IncidentRecord::TRIAGE_RESOLVED, 'Finished where it was followed.');
				}
				break;
			case 'reopened':
				if ($t === IncidentRecord::TRIAGE_RESOLVED) {
					IncidentTriage::follow($inc, IncidentRecord::TRIAGE_TRACKED, 'Reopened where it is followed.');
				}
				break;
			case 'released':
				$detail = trim((string)($link['detail'] ?? ''));
				if ($detail !== '') {
					IncidentEvent::record((int)$inc->key, IncidentEvent::KIND_NOTE, gmdate('Y-m-d H:i:s'), null,
						'Fix released in ' . mb_substr($detail, 0, 64) . '. This node has it once it upgrades.');
				}
				break;
		}
	}
}
