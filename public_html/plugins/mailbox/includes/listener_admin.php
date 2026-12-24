<?php
/**
 * Mailbox - local mail listener decommission (specs/mailbox_listener_decommission.md).
 *
 * Once a relay fronts the deployment, the box's own mail listener (Postfix,
 * port 25) is dead weight with live attack surface. This
 * file is the whole platform action that removes it — and restores it: the
 * guardrail evaluation, the root helper's runner
 * (/usr/local/sbin/joinery-mail-listener, installed by
 * provision_relay_main.sh, asked for through root's request queue), the POST action handlers, and the "Local mail
 * listener" box the Server tab's Relay section renders. State is recorded in
 * the mailbox_local_listener setting ('active' | 'decommissioned') so the
 * setup and health checks can compare expectation with reality.
 *
 * @version 1.9 - a request that failed after the page stopped waiting says so, with what the helper said, until the next try
 * @version 1.8 - an uninstall the helper found not done says what is still on, and claims nothing about the rest
 * @version 1.7 - local mail that came back outside this page can be kept (Reinstall local mail); with no relay enabled that
 *                is the only offer, since the uninstall would be refused. Postfix running with port 25 silent counts too,
 *                as it does in the setup check
 * @version 1.6 - where the root helper is missing, each offer says the server has to be set up first and has the button
 *                for it; mailbox_listener_run() names that button, not a command to type
 * @version 1.5 - the helper is asked for through root's request queue (RootRequest::helper); a request's id
 *                is kept from the moment it is queued, and mailbox_listener_settle() records its outcome if the page never heard it
 * @version 1.4 - a site container has no listener: both actions are refused there; the outbound
 *                check (mailbox_outbound_local_label) also covers a forwarding SMTP host on this box
 * @version 1.3 - the listener is Postfix alone; rspamd is left running
 * @version 1.2
 */

/** The recorded listener state: 'active' (factory) or 'decommissioned'. */
function mailbox_listener_setting(): string {
	mailbox_listener_settle();
	$v = strtolower(trim((string)Globalvars::get_instance()->get_setting('mailbox_local_listener')));
	return $v === 'decommissioned' ? 'decommissioned' : 'active';
}

/** Whether anything answers on local port 25 right now. */
function mailbox_listener_port25_listening(): bool {
	$sock = @stream_socket_client('tcp://127.0.0.1:25', $errno, $errstr, 2);
	if ($sock) {
		@fclose($sock);
		return true;
	}
	return false;
}

/** The installed helper path (matches provision_relay_main.sh). */
function mailbox_listener_helper_path(): string {
	return '/usr/local/sbin/joinery-mail-listener';
}

/**
 * Everything the "Local mail listener" box needs: the recorded state, the
 * live port-25 reality, whether the helper is installed, whether a relay is
 * still receiving mail for this deployment, and — while the listener is still
 * active — the guardrail verdict for the Decommission button.
 */
function mailbox_listener_state(): array {
	require_once(PathHelper::getIncludePath('plugins/mailbox/data/mailbox_relays_class.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailSetupCheck.php'));
	$setting = mailbox_listener_setting();
	$state = array(
		'setting'          => $setting,
		'listening'        => mailbox_listener_port25_listening(),
		'postfix_running'  => InboundEmailSetupCheck::serviceRunning('postfix', 'master'),
		'helper_installed' => is_file(mailbox_listener_helper_path()),
		'relay_enabled'    => (MailboxRelay::active() !== null),
		'guardrail_failures' => array(),
	);
	if ($setting === 'active') {
		$state['guardrail_failures'] = mailbox_listener_guardrail_failures(mailbox_listener_guardrail_facts());
	}
	return $state;
}

/**
 * Assemble the facts the guardrail matrix decides on. Each fact is gathered
 * from the system that already owns it — the topology/cutover evaluation from
 * InboundEmailSetupCheck, spool health from InboundEmailHealth, the outbound
 * transport from EmailSender — never re-derived here.
 *
 * @return array{relay_enabled:bool,cutover_complete:bool,cutover_reason:string,
 *               spool_error:string,outbound_local:bool,outbound_label:string}
 */
