<?php
/**
 * IncidentSourceSslNotIssued — plane:ssl_not_issued: a node this plane is
 * getting its certificate (mgn_ssl_state pending) tried, and the certificate
 * step finished on something only a person can change: a file to put on the
 * node, a domain to repoint. Retrying gives the same answer, so
 * ProvisionPendingSsl drops to its slow lane and this says what would help.
 * A retry under way keeps it standing (ProvisionPendingSsl::latest_certificate_outcome()),
 * so it does not clear and reopen at every slow retry.
 * Read through ProvisionPendingSsl::waiting_on_someone(); it clears when a
 * later attempt gets further or the node stops pending.
 *
 * A domain still pointed at Cloudflare is a wait on the customer, not this.
 *
 * @version 1.0
 */
class IncidentSourceSslNotIssued implements IncidentSource {

	const NAME = 'plane:ssl_not_issued';

	public function name(): string {
		return self::NAME;
	}

	public function evaluate(ManagedNode $node): ?array {
		if (!$node->get('mgn_enabled')) {
			return null;
		}
		$w = ProvisionPendingSsl::waiting_on_someone($node);
		if ($w === null) {
			return null;
		}
		return array(
			'title'    => 'SSL was not issued for ' . ($w['domain'] !== '' ? $w['domain'] : (string)$node->get('mgn_slug'))
				. ': a change only a person can make is needed',
			'severity' => IncidentRecord::SEVERITY_WARNING,
			'detail'   => array(
				'What happened' => $w['detail'],
				'Next' => 'Retrying will not change this, so provisioning tries again only every few hours. Once the change above is made, the next attempt picks it up on its own.',
				'Attempt' => 'management job ' . $w['job_id'],
			),
		);
	}

	public function cleared_text(ManagedNode $node): string {
		if ((string)$node->get('mgn_ssl_state') !== 'pending') {
			return 'The node is no longer waiting for its certificate.';
		}
		$o = ProvisionPendingSsl::latest_certificate_outcome($node);
		if ($o !== null && SslProvisionOutcome::is_issued($o['state'])) {
			return 'A later attempt issued the certificate.';
		}
		if ($o === null) {
			return 'A later attempt stopped before its certificate step; the wait for the domain to reach the node is what holds it now.';
		}
		return 'A later attempt did not end on this.';
	}
}
?>
