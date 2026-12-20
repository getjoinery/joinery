<?php
/**
 * IncidentSourceAgentLeftUnasked - plane:agent_left_unasked: a machine's
 * agent ended its link to this management node from its own side, and
 * nothing here asked it to.
 *
 * A goodbye is signed by the machine's own key and takes root there. After
 * one, nothing the machine reports reaches this management node, so every
 * alarm fed by its agent is cleared (IncidentReconciler). A goodbye this
 * management node asked for (a move or a handover) names where the agent
 * went. One that names nowhere is a person's 'joinery-agent leave' on the
 * machine, or someone with root there switching its monitoring off.
 *
 * AgentChannelEndpoint::recordLeave() marks the node at the goodbye
 * (mgn_agent_left_unasked). Critical while the mark stands. It clears only
 * when a person says the goodbye was theirs (the incident page's button,
 * recorded with their name), when the agent joins again, or when the node is
 * removed: Resolve alone does not clear it.
 *
 * A server its owner added to their account (JoinedServers::is_owner_added())
 * is the one kind whose owner disconnects it without anyone here: the
 * Disconnect button on the server's own Management Node page makes the same
 * goodbye. There it is a warning that says so, answered with Its owner
 * disconnected it. The goodbye cannot prove which it was, so it still waits
 * for a person.
 *
 * Every goodbye is its own incident. An IncidentSourceWithoutAgent, since it
 * is only ever true of a node whose agent has left.
 *
 * @version 1.1 - a server its owner added raises a warning naming the owner's Disconnect as the likely cause
 * @version 1.0
 */
class IncidentSourceAgentLeftUnasked implements IncidentSourceEveryOccurrenceNew, IncidentSourceWithoutAgent {

	const NAME = 'plane:agent_left_unasked';

	public function name(): string {
		return self::NAME;
	}

	public function evaluate(ManagedNode $node): ?array {
		if (!$node->agent_left_unasked()) {
			return null;
		}
		$moved = $node->agent_moved_away();
		if (JoinedServers::is_owner_added($node)) {
			return array(
				'title'    => 'This server\'s agent disconnected itself; its owner may have pressed Disconnect on it',
				'severity' => IncidentRecord::SEVERITY_WARNING,
				'detail'   => array(
					'When' => $moved['time'] . ' UTC',
					'What' => 'The agent said goodbye with the server\'s own key. Its owner added this server from their account, and the Disconnect button on the server\'s own Management Node page does exactly this.',
					'Why'  => 'Nothing here can tell the owner\'s Disconnect from someone with root on the server switching its monitoring off. Since the goodbye nothing it reports reaches this management node: no jobs, backups or updates go to it, and every alarm its agent fed is cleared.',
					'Then' => 'If its owner meant to disconnect it, press Its owner disconnected it on this page. Resolve alone does not clear it. If they did not, their server may be broken into: tell them.',
				),
			);
		}
		return array(
			'title'    => 'This machine\'s agent disconnected itself, and nothing here asked it to',
			'severity' => IncidentRecord::SEVERITY_CRITICAL,
			'detail'   => array(
				'When' => $moved['time'] . ' UTC',
				'What' => 'The agent said goodbye with the machine\'s own key. No move or handover from this management node was under way, so it names nowhere it went.',
				'Why'  => 'It takes root on the machine. Since then nothing it reports reaches this management node: no jobs, backups or updates go to it, and every alarm its agent fed is cleared. Someone who broke in would do exactly this.',
				'Then' => 'If you ran joinery-agent leave on it yourself, press It was me on this page. Resolve alone does not clear it. If you did not, treat the machine as broken into.',
			),
		);
	}

	public function cleared_text(ManagedNode $node): string {
		if (trim((string)$node->get('mgn_agent_public_key')) !== '') {
			return 'Its agent joined this management node again.';
		}
		return 'A person answered for the goodbye.';
	}
}
?>