function mailbox_listener_guardrail_facts(): array {
	require_once(PathHelper::getIncludePath('plugins/mailbox/data/mailbox_relays_class.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailSetupCheck.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailHealth.php'));
	require_once(PathHelper::getIncludePath('includes/EmailServiceProvider.php'));
	require_once(PathHelper::getIncludePath('includes/EmailSender.php'));

	$facts = array(
		'relay_enabled'    => false,
		'cutover_complete' => false,
		'cutover_reason'   => '',
		'spool_error'      => '',
		'outbound_local'   => false,
		'outbound_label'   => '',
	);

	$facts['relay_enabled'] = (MailboxRelay::active() !== null);

	if ($facts['relay_enabled']) {
		$cutover = (new InboundEmailSetupCheck())->relayCutoverState();
		$facts['cutover_complete'] = $cutover['complete'];
		$facts['cutover_reason']   = $cutover['reason'];

		try {
			InboundEmailHealth::checkRelaySpoolDraining();
		} catch (\Throwable $e) {
			$facts['spool_error'] = $e->getMessage();
		}
	}

	// The outbound path must not lean on the local Postfix.
	$local = mailbox_outbound_local_label();
	if ($local !== '') {
		$facts['outbound_local'] = true;
		$facts['outbound_label'] = $local;
	}

	return $facts;
}

/**
 * What sends mail through this box's own mail server, in words, or '' when
 * nothing does: no resolvable provider means PHP mail()/local sendmail, and an
 * SMTP provider or forwarding SMTP host aimed at this box submits to its own
 * Postfix. Read by the decommission guardrails, and by the Setup tab of a site
 * container, which has no mail server to submit to.
 */
function mailbox_outbound_local_label(): string {
	require_once(PathHelper::getIncludePath('includes/EmailServiceProvider.php'));
	require_once(PathHelper::getIncludePath('includes/EmailSender.php'));
	$is_local = function (string $host): bool {
		$host = strtolower(trim($host));
		return in_array($host, array('localhost', '127.0.0.1', '::1'), true);
	};
	$settings = Globalvars::get_instance();
	$provider = EmailSender::getActiveProvider();
	if ($provider === null) {
		return 'local sendmail (no outbound provider configured)';
	}
	$smtp_host = (string)$settings->get_setting('smtp_host');
	if ($provider instanceof SmtpProvider && (trim($smtp_host) === '' || $is_local($smtp_host))) {
		return 'SMTP via this box\'s own Postfix';
	}
	if ($is_local((string)$settings->get_setting('mailbox_forwarding_smtp_host'))) {
		return 'forwarding by SMTP via this box\'s own Postfix';
	}
	return '';
}

/**
 * The guardrail matrix as a pure function (unit-tested directly): the refusal
 * reasons that block decommission, empty when the action may proceed.
 * Restore has no guardrails — bringing a listener back is always safe.
 *
 * @return string[] user-facing refusal reasons.
 */
function mailbox_listener_guardrail_failures(array $facts): array {
	$failures = array();
	if (empty($facts['relay_enabled'])) {
		$failures[] = 'No enabled relay fronts this deployment — the listener is its only way to receive mail.';
	} else {
		if (empty($facts['cutover_complete'])) {
			$failures[] = 'DNS has not fully cut over to the relay: '
				. ($facts['cutover_reason'] !== '' ? $facts['cutover_reason'] : 'not every domain\'s MX points at it.');
		}
		if (!empty($facts['spool_error'])) {
			$failures[] = 'The relay spool pull is not healthy — mail needs a proven path before the fallback listener goes: '
				. $facts['spool_error'];
		}
	}
	if (!empty($facts['outbound_local'])) {
		$failures[] = 'Sent mail currently leaves through ' . $facts['outbound_label']
			. ' — choose an email service for sent mail first.';
	}
	return $failures;
}

