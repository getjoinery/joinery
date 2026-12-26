<?php
/**
 * IncidentSource — one condition this management node watches for on every
 * node, and turns into an incident while it holds (incident_triage.md,
 * Types).
 *
 * A source answers from what is already stored on the node's row (a column a
 * detector stamped): it never probes, because the reconciler asks every
 * source about every node on every tick. It knows only its own condition; the
 * reconciler owns opening, refreshing, clearing, reopening and notifying.
 *
 * A class in includes/incident_sources/ that implements this is a source (IncidentSources).
 *
 * @version 1.1 - a verdict may carry 'parts'
 * @version 1.0
 */
interface IncidentSource {

	/** The source name stored on its incidents: 'plane:<name>'. */
	public function name(): string;

	/**
	 * Whether the condition holds on this node now. Null when it does not;
	 * otherwise ['title' => plain words, 'severity' => critical|warning,
	 * 'detail' => label => scalar, shown as the incident's evidence]. Called
	 * only for an operational node (no install state, not removed).
	 *
	 * A condition made of separate things (each fix a fork lacks) may also
	 * answer 'parts' => a list of their names, each at most 200 characters,
	 * at most 200 of them. The incident keeps the names people were told of,
	 * and a name it does not hold is news whatever was decided about the
	 * incident before: a timeline line, a note where it is followed,
	 * otherwise the superadmins are told and an incident someone ignored,
	 * snoozed or resolved goes back to new (IncidentReconciler::grew()). A
	 * condition that is one thing leaves 'parts' out.
	 */
	public function evaluate(ManagedNode $node): ?array;

	/** The words for the timeline when the condition is gone on this node. */
	public function cleared_text(ManagedNode $node): string;
}
?>
