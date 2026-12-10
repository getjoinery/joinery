<?php
/**
 * IncidentNotice — the number beside Server Manager → Incidents: incidents
 * that need a person. Superadmin only, one query over stored facts.
 *
 * The admin header's sentence about incidents is IncidentTracking::count(),
 * shown in core's one Tracking line beside whatever else waits.
 *
 * @version 1.2 - the header line is Tracking's; this is the menu count alone
 * @version 1.1 - problem reports are counted as needing you (new, or out of a snooze), not as new
 * @version 1.0
 */
class IncidentNotice {

	public static function menu_count(): int {
		if (!Access::permits(10)) {
			return 0;
		}
		return IncidentRecord::needs_you_counts()['needs_you'];
	}
}