/**
 * Record what a listener request did, once root has carried it out.
 *
 * The helper runs through root's request queue, and root may answer after
 * the page that asked has given up waiting. So the recorded state is never
 * written from the press alone: the request's id is kept, and the state is
 * written here from the request's own outcome, root's record on disk. Called
 * wherever the recorded state is read.
 */
function mailbox_listener_settle(): void {
	static $settled = false;
	if ($settled) {
		return;
	}
	$settled = true;
	$kept = trim((string)Globalvars::get_instance()->get_setting('mailbox_listener_request'));
	if ($kept === '' || !preg_match('/^(on|off):(\d{9,12}-[0-9a-f]{8})$/', $kept, $m)) {
		return;
	}
	$came = mailbox_listener_outcome($m[1], $m[2], RootRequest::status($m[2]), RootRequest::transcript($m[2]));
	if ($came === null) {
		return;
	}
	// A row reconciled from root's record, on whatever request first reads it.
	SystemBase::server_initiated_write(function () use ($came) {
		if ($came['listener'] !== null) {
			Setting::put('mailbox_local_listener', $came['listener']);
		}
		Setting::put('mailbox_listener_request', $came['kept']);
	});
}

/**
 * What came of a request: the state it left local mail in (null: unchanged)
 * and what mailbox_listener_request keeps. Null while it still waits.
 *
 * One that failed is kept as failed-<verb>:<id>, so the Relay section can say
 * what the helper said: nobody was waiting when it answered. One this server
 * has no record of leaves nothing to say.
 */
function mailbox_listener_outcome(string $verb, string $id, array $status, string $transcript): ?array {
	if ($status['state'] === 'queued' || $status['state'] === 'running') {
		return null;
	}
	if ($status['state'] === 'done' && $status['exit_code'] === 0
			&& strpos($transcript, $verb === 'off' ? 'LISTENER_OFF' : 'LISTENER_ON') !== false) {
		return array('listener' => $verb === 'off' ? 'decommissioned' : 'active', 'kept' => '');
	}
	return array('listener' => null, 'kept' => $status['state'] === 'unknown' ? '' : 'failed-' . $verb . ':' . $id);
}

/**
 * Run one helper verb as root, through root's request queue, and demand its
 * success marker. Never throws — the caller flashes ok/message. `queued` is
 * true when root has not answered yet: the request is kept, and
 * mailbox_listener_settle() records its outcome when it comes.
 *
 * @param string $verb 'off' | 'on'
 * @return array{ok:bool,message:string,queued?:bool}
 */
function mailbox_listener_run(string $verb): array {
	$helper = mailbox_listener_helper_path();
	if (!is_file($helper)) {
		return array('ok' => false, 'message' =>
			'This server is not set up for this yet. Press Run mail setup again on the Server tab, '
			. 'and try again in a minute or two.');
	}
	$marker = ($verb === 'off') ? 'LISTENER_OFF' : 'LISTENER_ON';
	if (!method_exists('RootRequest', 'helper')) {
		// This plugin on a core from before helper requests: nothing to ask with.
		return array('ok' => false, 'message' => 'This needs a newer version of Joinery itself (one whose server carries out helper requests). Upgrade the site, then try again.');
	}
	// The request's id is kept the moment it is queued, before the wait: a PHP
	// restart during the wait ends this request while root still carries the
	// change out, and mailbox_listener_settle() then has the id to read. A
	// request made now is carried out after any that was still waiting, so
	// its id takes that one's place.
	$run = RootRequest::helper(basename($helper), array($verb), '', 30, null, function (string $id) use ($verb) {
		Setting::put('mailbox_listener_request', $verb . ':' . $id);
	});
	if ($run['state'] === 'queued') {
		return array('ok' => false, 'queued' => true, 'message' =>
			($verb === 'off' ? 'Uninstalling local mail' : 'Reinstalling local mail') . ' has been asked for and is not done yet: '
			. RootRequest::helperQueuedNote() . ' This page shows the new state once it is.');
	}
	// Answered: the caller records what came of it, so nothing waits.
	if (trim((string)Globalvars::get_instance()->get_setting('mailbox_listener_request')) !== '') {
		Setting::put('mailbox_listener_request', '');
	}
	$code = $run['code'] === null ? 1 : (int)$run['code'];
	$text = $run['output'];
	if ($code !== 0 || strpos($text, $marker) === false) {
		return array('ok' => false, 'message' =>
			'The listener helper did not complete (exit ' . intval($code) . '): '
			. ($text !== '' ? $text : 'no output') . ' — nothing was recorded.');
	}
	return array('ok' => true, 'message' => $text);
}

