<?php
/**
 * IncidentSourceWithoutAgent — a source whose answer does not depend on a
 * fresh report from the node's agent, so it is still asked about a node whose
 * agent moved away (ManagedNode::agent_moved_away()).
 *
 * Three kinds are:
 *   - what this management node measures from outside (the uptime check and
 *     its own health, the certificate read there, a locked data root);
 *   - this management node's own records about the node, or its own
 *     conditions hung on its own node (a release log it cannot read, an email
 *     it owes a buyer, a machine transfer, a cloud account's key);
 *   - an alarm only a person may clear (plane:never_do). A goodbye is signed
 *     by the machine's own key, so whoever has root there can send one: it
 *     must never be a way to clear such an alarm.
 *
 * Every other source reads what the node's agent reported, or the result of
 * work sent to it. On a node that left, those figures stopped on the day it
 * went and nothing sent from here can change them, so the reconciler does not
 * ask those sources about it and clears what they had open
 * (IncidentReconciler::run()).
 *
 * A new source is one or the other on purpose:
 * tests/incident_reconciler_test.php lists the sources that are.
 *
 * @version 1.0
 */
interface IncidentSourceWithoutAgent extends IncidentSource {
}
?>
