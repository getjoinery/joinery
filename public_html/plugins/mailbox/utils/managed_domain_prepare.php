#!/usr/bin/php
<?php
/**
 * managed_domain_prepare.php - make this box mail-ready for one domain, and
 * say what DNS that requires.
 *
 * Runs ON the node, as the agent's managed_domain_prepare primitive, for the
 * management node's managed-domain provisioning phase
 * (specs/managed_domain_registration.md). The management node
 * owns the registrar and the zone; the box owns everything that decides what
 * belongs in that zone — its receive topology, its SPF shape, its DKIM key,
 * whether it speaks Joinery Direct. A management node that computed those
 * records itself would publish a plausible set the box does not match, and the
 * mismatch would show up as mail silently failing authentication.
 *
 * So the split is: this prints desired state, the management node publishes it.
 *
 * Three steps, all idempotent — re-running for a prepared domain changes
 * nothing and just reprints the plan:
 *
 *   1. register the domain for receiving (mailbox_provision_domain) and switch the mailbox on
 *   2. make sure a DKIM signing key exists for it
 *   3. print the record set InboundEmailSetupCheck::dnsPlan() prescribes
 *
 * Output is ONE JSON line on stdout:
 *   {"ok":true,"dkim_ready":bool,"records":[{"type","name","value","priority","note"}...]}
 *   {"ok":false,"error":"..."}
 *   {"ok":false,"reason":"mailbox_inactive","error":"..."}  the plugin is here but off
 *
 * dkim_ready false is not a failure: MX and SPF are what make mail arrive, so
 * the caller publishes what it got and comes back for the signing key. It just
 * means the domain is not finished.
 *
 * Usage: php plugins/mailbox/utils/managed_domain_prepare.php <domain>
 *
 * @version 1.6 - switches the mailbox on: a Managed site's domain was registered for receiving with the master
 *   switch still off, so every message was deferred (getjoinery T6, 2026-12-15)
 * @version 1.5 - run as the web user it makes the signing key through the add-only root helper
 *   (joinery-dkim-add, sudo); as root it runs provision_dkim.sh as before. No key is made for a domain whose
 *   sending is locked to a sealed key
 * @version 1.4 - a site whose mailbox plugin is off says so (reason mailbox_inactive) instead of failing on
 *   its missing tables, so the plane takes it as nothing to add rather than asking again for ever
 * @version 1.3 - a site container makes no local key (it has no rspamd; its provider signs), and a
 *   provider's DKIM record counts as ready whether it is a TXT or a CNAME
 * @version 1.2 - the signing key is looked for where rspamd signs from
 * @version 1.1 - reached as an agent primitive; the domain is its whole vocabulary
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') {
	fwrite(STDERR, "cli only\n");
	exit(2);
}

$domain = strtolower(trim((string)($argv[1] ?? '')));
if ($domain === '' || !preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $domain)) {
	fwrite(STDERR, "Usage: managed_domain_prepare.php <domain>\n");
	exit(2);
}

require_once(__DIR__ . '/../../../includes/PathHelper.php');
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/DbConnector.php'));

/** One JSON line, then out. */
function mdp_emit(array $payload, int $code = 0) {
	echo json_encode($payload) . "\n";
	exit($code);
}

try {
	// ---- 0. The files ship with every release, but the plugin may be off
	// here, and then its tables do not exist. Said in words the caller reads.
	if (!PluginHelper::isPluginActive('mailbox')) {
		mdp_emit(array('ok' => false, 'reason' => 'mailbox_inactive',
			'error' => 'the mailbox plugin is not active on this site'), 1);
	}

	// ---- 1. The domain exists here and accepts mail for itself.
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/provisioning.php'));
	$provisioned = mailbox_provision_domain($domain);
	if (!empty($provisioned['error'])) {
		mdp_emit(array('ok' => false, 'error' => (string)$provisioned['error']), 1);
	}
	// The management node asking this site to receive mail for the domain is
	// the consent the setup wizard's address question is elsewhere: with the
	// master switch off, the mail server takes mail for the domain and the
	// handler defers every message until it expires.
	if ((string)Globalvars::get_instance()->get_setting('mailbox_enabled') !== '1') {
		Setting::put('mailbox_enabled', '1');
	}

	// ---- 2. A signing key, so outbound mail from this domain can be trusted.
	// provision_dkim.sh is idempotent and never regenerates an existing key —
	// regenerating would invalidate a DNS record already published. A site
	// container has no rspamd to make one with: its mail is signed by the
	// sending provider, whose records the plan below carries.
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/receive_mode.php'));
	// A domain whose sending is locked to a sealed key has no ordinary key on
	// purpose: one on disk would be a second way to sign as it.
	$key_file = InboundEmailSetupCheck::localSigningKeyPath($domain);
	$domain_row = InboundEmailDomain::GetByDomain($domain);
	$sealed = $domain_row && $domain_row->is_protected_identity();
	if (mailbox_site_has_mail_server() && !$sealed && !is_readable($key_file)) {
		if (posix_geteuid() === 0) {
			$script = PathHelper::getIncludePath('plugins/mailbox/provisioning/provision_dkim.sh');
			if (is_file($script)) {
				exec('bash ' . escapeshellarg($script) . ' ' . escapeshellarg($domain) . ' 2>&1', $script_output, $script_code);
				if ($script_code !== 0) {
					// Not fatal: the record set below is still correct and useful
					// without DKIM, and dkim_ready reports the shortfall honestly.
					error_log('managed_domain_prepare: provision_dkim.sh for ' . $domain
						. ' exited ' . $script_code . ': ' . implode(' ', array_slice($script_output, -5)));
				}
			}
		} else {
			// Not root: the key is under /etc, so it is asked for through the
			// one root helper that only ever adds a key (the mail installer
			// puts it on every box with a mail server). Not fatal either.
			require_once(PathHelper::getIncludePath('plugins/mailbox/includes/protect_identity.php'));
			$made = mailbox_provision_local_signing_key($domain);
			if (empty($made['ok'])) {
				error_log('managed_domain_prepare: no signing key for ' . $domain . ': ' . (string)($made['message'] ?? ''));
			}
		}
	}

	// ---- 3. What this box needs published for the domain.
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailSetupCheck.php'));
	$plan = (new InboundEmailSetupCheck())->dnsPlan($domain);

	$records = array();
	$dkim_ready = false;
	foreach ($plan->toArray()['records'] as $record) {
		// A removal is an instruction about somebody else's record and is not
		// this pipeline's business — a fresh domain has nothing to take away.
		if (!empty($record['absent'])) {
			continue;
		}
		// A local key is a TXT record; a provider may issue its key as a CNAME
		// to a record it publishes itself (SMTP2GO does).
		if (in_array(strtoupper((string)($record['type'] ?? '')), array('TXT', 'CNAME'), true)
				&& strpos((string)($record['name'] ?? ''), '._domainkey.') !== false) {
			$dkim_ready = true;
		}
		$records[] = array(
			'type'     => (string)($record['type'] ?? ''),
			'name'     => (string)($record['name'] ?? ''),
			'value'    => (string)($record['value'] ?? ''),
			'priority' => isset($record['priority']) ? $record['priority'] : null,
			'note'     => (string)($record['note'] ?? ''),
		);
	}

	mdp_emit(array('ok' => true, 'dkim_ready' => $dkim_ready, 'records' => $records));
} catch (\Throwable $e) {
	mdp_emit(array('ok' => false, 'error' => $e->getMessage()), 1);
}