/**
 * The listener POST actions (Server tab's Relay section). Returns a redirect
 * when the input was one of them, null otherwise. Decommission re-evaluates
 * the guardrails server-side — the button's absence is not the enforcement.
 */
function mailbox_listener_actions(array $input, $session, string $self_url): ?LogicResult {
	$action = $input['action'] ?? null;
	if ($action !== 'listener_decommission' && $action !== 'listener_restore') {
		return null;
	}
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/relay_admin.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/receive_mode.php'));

	if (!mailbox_site_has_mail_server()) {
		admin_mailbox_relay_flash($session,
			'This site has no mail server of its own to uninstall or reinstall. '
			. 'It receives mail through its relay.', 'Nothing to change');
		return LogicResult::redirect($self_url);
	}

	if ($action === 'listener_decommission') {
		$failures = mailbox_listener_guardrail_failures(mailbox_listener_guardrail_facts());
		if (!empty($failures)) {
			admin_mailbox_relay_flash($session,
				'Refused: ' . implode(' ', $failures), 'Listener not decommissioned');
			return LogicResult::redirect($self_url);
		}
		$run = mailbox_listener_run('off');
		if (!$run['ok']) {
			admin_mailbox_relay_flash($session, $run['message'], !empty($run['queued']) ? 'Asked for' : 'Listener not decommissioned');
			return LogicResult::redirect($self_url);
		}
		admin_mailbox_relay_write_setting('mailbox_local_listener', 'decommissioned');
		admin_mailbox_relay_flash($session,
			'Local mail is uninstalled: Postfix is stopped and disabled, and port 25 is '
			. 'closed at the firewall. Mail reaches this server only through your relay.',
			'Local mail uninstalled');
		return LogicResult::redirect($self_url);
	}

	$run = mailbox_listener_run('on');
	if (!$run['ok']) {
		admin_mailbox_relay_flash($session, $run['message'], !empty($run['queued']) ? 'Asked for' : 'Listener not restored');
		return LogicResult::redirect($self_url);
	}
	admin_mailbox_relay_write_setting('mailbox_local_listener', 'active');
	admin_mailbox_relay_flash($session,
		'Local mail is reinstalled: Postfix is running and port 25 is open again.',
		'Local mail reinstalled');
	return LogicResult::redirect($self_url);
}

/**
 * The local-mail block (Server tab's Relay section). Shown only when there is
 * something actionable: the amber uninstall offer once every guardrail passes
 * (a refusal renders NOTHING — the Setup rows already walk the missing
 * pieces); and, after an uninstall, the reinstall offer only once no relay is
 * receiving mail — while one is, reinstalling would reopen attack surface
 * nothing would use. Local mail that came back on its own is red whatever the
 * relay: uninstall it again (only where a relay takes the mail in, or it would
 * be refused), or reinstall it, which records that it is here. The server-side
 * guardrail re-check on POST stays the enforcement. Where the root helper is
 * not on this server yet, each offer keeps its sentence and has the button
 * that installs it in place of its own.
 */
function mailbox_listener_box_render($page, array $state): void {
	// A change the server has been asked for and has not carried out: say so,
	// and offer nothing until its outcome is in (mailbox_listener_settle()).
	$waiting = trim((string)Globalvars::get_instance()->get_setting('mailbox_listener_request'));
	if (preg_match('/^failed-(on|off):([0-9a-f-]+)$/', $waiting, $failed)) {
		$text = trim(RootRequest::transcript($failed[2]));
		echo '<div class="alert alert-danger" style="margin-top:1rem;"><p>'
			. ($failed[1] === 'off' ? 'Uninstalling local mail' : 'Reinstalling local mail')
			. ' did not finish on the server. ' . ($text !== '' ? 'It said:</p><pre>'
				. htmlspecialchars(mb_substr($text, -2000), ENT_QUOTES | ENT_HTML5) . '</pre>' : 'It left no account of why.</p>')
			. '</div>';
	} elseif ($waiting !== '') {
		echo '<div class="alert alert-warning" style="margin-top:1rem;"><p>'
			. (strpos($waiting, 'off:') === 0 ? 'Uninstalling local mail' : 'Reinstalling local mail')
			. ' has been asked for and is not done yet. ' . htmlspecialchars(RootRequest::helperQueuedNote(), ENT_QUOTES | ENT_HTML5)
			. ' Reload this page to see the result.</p></div>';
		return;
	}
	/** $offers: label => options, one button each. */
	$buttons = function (array $offers) use ($state): string {
		if (!empty($state['helper_installed'])) {
			$html = '';
			foreach ($offers as $label => $options) {
				$html .= PublicPageBase::action_button($label, '', $options) . ' ';
			}
			return $html;
		}
		return '<p>The server has to be set up for this first. It takes a minute or two; then reload this page.</p>'
			. PublicPageBase::action_button('Run mail setup again', '', array(
				'hidden' => array('action' => 'run_mail_setup'),
				'class'  => 'btn btn-primary btn-sm',
			));
	};
	if ($state['setting'] === 'decommissioned') {
		$reinstall = array('Reinstall local mail' => array(
			'hidden'  => array('action' => 'listener_restore'),
			'confirm' => 'Reinstall local mail? Postfix will run on this server, with port 25 open.',
			'class'   => 'btn btn-warning btn-sm',
		));
		if ($state['listening'] || !empty($state['postfix_running'])) {
			$uninstall = array('Uninstall local mail' => array(
				'hidden'  => array('action' => 'listener_decommission'),
				'confirm' => 'Uninstall local mail (Postfix)? Mail keeps arriving through your relay.',
				'class'   => 'btn btn-danger btn-sm',
			));
			echo '<div class="alert alert-danger" style="margin-top:1rem;">'
				. '<p>Local mail is recorded as uninstalled, but '
				. ($state['listening'] ? 'something answers on this server\'s port 25' : 'Postfix is running on this server')
				. ' — it came back outside this page. '
				. (!empty($state['relay_enabled'])
					? 'Uninstall it again, or reinstall it to keep it.</p>' . $buttons($uninstall + $reinstall)
					: 'No relay is enabled to take your mail in. Reinstall it to keep it: otherwise an update of '
						. 'this site stops it again.</p>' . $buttons($reinstall))
				. '</div>';
			return;
		}
		// A relay is still receiving mail, so there is nothing to offer and
		// nothing to say: reinstalling would reopen attack surface no mail
		// would ever use. The offer appears only once the relay is gone and
		// this server has no way left to receive mail.
		if (!empty($state['relay_enabled'])) {
			return;
		}
		echo '<div class="alert alert-warning" style="margin-top:1rem;">'
			. '<p>No relay is receiving mail for this server and local mail is uninstalled, so nothing can '
			. 'deliver mail here. Set up a relay above, or put mail back on this server directly.</p>'
			. $buttons($reinstall)
			. '</div>';
		return;
	}

	// Active listener: offer the uninstall only when it is actually possible —
	// guardrail failures render nothing at all.
	if (!empty($state['guardrail_failures'])) {
		return;
	}

	echo '<div class="alert alert-warning" style="margin-top:1rem;">'
		. '<p>Since your mail now comes through a relay, this server\'s own mail software '
		. '(Postfix) is unnecessary and a potential security risk.</p>'
		. $buttons(array('Uninstall local mail' => array(
			'hidden'  => array('action' => 'listener_decommission'),
			'confirm' => 'Uninstall local mail (Postfix)? Mail keeps arriving through your relay. '
				. 'You can reinstall it later.',
			'class'   => 'btn btn-warning btn-sm',
		)))
		. '</div>';
}
?>
